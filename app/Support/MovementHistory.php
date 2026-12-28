<?php

namespace App\Support;

use App\Models\CashPayment;
use App\Models\Currency;
use App\Models\FinancialAuditLog;
use App\Models\LedgerEntry;
use App\Models\PaymentMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * الحركة المعدّلة بسطر واحد (صورة edited-movement v1، معتمدة 28/12/2026).
 * التعديل بالدفتر = قيد قديم + قيد عكسي + قيد جديد، وكلهم بيضلوا محفوظين. بالعرض: آخر نسخة بس، والنسخ القديمة مربوطة فيها.
 *
 * الربط «هالدفعة بدل هديك»: بسجل التدقيق، action=updated و payload.replaces (من 28/12/2026).
 * التعديلات الأقدم: بنربطها بس إذا «reversed» و«created» سطرين ورا بعض بالسجل، لنفس المستخدم والطرف وبنفس الثانية. غير هيك ما بنخمّن.
 */
class MovementHistory
{
    /** @param  array<int, int>  $prev  الدفعة الجديدة => اللي حلّت محلها */
    protected function __construct(protected array $prev) {}

    public static function load(): self
    {
        $prev = $guess = [];
        $last = null;
        $linked = false;
        $logs = FinancialAuditLog::query()->where('entity_type', CashPayment::class)
            ->whereIn('action', ['created', 'reversed', 'updated'])->orderBy('id')
            ->get(['id', 'user_id', 'action', 'entity_id', 'payload', 'created_at']);
        foreach ($logs as $log) {
            $id = (int) $log->entity_id;
            $old = (int) ($log->payload['replaces'] ?? 0);
            if ($log->action === 'updated' && $old) {
                $prev[$id] = $old;
                $linked = true; // من هون وطالع كل تعديل مسجّل، فما في داعي للربط بالوقت
            } elseif (! $linked && $log->action === 'created' && $last && $last->action === 'reversed' && $log->id === $last->id + 1
                && $log->user_id === $last->user_id && $log->created_at?->timestamp === $last->created_at?->timestamp) {
                $guess[$id] = (int) $last->entity_id;
            }
            $last = $log;
        }
        if ($guess) {
            // نفس الطرف ونفس الاتجاه كمان، عشان حذف وإضافة بعملية مزامنة وحدة ما ينحسبوا تعديل.
            $p = CashPayment::query()->whereKey(array_merge(array_keys($guess), array_values($guess)))->get(['id', 'direction', 'party_type', 'party_id'])->keyBy('id');
            foreach ($guess as $new => $old) {
                $a = $p->get($new);
                $b = $p->get($old);
                if (! isset($prev[$new]) && $a && $b && $a->direction === $b->direction && $a->party_type === $b->party_type && $a->party_id === $b->party_id) {
                    $prev[$new] = $old;
                }
            }
        }

        return new self($prev);
    }

    /** بيتسجّل مع كل تعديل دفعة. */
    public static function record(CashPayment $new, CashPayment $old): void
    {
        FinancialAuditLog::record('updated', $new, ['replaces' => $old->id]);
    }

    protected static function paymentId(object $e): ?int
    {
        return $e->related_type === CashPayment::class || $e->related_type === (new CashPayment)->getMorphClass() ? (int) $e->related_id : null;
    }

    /** أرقام الدفعات من الحالية للأصلية. @return list<int> */
    protected function chain(int $paymentId): array
    {
        $ids = [$paymentId];
        while (($p = $this->prev[end($ids)] ?? null) && ! in_array($p, $ids, true)) {
            $ids[] = $p;
        }

        return $ids;
    }

    /**
     * بيفصل قيود درج وعملة وحدة: القائمة (live) عن الملغية. القيد وعكسه ما بينخفوا إلا إذا مجموعهم صفر بنفس القائمة،
     * فرصيد الدرج بعد الإخفاء هو نفسه دايماً.
     *
     * @return array{live: Collection, gone: Collection, roots: array<int, int>}
     *   gone: [{entry, reversal, moved}] المحذوفة، أو اللي انتقلت بالتعديل لدرج أو عملة ثانية (moved = رقم الدفعة الجديدة).
     *   roots: قيد قائم معدّل => رقم أول قيد إله، عشان التعديل ما ينعد «حركة جديدة».
     */
    public function split(Collection $entries): array
    {
        $byId = $entries->keyBy('id');
        $dead = [];
        $pairs = [];
        foreach ($entries as $r) {
            $o = $r->reverses_entry_id ? $byId->get($r->reverses_entry_id) : null;
            if ($o && ! isset($dead[$o->id]) && Money::isZero(Money::add($o->amount, $r->amount))) {
                $dead[$o->id] = $dead[$r->id] = true;
                $pairs[] = [$o, $r];
            }
        }
        $live = $entries->reject(fn ($e) => isset($dead[$e->id]))->values();

        $here = $first = [];
        foreach ($entries as $e) {
            if (! $e->reverses_entry_id && ($p = self::paymentId($e))) {
                $here[$p] = true;
                $first[$p] = min($first[$p] ?? PHP_INT_MAX, (int) $e->id);
            }
        }
        $roots = [];
        foreach ($live as $e) {
            if (($p = self::paymentId($e)) && isset($this->prev[$p])) {
                foreach ($this->chain($p) as $id) {
                    $roots[(int) $e->id] = min($roots[(int) $e->id] ?? (int) $e->id, $first[$id] ?? PHP_INT_MAX);
                }
            }
        }
        $next = array_flip($this->prev);
        $gone = collect($pairs)->map(function ($pair) use ($next, $here) {
            $p = self::paymentId($pair[0]);
            $to = $p ? ($next[$p] ?? null) : null;

            return $to && isset($here[$to]) ? null : (object) ['entry' => $pair[0], 'reversal' => $pair[1], 'moved' => $to];
        })->filter()->values();

        return ['live' => $live, 'gone' => $gone, 'roots' => $roots];
    }

