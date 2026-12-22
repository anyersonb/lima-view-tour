/*
 * Ventana de pago con tarjeta de Culqi, compartida por el checkout y la página del link de pago.
 *
 * Usa el Checkout Custom de Culqi (https://docs.culqi.com/es/documentacion/checkout/checkout-custom):
 * recibe el correo y el nombre del cliente, así la ventana no vuelve a pedir el correo. Si la página
 * carga el Checkout v4 (CULQI_CHECKOUT=v4 en .env, para volver atrás sin subir código) usa ese.
 *
 * LVTCulqiCheckout.open({ publicKey, title, amountCents, locale, email, name, logo, onToken(id, email), onError(err) })
 * Devuelve false si el script de Culqi no cargó.
 */
(function () {
    'use strict';

    var current = null;

    function splitName(name) {
        var parts = String(name || '').trim().split(/\s+/).filter(Boolean);
        if (!parts.length) return { first: '', last: '' };
        if (parts.length === 1) return { first: parts[0], last: '' };
        return { first: parts.slice(0, Math.ceil(parts.length / 2)).join(' '), last: parts.slice(Math.ceil(parts.length / 2)).join(' ') };
    }

    function validEmail(email) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(email || '').trim());
    }

    function lang(locale) {
        return locale === 'en' ? 'en' : (locale === 'es' ? 'es' : 'auto');
    }

    var PAYMENT_METHODS = { tarjeta: true, yape: false, billetera: false, bancaMovil: false, agente: false, cuotealo: false };
    var COLORS = { bannerColor: '#06533e', buttonBackground: '#06533e', menuColor: '#06533e', linksColor: '#06533e', buttonTextColor: '#FFFFFF', priceColor: '#06533e' };

    function openCustom(o) {
        var email = validEmail(o.email) ? String(o.email).trim() : '';
        var n = splitName(o.name);
        var config = {
            settings: { title: o.title, currency: 'USD', amount: o.amountCents },
            client: { email: email, firstName: n.first, lastName: n.last },
            options: {
                lang: lang(o.locale),
                installments: false,
                modal: true,
                paymentMethods: PAYMENT_METHODS,
                paymentMethodsSort: Object.keys(PAYMENT_METHODS),
            },
            appearance: {
                theme: 'default',
                // Sin correo válido de la reserva la ventana lo pide, como antes.
                hiddenEmail: email !== '',
                menuType: 'sidebar',
                logo: o.logo || null,
                defaultStyle: COLORS,
            },
        };
        if (!email) delete config.client.email;

        var culqi = new window.CulqiCheckout(o.publicKey, config);
        current = culqi;
        culqi.culqi = function () {
            if (culqi.token) {
                var id = culqi.token.id;
                var tokenEmail = String(culqi.token.email || email || '');
                try { culqi.close(); } catch (e) { /* ya cerrada */ }
                o.onToken(id, tokenEmail);
            } else if (culqi.error) {
                o.onError({ code: culqi.error.code || culqi.error.type, message: culqi.error.user_message || culqi.error.merchant_message });
            }
        };
        culqi.open();
        return true;
    }

    // Checkout v4 (respaldo): mismo resultado con la API vieja.
    function openV4(o) {
        var C = window.Culqi;
        C.publicKey = o.publicKey;
        C.settings({ title: o.title, currency: 'USD', amount: o.amountCents });
        C.options({
            lang: o.locale === 'en' ? 'en' : 'es',
            installments: false,
            paymentMethods: PAYMENT_METHODS,
            style: { logo: o.logo, bannerColor: COLORS.bannerColor, buttonBackground: COLORS.buttonBackground, buttonTextColor: COLORS.buttonTextColor, priceColor: COLORS.priceColor },
        });
        window.culqi = function () {
            if (window.Culqi && window.Culqi.token) {
                var id = window.Culqi.token.id;
                var tokenEmail = String(window.Culqi.token.email || o.email || '');
                window.Culqi.close();
                o.onToken(id, tokenEmail);
            } else if (window.Culqi && window.Culqi.error) {
                o.onError({ code: window.Culqi.error.code || window.Culqi.error.type, message: window.Culqi.error.user_message });
            }
        };
        C.open();
        return true;
    }

    window.LVTCulqiCheckout = {
        open: function (o) {
            if (typeof window.CulqiCheckout === 'function') return openCustom(o);
            if (window.Culqi && typeof window.Culqi.open === 'function') return openV4(o);
            return false;
        },
        close: function () {
            try { if (current) current.close(); } catch (e) { /* nada */ }
        },
        // Para pruebas.
        _splitName: splitName,
    };
})();
