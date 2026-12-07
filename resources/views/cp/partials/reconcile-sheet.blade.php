{{-- «طابق الرصيد» (صورة المطابقة نسخة 3، 7/12/2026): كل عملة بتنحفظ لحال. الفاضية ما بتتغيّر، المطابقة بتنحفظ،
     واللي فيها فرق ← «راجع الحركات» أو «سجّل الفرق كتسوية» (نافذة التسوية الموجودة). --}}
<div class="cl-sheet tw-sheet" id="rcSheet" hidden>
    <form class="tw-dialog rc-dialog" method="post" action="{{ route('cp.balances.reconcile', ['method' => $method->id]) }}" role="dialog" aria-modal="true" aria-labelledby="rcT" id="rcForm">
        @csrf
        <div class="tw-head">
            <h2 id="rcT">مطابقة {{ $method->name }}</h2>
            <button type="button" class="tw-x" data-rc-close aria-label="إغلاق">@include('cp.partials.bs-icon', ['name' => 'close', 'size' => 18])</button>
        </div>
        <div class="tw-body">
            <p class="rc-sub">اكتب الموجود بالعملة اللي بدك تطابقها. اللي بتتركها فاضية ما بتتغيّر.</p>
            <div class="rc-grid rc-gh"><span>العملة</span><span>بالنظام</span><span>الموجود معك</span><span></span></div>
            @foreach($cards as $card)
                @php $c = $card['currency']; $rr = collect($recon)->firstWhere('currency.id', $c->id); @endphp
                <div class="rc-grid" data-code="{{ $c->code }}" data-cur="{{ $c->id }}" data-have="{{ $card['amount'] }}" data-new="{{ $rr['new'] ?? 0 }}">
                    <b>{{ \App\Support\DrawerPlaces::curName($c->code, $c->name) }}</b>
                    <span dir="ltr">{{ ($card['amount'] < 0 ? '−' : '').number_format(abs($card['amount']), 2) }}</span>
                    <input name="actual[{{ $c->code }}]" class="tw-in rc-in" inputmode="decimal" dir="ltr" placeholder="فاضي" autocomplete="off" aria-label="الموجود {{ $c->name }}">
                    <span class="rc-st"></span>
                </div>
            @endforeach
            <div class="rc-res ok" id="rcResOk" hidden></div><div class="rc-res no" id="rcResNo" hidden></div>
            @error('actual')<small class="tw-err">{{ $message }}</small>@enderror
        </div>
        <div class="tw-foot">
            <button type="submit" class="tw-pri rc-save" id="rcSave" disabled>حفظ المطابقة</button>
            <button type="button" class="tw-back" id="rcReview" hidden>راجع الحركات</button>
            <button type="button" class="tw-back" id="rcAlt" hidden>سجّل الفرق كتسوية</button>
        </div>
    </form>
    <button type="button" hidden id="rcSettle" data-settle="{{ $method->id }}" data-name="{{ $method->name }}"></button>
</div>

