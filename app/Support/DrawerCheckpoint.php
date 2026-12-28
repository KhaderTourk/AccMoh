<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Currency;
use App\Models\LedgerEntry;
use App\Models\PaymentMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * نقطتين لكل عملة بكل درج، وكل وحدة محفوظة لحالها (صورة drawer-stop-currency v1، معتمدة 28/12/2026):
 *
 * 1) المطابقة «طابقت»: مفتاح drawer_checkpoint.{درج}.{عملة}. آخر قيد كان موجود وقت المطابقة، ووقتها، ورصيد العملة.
 *    «بعد المطابقة» = قيد رقمه أكبر، يعني حسب وقت الإدخال مش تاريخ الحركة.
 * 2) «وقفت هون»: مفتاح drawer_stop.{درج}.{عملة}. الحركة اللي م. محمد اختارها، وآخر قيد كان موجود وقتها.
 *    الخط بيجي فوق هالحركة بالزبط بترتيب الدفتر (التاريخ وبعده وقت الإضافة).
 *
 * قراءة القديم بدون ترحيل: مطابقة الدرج كله (بدون عملة، 6/12)، و«وقفت هون» اللي كانت بنفس مفتاح المطابقة (kind=stop، 10/12).
 *
 * @phpstan-type Match array{entry_id: int, at: string, bal: float}
 * @phpstan-type Stop array{entry_id: int, last_id: int, at: string}
 */
class DrawerCheckpoint
{
    /** وقت المطابقة بيظهر بتوقيت غزة حتى لو السيرفر على UTC. */
    public const TZ = 'Asia/Hebron';

    public static function key(int $methodId, ?string $code = null): string
    {
        return 'drawer_checkpoint.'.$methodId.($code ? '.'.$code : '');
    }

    public static function stopKey(int $methodId, string $code): string
    {
        return 'drawer_stop.'.$methodId.'.'.$code;
    }

    /** @return array<string, mixed>|null */
    protected static function read(string $key): ?array
    {
        $v = json_decode((string) AppSetting::get($key), true);

        return is_array($v) && isset($v['entry_id'], $v['at']) ? $v : null;
    }

    /** آخر مطابقة للعملة. @return Match|null */
    public static function get(int $methodId, string $code): ?array
    {
        $cp = self::read(self::key($methodId, $code));
        if ($cp && ($cp['kind'] ?? 'match') !== 'stop') {
            return ['entry_id' => (int) $cp['entry_id'], 'at' => $cp['at'], 'bal' => (float) ($cp['bal'] ?? 0)];
        }
        // نسخة 2: مطابقة للدرج كله
        $old = self::read(self::key($methodId));
        if ($old && array_key_exists($code, (array) ($old['bal'] ?? []))) {
            return ['entry_id' => (int) $old['entry_id'], 'at' => $old['at'], 'bal' => (float) $old['bal'][$code]];
        }

        return null;
    }

    public static function put(int $methodId, string $code, int $entryId, float $bal): void
    {
        // علامة «وقفت هون» قديمة بنفس المفتاح: بننقلها لمفتاحها قبل ما المطابقة تكتب مكانها.
        if ($stop = self::stop($methodId, $code)) {
            self::writeStop($methodId, $code, $stop);
        }
        AppSetting::put(self::key($methodId, $code), json_encode([
            'entry_id' => $entryId,
            'at' => now()->toIso8601String(),
            'bal' => round($bal, 2),
        ], JSON_UNESCAPED_UNICODE));
    }

    /** علامة «وقفت هون» للعملة. @return Stop|null */
    public static function stop(int $methodId, string $code): ?array
    {
        $s = self::read(self::stopKey($methodId, $code));
        if (! $s) {
            $s = self::read(self::key($methodId, $code));
            if (($s['kind'] ?? '') !== 'stop') {
                return null;
            }
        }

        return ['entry_id' => (int) $s['entry_id'], 'last_id' => (int) ($s['last_id'] ?? $s['entry_id']), 'at' => $s['at']];
    }

    public static function putStop(int $methodId, string $code, LedgerEntry $entry): void
    {
        self::writeStop($methodId, $code, [
            'entry_id' => $entry->id,
            'last_id' => (int) LedgerEntry::query()->where('payment_method_id', $methodId)->where('currency_id', $entry->currency_id)->max('id'),
            'at' => now()->toIso8601String(),
        ]);
    }

