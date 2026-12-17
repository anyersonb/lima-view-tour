/*
 * Carrito / checkout final (25-nov-2026) — maqueta Final_final_carrito.
 * Consume window.LVT_CF (inyectado por resources/views/checkout.blade.php) y los endpoints reales
 * del back (CartController / CheckoutController). Los montos salen del servidor; aquí solo se pinta,
 * se valida y se envía. Pago: 100 % / 50 % / reservar y pagar después (30-nov); si una salida es en < 48 h el servidor
 * solo ofrece 100 % (y también lo fuerza en los POST). Cambios de carrito
 * (editar / quitar / añadir) = PATCH / DELETE / POST reales y recarga de la página (los datos que ya
 * escribió el cliente se conservan en sessionStorage).
 */
(function () {
    'use strict';

    var C = window.LVT_CF;
    if (!C) return;
    var T = C.i18n;
    var doc = document;
    var CSRF = (doc.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var STORE_KEY = 'lvt_cf_form_v1';

    function $(sel, root) { return (root || doc).querySelector(sel); }
    function $$(sel, root) { return Array.prototype.slice.call((root || doc).querySelectorAll(sel)); }
    function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function money(n) { return 'US$' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function reducedMotion() { return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches; }

    var state = { lang: ($('.cf-lang[aria-pressed="true"]') || {}).dataset ? $('.cf-lang[aria-pressed="true"]').dataset.cfLang : 'es', busy: false, focusBefore: null, shipTracked: false, paypalRendered: false, items: C.items || [] };
    function itemByRow(id) { for (var i = 0; i < state.items.length; i++) if (state.items[i].row_id === id) return state.items[i]; return null; }
    // Modo de pago elegido (full | deposit | later). Solo vale un modo que el servidor permita; si no, 100 %.
    function mode() {
        var r = $('input[name="payment_mode"]:checked'), m = r ? r.value : (C.checkout.default_mode || 'full');
        return (C.checkout.allowed_modes || ['full']).indexOf(m) > -1 ? m : 'full';
    }
    function modeData(m) { return (C.checkout.modes && C.checkout.modes[m || mode()]) || (C.checkout.modes || {}).full || {}; }
    function due() { var d = modeData(); return d.due != null ? d.due : (C.checkout.total || 0); }
    function ctaText() {
        var m = mode();
        if (m === 'later') return T.payCtaLater;
        return (m === 'deposit' ? T.payCtaDeposit : T.payCta).replace(':amount', money(due()));
    }
    function method() { var r = $('input[name="pay_method"]:checked'); return r ? r.value : C.defaultMethod; }

    // ── GA4 ──────────────────────────────────────────────────────
    function track(name, params, meta) {
        if (typeof window.lvtTrack === 'function') window.lvtTrack(name, params, meta || { fb: null });
    }
    function trackBegin() {
        var b = C.checkout.analytics && C.checkout.analytics.begin_checkout;
        if (b && b.items && b.items.length) track('begin_checkout', b, { fb: 'InitiateCheckout' });
    }
    function trackShipping() {
        if (state.shipTracked) return;
        var b = C.checkout.analytics && C.checkout.analytics.begin_checkout;
        if (!b || !b.items || !b.items.length) return;
        state.shipTracked = true;
        track('add_shipping_info', { currency: b.currency, value: b.value, items: b.items });
    }
    var payInfoSent = {};
    function trackPaymentInfo() {
        var a = C.checkout.analytics && C.checkout.analytics.add_payment_info;
        var m = method();
        var pm = mode(), key = m + '|' + pm;
        if (!a || !m || payInfoSent[key]) return;
        payInfoSent[key] = true;
        track('add_payment_info', { currency: a.currency, value: due(), items: a.items, payment_type: pm === 'later' ? 'later' : m, payment_mode: pm });
    }

    // ── Red ──────────────────────────────────────────────────────
    function api(url, opts) {
        opts = opts || {};
        var headers = { 'X-CSRF-TOKEN': CSRF, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' };
        if (opts.body) headers['Content-Type'] = 'application/json';
        return fetch(url, { method: opts.method || 'GET', headers: headers, credentials: 'same-origin', body: opts.body ? JSON.stringify(opts.body) : undefined })
            .then(function (res) { return res.json().catch(function () { return {}; }).then(function (data) { return { res: res, data: data }; }); });
    }
    function firstError(data) {
        if (!data) return '';
        if (data.errors && typeof data.errors === 'object') {
            var k = Object.keys(data.errors)[0];
            if (k && data.errors[k] && data.errors[k][0]) return data.errors[k][0];
        }
        return data.message || data.error || '';
    }

    // ── Formulario: conservar lo escrito al recargar tras editar el carrito ─
    function saveForm() {
        try {
            sessionStorage.setItem(STORE_KEY, JSON.stringify({
                name: val('#cf-fullname'), dial: val('#cf-country'), phone: val('#cf-phone'), email: val('#cf-email'),
                lang: state.lang, hotel: val('#cf-hotel'), later: !!($('#cf-pickup-later') || {}).checked, terms: !!($('#cf-terms') || {}).checked,
            }));
        } catch (e) { /* sin storage: no pasa nada */ }
    }
    function restoreForm() {
        var d = null;
        try { d = JSON.parse(sessionStorage.getItem(STORE_KEY) || 'null'); sessionStorage.removeItem(STORE_KEY); } catch (e) { d = null; }
        if (!d) return;
        function set(sel, v) { var el = $(sel); if (el && v != null && !el.value) el.value = v; }
        set('#cf-fullname', d.name); set('#cf-phone', d.phone); set('#cf-email', d.email); set('#cf-hotel', d.hotel);
        var dial = $('#cf-country'); if (dial && d.dial) dial.value = d.dial;
        if (d.lang) setLang(d.lang);
        var later = $('#cf-pickup-later'); if (later && d.later) { later.checked = true; updatePickup(); }
        var terms = $('#cf-terms'); if (terms && d.terms) terms.checked = true;
    }
    function val(sel) { var el = $(sel); return el ? el.value : ''; }

    // ── Ventanas (sheets) ───────────────────────────────────────
    function sheetTitle(title) { return '<div class="cf-sheet-head"><h2>' + esc(title) + '</h2><button type="button" class="cf-x" aria-label="' + esc(T.close) + '" data-cf-close>×</button></div>'; }
    function openSheet(markup, label) {
        var ov = $('#cf-overlay');
        if (!ov.classList.contains('cf-open')) state.focusBefore = doc.activeElement;
        $('#cf-sheet-body').innerHTML = markup;
        if (label) $('#cf-sheet').setAttribute('aria-label', label);
        ov.classList.add('cf-open');
        doc.body.style.overflow = 'hidden';
        $('#cf-sheet').scrollTop = 0;
        requestAnimationFrame(function () { var x = $('#cf-sheet-body .cf-x'); if (x) x.focus(); });
    }
    function closeSheet() {
        var ov = $('#cf-overlay');
        if (!ov.classList.contains('cf-open')) return;
        ov.classList.remove('cf-open');
        doc.body.style.overflow = '';
        $('#cf-sheet-body').innerHTML = '';
        if (state.focusBefore && doc.contains(state.focusBefore)) state.focusBefore.focus();
    }
    function tpl(id) { var t = doc.getElementById(id); return t ? t.innerHTML : ''; }
    function trapFocus(ev) {
        if (ev.key !== 'Tab' || !$('#cf-overlay').classList.contains('cf-open')) return;
        var f = $$('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled])', $('#cf-sheet')).filter(function (n) { return n.offsetParent !== null; });
        if (!f.length) return;
        var first = f[0], last = f[f.length - 1];
        if (ev.shiftKey && doc.activeElement === first) { ev.preventDefault(); last.focus(); }
        else if (!ev.shiftKey && doc.activeElement === last) { ev.preventDefault(); first.focus(); }
    }

    function showDetails(rowId) {
        openSheet(sheetTitle(T.sheetDetails) + tpl('cf-tpl-details-' + rowId), T.sheetDetails);
    }
    function showAdd() {
        openSheet(sheetTitle(T.sheetAdd) + tpl('cf-tpl-add'), T.sheetAdd);
    }
    function showConditions() {
        openSheet(sheetTitle(T.condTitle) + tpl('cf-tpl-conditions'), T.condTitle);
        syncConditionsMode();
    }
    // Deja visible solo el texto de "Pago" que corresponde al modo elegido (100 % / 50 % / pagar después).
    function syncConditionsMode() {
        var m = mode();
        $$('[data-cf-cond-mode]', $('#cf-sheet')).forEach(function (row) { row.hidden = row.getAttribute('data-cf-cond-mode') !== m; });
    }

    // ── Editar / añadir: "Configura tu tour" ────────────────────
    function usedDates() {
        var out = {};
        state.items.forEach(function (it) { if (it.date) out[it.date] = true; });
        return out;
    }
    function addDays(iso, n) {
        var p = iso.split('-'); var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] + n));
        return d.toISOString().slice(0, 10);
    }
    function suggestedDate(cfg) {
        var d = cfg.min_date, used = usedDates(), guard = 0;
        while (used[d] && d < cfg.max_date && guard++ < 60) d = addDays(d, 1);
        return d;
    }

    function openConfig(o) {
        var cfg = o.cfg;
        if (!cfg) return;
        var add = o.mode === 'add';
        var pax = Math.max(1, Math.min(C.maxPax, o.pax || 1));
        var slot = o.slot || null;
        var multi = !!cfg.multiple_slots && cfg.slots.length > 1;
        if (multi && !slot) slot = cfg.slots[0].value;

        var slotMarkup = '';
        if (multi) {
            slotMarkup = '<label id="cf-slot-label">' + esc(T.pickSlot) + '</label><div class="cf-slot-selector" role="group" aria-labelledby="cf-slot-label">' +
                cfg.slots.map(function (s) {
                    return '<button type="button" class="cf-slot-option" data-cf-slot="' + esc(s.value) + '" aria-pressed="' + (s.value === slot) + '">' + esc(s.label) + '<small>' + esc(parseInt(s.value, 10) < 12 ? T.slotMorning : T.slotAfternoon) + '</small></button>';
                }).join('') + '</div><p class="cf-slot-note">' + esc(T.slotNote) + '</p>';
        }

        openSheet(
            sheetTitle(add ? T.cfgTitle : T.editTitle) +
            '<p>' + esc(T.cfgPrice.replace(':title', cfg.title).replace(':price', money(cfg.price))) + '</p>' +
            '<label for="cf-ed-date">' + esc(T.date) + '</label>' +
            '<input id="cf-ed-date" type="date" value="' + esc(o.date) + '" min="' + esc(cfg.min_date) + '" max="' + esc(cfg.max_date) + '">' +
            slotMarkup +
            '<div class="cf-qtyline"><label style="margin:0" id="cf-qty-label">' + esc(T.travelers) + '</label><div class="cf-counter"><button type="button" id="cf-minus" aria-label="' + esc(T.minus) + '">−</button><b id="cf-qty" aria-live="polite" aria-labelledby="cf-qty-label">' + pax + '</b><button type="button" id="cf-plus" aria-label="' + esc(T.plus) + '">+</button></div></div>' +
            '<p style="font-size:10px">' + esc(T.provisional).replace(':amount', '<b id="cf-ed-total">' + money(cfg.price * pax) + '</b>') + '</p>' +
            '<p class="cf-sheet-err" id="cf-ed-err" role="alert" hidden></p>' +
            '<div class="cf-sheet-actions"><button type="button" class="cf-light-btn" id="cf-ed-secondary">' + esc(add ? T.back : T.removeTour) + '</button><button type="button" class="cf-solid-btn" id="cf-ed-save">' + esc(add ? T.addCart : T.saveChanges) + '</button></div>',
            add ? T.cfgTitle : T.editTitle
        );

        var dateEl = $('#cf-ed-date'), errEl = $('#cf-ed-err'), saveBtn = $('#cf-ed-save');
        function setPax(n) {
            pax = Math.max(1, Math.min(C.maxPax, n));
            $('#cf-qty').textContent = pax;
            $('#cf-ed-total').textContent = money(cfg.price * pax);
            $('#cf-minus').disabled = pax <= 1;
            $('#cf-plus').disabled = pax >= C.maxPax;
        }
        function setErr(msg) { errEl.hidden = !msg; errEl.textContent = msg || ''; }
        // Horarios permitidos para la fecha elegida (hoy: solo los que cumplen el margen del servidor).
        function syncSlots() {
            if (!multi) return;
            var today = dateEl.value === cfg.today;
            $$('[data-cf-slot]').forEach(function (b) {
                var ok = !today || cfg.today_slots.indexOf(b.getAttribute('data-cf-slot')) !== -1;
                b.disabled = !ok;
                if (!ok && b.getAttribute('aria-pressed') === 'true') { b.setAttribute('aria-pressed', 'false'); slot = null; }
            });
            if (!slot) {
                var first = $$('[data-cf-slot]').filter(function (b) { return !b.disabled; })[0];
                if (first) { slot = first.getAttribute('data-cf-slot'); first.setAttribute('aria-pressed', 'true'); }
            }
        }
        setPax(pax);
        syncSlots();
        $('#cf-minus').onclick = function () { setPax(pax - 1); };
        $('#cf-plus').onclick = function () { setPax(pax + 1); };
        dateEl.addEventListener('change', function () { setErr(''); syncSlots(); });
        $$('[data-cf-slot]').forEach(function (b) {
            b.addEventListener('click', function () {
                if (b.disabled) return;
                slot = b.getAttribute('data-cf-slot');
                $$('[data-cf-slot]').forEach(function (x) { x.setAttribute('aria-pressed', String(x === b)); });
            });
        });
        $('#cf-ed-secondary').onclick = function () {
            if (add) { showAdd(); return; }
            closeSheet(); removeRow(o.rowId);
        };
        saveBtn.onclick = function () {
            var v = dateEl.value;
            if (!v || v < cfg.min_date || v > cfg.max_date) { setErr(T.dateInvalid); dateEl.focus(); return; }
            if (multi && !slot) { setErr(T.dateInvalid); return; }
            setErr('');
            saveBtn.disabled = true; saveBtn.textContent = T.saving;
            var body = { adults: pax, children: 0, travel_date: v };
            if (multi) body.departure_slot = slot;
            var req;
            if (add) { body.tour_id = cfg.tour_id; req = api(C.urls.cartStore, { method: 'POST', body: body }); }
            else { req = api(C.urls.cartUpdate.replace('__ROW__', encodeURIComponent(o.rowId)), { method: 'PATCH', body: body }); }
            req.then(function (r) {
                if (r.res.ok && r.data && r.data.success !== false) { saveForm(); window.location.reload(); return; }
                setErr(firstError(r.data) || T.saveError);
                saveBtn.disabled = false; saveBtn.textContent = add ? T.addCart : T.saveChanges;
            }).catch(function () {
                setErr(T.saveError);
                saveBtn.disabled = false; saveBtn.textContent = add ? T.addCart : T.saveChanges;
            });
        };
    }

    function removeRow(rowId) {
        api(C.urls.cartDestroy.replace('__ROW__', encodeURIComponent(rowId)), { method: 'DELETE' }).then(function () {
            saveForm(); window.location.reload();
        });
    }

    function editRow(rowId) {
        var it = itemByRow(rowId);
        if (!it || !it.cfg) return;
        openConfig({ mode: 'edit', cfg: it.cfg, rowId: rowId, date: it.date || it.cfg.min_date, pax: it.pax, slot: it.slot });
    }
    function recommend(tourId) {
        var cfg = C.recs[tourId];
        if (!cfg || !cfg.min_date) return;
        openConfig({ mode: 'add', cfg: cfg, date: suggestedDate(cfg), pax: 1, slot: null });
    }

    // ── Formulario: campos ──────────────────────────────────────
    function setLang(code) {
        state.lang = code;
        $$('[data-cf-lang]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.cfLang === code)); });
        fieldError('language', false);
    }
    function fieldError(key, on) {
        var map = { fullname: '#cf-fullname', phone: '#cf-phone', email: '#cf-email', hotel: '#cf-hotel', terms: '#cf-terms' };
        var node = $('#cf-error-' + key);
        if (node) node.classList.toggle('cf-visible', on);
        var input = map[key] ? $(map[key]) : null;
        if (input && key !== 'terms') input.classList.toggle('cf-invalid', on);
        if (input && key !== 'terms') { if (on) input.setAttribute('aria-invalid', 'true'); else input.removeAttribute('aria-invalid'); }
    }
    function pickupLater() { var l = $('#cf-pickup-later'); return !!(l && l.checked); }
    function pickupComplete() {
        if (!C.hasPickup) return true;
        return pickupLater() || val('#cf-hotel').trim().length >= 2;
    }
    function updatePickup() {
        var later = pickupLater(), hotel = $('#cf-hotel');
        if (hotel) { hotel.disabled = later; hotel.required = !later; }
        fieldError('hotel', false);
    }
    function phoneFull() {
        var digits = val('#cf-phone').replace(/\D/g, '');
        var dial = val('#cf-country') || '+51';
        return digits ? dial + digits : '';
    }
    function customer() {
        return {
            customer_name: val('#cf-fullname').trim(),
            customer_email: val('#cf-email').trim(),
            customer_phone: phoneFull(),
            pickup_point: pickupLater() ? '' : val('#cf-hotel').trim(),
            pickup_pending: C.hasPickup ? (pickupLater() ? 1 : 0) : undefined,
            tour_language: state.lang,
            accept_terms: !!($('#cf-terms') || {}).checked,
        };
    }
    function contactComplete() {
        var c = customer();
        return c.customer_name.split(/\s+/).filter(Boolean).length >= 2 && /^\+\d{7,15}$/.test(c.customer_phone) &&
            /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(c.customer_email) && !!state.lang && pickupComplete();
    }
    function setStatus(msg, isErr) {
        var el = $('#cf-status');
        if (!el) return;
        el.textContent = msg || '';
        el.classList.toggle('cf-is-error', !!(msg && isErr));
    }

    function validate() {
        var c = customer();
        var errors = {
            fullname: c.customer_name.split(/\s+/).filter(Boolean).length < 2,
            phone: !/^\+\d{7,15}$/.test(c.customer_phone),
            language: !state.lang,
            hotel: !pickupComplete(),
            email: !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(c.customer_email),
            terms: !c.accept_terms,
        };
        var order = ['fullname', 'phone', 'language', 'hotel', 'email', 'terms'], first = '';
        order.forEach(function (k) { fieldError(k, errors[k]); if (errors[k] && !first) first = k; });
        if (!first) return true;
        var el = first === 'language' ? $('.cf-langs') : $({ fullname: '#cf-fullname', phone: '#cf-phone', hotel: '#cf-hotel', email: '#cf-email', terms: '#cf-terms' }[first]);
        if (el) {
            el.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' });
            if (first !== 'language') setTimeout(function () { try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); } }, 170);
        }
        setStatus(T.fixFields, true);
        return false;
    }

    // Errores 422 del servidor -> junto al campo
    function showFieldErrors(errors) {
        if (!errors || typeof errors !== 'object') return false;
        var map = { customer_name: 'fullname', customer_email: 'email', customer_phone: 'phone', pickup_point: 'hotel', accept_terms: 'terms', tour_language: 'language' };
        var key = Object.keys(errors).filter(function (k) { return map[k]; })[0];
        if (!key) return false;
        var f = map[key], node = $('#cf-error-' + f);
        if (node && errors[key][0] && f !== 'language') node.textContent = errors[key][0];
        fieldError(f, true);
        var el = f === 'language' ? $('.cf-langs') : $({ fullname: '#cf-fullname', email: '#cf-email', phone: '#cf-phone', hotel: '#cf-hotel', terms: '#cf-terms' }[f]);
        if (el) { el.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' }); if (f !== 'language') el.focus({ preventScroll: true }); }
        return true;
    }

    // ── Pago pendiente de revisión (PaymentLock) ────────────────
    function showReviewPanel(message, reference) {
        var panel = $('#cf-review');
        $('#cf-review-msg').textContent = message || '';
        $('#cf-review-ref').textContent = reference || '';
        panel.hidden = false;
        panel.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' });
        var b = $('#cf-pay-now'); if (b) b.disabled = true;
    }
    function handleChargeResponse(res, data) {
        if (data.success && data.redirect) { window.location.href = data.redirect; return; }
        if (data.code === 'payment_captured_booking_pending' || data.code === 'payment_verifying') { showReviewPanel(data.message, data.reference); return; }
        if (res.status === 409 && data.code === 'payment_pending_manual_review') { showReviewPanel(data.error || data.message, data.reference); return; }
        if (res.status === 422 && showFieldErrors(data.errors)) return;
        if (data.code === 'date_unavailable') {
            setStatus(data.message || T.genericError, true);
            var first = (data.items || [])[0];
            if (first && itemByRow(first.row_id)) editRow(first.row_id);
            return;
        }
        // 419: la sesión venció antes de llegar al cobro.
        if (res.status === 419) { setStatus(T.sessionExpired, true); return; }
        setStatus(data.message || data.error || T.paymentFailed, true);
    }

    // ── Culqi ───────────────────────────────────────────────────
    function setBusy(on) {
        state.busy = on;
        var b = $('#cf-pay-now');
        if (!b) return;
        b.disabled = on || !!C.paymentLock;
        b.setAttribute('aria-busy', on ? 'true' : 'false');
        b.textContent = on ? T.payBusy : ctaText();
    }
    function openCulqi() {
        if (state.busy) return;
        setStatus('');
        if (typeof window.Culqi === 'undefined') { setStatus(T.culqiScriptFail, true); return; }
        window.Culqi.publicKey = C.checkout.culqi_public_key;
        window.Culqi.settings({ title: T.culqiTitle, currency: 'USD', amount: modeData().due_cents });
        window.Culqi.options({
            lang: C.locale === 'en' ? 'en' : 'es',
            installments: false,
            paymentMethods: { tarjeta: true, yape: false, bancaMovil: false, agente: false, billetera: false, cuotealo: false },
            style: { logo: location.origin + '/assets/logos/logo-culqi.png', bannerColor: '#06533e', buttonBackground: '#06533e', buttonTextColor: '#FFFFFF', priceColor: '#06533e' },
        });
        window.Culqi.open();
    }
    function culqiUncertain() {
        // Sin respuesta del servidor: el cobro pudo hacerse. Se bloquea el botón; al recargar, el servidor dice cómo quedó.
        setBusy(false); C.paymentLock = C.paymentLock || { message: T.culqiUncertain, reference: '' };
        showReviewPanel(T.culqiUncertain, '');
    }
    function reportCulqi(stage, err, attemptId) {
        if (!window.LVTCulqi3DS) return;
        window.LVTCulqi3DS.report({ url: C.checkout.endpoints.culqi_client_error, flow: 'checkout', stage: stage,
            code: err && err.code, message: err && err.message, attemptId: attemptId });
    }
    function afterCharge(r) {
        if (!(r.data.success && r.data.redirect)) setBusy(false);
        handleChargeResponse(r.res, r.data);
    }
    function charge(tokenId, deviceId) {
        var c = customer();
        var body = { culqi_token: tokenId, payment_mode: mode(), customer_name: c.customer_name, customer_email: c.customer_email,
            customer_phone: c.customer_phone, pickup_point: c.pickup_point, tour_language: c.tour_language, accept_terms: c.accept_terms };
        if (deviceId) body.device_id = deviceId;
        if (c.pickup_pending !== undefined) body.pickup_pending = c.pickup_pending;
        api(C.checkout.endpoints.culqi_charge, { method: 'POST', body: body }).then(function (r) {
            if (r.data && r.data.code === '3ds_required') return threeDs(tokenId, r.data);
            afterCharge(r);
        }).catch(culqiUncertain);
    }
    // El banco pide autenticar (3DS): el importe lo fija el servidor (amount_cents) y el segundo envío
    // referencia el mismo intento (attempt_id) y el mismo token.
    function threeDs(tokenId, d) {
        if (!window.LVTCulqi3DS) { setBusy(false); setStatus(T.threeDsFailed, true); return; }
        setStatus(T.threeDsStarting, false);
        return window.LVTCulqi3DS.authenticate({ publicKey: C.checkout.culqi_public_key, tokenId: tokenId, amountCents: d.amount_cents, email: customer().customer_email }).then(function (p) {
            setStatus('');
            var auth = { eci: p.eci, xid: p.xid, cavv: p.cavv, protocolVersion: p.protocolVersion, directoryServerTransactionId: p.directoryServerTransactionId };
            return api(C.checkout.endpoints.culqi_charge_3ds, { method: 'POST', body: { culqi_token: tokenId, attempt_id: d.attempt_id, authentication_3DS: auth } })
                .then(afterCharge).catch(culqiUncertain);
        }, function (err) {
            var stage = { '3ds_script': '3ds_script', '3ds_closed': '3ds_closed', '3ds_timeout': '3ds_timeout' }[err && err.code] || '3ds_auth';
            reportCulqi(stage, err, d.attempt_id);
            setBusy(false); setStatus(T.threeDsFailed, true);
        });
    }
    // Callback global que Culqi Checkout v4 invoca al tokenizar la tarjeta.
    window.culqi = function () {
        if (window.Culqi && window.Culqi.token) {
            var id = window.Culqi.token.id;
            window.Culqi.close();
            setBusy(true);
            // device_finger_print_id de Culqi3DS (null si no carga: se cobra igual, sin él).
            (window.LVTCulqi3DS ? window.LVTCulqi3DS.device(C.checkout.culqi_public_key) : Promise.resolve(null)).then(function (dev) { charge(id, dev); });
        } else if (window.Culqi && window.Culqi.error) {
            if (window.console) console.error('Culqi token error:', window.Culqi.error.code || window.Culqi.error.type);
            reportCulqi('token', { code: window.Culqi.error.code || window.Culqi.error.type, message: window.Culqi.error.user_message }, null);
            setStatus(T.culqiTokenError, true);
        }
    };

    // ── PayPal (solo si el admin lo tiene encendido) ────────────
    function ppCreateOrder() {
        if (!validate()) return Promise.reject(new Error('validation_failed'));
        var c = customer();
        var body = { payment_mode: mode(), customer_name: c.customer_name, customer_email: c.customer_email, customer_phone: c.customer_phone,
            pickup_point: c.pickup_point, accept_terms: c.accept_terms };
        if (c.pickup_pending !== undefined) body.pickup_pending = c.pickup_pending;
        return api(C.checkout.endpoints.paypal_create, { method: 'POST', body: body }).then(function (r) {
            var d = r.data;
            if (r.res.status === 409 && d.code === 'payment_pending_manual_review') { showReviewPanel(d.error, d.reference); throw new Error('payment_pending_manual_review'); }
            if (!r.res.ok || !d.id) {
                if (showFieldErrors(d.errors)) { var fe = new Error('field_validation_failed'); fe.handled = true; throw fe; }
                if (d.code === 'date_unavailable') { handleChargeResponse(r.res, d); var de = new Error('date'); de.handled = true; throw de; }
                throw new Error(d.error || T.paypalCreateFailed);
            }
            return d.id;
        });
    }
    function ppOnApprove(data) {
        var c = customer();
        var body = { orderID: data.orderID, customer_name: c.customer_name, customer_email: c.customer_email, customer_phone: c.customer_phone,
            pickup_point: c.pickup_point, tour_language: c.tour_language };
        if (c.pickup_pending !== undefined) body.pickup_pending = c.pickup_pending;
        return api(C.checkout.endpoints.paypal_capture, { method: 'POST', body: body }).then(function (r) { handleChargeResponse(r.res, r.data); });
    }
    function renderPayPal() {
        if (state.paypalRendered) return;
        var tries = 0;
        (function go() {
            if (typeof window.paypal_sdk === 'undefined') {
                if (++tries < 40) { setTimeout(go, 150); return; }
                setStatus(T.paypalError, true);
                return;
            }
            state.paypalRendered = true;
            window.paypal_sdk.Buttons({
                style: { layout: 'vertical', color: 'gold', shape: 'rect', label: 'pay' },
                createOrder: ppCreateOrder,
                onApprove: ppOnApprove,
                onError: function (err) {
                    if (err && (err.handled || err.message === 'validation_failed' || err.message === 'payment_pending_manual_review')) return;
                    setStatus(err && err.message && err.message !== 'Error' ? err.message : T.paypalError, true);
                    if (window.console) console.error('PayPal error:', err);
                },
            }).render('#cf-paypal-box');
        })();
    }
    // Reserva sin pago (modo later): no abre Culqi ni PayPal; POST a checkout.process y redirige a gracias.
    function reserveLater() {
        if (state.busy) return;
        var c = customer();
        var body = { payment_mode: 'later', customer_name: c.customer_name, customer_email: c.customer_email, customer_phone: c.customer_phone,
            pickup_point: c.pickup_point, tour_language: c.tour_language, accept_terms: c.accept_terms };
        if (c.pickup_pending !== undefined) body.pickup_pending = c.pickup_pending;
        setBusy(true);
        api(C.checkout.endpoints.process_later, { method: 'POST', body: body }).then(function (r) {
            if (r.data.success && r.data.redirect) { window.location.href = r.data.redirect; return; }
            setBusy(false);
            if (r.res.status === 422 && showFieldErrors(r.data.errors)) return;
            handleChargeResponse(r.res, r.data);
        }).catch(function () { setBusy(false); setStatus(T.genericError, true); });
    }
    // Pinta el resumen según el modo elegido: "Pagas hoy" / "Sin pago hoy", "Saldo pendiente" y el CTA.
    function updatePaymentSummary() {
        var m = mode(), d = modeData(m), later = m === 'later';
        var lbl = $('#cf-due-label'), today = $('#cf-summary-today'), brow = $('#cf-balance-row'), bamt = $('#cf-summary-balance');
        if (lbl) lbl.textContent = later ? T.noneToday : T.payToday;
        if (today) { today.textContent = money(d.due); today.hidden = later; }
        if (brow) { brow.hidden = !(d.balance > 0); if (bamt) bamt.textContent = money(d.balance); }
        var b = $('#cf-pay-now'); if (b && !state.busy) b.textContent = ctaText();
        var mf = $('#cf-methods'), ms = C.checkout.methods || {};
        if (mf) mf.hidden = later || !(ms.culqi && ms.paypal);
        syncMethod();
    }
    function syncMethod() {
        var m = method(), box = $('#cf-paypal-box'), btn = $('#cf-pay-now');
        if (!btn) return;
        var pp = m === 'paypal' && mode() !== 'later';
        if (box) box.hidden = !pp;
        btn.hidden = pp;
        if (pp) renderPayPal();
    }

    // ── Carrito abandonado: captura de contacto en segundo plano ─
    var lastContact = '';
    function persistContact() {
        var c = customer();
        var sig = c.customer_email + '|' + c.customer_name + '|' + c.customer_phone;
        if (!c.customer_email || sig === lastContact) return;
        lastContact = sig;
        api(C.urls.contact, { method: 'POST', body: { customer_email: c.customer_email, customer_name: c.customer_name, customer_phone: c.customer_phone } }).catch(function () {});
    }

    // Selector de país: cerrado muestra solo "🇵🇪 +51"; abierto, la lista completa con nombre.
    function dialShort() {
        var d = $('#cf-country');
        if (!d) return;
        function full() { Array.prototype.forEach.call(d.options, function (o) { if (o.dataset.full) o.textContent = o.dataset.full; }); }
        function short() { var s = d.options[d.selectedIndex]; if (s && s.dataset.full) s.textContent = s.dataset.full.split(' · ')[0]; }
        Array.prototype.forEach.call(d.options, function (o) { o.dataset.full = o.textContent; });
        short();
        ['focus', 'mousedown', 'touchstart'].forEach(function (e) { d.addEventListener(e, full, { passive: true }); });
        d.addEventListener('change', function () { full(); short(); });
        d.addEventListener('blur', function () { full(); short(); });
    }

    // ── Eventos ─────────────────────────────────────────────────
    function bind() {
        doc.addEventListener('click', function (ev) {
            var t = ev.target;
            var rec = t.closest('[data-cf-recommend]'); if (rec) { recommend(rec.getAttribute('data-cf-recommend')); return; }
            var rem = t.closest('[data-cf-remove]'); if (rem) { removeRow(rem.getAttribute('data-cf-remove')); return; }
            var ed = t.closest('[data-cf-edit]'); if (ed) { editRow(ed.getAttribute('data-cf-edit')); return; }
            var de = t.closest('[data-cf-details]'); if (de) { showDetails(de.getAttribute('data-cf-details')); return; }
            if (t.closest('[data-cf-close]')) { closeSheet(); return; }
            var l = t.closest('[data-cf-lang]'); if (l) { setLang(l.dataset.cfLang); trackIfReady(); }
        });
        var add = $('#cf-add-tour'); if (add) add.addEventListener('click', showAdd);
        var cond = $('#cf-view-conditions'); if (cond) cond.addEventListener('click', showConditions);
        var tl = $('#cf-terms-link'); if (tl) tl.addEventListener('click', function (e) { e.preventDefault(); showConditions(); });
        $('#cf-overlay').addEventListener('click', function (e) { if (e.target === $('#cf-overlay')) closeSheet(); });
        doc.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSheet(); trapFocus(e); });

        var form = $('#cf-form');
        if (form) {
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                var later = mode() === 'later';
                if (state.busy || (method() === 'paypal' && !later)) return;
                if (!validate()) return;
                setStatus('');
                trackPaymentInfo();
                if (later) reserveLater(); else openCulqi();
            });
            [['fullname', '#cf-fullname'], ['phone', '#cf-phone'], ['email', '#cf-email'], ['hotel', '#cf-hotel']].forEach(function (p) {
                var el = $(p[1]); if (!el) return;
                el.addEventListener('input', function () { fieldError(p[0], false); setStatus(''); trackIfReady(); });
                el.addEventListener('blur', persistContact);
            });
            var later = $('#cf-pickup-later'); if (later) later.addEventListener('change', function () { updatePickup(); trackIfReady(); });
            var terms = $('#cf-terms'); if (terms) terms.addEventListener('change', function () { fieldError('terms', false); });
            var dial = $('#cf-country'); if (dial) dial.addEventListener('change', function () { fieldError('phone', false); });
            $$('input[name="pay_method"]').forEach(function (r) { r.addEventListener('change', function () { syncMethod(); trackPaymentInfo(); }); });
            $$('input[name="payment_mode"]').forEach(function (r) { r.addEventListener('change', function () { setStatus(''); updatePaymentSummary(); syncConditionsMode(); trackPaymentInfo(); }); });
        }

        var copy = $('#cf-review-copy');
        if (copy) copy.addEventListener('click', function () {
            var ref = $('#cf-review-ref').textContent, btn = this;
            var done = function () { btn.textContent = T.copied; setTimeout(function () { btn.textContent = T.copy; }, 2000); };
            if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(ref).then(done, function () {});
            else { try { var ta = doc.createElement('textarea'); ta.value = ref; ta.style.cssText = 'position:fixed;opacity:0'; doc.body.appendChild(ta); ta.select(); doc.execCommand('copy'); doc.body.removeChild(ta); done(); } catch (e) {} }
        });
    }
    function trackIfReady() { if (contactComplete()) trackShipping(); }

    // ── Arranque ────────────────────────────────────────────────
    function init() {
        bind();
        dialShort();
        updatePickup();
        restoreForm();
        updatePaymentSummary();
        if (C.paymentLock) { var b = $('#cf-pay-now'); if (b) b.disabled = true; }
        if ($('#cf-form')) trackBegin();
        window.addEventListener('pageshow', function () { updatePickup(); updatePaymentSummary(); });
    }
    if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', init); else init();
})();
