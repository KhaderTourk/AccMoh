<?php

namespace App\Support;

use App\Models\Currency;
use App\Models\LedgerEntry;
use App\Models\PaymentMethod;
use Illuminate\Support\Collection;

/**
 * شو لسا بده «وقفت هون» أو مطابقة، لكل عملة بكل درج (صورة drawer-alerts v1، معتمدة 28/12/2026).
 * حساب واحد لكل الشاشات: صفحة الدرج، قائمة الأدراج، ورقم القائمة الجانبية.
 *
 * المطابقة لازمة: في حركات بعد آخر مطابقة (جديدة أو معدّلة أو محذوفة)، أو ما في مطابقة ولا مرة.
 * «وقفت هون» لازمة: في جديد أو محذوف بعد العلامة، أو ما في علامة. وبتهدى إذا العملة مطابقة وما في إشي بعدها.
 * عملة رصيدها صفر وما انعملها ولا علامة ولا مطابقة ما بتنبّه.
 */
class DrawerStatus
{
    /**
     * @param  Collection  $entries  كل قيود الدرج بهالعملة، بدون فلتر فترة
     * @return array{split: array, line: ?array, match: ?array, goneSince: Collection, since: int, used: bool, needsMatch: bool, needsStop: bool, lastId: ?int}
     */
    public static function of(Collection $entries, int $methodId, string $code, MovementHistory $history): array
    {
        $split = $history->split($entries);
        $match = DrawerCheckpoint::get($methodId, $code);
        $line = DrawerCheckpoint::line($split, DrawerCheckpoint::stop($methodId, $code));

        // بعد آخر مطابقة: اللي انضاف أو انعدّل، واللي كان محسوب وانحذف (إلغاؤه بيغيّر الرصيد).
        $goneSince = $match
            ? $split['gone']->filter(fn ($g) => $g->entry->id <= $match['entry_id'] && $g->reversal->id > $match['entry_id'])->values()
            : collect();
        $since = $match ? $split['live']->where('id', '>', $match['entry_id'])->count() + $goneSince->count() : 0;

        $zero = Money::isZero($entries->reduce(fn ($sum, $e) => Money::add($sum, $e->amount), '0'));
        $used = $entries->isNotEmpty() && (! $zero || $line || $match);
        $needsMatch = $used && (! $match || $since > 0);
        $last = $split['live']->sortBy([fn ($a, $b) => [self::day($a), $a->id] <=> [self::day($b), $b->id]])->last();

        return [
            'split' => $split,
            'line' => $line,
            'match' => $match,
            'goneSince' => $goneSince,
            'since' => $since,
            'used' => $used,
            'needsMatch' => $needsMatch,
            'needsStop' => $used && $last && $needsMatch && (! $line || $line['new'] + $line['gone'] > 0),
            'lastId' => $last ? (int) $last->id : null,
        ];
    }

    protected static function day(object $e): string
    {
        return substr($e->occurred_on instanceof \DateTimeInterface ? $e->occurred_on->format('Y-m-d') : (string) $e->occurred_on, 0, 10);
    }

    /** كل قيود الأدراج بأعمدة خفيفة، مجمّعة «درج.عملة». */
    public static function entries(): Collection
    {
        return LedgerEntry::query()->select(['id', 'payment_method_id', 'currency_id', 'occurred_on', 'amount', 'related_type', 'related_id', 'reverses_entry_id'])
            ->toBase()->get()->groupBy(fn ($e) => $e->payment_method_id.'.'.$e->currency_id);
    }

    /** كم عملة بدها وقفة أو مطابقة، بكل الأدراج: رقم القائمة الجانبية. */
    public static function pending(): int
    {
        $entries = self::entries();
        if ($entries->isEmpty()) {
            return 0;
        }
        $history = MovementHistory::load();
        $currencies = Currency::query()->active()->pluck('code', 'id');
        $n = 0;
        foreach (PaymentMethod::query()->active()->pluck('id') as $method) {
            foreach ($currencies as $id => $code) {
                $rows = $entries->get($method.'.'.$id);
                if ($rows) {
                    $s = self::of($rows, (int) $method, $code, $history);
                    $n += $s['needsMatch'] || $s['needsStop'] ? 1 : 0;
                }
            }
        }

        return $n;
    }
}
