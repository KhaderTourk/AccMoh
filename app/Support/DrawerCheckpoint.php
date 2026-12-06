<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\LedgerEntry;
use Illuminate\Support\Carbon;

/**
 * نقطة مطابقة الدرج «طابق الرصيد» (قرار م. محمد 6/12/2026، صورة المطابقة نسخة 2).
 * بتنحفظ بإعدادات النظام كـJSON لكل درج: آخر قيد كان موجود وقت المطابقة، ووقتها، ورصيد كل عملة.
 * «بعد المطابقة» = أي قيد رقمه أكبر من آخر قيد، يعني حسب وقت الإدخال مش تاريخ الحركة،
 * فالدفعة بتاريخ قديم والتعديل والحذف (قيد عكسي جديد) كلهم بيطلعوا فوق الخط.
 *
 * @phpstan-type Cp array{entry_id: int, at: string, bal: array<string, float>}
 */
class DrawerCheckpoint
{
    /** وقت المطابقة بيظهر بتوقيت غزة حتى لو السيرفر على UTC. */
    public const TZ = 'Asia/Hebron';

    public static function key(int $methodId): string
    {
        return 'drawer_checkpoint.'.$methodId;
    }

    /** @return Cp|null */
    public static function get(int $methodId): ?array
    {
        $raw = AppSetting::get(self::key($methodId));
        $cp = $raw ? json_decode($raw, true) : null;

        return is_array($cp) && isset($cp['entry_id'], $cp['at']) ? $cp + ['bal' => []] : null;
    }

    /** @param array<string, float> $bal */
    public static function put(int $methodId, int $entryId, array $bal): void
    {
        AppSetting::put(self::key($methodId), json_encode([
            'entry_id' => $entryId,
            'at' => now()->toIso8601String(),
            'bal' => $bal,
        ], JSON_UNESCAPED_UNICODE));
    }

    public static function at(array $cp): Carbon
    {
        return Carbon::parse($cp['at'])->timezone(self::TZ);
    }

    /** عدد القيود اللي انضافت على الدرج بعد آخر مطابقة. */
    public static function newCount(int $methodId, ?array $cp): int
    {
        return $cp ? LedgerEntry::query()->where('payment_method_id', $methodId)->where('id', '>', $cp['entry_id'])->count() : 0;
    }

    /**
     * تاريخ آخر مطابقة لكل درج (Y-m-d)، لتنبيه الدفعة بتاريخ أقدم منه.
     *
     * @return array<int, array{date: string, label: string}>
     */
    public static function dates(): array
    {
        $out = [];
        foreach (AppSetting::query()->where('key', 'like', 'drawer_checkpoint.%')->get(['key', 'value']) as $row) {
            $cp = json_decode((string) $row->value, true);
            if (! is_array($cp) || empty($cp['at'])) {
                continue;
            }
            $d = Carbon::parse($cp['at'])->timezone(self::TZ);
            $out[(int) substr($row->key, strlen('drawer_checkpoint.'))] = ['date' => $d->toDateString(), 'label' => $d->format('j/n/Y')];
        }

        return $out;
    }
}
