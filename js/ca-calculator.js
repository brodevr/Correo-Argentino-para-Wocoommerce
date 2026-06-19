/**
 * Correo Argentino – Cotizador de Envíos (Frontend JS)
 */
(function () {
    'use strict';

    function initCalculator(container) {
        var productId = container.dataset.productId;
        var input     = document.getElementById('ca-calc-zipcode-' + productId);
        var btn       = document.getElementById('ca-calc-btn-' + productId);
        var results   = document.getElementById('ca-calc-results-' + productId);

        if (!input || !btn || !results) return;

        // Solo aceptar números
        input.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').slice(0, 4);
        });

        // Enter para cotizar
        input.addEventListener('keypress', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                btn.click();
            }
        });

        btn.addEventListener('click', function () {
            var zipcode = input.value.trim();
            if (zipcode.length < 4) {
                results.innerHTML = '<p class="ca-calculator__error">Ingresá un código postal válido de 4 dígitos.</p>';
                return;
            }

            // Detectar cantidad del selector de WooCommerce (si existe)
            var qtyInput = document.querySelector('.quantity input.qty, input[name="quantity"]');
            var quantity = qtyInput ? parseInt(qtyInput.value, 10) || 1 : 1;

            // Loading state
            btn.disabled = true;
            btn.classList.add('ca-calculator__btn--loading');
            results.innerHTML = '<div class="ca-calculator__loading"><span class="ca-calculator__spinner"></span> ' + caCalculator.i18n.loading + '</div>';

            var formData = new FormData();
            formData.append('action', 'ca_quote_shipping');
            formData.append('nonce', caCalculator.nonce);
            formData.append('product_id', productId);
            formData.append('postal_code', zipcode);
            formData.append('quantity', quantity);

            fetch(caCalculator.ajax_url, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin'
            })
            .then(function (r) { return r.json(); })
            .then(function (response) {
                btn.disabled = false;
                btn.classList.remove('ca-calculator__btn--loading');

                if (!response.success) {
                    results.innerHTML = '<p class="ca-calculator__error">' +
                        (response.data && response.data.message ? response.data.message : caCalculator.i18n.errorGeneric) +
                        '</p>';
                    return;
                }

                var rates = response.data.rates;
                if (!rates || rates.length === 0) {
                    results.innerHTML = '<p class="ca-calculator__error">' + caCalculator.i18n.noResults + '</p>';
                    return;
                }

                var html = '<ul class="ca-calculator__list">';
                for (var i = 0; i < rates.length; i++) {
                    var rate = rates[i];
                    var typeLabel = rate.delivery_type === 'S' ? caCalculator.i18n.toBranch : caCalculator.i18n.toHome;
                    var typeClass = rate.delivery_type === 'S' ? 'ca-calculator__badge--branch' : 'ca-calculator__badge--home';
                    var priceText = rate.price > 0
                        ? '$' + rate.price.toLocaleString('es-AR', { minimumFractionDigits: 2 })
                        : caCalculator.i18n.free;
                    var deliveryText = '';
                    if (rate.delivery_min && rate.delivery_max) {
                        deliveryText = rate.delivery_min + ' a ' + rate.delivery_max + ' ' + caCalculator.i18n.days;
                    }

                    html += '<li class="ca-calculator__item">';
                    html += '<div class="ca-calculator__item-left">';
                    html += '<span class="ca-calculator__badge ' + typeClass + '">' + typeLabel + '</span>';
                    html += '<span class="ca-calculator__name">' + rate.name + '</span>';
                    if (deliveryText) {
                        html += '<span class="ca-calculator__delivery">' + deliveryText + '</span>';
                    }
                    html += '</div>';
                    html += '<div class="ca-calculator__item-right">';
                    html += '<span class="ca-calculator__price">' + priceText + '</span>';
                    html += '</div>';
                    html += '</li>';
                }
                html += '</ul>';
                results.innerHTML = html;
            })
            .catch(function () {
                btn.disabled = false;
                btn.classList.remove('ca-calculator__btn--loading');
                results.innerHTML = '<p class="ca-calculator__error">' + caCalculator.i18n.errorGeneric + '</p>';
            });
        });
    }

    function initAll() {
        var calculators = document.querySelectorAll('.ca-calculator');
        for (var i = 0; i < calculators.length; i++) {
            initCalculator(calculators[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }
})();
