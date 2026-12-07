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
 * @phpstan-type Cp array{entry_id: int, at: string, bal: float}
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
            return ['entry_id' => (int) $cp['entry_id'], 'at' => $cp['at'], 'bal' => (float) ($cp['bal'] ?? 0)];
        }
        // نسخة 2: مطابقة للدرج كله
        $raw = AppSetting::get(self::key($methodId));
        $old = $raw ? json_decode($raw, true) : null;
        if (is_array($old) && isset($old['entry_id'], $old['at']) && array_key_exists($code, (array) ($old['bal'] ?? []))) {
            return ['entry_id' => (int) $old['entry_id'], 'at' => $old['at'], 'bal' => (float) $old['bal'][$code]];
        }

        return null;
    }

    public static function put(int $methodId, string $code, int $entryId, float $bal): void
    {
        AppSetting::put(self::key($methodId, $code), json_encode([
            'entry_id' => $entryId,
            'at' => now()->toIso8601String(),
            'bal' => round($bal, 2),
        ], JSON_UNESCAPED_UNICODE));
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
            if (! is_array($cp) || empty($cp['at'])) {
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
