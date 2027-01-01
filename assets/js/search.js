/**
 * Globale Suche: Strg+K / Cmd+K oeffnet den Suchdialog, tippt asynchron
 * gegen search_suggest.php, navigiert mit Pfeiltasten und Enter.
 */
(function () {
    'use strict';

    var dialog = document.getElementById('global-search');
    var input = document.getElementById('global-search-input');
    var results = document.getElementById('global-search-results');
    var closeBtn = document.getElementById('global-search-close');
    var moreLink = document.getElementById('global-search-more');
    var trigger = document.getElementById('global-search-trigger');
    if (!dialog || !input || !results) { return; }

    var msgEmpty = dialog.getAttribute('data-msg-empty') || 'Keine Treffer';
    var msgError = dialog.getAttribute('data-msg-error') || 'Suche fehlgeschlagen';
    var msgLoading = dialog.getAttribute('data-msg-loading') || 'Suche…';
    var msgMin = dialog.getAttribute('data-msg-min') || 'Mindestens 2 Zeichen eingeben.';
    var timer = null;
    var controller = null;
    var items = [];
    var activeIndex = -1;
    var lastQuery = '';
    var seq = 0;

    function setActive(idx) {
        if (!items.length) {
            activeIndex = -1;
            input.removeAttribute('aria-activedescendant');
            return;
        }
        if (idx < 0) { idx = items.length - 1; }
        if (idx >= items.length) { idx = 0; }
        if (activeIndex >= 0 && items[activeIndex]) {
            items[activeIndex].classList.remove('active');
            items[activeIndex].setAttribute('aria-selected', 'false');
        }
        activeIndex = idx;
        var el = items[activeIndex];
        el.classList.add('active');
        el.setAttribute('aria-selected', 'true');
        input.setAttribute('aria-activedescendant', el.id);
        if (el.scrollIntoView) { el.scrollIntoView({ block: 'nearest' }); }
    }

    function showMessage(text) {
        results.textContent = '';
        var p = document.createElement('div');
        p.className = 'search-empty';
        p.textContent = text;
        results.appendChild(p);
        items = [];
        activeIndex = -1;
        input.removeAttribute('aria-activedescendant');
    }

    function render(groups, moreUrl) {
        results.textContent = '';
        items = [];
        activeIndex = -1;
        input.removeAttribute('aria-activedescendant');
        if (moreLink && moreUrl) { moreLink.href = moreUrl; }
        if (!groups || !groups.length) {
            showMessage(msgEmpty);
            return;
        }
        var idx = 0;
        groups.forEach(function (g) {
            if (!g.items || !g.items.length) { return; }
            var head = document.createElement('div');
            head.className = 'search-group-title';
            head.textContent = g.label;
            results.appendChild(head);
            g.items.forEach(function (it) {
                var a = document.createElement('a');
                a.className = 'search-result-item';
                a.href = it.url;
                a.id = 'global-search-item-' + idx;
                a.setAttribute('role', 'option');
                a.setAttribute('aria-selected', 'false');
                var title = document.createElement('span');
                title.className = 'search-result-title';
                title.textContent = it.title;
                var meta = document.createElement('span');
                meta.className = 'search-result-meta';
                var gid = document.createElement('span');
                gid.className = 'mono';
                gid.textContent = it.gramps_id;
                meta.appendChild(gid);
                if (it.meta) {
                    meta.appendChild(document.createTextNode(' · ' + it.meta));
                }
                a.appendChild(title);
                a.appendChild(meta);
                a.addEventListener('mouseenter', function () {
                    var pos = items.indexOf(a);
                    if (pos >= 0) { setActive(pos); }
                });
                results.appendChild(a);
                items.push(a);
                idx++;
            });
        });
        if (!items.length) { showMessage(msgEmpty); }
    }

    function runSearch(q) {
        lastQuery = q;
        if (timer) { clearTimeout(timer); timer = null; }
        if (q.trim().length < 2) {
            showMessage(msgMin);
            if (moreLink) { moreLink.href = 'search.php'; }
            return;
        }
        if (controller) { try { controller.abort(); } catch (e) {} }
        controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        var mySeq = ++seq;
        showMessage(msgLoading);
        var url = 'search_suggest.php?q=' + encodeURIComponent(q.trim());
        fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            signal: controller ? controller.signal : undefined
        }).then(function (r) {
            if (!r.ok) { throw new Error('HTTP ' + r.status); }
            return r.json();
        }).then(function (data) {
            if (mySeq !== seq) { return; }
            render(data.groups || [], data.more_url || '');
        }).catch(function (err) {
            if (err && err.name === 'AbortError') { return; }
            if (mySeq !== seq) { return; }
            showMessage(msgError);
        });
    }

    function openSearch() {
        if (dialog.open) { return; }
        if (typeof dialog.showModal === 'function') {
            try { dialog.showModal(); } catch (e) { dialog.setAttribute('open', ''); }
        } else {
            dialog.setAttribute('open', '');
        }
        input.focus();
        input.select();
        if (input.value.trim().length >= 2) {
            runSearch(input.value);
        } else if (!results.childElementCount) {
            showMessage(msgMin);
        }
    }

    function closeSearch() {
        if (!dialog.open) { return; }
        if (typeof dialog.close === 'function') { dialog.close(); }
        else { dialog.removeAttribute('open'); }
    }

    input.addEventListener('input', function () {
        var q = input.value;
        if (timer) { clearTimeout(timer); }
        timer = setTimeout(function () { runSearch(q); }, 180);
    });

    input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setActive(activeIndex + 1);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActive(activeIndex - 1);
        } else if (e.key === 'Enter') {
            if (activeIndex >= 0 && items[activeIndex]) {
                e.preventDefault();
                window.location.href = items[activeIndex].href;
            }
        } else if (e.key === 'Escape') {
            e.preventDefault();
            closeSearch();
        }
    });

    if (closeBtn) { closeBtn.addEventListener('click', closeSearch); }
    if (trigger) { trigger.addEventListener('click', openSearch); }
    dialog.addEventListener('click', function (e) {
        if (e.target === dialog) { closeSearch(); }
    });
    dialog.addEventListener('close', function () {
        activeIndex = -1;
        items.forEach(function (el) { el.classList.remove('active'); el.setAttribute('aria-selected', 'false'); });
    });
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && String(e.key).toLowerCase() === 'k') {
            e.preventDefault();
            openSearch();
        }
    });
})();
