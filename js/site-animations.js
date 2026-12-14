/*
 * ProStock site motion for buyer, supplier and storefront pages (not loaded for admins).
 * Loaded from includes/navbar.php.
 *
 * - Header: stays sticky, slides away while scrolling down and comes back when scrolling up
 *   (not on short pages, never while the menu is open or something in the header has focus).
 *   Other scripts can bring it back with:  document.dispatchEvent(new CustomEvent('ps:header-show'))
 * - Pause button for the announcement strip under the header
 * - Back-to-top button
 * - Cards and table rows fade in once (14px rise) as they scroll into view; KPI numbers count up
 *
 * Only transform and opacity are animated. With prefers-reduced-motion the header simply stays put,
 * nothing fades or counts, and back-to-top jumps instead of scrolling smoothly.
 */
(function () {
    'use strict';

    var hdr = document.querySelector('header[data-ec-role]');
    if (hdr && hdr.getAttribute('data-ec-role') === 'admin') { return; }

    var root = document.documentElement;
    var reduced = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

    function ready(fn) {
        if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); }
    }

    function scrollTop() {
        return window.pageYOffset || root.scrollTop || 0;
    }

    /** Sticky header that hides on scroll down and returns on scroll up. */
    function initHeader() {
        var header = document.querySelector('.ec-header');
        if (!header) { return; }

        var hidden = false;
        var lockUntil = 0;
        var sticky = false;

        // Short placeholder on narrow phones ("Search products, categories and stores" was cut off)
        var search = header.querySelector('.ec-search input');
        if (search && window.matchMedia) {
            var fullPlaceholder = search.getAttribute('placeholder') || '';
            var narrow = window.matchMedia('(max-width: 480px)');
            var setPlaceholder = function () {
                search.setAttribute('placeholder', narrow.matches ? 'Search products & stores' : fullPlaceholder);
            };
            setPlaceholder();
            if (narrow.addEventListener) { narrow.addEventListener('change', setPlaceholder); }
        }

        function measure() {
            var h = header.offsetHeight;
            root.style.setProperty('--ec-header-h', h + 'px');
            root.style.setProperty('--ec-header-offset', (hidden ? 0 : Math.max(0, header.getBoundingClientRect().bottom)) + 'px');
            var pos = window.getComputedStyle(header).position;
            sticky = (pos === 'sticky' || pos === 'fixed');
        }

        if (reduced) {
            measure();
            window.addEventListener('resize', measure);
            window.addEventListener('scroll', function () {
                root.style.setProperty('--ec-header-offset', Math.max(0, header.getBoundingClientRect().bottom) + 'px');
            }, { passive: true });
            return;
        }

        root.classList.add('ec-hdr-auto'); // CSS: transition, and sticky on phones too
        measure();

        // Phones: after scrolling down, the header that slides back in shows only the logo row and
        // the search box. The category bar and the announcement strip below them are clipped away
        // (CSS .ec-header--compact uses --ec-cut), so the page underneath never jumps.
        var phone = window.matchMedia ? window.matchMedia('(max-width: 760px)') : null;
        var compact = false;
        var cut = 0;

        // A soft shadow under the short header (the header's own shadow is clipped away with the rest)
        var shade = document.createElement('div');
        shade.className = 'ec-hdr-shade';
        shade.setAttribute('aria-hidden', 'true');
        header.parentNode.insertBefore(shade, header.nextSibling);

        function cutHeight() {
            if (!phone || !phone.matches || !header.classList.contains('has-subbar')) { return 0; }
            var first = header.querySelector('.ec-cats') || header.querySelector('.ec-ticker');
            if (!first) { return 0; }
            return Math.max(0, Math.round(header.getBoundingClientRect().bottom - first.getBoundingClientRect().top));
        }

        function visibleHeight() {
            return header.offsetHeight - (compact ? cut : 0);
        }

        function setCompact(value) {
            if (value === compact) { return; }
            if (value) {
                cut = cutHeight();
                if (cut < 8) { return; }
                header.style.setProperty('--ec-cut', cut + 'px');
                shade.style.top = (header.offsetHeight - cut) + 'px';
            }
            compact = value;
            header.classList.toggle('ec-header--compact', value);
            if (!hidden) { root.style.setProperty('--ec-header-offset', visibleHeight() + 'px'); }
        }

        function menuOpen() {
            var nav = document.getElementById('ecNavWrap');
            return !!(nav && nav.classList.contains('open'));
        }

        function setHidden(value) {
            if (value === hidden) { return; }
            hidden = value;
            header.classList.toggle('ec-header--hidden', value);
            root.style.setProperty('--ec-header-offset', (value ? 0 : visibleHeight()) + 'px');
        }

        function canHide() {
            if (Date.now() < lockUntil || !sticky) { return false; }
            var nav = document.getElementById('ecNavWrap');
            if (nav && nav.classList.contains('open')) { return false; }
            var active = document.activeElement;
            if (active && active !== document.body && header.contains(active)) { return false; }
            // short pages: nothing to gain from hiding the header
            return root.scrollHeight > window.innerHeight * 1.8;
        }

        var lastY = scrollTop();
        var ticking = false;
        function onScroll() {
            ticking = false;
            var y = scrollTop();
            var h = header.offsetHeight;
            if (y <= h + 24) {
                setCompact(false);
                setHidden(false);
                lastY = y;
                if (!sticky) { root.style.setProperty('--ec-header-offset', Math.max(0, h - y) + 'px'); }
                return;
            }
            setCompact(!menuOpen() && !header.contains(document.activeElement));
            var dy = y - lastY;
            if (Math.abs(dy) < 6) { return; }
            if (dy > 0) {
                if (canHide()) { setHidden(true); }
            } else {
                setHidden(false);
            }
            lastY = y;
        }

        window.addEventListener('scroll', function () {
            if (!ticking) {
                ticking = true;
                window.requestAnimationFrame(onScroll);
            }
        }, { passive: true });

        var resizeTimer = 0;
        window.addEventListener('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function () {
                if (compact) { setCompact(false); }
                measure();
                onScroll();
            }, 120);
        });

        // Opening the menu shows the whole header again (the clip would cut the menu off)
        header.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('.ec-nav-toggle')) {
                setTimeout(function () { if (menuOpen()) { setCompact(false); } }, 0);
            }
        });

        // keyboard users tabbing into the header always see it
        header.addEventListener('focusin', function () { setCompact(false); setHidden(false); });

        // e.g. "Add to cart": show the header so the cart icon is visible, and keep it a moment
        document.addEventListener('ps:header-show', function () {
            setHidden(false);
            lockUntil = Date.now() + 2500;
        });
    }

    /** Pause / play button for the announcement strip (it already stands still for reduced motion). */
    function initTicker() {
        var ticker = document.querySelector('.ec-ticker');
        if (!ticker || reduced) { return; }
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'ec-ticker-toggle';
        btn.setAttribute('aria-label', 'Pause the moving announcements');
        btn.setAttribute('aria-pressed', 'false');
        btn.innerHTML = '<i class="fas fa-pause" aria-hidden="true"></i>';
        btn.addEventListener('click', function () {
            var paused = ticker.classList.toggle('is-paused');
            btn.setAttribute('aria-pressed', paused ? 'true' : 'false');
            btn.innerHTML = '<i class="fas ' + (paused ? 'fa-play' : 'fa-pause') + '" aria-hidden="true"></i>';
        });
        ticker.appendChild(btn);
    }

    /** Back-to-top button after scrolling down a bit. */
    function initBackToTop() {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'ec-back-top';
        btn.setAttribute('aria-label', 'Back to top');
        btn.title = 'Back to top';
        btn.innerHTML = '<i class="fas fa-arrow-up" aria-hidden="true"></i>';
        document.body.appendChild(btn);

        btn.addEventListener('click', function () {
            window.scrollTo({ top: 0, behavior: reduced ? 'auto' : 'smooth' });
            var target = document.querySelector('.ec-brand');
            if (target) { target.focus({ preventScroll: true }); }
        });

        var ticking = false;
        function update() {
            ticking = false;
            btn.classList.toggle('visible', scrollTop() > 480);
        }
        window.addEventListener('scroll', function () {
            if (!ticking) {
                ticking = true;
                window.requestAnimationFrame(update);
            }
        }, { passive: true });
        update();
    }

    /** Cards on buyer and seller pages fade in once (short rise, no 3D). */
    function initGlobalReveal() {
        if (reduced || typeof IntersectionObserver === 'undefined') { return; }
        var selector = [
            '.stat-card', '.dashboard-card', '.quick-actions', '.chart-card',
            '.analytics-table', '.analytics-header', '.checkout-card', '.payment-card',
            '.cart-item', '.cart-summary', '.info-card', '.order-details-card',
            '.profile-card', '.form-container', '.welcome', '.action-card',
            '.ec-role-card', '.ec-stat-card', '.pd-desc', '.pd-seller', '.st-welcome',
            '.page-header', '.st-card', '.bd-stat', '.od-card', '.od-track-card',
            '.ct-list', '.os-hero', '.rv', '.st-page-head', '.buyer-welcome', '.stat-item'
        ].join(', ');

        var nodes = document.querySelectorAll(selector);
        if (!nodes.length) { return; }

        root.classList.add('ec-anim');

        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('ec-in');
                    io.unobserve(entry.target);
                }
            });
        }, { threshold: 0.05, rootMargin: '0px 0px 40px 0px' });

        nodes.forEach(function (el, idx) {
            if (el.classList.contains('st-reveal')) { return; }
            el.classList.add('ec-reveal');
            el.style.setProperty('--ec-d', ((idx % 6) * 45) + 'ms');
            var rect = el.getBoundingClientRect();
            if (rect.top < window.innerHeight * 0.96) {
                el.classList.add('ec-in'); // already on screen: show at once
            } else {
                io.observe(el);
            }
        });
    }

    /** Order rows, cart lines and reviews: a short staggered fade-in. */
    function initRowCascade() {
        if (reduced || typeof IntersectionObserver === 'undefined') { return; }
        var rows = document.querySelectorAll('table tbody tr, .bd-order, .bd-cart-line, .ct-item, .od-item, .product-item, .order-item, .rv-item');
        if (!rows.length) { return; }

        root.classList.add('ec-anim');
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('ec-row-in');
                    io.unobserve(entry.target);
                }
            });
        }, { threshold: 0.04, rootMargin: '0px 0px 40px 0px' });

        rows.forEach(function (row, idx) {
            if (idx >= 30) { return; }
            row.classList.add('ec-row-reveal');
            row.style.setProperty('--ec-rd', ((idx % 10) * 35) + 'ms');
            var rect = row.getBoundingClientRect();
            if (rect.top < window.innerHeight * 0.98) {
                window.requestAnimationFrame(function () { row.classList.add('ec-row-in'); });
            } else {
                io.observe(row);
            }
        });
    }

    /** KPI numbers count up from 0 when they come into view. */
    function initCounters() {
        if (reduced || typeof IntersectionObserver === 'undefined') { return; }
        var els = document.querySelectorAll('.bd-stat strong, .stat-card h3, .stat-value, .stat-number, .ec-stat-card strong, .rv-score .big');
        if (!els.length) { return; }

        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) { return; }
                var el = entry.target;
                io.unobserve(el);

                var raw = el.textContent.trim();
                var m = raw.match(/^(₹?)\s*([0-9][0-9,]*)(?:\.(\d{1,2}))?$/);
                if (!m) { return; }

                var prefix = m[1] || '';
                var target = parseFloat(m[2].replace(/,/g, '') + (m[3] ? '.' + m[3] : ''));
                var decimals = m[3] ? m[3].length : 0;
                if (!isFinite(target) || target <= 0) { return; }

                var duration = 650;
                var start = performance.now();
                function tick(now) {
                    var t = Math.min(1, (now - start) / duration);
                    var eased = 1 - Math.pow(1 - t, 3);
                    el.textContent = prefix + (target * eased).toLocaleString('en-IN', {
                        minimumFractionDigits: decimals,
                        maximumFractionDigits: decimals
                    });
                    if (t < 1) {
                        window.requestAnimationFrame(tick);
                    } else {
                        el.textContent = raw; // exactly what the server printed
                    }
                }
                window.requestAnimationFrame(tick);
            });
        }, { threshold: 0.2 });

        els.forEach(function (el) { io.observe(el); });
    }

    ready(function () {
        if (!reduced) { root.classList.add('ec-motion'); }
        initHeader();
        initTicker();
        initBackToTop();
        initGlobalReveal();
        initRowCascade();
        initCounters();
    });
})();
