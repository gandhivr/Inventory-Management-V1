/*
 * Seller pages
 * - Seller Hub: daily sales bar chart (drawn to fit the card, with a tooltip on hover / arrow keys)
 * - Stock & price editor: marks changed rows, counts changes, warns before leaving with unsaved changes
 */
(function () {
    'use strict';

    function ready(fn) {
        if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); }
    }

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    var SVG_NS = 'http://www.w3.org/2000/svg';

    /* "2026-12-13" -> Date at local midnight (no time-zone shift) */
    function parseDay(s) {
        var p = String(s).split('-');
        return new Date(+p[0], +p[1] - 1, +p[2]);
    }

    /* ₹1,299 for whole amounts, ₹249.50 otherwise (same as store_money() in PHP) */
    function money(v) {
        var whole = Math.floor(v) === v;
        return '₹' + Number(v).toLocaleString('en-US', { minimumFractionDigits: whole ? 0 : 2, maximumFractionDigits: whole ? 0 : 2 });
    }

    /* Axis labels: ₹0, ₹500, ₹2k, ₹1.5k */
    function shortMoney(v) {
        if (v >= 1000) {
            var k = v / 1000;
            return '₹' + (Math.round(k * 10) / 10).toString() + 'k';
        }
        return '₹' + Math.round(v);
    }

    /* A "nice" step (1, 2, 2.5, 5 x 10^n) so the axis shows clean numbers */
    function niceStep(max, ticks) {
        var raw = max / ticks;
        var mag = Math.pow(10, Math.floor(Math.log10(raw)));
        var norm = raw / mag;
        var step = norm <= 1 ? 1 : norm <= 2 ? 2 : norm <= 2.5 ? 2.5 : norm <= 5 ? 5 : 10;
        return step * mag;
    }

    function el(name, attrs, parent) {
        var node = document.createElementNS(SVG_NS, name);
        Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
        if (parent) { parent.appendChild(node); }
        return node;
    }

    /* Bar with a 4px rounded top and a square base */
    function barPath(x, y, w, h) {
        var r = Math.min(4, w / 2, h);
        var y0 = y + h;
        return 'M' + x + ',' + y0 + 'V' + (y + r) + 'Q' + x + ',' + y + ' ' + (x + r) + ',' + y +
            'H' + (x + w - r) + 'Q' + (x + w) + ',' + y + ' ' + (x + w) + ',' + (y + r) + 'V' + y0 + 'Z';
    }

    function salesChart(box) {
        var data;
        try { data = JSON.parse(box.getAttribute('data-chart') || '[]'); } catch (e) { data = []; }
        if (!data.length) { return; }

        var tip = document.createElement('div');
        tip.className = 'sh-tip';
        tip.hidden = true;
        tip.setAttribute('aria-hidden', 'true');
        box.appendChild(tip);

        var live = document.createElement('div');
        live.className = 'st-sr';
        live.setAttribute('aria-live', 'polite');
        box.appendChild(live);

        var svg = null;
        var bars = [];
        var geom = null;
        var active = -1;

        function render() {
            var w = box.clientWidth;
            var h = box.clientHeight;
            if (w < 50 || h < 50) { return; }
            if (svg) { svg.parentNode.removeChild(svg); }
            bars = [];

            svg = el('svg', {
                width: w, height: h, role: 'img', tabindex: '0', focusable: 'true',
                'aria-label': 'Bar chart of daily sales for the last 30 days. Use the left and right arrow keys to read each day. The same numbers are in the table below the chart.'
            });
            box.insertBefore(svg, box.firstChild);

            var padL = 46, padR = 6, padT = 12, padB = 26;
            var plotW = w - padL - padR;
            var plotH = h - padT - padB;
            var max = 0;
            data.forEach(function (d) { if (d.v > max) { max = d.v; } });
            var step = niceStep(max > 0 ? max : 1000, 4);
            var top = step * Math.max(1, Math.ceil((max > 0 ? max : 1) / step));
            var y0 = padT + plotH;

            // Gridlines and value labels (hairlines, behind the bars)
            var gridG = el('g', { 'aria-hidden': 'true' }, svg);
            for (var t = 0; t <= top + step / 1000; t += step) {
                var y = Math.round(y0 - (t / top) * plotH) + 0.5;
                if (t > 0) { el('line', { x1: padL, x2: w - padR, y1: y, y2: y, 'class': 'grid' }, gridG); }
                var lbl = el('text', { x: padL - 8, y: y + 4, 'text-anchor': 'end', 'class': 'tick' }, gridG);
                lbl.textContent = shortMoney(t);
            }

            // Bars: at most 24px wide, 2px gap between neighbours
            var n = data.length;
            var slot = plotW / n;
            var bw = Math.max(2, Math.min(24, slot - 2));
            var barG = el('g', { 'aria-hidden': 'true' }, svg);
            data.forEach(function (d, i) {
                var cx = padL + i * slot + slot / 2;
                var bh = d.v > 0 ? Math.max(2, (d.v / top) * plotH) : 0;
                var node = null;
                if (bh > 0) {
                    node = el('path', { d: barPath(cx - bw / 2, y0 - bh, bw, bh), 'class': 'bar' }, barG);
                }
                bars.push({ node: node, cx: cx, top: y0 - bh });
            });
            el('line', { x1: padL, x2: w - padR, y1: y0 + 0.5, y2: y0 + 0.5, 'class': 'base' }, gridG);

            // Day labels: today on the right, then every few days going back, as space allows
            var every = Math.max(1, Math.ceil(56 / slot));
            var labG = el('g', { 'aria-hidden': 'true' }, svg);
            for (var i = n - 1; i >= 0; i -= every) {
                var day = parseDay(data[i].d);
                var tx = el('text', { x: bars[i].cx, y: y0 + 18, 'text-anchor': i === n - 1 ? 'end' : 'middle', 'class': 'tick' }, labG);
                if (i === n - 1) { tx.setAttribute('x', Math.min(bars[i].cx + bw / 2, w - padR)); }
                tx.textContent = i === n - 1 ? 'Today' : day.getDate() + ' ' + MONTHS[day.getMonth()];
            }

            // Hit areas: the whole column of each day, so thin or empty bars are easy to point at
            var hitG = el('g', {}, svg);
            data.forEach(function (d, i) {
                var hit = el('rect', { x: padL + i * slot, y: padT, width: slot, height: plotH + padB, 'class': 'hit' }, hitG);
                hit.addEventListener('mouseenter', function () { show(i); });
                hit.addEventListener('click', function () { show(i); });
            });
            svg.addEventListener('mouseleave', function () { if (document.activeElement !== svg) { hide(); } });
            svg.addEventListener('keydown', onKey);
            svg.addEventListener('focus', function () { show(active >= 0 ? active : lastWithSales()); });
            svg.addEventListener('blur', hide);

            geom = { w: w, padT: padT, y0: y0 };
            if (active >= 0 && !tip.hidden) { show(active); }
        }

        function lastWithSales() {
            for (var i = data.length - 1; i >= 0; i--) { if (data[i].v > 0) { return i; } }
            return data.length - 1;
        }

        function show(i) {
            if (!geom || i < 0 || i >= data.length) { return; }
            if (active >= 0 && bars[active] && bars[active].node) { bars[active].node.classList.remove('is-active'); }
            active = i;
            var b = bars[i];
            if (b.node) { b.node.classList.add('is-active'); }
            var d = data[i];
            var day = parseDay(d.d);
            var dateText = DAYS[day.getDay()] + ' ' + day.getDate() + ' ' + MONTHS[day.getMonth()];
            var countText = d.o + (d.o === 1 ? ' order' : ' orders') + ' · ' + d.u + (d.u === 1 ? ' item' : ' items');

            tip.textContent = '';
            var strong = document.createElement('strong');
            strong.textContent = money(d.v);
            var s1 = document.createElement('span');
            s1.textContent = dateText;
            var s2 = document.createElement('span');
            s2.textContent = countText;
            tip.appendChild(strong); tip.appendChild(s1); tip.appendChild(s2);
            tip.hidden = false;

            var half = tip.offsetWidth / 2;
            var left = Math.max(half, Math.min(geom.w - half, b.cx));
            var topY = Math.max(tip.offsetHeight + 4, Math.min(b.top, geom.y0) - 8);
            tip.style.left = left + 'px';
            tip.style.top = topY + 'px';
            live.textContent = dateText + ': ' + money(d.v) + ', ' + countText;
        }

        function hide() {
            tip.hidden = true;
            if (active >= 0 && bars[active] && bars[active].node) { bars[active].node.classList.remove('is-active'); }
        }

        function onKey(e) {
            var next = active < 0 ? lastWithSales() : active;
            if (e.key === 'ArrowLeft') { next = Math.max(0, next - 1); }
            else if (e.key === 'ArrowRight') { next = Math.min(data.length - 1, next + 1); }
            else if (e.key === 'Home') { next = 0; }
            else if (e.key === 'End') { next = data.length - 1; }
            else if (e.key === 'Escape') { hide(); return; }
            else { return; }
            e.preventDefault();
            show(next);
        }

        render();
        var timer = null;
        if (window.ResizeObserver) {
            new ResizeObserver(function () { clearTimeout(timer); timer = setTimeout(render, 60); }).observe(box);
        } else {
            window.addEventListener('resize', function () { clearTimeout(timer); timer = setTimeout(render, 100); });
        }
    }

    /* ---------- Stock & price editor ---------- */
    function stockEditor(form) {
        var rows = Array.prototype.slice.call(form.querySelectorAll('tr[data-row]'));
        var countEl = form.querySelector('[data-change-count]');
        var saveBtn = form.querySelector('[data-save]');
        var resetBtn = form.querySelector('[data-reset]');
        var sending = false;

        function rowChanged(tr) {
            var changed = false;
            tr.querySelectorAll('input[data-orig]').forEach(function (input) {
                if (String(input.value).trim() !== input.getAttribute('data-orig')) { changed = true; }
            });
            return changed;
        }

        function refresh() {
            var n = 0;
            rows.forEach(function (tr) {
                var c = rowChanged(tr);
                tr.classList.toggle('is-changed', c);
                if (c) { n++; }
            });
            if (countEl) {
                countEl.textContent = n === 0 ? 'No changes yet' : n + (n === 1 ? ' product changed' : ' products changed');
                countEl.classList.toggle('none', n === 0);
            }
            if (saveBtn) { saveBtn.disabled = n === 0; }
            if (resetBtn) { resetBtn.disabled = n === 0; }
            form.setAttribute('data-dirty', n > 0 ? '1' : '0');
        }

        form.addEventListener('input', refresh);
        if (resetBtn) {
            resetBtn.addEventListener('click', function () {
                form.querySelectorAll('input[data-orig]').forEach(function (input) { input.value = input.getAttribute('data-orig'); });
                rows.forEach(function (tr) {
                    tr.classList.remove('has-error');
                    var err = tr.querySelector('.sp-err');
                    if (err) { err.parentNode.removeChild(err); }
                });
                refresh();
            });
        }
        form.addEventListener('submit', function () { sending = true; });
        window.addEventListener('beforeunload', function (e) {
            if (!sending && form.getAttribute('data-dirty') === '1') {
                e.preventDefault();
                e.returnValue = '';
            }
        });
        refresh();
    }

    ready(function () {
        var chart = document.getElementById('salesChart');
        if (chart) { salesChart(chart); }
        document.querySelectorAll('form[data-stock-editor]').forEach(stockEditor);
    });
})();
