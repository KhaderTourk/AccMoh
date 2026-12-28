<?php

namespace App\Http\Controllers\Cp;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Person;
use App\Services\Export\PdfExporter;
use App\Services\Finance\PartyPageService;
use App\Support\Money;
use App\Support\PartyStatement;
use App\Support\Phone;
use App\Support\TableSort;
use Illuminate\Http\Request;

class PersonController extends Controller
{
    /**
     * شاشة الأشخاص على قالب الزبائن والموظفين (1/12/2026): كرتين «إلي» و«علي»، تابات بـ«الكل» افتراضي،
     * «متابعة» بالاتجاهين، وعمود «آخر حركة». الرصيد الموجب = عليه (وردي)، السالب = إله عندي (أخضر).
     */
    public function index(Request $request)
    {
        $pages = app(PartyPageService::class);
        $ils = Currency::byCode('ILS');
        $today = \Carbon\CarbonImmutable::today();
        $people = Person::query()->orderBy('name')->get()->map(function (Person $p) use ($pages, $ils, $today) {
            $moves = $pages->movements($p);
            $last = \App\Support\PartyActivity::fromMovements($moves)['last_move'];

            return [
                'id' => $p->id,
                'name' => $p->name,
                'rel' => (string) $p->relationship,
                'phone' => (string) $p->phone,
                'notes' => (string) $p->notes,
                'archived' => ! $p->is_active,
                'ils' => round((float) $moves->where('currency', $ils->code)->sum('delta'), 2),
                'mvDays' => $last ? (int) \Carbon\CarbonImmutable::parse($last)->diffInDays($today) : null,
                'show' => route('cp.persons.show', $p),
                'pdf' => route('cp.persons.export-pdf', $p),
                'update' => route('cp.persons.update', $p),
                'archive' => route('cp.persons.destroy', $p),
                'restore' => route('cp.persons.restore', $p),
            ];
        })->values();

        return view('cp.finance.persons.list', [
            'people' => $people,
            'head' => self::head($people),
            'flash' => (int) $request->query('flash'),
        ]);
    }

    /**
     * كرتين الرأس: «إلي» (اللي عليهم) و«علي» (اللي إلهم عندي). كل كرت: المجموع، آخر حركة أكثر من 30 يوم،
     * أكثر من 2000 ₪، وأكبر رصيد. الرصيد لحد 10 ₪ مسدّد (قرار 9/11/2026).
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $people
     * @return array<string, array<string, mixed>>
     */
    public static function head($people): array
    {
        $small = 10;
        $live = $people->where('archived', false);
        $card = function ($list) {
            $abs = fn ($r) => abs($r['ils']);
            $late = $list->filter(fn ($r) => $r['mvDays'] !== null && $r['mvDays'] > 30);
            $big = $list->filter(fn ($r) => abs($r['ils']) > 2000);
            $top = $list->sortByDesc($abs)->first();
            $one = fn ($l) => $l->count() === 1 ? ['name' => $l->first()['name'], 'show' => $l->first()['show']] : null;

            return [
                'total' => round($list->sum($abs), 2),
                'count' => $list->count(),
                'late' => round($late->sum($abs), 2), 'lateCount' => $late->count(), 'lateOne' => $one($late),
                'big' => round($big->sum($abs), 2), 'bigCount' => $big->count(), 'bigOne' => $one($big),
                'top' => $top ? ['amount' => abs($top['ils']), 'name' => $top['name'], 'show' => $top['show']] : null,
            ];
        };

        return [
            'owe' => $card($live->filter(fn ($r) => $r['ils'] > $small)),
            'due' => $card($live->filter(fn ($r) => $r['ils'] < -$small)),
        ];
    }

    public function create()
    {
        return view('cp.finance.persons.form', ['member' => new Person(['is_active' => true])]);
    }

    public function store(Request $request)
    {
        $member = Person::query()->create($this->validated($request) + ['is_active' => true]);

        if ($request->input('return') === 'list') {
            return redirect()->route('cp.persons.index', ['flash' => $member->id])->with('success', 'تم إضافة الشخص.');
        }

        return redirect()->route('cp.persons.show', $member)->with('success', 'تم إضافة الشخص.');
    }

