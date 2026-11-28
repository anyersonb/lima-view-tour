/* Seguimiento de la compra: imprimir y copiar enlace. Sin dependencias, sin innerHTML. */
(function () {
    'use strict';

    document.querySelectorAll('[data-tk-print]').forEach(function (btn) {
        btn.addEventListener('click', function () { window.print(); });
    });

    document.querySelectorAll('[data-tk-copy]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var url = btn.getAttribute('data-tk-copy') || '';
            var done = btn.getAttribute('data-tk-copied') || '';
            var original = btn.textContent;
            var finish = function () {
                if (done) {
                    btn.textContent = done;
                    window.setTimeout(function () { btn.textContent = original; }, 2000);
                }
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(finish, function () { window.prompt('', url); });
            } else {
                window.prompt('', url);
            }
        });
    });
})();