    /** @param  Stop  $stop */
    protected static function writeStop(int $methodId, string $code, array $stop): void
    {
        AppSetting::put(self::stopKey($methodId, $code), json_encode($stop));
    }

    /** تعديل الحركة اللي عليها العلامة بيعمل قيد جديد مكانها: العلامة بتنتقل معه إذا ضل بنفس الدرج والعملة. */
    public static function follow(string $oldGroup, string $newGroup): void
    {
        $new = LedgerEntry::query()->where('group_id', $newGroup)->where('is_reversal', false)->with('currency')->get();
        foreach (LedgerEntry::query()->where('group_id', $oldGroup)->where('is_reversal', false)->with('currency')->get() as $old) {
            $stop = self::stop((int) $old->payment_method_id, $old->currency->code);
            $to = $new->first(fn ($e) => $e->payment_method_id === $old->payment_method_id && $e->currency_id === $old->currency_id);
            if ($stop && $to && $stop['entry_id'] === $old->id) {
                self::writeStop((int) $old->payment_method_id, $old->currency->code, ['entry_id' => $to->id] + $stop);
            }
        }
    }

    /**
     * وين الخط، وشو الجديد بعده. $split من MovementHistory::split: الحركات القائمة بس، بدون الملغي والنسخ القديمة.
     * الحركة اللي عليها العلامة إذا انحذفت، الخط بينزل للي قبلها بالدفتر.
     * above: فوق الخط. late: انضافت بعد العلامة بس تاريخها أقدم، فمكانها تحت الخط. التعديل ما بينعد حركة جديدة.
     * gone: حركات كانت موجودة وقت العلامة وانحذفت أو انتقلت بعدها.
     *
     * @param  array{live: Collection, gone: Collection, roots: array<int, int>}  $split
     * @param  Stop|null  $stop
     * @return array{id: int, date: ?string, above: array<int, true>, late: array<int, true>, new: int, gone: int}|null
     */
    public static function line(array $split, ?array $stop): ?array
    {
        if (! $stop) {
            return null;
        }
        $day = fn ($e) => substr((string) ($e->occurred_on instanceof \DateTimeInterface ? $e->occurred_on->format('Y-m-d') : $e->occurred_on), 0, 10);
        $sorted = $split['live']->sortBy([fn ($a, $b) => [$day($a), $a->id] <=> [$day($b), $b->id]])->values();
        $i = $sorted->search(fn ($e) => (int) $e->id === $stop['entry_id']);
        if ($i === false) {
            $dead = $split['gone']->first(fn ($g) => (int) $g->entry->id === $stop['entry_id'])?->entry;
            if (! $dead) {
                return null;
            }
            $i = $sorted->filter(fn ($e) => [$day($e), $e->id] < [$day($dead), $dead->id])->count() - 1;
        }
        $above = $late = [];
        foreach ($sorted as $k => $e) {
            if ($k > $i) {
                $above[(int) $e->id] = true;
            } elseif ($k < $i && ($split['roots'][$e->id] ?? $e->id) > $stop['last_id']) {
                $late[(int) $e->id] = true;
            }
        }

        return ['id' => $i >= 0 ? (int) $sorted[$i]->id : 0, 'date' => $i >= 0 ? $day($sorted[$i]) : null, 'above' => $above, 'late' => $late,
            'new' => count($above) + count($late),
            'gone' => $split['gone']->filter(fn ($g) => $g->entry->id <= $stop['last_id'] && $g->reversal->id > $stop['last_id'] && $g->entry->id !== $stop['entry_id'])->count()];
    }

    public static function at(array $cp): Carbon
    {
        return Carbon::parse($cp['at'])->timezone(self::TZ);
    }

    /**
     * تاريخ آخر مطابقة لكل درج ولكل عملة (Y-m-d)، لتنبيه الدفعة بتاريخ أقدم منه.
     *
     * @return array<int, array<int, array{date: string, label: string}>>
     */
    public static function dates(): array
    {
        $codes = Currency::query()->pluck('code', 'id');
        $out = [];
        foreach (PaymentMethod::query()->pluck('id') as $method) {
            foreach ($codes as $id => $code) {
                if ($cp = self::get((int) $method, $code)) {
                    $d = self::at($cp);
                    $out[(int) $method][(int) $id] = ['date' => $d->toDateString(), 'label' => $d->format('j/n/Y')];
                }
            }
        }

        return $out;
    }
}
