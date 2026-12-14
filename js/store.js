/*
 * ProStock storefront behaviour (small, no libraries). Loaded with "defer" by store_head_assets().
 *
 * - Toasts: flash messages (?success= / ?error= / ?added=) and "Added to cart" slide in at the corner.
 *   Success hides itself after a few seconds (paused while hovered / focused), errors stay until closed.
 *   Other scripts can use window.PSToast.show({ type, message, link }).
 * - Add to cart without a page reload (forms with data-add-to-cart): the photo flies to the cart icon,
 *   the badge bumps, a toast offers "View cart". Without JavaScript the form simply posts.
 * - Home banner slider: auto-play with progress bars, previous / pause / next, dots, swipe, keyboard.
 * - Product rails: arrow buttons for the sideways-scrolling rows on the home page.
 * - Product photos: shimmer placeholder until loaded, then a fade-in.
 * - Shop filters become a slide-in drawer on phones and tablets.
 * - Product page: hover zoom that follows the pointer, smooth quantity stepper, full-size viewer.
 * - Cards and section headings fade in once as they scroll into view.
 *
 * Only transform and opacity are animated, and motion is switched off for prefers-reduced-motion.
 */
(function () {
    'use strict';

    var reduced = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var finePointer = !!(window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches);

    function ready(fn) {
        if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); }
    }

    function send(form) {
        if (typeof form.requestSubmit === 'function') { form.requestSubmit(); } else { form.submit(); }
    }

    function each(list, fn) {
        Array.prototype.forEach.call(list, fn);
    }

    /** Restart a CSS animation class (e.g. a bump) even if it is already on the element. */
    function replay(el, cls) {
        if (!el || reduced) { return; }
        el.classList.remove(cls);
        void el.offsetWidth;
        el.classList.add(cls);
        el.addEventListener('animationend', function done(e) {
            if (e.target !== el) { return; }
            el.classList.remove(cls);
            el.removeEventListener('animationend', done);
        });
    }

    // =====================================================================
    // Toasts
    // =====================================================================
    var stack = null;

    /** The toast container: the server-rendered flash box if there is one, else a new one. */
    function toastStack() {
        if (stack && stack.parentNode === document.body) { return stack; }
        stack = document.querySelector('[data-flash-stack]');
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'st-flash';
            stack.setAttribute('data-flash-stack', '');
        }
        stack.setAttribute('aria-live', 'polite');
        if (stack.parentNode !== document.body) { document.body.appendChild(stack); }
        return stack;
    }

    function dismissToast(el) {
        if (!el || !el.parentNode || el.classList.contains('is-leaving')) { return; }
        var finished = false;
        function remove() {
            if (finished) { return; }
            finished = true;
            if (el.parentNode) { el.parentNode.removeChild(el); }
        }
        if (reduced) { remove(); return; }
        el.classList.add('is-leaving');
        el.addEventListener('animationend', function (e) {
            if (e.target === el && e.animationName === 'stToastOut') { remove(); }
        });
        setTimeout(remove, 450); // in case the animation event never comes
    }

    /** Close button, Escape key and (for timeout > 0) auto-dismiss that waits while hovered or focused. */
    function manageToast(el, timeout) {
        el.classList.add('is-managed');
        var close = el.querySelector('[data-flash-close]');
        if (close) {
            close.addEventListener('click', function () { dismissToast(el); });
        }
        el.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { dismissToast(el); }
        });
        if (!(timeout > 0)) { return; }

        if (reduced) {
            // no animations: plain timer, postponed while the pointer or focus is on the toast
            var check = function () {
                if (el.matches(':hover') || el.contains(document.activeElement)) {
                    setTimeout(check, 1000);
                } else {
                    dismissToast(el);
                }
            };
            setTimeout(check, timeout);
            return;
        }
        var bar = document.createElement('span');
        bar.className = 'st-toast-timer';
        bar.setAttribute('aria-hidden', 'true');
        bar.style.setProperty('--st-toast-time', timeout + 'ms');
        bar.addEventListener('animationend', function () { dismissToast(el); });
        el.appendChild(bar);
    }

    function el(tag, cls, text) {
        var node = document.createElement(tag);
        if (cls) { node.className = cls; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    /**
     * Show a toast. opts: type (success|error|info), message, title, name, detail, image,
     * link {href, text}, actions [{href, text, primary}], timeout (ms, 0 = stays), cart (bool).
     */
    function showToast(opts) {
        opts = opts || {};
        var type = opts.type || 'success';
        var box = el('div', 'st-alert st-alert-' + type + (opts.cart ? ' st-alert-cart' : ''));
        box.setAttribute('role', type === 'error' ? 'alert' : 'status');

        if (opts.image) {
            var img = el('img', 'st-toast-thumb');
            img.alt = '';
            img.src = opts.image;
            box.appendChild(img);
        } else {
            var icon = el('i', 'fas ' + (type === 'error' ? 'fa-circle-exclamation' : (type === 'info' ? 'fa-circle-info' : 'fa-circle-check')));
            icon.setAttribute('aria-hidden', 'true');
            box.appendChild(icon);
        }

        var text = el('span', 'st-alert-text');
        if (opts.title) {
            var title = el('strong');
            var tick = el('i', 'fas fa-circle-check');
            tick.setAttribute('aria-hidden', 'true');
            title.appendChild(tick);
            title.appendChild(document.createTextNode(' ' + opts.title));
            text.appendChild(title);
        }
        if (opts.name) { text.appendChild(el('b', '', opts.name)); }
        if (opts.message) { text.appendChild(document.createTextNode(opts.message)); }
        if (opts.detail) { text.appendChild(el('small', '', opts.detail)); }
        box.appendChild(text);

        if (opts.actions && opts.actions.length) {
            var row = el('div', 'st-alert-actions');
            opts.actions.forEach(function (a) {
                var link = el('a', 'st-btn st-btn-sm ' + (a.primary ? 'st-btn-primary' : 'st-btn-outline'), a.text);
                link.href = a.href;
                row.appendChild(link);
            });
            box.appendChild(row);
        } else if (opts.link) {
            var more = el('a', 'st-alert-link', opts.link.text + ' ');
            more.href = opts.link.href;
            var arrow = el('i', 'fas fa-arrow-right');
            arrow.setAttribute('aria-hidden', 'true');
            more.appendChild(arrow);
            box.appendChild(more);
        }

        var close = el('button', 'st-alert-close');
        close.type = 'button';
        close.setAttribute('data-flash-close', '');
        close.setAttribute('aria-label', 'Dismiss message');
        close.innerHTML = '<i class="fas fa-xmark" aria-hidden="true"></i>';
        box.appendChild(close);

        var s = toastStack();
        s.appendChild(box);
        var timeout = opts.timeout !== undefined ? opts.timeout
            : (type === 'error' ? 0 : Math.min(10000, 4500 + (box.textContent || '').length * 40));
        manageToast(box, timeout);

        // never more than three at once: the oldest goes first
        var open = s.querySelectorAll('.st-alert:not(.is-leaving)');
        if (open.length > 3) { dismissToast(open[0]); }
        return box;
    }

    window.PSToast = { show: showToast, dismiss: dismissToast };

    /** Messages printed by store_flash(): become managed toasts, and leave the URL so a reload does not repeat them. */
    function initFlash() {
        var server = document.querySelector('[data-flash-stack]');
        if (!server) { return; }
        toastStack();
        each(server.querySelectorAll('[data-flash]'), function (box) {
            var isError = box.getAttribute('data-flash') === 'error';
            manageToast(box, isError ? 0 : Math.min(10000, 4500 + (box.textContent || '').length * 40));
        });
        try {
            var url = new URL(window.location.href);
            ['success', 'error', 'added'].forEach(function (k) { url.searchParams.delete(k); });
            if (url.href !== window.location.href) { window.history.replaceState(window.history.state, '', url.href); }
        } catch (e) { /* old browser: keep the URL */ }
    }

    // =====================================================================
    // Product photos: shimmer until loaded, then fade in
    // =====================================================================
    function initImages(scope) {
        each((scope || document).querySelectorAll('[data-img]'), function (box) {
            if (box.getAttribute('data-img-ready') === '1') { return; }
            box.setAttribute('data-img-ready', '1');
            var img = box.querySelector('img');
            if (!img) { box.classList.add('is-loaded'); return; }
            function done() { box.classList.add('is-loaded'); }
            img.addEventListener('load', done);
            img.addEventListener('error', done);
            if (img.getAttribute('src') && img.complete) { done(); }
        });
    }

    // =====================================================================
    // Cart: badge, fly-to-cart animation, add without reload
    // =====================================================================
    function setCartCount(count, bump) {
        if (typeof count !== 'number' || isNaN(count)) { return; }
        each(document.querySelectorAll('[data-cart-count]'), function (badge) {
            badge.textContent = count;
            badge.style.display = count > 0 ? '' : 'none';
            if (bump) { replay(badge, 'is-bump'); }
        });
        if (bump) {
            each(document.querySelectorAll('[data-cart-target]'), function (t) { replay(t, 'is-bump'); });
        }
    }

    /** The cart icon that is visible right now (nav link on desktop, round icon on phones). */
    function visibleCartTarget() {
        var found = null;
        each(document.querySelectorAll('[data-cart-target]'), function (t) {
            if (found || t.offsetParent === null) { return; }
            var r = t.getBoundingClientRect();
            if (r.width > 0 && r.height > 0) { found = t; }
        });
        return found;
    }

    /** How far the header is still moved up (it may be sliding back in right now). */
    function headerShift(target) {
        var header = target.closest('.ec-header');
        if (!header || !window.DOMMatrixReadOnly) { return 0; }
        var t = window.getComputedStyle(header).transform;
        if (!t || t === 'none') { return 0; }
        try { return new window.DOMMatrixReadOnly(t).m42; } catch (e) { return 0; }
    }

    /** A copy of the product photo arcs up to the cart icon and shrinks into it. */
    function flyToCart(img, target, done) {
        var s = img.getBoundingClientRect();
        var icon = target.querySelector('i') || target;
        var t = icon.getBoundingClientRect();
        if (!s.width || !t.width || !document.body.animate) { done(); return; }

        var size = Math.round(Math.max(44, Math.min(84, s.width * 0.4, s.height * 0.6)));
        var sx = s.left + s.width / 2;
        var sy = s.top + s.height / 2;
        var tx = t.left + t.width / 2;
        var ty = t.top + t.height / 2 - headerShift(target);
        var dx = tx - sx;
        var dy = ty - sy;
        var end = 18 / size;
        var duration = 600;

        // the outer box moves sideways evenly, the photo inside rises faster at first: together a curve
        var wrap = el('div', 'ps-fly-x');
        wrap.setAttribute('aria-hidden', 'true');
        var clone = el('img', 'ps-fly');
        clone.alt = '';
        clone.src = img.currentSrc || img.src;
        clone.style.width = size + 'px';
        clone.style.height = size + 'px';
        clone.style.left = (sx - size / 2) + 'px';
        clone.style.top = (sy - size / 2) + 'px';
        wrap.appendChild(clone);
        document.body.appendChild(wrap);

        var finished = false;
        function finish() {
            if (finished) { return; }
            finished = true;
            if (wrap.parentNode) { wrap.parentNode.removeChild(wrap); }
            done();
        }
        wrap.animate([
            { transform: 'translateX(0)' },
            { transform: 'translateX(' + dx + 'px)' }
        ], { duration: duration, easing: 'cubic-bezier(.45, 0, .55, 1)', fill: 'forwards' });
        var flight = clone.animate([
            { transform: 'translateY(0) scale(1)', opacity: 1 },
            { transform: 'translateY(' + (dy * 0.8) + 'px) scale(' + ((1 + end) / 2) + ')', opacity: 1, offset: 0.6 },
            { transform: 'translateY(' + dy + 'px) scale(' + end + ')', opacity: 0.35 }
        ], { duration: duration, easing: 'cubic-bezier(.3, 0, .2, 1)', fill: 'forwards' });
        flight.onfinish = finish;
        setTimeout(finish, duration + 250);
    }

    function setBusy(form, btn, busy) {
        form.setAttribute('data-busy', busy ? '1' : '');
        form.classList.toggle('is-busy', busy);
        if (btn) { btn.setAttribute('aria-busy', busy ? 'true' : 'false'); }
    }

    /** The button says "Added" with a tick for a moment, then goes back to normal. */
    function showAdded(form, btn) {
        if (!btn) { setBusy(form, null, false); return; }
        if (!btn.hasAttribute('data-label')) { btn.setAttribute('data-label', btn.innerHTML); }
        var compact = btn.classList.contains('pcard-add');
        btn.innerHTML = compact
            ? '<i class="fas fa-check" aria-hidden="true"></i><span class="pcard-add-text">Added</span>'
            : '<i class="fas fa-check" aria-hidden="true"></i> <span>Added to cart</span>';
        btn.classList.add('is-added');
        clearTimeout(btn._psTimer);
        btn._psTimer = setTimeout(function () {
            btn.innerHTML = btn.getAttribute('data-label');
            btn.classList.remove('is-added');
            setBusy(form, btn, false);
        }, 1200);
    }

    /** Product page: keep the quantity limit and "already in your cart" note up to date. */
    function updateProductPage(form, data) {
        if (!form.classList.contains('pd-buy') || typeof data.available !== 'number') { return; }
        var input = form.querySelector('input[name="quantity"]');
        var note = document.querySelector('[data-in-cart-note]');
        var noteText = note ? note.querySelector('span') : null;
        if (input) {
            var max = Math.max(1, Math.min(99, data.available));
            input.max = max;
            input.value = 1;
            input.dispatchEvent(new CustomEvent('ps:qty-refresh'));
        }
        if (note && noteText && data.in_cart > 0) {
            note.hidden = false;
            noteText.textContent = data.available > 0
                ? 'You already have ' + data.in_cart + ' in your cart.'
                : 'All ' + data.in_cart + ' available are already in your cart.';
        }
        if (data.available <= 0) {
            each(form.querySelectorAll('button[type="submit"]'), function (b) { b.disabled = true; });
        }
    }

    function initAddToCart() {
        var lastSubmitter = null;
        // remember which submit button was used (for browsers without SubmitEvent.submitter)
        document.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('button[type="submit"], input[type="submit"]') : null;
            if (b) { lastSubmitter = b; }
        }, true);

        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!form.matches || !form.matches('form[data-add-to-cart]') || !window.fetch || !window.FormData) { return; }
            var submitter = e.submitter || (lastSubmitter && lastSubmitter.form === form ? lastSubmitter : null);
            if (submitter && submitter.name === 'buy_now') { return; } // "Buy now" goes to the cart page as before
            e.preventDefault();
            if (form.getAttribute('data-busy') === '1') { return; }

            var btn = form.querySelector('[data-add-main]') || form.querySelector('button[type="submit"]:not([name="buy_now"])');
            var qtyInput = form.querySelector('input[name="quantity"]');
            var qty = qtyInput ? Math.max(1, parseInt(qtyInput.value, 10) || 1) : 1;
            var started = Date.now();
            var answered = false;
            setBusy(form, btn, true);

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).then(function (res) {
                answered = true;
                return res.json().then(function (data) {
                    return { status: res.status, data: data };
                }, function () {
                    return { status: res.status, data: null };
                });
            }).then(function (result) {
                // keep the spinner up for a moment so a very fast answer doesn't just flicker
                var wait = reduced ? 0 : Math.max(0, 350 - (Date.now() - started));
                return new Promise(function (resolve) { setTimeout(function () { resolve(result); }, wait); });
            }).then(function (result) {
                var data = result.data;
                if (!data) {
                    // the server answered but not with JSON: don't send again (it may have been added)
                    setBusy(form, btn, false);
                    showToast({ type: 'error', message: 'We could not confirm that. Please check your cart.', link: { href: 'cart.php', text: 'View cart' } });
                    return;
                }
                if (data.login) { window.location.href = data.login; return; }      // guest: sign in first
                if (data.redirect) { window.location.href = data.redirect; return; }
                if (!data.ok) {
                    setBusy(form, btn, false);
                    setCartCount(data.cart_count, false);
                    showToast({ type: 'error', message: data.message || 'Something went wrong. Please try again.' });
                    return;
                }

                showAdded(form, btn);
                updateProductPage(form, data);
                document.dispatchEvent(new CustomEvent('ps:header-show'));

                var p = data.product || {};
                var detail = p.price_text ? (qty > 1 ? qty + ' × ' + p.price_text : p.price_text) : '';
                var announce = function () {
                    setCartCount(data.cart_count, true);
                    showToast({
                        type: 'success', cart: true, image: p.image || '', title: 'Added to cart',
                        name: p.name || '', detail: detail, timeout: 5000,
                        actions: [{ href: 'cart.php', text: 'View cart (' + data.cart_count + ')', primary: true }]
                    });
                };

                var card = form.closest('.pcard');
                var src = card ? card.querySelector('.pcard-media img') : document.querySelector('.pd-image img');
                var target = visibleCartTarget();
                if (!reduced && src && src.complete && src.naturalWidth && target) {
                    // give the header one frame to start sliding back before measuring
                    window.requestAnimationFrame(function () { flyToCart(src, target, announce); });
                } else {
                    announce();
                }
            }).catch(function () {
                setBusy(form, btn, false);
                if (!answered) {
                    // network problem before anything was sent back: fall back to a normal form post
                    HTMLFormElement.prototype.submit.call(form);
                }
            });
        });
    }

    // =====================================================================
    // Home banner slider
    // =====================================================================
    function initSlider() {
        var root = document.querySelector('[data-slider]');
        if (!root) { return; }
        var slides = Array.prototype.slice.call(root.querySelectorAll('[data-slide]'));
        if (slides.length < 2) { return; }

        var track = root.querySelector('[data-slider-track]');
        var dots = Array.prototype.slice.call(root.querySelectorAll('[data-slide-dot]'));
        var prevBtn = root.querySelector('[data-slide-prev]');
        var nextBtn = root.querySelector('[data-slide-next]');
        var toggle = root.querySelector('[data-slide-toggle]');
        var status = root.querySelector('[data-slide-status]');
        var n = slides.length;
        var cur = 0;
        var running = [];
        var autoplay = !reduced;
        var paused = { hover: false, focus: false, user: false, offscreen: false, swipe: false };

        slides.forEach(function (s, i) { if (s.classList.contains('is-active')) { cur = i; } });
        root.style.setProperty('--hs-interval', '6500ms');
        if (autoplay) { root.classList.add('is-autoplay'); } else if (toggle) { toggle.hidden = true; }

        function loadImage(slide) {
            var img = slide ? slide.querySelector('img[data-src]') : null;
            if (img) {
                img.src = img.getAttribute('data-src');
                img.removeAttribute('data-src');
            }
        }

        function updatePaused() {
            var p = paused.hover || paused.focus || paused.user || paused.offscreen || paused.swipe;
            root.classList.toggle('is-paused', p);
        }

        function go(index, dir, byUser) {
            index = (index + n) % n;
            if (index === cur) { return; }
            if (dir === undefined) { dir = index > cur ? 1 : -1; }
            var from = slides[cur];
            var to = slides[index];

            // finish a change that is still running (fast clicks)
            running.forEach(function (a) { try { a.cancel(); } catch (e) { /* ignore */ } });
            running = [];
            slides.forEach(function (s) { s.classList.remove('is-leaving'); s.style.transform = ''; });

            loadImage(to);
            loadImage(slides[(index + 1) % n]);
            root.classList.add('is-live');
            root.style.setProperty('--hs-dir', dir);

            from.classList.remove('is-active');
            to.classList.add('is-active');
            dots.forEach(function (d, i) {
                d.classList.toggle('is-active', i === index);
                if (i === index) { d.setAttribute('aria-current', 'true'); } else { d.removeAttribute('aria-current'); }
            });

            if (!reduced && to.animate) {
                // new slide fades in on top; the old slide's content drifts out the other way
                from.classList.add('is-leaving');
                var options = { duration: 560, easing: 'cubic-bezier(.4, 0, .2, 1)' };
                var fadeIn = to.animate([{ opacity: 0 }, { opacity: 1 }], options);
                running.push(fadeIn);
                each(from.querySelectorAll('.hs-copy, .hs-visual'), function (part) {
                    running.push(part.animate([
                        { opacity: 1, transform: 'none' },
                        { opacity: 0, transform: 'translateX(' + (-dir * 40) + 'px)' }
                    ], options));
                });
                fadeIn.onfinish = function () { from.classList.remove('is-leaving'); };
            }

            cur = index;
            if (byUser && status) {
                status.textContent = 'Slide ' + (index + 1) + ' of ' + n + ': ' + (to.getAttribute('data-slide-name') || '');
            }
        }

        if (prevBtn) { prevBtn.addEventListener('click', function () { go(cur - 1, -1, true); }); }
        if (nextBtn) { nextBtn.addEventListener('click', function () { go(cur + 1, 1, true); }); }
        dots.forEach(function (d) {
            d.addEventListener('click', function () { go(parseInt(d.getAttribute('data-slide-dot'), 10), undefined, true); });
        });

        if (toggle) {
            toggle.addEventListener('click', function () {
                paused.user = !paused.user;
                toggle.setAttribute('aria-pressed', paused.user ? 'true' : 'false');
                toggle.setAttribute('aria-label', paused.user ? 'Play the slideshow' : 'Pause the slideshow');
                toggle.innerHTML = '<i class="fas ' + (paused.user ? 'fa-play' : 'fa-pause') + '" aria-hidden="true"></i>';
                updatePaused();
            });
        }

        // the progress bar in the active dot is the timer: when it is full, the next slide comes
        root.addEventListener('animationend', function (e) {
            if (e.animationName === 'hsProgress' && autoplay) { go(cur + 1, 1, false); }
        });

        // stop while the pointer is over it or focus is inside (WCAG 2.2.2)
        root.addEventListener('mouseenter', function () { paused.hover = true; updatePaused(); });
        root.addEventListener('mouseleave', function () { paused.hover = false; updatePaused(); });
        root.addEventListener('focusin', function () { paused.focus = true; updatePaused(); });
        root.addEventListener('focusout', function (e) {
            if (!e.relatedTarget || !root.contains(e.relatedTarget)) { paused.focus = false; updatePaused(); }
        });

        // arrow keys move between slides (not while typing in the search box)
        root.addEventListener('keydown', function (e) {
            if (e.target.closest && e.target.closest('input, textarea, select')) { return; }
            if (e.key === 'ArrowRight') { e.preventDefault(); go(cur + 1, 1, true); }
            if (e.key === 'ArrowLeft') { e.preventDefault(); go(cur - 1, -1, true); }
        });

        // not visible on screen: no need to keep changing
        if ('IntersectionObserver' in window) {
            new IntersectionObserver(function (entries) {
                paused.offscreen = !entries[0].isIntersecting;
                updatePaused();
            }, { threshold: 0.2 }).observe(root);
        }

        // swipe on touch screens; the slide follows the finger a little
        var startX = 0, startY = 0, dx = 0, tracking = false, swiping = false, pointer = null, blockClick = false;
        track.addEventListener('pointerdown', function (e) {
            if (e.pointerType === 'mouse') { return; }
            tracking = true;
            swiping = false;
            pointer = e.pointerId;
            startX = e.clientX;
            startY = e.clientY;
            dx = 0;
        });
        track.addEventListener('pointermove', function (e) {
            if (!tracking || e.pointerId !== pointer) { return; }
            dx = e.clientX - startX;
            var dy = e.clientY - startY;
            if (!swiping) {
                if (Math.abs(dx) > 10 && Math.abs(dx) > Math.abs(dy) * 1.2) {
                    swiping = true;
                    paused.swipe = true;
                    updatePaused();
                } else if (Math.abs(dy) > 12) {
                    tracking = false; // the page is being scrolled
                    return;
                }
            }
            if (swiping && !reduced) { slides[cur].style.transform = 'translateX(' + (dx * 0.35) + 'px)'; }
        });
        function endSwipe() {
            if (!tracking) { return; }
            tracking = false;
            if (swiping) {
                blockClick = true;
                setTimeout(function () { blockClick = false; }, 60);
                var slide = slides[cur];
                if (Math.abs(dx) > 50) {
                    go(cur + (dx < 0 ? 1 : -1), dx < 0 ? 1 : -1, true);
                } else if (slide.style.transform) {
                    var from = slide.style.transform;
                    slide.style.transform = '';
                    if (!reduced && slide.animate) {
                        slide.animate([{ transform: from }, { transform: 'none' }], { duration: 250, easing: 'cubic-bezier(.22, 1, .36, 1)' });
                    }
                }
            }
            swiping = false;
            paused.swipe = false;
            updatePaused();
        }
        track.addEventListener('pointerup', endSwipe);
        track.addEventListener('pointercancel', endSwipe);
        track.addEventListener('click', function (e) {
            if (blockClick) { e.preventDefault(); e.stopPropagation(); }
        }, true);

        // fetch the next slide's photo once the page itself has finished loading
        function preloadNext() { loadImage(slides[(cur + 1) % n]); }
        if (document.readyState === 'complete') { setTimeout(preloadNext, 300); } else { window.addEventListener('load', preloadNext); }
        updatePaused();
    }

    // =====================================================================
    // Product rails: previous / next buttons
    // =====================================================================
    function initRails() {
        each(document.querySelectorAll('[data-rail]'), function (rail) {
            var nav = document.querySelector('[data-rail-nav="' + rail.id + '"]');
            if (!nav) { return; }
            var prev = nav.querySelector('[data-rail-prev]');
            var next = nav.querySelector('[data-rail-next]');

            function setOff(btn, off) {
                btn.setAttribute('aria-disabled', off ? 'true' : 'false');
                btn.classList.toggle('is-off', off);
            }
            function update() {
                var max = rail.scrollWidth - rail.clientWidth - 2;
                nav.classList.toggle('is-scrollable', max > 0);
                setOff(prev, rail.scrollLeft <= 2);
                setOff(next, rail.scrollLeft >= max);
            }
            function page(dir) {
                rail.scrollBy({ left: dir * Math.max(200, rail.clientWidth * 0.9), behavior: reduced ? 'auto' : 'smooth' });
            }
            prev.addEventListener('click', function () { if (prev.getAttribute('aria-disabled') !== 'true') { page(-1); } });
            next.addEventListener('click', function () { if (next.getAttribute('aria-disabled') !== 'true') { page(1); } });

            var frame = 0;
            rail.addEventListener('scroll', function () {
                if (!frame) { frame = window.requestAnimationFrame(function () { frame = 0; update(); }); }
            }, { passive: true });
            window.addEventListener('resize', update);
            update();
        });
    }

    // =====================================================================
    // Shop filters: slide-in drawer on phones and tablets
    // =====================================================================
    function initFilterDrawer() {
        var toggle = document.querySelector('[data-filter-toggle]');
        var panel = document.getElementById('shopFilters');
        if (!toggle || !panel) { return; }
        var backdrop = document.querySelector('[data-filter-backdrop]');
        var closeBtn = panel.querySelector('[data-filter-close]');
        var mq = window.matchMedia('(max-width: 900px)');
        var lastFocus = null;
        if (backdrop) { backdrop.hidden = false; }

        function isOpen() { return panel.classList.contains('open'); }

        function focusables() {
            return Array.prototype.filter.call(
                panel.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea'),
                function (x) { return x.offsetParent !== null; }
            );
        }

        function open() {
            lastFocus = document.activeElement;
            panel.classList.add('open');
            if (backdrop) { backdrop.classList.add('open'); }
            panel.setAttribute('role', 'dialog');
            panel.setAttribute('aria-modal', 'true');
            toggle.setAttribute('aria-expanded', 'true');
            document.body.style.overflow = 'hidden';
            setTimeout(function () { (closeBtn || panel).focus(); }, 60);
        }

        function close(restoreFocus) {
            panel.classList.remove('open');
            if (backdrop) { backdrop.classList.remove('open'); }
            panel.removeAttribute('role');
            panel.removeAttribute('aria-modal');
            toggle.setAttribute('aria-expanded', 'false');
            document.body.style.overflow = '';
            if (restoreFocus !== false && lastFocus && lastFocus.focus) { lastFocus.focus(); }
        }

        toggle.addEventListener('click', function () {
            if (!mq.matches) { return; }
            if (isOpen()) { close(); } else { open(); }
        });
        if (closeBtn) { closeBtn.addEventListener('click', function () { close(); }); }
        if (backdrop) { backdrop.addEventListener('click', function () { close(); }); }

        document.addEventListener('keydown', function (e) {
            if (!isOpen()) { return; }
            if (e.key === 'Escape') {
                e.preventDefault();
                close();
            } else if (e.key === 'Tab') {
                // keep keyboard focus inside the drawer
                var items = focusables();
                if (!items.length) { return; }
                var first = items[0];
                var last = items[items.length - 1];
                if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            }
        });

        var onChange = function () { if (!mq.matches && isOpen()) { close(false); } };
        if (mq.addEventListener) { mq.addEventListener('change', onChange); } else if (mq.addListener) { mq.addListener(onChange); }
    }

    // =====================================================================
    // Quantity stepper (+ / -): the number slides in the direction it changes
    // =====================================================================
    function initQty() {
        each(document.querySelectorAll('[data-qty]'), function (box) {
            var input = box.querySelector('input');
            if (!input) { return; }
            var buttons = box.querySelectorAll('[data-step]');

            function limits() {
                return { min: parseInt(input.min || '1', 10), max: parseInt(input.max || '99', 10) };
            }
            function refresh() {
                var l = limits();
                var v = parseInt(input.value, 10);
                each(buttons, function (b) {
                    var step = parseInt(b.getAttribute('data-step'), 10);
                    var atLimit = step < 0 ? v <= l.min : v >= l.max;
                    b.classList.toggle('is-limit', atLimit);
                    b.setAttribute('aria-disabled', atLimit ? 'true' : 'false');
                });
            }
            function set(v, dir) {
                var l = limits();
                if (isNaN(v)) { v = l.min; }
                v = Math.max(l.min, Math.min(l.max, v));
                var old = parseInt(input.value, 10);
                input.value = v;
                if (dir && v !== old && !reduced) {
                    input.classList.remove('qty-up', 'qty-down');
                    void input.offsetWidth;
                    input.classList.add(dir > 0 ? 'qty-up' : 'qty-down');
                }
                refresh();
            }
            each(buttons, function (btn) {
                btn.addEventListener('click', function () {
                    var step = parseInt(btn.getAttribute('data-step'), 10);
                    set((parseInt(input.value, 10) || 0) + step, step);
                });
            });
            input.addEventListener('change', function () { set(parseInt(input.value, 10)); });
            input.addEventListener('animationend', function () { input.classList.remove('qty-up', 'qty-down'); });
            input.addEventListener('ps:qty-refresh', refresh);
            refresh();
        });
    }

    // =====================================================================
    // Product page photo: hover zoom (mouse) + full-size viewer (click / tap)
    // =====================================================================
    function initLensZoom() {
        var btn = document.querySelector('[data-zoom-lens]');
        if (!btn) { return; }
        var hint = document.querySelector('[data-zoom-hint]');
        if (!finePointer || reduced) {
            if (hint && !finePointer) { hint.textContent = 'Tap to zoom'; }
            return;
        }
        if (hint) { hint.textContent = 'Hover to zoom, click for full size'; }
        var gallery = btn.closest('.pd-gallery') || btn;
        var frame = 0, x = 50, y = 50;
        function apply() {
            frame = 0;
            btn.style.setProperty('--zx', x.toFixed(1) + '%');
            btn.style.setProperty('--zy', y.toFixed(1) + '%');
        }
        function track(e) {
            var r = btn.getBoundingClientRect();
            if (!r.width || !r.height) { return; }
            x = Math.max(0, Math.min(100, (e.clientX - r.left) / r.width * 100));
            y = Math.max(0, Math.min(100, (e.clientY - r.top) / r.height * 100));
            if (!frame) { frame = window.requestAnimationFrame(apply); }
        }
        btn.addEventListener('mouseenter', function (e) { track(e); apply(); gallery.classList.add('is-zooming'); });
        btn.addEventListener('mousemove', track);
        btn.addEventListener('mouseleave', function () { gallery.classList.remove('is-zooming'); });
    }

    function initViewer() {
        var zoom = document.getElementById('stZoom');
        if (!zoom) { return; }
        var zoomImg = zoom.querySelector('img');
        var lastFocus = null;
        function close() {
            zoom.classList.remove('open');
            zoom.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = '';
            if (lastFocus) { lastFocus.focus(); }
        }
        each(document.querySelectorAll('[data-zoom]'), function (btn) {
            btn.addEventListener('click', function () {
                lastFocus = btn;
                var gallery = btn.closest('.pd-gallery');
                if (gallery) { gallery.classList.remove('is-zooming'); }
                zoomImg.src = btn.getAttribute('data-zoom');
                zoomImg.alt = btn.getAttribute('data-zoom-alt') || '';
                zoom.classList.add('open');
                zoom.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
                var closeBtn = zoom.querySelector('.st-zoom-close');
                if (closeBtn) { closeBtn.focus(); }
            });
        });
        zoom.addEventListener('click', function (e) {
            if (e.target !== zoomImg) { close(); }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && zoom.classList.contains('open')) { close(); }
        });
    }

    // =====================================================================
    // Scroll reveal: a short fade + 12px rise, once per element.
    // Elements already on screen at load are left alone. Afterwards the helper classes are removed,
    // so the card's own hover rise (a transform) works normally.
    // =====================================================================
    function initScrollReveal() {
        if (reduced || typeof IntersectionObserver === 'undefined') { return; }
        var targets = Array.prototype.filter.call(
            document.querySelectorAll('.st-section-head, .st-trust > div, .st-cat, .pcard, .st-rail, .st-store, .st-sell'),
            // cards inside a rail are revealed together with their rail (sideways-hidden cards would never "enter" the view)
            function (x) { return x.classList.contains('st-rail') || !x.closest('.st-rail'); }
        );
        if (!targets.length) { return; }

        function cleanUp(x) {
            x.classList.remove('st-reveal', 'is-in');
            x.style.removeProperty('--st-d');
        }

        var io = new IntersectionObserver(function (entries) {
            // a small stagger inside each batch that enters together (a row of cards), capped
            var order = 0;
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) { return; }
                var x = entry.target;
                io.unobserve(x);
                x.style.setProperty('--st-d', Math.min(order, 5) * 60 + 'ms');
                order++;
                x.classList.add('is-in');
                var done = function (e) {
                    if (e && (e.target !== x || e.propertyName !== 'transform')) { return; }
                    x.removeEventListener('transitionend', done);
                    clearTimeout(timer);
                    cleanUp(x);
                };
                var timer = setTimeout(done, 1200);
                x.addEventListener('transitionend', done);
            });
        }, { threshold: 0.06, rootMargin: '0px 0px 40px 0px' });

        var below = targets.filter(function (x) {
            return x.getBoundingClientRect().top >= window.innerHeight * 0.96;
        });
        if (!below.length) { return; }
        document.documentElement.classList.add('st-anim');
        below.forEach(function (x) {
            x.classList.add('st-reveal');
            io.observe(x);
        });
    }

    ready(function () {
        // Keep shop URLs short: empty filter fields are not sent (e.g. ?category=&supplier=)
        each(document.querySelectorAll('form[data-clean]'), function (form) {
            form.addEventListener('submit', function () {
                each(form.elements, function (x) {
                    if (x.name && x.value === '' && (x.type !== 'radio' || x.checked)) { x.disabled = true; }
                });
                window.addEventListener('pageshow', function () {
                    each(form.elements, function (x) { x.disabled = false; });
                }, { once: true });
            });
        });

        // Sort menu, category / store radios and the "hide sold-out" box apply straight away
        each(document.querySelectorAll('[data-autosubmit], [data-autosubmit-radio]'), function (x) {
            x.addEventListener('change', function () {
                if (x.form) { send(x.form); }
            });
        });

        initFlash();
        initImages();
        initSlider();
        initRails();
        initAddToCart();
        initFilterDrawer();
        initQty();
        initLensZoom();
        initViewer();
        initScrollReveal();
    });
})();