    /**
     * نسخ الحركة من الحالية للأصلية: متى، شو تغيّر، والمبلغ قبل وبعد.
     *
     * @param  Collection<int, LedgerEntry>  $entries
     * @return array<int, array{added: Carbon, items: list<array{label: string, at: Carbon, first: bool, changes: list<string>, from: ?string, to: string}>}>
     */
    public function versions(Collection $entries): array
    {
        $chains = [];
        foreach ($entries as $e) {
            if (($p = self::paymentId($e)) && isset($this->prev[$p])) {
                $chains[(int) $e->id] = $this->chain($p);
            }
        }
        if (! $chains) {
            return [];
        }
        $payments = CashPayment::query()->whereKey(collect($chains)->flatten()->unique()->all())->get()->keyBy('id');
        $methods = PaymentMethod::query()->pluck('name', 'id');
        $currencies = Currency::query()->get()->keyBy('id');
        $amount = function (CashPayment $p) use ($currencies) {
            $fx = $p->fx_currency_id && $p->source_amount !== null;
            $sign = $p->direction === \App\Enums\PaymentDirection::Outgoing ? '−' : '+';

            return $sign.$currencies[$fx ? $p->fx_currency_id : $p->currency_id]->format($fx ? $p->source_amount : $p->amount);
        };
        $day = fn (CashPayment $p) => $p->occurred_on->format('j/n');

        $out = [];
        foreach ($chains as $entryId => $ids) {
            $list = collect($ids)->map(fn ($id) => $payments->get($id))->filter()->values();
            if ($list->count() < 2) {
                continue;
            }
            $n = $list->count();
            $items = [];
            foreach ($list as $i => $p) {
                $old = $list->get($i + 1);
                $changes = [];
                if ($old) {
                    if ($amount($old) !== $amount($p)) {
                        $changes[] = 'المبلغ';
                    }
                    if ($day($old) !== $day($p) || $old->occurred_on->year !== $p->occurred_on->year) {
                        $changes[] = 'التاريخ من '.$old->occurred_on->format('j/n/Y').' ل '.$p->occurred_on->format('j/n/Y');
                    }
                    if ($old->payment_method_id !== $p->payment_method_id) {
                        $changes[] = 'الدرج من '.($methods[$old->payment_method_id] ?? '—').' ل '.($methods[$p->payment_method_id] ?? '—');
                    }
                    if (trim((string) $old->notes) !== trim((string) $p->notes)) {
                        $changes[] = filled($old->notes) ? 'الملاحظة، وكانت «'.$old->notes.'»' : 'انضافت ملاحظة';
                    }
                    if ($old->name !== $p->name) {
                        $changes[] = 'الاسم، وكان «'.$old->name.'»';
                    }
                }
                $items[] = [
                    'label' => $i === 0 ? 'الحالية' : ($old ? 'تعديل '.($n - 1 - $i) : 'الأصلية'),
                    'at' => $p->created_at->copy()->timezone(DrawerCheckpoint::TZ),
                    'first' => ! $old,
                    'changes' => $changes,
                    'from' => $old && $amount($old) !== $amount($p) ? $amount($old) : null,
                    'to' => $amount($p),
                ];
            }
            $out[$entryId] = ['added' => $list->last()->created_at, 'items' => $items];
        }

        return $out;
    }

    /** اسم الدرج اللي انتقلت عليه الحركة بآخر تعديل، أو null إذا انحذفت بالآخر. */
    public function movedTo(?int $paymentId): ?string
    {
        $next = array_flip($this->prev);
        $seen = [];
        while ($paymentId && isset($next[$paymentId]) && ! isset($seen[$paymentId])) {
            $seen[$paymentId] = true;
            $paymentId = $next[$paymentId];
        }
        $p = $paymentId ? CashPayment::query()->find($paymentId) : null;
        if (! $p || $p->is_reversed) {
            return null;
        }
        $cur = Currency::query()->find($p->fx_currency_id && $p->source_amount !== null ? $p->fx_currency_id : $p->currency_id);

        return PaymentMethod::query()->whereKey($p->payment_method_id)->value('name').' · '.DrawerPlaces::curName($cur->code, $cur->name);
    }
}
