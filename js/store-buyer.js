/*
 * ProStock buyer pages (Phase 2), small and library-free.
 * - Wishlist hearts save / remove without reloading the page, with a quick "pop" (0.8 -> 1.2 -> 1,
 *   see css/store-buyer.css); without JavaScript the same form simply posts
 * - Cart: the + / - buttons and the quantity box update the cart straight away
 * - Forms with data-confirm ask first (for example "Cancel this order?")
 * - Forms with data-once can only be sent once, so a double click can't place two orders
 */
(function () {
    'use strict';

    function ready(fn) {
        if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); }
    }

    function send(form) {
        if (typeof form.requestSubmit === 'function') { form.requestSubmit(); } else { form.submit(); }
    }

    // ---- Small pop-up message ----
    // Uses the shared toasts from js/store.js when they are on the page (same look as "Added to cart"),
    // otherwise (e.g. order-details.php, which loads only this file) a simple bar at the bottom.
    var toastEl = null;
    var toastTimer = 0;
    function toast(message, opts) {
        opts = opts || {};
        if (window.PSToast) {
            window.PSToast.show({ type: opts.error ? 'error' : 'success', message: message, link: opts.link || null });
            return;
        }
        if (!toastEl) {
            toastEl = document.createElement('div');
            toastEl.className = 'st-toast';
            toastEl.setAttribute('role', 'status');
            toastEl.setAttribute('aria-live', 'polite');
            document.body.appendChild(toastEl);
        }
        toastEl.textContent = message;
        if (opts.link) {
            var a = document.createElement('a');
            a.href = opts.link.href;
            a.textContent = opts.link.text;
            toastEl.appendChild(a);
        }
        toastEl.classList.toggle('error', !!opts.error);
        toastEl.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toastEl.classList.remove('show'); }, 3500);
    }

    // ---- Update every heart for one product (a product can appear twice on a page) ----
    function setHearts(productId, saved) {
        document.querySelectorAll('form[data-wish] input[name="product_id"]').forEach(function (input) {
            if (input.value !== String(productId)) { return; }
            var btn = input.form.querySelector('button');
            // only heart buttons (pcard-wish / pd-wish), not e.g. the wishlist page's "Remove" link
            if (!btn || !/\b(pcard|pd)-wish\b/.test(btn.className)) { return; }
            var label = saved ? 'Remove from wishlist' : 'Save to wishlist';
            btn.classList.toggle('is-saved', saved);
            btn.setAttribute('aria-pressed', saved ? 'true' : 'false');
            btn.setAttribute('aria-label', label);
            btn.title = label;
            var icon = btn.querySelector('i');
            if (icon) { icon.className = (saved ? 'fas' : 'far') + ' fa-heart'; }
            var text = btn.querySelector('[data-wish-text]');
            if (text) { text.textContent = saved ? 'Saved' : 'Save'; }
            btn.classList.remove('pop');
            void btn.offsetWidth; // restart the little "pop" animation
            btn.classList.add('pop');
        });
    }

    ready(function () {
        // Ask before actions that can't be undone. Registered first, so a "No" stops the other handlers.
        document.querySelectorAll('form[data-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                if (!window.confirm(form.getAttribute('data-confirm'))) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                }
            });
        });

        // Send a form only once; the button shows that it is working
        document.querySelectorAll('form[data-once]').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                if (form.getAttribute('data-sent') === '1') { e.preventDefault(); return; }
                form.setAttribute('data-sent', '1');
                // disable a moment later, so the clicked button's own value is still sent
                setTimeout(function () {
                    form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
                        btn.disabled = true;
                        if (btn.hasAttribute('data-busy')) {
                            btn.setAttribute('data-label', btn.innerHTML);
                            btn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> ' + btn.getAttribute('data-busy');
                        }
                    });
                }, 0);
            });
        });
        // Back button (page restored from cache): make the buttons usable again
        window.addEventListener('pageshow', function (e) {
            if (!e.persisted) { return; }
            document.querySelectorAll('form[data-once]').forEach(function (form) {
                form.removeAttribute('data-sent');
                form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
                    btn.disabled = false;
                    if (btn.hasAttribute('data-label')) { btn.innerHTML = btn.getAttribute('data-label'); }
                });
            });
        });

        // Cart quantity: save shortly after the last click / change
        document.querySelectorAll('[data-qty-submit]').forEach(function (box) {
            var input = box.querySelector('input');
            var form = box.closest('form');
            if (!input || !form) { return; }
            var timer = 0;
            function later() {
                clearTimeout(timer);
                timer = setTimeout(function () {
                    if (input.value !== input.defaultValue) { send(form); }
                }, 450);
            }
            box.querySelectorAll('[data-step]').forEach(function (btn) { btn.addEventListener('click', later); });
            input.addEventListener('change', later);
        });

        // Wishlist hearts without a page reload
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!form.matches || !form.matches('form[data-wish]') || !window.fetch || !window.FormData) { return; }
            e.preventDefault();
            var btn = form.querySelector('button');
            if (btn && btn.disabled) { return; }
            if (btn) { btn.disabled = true; }
            var productId = (form.querySelector('input[name="product_id"]') || {}).value;

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).then(function (res) {
                return res.json().then(function (data) { return { status: res.status, data: data }; });
            }).then(function (result) {
                var data = result.data || {};
                if (result.status === 401 && data.login) { window.location.href = data.login; return; }
                if (!data.ok) { toast(data.message || 'Something went wrong. Please try again.', { error: true }); return; }

                setHearts(productId, !!data.saved);
                document.querySelectorAll('[data-wish-count]').forEach(function (el) {
                    el.textContent = data.count;
                    el.style.display = data.count > 0 ? '' : 'none';
                });

                // On the wishlist page a removed product fades out
                var item = form.closest('[data-wish-item]');
                if (item && !data.saved) {
                    item.style.transition = 'opacity .25s ease, transform .3s cubic-bezier(.22, 1, .36, 1)';
                    item.style.opacity = '0';
                    item.style.transform = 'scale(.96)';
                    setTimeout(function () {
                        item.remove();
                        if (!document.querySelector('[data-wish-item]')) { window.location.reload(); }
                    }, 260);
                }
                toast(data.message, data.saved ? { link: { href: 'wishlist.php', text: 'View wishlist' } } : null);
            }).catch(function () {
                form.submit(); // something unexpected: fall back to a normal post
            }).then(function () {
                if (btn) { btn.disabled = false; }
            });
        });
    });
})();
