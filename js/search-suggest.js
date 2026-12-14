/**
 * Live search suggestions (search-as-you-type) for the header search and the home-page hero search.
 * Talks to search-suggest.php (plain PHP + MySQL). Accessible combobox: arrow keys move, Enter opens,
 * Escape closes. The list is attached to <body> with position:fixed so no parent can clip it.
 */
(function () {
    'use strict';

    var inputs = document.querySelectorAll('.ec-search input[type="search"], .ec-search input[name="search"], #heroSearch');
    if (!inputs.length || !window.fetch) return;

    var box = document.createElement('div');
    box.className = 'ss-box';
    box.id = 'ssBox';
    box.setAttribute('role', 'listbox');
    box.hidden = true;
    document.body.appendChild(box);

    var current = null;     // input the list belongs to
    var items = [];         // option elements
    var active = -1;
    var timer = 0;
    var ctrl = null;
    var cache = {};

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // bold the typed text inside a name (works on the raw text, then escapes each piece)
    function mark(text, q) {
        text = String(text == null ? '' : text);
        q = String(q || '').trim();
        var i = q ? text.toLowerCase().indexOf(q.toLowerCase()) : -1;
        if (i < 0) return esc(text);
        return esc(text.slice(0, i)) + '<mark>' + esc(text.slice(i, i + q.length)) + '</mark>' + esc(text.slice(i + q.length));
    }

    function place() {
        if (!current) return;
        var r = current.getBoundingClientRect();
        var w = Math.max(r.width, Math.min(420, window.innerWidth - 16));
        var left = Math.min(r.left, window.innerWidth - w - 8);
        box.style.left = Math.max(8, left) + 'px';
        box.style.top = (r.bottom + 6) + 'px';
        box.style.width = w + 'px';
        box.style.maxHeight = Math.max(160, window.innerHeight - r.bottom - 20) + 'px';
    }

    function close() {
        box.hidden = true;
        box.innerHTML = '';
        items = [];
        active = -1;
        if (current) {
            current.setAttribute('aria-expanded', 'false');
            current.removeAttribute('aria-activedescendant');
        }
    }

    function setActive(i) {
        if (!items.length) return;
        if (active >= 0 && items[active]) items[active].classList.remove('is-active');
        active = (i + items.length) % items.length;
        var el = items[active];
        el.classList.add('is-active');
        current.setAttribute('aria-activedescendant', el.id);
        el.scrollIntoView({ block: 'nearest' });
    }

    function render(data, q) {
        var html = '';
        var n = 0;
        function opt(href, inner, cls) {
            n++;
            return '<a class="ss-opt ' + (cls || '') + '" role="option" id="ssOpt' + n + '" href="' + esc(href) + '">' + inner + '</a>';
        }
        if (data.did_you_mean) {
            html += '<div class="ss-dym">Showing results for <strong>' + esc(data.did_you_mean) + '</strong></div>';
        }
        if (data.products && data.products.length) {
            html += '<div class="ss-head">Products</div>';
            data.products.forEach(function (p) {
                var img = p.image ? '<img src="' + esc(p.image) + '" alt="" loading="lazy" width="44" height="44">' : '<span class="ss-noimg"></span>';
                var meta = [p.category, p.store].filter(Boolean).map(esc).join(' · ');
                html += opt(p.url,
                    img +
                    '<span class="ss-txt"><span class="ss-name">' + mark(p.name, data.did_you_mean || q) + '</span>' +
                    '<span class="ss-meta">' + meta + '</span></span>' +
                    '<span class="ss-price">' + esc(p.price) + (p.in_stock ? '' : '<small>Out of stock</small>') + '</span>',
                    'ss-prod');
            });
        }
        var chips = (data.categories || []).map(function (c) { return { c: c, k: 'Category' }; })
            .concat((data.stores || []).map(function (s) { return { c: s, k: 'Store' }; }));
        if (chips.length) {
            html += '<div class="ss-head">Categories &amp; stores</div>';
            chips.forEach(function (x) {
                html += opt(x.c.url, '<span class="ss-kind">' + x.k + '</span><span class="ss-name">' + mark(x.c.name, q) + '</span>', 'ss-link');
            });
        }
        if (!n) {
            html += '<div class="ss-empty">No matches for “' + esc(q) + '”. Press Enter to search anyway.</div>';
        } else {
            html += opt(data.all_url, 'See all results for “' + esc(data.did_you_mean || q) + '” →', 'ss-all');
        }
        box.innerHTML = html;
        items = Array.prototype.slice.call(box.querySelectorAll('.ss-opt'));
        active = -1;
        box.hidden = false;
        current.setAttribute('aria-expanded', 'true');
        place();
    }

    function load(q) {
        if (cache[q]) { render(cache[q], q); return; }
        if (ctrl) ctrl.abort();
        ctrl = window.AbortController ? new AbortController() : null;
        fetch('search-suggest.php?q=' + encodeURIComponent(q), { credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data || !current || current.value.trim() !== q) return;
                cache[q] = data;
                render(data, q);
            })
            .catch(function () { /* aborted or offline: keep the plain search working */ });
    }

    Array.prototype.forEach.call(inputs, function (input) {
        input.setAttribute('autocomplete', 'off');
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', 'ssBox');
        input.setAttribute('aria-expanded', 'false');

        input.addEventListener('input', function () {
            current = input;
            clearTimeout(timer);
            var q = input.value.trim();
            if (q.length < 2) { close(); return; }
            timer = setTimeout(function () { load(q); }, 140);
        });
        input.addEventListener('focus', function () {
            current = input;
            if (input.value.trim().length >= 2) load(input.value.trim());
        });
        input.addEventListener('keydown', function (e) {
            if (box.hidden) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); setActive(active + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
            else if (e.key === 'Escape') { close(); }
            else if (e.key === 'Enter' && active >= 0 && items[active]) {
                e.preventDefault();
                window.location.href = items[active].href;
            }
        });
        input.addEventListener('blur', function () {
            setTimeout(function () { if (document.activeElement !== input) close(); }, 180);
        });
    });

    // keep focus on the input when clicking a suggestion (so blur doesn't close it first)
    box.addEventListener('mousedown', function (e) { e.preventDefault(); });
    window.addEventListener('resize', function () { if (!box.hidden) place(); });
    window.addEventListener('scroll', function () { if (!box.hidden) place(); }, { passive: true });
})();
