/*
 * ProStock shop assistant widget
 * ------------------------------
 * Loaded on every non-admin page by includes/navbar.php, which sets
 * window.PROSTOCK_CHAT = { role, username, csrf }.
 *
 * - Loads its own stylesheet (css/chatbot.css) and only then shows the chat button.
 * - The panel is built the first time it is opened, so a page load costs almost nothing.
 * - Replies are HTML-escaped first; only then a tiny markdown subset is applied
 *   (**bold**, *italic*, `code`, "- " and "1. " lists). Cards, links and images from the server are
 *   built with textContent, and links / images are only accepted as relative paths to our own
 *   .php pages / files in uploads/.
 * - The conversation lives in sessionStorage (this tab only) under a key tied to the signed-in user
 *   and session. Chats of other users or older sessions are deleted on load and on logout.
 */
(function () {
    'use strict';

    var cfg = window.PROSTOCK_CHAT;
    if (!cfg || cfg.role === 'admin' || window.__prostockChatLoaded) { return; }
    window.__prostockChatLoaded = true;

    var ROLE = cfg.role === 'supplier' ? 'supplier' : (cfg.role === 'buyer' ? 'buyer' : 'guest');
    var BASE = (function () {
        var s = document.currentScript;
        var src = (s && s.src) || '';
        var i = src.indexOf('js/chatbot.js');
        return i >= 0 ? src.slice(0, i) : '';
    })();
    var API_URL = BASE + 'chatbot-api.php';
    var CSS_URL = BASE + 'css/chatbot.css?v=3';
    var MAX_LEN = 500;
    var KEEP = 40;
    var HREF_RE = /^[a-z0-9][a-z0-9\-]*\.php(\?[A-Za-z0-9_\-.%=&+]*)?(#[A-Za-z0-9_\-]+)?$/;
    var IMG_RE = /^uploads\/[A-Za-z0-9_\-\/.]+\.(?:jpe?g|png|gif|webp)$/i;
    var mq = function (q) { return window.matchMedia ? window.matchMedia(q) : { matches: false }; };
    var reduceMotion = mq('(prefers-reduced-motion: reduce)');
    var coarsePointer = mq('(pointer: coarse)').matches;

    var META = {
        supplier: { title: 'Seller assistant', sub: 'Orders, stock and sales from your store', fab: 'Seller assistant', icon: 'fa-store',
                    placeholder: 'Ask about orders, stock or sales...' },
        buyer:    { title: 'ProStock assistant', sub: 'Answers from live shop data', fab: 'Ask ProStock', icon: 'fa-robot',
                    placeholder: 'Ask about products or your orders...' },
        guest:    { title: 'ProStock assistant', sub: 'Answers from live shop data', fab: 'Ask ProStock', icon: 'fa-robot',
                    placeholder: 'What are you looking for?' }
    }[ROLE];
    var CHIPS = {
        supplier: ['Orders to handle', 'Low stock', 'Sales last 30 days', 'How do I import a CSV?'],
        buyer:    ['Where is my order?', "What's in my cart?", 'New arrivals', 'Gifts under ₹1000'],
        guest:    ['Best sellers', 'Under ₹500', 'Show me categories', 'How do I start selling?']
    }[ROLE];

    function welcomeText() {
        var hi = cfg.username ? 'Hi ' + String(cfg.username).replace(/[*`]/g, '') + '! ' : 'Hi! ';
        if (ROLE === 'supplier') {
            return hi + 'I can show orders to handle, low stock, your sales and best sellers, explain CSV import, or draft a product description.';
        }
        if (ROLE === 'buyer') {
            return hi + 'I can find and compare products, show your cart and wishlist, or tell you where an order is.';
        }
        return hi + "I'm the ProStock shop assistant. Tell me what you're looking for, for example *shoes under 3000* or *best sellers*.";
    }

    /* ---------------------------------------------------------------- saved conversation */

    function hash(str) {
        var h = 2166136261;
        for (var i = 0; i < str.length; i++) {
            h ^= str.charCodeAt(i);
            h = Math.imul(h, 16777619);
        }
        return (h >>> 0).toString(36);
    }
    var STORE_PREFIX = 'prostock_chat';
    // Tied to role + user + this login session (the CSRF token changes when the session ends)
    var storeKey = STORE_PREFIX + ':v3:' + hash(ROLE + '|' + (cfg.username || '') + '|' + (cfg.csrf || ''));

    function forgetChats(keepKey) {
        try {
            for (var i = sessionStorage.length - 1; i >= 0; i--) {
                var k = sessionStorage.key(i);
                if (k && k.indexOf(STORE_PREFIX) === 0 && k !== keepKey) { sessionStorage.removeItem(k); }
            }
        } catch (e) { /* storage blocked: nothing saved anyway */ }
    }
    forgetChats(storeKey);
    document.addEventListener('click', function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (a && /(^|\/)logout\.php(\?|#|$)/.test(a.getAttribute('href') || '')) { forgetChats(''); }
    }, true);

    var state = (function () {
        try {
            var v = JSON.parse(sessionStorage.getItem(storeKey) || 'null');
            if (v && Array.isArray(v.msgs)) {
                return { msgs: v.msgs.slice(-KEEP), chips: Array.isArray(v.chips) ? v.chips : null };
            }
        } catch (e) { /* ignore */ }
        return { msgs: [], chips: null };
    })();
    function saveState() {
        try { sessionStorage.setItem(storeKey, JSON.stringify({ msgs: state.msgs.slice(-KEEP), chips: state.chips })); } catch (e) { /* full or blocked */ }
    }

    /* ---------------------------------------------------------------- safe rendering */

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function inline(text) {
        var s = esc(text); // escape FIRST, then add our own tags around already-escaped text
        s = s.replace(/`([^`]+)`/g, '<code>$1</code>');
        s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/(^|[\s(])\*([^*\s][^*]*)\*(?=$|[\s).,!?:;])/g, '$1<em>$2</em>');
        return s;
    }
    function formatMessage(raw) {
        var lines = String(raw == null ? '' : raw).replace(/\r\n?/g, '\n').split('\n');
        var html = [];
        var list = null;
        function closeList() {
            if (list) { html.push('</' + list + '>'); list = null; }
        }
        lines.forEach(function (line) {
            var t = line.trim();
            var m;
            if ((m = /^[-*•]\s+(.*)$/.exec(t))) {
                if (list !== 'ul') { closeList(); html.push('<ul>'); list = 'ul'; }
                html.push('<li>' + inline(m[1]) + '</li>');
            } else if ((m = /^\d{1,2}[.)]\s+(.*)$/.exec(t))) {
                if (list !== 'ol') { closeList(); html.push('<ol>'); list = 'ol'; }
                html.push('<li>' + inline(m[1]) + '</li>');
            } else {
                closeList();
                html.push(t === '' ? '<div class="ec-chat-gap"></div>' : '<p>' + inline(t.replace(/^#{1,6}\s+/, '')) + '</p>');
            }
        });
        closeList();
        return html.join('');
    }
    function safeHref(h) {
        return (typeof h === 'string' && h.length <= 300 && HREF_RE.test(h)) ? BASE + h : null;
    }
    function safeImg(s) {
        return (typeof s === 'string' && s.indexOf('..') < 0 && IMG_RE.test(s)) ? BASE + s : null;
    }
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text != null) { n.textContent = String(text); }
        return n;
    }
    function icon(name) {
        var i = document.createElement('i');
        i.className = 'fas ' + name;
        i.setAttribute('aria-hidden', 'true');
        return i;
    }
    function oneOf(v, list, fallback) {
        return list.indexOf(v) >= 0 ? v : fallback;
    }
    function wait(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, Math.max(0, ms)); });
    }

    /* ---------------------------------------------------------------- cards */

    function productCard(c) {
        var href = safeHref(c.href);
        var card = el(href ? 'a' : 'div', 'ec-chat-pcard');
        if (href) { card.href = href; }
        var thumb = el('span', 'ec-chat-thumb');
        thumb.setAttribute('aria-hidden', 'true');
        var src = safeImg(c.image);
        if (src) {
            var img = el('img');
            img.src = src;
            img.alt = '';
            img.loading = 'lazy';
            img.decoding = 'async';
            img.width = 56;
            img.height = 42;
            thumb.appendChild(img);
        } else {
            thumb.appendChild(icon('fa-box-open'));
        }
        var info = el('span', 'ec-chat-pinfo');
        info.appendChild(el('span', 'ec-chat-pname', c.title));
        var meta = el('span', 'ec-chat-pmeta');
        meta.appendChild(el('span', 'ec-chat-price', c.price));
        if (c.stock) { meta.appendChild(el('span', 'ec-chat-stock ' + oneOf(c.level, ['in', 'low', 'out'], 'in'), c.stock)); }
        if (typeof c.rating === 'number' && isFinite(c.rating)) {
            var r = el('span', 'ec-chat-rating');
            r.appendChild(icon('fa-star'));
            r.appendChild(document.createTextNode(' ' + c.rating.toFixed(1) + (c.reviews ? ' (' + (c.reviews | 0) + ')' : '')));
            r.setAttribute('aria-label', 'Rated ' + c.rating.toFixed(1) + ' out of 5');
            meta.appendChild(r);
        }
        info.appendChild(meta);
        var sub = [c.store, c.note].filter(function (x) { return typeof x === 'string' && x; }).join(' · ');
        if (sub) { info.appendChild(el('span', 'ec-chat-note', sub)); }
        card.appendChild(thumb);
        card.appendChild(info);
        if (href) {
            var cta = el('span', 'ec-chat-cta', c.cta || 'View');
            cta.appendChild(icon('fa-chevron-right'));
            card.appendChild(cta);
        }
        return card;
    }

    function orderCard(c) {
        var href = safeHref(c.href);
        var card = el(href ? 'a' : 'div', 'ec-chat-ocard');
        if (href) { card.href = href; }
        var top = el('span', 'ec-chat-ocard-top');
        top.appendChild(el('strong', 'ec-chat-ocard-title', c.title));
        top.appendChild(el('span', 'ec-chat-status s-' + oneOf(c.status, ['pending', 'processing', 'shipped', 'completed', 'cancelled'], 'pending'), c.status_label || 'Pending'));
        card.appendChild(top);
        var meta = [c.date, c.items, c.total].filter(function (x) { return typeof x === 'string' && x; }).join(' · ');
        if (meta) { card.appendChild(el('span', 'ec-chat-ocard-meta', meta)); }
        if (Array.isArray(c.steps) && c.steps.length) {
            var ol = el('ol', 'ec-chat-steps');
            ol.setAttribute('aria-label', 'Order progress');
            c.steps.slice(0, 6).forEach(function (s) {
                if (!s) { return; }
                var st = oneOf(s.state, ['done', 'current', 'todo', 'cancelled'], 'todo');
                var li = el('li', 'ec-chat-step ' + st);
                if (st === 'current') { li.setAttribute('aria-current', 'step'); }
                li.appendChild(el('b', '', s.label));
                li.appendChild(el('small', '', s.time || (st === 'current' ? 'Now' : (st === 'todo' ? 'Not yet' : ''))));
                ol.appendChild(li);
            });
            card.appendChild(ol);
        }
        if (c.note) { card.appendChild(el('span', 'ec-chat-ocard-note', c.note)); }
        if (href) {
            var cta = el('span', 'ec-chat-cta', c.cta || 'Open order');
            cta.appendChild(icon('fa-chevron-right'));
            card.appendChild(cta);
        }
        return card;
    }

    function compareCard(c) {
        if (!Array.isArray(c.columns) || c.columns.length !== 2 || !Array.isArray(c.rows)) { return null; }
        var box = el('div', 'ec-chat-compare');
        var table = el('table');
        table.appendChild(el('caption', 'ec-chat-sr', 'Comparison of ' + c.columns[0].title + ' and ' + c.columns[1].title));
        var thead = el('thead');
        var tr = el('tr');
        tr.appendChild(el('td'));
        c.columns.forEach(function (col) {
            var th = el('th');
            th.scope = 'col';
            var href = safeHref(col.href);
            var head = el(href ? 'a' : 'span', 'ec-chat-cmp-head');
            if (href) { head.href = href; }
            var src = safeImg(col.image);
            if (src) {
                var img = el('img');
                img.src = src;
                img.alt = '';
                img.loading = 'lazy';
                head.appendChild(img);
            }
            head.appendChild(el('span', '', col.title));
            th.appendChild(head);
            tr.appendChild(th);
        });
        thead.appendChild(tr);
        table.appendChild(thead);
        var tbody = el('tbody');
        c.rows.forEach(function (r) {
            if (!r || !Array.isArray(r.values)) { return; }
            var row = el('tr');
            var th = el('th', '', r.label);
            th.scope = 'row';
            row.appendChild(th);
            [0, 1].forEach(function (i) {
                row.appendChild(el('td', r.best === i ? 'best' : '', r.values[i] != null && r.values[i] !== '' ? r.values[i] : '-'));
            });
            tbody.appendChild(row);
        });
        table.appendChild(tbody);
        box.appendChild(table);
        return box;
    }

    function statsCard(c) {
        if (!Array.isArray(c.items)) { return null; }
        var box = el('div', 'ec-chat-stats');
        if (c.title) { box.appendChild(el('h3', 'ec-chat-stats-title', c.title)); }
        var dl = el('dl');
        c.items.slice(0, 6).forEach(function (it) {
            if (!it) { return; }
            var d = el('div');
            d.appendChild(el('dt', '', it.label));
            d.appendChild(el('dd', '', it.value));
            dl.appendChild(d);
        });
        box.appendChild(dl);
        return box;
    }

    function copyLabel(btn, iconName, text) {
        btn.textContent = '';
        btn.appendChild(icon(iconName));
        btn.appendChild(document.createTextNode(' ' + text));
    }
    function fallbackCopy(text) {
        var ta = el('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(ta);
        return ok;
    }
    function draftCard(c) {
        var text = typeof c.text === 'string' ? c.text : '';
        var box = el('div', 'ec-chat-draft');
        var head = el('div', 'ec-chat-draft-head');
        head.appendChild(el('span', '', c.title || 'Draft'));
        var btn = el('button', 'ec-chat-copy');
        btn.type = 'button';
        btn.setAttribute('aria-label', 'Copy the draft');
        copyLabel(btn, 'fa-copy', 'Copy');
        btn.addEventListener('click', function () {
            function done(ok) {
                copyLabel(btn, ok ? 'fa-check' : 'fa-copy', ok ? 'Copied' : 'Copy failed');
                setTimeout(function () { copyLabel(btn, 'fa-copy', 'Copy'); }, 1800);
            }
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(fallbackCopy(text)); });
            } else {
                done(fallbackCopy(text));
            }
        });
        head.appendChild(btn);
        box.appendChild(head);
        box.appendChild(el('pre', '', text));
        return box;
    }

    function renderCards(cards) {
        if (!Array.isArray(cards) || !cards.length) { return null; }
        var wrap = el('div', 'ec-chat-cards');
        cards.slice(0, 6).forEach(function (c) {
            if (!c || typeof c !== 'object') { return; }
            var node = null;
            if (c.type === 'product') { node = productCard(c); }
            else if (c.type === 'order') { node = orderCard(c); }
            else if (c.type === 'compare') { node = compareCard(c); }
            else if (c.type === 'stats') { node = statsCard(c); }
            else if (c.type === 'draft') { node = draftCard(c); }
            if (node) {
                node.style.setProperty('--i', String(wrap.childNodes.length));
                wrap.appendChild(node);
            }
        });
        return wrap.childNodes.length ? wrap : null;
    }

    function renderActions(list) {
        if (!Array.isArray(list) || !list.length) { return null; }
        var wrap = el('div', 'ec-chat-actions');
        list.slice(0, 3).forEach(function (a) {
            var href = a && safeHref(a.href);
            if (!href || !a.label) { return; }
            var link = el('a', 'ec-chat-action', a.label);
            link.href = href;
            link.appendChild(icon('fa-arrow-right'));
            wrap.appendChild(link);
        });
        return wrap.childNodes.length ? wrap : null;
    }

    /* ---------------------------------------------------------------- widget */

    var fab, panel, msgBox, chipBox, input, sendBtn, countEl;
    var built = false;
    var isOpen = false;
    var busy = false;
    var unread = false;
    var coolUntil = 0;
    var coolTimer = null;

    function updateFabLabel() {
        fab.setAttribute('aria-label', isOpen ? 'Close ' + META.title : 'Open ' + META.title + (unread ? ' (new reply)' : ''));
    }

    function setUnread(on) {
        unread = on;
        fab.classList.toggle('has-unread', on);
        updateFabLabel();
    }

    function createFab() {
        fab = el('button', 'ec-chat-fab' + (ROLE === 'supplier' ? ' is-supplier' : ''));
        fab.type = 'button';
        fab.setAttribute('aria-haspopup', 'dialog');
        fab.setAttribute('aria-expanded', 'false');
        fab.setAttribute('aria-controls', 'ecChatPanel');
        var ic = el('span', 'ec-chat-fab-icon');
        ic.setAttribute('aria-hidden', 'true');
        var openIcon = icon('fa-comment-dots');
        openIcon.classList.add('ic-open');
        var closeIcon = icon('fa-xmark');
        closeIcon.classList.add('ic-close');
        ic.appendChild(openIcon);
        ic.appendChild(closeIcon);
        fab.appendChild(ic);
        var label = el('span', 'ec-chat-fab-label', META.fab);
        label.setAttribute('aria-hidden', 'true');
        fab.appendChild(label);
        var dot = el('span', 'ec-chat-fab-unread');
        dot.setAttribute('aria-hidden', 'true');
        fab.appendChild(dot);
        updateFabLabel();
        fab.addEventListener('click', function () {
            if (isOpen) { closePanel(true); } else { openPanel(); }
        });
        document.body.appendChild(fab);
        document.body.classList.add('ec-has-chat');
    }

    function iconButton(name, label) {
        var b = el('button', 'ec-chat-icon-btn');
        b.type = 'button';
        b.setAttribute('aria-label', label);
        b.title = label;
        b.appendChild(icon(name));
        return b;
    }

    function buildPanel() {
        if (built) { return; }
        built = true;

        panel = el('section', 'ec-chat-panel' + (ROLE === 'supplier' ? ' is-supplier' : ''));
        panel.id = 'ecChatPanel';
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-modal', 'false');
        panel.setAttribute('aria-labelledby', 'ecChatTitle');

        var head = el('div', 'ec-chat-head');
        var info = el('div', 'ec-chat-head-info');
        var avatar = el('span', 'ec-chat-avatar');
        avatar.setAttribute('aria-hidden', 'true');
        avatar.appendChild(icon(META.icon));
        var titles = el('div', 'ec-chat-titles');
        var title = el('h2', 'ec-chat-title', META.title);
        title.id = 'ecChatTitle';
        titles.appendChild(title);
        titles.appendChild(el('p', 'ec-chat-sub', META.sub));
        info.appendChild(avatar);
        info.appendChild(titles);
        var actions = el('div', 'ec-chat-head-actions');
        var clearBtn = iconButton('fa-trash-can', 'Clear chat');
        var closeBtn = iconButton('fa-xmark', 'Close assistant');
        actions.appendChild(clearBtn);
        actions.appendChild(closeBtn);
        head.appendChild(info);
        head.appendChild(actions);

        msgBox = el('div', 'ec-chat-messages');
        msgBox.setAttribute('role', 'log');
        msgBox.setAttribute('aria-live', 'polite');
        msgBox.setAttribute('aria-relevant', 'additions');
        msgBox.setAttribute('aria-label', 'Conversation');
        msgBox.tabIndex = 0;

        chipBox = el('div', 'ec-chat-suggestions');
        chipBox.setAttribute('role', 'group');
        chipBox.setAttribute('aria-label', 'Suggested questions');

        var form = el('form', 'ec-chat-form');
        form.noValidate = true;
        var field = el('div', 'ec-chat-field');
        var label = el('label', 'ec-chat-sr', 'Message');
        label.htmlFor = 'ecChatInput';
        input = el('textarea', 'ec-chat-input');
        input.id = 'ecChatInput';
        input.rows = 1;
        input.maxLength = MAX_LEN;
        input.placeholder = META.placeholder;
        input.setAttribute('autocomplete', 'off');
        input.setAttribute('enterkeyhint', 'send');
        input.setAttribute('aria-describedby', 'ecChatHint');
        field.appendChild(label);
        field.appendChild(input);
        sendBtn = el('button', 'ec-chat-send');
        sendBtn.type = 'submit';
        sendBtn.setAttribute('aria-label', 'Send message');
        sendBtn.appendChild(icon('fa-paper-plane'));
        sendBtn.disabled = true;
        form.appendChild(field);
        form.appendChild(sendBtn);

        var foot = el('div', 'ec-chat-foot');
        var hint = el('span', '', coarsePointer ? 'Answers come from live shop data' : 'Enter to send · Shift+Enter for a new line');
        hint.id = 'ecChatHint';
        countEl = el('span', 'ec-chat-count');
        foot.appendChild(hint);
        foot.appendChild(countEl);

        panel.appendChild(head);
        panel.appendChild(msgBox);
        panel.appendChild(chipBox);
        panel.appendChild(form);
        panel.appendChild(foot);
        document.body.appendChild(panel);
        void panel.offsetWidth; // apply the closed state first so the opening animation runs

        closeBtn.addEventListener('click', function () { closePanel(true); });
        clearBtn.addEventListener('click', clearChat);
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            send(input.value);
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && e.keyCode !== 229) {
                e.preventDefault();
                send(input.value);
            }
        });
        input.addEventListener('input', onInput);

        restore();
    }

    function onInput() {
        input.style.height = 'auto';
        var border = input.offsetHeight - input.clientHeight;
        input.style.height = Math.min(input.scrollHeight + border, 128) + 'px';
        var n = input.value.length;
        countEl.textContent = n > MAX_LEN - 100 ? n + ' / ' + MAX_LEN : '';
        countEl.classList.toggle('over', n >= MAX_LEN);
        updateSendState();
    }

    function updateSendState() {
        var cooling = Date.now() < coolUntil;
        sendBtn.disabled = busy || cooling || !input.value.trim();
        Array.prototype.forEach.call(chipBox.querySelectorAll('button'), function (b) { b.disabled = busy || cooling; });
    }

    function scrollToEnd(smooth) {
        var top = msgBox.scrollHeight;
        if (msgBox.scrollTo) {
            msgBox.scrollTo({ top: top, behavior: smooth && !reduceMotion.matches ? 'smooth' : 'auto' });
        } else {
            msgBox.scrollTop = top;
        }
    }

    /** Long answers: show where they start. Short ones: scroll to the bottom. */
    function scrollToRow(row) {
        var end = msgBox.scrollHeight - msgBox.clientHeight;
        var top = row.offsetHeight > msgBox.clientHeight - 32 ? row.offsetTop - 12 : end;
        top = Math.max(0, Math.min(top, end));
        if (msgBox.scrollTo) {
            msgBox.scrollTo({ top: top, behavior: reduceMotion.matches ? 'auto' : 'smooth' });
        } else {
            msgBox.scrollTop = top;
        }
    }

    function renderMessage(m, animate) {
        var isUser = m.from === 'user';
        var row = el('div', 'ec-chat-msg ' + (isUser ? 'is-user' : 'is-bot') + (m.error ? ' is-error' : '') + (animate ? '' : ' no-anim'));
        var bubble = el('div', 'ec-chat-bubble');
        if (isUser) {
            bubble.textContent = String(m.text || '');
        } else {
            bubble.innerHTML = formatMessage(m.text);
        }
        bubble.insertBefore(el('span', 'ec-chat-sr', isUser ? 'You said: ' : 'Assistant: '), bubble.firstChild);
        row.appendChild(bubble);
        if (!isUser) {
            var cards = renderCards(m.cards);
            if (cards) { row.appendChild(cards); }
            var acts = renderActions(m.actions);
            if (acts) { row.appendChild(acts); }
        }
        msgBox.appendChild(row);
        return row;
    }

    function renderChips(list) {
        var chips = (Array.isArray(list) && list.length ? list : CHIPS).filter(function (t) { return typeof t === 'string' && t; }).slice(0, 4);
        state.chips = chips;
        chipBox.textContent = '';
        chips.forEach(function (text, i) {
            var b = el('button', 'ec-chat-chip', text);
            b.type = 'button';
            b.style.setProperty('--i', String(i));
            b.addEventListener('click', function () { send(text); });
            chipBox.appendChild(b);
        });
        updateSendState();
    }

    function restore() {
        msgBox.textContent = '';
        if (!state.msgs.length) {
            renderMessage({ from: 'bot', text: welcomeText() }, true);
            renderChips(CHIPS);
        } else {
            state.msgs.forEach(function (m) {
                if (m && (m.from === 'user' || m.from === 'bot')) { renderMessage(m, false); }
            });
            renderChips(state.chips || CHIPS);
        }
        scrollToEnd(false);
    }

    function clearChat() {
        state.msgs = [];
        state.chips = null;
        saveState();
        msgBox.textContent = '';
        renderMessage({ from: 'bot', text: welcomeText() }, true);
        renderChips(CHIPS);
        input.value = '';
        onInput();
        input.focus();
    }

    function showTyping() {
        var row = el('div', 'ec-chat-msg is-bot ec-chat-typing-row');
        var b = el('div', 'ec-chat-bubble ec-chat-typing');
        b.appendChild(el('span', 'ec-chat-sr', 'Assistant is typing'));
        for (var i = 0; i < 3; i++) { b.appendChild(el('span', 'ec-chat-dot')); }
        row.appendChild(b);
        msgBox.appendChild(row);
        scrollToEnd(true);
        return row;
    }

    function addReply(m, persist) {
        if (persist) {
            state.msgs.push(m);
            if (state.msgs.length > KEEP) { state.msgs = state.msgs.slice(-KEEP); }
            saveState();
        }
        var row = renderMessage(m, true);
        scrollToRow(row);
        if (!isOpen) { setUnread(true); }
    }

    function errorText(status) {
        if (status === 403) { return 'Your session has expired. Please refresh the page and try again.'; }
        if (status === 429) { return 'You are sending messages very quickly. Please wait a moment and try again.'; }
        if (status === 400 || status === 413) { return 'That message could not be sent. Please keep it under ' + MAX_LEN + ' characters.'; }
        return 'Something went wrong on the server. Please try again.';
    }

    function startCooldown(seconds) {
        coolUntil = Date.now() + Math.min(120, Math.max(1, seconds | 0)) * 1000;
        clearInterval(coolTimer);
        var tick = function () {
            var left = Math.ceil((coolUntil - Date.now()) / 1000);
            if (left <= 0) {
                clearInterval(coolTimer);
                input.placeholder = META.placeholder;
            } else {
                input.placeholder = 'Please wait ' + left + 's...';
            }
            updateSendState();
        };
        tick();
        coolTimer = setInterval(tick, 1000);
    }

    function pageProductId() {
        if (!/\/product\.php$/i.test(location.pathname)) { return 0; }
        var m = /[?&]id=(\d{1,9})(?:&|$)/.exec(location.search);
        return m ? parseInt(m[1], 10) : 0;
    }

    function send(text) {
        var clean = String(text == null ? '' : text).trim();
        if (!clean || busy || Date.now() < coolUntil) { return; }
        if (clean.length > MAX_LEN) { clean = clean.slice(0, MAX_LEN); }

        var recent = state.msgs.slice(-8).map(function (m) {
            return { from: m.from === 'user' ? 'user' : 'bot', text: String(m.text || '').slice(0, MAX_LEN) };
        });
        var userMsg = { from: 'user', text: clean };
        state.msgs.push(userMsg);
        saveState();
        renderMessage(userMsg, true);
        scrollToEnd(true);
        input.value = '';
        onInput();

        busy = true;
        msgBox.setAttribute('aria-busy', 'true');
        updateSendState();
        var typing = showTyping();
        var started = Date.now();
        var body = { message: clean, history: recent };
        var pid = pageProductId();
        if (pid) { body.product_id = pid; }

        var ctrl = window.AbortController ? new AbortController() : null;
        var timer = setTimeout(function () { if (ctrl) { ctrl.abort(); } }, 25000);

        fetch(API_URL, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': cfg.csrf || '' },
            body: JSON.stringify(body),
            signal: ctrl ? ctrl.signal : undefined
        }).then(function (res) {
            return res.json().then(function (data) {
                return { status: res.status, data: data };
            }, function () {
                return { status: res.status, data: null };
            });
        }).then(function (r) {
            // a short pause so instant answers don't flash; none when motion is reduced
            return wait((reduceMotion.matches ? 0 : 420) - (Date.now() - started)).then(function () { return r; });
        }).then(function (r) {
            if (typing.parentNode) { typing.parentNode.removeChild(typing); }
            var d = r.data;
            if (!d || d.ok !== true) {
                addReply({ from: 'bot', error: true, text: (d && typeof d.error === 'string' && d.error) || errorText(r.status) }, false);
                if (r.status === 429) { startCooldown((d && d.retry_after) || 30); }
                return;
            }
            addReply({
                from: 'bot',
                text: String(d.reply || ''),
                cards: Array.isArray(d.cards) ? d.cards : [],
                actions: Array.isArray(d.actions) ? d.actions : []
            }, true);
            renderChips(d.suggestions);
            saveState();
        }).catch(function () {
            if (typing.parentNode) { typing.parentNode.removeChild(typing); }
            addReply({ from: 'bot', error: true, text: 'I could not reach the shop server. Please check your connection and try again.' }, false);
        }).then(function () {
            clearTimeout(timer);
            busy = false;
            msgBox.removeAttribute('aria-busy');
            updateSendState();
        });
    }

    function focusLater(node) {
        setTimeout(function () {
            if (!isOpen) { return; }
            try { node.focus({ preventScroll: true }); } catch (e) { node.focus(); }
        }, reduceMotion.matches ? 0 : 80);
    }

    function openPanel() {
        buildPanel();
        isOpen = true;
        setUnread(false);
        panel.classList.add('open');
        fab.classList.add('is-open');
        fab.setAttribute('aria-expanded', 'true');
        updateFabLabel();
        document.documentElement.classList.add('ec-chat-lock');
        scrollToEnd(false);
        // Phones: don't pop up the keyboard straight away
        focusLater(coarsePointer ? msgBox : input);
    }

    function closePanel(returnFocus) {
        if (!isOpen) { return; }
        var hadFocus = panel.contains(document.activeElement);
        isOpen = false;
        panel.classList.remove('open');
        fab.classList.remove('is-open');
        fab.setAttribute('aria-expanded', 'false');
        updateFabLabel();
        document.documentElement.classList.remove('ec-chat-lock');
        if (returnFocus || hadFocus) {
            try { fab.focus({ preventScroll: true }); } catch (e) { fab.focus(); }
        }
    }

    document.addEventListener('keydown', function (e) {
        if ((e.key === 'Escape' || e.key === 'Esc') && isOpen) {
            closePanel(true);
        }
    });

    function init() {
        if (!document.body) { return; }
        var link = document.querySelector('link[data-ec-chat-css]');
        if (link) {
            createFab();
            return;
        }
        link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = CSS_URL;
        link.setAttribute('data-ec-chat-css', '');
        link.onload = function () { createFab(); };
        // No stylesheet = no button (an unstyled button would be worse than none)
        document.head.appendChild(link);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
