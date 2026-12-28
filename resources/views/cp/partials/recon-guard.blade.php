{{-- تنبيه الدفعة القديمة (صورة المطابقة نسخة 2 §5، 6/12/2026): دفعة على درج بتاريخ قبل آخر مطابقة إله
     بتسأل إذا المبلغ كان محسوب بالمطابقة. «آه» ← بتنسجل بدون درج (رصيد الطرف بس)، «لأ» ← بتنسجل عادي على الدرج.
     الصفحة بتعرّف window.cpReconKind() بترجع نوع الحركة المفتوحة. --}}
@php
    $rcDates = \App\Support\DrawerCheckpoint::dates();
    $rcIls = \App\Models\Currency::query()->where('code', 'ILS')->value('id');
@endphp
<div class="cl-sheet tw-sheet" id="rgSheet" hidden>
    <div class="tw-dialog rc-dialog" role="dialog" aria-modal="true" aria-labelledby="rgT">
        <div class="tw-head">
            <h2 id="rgT">دفعة بتاريخ قديم</h2>
            <button type="button" class="tw-x" data-rg="cancel" aria-label="رجوع">@include('cp.partials.bs-icon', ['name' => 'close', 'size' => 18])</button>
        </div>
        <div class="tw-body">
            <p class="rc-sub" id="rgSub"></p>
            <div class="rc-res no" id="rgWarn"></div>
            <button type="button" class="rg-opt on" data-pick="nodrawer"><b>✓ كان محسوب بالمطابقة، سجّلها بدون درج</b><small>رصيده بيتعدّل، والدرج ما بيتغيّر.</small></button>
            <button type="button" class="rg-opt" data-pick="drawer"><b id="rgDrawerT"></b><small>بتنضاف على الدرج وبتنعد من الحركات الجديدة.</small></button>
        </div>
        <div class="tw-foot">
            <button type="button" class="tw-back" data-rg="cancel">رجوع</button>
            <span class="tw-grow"></span>
            <button type="button" class="tw-pri" id="rgGo">حفظ الدفعة</button>
        </div>
    </div>
</div>
<form method="post" action="{{ route('cp.balance-memos.store') }}" id="rgMemo" hidden>
    @csrf
    <input type="hidden" name="party_key"><input type="hidden" name="party_type"><input type="hidden" name="party_id">
    <input type="hidden" name="reason" value="no_drawer"><input type="hidden" name="direction">
    <input type="hidden" name="amount"><input type="hidden" name="currency_id" value="{{ $rcIls }}">
    <input type="hidden" name="memo_date"><input type="hidden" name="notes">
</form>
<script>
(function () {
    const CP = @json((object) $rcDates);
    const ILS = @json((string) $rcIls);
    const IN_KINDS = ['payment', 'take'];
    const OUT_KINDS = ['refund', 'pay', 'give', 'advance'];
    const $ = (id) => document.getElementById(id);
    const form = $('txForm');
    if (!form || !Object.keys(CP).length) return;
    const iso = (p) => p[0] + '-' + String(p[1] + 1).padStart(2, '0') + '-' + String(p[2]).padStart(2, '0');
    let pending = null, pick = 'nodrawer';
    const paintPick = () => document.querySelectorAll('#rgSheet .rg-opt').forEach((b) => b.classList.toggle('on', b.dataset.pick === pick));
    const shut = () => { $('rgSheet').hidden = true; pending = null; };
    form.addEventListener('submit', (e) => {
        if (form.dataset.rgOk === '1') { form.dataset.rgOk = ''; return; }
        const kind = window.cpReconKind ? window.cpReconKind() : null;
        if (!kind || (!IN_KINDS.includes(kind) && !OUT_KINDS.includes(kind))) return;
        const m = form.querySelector('[name="payment_method_id"]'), dEl = $('xDate');
        if (!m || !dEl || !window.cpDate) return;
        // المطابقة لكل عملة لحال (7/12/2026): بنقارن مع مطابقة عملة الدفعة بنفس الدرج.
        const curIn = form.querySelector('[name="currency_id"]');
        const cp = (CP[m.value] || {})[curIn && curIn.value ? curIn.value : ILS];
        const p = cpDate.parse(dEl.value);
        if (!cp || !p || iso(p) >= cp.date) return;
        const save = $('txSave');
        if (save && save.disabled) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        const ils = (() => {
            const a = parseFloat((form.querySelector('[name="amount"]') || {}).value);
            if (a > 0) return a;
            const s = parseFloat((form.querySelector('[name="source_amount"]') || {}).value), r = parseFloat((form.querySelector('[name="exchange_rate"]') || {}).value);
            return s > 0 && r > 0 ? Math.round(s * r * 100) / 100 : 0;
        })();
        const mName = m.tagName === 'SELECT' ? m.options[m.selectedIndex].text : (($('txTitle') || {}).textContent || '').split(' · ').pop();
        pending = { kind, ils, day: dEl.value, mName, cp };
        pick = 'nodrawer'; paintPick();
        $('rgSub').textContent = (ils ? ils.toLocaleString('en-US', { maximumFractionDigits: 2 }) + ' ₪ · ' : '') + mName + ' · تاريخها ' + dEl.value;
        $('rgWarn').innerHTML = '<b>انتبه: آخر مطابقة ل' + mName + ' كانت ' + cp.label + '</b>تاريخ الدفعة قبل المطابقة. يعني إذا المبلغ وصل ' + mName + ' وقتها، فهو محسوب أصلاً بالرصيد اللي طابقته.';
        $('rgDrawerT').textContent = 'لأ، المبلغ ' + (IN_KINDS.includes(kind) ? 'دخل ' : 'طلع من ') + mName + ' هلقيت';
        $('rgSheet').hidden = false;
    }, true);
    $('rgSheet').addEventListener('click', (e) => {
        const o = e.target.closest('.rg-opt');
        if (o) { pick = o.dataset.pick; paintPick(); return; }
        if (e.target.closest('[data-rg="cancel"]') || e.target.id === 'rgSheet') shut();
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !$('rgSheet').hidden) { e.stopPropagation(); shut(); } }, true);
    $('rgGo').addEventListener('click', () => {
        if (!pending) return;
        if (pick === 'drawer') {
            shut(); form.dataset.rgOk = '1'; form.requestSubmit(); return;
        }
        const pk = (form.querySelector('[name="party_key"]') || {}).value || '';
        const [t, id] = pk.split(':');
        if (!t || !id || !pending.ils) { shut(); form.dataset.rgOk = '1'; form.requestSubmit(); return; }
        const notesIn = form.querySelector('[name="notes"]');
        const note = 'دفعة قديمة كانت محسوبة بمطابقة ' + pending.mName + ' ' + pending.cp.label + (notesIn && notesIn.value.trim() ? ' · ' + notesIn.value.trim() : '');
        const F = $('rgMemo');
        F.party_key.value = pk; F.party_type.value = t; F.party_id.value = id;
        F.direction.value = IN_KINDS.includes(pending.kind) ? 'owed_by_us' : 'owed_to_us';
        F.amount.value = pending.ils; F.memo_date.value = pending.day; F.notes.value = note;
        F.submit();
    });
})();
</script>
