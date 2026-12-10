/*
 * التعديل بمكانه (طلب م. محمد 10/12/2026): «تعديل» و«اشتراك/راتب شهري» من صفحة الحساب
 * بيفتحوا نفس نافذة القائمة فوق الصفحة (إطار شفاف)، بدل ما ينقلوك على القائمة.
 * الحفظ بيرجّع نفس الصفحة (return=show)، والإلغاء بيسكّر النافذة بس.
 * الرابط: <a data-cp-inplace href="...index?edit=ID&back=show">.
 */
(function () {
    'use strict';
    var root = document.documentElement;

    // جوا الإطار: الصفحة بتعرض النافذة بس
    if (root.classList.contains('cp-embed')) {
        var post = function (msg) { try { window.parent.postMessage(msg, location.origin); } catch (e) {} };
        window.cpEmbed = { close: function () { post({ cpEmbed: 'close' }); } };
        document.addEventListener('submit', function (e) {
            // الحفظ بيحدّث صفحة الحساب كلها (مش الإطار)، فبتشوف الرقم الجديد والإشعار بمكانك
            if (e.target.closest && e.target.closest('.cl-sheet')) e.target.target = '_top';
        }, true);
        var ready = function () {
            var sheet = document.querySelector('.cl-sheet');
            if (!sheet || sheet.hidden) { post({ cpEmbed: 'nav', url: location.href.replace(/([?&])embed=1&?/, '$1').replace(/[?&]$/, '') }); return; }
            post({ cpEmbed: 'ready' });
        };
        if (document.readyState === 'complete') setTimeout(ready, 0); else window.addEventListener('load', function () { setTimeout(ready, 0); });
        return;
    }

    var frame = null;
    function close() {
        if (!frame) return;
        frame.remove(); frame = null;
        root.classList.remove('cp-inplace-open');
    }
    function open(href) {
        close();
        var u = new URL(href, location.href);
        u.searchParams.set('embed', '1');
        frame = document.createElement('iframe');
        frame.className = 'cp-inplace-frame';
        frame.setAttribute('title', 'تعديل');
        frame.src = u.href;
        root.classList.add('cp-inplace-open');
        document.body.appendChild(frame);
        frame.addEventListener('load', function () { try { frame && frame.contentWindow.focus(); } catch (e) {} });
    }
    window.addEventListener('message', function (e) {
        if (e.origin !== location.origin || !e.data || !e.data.cpEmbed) return;
        if (e.data.cpEmbed === 'close') close();
        else if (e.data.cpEmbed === 'nav') { close(); location.href = e.data.url; }
    });
    document.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a[data-cp-inplace]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button) return;
        e.preventDefault(); e.stopPropagation();
        // سكّر قائمة ⋯ اللي انضغط منها
        var menu = a.closest('.cl-menu'); if (menu) menu.hidden = true;
        open(a.href);
    }, true);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && frame) close(); });
})();
