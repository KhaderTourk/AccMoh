{{-- «طابق الرصيد» (صورة المطابقة نسخة 2، 6/12/2026): بالنظام / الموجود معك لكل عملة.
     مطابق ← «حفظ المطابقة» بالأخضر. في فرق ← «راجع الحركات» و«سجّل الفرق كتسوية» (نافذة التسوية الموجودة). --}}
<div class="cl-sheet tw-sheet" id="rcSheet" hidden>
    <form class="tw-dialog rc-dialog" method="post" action="{{ route('cp.balances.reconcile', ['method' => $method->id]) }}" role="dialog" aria-modal="true" aria-labelledby="rcT" id="rcForm">
        @csrf
        <div class="tw-head">
            <h2 id="rcT">مطابقة {{ $method->name }}</h2>
            <button type="button" class="tw-x" data-rc-close aria-label="إغلاق">@include('cp.partials.bs-icon', ['name' => 'close', 'size' => 18])</button>
        </div>
        <div class="tw-body">
            <p class="rc-sub">اكتب الموجود فعلاً بالدرج هلقيت.</p>
            <div class="rc-grid rc-gh"><span>العملة</span><span>بالنظام</span><span>الموجود معك</span><span></span></div>
            @foreach($cards as $card)
                @php $c = $card['currency']; $zero = abs($card['amount']) < 0.005; @endphp
                <div class="rc-grid" data-code="{{ $c->code }}" data-cur="{{ $c->id }}" data-have="{{ $card['amount'] }}">
                    <b>{{ \App\Support\DrawerPlaces::curName($c->code, $c->name) }}</b>
                    <span dir="ltr">{{ ($card['amount'] < 0 ? '−' : '').number_format(abs($card['amount']), 2) }}</span>
                    <input name="actual[{{ $c->code }}]" class="tw-in rc-in" inputmode="decimal" dir="ltr" placeholder="0.00" autocomplete="off" value="{{ $zero ? '0' : '' }}" aria-label="الموجود {{ $c->name }}">
                    <span class="rc-st"></span>
                </div>
            @endforeach
            <div class="rc-res" id="rcRes" hidden></div>
            @error('actual')<small class="tw-err">{{ $message }}</small>@enderror
        </div>
        <div class="tw-foot">
            <button type="button" class="tw-back" id="rcAlt" hidden>سجّل الفرق كتسوية</button>
            <span class="tw-grow"></span>
            <button type="button" class="tw-pri" id="rcReview" hidden>راجع الحركات</button>
            <button type="submit" class="tw-pri rc-save" id="rcSave" disabled>حفظ المطابقة</button>
        </div>
    </form>
    <button type="button" hidden id="rcSettle" data-settle="{{ $method->id }}" data-name="{{ $method->name }}"></button>
</div>

<script>
(function () {
    const $ = (id) => document.getElementById(id);
    const NEW = @json($newCount);
    const NAME = @json($method->name);
    const fmt = (v) => (v < 0 ? '−' : '') + Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const num = (s) => { const t = String(s || '').replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/,/g, '').replace('٫', '.').trim(); const v = parseFloat(t); return t !== '' && isFinite(v) ? v : NaN; };
    const rows = () => [...document.querySelectorAll('#rcSheet .rc-grid[data-code]')];
    let firstDiff = null;
    function paint() {
        let all = true, diffs = [];
        firstDiff = null;
        rows().forEach((r) => {
            const a = num(r.querySelector('input').value), have = +r.dataset.have, st = r.querySelector('.rc-st'), inp = r.querySelector('input');
            if (isNaN(a)) { all = false; st.textContent = ''; st.className = 'rc-st'; inp.classList.remove('bad'); return; }
            const d = Math.round((a - have) * 100) / 100;
            const bad = Math.abs(d) >= 0.005;
            st.textContent = bad ? (d > 0 ? '+' : '−') + fmt(Math.abs(d)) : '✓';
            st.className = 'rc-st ' + (bad ? 'no' : 'ok');
            inp.classList.toggle('bad', bad);
            if (bad) { diffs.push(fmt(Math.abs(d)) + ' ' + r.querySelector('b').textContent); if (!firstDiff) firstDiff = { r, a }; }
        });
        const res = $('rcRes');
        if (!all) { res.hidden = true; $('rcSave').hidden = false; $('rcSave').disabled = true; $('rcReview').hidden = true; $('rcAlt').hidden = true; return; }
        res.hidden = false;
        if (!diffs.length) {
            res.className = 'rc-res ok';
            res.innerHTML = '<b>✓ الرصيد مطابق</b>بنحفظ نقطة مطابقة هلقيت' + (NEW ? '، والحركات الـ' + NEW + ' بتنزل تحت الخط.' : '.');
            $('rcSave').hidden = false; $('rcSave').disabled = false; $('rcReview').hidden = true; $('rcAlt').hidden = true;
        } else {
            res.className = 'rc-res no';
            res.innerHTML = '<b>في فرق ' + diffs.join(' و') + '</b>'
                + (NEW ? 'الغلط غالباً بالحركات الـ' + NEW + ' اللي انضافت أو انعدّلت بعد آخر مطابقة. راجعها قبل ما تسجّل أي تسوية.' : 'راجع آخر الحركات قبل ما تسجّل أي تسوية.');
            $('rcSave').hidden = true; $('rcReview').hidden = false; $('rcAlt').hidden = false;
            $('rcReview').textContent = NEW ? 'راجع الحركات الـ' + NEW : 'راجع الحركات';
        }
    }
    const shut = () => { $('rcSheet').hidden = true; document.body.style.overflow = ''; };
    $('rcOpen').addEventListener('click', () => {
        rows().forEach((r) => { r.querySelector('input').value = Math.abs(+r.dataset.have) < 0.005 ? '0' : ''; });
        paint(); $('rcSheet').hidden = false; document.body.style.overflow = 'hidden';
        setTimeout(() => { const f = rows().map((r) => r.querySelector('input')).find((i) => i.value === '') || rows()[0].querySelector('input'); f.focus(); }, 40);
    });
    $('rcSheet').addEventListener('input', paint);
    $('rcSheet').addEventListener('click', (e) => { if (e.target.closest('[data-rc-close]') || e.target.id === 'rcSheet') shut(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !$('rcSheet').hidden) shut(); });
    $('rcReview').addEventListener('click', () => {
        shut();
        const t = $('rcFresh') || document.querySelector('.bl-led');
        if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
    $('rcAlt').addEventListener('click', () => {
        if (!firstDiff) return;
        const { r, a } = firstDiff;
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
        if ($('rcSave').disabled || $('rcSave').hidden) { e.preventDefault(); return; }
        rows().forEach((r) => { const i = r.querySelector('input'); i.value = String(num(i.value)); });
    });
    @if($errors->has('actual')) $('rcOpen').click(); @endif
})();
</script>