<script>
(function () {
    const $ = (id) => document.getElementById(id);
    const NAME = @json($method->name);
    const fmt = (v) => (v < 0 ? '−' : '') + Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const num = (s) => { const t = String(s || '').replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/,/g, '').replace('٫', '.').trim(); const v = parseFloat(t); return t !== '' && isFinite(v) ? v : NaN; };
    const rows = () => [...document.querySelectorAll('#rcSheet .rc-grid[data-code]')];
    const nm = (r) => r.querySelector('b').textContent.trim();
    const join = (a) => a.length < 2 ? a.join('') : a.slice(0, -1).join('، ') + ' وال' + a[a.length - 1];
    let bad = [];
    function paint() {
        const ok = [];
        bad = [];
        rows().forEach((r) => {
            const inp = r.querySelector('input'), st = r.querySelector('.rc-st'), a = num(inp.value), have = +r.dataset.have;
            if (isNaN(a)) { st.textContent = inp.value.trim() ? '؟' : 'ما بتتغيّر'; st.className = 'rc-st sk'; inp.classList.remove('bad'); return; }
            const d = Math.round((a - have) * 100) / 100;
            const off = Math.abs(d) >= 0.005;
            st.textContent = off ? (d > 0 ? '+' : '−') + fmt(Math.abs(d)) : '✓';
            st.className = 'rc-st ' + (off ? 'no' : 'ok');
            inp.classList.toggle('bad', off);
            if (off) bad.push({ r, a, d }); else ok.push(r);
        });
        const okN = ok.map(nm), newOk = ok.reduce((t, r) => t + (+r.dataset.new || 0), 0);
        $('rcResOk').hidden = !ok.length;
        if (ok.length) $('rcResOk').innerHTML = '<b>✓ ال' + join(okN) + ' مطابق</b>بنحفظ مطابقة ال' + join(okN) + ' هلقيت' + (newOk ? '، والحركات الـ' + newOk + ' بتنزل تحت الخط.' : '.');
        $('rcResNo').hidden = !bad.length;
        const newBad = bad.reduce((t, x) => t + (+x.r.dataset.new || 0), 0);
        if (bad.length) $('rcResNo').innerHTML = '<b>في فرق ' + bad.map((x) => fmt(Math.abs(x.d)) + ' ' + nm(x.r)).join(' و') + '</b>مطابقة ال' + join(bad.map((x) => nm(x.r))) + ' ما بتنحفظ. '
            + (newBad ? 'الغلط غالباً بالحركات الـ' + newBad + ' اللي انضافت أو انعدّلت بعد آخر مطابقة. ' : '') + 'راجعها، أو سجّل الفرق كتسوية.';
        $('rcSave').disabled = !ok.length;
        $('rcSave').textContent = ok.length ? 'احفظ مطابقة ال' + join(okN) : 'حفظ المطابقة';
        $('rcReview').hidden = !bad.length;
        $('rcAlt').hidden = !bad.length;
        if (bad.length) {
            $('rcReview').textContent = 'راجع حركات ال' + nm(bad[0].r);
            $('rcAlt').textContent = 'سجّل فرق ال' + nm(bad[0].r) + ' كتسوية';
        }
    }
    const shut = () => { $('rcSheet').hidden = true; document.body.style.overflow = ''; };
    $('rcOpen').addEventListener('click', () => {
        rows().forEach((r) => { r.querySelector('input').value = ''; });
        paint(); $('rcSheet').hidden = false; document.body.style.overflow = 'hidden';
        setTimeout(() => rows()[0].querySelector('input').focus(), 40);
    });
    $('rcSheet').addEventListener('input', paint);
    $('rcSheet').addEventListener('click', (e) => { if (e.target.closest('[data-rc-close]') || e.target.id === 'rcSheet') shut(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !$('rcSheet').hidden) shut(); });
    $('rcReview').addEventListener('click', () => {
        if (!bad.length) return;
        const u = new URL(location.href); u.searchParams.set('cur', bad[0].r.dataset.code); u.searchParams.delete('from'); u.searchParams.delete('to');
        u.hash = 'rcFresh';
        location.href = u.toString();
    });
    $('rcAlt').addEventListener('click', () => {
        if (!bad.length) return;
        const { r, a } = bad[0];
        shut();
        $('rcSettle').click();
        const b = document.querySelector('#blCurSeg [data-code="' + r.dataset.code + '"]');
        if (b) b.click();
        const inp = document.getElementById('blActual');
        if (inp) { inp.value = String(a); inp.dispatchEvent(new Event('input', { bubbles: true })); }
        const n = document.getElementById('blNotes');
        if (n) setTimeout(() => n.focus(), 60);
    });
    $('rcForm').addEventListener('submit', (e) => {
        if ($('rcSave').disabled) { e.preventDefault(); return; }
        // اللي فيها فرق ما بتنبعت، عشان تنحفظ المطابقة بس
        rows().forEach((r) => { const i = r.querySelector('input'); const a = num(i.value); i.value = isNaN(a) || bad.some((x) => x.r === r) ? '' : String(a); });
    });
    @if($errors->has('actual')) $('rcOpen').click(); @endif
})();
</script>
