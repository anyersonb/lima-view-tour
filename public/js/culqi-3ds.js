/*
 * Culqi3DS (https://docs.culqi.com/es/documentacion/culqi-3ds/) para el carrito y el link de pago.
 * Expone window.LVTCulqi3DS:
 *   device(publicKey)  -> Promise<string|null>   device_finger_print_id (nunca rechaza; null si falla)
 *   authenticate(opts) -> Promise<parameters3DS> (rechaza con {code, message})
 *   report(opts)       -> avisa al servidor de un error de la ventana de Culqi / 3DS (sin datos de tarjeta)
 * El importe de authenticate() lo dicta el servidor (respuesta 3ds_required); aquí no se decide nada.
 */
(function () {
    'use strict';
    var W = window;
    var H = (W.LVTCulqi3DS = {});

    function wait(test, ms) {
        return new Promise(function (resolve, reject) {
            var t0 = Date.now();
            (function tick() {
                var v = test();
                if (v) return resolve(v);
                if (Date.now() - t0 > ms) return reject({ code: '3ds_script', message: 'Culqi3DS no cargó' });
                setTimeout(tick, 100);
            })();
        });
    }

    function lib(publicKey) {
        return wait(function () { return W.Culqi3DS; }, 6000).then(function (l) { l.publicKey = publicKey; return l; });
    }

    H.device = function (publicKey) {
        return lib(publicKey).then(function (l) {
            return Promise.race([l.generateDevice(), new Promise(function (r) { setTimeout(function () { r(null); }, 5000); })]);
        }).then(function (id) { return typeof id === 'string' && id ? id : null; }, function () { return null; });
    };

    H.authenticate = function (o) {
        return lib(o.publicKey).then(function (l) {
            // El aviso de error de Culqi3DS sobrevive a reset(). Si quedó abierto de un intento anterior, al aceptarlo
            // cancelaría ESTE intento y dejaría la ventana del banco sin efecto: se cierra antes de empezar.
            var stale = document.querySelector('#culqi-3ds dialog button');
            if (stale) stale.click();
            return new Promise(function (resolve, reject) {
                var done = false, timer;
                function finish(fn, v) {
                    if (done) return;
                    done = true;
                    clearTimeout(timer);
                    W.removeEventListener('message', onMsg, false);
                    try { l.reset(); } catch (e) { /* nada */ }
                    fn(v);
                }
                function onMsg(ev) {
                    if (ev.origin !== W.location.origin) return;
                    var d = ev.data;
                    if (!d || typeof d !== 'object') return;
                    if ('loading' in d && o.onLoading) o.onLoading(!!d.loading);
                    if (d.parameters3DS && typeof d.parameters3DS === 'object') finish(resolve, d.parameters3DS);
                    else if (d.error) finish(reject, { code: '3ds_auth', message: String(d.error) });
                }
                W.addEventListener('message', onMsg, false);
                timer = setTimeout(function () { finish(reject, { code: '3ds_timeout', message: 'sin respuesta' }); }, 300000);
                l.settings = {
                    charge: { totalAmount: o.amountCents, currency: 'USD', returnUrl: W.location.origin + W.location.pathname },
                    card: { email: o.email },
                };
                l.options = {
                    showModal: true, showLoading: true, showIcon: true,
                    closeModalAction: function () { finish(reject, { code: '3ds_closed', message: 'ventana cerrada' }); },
                    style: { btnColor: '#06533e', btnTextColor: '#FFFFFF' },
                };
                Promise.resolve(l.initAuthentication(o.tokenId)).catch(function (e) {
                    finish(reject, { code: '3ds_exception', message: String((e && e.message) || e) });
                });
            });
        });
    };

    /** Aviso al servidor: solo flow/stage/code/message cortos y, si existe, el id del intento. */
    H.report = function (o) {
        try {
            var meta = document.querySelector('meta[name="csrf-token"]');
            fetch(o.url, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': meta ? meta.content : '' },
                body: JSON.stringify({
                    flow: o.flow, stage: o.stage,
                    code: o.code ? String(o.code).slice(0, 40) : null,
                    message: o.message ? String(o.message).slice(0, 160) : null,
                    attempt_id: o.attemptId || null,
                }),
            }).catch(function () {});
        } catch (e) { /* nada */ }
    };
})();