    public function show(Person $person)
    {
        $pages = app(PartyPageService::class);
        return view('cp.finance.parties.show', [
            'party' => self::profile(),
            'model' => $person,
            'title' => $person->name,
            'subtitle' => trim(implode(' · ', array_filter([$person->relationship, $person->phone]))),
            'movements' => $pages->movements($person),
            'lookups' => [
                'currencies' => Currency::query()->active()->get(['id', 'code', 'symbol', 'name']),
                'methods' => \App\Models\PaymentMethod::query()->active()->get(['id', 'name']),
                'fundId' => \App\Models\Fund::family()->id,
                'salary' => null,
                'partyKey' => 'person:'.$person->id,
                'targets' => $pages->transferTargets($person),
                'ilsId' => Currency::byCode('ILS')->id,
                'rates' => Currency::query()->active()->get(['id', 'code'])
                    ->mapWithKeys(fn ($c) => [$c->id => \App\Support\Rates::today()[$c->code] ?? null])->filter(),
            ],
            'urls' => [
                'give' => route('cp.payments.store', ['outgoing']),
                'take' => route('cp.payments.store', ['incoming']),
                'goods' => route('cp.client-goods-takes.store'),
                'memo' => route('cp.balance-memos.store'),
                'transfer' => route('cp.balance-memos.transfer.store'),
                'pdf' => route('cp.persons.export-pdf', $person),
                'index' => route('cp.persons.index'),
                'edit' => route('cp.persons.index', ['edit' => $person->id, 'back' => 'show']),
                'archive' => $person->is_active ? route('cp.persons.destroy', $person) : route('cp.persons.restore', $person),
            ],
        ]);
    }

    public function exportPdf(Request $request, Person $person, PdfExporter $pdf)
    {
        $pages = app(PartyPageService::class);
        $data = PartyStatement::data($request, self::profile(), $person->name,
            trim(implode(' · ', array_filter([$person->relationship, $person->phone]))), $pages->movements($person));

        return $pdf->download(
            'cp.finance.parties.print',
            $data,
            \App\Support\StatementFilename::make($person->name, $data['from'], $data['to'], array_column($data['rows'], 'date'))
        );
    }

    public function edit(Person $person)
    {
        return view('cp.finance.persons.form', ['member' => $person]);
    }

    public function update(Request $request, Person $person)
    {
        $person->update($this->validated($request));

        if ($request->input('return') === 'list') {
            return redirect()->route('cp.persons.index', ['flash' => $person->id])->with('success', 'انحفظ التعديل.');
        }
        if ($request->input('return') === 'show') {
            return redirect()->route('cp.persons.show', $person)->with('success', 'انحفظ التعديل.');
        }

        return redirect()->route('cp.persons.show', $person)->with('success', 'تم التحديث.');
    }

    public function destroy(Person $person)
    {
        $person->update(['is_active' => false]);

        return redirect()->route('cp.persons.index')
            ->with('success', 'انأرشف، وبتلاقيه مع كل حركاته بتاب «مؤرشف».');
    }

    public function restore(Person $person)
    {
        $person->update(['is_active' => true]);

        return redirect()->route('cp.persons.index', ['flash' => $person->id])->with('success', 'رجع للقائمة.');
    }

    /** @return array<string, mixed> */
    public static function profile(): array
    {
        return [
            'kind' => 'person',
            'noun' => 'شخص',
            'plural' => 'الأشخاص',
            'pos' => 'عليه', 'neg' => 'إله',
            // مدين = عليه، دائن = إله (قرار 11/11/2026، زي الكشوفات)
            'g1' => 'مدين · عليه', 'g2' => 'دائن · إله',
            'detail' => 'الصلة',
            'legal' => false,
        ];
    }

    protected function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'relationship' => ['nullable', 'string', 'max:100'],
            'phone' => Phone::rules(),
            'notes' => ['nullable', 'string'],
        ], ['phone.regex' => Phone::message()]);
        if ($request->has('detail')) {
            $data['relationship'] = $request->input('detail');
        }
        if ($request->has('is_active')) {
            $data['is_active'] = $request->boolean('is_active');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    protected function showPayload(Person $person): array
    {
        $person->load([
            'cashPayments' => fn ($q) => $q->active()->with(['currency', 'fxCurrency', 'paymentMethod', 'fund'])
                ->orderByDesc('occurred_on')
                ->orderByDesc('id'),
            'goodsTakes' => fn ($q) => $q->with(['currency', 'fxCurrency'])
                ->orderByDesc('taken_on')
                ->orderByDesc('id'),
            'balanceMemos' => fn ($q) => $q->with('currency')
                ->orderByDesc('memo_date')
                ->orderByDesc('id'),
        ]);

        return [
            'member' => $person,
            'currencies' => Currency::query()->active()->get(),
            'exportedAt' => format_date(now(), true),
            'title' => $person->name,
            'subtitle' => trim(implode(' · ', array_filter([$person->relationship, $person->phone]))),
        ];
    }
}
