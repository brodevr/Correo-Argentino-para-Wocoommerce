/**
 * Correo Argentino – Selector de sucursal para WooCommerce Blocks Checkout
 *
 * El checkout de bloques no dispara woocommerce_after_shipping_rate,
 * así que este script detecta cuándo se selecciona un método de Correo
 * Argentino a sucursal e inyecta el selector de provincia y sucursal.
 *
 * DISEÑO CLAVE:
 * - Los event listeners de provincia y sucursal se registran en el `document`
 *   con delegación por ID. Esto garantiza que sobrevivan a cualquier
 *   re-renderizado que WC Blocks haga del árbol DOM.
 * - El MutationObserver sólo observa el body con debounce para evitar
 *   que las propias mutaciones del DOM (agregar opciones al select) disparen
 *   re-inyecciones en bucle.
 */
(function () {
    'use strict';

    var ajaxUrl      = caBlocksBranch.ajax_url;    // /wp-admin/admin-ajax.php
    var ajaxNonce    = caBlocksBranch.nonce;       // nonce para check_ajax_referer
    var provinces    = caBlocksBranch.provinces;   // [{code, name}, ...]
    var CONTAINER_ID = 'ca-blocks-branch-container';
    var observer     = null;
    var debounceTimer = null;

    /* ------------------------------------------------------------------ */
    /* Utilidades                                                           */
    /* ------------------------------------------------------------------ */

    function log() {
        if (caBlocksBranch.debug) {
            console.log('[CA Blocks]', ...arguments);
        }
    }

    /**
     * Devuelve true si algún radio de shipping seleccionado
     * corresponde a un método de Correo Argentino "a sucursal".
     */
    function isBranchSelected() {
        var radios = document.querySelectorAll(
            '.wc-block-components-radio-control__input:checked, ' +
            '.wc-block-components-shipping-rates-control input[type="radio"]:checked'
        );
        for (var i = 0; i < radios.length; i++) {
            var val = radios[i].value || '';
            if (caBlocksBranch.branch_rate_ids.some(function (id) {
                return val.indexOf(id) !== -1;
            })) {
                return true;
            }
        }
        return false;
    }

    /**
     * Busca el elemento del DOM donde insertar el selector.
     * WC Blocks cambia selectores entre versiones; probamos varios.
     */
    function findInsertionPoint() {
        var selectors = [
            '.wc-block-components-shipping-rates-control',
            '.wp-block-woocommerce-checkout-shipping-methods-block',
            '.wc-block-checkout__shipping-option',
            '.wc-block-components-radio-control',
        ];
        for (var i = 0; i < selectors.length; i++) {
            var el = document.querySelector(selectors[i]);
            if (el) return el;
        }
        return null;
    }

    /* ------------------------------------------------------------------ */
    /* Estado de carga: muestra/oculta "Cargando sucursales..."            */
    /* ------------------------------------------------------------------ */

    function setLoadingState(loading) {
        var branchSelect = document.getElementById('ca_blocks_branch_select');
        var loadingMsg   = document.getElementById('ca_blocks_loading_msg');

        if (!branchSelect) return;

        if (loading) {
            branchSelect.disabled = true;
            branchSelect.style.display = 'none';
            if (loadingMsg) loadingMsg.style.display = 'flex';
        } else {
            branchSelect.disabled = false;
            branchSelect.style.display = '';
            if (loadingMsg) loadingMsg.style.display = 'none';
        }
    }

    /* ------------------------------------------------------------------ */
    /* Construcción del HTML del selector                                   */
    /* ------------------------------------------------------------------ */

    function buildContainer() {
        var div = document.createElement('div');
        div.id = CONTAINER_ID;
        div.style.cssText = 'margin-top:16px;padding:14px 16px;border:1px solid #ddd;border-radius:6px;background:#fafafa;';

        /* Título */
        var title = document.createElement('p');
        title.style.cssText = 'font-weight:600;margin:0 0 10px;font-size:14px;color:#1e1e1e;';
        title.textContent = caBlocksBranch.i18n.title;
        div.appendChild(title);

        /* Select de provincias */
        var provinceLabel = document.createElement('label');
        provinceLabel.htmlFor = 'ca_blocks_province_select';
        provinceLabel.style.cssText = 'display:block;font-size:12px;color:#555;margin-bottom:4px;';
        provinceLabel.textContent = caBlocksBranch.i18n.selectProvince;
        div.appendChild(provinceLabel);

        var provinceSelect = document.createElement('select');
        provinceSelect.id = 'ca_blocks_province_select';
        provinceSelect.className = 'correoargentino_province_select ca-blocks-select';
        provinceSelect.style.cssText = 'width:100%;padding:8px 10px;border:1px solid #ccc;border-radius:4px;font-size:14px;margin-bottom:12px;background:#fff;cursor:pointer;';

        var placeholderOpt = document.createElement('option');
        placeholderOpt.value = 'NONE';
        placeholderOpt.textContent = '— ' + caBlocksBranch.i18n.selectProvince + ' —';
        provinceSelect.appendChild(placeholderOpt);

        provinces.forEach(function (p) {
            var opt = document.createElement('option');
            opt.value = p.code;
            opt.textContent = p.name;
            provinceSelect.appendChild(opt);
        });
        div.appendChild(provinceSelect);

        /* Mensaje de carga (oculto por defecto) */
        var loadingMsg = document.createElement('div');
        loadingMsg.id = 'ca_blocks_loading_msg';
        loadingMsg.style.cssText = 'display:none;align-items:center;gap:8px;padding:10px 0;font-size:13px;color:#555;';
        loadingMsg.innerHTML =
            '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#555" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="animation:ca-spin 0.9s linear infinite;flex-shrink:0;">' +
            '<path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg>' +
            '<span>Cargando sucursales...</span>';
        div.appendChild(loadingMsg);

        /* Select de sucursales */
        var branchLabel = document.createElement('label');
        branchLabel.htmlFor = 'ca_blocks_branch_select';
        branchLabel.style.cssText = 'display:block;font-size:12px;color:#555;margin-bottom:4px;';
        branchLabel.textContent = caBlocksBranch.i18n.selectBranch;
        div.appendChild(branchLabel);

        var branchSelect = document.createElement('select');
        branchSelect.id = 'ca_blocks_branch_select';
        branchSelect.className = 'correoargentino_branch_select ca-blocks-select';
        branchSelect.disabled = true;
        branchSelect.style.cssText = 'width:100%;padding:8px 10px;border:1px solid #ccc;border-radius:4px;font-size:14px;background:#fff;cursor:pointer;';

        var branchPlaceholder = document.createElement('option');
        branchPlaceholder.value = 'NONE';
        branchPlaceholder.textContent = '— ' + caBlocksBranch.i18n.selectBranch + ' —';
        branchSelect.appendChild(branchPlaceholder);
        div.appendChild(branchSelect);

        /* Mensaje de confirmación de sucursal seleccionada */
        var notice = document.createElement('div');
        notice.id = 'ca_blocks_branch_notice';
        notice.style.cssText = 'display:none;align-items:center;gap:6px;margin-top:10px;padding:8px 12px;background:#d4edda;border:1px solid #c3e6cb;border-radius:4px;font-size:13px;color:#155724;';
        div.appendChild(notice);

        /* CSS de animación del spinner (inyectado una sola vez) */
        if (!document.getElementById('ca-blocks-spin-style')) {
            var style = document.createElement('style');
            style.id = 'ca-blocks-spin-style';
            style.textContent = '@keyframes ca-spin { 0%{transform:rotate(0deg)} 100%{transform:rotate(360deg)} }';
            document.head.appendChild(style);
        }

        return div;
    }

    /* ------------------------------------------------------------------ */
    /* Lógica de carga de sucursales (AJAX)                                 */
    /* ------------------------------------------------------------------ */

    function loadBranches(provinceCode, currentBranchId) {
        var branchSelect = document.getElementById('ca_blocks_branch_select');
        if (!branchSelect) return;

        // Pausar el observer mientras manipulamos el DOM para evitar bucles
        pauseObserver();

        setLoadingState(true);

        // POST admin-ajax.php con action + nonce
        var fd = new FormData();
        fd.append('action', 'update_province_handler');
        fd.append('province_code', provinceCode);
        fd.append('nonce', ajaxNonce);

        fetch(ajaxUrl, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
        })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error('HTTP_' + r.status);
                }
                return r.json();
            })
            .then(function (response) {
                // Re-obtener referencia al select: WC Blocks puede haber
                // recreado el DOM durante el fetch (≈1 segundo de API).
                branchSelect = document.getElementById('ca_blocks_branch_select');
                if (!branchSelect) {
                    resumeObserver();
                    return;
                }

                // Limpiar opciones anteriores
                branchSelect.innerHTML = '';

                var placeholder = document.createElement('option');
                placeholder.value = 'NONE';
                placeholder.textContent = '— ' + caBlocksBranch.i18n.selectBranch + ' —';
                branchSelect.appendChild(placeholder);

                if (response && response.province_list && response.province_list.length > 0) {
                    response.province_list.forEach(function (item) {
                        if (item.id === 'NONE') return;
                        var opt = document.createElement('option');
                        opt.value = item.id;
                        opt.textContent = item.text;
                        opt.dataset.branchName         = item.agency_name          || '';
                        opt.dataset.branchZipCode      = item.agency_zip_code      || '';
                        opt.dataset.branchCity         = item.agency_city          || '';
                        opt.dataset.branchState        = item.agency_state         || '';
                        opt.dataset.branchStreetName   = item.agency_street_name   || '';
                        opt.dataset.branchStreetNumber = item.agency_street_number || '';
                        if (currentBranchId && item.id == currentBranchId) {
                            opt.selected = true;
                        }
                        branchSelect.appendChild(opt);
                    });
                    log('Sucursales cargadas:', response.province_list.length);
                } else {
                    log('Sin sucursales para provincia:', provinceCode, response);
                    console.warn('[CA Blocks] Sin sucursales para la provincia seleccionada. Respuesta:', response);
                }

                setLoadingState(false);

                if (branchSelect.options.length <= 1) {
                    // Sin sucursales reales: mostrar aviso al usuario
                    showBranchError('No se encontraron sucursales para esta provincia. Intentá con otra provincia.');
                }

                // Si había una sucursal pre-seleccionada, guardarla
                if (currentBranchId && branchSelect.value !== 'NONE') {
                    saveBranch();
                }
            })
            .catch(function (e) {
                log('Error cargando sucursales:', e);
                console.error('[CA Blocks] Error al cargar sucursales:', e);
                // Re-obtener referencia por si el DOM cambió
                branchSelect = document.getElementById('ca_blocks_branch_select');
                setLoadingState(false);
                // Mostrar error visible al usuario con mensaje según el código HTTP
                var errMsg = (e && e.message) ? e.message : '';
                var msg;
                if (errMsg.indexOf('HTTP_401') !== -1) {
                    msg = 'No se pudo autenticar la solicitud (401). Por favor recargá la página e intentá de nuevo.';
                } else if (errMsg.indexOf('HTTP_403') !== -1) {
                    msg = 'Acceso denegado por el servidor (403). Verificá la configuración de seguridad del hosting.';
                } else if (errMsg.indexOf('HTTP_') !== -1) {
                    msg = 'Error del servidor (' + errMsg.replace('HTTP_', '') + '). Intentá de nuevo en unos segundos.';
                } else {
                    msg = 'Error al cargar las sucursales. Verificá tu conexión e intentá de nuevo.';
                }
                showBranchError(msg);
            })
            .finally(function () {
                resumeObserver();
            });
    }

    /* ------------------------------------------------------------------ */
    /* Guardar sucursal seleccionada via AJAX                              */
    /* ------------------------------------------------------------------ */

    function saveBranch() {
        var branchSelect = document.getElementById('ca_blocks_branch_select');
        if (!branchSelect) return;

        var opt = branchSelect.options[branchSelect.selectedIndex];
        if (!opt || opt.value === 'NONE') return;

        // POST admin-ajax.php con action + nonce
        var fd = new FormData();
        fd.append('action', 'update_branch_handler');
        fd.append('nonce', ajaxNonce);
        fd.append('branch_id', opt.value);
        fd.append('branch_name', opt.dataset.branchName || '');
        fd.append('branch_city', opt.dataset.branchCity || '');
        fd.append('branch_state', opt.dataset.branchState || '');
        fd.append('branch_zip_code', opt.dataset.branchZipCode || '');
        fd.append('branch_street_name', opt.dataset.branchStreetName || '');
        fd.append('branch_street_number', opt.dataset.branchStreetNumber || '');
        fd.append('branch_chosen_product_type', '');

        fetch(ajaxUrl, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
        })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error('HTTP_' + r.status);
                }
                return r.json();
            })
            .then(function (response) {
                log('Sucursal guardada:', response);

                // Mostrar confirmación
                var notice = document.getElementById('ca_blocks_branch_notice');
                if (notice) {
                    var branchName = opt.dataset.branchName || opt.textContent;
                    notice.innerHTML =
                        '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#155724" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>' +
                        '<span>' + caBlocksBranch.i18n.branchSelected.replace('%s', '<strong>' + branchName + '</strong>') + '</span>';
                    notice.style.display = 'flex';
                }

                document.body.dispatchEvent(new CustomEvent('ca_branch_updated', {
                    detail: { branch_id: opt.value, zip_code: opt.dataset.branchZipCode }
                }));
            })
            .catch(function (e) {
                log('Error guardando sucursal:', e);
            });
    }

    /* ------------------------------------------------------------------ */
    /* Mostrar error al usuario en el widget                               */
    /* ------------------------------------------------------------------ */

    function showBranchError(msg) {
        var notice = document.getElementById('ca_blocks_branch_notice');
        if (!notice) return;
        notice.style.background = '#f8d7da';
        notice.style.border     = '1px solid #f5c6cb';
        notice.style.color      = '#721c24';
        notice.innerHTML =
            '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#721c24" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>' +
            '<span>' + msg + '</span>';
        notice.style.display = 'flex';
    }

    /* ------------------------------------------------------------------ */
    /* Control del MutationObserver (pausar/reanudar)                      */
    /* Esto evita que nuestras propias mutaciones al DOM disparen           */
    /* re-inyecciones del selector en bucle infinito.                       */
    /* ------------------------------------------------------------------ */

    var observerPaused = false;

    function pauseObserver() {
        observerPaused = true;
    }

    function resumeObserver() {
        // Pequeño delay para que el DOM termine de actualizarse
        setTimeout(function () {
            observerPaused = false;
        }, 200);
    }

    /* ------------------------------------------------------------------ */
    /* Inyección / remoción del selector                                    */
    /* ------------------------------------------------------------------ */

    function injectBranchSelector() {
        if (document.getElementById(CONTAINER_ID)) return; // ya existe

        var insertionPoint = findInsertionPoint();
        if (!insertionPoint) {
            log('No se encontró punto de inserción para el selector de sucursales');
            return;
        }

        var container = buildContainer();
        insertionPoint.after(container);
        log('Selector de sucursal inyectado');
    }

    function removeBranchSelector() {
        var container = document.getElementById(CONTAINER_ID);
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
            log('Selector de sucursal removido');
        }
    }

    /* ------------------------------------------------------------------ */
    /* Evaluación: mostrar u ocultar el selector según método elegido      */
    /* ------------------------------------------------------------------ */

    function checkAndToggle() {
        if (observerPaused) return;
        if (isBranchSelected()) {
            injectBranchSelector();
        } else {
            removeBranchSelector();
        }
    }

    /* ------------------------------------------------------------------ */
    /* EVENT DELEGATION — registrado una sola vez en el document           */
    /* Esto garantiza que los eventos funcionen incluso cuando WC Blocks   */
    /* re-renderiza el DOM y reemplaza los elementos select.               */
    /* ------------------------------------------------------------------ */

    var delegationAttached = false;

    function attachDelegatedEvents() {
        if (delegationAttached) return;
        delegationAttached = true;

        document.addEventListener('change', function (e) {
            // Cambio de provincia
            if (e.target && e.target.id === 'ca_blocks_province_select') {
                var code = e.target.value;
                if (code && code !== 'NONE') {
                    // Ocultar confirmación previa al cambiar de provincia
                    var notice = document.getElementById('ca_blocks_branch_notice');
                    if (notice) notice.style.display = 'none';
                    loadBranches(code, null);
                }
            }

            // Cambio de sucursal
            if (e.target && e.target.id === 'ca_blocks_branch_select') {
                saveBranch();
            }
        });

        log('Event delegation registrada en document');
    }

    /* ------------------------------------------------------------------ */
    /* MutationObserver con debounce                                        */
    /* ------------------------------------------------------------------ */

    function startObserver() {
        if (observer) return;

        observer = new MutationObserver(function () {
            if (observerPaused) return;
            // Debounce: esperar 80ms después del último cambio
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(checkAndToggle, 80);
        });

        observer.observe(document.body, {
            childList:       true,
            subtree:         true,
            attributes:      true,
            attributeFilter: ['checked', 'aria-checked', 'class'],
        });

        log('MutationObserver iniciado con debounce');
    }

    /* ------------------------------------------------------------------ */
    /* Bootstrap                                                            */
    /* ------------------------------------------------------------------ */

    function init() {
        var isBlocksCheckout = document.querySelector(
            '.wp-block-woocommerce-checkout, .wc-block-checkout'
        );
        if (!isBlocksCheckout) return;

        log('Checkout de bloques detectado, iniciando integración');

        // Registrar events con delegación (una sola vez, sobrevive a re-renders)
        attachDelegatedEvents();

        // Evaluar estado inicial
        checkAndToggle();

        // Iniciar observer para detectar cambios en la selección de envío
        startObserver();

        // Escuchar clicks en radios (refuerzo, por si el observer tarda)
        document.addEventListener('click', function (e) {
            if (e.target && (
                e.target.matches('.wc-block-components-radio-control__input') ||
                e.target.matches('input[type="radio"]')
            )) {
                setTimeout(checkAndToggle, 150);
            }
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    // Reintentar cuando todo el JS de WC Blocks esté listo
    window.addEventListener('load', function () {
        setTimeout(init, 500);
    });

})();
