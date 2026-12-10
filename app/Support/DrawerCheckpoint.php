<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Currency;
use App\Models\LedgerEntry;
use Illuminate\Support\Carbon;

/**
 * نقطة مطابقة الدرج «طابق الرصيد»، لكل عملة بكل درج لحال (قرار م. محمد 6/12 و7/12/2026، صورة المطابقة نسخة 3).
 * بتنحفظ بإعدادات النظام كـJSON: آخر قيد كان موجود وقت المطابقة، ووقتها، ورصيد العملة.
 * «بعد المطابقة» = أي قيد بنفس العملة رقمه أكبر من آخر قيد، يعني حسب وقت الإدخال مش تاريخ الحركة،
 * فالدفعة بتاريخ قديم والتعديل والحذف (قيد عكسي جديد) كلهم بيطلعوا فوق الخط.
 * المطابقة القديمة للدرج كله (نسخة 2، مفتاح بدون عملة) بتنقرا لكل عملة لحد ما تنطابق من جديد.
 *
 * «وقفت هون» (10/12/2026، صورة drawer-last-move v1): نفس المفتاح بنوع stop. م. محمد بيحطه بإيده على حركة
 * بالأدراج اللي إلها كشف (بنك فلسطين، بال باي، جوال باي) بدون فحص رصيد. خط واحد بس: آخر واحد بيغلب.
 *
 * @phpstan-type Cp array{entry_id: int, at: string, bal: float, kind: string}
 */
class DrawerCheckpoint
{
    /** وقت المطابقة بيظهر بتوقيت غزة حتى لو السيرفر على UTC. */
    public const TZ = 'Asia/Hebron';

    public static function key(int $methodId, ?string $code = null): string
    {
        return 'drawer_checkpoint.'.$methodId.($code ? '.'.$code : '');
    }

    /** @return Cp|null */
    public static function get(int $methodId, string $code): ?array
    {
        $raw = AppSetting::get(self::key($methodId, $code));
        $cp = $raw ? json_decode($raw, true) : null;
        if (is_array($cp) && isset($cp['entry_id'], $cp['at'])) {
            return ['entry_id' => (int) $cp['entry_id'], 'at' => $cp['at'], 'bal' => (float) ($cp['bal'] ?? 0), 'kind' => ($cp['kind'] ?? 'match') === 'stop' ? 'stop' : 'match'];
        }
        // نسخة 2: مطابقة للدرج كله
        $raw = AppSetting::get(self::key($methodId));
        $old = $raw ? json_decode($raw, true) : null;
        if (is_array($old) && isset($old['entry_id'], $old['at']) && array_key_exists($code, (array) ($old['bal'] ?? []))) {
            return ['entry_id' => (int) $old['entry_id'], 'at' => $old['at'], 'bal' => (float) $old['bal'][$code], 'kind' => 'match'];
        }

        return null;
    }

    public static function put(int $methodId, string $code, int $entryId, float $bal, string $kind = 'match'): void
    {
        AppSetting::put(self::key($methodId, $code), json_encode([
            'entry_id' => $entryId,
            'at' => now()->toIso8601String(),
            'bal' => round($bal, 2),
            'kind' => $kind,
        ], JSON_UNESCAPED_UNICODE));
    }

    /** الأدراج اللي إلها كشف من المزود: فيها «وقفت هون» ووقت الإضافة. النقدي لا. */
    public static function hasStatement(?string $slug): bool
    {
        return in_array($slug, ['bank', 'palpay', 'jawwal_pay'], true);
    }

    /** مجموع الدرج بهالعملة لحد قيد معيّن (حسب ترتيب الإدخال). */
    public static function balanceUpTo(int $methodId, int $currencyId, int $entryId): float
    {
        return round((float) LedgerEntry::query()->where('payment_method_id', $methodId)->where('currency_id', $currencyId)
            ->where('id', '<=', $entryId)->sum('amount'), 2);
    }

    /**
     * «وقفت هون» على حركة انلغت أو انعدّلت: الخط بينزل لآخر حركة قبلها لسا قائمة.
     * المطابقة («طابقت هون») ما بتتحرك لأنها رصيد اتفحص بوقته.
     *
     * @param  Cp  $cp
     * @return Cp
     */
    public static function effective(int $methodId, int $currencyId, array $cp): array
    {
        if ($cp['kind'] !== 'stop') {
            return $cp;
        }
        $id = $cp['entry_id'];
        while ($id > 0 && LedgerEntry::query()->where('reverses_entry_id', $id)->exists()) {
            $id = (int) LedgerEntry::query()->where('payment_method_id', $methodId)->where('currency_id', $currencyId)
                ->where('id', '<', $id)->where('is_reversal', false)->max('id');
        }
        if ($id !== $cp['entry_id']) {
            $cp['entry_id'] = $id;
            $cp['bal'] = self::balanceUpTo($methodId, $currencyId, $id);
        }

        return $cp;
    }

    public static function at(array $cp): Carbon
    {
        return Carbon::parse($cp['at'])->timezone(self::TZ);
    }

    /** عدد القيود بهالعملة اللي انضافت على الدرج بعد آخر مطابقة إلها. */
    public static function newCount(int $methodId, int $currencyId, ?array $cp): int
    {
        return $cp ? LedgerEntry::query()->where('payment_method_id', $methodId)->where('currency_id', $currencyId)
            ->where('id', '>', $cp['entry_id'])->count() : 0;
    }

    /**
     * تاريخ آخر مطابقة لكل درج ولكل عملة (Y-m-d)، لتنبيه الدفعة بتاريخ أقدم منه.
     *
     * @return array<int, array<int, array{date: string, label: string}>>
     */
    public static function dates(): array
    {
        $codes = Currency::query()->pluck('id', 'code');
        $out = [];
        $rows = AppSetting::query()->where('key', 'like', 'drawer_checkpoint.%')->pluck('value', 'key');
        foreach ($rows as $key => $value) {
            $parts = explode('.', substr($key, strlen('drawer_checkpoint.')));
            $cp = json_decode((string) $value, true);
            // «وقفت هون» مش مطابقة رصيد، فما بتعمل تنبيه الدفعة بتاريخ أقدم.
            if (! is_array($cp) || empty($cp['at']) || ($cp['kind'] ?? 'match') === 'stop') {
                continue;
            }
            $d = Carbon::parse($cp['at'])->timezone(self::TZ);
            $item = ['date' => $d->toDateString(), 'label' => $d->format('j/n/Y')];
            $method = (int) $parts[0];
            if (isset($parts[1])) {
                if (isset($codes[$parts[1]])) {
                    $out[$method][(int) $codes[$parts[1]]] = $item;
                }
            } else {
                foreach (array_keys((array) ($cp['bal'] ?? [])) as $code) {
                    if (isset($codes[$code]) && ! isset($rows[self::key($method, $code)])) {
                        $out[$method][(int) $codes[$code]] = $item;
                    }
                }
            }
        }

        return $out;
    }
}
