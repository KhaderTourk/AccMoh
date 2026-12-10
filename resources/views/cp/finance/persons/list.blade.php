@extends('cp.layout')
@section('title', 'الأشخاص')
@section('body_class', 'bs')
@section('content')
{{-- شاشة الأشخاص على قالب الزبائن والموظفين (1/12/2026): كرتين «إلي» و«علي»، بحث بالاقتراحات، تابات، وجدول بيترتّب من راسه.
     الرصيد الموجب = عليه (وردي)، السالب = إله عندي (أخضر). --}}
<div class="cl-page cl2" id="clPage">
    <div class="cl-top">
        <h1 class="cl-h">الأشخاص</h1>
        <div class="cl-sp"></div>
        <button type="button" class="bs-btn" id="clNew">＋ شخص جديد</button>
    </div>

    <div class="cl2-cards" id="clCards"></div>

    <div class="cl-tools cl2-tools">
        <div class="cl2-search">
            <label class="cl-search" for="clQ">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input id="clQ" type="search" placeholder="ابحث بالاسم أو الصلة أو الهاتف" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="clSug" aria-autocomplete="list">
            </label>
            <div class="cl2-sug" id="clSug" role="listbox" hidden></div>
        </div>
        <div class="cl-seg cl2-seg" id="clTabs" role="tablist" aria-label="عرض"></div>
    </div>

    <div class="cl2-table">
        <table data-sortable="off">
            <thead><tr id="clHead"></tr></thead>
            <tbody id="clBody"></tbody>
        </table>
    </div>
    <p class="cl2-hint" id="clHint"></p>
</div>

{{-- نافذة إضافة وتعديل الشخص --}}
<div class="cl-sheet" id="clSheet" hidden>
    <form class="cl-dialog" id="clForm" method="post" action="{{ route('cp.persons.store') }}" role="dialog" aria-modal="true" aria-labelledby="clSheetTitle" novalidate>
        @csrf
        <input type="hidden" name="_method" id="clMethod" value="POST">
        <input type="hidden" name="return" id="clReturn" value="list">
        <input type="hidden" name="stay" id="clStay" value="0">
        <h2 id="clSheetTitle">شخص جديد</h2>
        <div class="cl-field">
            <label for="fName">الاسم</label>
            <input id="fName" name="name" maxlength="255">
        </div>
        <div class="cl-field">
            <label for="fOrg">الصلة</label>
            <input id="fOrg" name="relationship" maxlength="100" placeholder="اختياري · مثلاً: أخ، صديق، جار">
        </div>
        <div class="cl-field">
            <label for="fPhone">الهاتف</label>
            <input id="fPhone" name="phone" inputmode="numeric" dir="ltr" placeholder="اختياري · 05xxxxxxxx">
            <small class="cl-err" id="phoneErr" hidden>الرقم لازم يكون 10 خانات ويبدأ بـ 05</small>
        </div>
        <div class="cl-field">
            <label for="fNotes">ملاحظات</label>
            <textarea id="fNotes" name="notes" rows="2" placeholder="اختياري"></textarea>
        </div>
        <p class="cl-dup" id="clDup" hidden><span class="material-symbols-outlined">info</span> في شخص مشابه: <b id="clDupName"></b></p>
        <div class="cl-dup cl-twin" id="clTwin" hidden>
            <p><span class="material-symbols-outlined">inventory_2</span> «<b id="clTwinName"></b>» موجود بالأرشيف.</p>
            <div class="cl-twin-act">
                <button type="button" class="cp-btn cp-btn-primary" id="clTwinRestore">استرجعه</button>
                <button type="button" class="cp-btn cp-btn-ghost" id="clTwinNew">ضيفه جديد</button>
            </div>
        </div>
        <div class="cl-actions">
            <span class="cl2-saved" id="clSaved"></span>
            <button type="submit" class="cp-btn cp-btn-primary" id="fSave" disabled>احفظ</button>
            <button type="button" class="cp-btn cp-btn-ghost" id="fCancel">إلغاء</button>
        </div>
    </form>
