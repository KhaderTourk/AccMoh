{{--
    فلتر الفترة الموحّد (تسليم 1/11 §13): زر بأيقونة تقويم واسم الفترة، وقائمة فيها الفترات الجاهزة،
    وتحتها «من» و«لغاية» كحقول نص بصيغة يوم/شهر/سنة مع زر تقويم (مش حقل تاريخ المتصفح).
    الصفحة بتعبّي #csPresets وبتقرأ القيم بـ cpPeriod.iso(input) اللي بترجع YYYY-MM-DD.
--}}
<div class="cs-range">
    <button type="button" class="cs-range-btn" id="csRangeBtn"><span class="material-symbols-outlined">calendar_month</span><span id="csRangeTxt">كل الوقت</span></button>
    <div class="cl-menu cs-range-menu" id="csRangeMenu" role="dialog" aria-label="الفترة" hidden>
        <div id="csPresets"></div>
        <hr>
        <div class="cs-custom">
            @foreach (['csFrom' => 'من', 'csTo' => 'لغاية'] as $pid => $plabel)
                <label class="cs-pf-row"><span>{{ $plabel }}</span>
                    {{-- تقويم براند الموحّد (قرار 10/12/2026) بدل تقويم الجهاز --}}
                    <span class="cp-date">
                        <input id="{{ $pid }}" data-cp-date data-today="{{ \App\Support\DateRange::display(now()) }}" inputmode="numeric" dir="ltr" placeholder="يوم/شهر/سنة" autocomplete="off" aria-label="{{ $plabel }}">
                        <button type="button" class="cp-date-cal" data-cp-cal aria-label="تقويم {{ $plabel }}"><span class="material-symbols-outlined">calendar_month</span></button>
                    </span>
                </label>
            @endforeach
            <button type="button" class="cp-btn cp-btn-primary" id="csApply" disabled>تطبيق</button>
        </div>
    </div>
</div>
@once
<script>
window.cpPeriod = window.cpPeriod || (function () {
    function iso(el) {
        var m = String(el && el.value || '').trim().match(/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/);
        if (!m) return '';
        var d = +m[1], mo = +m[2], y = +m[3];
        var dt = new Date(y, mo - 1, d);
        if (dt.getFullYear() !== y || dt.getMonth() !== mo - 1 || dt.getDate() !== d) return '';
        return y + '-' + String(mo).padStart(2, '0') + '-' + String(d).padStart(2, '0');
    }
    function label(isoDay) { if (!isoDay) return ''; var p = isoDay.split('-').map(Number); return p[2] + '/' + p[1] + '/' + p[0]; }
    function wire() {
        var from = document.getElementById('csFrom'), to = document.getElementById('csTo'), apply = document.getElementById('csApply');
        if (!from || from.dataset.wired) return; from.dataset.wired = '1';
        var check = function () { apply.disabled = !(iso(from) || iso(to)); };
        [from, to].forEach(function (el) { el.addEventListener('input', check); });
        check();
    }
    document.addEventListener('DOMContentLoaded', wire);
    // ضغطة برا اللوحة بتسكّرها بس (ما بتفتح اللي تحتها)، وEsc بيسكّرها.
    document.addEventListener('click', function (e) {
        var m = document.getElementById('csRangeMenu');
        if (!m || m.hidden || !e.target.closest || e.target.closest('.cs-range') || e.target.closest('.cp-cal')) return;
        e.preventDefault(); e.stopPropagation(); m.hidden = true;
    }, true);
    // عالكمبيوتر: لو ما في مكان تحت الزر، اللوحة بتفتح لفوق.
    document.addEventListener('click', function (e) {
        if (!e.target.closest || !e.target.closest('#csRangeBtn')) return;
        setTimeout(function () {
            var m = document.getElementById('csRangeMenu');
            if (!m || m.hidden) return;
            m.classList.remove('up'); m.classList.remove('lft');
            // اللوحة ما بتطلع برا الشاشة: إذا ما في مكان لليسار، بتنفتح لليمين.
            if (window.innerWidth >= 1024 && m.getBoundingClientRect().left < 8) m.classList.add('lft');
            if (window.innerWidth >= 1024 && m.getBoundingClientRect().bottom > window.innerHeight - 8 && m.parentElement.getBoundingClientRect().top > m.offsetHeight + 16) m.classList.add('up');
        }, 0);
    }, true);
    document.addEventListener('keydown', function (e) {
        var m = document.getElementById('csRangeMenu');
        if (e.key === 'Escape' && m && !m.hidden) { m.hidden = true; var b = document.getElementById('csRangeBtn'); if (b) b.focus(); }
    });
    return { iso: iso, label: label, wire: wire };
})();
</script>
@endonce