</div>

{{-- نموذج الأرشفة والاسترجاع --}}
<form method="post" id="clArchForm" hidden>@csrf<input type="hidden" name="_method" id="clArchMethod" value="DELETE"></form>

<script type="application/json" id="clData">{!! json_encode([
    'clients' => $people,
    'head' => $head,
    'flash' => $flash,
    'edit' => (int) request('edit'),
    'back' => request('back') === 'show' ? 'show' : 'list',
    'saved' => session('success') && request('edit') ? session('success') : '',
    'showArchived' => \App\Support\ArchiveVisibility::showing(),
    'storeUrl' => route('cp.persons.store'),
    'today' => now()->toDateString(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
<script src="{{ asset('assets/js/cp-list.js') }}?v={{ @filemtime(public_path('assets/js/cp-list.js')) }}"></script>
<script>
(function () {
    const D = JSON.parse(document.getElementById('clData').textContent);
    const clients = D.clients;
    const H = D.head;
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const norm = (s) => String(s || '').replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').replace(/\s+/g, ' ').trim().toLowerCase();
    const num = (n) => Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const N = (t) => `<bdi class="num" dir="ltr">${t}</bdi>`;
    const title = (c) => c.name;
    const subLine = (c) => c.rel || c.phone || '';
    // الرصيد لحد 10 شيكل بالاتجاهين بينعرض «مسدّد» (قرار 9/11/2026). عرض بس.
    const SMALL = 10;

    /* ——— الكروت: «إلي» وردي (اللي عليهم) و«علي» أخضر (اللي إلهم عندي) ——— */
    function renderCards() {
        const link = (o) => `<a class="cl2-hlink" href="${esc(o.show)}">${esc(o.name)}</a>`;
        const who = (n, one) => (n === 1 && one ? link(one) : n ? n + ' أشخاص' : 'ولا حدا');
        const card = (k, ttl, sub, cls) => {
            const x = H[k];
            return `<article class="cl2-kc"><header><b>${ttl}</b><span>${sub}</span></header>
            <div class="cl2-big ${cls}">${N(num(x.total) + ' ₪')}</div><div class="cl2-cmp">${x.count === 1 ? 'عند شخص واحد' : 'عند ' + x.count + ' أشخاص'}</div>
            <div class="cl2-rows">
                <div><span>آخر حركة أكثر من 30 يوم</span><span><b>${N(num(x.late))}</b><em>${who(x.lateCount, x.lateOne)}</em></span></div>
                <div><span>أكثر من 2,000 ₪</span><span><b>${N(num(x.big))}</b><em>${who(x.bigCount, x.bigOne)}</em></span></div>
                <div><span>أكبر رصيد</span><span>${x.top ? `<b>${N(num(x.top.amount))}</b><em>${link(x.top)}</em>` : '<b>—</b>'}</span></div>
            </div></article>`;
        };
        $('clCards').innerHTML = card('owe', 'إلي', 'ناس عليهم رصيد', 'due') + card('due', 'علي', 'ناس إلهم عندي', 'credit');
    }

    /* ——— التابات والجدول (قرار 15) ——— */
    function reasons(c) {
        const out = [];
        if (c.archived || Math.abs(c.ils) <= SMALL) return out;
        if (c.mvDays !== null && c.mvDays > 30) out.push('آخر حركة قبل ' + c.mvDays + ' يوم');
        if (Math.abs(c.ils) > 2000) out.push((c.ils > 0 ? 'عليه' : 'إله') + ' أكثر من 2,000 ₪');
        return out;
    }
    const TABS = [
        ['all', 'الكل', (c) => !c.archived],
        ['owe', 'عليه رصيد', (c) => !c.archived && c.ils > SMALL],
        ['due', 'إله رصيد', (c) => !c.archived && c.ils < -SMALL],
        ['set', 'مسدّد', (c) => !c.archived && Math.abs(c.ils) <= SMALL],
        // «متابعة» بالاتجاهين (م. محمد 1/12/2026): عليه أو إله أكثر من 10 ₪، و(آخر حركة أكثر من 30 يوم أو الرصيد أكثر من 2000 ₪).
        ['need', 'متابعة', (c) => reasons(c).length > 0],
    ];
    if (D.showArchived) TABS.push(['arch', 'مؤرشف', (c) => c.archived]);
    const COLS = [
        { k: 'n', t: 'الاسم', v: (c) => norm(title(c)) },
        { k: 'mv', t: 'آخر حركة', v: (c) => (c.mvDays === null ? -1 : c.mvDays) },
        { k: 'bal', t: 'الرصيد', v: (c) => c.ils },
    ];
    const LBL = { n: ['من أ لـ ي', 'من ي لـ أ'], mv: ['الأقدم حركة أول', 'الأحدث حركة أول'], bal: ['اللي عليه الأكثر أول', 'اللي إله الأكثر أول'] };
    // الفلتر الأساسي «الكل»، والترتيب بيضل على آخر واحد استعملته (م. محمد 15/11).
    const SORT_KEY = 'cp.persons.sort';
    let tab = 'all', sort = { k: 'bal', dir: 0 };
    try { const v = JSON.parse(localStorage.getItem(SORT_KEY) || 'null'); if (v && COLS.some((c) => c.k === v.k) && (v.dir === 0 || v.dir === 1)) sort = v; } catch (e) { /* بدون تخزين */ }
    function keepSort() { try { localStorage.setItem(SORT_KEY, JSON.stringify(sort)); } catch (e) { /* بدون تخزين */ } }
    /* القوائم المنبثقة ثابتة على الشاشة، فما بتنقص لو الجدول قصير، وبتقلب لفوق لو ما في مكان تحت. */
    function place(menu, btn, side) {
        menu.style.position = 'fixed'; menu.style.right = 'auto'; menu.style.bottom = 'auto'; menu.hidden = false;
        const r = btn.getBoundingClientRect(), w = menu.offsetWidth, h = menu.offsetHeight;
        const vw = document.documentElement.clientWidth, vh = window.innerHeight;
        let top = r.bottom + 6;
        if (top + h > vh - 8) top = r.top - h - 6 >= 8 ? r.top - h - 6 : Math.max(8, vh - 8 - h);
        let left = side === 'right' ? r.right - w : r.left;
        left = Math.min(Math.max(8, left), vw - w - 8);
        menu.style.top = top + 'px'; menu.style.left = left + 'px';
    }

    function list() {
        const q = norm($('clQ').value);
        // البحث بيدوّر بكل الزباين، مش بس بالتاب المختار.
        let rows = q ? clients.filter((c) => (!c.archived || D.showArchived) && norm([c.name, c.rel, c.phone, c.notes].join(' ')).includes(q))
            : clients.filter(TABS.find((t) => t[0] === tab)[2]);
        const col = COLS.find((x) => x.k === sort.k);
        const asc = (sort.k === 'n') !== (sort.dir === 1);
        rows = rows.slice().sort((a, b) => { const x = col.v(a), y = col.v(b); const r = typeof x === 'string' ? x.localeCompare(y, 'ar') : x - y; return asc ? r : -r; });
        return rows;
    }
    function payCell(c) {
        if (c.mvDays === null) return '<span class="cl2-dash">—</span>';
        const t = c.mvDays === 0 ? 'اليوم' : c.mvDays === 1 ? 'مبارح' : `قبل ${c.mvDays} يوم`;
        const why = tab === 'need' && !$('clQ').value.trim() ? reasons(c) : [];
        return `<span class="cl2-age${c.mvDays > 30 ? ' late' : ''}">${t}</span>${why.length ? `<small class="cl2-why">${esc(why.join(' · '))}</small>` : ''}`;
    }
    function balCell(c) {
        const v = c.ils, cls = v > SMALL ? 'due' : v < -SMALL ? 'credit' : 'zero';
        return `<span class="cl2-amt ${cls}">${N(num(v))}</span>`;
    }
    function render() {
        const q = $('clQ').value.trim();
        $('clTabs').innerHTML = TABS.map((t) => `<button type="button" role="tab" aria-selected="${!q && tab === t[0]}" class="${!q && tab === t[0] ? 'on' : ''}${q ? ' dim' : ''}" data-t="${t[0]}">${t[1]}<em>${clients.filter(t[2]).length}</em></button>`).join('');
        $('clHead').innerHTML = COLS.map((c) => `<th class="${sort.k === c.k ? 'on' : ''}" aria-sort="${sort.k === c.k ? (((sort.k === 'n') !== (sort.dir === 1)) ? 'ascending' : 'descending') : 'none'}"><button type="button" data-k="${c.k}">${c.t}<span class="arr" aria-hidden="true">${sort.k === c.k ? (((sort.k === 'n') !== (sort.dir === 1)) ? '▲' : '▼') : '▼'}</span></button></th>`).join('') + '<th><span class="sr-only">خيارات</span></th>';
        const rows = list();
        $('clBody').innerHTML = rows.length ? rows.map((c) => `<tr data-id="${c.id}" tabindex="0" class="${c.id === D.flash ? 'is-new' : ''}${c.archived ? ' is-arch' : ''}">
            <td><div class="cl2-who"><span class="cl2-av">${esc((title(c).trim()[0]) || '؟')}</span><div><b>${esc(title(c))}${c.archived ? ' <em class="cs-arch">مؤرشف</em>' : ''}</b><small>${esc(subLine(c))}</small></div></div></td>
            <td>${payCell(c)}</td>
            <td>${balCell(c)}</td>
            <td class="cl2-m"><button type="button" class="cl-more" aria-label="خيارات ${esc(title(c))}">⋯</button>
                <div class="cl-menu" hidden>
                    <a href="${esc(c.pdf)}" target="_blank" rel="noopener">كشف حساب</a>
                    <button type="button" data-act="edit">تعديل</button>
                    <hr>
                    ${c.archived ? '<button type="button" data-act="restore">استرجاع من الأرشيف</button>' : '<button type="button" class="danger" data-act="archive">أرشفة</button>'}
                </div></td></tr>`).join('')
            : `<tr><td colspan="4" class="cl-empty">${q ? 'ما لقينا حدا بهالاسم.' : 'ما في حدا هون.'}</td></tr>`;
        $('clHint').textContent = (q ? 'البحث بيدوّر بكل التابات · ' : '') + `مرتّب حسب ${COLS.find((x) => x.k === sort.k).t}: ${LBL[sort.k][sort.dir]}`;
        if (D.flash) { const el = document.querySelector('#clBody tr.is-new'); if (el) el.scrollIntoView({ block: 'center' }); D.flash = 0; }
    }
    $('clTabs').addEventListener('click', (e) => { const b = e.target.closest('[data-t]'); if (!b) return; tab = b.dataset.t; $('clQ').value = ''; hideSug(); render(); });
    $('clHead').addEventListener('click', (e) => { const b = e.target.closest('[data-k]'); if (!b) return; const k = b.dataset.k; sort = sort.k === k ? { k, dir: 1 - sort.dir } : { k, dir: 0 }; keepSort(); render(); });

    function closeMenus() { document.querySelectorAll('.cl-menu').forEach((m) => { m.hidden = true; }); }
    $('clBody').addEventListener('click', (e) => {
        const row = e.target.closest('tr[data-id]'); if (!row) return;
        const c = clients.find((x) => x.id === +row.dataset.id);
        const more = e.target.closest('.cl-more');
        if (more) { e.stopPropagation(); const m = more.nextElementSibling; const open = m.hidden; closeMenus(); if (open) place(m, more, 'left'); return; }
        const act = e.target.closest('[data-act]');
        if (act) { closeMenus(); action(act.dataset.act, c); return; }
        if (e.target.closest('.cl-menu')) return;
        window.location.href = c.show;
    });
    $('clBody').addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('tr[data-id]')) window.location.href = clients.find((x) => x.id === +e.target.dataset.id).show; });
    document.addEventListener('click', (e) => { if (!e.target.closest('.cl-menu')) closeMenus(); if (!e.target.closest('.cl2-search')) hideSug(); });
    document.addEventListener('scroll', (e) => { if (e.target.closest && e.target.closest('.cl-menu')) return; closeMenus(); }, true);
    window.addEventListener('resize', closeMenus);

    function submitArch(url, method) { const f = $('clArchForm'); f.action = url; $('clArchMethod').value = method; f.submit(); }
    function action(act, c) {
        if (act === 'edit') return openSheet(c);
        if (act === 'restore') return submitArch(c.restore, 'POST');
        if (act === 'archive') {
            const bal = Math.abs(c.ils) >= 0.005 ? ` رصيده ${c.ils > 0 ? 'عليه' : 'إله'} ${num(c.ils)} ₪، وبيضل محفوظ مع كل حركاته.` : '';
            const msg = 'أرشفة «' + title(c) + '»؟' + bal + ' بيختفي من القوائم، وبتقدر تشوفه وترجّعه من الإعدادات ← العرض ← «إظهار المؤرشف».';
            const ask = window.cpConfirm ? window.cpConfirm(msg) : Promise.resolve(window.confirm(msg));
            ask.then((ok) => { if (ok) submitArch(c.archive, 'DELETE'); });
        }
    }

    /* ——— البحث بالاقتراحات (قرار 15) ——— */
    let sugI = -1, sugRows = [];
    function hideSug() { $('clSug').hidden = true; $('clQ').setAttribute('aria-expanded', 'false'); sugI = -1; }
    function paintSug() {
        const q = norm($('clQ').value);
        if (!q) { hideSug(); return; }
        const pool = clients.filter((c) => !c.archived || D.showArchived);
        const hit = (c) => norm([c.name, c.rel, c.phone].join(' '));
        const starts = (c) => norm(c.name).startsWith(q);
        sugRows = pool.filter((c) => hit(c).includes(q)).sort((a, b) => (starts(b) - starts(a)) || title(a).localeCompare(title(b), 'ar')).slice(0, 7);
        $('clSug').innerHTML = sugRows.map((c, i) => `<button type="button" role="option" id="sug${i}" class="${i === sugI ? 'on' : ''}" data-s="${c.id}"><span><b>${esc(title(c))}</b><small>${esc(subLine(c))}</small></span>${balCell(c)}</button>`).join('')
            + `<button type="button" role="option" id="sug${sugRows.length}" class="cl2-sug-new${sugI === sugRows.length ? ' on' : ''}" data-s="new">＋ ضيفه شخص جديد «${esc($('clQ').value.trim())}»</button>`;
        $('clSug').hidden = false;
        $('clQ').setAttribute('aria-expanded', 'true');
        $('clQ').setAttribute('aria-activedescendant', sugI >= 0 ? 'sug' + sugI : '');
    }
    function pickSug(id) {
        if (id === 'new') { const v = $('clQ').value.trim(); hideSug(); openSheet(null); $('fName').value = v; check(); return; }
        const c = clients.find((x) => x.id === +id); if (c) window.location.href = c.show;
    }
    $('clQ').addEventListener('input', () => { sugI = -1; paintSug(); render(); });
    $('clQ').addEventListener('keydown', (e) => {
        if ($('clSug').hidden) return;
        const n = sugRows.length + 1;
        if (e.key === 'ArrowDown') { e.preventDefault(); sugI = (sugI + 1) % n; paintSug(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); sugI = (sugI - 1 + n) % n; paintSug(); }
        else if (e.key === 'Enter' && sugI >= 0) { e.preventDefault(); pickSug(sugI === sugRows.length ? 'new' : sugRows[sugI].id); }
        else if (e.key === 'Escape') { hideSug(); }
    });
    $('clSug').addEventListener('click', (e) => { const b = e.target.closest('[data-s]'); if (b) pickSug(b.dataset.s); });

    /* ——— نافذة الإضافة والتعديل ——— */
    const fOrg = $('fOrg'), fName = $('fName'), fPhone = $('fPhone'), fNotes = $('fNotes'), save = $('fSave');
    let editing = null, allowNew = 0;
    function openSheet(c) {
        editing = c || null;
        allowNew = 0;
        $('clSheetTitle').textContent = c ? 'تعديل الشخص' : 'شخص جديد';
        $('clForm').action = c ? c.update : D.storeUrl;
        $('clMethod').value = c ? 'PUT' : 'POST';
        $('clReturn').value = c && D.back === 'show' ? 'show' : 'list';
        $('clStay').value = '0';
        fOrg.value = c ? c.rel : ''; fName.value = c ? c.name : ''; fPhone.value = c ? c.phone : ''; fNotes.value = c ? c.notes : '';
        $('clSaved').textContent = '';
        $('clSheet').hidden = false;
        check();
        setTimeout(() => fName.focus(), 30);
    }
    function closeSheet() { $('clSheet').hidden = true; if (window.cpEmbed) { cpEmbed.close(); return; } if (D.back === 'show' && editing) window.location.href = editing.show; }

    function check() {
        const p = fPhone.value.trim();
        const okPhone = !p || /^05\d{8}$/.test(p);
        $('phoneErr').hidden = okPhone || p.length < 2;
        const n = norm(fName.value);
        let dup = null;
        if (n.length >= 3) {
            dup = clients.find((r) => (!editing || r.id !== editing.id) && norm(r.name).includes(n));
        }
        const twin = editing ? null : cpList.archivedTwin(clients, [n], p, (r) => [norm(r.name)]);
        const ask = twin && allowNew !== twin.id;
        $('clTwin').hidden = !ask;
        if (ask) { $('clTwinName').textContent = twin.name; $('clTwin').dataset.id = twin.id; }
        $('clDup').hidden = !dup || ask;
        if (dup) $('clDupName').textContent = dup.name + (dup.archived ? ' (مؤرشف)' : '');
        save.disabled = !fName.value.trim() || !okPhone || ask;
    }
    $('clTwinRestore').addEventListener('click', () => { const t = clients.find((x) => x.id === +$('clTwin').dataset.id); if (t) submitArch(t.restore, 'POST'); });
    $('clTwinNew').addEventListener('click', () => { allowNew = +$('clTwin').dataset.id; check(); });
    [fOrg, fName, fPhone].forEach((el) => el.addEventListener('input', check));
    fNotes.addEventListener('input', () => { fNotes.style.height = ''; fNotes.style.height = fNotes.scrollHeight + 'px'; });
    $('clNew').addEventListener('click', () => openSheet(null));
    $('fCancel').addEventListener('click', closeSheet);
    $('clSheet').addEventListener('click', (e) => { if (e.target.id === 'clSheet') closeSheet(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !$('clSheet').hidden) closeSheet(); });
    $('clForm').addEventListener('submit', (e) => { if (save.disabled) e.preventDefault(); });

    @if($errors->any() && old('return') === 'list')
        openSheet(null);
        fOrg.value = @json(old('relationship', ''));
        fName.value = @json(old('name', ''));
        fPhone.value = @json(old('phone', ''));
        fNotes.value = @json(old('notes', ''));
        check();
    @endif

    /* ——— ضل مكانك ——— */
    const kept = window.cpKeep && cpKeep.take();
    if (kept) {
        if (TABS.some((t) => t[0] === kept.tab)) tab = kept.tab;
        if (kept.sort) sort = kept.sort;
        $('clQ').value = kept.q || '';
    }
    if (window.cpKeep) cpKeep.track(() => ({ tab, sort, q: $('clQ').value }));
    renderCards();
    render();
    if (D.edit) {
        const c = clients.find((x) => x.id === D.edit);
        if (c) { openSheet(c); if (D.saved) $('clSaved').textContent = 'انحفظ ✓'; history.replaceState(null, '', location.pathname); }
    }
})();
</script>
@endsection
