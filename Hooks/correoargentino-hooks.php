<?php
defined('ABSPATH') || exit;

/**
 * Garantiza que la clase WC_Correo_Argentino_Shipping_Method esté cargada.
 *
 * La clase normalmente sólo se incluye en el hook 'woocommerce_shipping_init',
 * que NO se dispara en peticiones admin-ajax.php (p. ej. el endpoint de envío
 * gratuito). Sin esto, cualquier "new WC_Correo_Argentino_Shipping_Method()"
 * en este archivo lanza un Fatal Error "Class not found" y deja el checkout
 * cargando indefinidamente.
 *
 * @return bool true si la clase quedó disponible.
 */
function ca_ensure_shipping_method_class_loaded()
{
    if (class_exists('WC_Correo_Argentino_Shipping_Method')) {
        return true;
    }

    // La clase hija extiende WC_Shipping_Method; cargá el abstracto si falta.
    if (!class_exists('WC_Shipping_Method') && defined('WC_ABSPATH')) {
        $abstract = WC_ABSPATH . 'includes/abstracts/abstract-wc-shipping-method.php';
        if (file_exists($abstract)) {
            require_once $abstract;
        }
    }

    if (class_exists('WC_Shipping_Method')) {
        require_once plugin_dir_path(__FILE__) . '../Classes/correoargentino-shipping-method.php';
    }

    return class_exists('WC_Correo_Argentino_Shipping_Method');
}

// Cargá la clase en cada petición con WooCommerce inicializado (incluye admin-ajax).
add_action('woocommerce_init', 'ca_ensure_shipping_method_class_loaded', 5);

// DESACTIVADO: el plugin desregistraba el select2/selectWoo de WooCommerce para
// reemplazarlo por una copia local en js/select2-4.1.0-rc.0/ que NO existe (daba
// 404). Eso dejaba sin select2 al selector de provincia/sucursal y generaba errores
// JS en el checkout. Dejamos el select2 nativo de WooCommerce disponible.
// add_action('wp_enqueue_scripts', 'woo_dequeue_select2', 100);
/**
 * Remove Woocommerce Select2 - Woocommerce 3.2.1+
 */
function woo_dequeue_select2()
{
    // no-op (ver nota arriba)
}

add_action('woocommerce_review_order_before_cart_contents', 'correoargentino_validate_order', 10);
add_action('woocommerce_after_checkout_validation', 'correoargentino_validate_order', 10);
add_filter('woocommerce_shipping_methods', function ($methods) {
    $methods['correoargentino_shipping_method'] = 'WC_Correo_Argentino_Shipping_Method';
    return $methods;
});
add_action('woocommerce_shipping_init', 'Correo_Argentino_Shipping_Method');
function add_Correo_Argentino_Shipping_Method($methods)
{
    $methods['correoargentino_shipping'] = 'Correo_Argentino_Shipping_Method';
    return $methods;
}

add_action('add_meta_boxes', [CorreoArgentinoMetabox::class, 'create']);
add_action('rest_api_init', [CorreoArgentinoLabel::class, 'create']);
// Impresión de etiqueta / comprobante (acción segura con capability + nonce).
add_action('admin_post_ca_print_label', [CorreoArgentinoLabel::class, 'printLabel']);

// ── REST API para Checkout de Bloques ────────────────────────────────────────
// Hostinger bloquea con 401 los POST a /wp-admin/admin-ajax.php cuando vienen
// de un contexto sin sesión de WordPress (Checkout de Bloques con fetch()).
// Los endpoints REST en /wp-json/ no tienen esa restricción a nivel servidor.
// Los handlers de admin-ajax.php se conservan intactos para el checkout clásico.
add_action('rest_api_init', function () {

    // GET /wp-json/correoargentino/v1/branches?province_code=B
    // Devuelve la lista de sucursales para una provincia y guarda en sesión WC.
    register_rest_route('correoargentino/v1', '/branches', [
        'methods'             => 'GET',
        'callback'            => 'ca_rest_get_branches',
        'permission_callback' => '__return_true',
        'args'                => [
            'province_code' => [
                'required'          => true,
                'sanitize_callback' => 'sanitize_text_field',
            ],
        ],
    ]);

    // POST /wp-json/correoargentino/v1/branch
    // Guarda la sucursal elegida en la sesión de WooCommerce.
    register_rest_route('correoargentino/v1', '/branch', [
        'methods'             => 'POST',
        'callback'            => 'ca_rest_save_branch',
        'permission_callback' => '__return_true',
        'args'                => [
            'branch_id'   => ['sanitize_callback' => 'sanitize_text_field'],
            'branch_name' => ['sanitize_callback' => 'sanitize_text_field'],
            'branch_zip_code' => ['sanitize_callback' => 'sanitize_text_field'],
        ],
    ]);
});
add_action('admin_menu', [CorreoArgentinoOrder::class, 'build_admin_menu']);
add_action('woocommerce_after_shipping_rate', [CorreoArgentinoBranch::class, 'showBranches']);
add_action('woocommerce_review_order_before_payment', function () {
    echo "
        <div class='correo_argentino_review_order_section'>
            <table class='shop_table'>
                <tbody>
                    <tr>
                        <td>
                            <address id='correo_argentino_review_order_section_address' ></address>
                        </td>
                    </tr>
                </tbody>
            </table>        
        </div>
    ";
});

add_action('wp_ajax_update_branch_handler', 'update_branch_handler');
add_action('wp_ajax_nopriv_update_branch_handler', 'update_branch_handler');

add_action('wp_ajax_update_province_handler', 'update_province_handler');
add_action('wp_ajax_nopriv_update_province_handler', 'update_province_handler');

add_action('wp_ajax_process_orders_handler', 'process_orders_handler');

// add_action("wp_enqueue_scripts", "add_select2_scripts");
add_action("wp_footer", "add_select2_scripts");

add_action('wp_footer', 'choose_branch_handler');

// add_action('wp_footer', 'enqueue_global_scripts');

add_action('woocommerce_new_order', 'new_order_handler');



add_filter('woocommerce_checkout_fields', 'bbloomer_checkout_fields_trigger_refresh', 9999);

function bbloomer_checkout_fields_trigger_refresh($fields)
{
    $fields['shipping']['shipping_state']['class'][] = 'update_totals_on_change';

    return $fields;
}

add_filter('woocommerce_default_address_fields', 'custom_override_default_address_fields', 9999);

function custom_override_default_address_fields($fields) {
    // Solo cambiar labels y placeholders (seguro para todos los contextos:
    // billing, shipping, clásico, blocks, mi cuenta, etc.)
    $fields['address_1']['label'] = 'Calle';
    $fields['address_1']['placeholder'] = 'Nombre de la calle';

    $fields['address_2']['label'] = 'Altura';
    $fields['address_2']['placeholder'] = 'Número de puerta';
    $fields['address_2']['required'] = true;
    $fields['address_2']['label_class'] = array();

    return $fields;
}

// Añadir campos Piso y Depto SOLO en el checkout clásico (no en Mi Cuenta ni en Blocks)
add_filter('woocommerce_checkout_fields', 'ca_add_floor_apartment_fields', 9999);
function ca_add_floor_apartment_fields($fields) {
    // Layout: Calle y Altura lado a lado
    if (isset($fields['shipping']['shipping_address_1'])) {
        $fields['shipping']['shipping_address_1']['class'] = array('form-row-first');
    }
    if (isset($fields['shipping']['shipping_address_2'])) {
        $fields['shipping']['shipping_address_2']['class'] = array('form-row-last');
    }
    if (isset($fields['billing']['billing_address_1'])) {
        $fields['billing']['billing_address_1']['class'] = array('form-row-first');
    }
    if (isset($fields['billing']['billing_address_2'])) {
        $fields['billing']['billing_address_2']['class'] = array('form-row-last');
    }

    // Piso y Depto para shipping
    $fields['shipping']['shipping_ca_floor'] = array(
        'label' => 'Piso',
        'placeholder' => 'Ej: 3',
        'required' => false,
        'class' => array('form-row-first'),
        'priority' => 55,
    );
    $fields['shipping']['shipping_ca_apartment'] = array(
        'label' => 'Depto',
        'placeholder' => 'Ej: B',
        'required' => false,
        'class' => array('form-row-last'),
        'priority' => 56,
    );

    // Piso y Depto para billing
    $fields['billing']['billing_ca_floor'] = array(
        'label' => 'Piso',
        'placeholder' => 'Ej: 3',
        'required' => false,
        'class' => array('form-row-first'),
        'priority' => 55,
    );
    $fields['billing']['billing_ca_apartment'] = array(
        'label' => 'Depto',
        'placeholder' => 'Ej: B',
        'required' => false,
        'class' => array('form-row-last'),
        'priority' => 56,
    );

    return $fields;
}

// Guardar campos Piso y Depto en el pedido (checkout clásico)
add_action('woocommerce_checkout_update_order_meta', 'ca_save_floor_apartment_to_order');
function ca_save_floor_apartment_to_order($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) return;

    if (!empty($_POST['shipping_ca_floor'])) {
        $order->update_meta_data('_shipping_ca_floor', sanitize_text_field($_POST['shipping_ca_floor']));
    }
    if (!empty($_POST['shipping_ca_apartment'])) {
        $order->update_meta_data('_shipping_ca_apartment', sanitize_text_field($_POST['shipping_ca_apartment']));
    }
    if (!empty($_POST['billing_ca_floor'])) {
        $order->update_meta_data('_billing_ca_floor', sanitize_text_field($_POST['billing_ca_floor']));
    }
    if (!empty($_POST['billing_ca_apartment'])) {
        $order->update_meta_data('_billing_ca_apartment', sanitize_text_field($_POST['billing_ca_apartment']));
    }
    $order->save();
}

// Registro de campos personalizados para WooCommerce Checkout Blocks
add_action('woocommerce_blocks_loaded', 'ca_register_blocks_checkout_fields');
function ca_register_blocks_checkout_fields() {
    if (function_exists('woocommerce_register_additional_checkout_field')) {
        
        woocommerce_register_additional_checkout_field(array(
            'id' => 'correoargentino/ca_floor',
            'label' => 'Piso',
            'location' => 'address',
            'required' => false,
            'type' => 'text',
        ));

        woocommerce_register_additional_checkout_field(array(
            'id' => 'correoargentino/ca_apartment',
            'label' => 'Depto',
            'location' => 'address',
            'required' => false,
            'type' => 'text',
        ));
    }
}


add_action('woocommerce_checkout_create_order_shipping_item', 'action_checkout_create_order_shipping_item', 10, 4);
function action_checkout_create_order_shipping_item($item, $package_key, $package, $order)
{
    $current_branch = WC()->session->get(CA_CHOSEN_BRANCH);
    $current_branch_name = WC()->session->get(CA_CHOSEN_BRANCH_NAME);
    $current_branch_zip_code = WC()->session->get(CA_CHOSEN_BRANCH_ZIP_CODE);

    $shipping_method_id = $item->get_method_id();

    if ($shipping_method_id == CA_PLUGIN_ID) {
        $shipping_instance_id = (int) $item->get_instance_id();
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_instance_id);
        if (isset($shipping_method->ca_data) && isset($shipping_method->ca_data[$item->get_instance_id()])) {
            $item->update_meta_data('ca_data', $shipping_method->ca_data[$shipping_instance_id]);
        }
    }

    $item->update_meta_data(CA_CHOSEN_BRANCH, $current_branch, true);
    $item->update_meta_data(CA_CHOSEN_BRANCH_NAME, $current_branch_name, true);
    $item->update_meta_data(CA_CHOSEN_BRANCH_ZIP_CODE, $current_branch_zip_code, true);
}

add_action('woocommerce_order_status_completed', 'on_payment_complete_handler', 10);

// Importación automática también al pasar a "Procesando" (según el ajuste; idempotente).
add_action('woocommerce_order_status_processing', 'on_order_processing_handler', 10);

add_action('woocommerce_order_status_cancelled', 'on_order_cancelled_handler', 10);

add_action('woocommerce_update_options_shipping_' . CA_PLUGIN_ID, 'on_settings_updated_handler');
/**
 * @throws Exception
 */
function on_settings_updated_handler()
{
    $redirectUrlBase = '?page=wc-settings&tab=shipping&section=correoargentino_shipping_method&form=';
    try {

        // Service type selector
        if (isset($_GET['form']) && $_GET['form'] == CA_SERVICE_SELECTOR) {
            $serviceType = isset($_POST[CA_SERVICE_TYPE_FIELD]) ? sanitize_text_field(wp_unslash($_POST[CA_SERVICE_TYPE_FIELD])) : null;
            $useRates = isset($_POST[CA_USE_RATES]) ? sanitize_text_field(wp_unslash($_POST[CA_USE_RATES])) : 0;
            // Guardar el disparador de importación (estado del pedido).
            if (isset($_POST[CA_IMPORT_TRIGGER])) {
                $trigger = sanitize_text_field(wp_unslash($_POST[CA_IMPORT_TRIGGER]));
                if (in_array($trigger, ['completed', 'processing', 'both'], true)) {
                    update_option(CA_IMPORT_TRIGGER, $trigger);
                }
            }
            if (isset($serviceType)) {
                update_option(CA_SERVICE_TYPE, $serviceType);
                update_option(CA_USE_RATES, $useRates);
                $service = (new CorreoArgentinoServiceFactory())->get();
                $response = $service->login();

                if (isset($response['token'])) {
                    $credentials = Utils::getCredentials();
                    $credentials["access_token"] = $response["token"];
                    $credentials["expire"] = $response["expire"];
                    $data = maybe_serialize($credentials);
                    update_option(CA_CREDENTIALS, $data);
                }
                $formType = $serviceType == PAQ_AR ? CA_LOGIN_PAQ_AR_FORM : CA_USER_VALIDATE_MI_CORREO_FORM;
                WC_Admin_Settings::add_message(CA_SUCCESS_ON_CONNECTING_TO_MI_CORREO);
                wp_safe_redirect($redirectUrlBase . $formType);
                return true;
            }
            WC_Admin_Settings::add_error(CA_ERROR_ON_CONNECTING_TO_MI_CORREO);
            return false;
        }

        // Setting credentials: MiCorreo
        if (isset($_GET['form']) && $_GET['form'] == CA_USER_VALIDATE_MI_CORREO_FORM) {
            if (isset($_POST[CA_EMAIL_FIELD]) && isset($_POST[CA_PASSWORD_FIELD])) {
                $settings = Utils::getSettings();
                $credentials = Utils::getCredentials();
                $businessDetailsFilled = Utils::businessDetailsFilled();
                $email = sanitize_text_field($_POST[CA_EMAIL_FIELD]);
                $password = sanitize_text_field($_POST[CA_PASSWORD_FIELD]);
                $service = (new CorreoArgentinoServiceFactory())->get();

                if (isset($credentials['access_token'])) {
                    $userValidateResponse = $service->userValidate($email, $password);

                    if (!isset($userValidateResponse) || $userValidateResponse["status"] != 200) {
                        WC_Admin_Settings::add_error(CA_ERROR_ON_CONNECTING_TO_MI_CORREO);
                        return false;
                    }
                    $_POST[CA_CUSTOMER_ID_FIELD] = $userValidateResponse["customerId"];
                    $settingsData = maybe_serialize($settings);
                    update_option(CA_SETTINGS, $settingsData);
                    update_option(CA_IS_CONNECTED, 1);
                    WC_Admin_Settings::add_message(CA_SUCCESS_ON_CONNECTING_TO_MI_CORREO);
                    if (!$businessDetailsFilled) {
                        wp_safe_redirect($redirectUrlBase . CA_BUSINESS_DETAILS_FORM . '&&setup=1');
                    }
                    return true;
                }
                WC_Admin_Settings::add_error(CA_ERROR_ON_CONNECTING_TO_MI_CORREO);
                return false;
            }
        }

        // Setting credentials: Paq.Ar
        if (isset($_GET['form']) && $_GET['form'] == CA_LOGIN_PAQ_AR_FORM) {
            $credentials = Utils::getCredentials();
            if (isset($_POST[CA_AGREEMENT_FIELD]) && isset($_POST[CA_APIKEY_FIELD])) {
                $businessDetailsFilled = Utils::businessDetailsFilled();
                $agreement = $_POST[CA_AGREEMENT_FIELD];
                $apiKey = $_POST[CA_APIKEY_FIELD];
                $credentials['agreement'] = $agreement;
                $credentials['api_key'] = $apiKey;
                $credentialsData = maybe_serialize($credentials);
                update_option(CA_CREDENTIALS, $credentialsData);
                $service = (new CorreoArgentinoServiceFactory())->get();
                $response = $service->login();
                if ($response && $response['status'] == 204) {
                    update_option(CA_IS_CONNECTED, 1);
                    WC_Admin_Settings::add_message(CA_SUCCESS_ON_CONNECTING_TO_PAQ_AR);
                    if (!$businessDetailsFilled) {
                        wp_safe_redirect($redirectUrlBase . CA_BUSINESS_DETAILS_FORM . '&&setup=1');
                    }
                    return true;
                }
                WC_Admin_Settings::add_error(CA_ERROR_ON_CONNECTING_TO_PAQ_AR . " \nError: " . $response['message']);
                return false;
            }
        }

        // Handle Create Account
        if (isset($_GET['form']) && $_GET['form'] == CA_BUSINESS_MI_CORREO_FORM) {
            $credentials = maybe_unserialize(get_option(CA_CREDENTIALS));
            $settings = maybe_unserialize(get_option(CA_SETTINGS));
            if (isset($_POST[CA_FORM_SUBMIT])) {
                if (!isset($credentials["access_token"])) {
                    WC_Admin_Settings::add_error(CA_NO_ACCESS_TOKEN_MESSAGE);
                }

                $service = (new CorreoArgentinoServiceFactory())->get();
                $address = [
                    "streetName" => sanitize_text_field($_POST[CA_STREET_NAME_FIELD]),
                    "streetNumber" => sanitize_text_field($_POST[CA_STREET_NUMBER_FIELD]),
                    "floor" => sanitize_text_field($_POST[CA_FLOOR_FIELD]),
                    "apartment" => sanitize_text_field($_POST[CA_DEPARTMENT_FIELD]),
                    "city" => sanitize_text_field($_POST[CA_CITY_NAME_FIELD]),
                    "provinceCode" => sanitize_text_field($_POST[CA_STATE_CODE_FIELD]),
                    "postalCode" => sanitize_text_field(Utils::normalizeZipCode($_POST[CA_ZIP_CODE_FIELD]))
                ];

                $body = [
                    "firstName" => sanitize_text_field($_POST[CA_FIRST_NAME_FIELD]),
                    "lastName" => sanitize_text_field($_POST[CA_LAST_NAME_FIELD]),
                    "email" => sanitize_text_field($_POST[CA_EMAIL_FIELD]),
                    "password" => sanitize_text_field($_POST[CA_PASSWORD_FIELD]),
                    "documentType" => sanitize_text_field($_POST[CA_DOCUMENT_TYPE_FIELD]),
                    "documentId" => sanitize_text_field($_POST[CA_DOCUMENT_ID_FIELD]),
                    "phone" => Utils::cleanPhone(sanitize_text_field($_POST[CA_PHONE_FIELD])),
                    "cellPhone" => Utils::cleanPhone(sanitize_text_field($_POST[CA_CELLPHONE_FIELD])),
                    "address" => $address,
                ];

                $response = $service->createAccount($body);
                if ($response && $response["status"] == 200) {
                    $_POST[CA_CUSTOMER_ID_FIELD] = $response["customerId"];
                    $data = maybe_serialize($settings);
                    update_option(CA_SETTINGS, $data);
                    WC_Admin_Settings::add_message(CA_SUCCESS_ON_REGISTER_TO_MI_CORREO);
                    return true;
                }
                $errorMessage = isset($response["body"]['message']) ? $response["body"]['message'] : $response['message'];
                WC_Admin_Settings::add_error($errorMessage);
            }
        }

        // Handle business details form
        if (isset($_GET['form']) && $_GET['form'] == CA_BUSINESS_DETAILS_FORM) {
            if (isset($_POST[CA_FORM_SUBMIT])) {
                update_option(CA_BUSINESS_DETAILS_FILLED, 1);
            }
        }
    } catch (\Exception $e) {
        WC_Admin_Settings::add_error('Error: ' . $e->getMessage());
    }
}

add_action('admin_enqueue_scripts', 'enqueue_admin_scripts');

// Keep this to ensure the request works properly
add_filter('http_request_timeout', function ($timeout) {
    return 15;
});

function __set_curl_to_follow(&$handle)
{
    curl_setopt($handle, CURLOPT_FOLLOWLOCATION, true);
}


add_action('http_api_curl', '__set_curl_to_follow');

// Billing and shipping addresses fields
add_filter('woocommerce_default_address_fields', 'filter_default_address_fields', 20, 1);
function filter_default_address_fields($address_fields)
{
    // FIX: antes se hacía unset + recrear sin las propiedades base de WC (type, class, etc.).
    // Ahora solo modificamos las propiedades que nos interesan, preservando el campo original.
    // FIX: 'required' = false porque si el cliente elige "a sucursal", el campo lo rellena
    // automáticamente el plugin; si elige "a domicilio", no todos tienen número de calle separado.
    $address_fields['address_2']['required']    = false;
    $address_fields['address_2']['priority']    = 60;
    $address_fields['address_2']['placeholder'] = STREET_NUMBER;
    $address_fields['address_2']['label']       = STREET_NUMBER;

    return $address_fields;
}

add_filter('woocommerce_billing_fields', 'filter_billing_fields', 20, 1);
function filter_billing_fields($billing_fields)
{
    // Solo cambiamos etiqueta/placeholder, no lo forzamos requerido.
    $billing_fields['billing_address_2']['required']    = false;
    $billing_fields['billing_address_2']['placeholder'] = STREET_NUMBER;
    $billing_fields['billing_address_2']['label']       = STREET_NUMBER;
    return $billing_fields;
}

function varnish_safe_http_headers()
{
    header('X-UA-Compatible: IE=edge,chrome=1');

    // NUNCA cachear páginas dinámicas de WooCommerce. Cachear el checkout
    // guarda un nonce viejo y rompe el AJAX (update_order_review / place order),
    // dejando el spinner cargando para siempre.
    if (
        function_exists('is_cart') && (
            is_cart() || is_checkout() || is_account_page() ||
            (defined('DOING_AJAX') && DOING_AJAX)
        )
    ) {
        if (function_exists('wc_nocache_headers')) {
            wc_nocache_headers();
        } else {
            header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
        }
        return;
    }

    session_cache_limiter('');
    header("Cache-Control: public, s-maxage=120");
}

add_action('send_headers', 'varnish_safe_http_headers');

add_filter('woocommerce_before_checkout', 'clear_wc_shipping_rates_cache');

function clear_wc_shipping_rates_cache()
{
    $packages = WC()->cart->get_shipping_packages();

    foreach ($packages as $key => $value) {
        $shipping_session = "shipping_for_package_$key";

        unset(WC()->session->$shipping_session);
    }
}

function enforce_update_shipping_methods()
{
    if (is_cart()) {
        WC()->cart->calculate_shipping();
        WC()->cart->calculate_totals();
    }
}

add_action('woocommerce_before_cart', 'enforce_update_shipping_methods');

function custom_admin_styles()
{
    echo '<style>
        .wp-list-table .column-column_cb {
            width: 18px; 
        }
    </style>';
}

add_action('admin_head', 'custom_admin_styles');

function process_bulk_orders_handler()
{
    if (Utils::getCurrentServiceType() === MI_CORREO) {
?>
        <script type="text/javascript">
            jQuery(document).ready(function($) {
                const mainCheckboxes = $('.wc-correoargentino-all-orders');
                const orderCheckboxes = $('input[name="order_id[]"]');

                mainCheckboxes.on('change', function() {
                    const isChecked = $(this).prop('checked');
                    mainCheckboxes.prop('checked', isChecked);
                    orderCheckboxes.prop('checked', isChecked);
                });

                orderCheckboxes.on('change', function() {
                    const allChecked = orderCheckboxes.filter(':checked').length === orderCheckboxes.length;
                    mainCheckboxes.prop('checked', allChecked);
                });


                $('.bulk-actions-button').on('click', function() {
                    $(this).attr('disabled', true);
                    console.log('Processing...');
                    const selectedAction = $('.bulk-actions-top option:selected').val();

                    if (selectedAction == -1) return

                    const selectedOrderIds = [];


                    $('input[name="order_id[]"]:checked').each(function() {
                        selectedOrderIds.push($(this).val());
                    });

                    if (selectedOrderIds.length > 10) {
                        alert('Solo se permiten 10 registros por operación');
                        return;
                    }

                    const path = "<?php echo esc_url(admin_url('admin-ajax.php')); ?>";
                    const processOrdersNonce = "<?php echo esc_js(wp_create_nonce('ca_process_order_nonce')); ?>";

                    const promises = selectedOrderIds.map(orderId => {
                        showLoadingMessage(orderId);
                        return new Promise((resolve, reject) => {
                            $.ajax({
                                type: 'POST',
                                url: path,
                                data: {
                                    action: 'process_orders_handler',
                                    order_id: orderId,
                                    nonce: processOrdersNonce,
                                },
                                success: function(response) {
                                    resolve(response);
                                },
                                error: function(error) {
                                    reject(error);
                                },
                                complete: function() {
                                    hideLoadingMessage(orderId);
                                }
                            });
                        });
                    });

                    Promise.all(promises)
                        .then(results => {
                            results.forEach(result => {
                                const {
                                    order_id,
                                    reference,
                                    api_error_message
                                } = result.data;
                                if (!reference) {
                                    handleError(order_id, 'Error: ' + api_error_message);
                                    return
                                }
                                handleSuccess(order_id, reference);
                            });

                            new Promise(resolve => setTimeout(resolve, 3000)).then(() => {
                                window.location.reload();
                            });
                        }).catch(errors => {
                            console.error('Error in processing orders:', errors);
                            errors.forEach(error => {
                                console.log(error)
                            });
                        });

                    function handleSuccess(orderId, reference) {
                        const trackingColumn = $('.ph-tracking_number-' + orderId);
                        const url = reference;
                        // Find the checkbox in the same table row and hide it
                        const checkbox = trackingColumn.closest('tr').find('input[type="checkbox"]');
                        checkbox.hide();
                        trackingColumn.empty();
                        trackingColumn.html(url);
                    }

                    function handleError(orderId, status) {
                        const statusColumn = $('.ph-tracking_number-' + orderId);
                        statusColumn.html('<span style="color: #ff645c;">' + status + '</span>');
                    }

                    function showLoadingMessage(orderId) {
                        $('.ph-tracking_number-' + orderId).text('Procesando...');
                    }

                    function hideLoadingMessage(orderId) {
                        $('.ph-tracking_number-' + orderId).text('');
                    }
                });
            });
        </script>
<?php
    }
}

add_action('admin_footer', 'process_bulk_orders_handler');

add_action('admin_init', function () {
    if (empty(Utils::getCurrentServiceType()) || !Utils::isConnected() || isset($_GET['form']) && $_GET['form'] === CA_BUSINESS_DETAILS_FORM) {
        return;
    }
    if (!Utils::canListRates()) {
        Utils::message(CA_BUSINESS_DETAILS_NOT_FILLED_MESSAGE, 'warning');
    }
});

add_filter('woocommerce_checkout_get_value', 'custom_edit_shipping_default_values', 10, 2);

function custom_edit_shipping_default_values($value, $input)
{
    $chosenShippingMethod = WC()->session->get('chosen_shipping_methods');
    $isBranch = Utils::isBranch($chosenShippingMethod[0]);
    $fields_to_modify = array(
        'shipping_city',
        'shipping_state',
        'shipping_postcode',
        'shipping_company',
        'shipping_address_1',
        'shipping_address_2'
    );

    if (!$isBranch) {
        Utils::unset_wc_chosen_branch_values();

        if (in_array($input, $fields_to_modify) && $input === 'shipping_company') {
            $value = '';
        }
        return $value;
    }

    if (in_array($input, $fields_to_modify)) {
        switch ($input) {
            case 'shipping_postcode':
                // PostalCode
                $value = WC()->session->get(CA_CHOSEN_BRANCH_ZIP_CODE);
                break;
            case 'shipping_city':
                // City
                $value = WC()->session->get(CA_CHOSEN_BRANCH_CITY);
                break;
            case 'shipping_state':
                // State
                $value = WC()->session->get(CA_CHOSEN_PROVINCE_CODE);
                break;
            case 'shipping_address_1':
                // Calle de la sucursal (sin el ID técnico interno que confundía al cliente).
                // El ID se guarda en los metadatos del pedido via CA_CHOSEN_BRANCH.
                $value = WC()->session->get(CA_CHOSEN_BRANCH_STREET_NAME);
                break;
            case 'shipping_address_2':
                // StreetNumber
                $value = WC()->session->get(CA_CHOSEN_BRANCH_STREET_NUMBER);
                break;
            case 'shipping_company':
                // AgencyName
                $value = WC()->session->get(CA_CHOSEN_BRANCH_NAME);
                break;
        }
    }

    return $value;
}

add_action('woocommerce_thankyou', 'flush_chosen_branch_data');

function flush_chosen_branch_data($order_id)
{
    if (is_wc_endpoint_url('order-received')) {
        Utils::unset_wc_chosen_branch_values();
        restore_wc_shipping_address($order_id);
    }
}

function update_wc_customer_shipping_address($customer_id)
{
    update_user_meta($customer_id, 'shipping_address_1', WC()->session->get(CA_CUSTOMER_SHIPPING_ADDRESS_1));
    update_user_meta($customer_id, 'shipping_address_2', WC()->session->get(CA_CUSTOMER_SHIPPING_ADDRESS_2));
    update_user_meta($customer_id, 'shipping_city', WC()->session->get(CA_CUSTOMER_SHIPPING_CITY));
    update_user_meta($customer_id, 'shipping_state', WC()->session->get(CA_CUSTOMER_SHIPPING_STATE));
    update_user_meta($customer_id, 'shipping_postcode', WC()->session->get(CA_CUSTOMER_SHIPPING_POSTCODE));
    update_user_meta($customer_id, 'shipping_company', WC()->session->get(CA_CUSTOMER_SHIPPING_COMPANY));

    wp_update_user(array('ID' => $customer_id));
}

function restore_wc_shipping_address($order_id)
{
    $order = wc_get_order($order_id);
    $customer_id = $order->get_customer_id();

    update_wc_customer_shipping_address($customer_id);
}

function set_temp_shipping_address($data)
{
    $user = wp_get_current_user();

    // FIX: para usuarios invitados (guest) $user->ID = 0 → get_user_meta devuelve vacío
    // y luego restore_wc_shipping_address() sobreescribía la dirección del pedido con vacíos.
    if (!$user->ID) {
        return;
    }

    $shipping_address = array(
        'address_1' => get_user_meta($user->ID, 'shipping_address_1', true),
        'address_2' => get_user_meta($user->ID, 'shipping_address_2', true),
        'city' => get_user_meta($user->ID, 'shipping_city', true),
        'state' => get_user_meta($user->ID, 'shipping_state', true),
        'postcode' => get_user_meta($user->ID, 'shipping_postcode', true),
        'company' => get_user_meta($user->ID, 'shipping_company', true),
    );

    WC()->session->set(CA_CUSTOMER_SHIPPING_ADDRESS_1, $shipping_address['address_1']);
    WC()->session->set(CA_CUSTOMER_SHIPPING_ADDRESS_2, $shipping_address['address_2']);
    WC()->session->set(CA_CUSTOMER_SHIPPING_CITY, $shipping_address['city']);
    WC()->session->set(CA_CUSTOMER_SHIPPING_STATE, $shipping_address['state']);
    WC()->session->set(CA_CUSTOMER_SHIPPING_POSTCODE, $shipping_address['postcode']);
    WC()->session->set(CA_CUSTOMER_SHIPPING_COMPANY, $shipping_address['company']);
}

add_action('woocommerce_before_cart', 'set_temp_shipping_address');

//add_filter('woocommerce_cart_shipping_packages', 'restore_initial_shipping_address');

function restore_initial_shipping_address($packages)
{
    $user = wp_get_current_user();
    $customer_id = (string)$user->ID;

    if (!empty($packages) && is_cart()) {
        update_wc_customer_shipping_address($customer_id);
    }

    return $packages;
}

add_action('woocommerce_customer_save_address', 'save_wc_customer_shipping_address', 10, 2);

function save_wc_customer_shipping_address($customer_id, $load_address)
{
    if ($load_address === 'shipping') {
        set_temp_shipping_address($customer_id);
    }
}

add_action('admin_enqueue_scripts', 'enqueue_woocommerce_admin_styles');

function enqueue_woocommerce_admin_styles()
{
    // Check if WooCommerce is active
    if (class_exists('WooCommerce')) {
        // Enqueue WooCommerce admin stylesheets
        wp_enqueue_style('woocommerce_admin_styles', plugins_url('woocommerce/assets/css/admin.css'));
    }
}

add_filter('woocommerce_get_cart_url', 'custom_cart_page_url');
function custom_cart_page_url($url)
{
    $new_cart_page_slug = 'cart-2';

    $new_cart_page_id = url_to_postid(home_url('/') . $new_cart_page_slug);

    if ($new_cart_page_id) {
        $new_cart_page_permalink = get_permalink($new_cart_page_id);

        if ($new_cart_page_permalink) {
            $url = $new_cart_page_permalink;
        }
    }

    return $url;
}

add_action('woocommerce_checkout_update_order_review', 'update_order_review', 10, 0);

function update_order_review()
{
    $chosenShippingMethod = WC()->session->get('chosen_shipping_methods');
    $isBranch = Utils::isBranch($chosenShippingMethod[0]);
    if (!$isBranch) {
        Utils::unset_wc_chosen_branch_values();
    }
}



/**
 * Check if branches are selected
 */
add_action('woocommerce_checkout_process', function () {
    $chosenShippingMethod = WC()->session->get('chosen_shipping_methods');
    if (empty($chosenShippingMethod)) {
        return true;
    }
    $isBranch = Utils::isBranch($chosenShippingMethod[0]);
    if (
        $isBranch &&
        (
            (WC()->session->get(CA_CHOSEN_BRANCH) === null) ||
            (WC()->session->get(CA_CHOSEN_PROVINCE_CODE) === null)
        )
    ) {
        wc_add_notice(__('Correo Argentino. Al seleccionar envio a sucursal, debe seleccionar una provincia y una sucursal de destino', 'woocommerce'), 'error');
        return false;
    }
    return true;
}, 20);


add_action('wp_footer', function() {
    ?>
    <style>
        .non-interactive {
            pointer-events: none;
            background-color: #f0f0f0;
        }
        .disabled-checkbox {
            pointer-events: none;
            opacity: 0.5;
        }
    </style>
    <script type="text/javascript">
    jQuery(document).ready(function($) {

        let wasProvinceOrBranchVisible = false;

        // FIX: el ID real del contenedor de sucursales es dinámico (ca_container_select_{instance_id}),
        // no '#ca_container_select_branches' (que nunca existió en el DOM). Usamos [id^=] para
        // matchear cualquier instancia excluyendo el selector de provincias.
        function isBranchSelectorVisible() {
            return $('[id^="ca_container_select_"]').not('#ca_container_select_provinces').filter(':visible').length > 0;
        }

        function toggleShippingAddress() {
            var provinceSelectVisible = $('#ca_container_select_provinces').is(':visible');
            var branchSelectVisible = isBranchSelectorVisible();

            if (provinceSelectVisible || branchSelectVisible) {

                wasProvinceOrBranchVisible = true;

                // En lugar de forzar el check y mostrar en readonly, OCULTAMOS todo el formulario de envío
                $('#ship-to-different-address').hide();
                $('.shipping_address').hide();
                $('#ship-to-different-address-checkbox').prop('checked', false);

                // Mostramos una tarjeta de aviso bonita
                if (!$('#ca_branch_address_notice').length) {
                    $('#ship-to-different-address').before(
                        '<div id="ca_branch_address_notice" class="ca-branch-summary-card">' +
                        '<h4><span class="dashicons dashicons-store"></span> Envío a sucursal Correo Argentino</h4>' +
                        '<p>Tu paquete será enviado a la sucursal seleccionada.</p>' +
                        '<p style="font-size:12px; color:#666; margin-top:8px;">No es necesario que ingreses otra dirección de envío.</p>' +
                        '</div>'
                    );
                }
            } else {

                // Restaurar visibilidad normal
                $('#ship-to-different-address').show();
                if ($('#ship-to-different-address-checkbox').is(':checked')) {
                    $('.shipping_address').show();
                } else {
                    $('.shipping_address').hide();
                }
                
                $('#correo_argentino_review_order_section_address').hide();
                $('#ca_branch_address_notice').remove();

                if (wasProvinceOrBranchVisible) {
                    loadShippingAddressData();
                    wasProvinceOrBranchVisible = false;
                }
            }
        }

        function loadShippingAddressData() {
            <?php if (is_user_logged_in()) : ?>
                $('#shipping_first_name').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_first_name', true)); ?>');
                $('#shipping_last_name').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_last_name', true)); ?>');
                $('#shipping_company').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_company', true)); ?>');
                $('#shipping_address_1').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_address_1', true)); ?>');
                $('#shipping_address_2').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_address_2', true)); ?>');
                $('#shipping_city').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_city', true)); ?>');
                $('#shipping_state').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_state', true)); ?>').trigger('change');
                $('#shipping_postcode').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_postcode', true)); ?>');
                $('#shipping_phone').val('<?php echo esc_js(get_user_meta(get_current_user_id(), 'shipping_phone', true)); ?>');
            <?php else : ?>
                $('#shipping_first_name').val($('#billing_first_name').val());
                $('#shipping_last_name').val($('#billing_last_name').val());
                $('#shipping_company').val($('#billing_company').val());
                $('#shipping_address_1').val($('#billing_address_1').val());
                $('#shipping_address_2').val($('#billing_address_2').val());
                $('#shipping_city').val($('#billing_city').val());
                $('#shipping_state').val($('#billing_state').val()).trigger('change');
                $('#shipping_postcode').val($('#billing_postcode').val());
                $('#shipping_phone').val($('#billing_phone').val());
            <?php endif; ?>
        }

        
        toggleShippingAddress();

        // Escuchar cambios en ambos selectores (provincia y sucursal, este último con ID dinámico).
        $(document).on('change', '#ca_container_select_provinces, [id^="ca_container_select_"]', function() {
            toggleShippingAddress();
        });

        $('#ship-to-different-address-checkbox').on('change', function() {
            if (!$('#ca_container_select_provinces').is(':visible') && !isBranchSelectorVisible()) {
                toggleShippingAddress();
            }
        });

        $(document.body).on('updated_checkout', function() {
            toggleShippingAddress();
        });
    });
    </script>
    <?php
});

/**
 * Mostrar mensaje de envío gratuito en el carrito
 */
add_action('woocommerce_before_cart_table', 'display_free_shipping_message_cart');
function display_free_shipping_message_cart() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen_shipping_methods)) {
        return;
    }
    
    $chosen_method = $chosen_shipping_methods[0];
    if (strpos($chosen_method, CA_PLUGIN_ID) === 0) {
        $shipping_method_id = (int) substr($chosen_method, strlen(CA_PLUGIN_ID) + 1);
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_method_id);
        $free_shipping_threshold = $shipping_method->get_option('free_shipping_threshold');
        
        if (!empty($free_shipping_threshold) && is_numeric($free_shipping_threshold)) {
            $cart_subtotal = WC()->cart->get_subtotal();
            $remaining = floatval($free_shipping_threshold) - $cart_subtotal;
            
            if ($remaining > 0) {
                echo '<div class="woocommerce-info correoargentino-free-shipping-info">';
                echo '<span class="dashicons dashicons-info"></span> ';
                printf(
                    __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                    wc_price($remaining)
                );
                echo '</div>';
            } else {
                echo '<div class="woocommerce-message correoargentino-free-shipping-success">';
                echo '<span class="dashicons dashicons-yes-alt"></span> ';
                echo __('¡Felicitaciones! Tu pedido califica para envío gratuito con Correo Argentino.', 'correoargentino');
                echo '</div>';
            }
        }
    }
}

/**
 * Mostrar mensaje de envío gratuito en el checkout
 */
add_action('woocommerce_before_checkout_form', 'display_free_shipping_message_checkout');
function display_free_shipping_message_checkout() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    // Solo mostrar si hay métodos de envío de Correo Argentino disponibles
    $available_methods = WC()->shipping()->get_shipping_methods();
    $has_ca_methods = false;
    $free_shipping_threshold = 0;
    
    foreach ($available_methods as $method) {
        if ($method instanceof WC_Correo_Argentino_Shipping_Method) {
            $has_ca_methods = true;
            $threshold = $method->get_option('free_shipping_threshold');
            if (!empty($threshold) && is_numeric($threshold)) {
                $free_shipping_threshold = max($free_shipping_threshold, floatval($threshold));
            }
        }
    }
    
    if ($has_ca_methods && $free_shipping_threshold > 0) {
        $cart_subtotal = WC()->cart->get_subtotal();
        $remaining = $free_shipping_threshold - $cart_subtotal;
        
        if ($remaining > 0) {
            echo '<div class="woocommerce-info correoargentino-free-shipping-info checkout">';
            echo '<span class="dashicons dashicons-info"></span> ';
            printf(
                __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                wc_price($remaining)
            );
            echo '</div>';
        } else {
            echo '<div class="woocommerce-message correoargentino-free-shipping-success checkout">';
            echo '<span class="dashicons dashicons-yes-alt"></span> ';
            echo __('¡Tu pedido califica para envío gratuito con Correo Argentino!', 'correoargentino');
            echo '</div>';
        }
    }
}

/**
 * Mostrar mensaje de envío gratuito en WooCommerce Blocks (Carrito)
 */
add_action('woocommerce_blocks_cart_block_registry', 'display_free_shipping_message_blocks_cart');
function display_free_shipping_message_blocks_cart() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen_shipping_methods)) {
        return;
    }
    
    $chosen_method = $chosen_shipping_methods[0];
    if (strpos($chosen_method, CA_PLUGIN_ID) === 0) {
        $shipping_method_id = (int) substr($chosen_method, strlen(CA_PLUGIN_ID) + 1);
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_method_id);
        $free_shipping_threshold = $shipping_method->get_option('free_shipping_threshold');
        
        if (!empty($free_shipping_threshold) && is_numeric($free_shipping_threshold)) {
            $cart_subtotal = WC()->cart->get_subtotal();
            $remaining = floatval($free_shipping_threshold) - $cart_subtotal;
            
            if ($remaining > 0) {
                echo '<div class="woocommerce-info correoargentino-free-shipping-info blocks-cart">';
                echo '<span class="dashicons dashicons-info"></span> ';
                printf(
                    __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                    wc_price($remaining)
                );
                echo '</div>';
            } else {
                echo '<div class="woocommerce-message correoargentino-free-shipping-success blocks-cart">';
                echo '<span class="dashicons dashicons-yes-alt"></span> ';
                echo __('¡Felicitaciones! Tu pedido califica para envío gratuito con Correo Argentino.', 'correoargentino');
                echo '</div>';
            }
        }
    }
}

/**
 * Mostrar mensaje de envío gratuito en WooCommerce Blocks (Checkout)
 */
add_action('woocommerce_blocks_checkout_block_registry', 'display_free_shipping_message_blocks_checkout');
function display_free_shipping_message_blocks_checkout() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    // Solo mostrar si hay métodos de envío de Correo Argentino disponibles
    $available_methods = WC()->shipping()->get_shipping_methods();
    $has_ca_methods = false;
    $free_shipping_threshold = 0;
    
    foreach ($available_methods as $method) {
        if ($method instanceof WC_Correo_Argentino_Shipping_Method) {
            $has_ca_methods = true;
            $threshold = $method->get_option('free_shipping_threshold');
            if (!empty($threshold) && is_numeric($threshold)) {
                $free_shipping_threshold = max($free_shipping_threshold, floatval($threshold));
            }
        }
    }
    
    if ($has_ca_methods && $free_shipping_threshold > 0) {
        $cart_subtotal = WC()->cart->get_subtotal();
        $remaining = $free_shipping_threshold - $cart_subtotal;
        
        if ($remaining > 0) {
            echo '<div class="woocommerce-info correoargentino-free-shipping-info blocks-checkout">';
            echo '<span class="dashicons dashicons-info"></span> ';
            printf(
                __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                wc_price($remaining)
            );
            echo '</div>';
        } else {
            echo '<div class="woocommerce-message correoargentino-free-shipping-success blocks-checkout">';
            echo '<span class="dashicons dashicons-yes-alt"></span> ';
            echo __('¡Tu pedido califica para envío gratuito con Correo Argentino!', 'correoargentino');
            echo '</div>';
        }
    }
}

/**
 * Hooks específicos para WooCommerce Blocks
 */
add_action('woocommerce_blocks_cart_block_registry', 'add_free_shipping_hooks_blocks_cart');
function add_free_shipping_hooks_blocks_cart() {
    // Hook para mostrar mensaje antes del contenido del carrito
    add_action('woocommerce_blocks_cart_block_content', 'display_free_shipping_message_blocks_cart', 5);
    
    // Hook para mostrar mensaje después del header del carrito
    add_action('woocommerce_blocks_cart_block_header', 'display_free_shipping_message_blocks_cart', 15);
}

add_action('woocommerce_blocks_checkout_block_registry', 'add_free_shipping_hooks_blocks_checkout');
function add_free_shipping_hooks_blocks_checkout() {
    // Hook para mostrar mensaje antes del contenido del checkout
    add_action('woocommerce_blocks_checkout_block_content', 'display_free_shipping_message_blocks_checkout', 5);
    
    // Hook para mostrar mensaje después del header del checkout
    add_action('woocommerce_blocks_checkout_block_header', 'display_free_shipping_message_blocks_checkout', 15);
}

/**
 * Hooks alternativos para WooCommerce Blocks usando filtros de contenido
 */
add_filter('woocommerce_blocks_cart_block_content', 'add_free_shipping_message_to_cart_blocks', 10, 1);
function add_free_shipping_message_to_cart_blocks($content) {
    if (!WC()->cart->needs_shipping()) {
        return $content;
    }
    
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen_shipping_methods)) {
        return $content;
    }
    
    $chosen_method = $chosen_shipping_methods[0];
    if (strpos($chosen_method, CA_PLUGIN_ID) === 0) {
        $shipping_method_id = (int) substr($chosen_method, strlen(CA_PLUGIN_ID) + 1);
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_method_id);
        $free_shipping_threshold = $shipping_method->get_option('free_shipping_threshold');
        
        if (!empty($free_shipping_threshold) && is_numeric($free_shipping_threshold)) {
            $cart_subtotal = WC()->cart->get_subtotal();
            $remaining = floatval($free_shipping_threshold) - $cart_subtotal;
            
            $message = '';
            if ($remaining > 0) {
                $message = '<div class="woocommerce-info correoargentino-free-shipping-info blocks-cart">';
                $message .= '<span class="dashicons dashicons-info"></span> ';
                $message .= sprintf(
                    __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                    wc_price($remaining)
                );
                $message .= '</div>';
            } else {
                $message = '<div class="woocommerce-message correoargentino-free-shipping-success blocks-cart">';
                $message .= '<span class="dashicons dashicons-yes-alt"></span> ';
                $message .= __('¡Felicitaciones! Tu pedido califica para envío gratuito con Correo Argentino.', 'correoargentino');
                $message .= '</div>';
            }
            
            // Insertar el mensaje al principio del contenido
            return $message . $content;
        }
    }
    
    return $content;
}

add_filter('woocommerce_blocks_checkout_block_content', 'add_free_shipping_message_to_checkout_blocks', 10, 1);
function add_free_shipping_message_to_checkout_blocks($content) {
    if (!WC()->cart->needs_shipping()) {
        return $content;
    }
    
    // Solo mostrar si hay métodos de envío de Correo Argentino disponibles
    $available_methods = WC()->shipping()->get_shipping_methods();
    $has_ca_methods = false;
    $free_shipping_threshold = 0;
    
    foreach ($available_methods as $method) {
        if ($method instanceof WC_Correo_Argentino_Shipping_Method) {
            $has_ca_methods = true;
            $threshold = $method->get_option('free_shipping_threshold');
            if (!empty($threshold) && is_numeric($threshold)) {
                $free_shipping_threshold = max($free_shipping_threshold, floatval($threshold));
            }
        }
    }
    
    if ($has_ca_methods && $free_shipping_threshold > 0) {
        $cart_subtotal = WC()->cart->get_subtotal();
        $remaining = $free_shipping_threshold - $cart_subtotal;
        
        $message = '';
        if ($remaining > 0) {
            $message = '<div class="woocommerce-info correoargentino-free-shipping-info blocks-checkout">';
            $message .= '<span class="dashicons dashicons-info"></span> ';
            $message .= sprintf(
                __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                wc_price($remaining)
            );
            $message .= '</div>';
        } else {
            $message = '<div class="woocommerce-message correoargentino-free-shipping-success blocks-checkout">';
            $message .= '<span class="dashicons dashicons-yes-alt"></span> ';
            $message .= __('¡Tu pedido califica para envío gratuito con Correo Argentino!', 'correoargentino');
            $message .= '</div>';
        }
        
        // Insertar el mensaje al principio del contenido
        return $message . $content;
    }
    
    return $content;
}

/**
 * Actualizar mensajes de envío gratuito dinámicamente
 *
 * DESACTIVADO: este hook estaba enganchado a 'woocommerce_cart_updated', que se
 * dispara durante el AJAX 'update_order_review' del checkout (y en add_to_cart,
 * etc.). Al llamar wp_send_json() terminaba la petición devolviendo SU propio
 * JSON en vez de los fragmentos que espera WooCommerce, dejando el checkout
 * "cargando" para siempre. La info de envío gratis ya tiene su endpoint propio
 * (wp_ajax_get_free_shipping_info), así que este enganche se removió.
 */
// add_action('woocommerce_cart_updated', 'update_free_shipping_messages');
function update_free_shipping_messages() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }

    // Solo ejecutar en AJAX
    if (!wp_doing_ajax()) {
        return;
    }
    
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen_shipping_methods)) {
        return;
    }
    
    $chosen_method = $chosen_shipping_methods[0];
    if (strpos($chosen_method, CA_PLUGIN_ID) === 0) {
        $shipping_method_id = (int) substr($chosen_method, strlen(CA_PLUGIN_ID) + 1);
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_method_id);
        $free_shipping_threshold = $shipping_method->get_option('free_shipping_threshold');
        
        if (!empty($free_shipping_threshold) && is_numeric($free_shipping_threshold)) {
            $cart_subtotal = WC()->cart->get_subtotal();
            $remaining = floatval($free_shipping_threshold) - $cart_subtotal;
            
            // Enviar datos para actualización dinámica
            wp_send_json([
                'free_shipping_enabled' => true,
                'threshold' => $free_shipping_threshold,
                'subtotal' => $cart_subtotal,
                'remaining' => $remaining,
                'qualifies' => $remaining <= 0,
                'remaining_formatted' => wc_price($remaining)
            ]);
        }
    }
}

/**
 * Endpoint AJAX para obtener información del envío gratuito
 */
add_action('wp_ajax_get_free_shipping_info', 'ajax_get_free_shipping_info');
add_action('wp_ajax_nopriv_get_free_shipping_info', 'ajax_get_free_shipping_info');
function ajax_get_free_shipping_info() {
    // Verificar nonce
    $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
    if (!wp_verify_nonce($nonce, 'wc_correoargentino_nonce')) {
        wp_send_json_error('Nonce inválido');
    }
    
    if (!WC()->cart->needs_shipping()) {
        wp_send_json_error('Carrito no necesita envío');
    }
    
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen_shipping_methods)) {
        wp_send_json_error('No hay método de envío seleccionado');
    }
    
    $chosen_method = $chosen_shipping_methods[0];
    if (strpos($chosen_method, CA_PLUGIN_ID) === 0) {
        $shipping_method_id = (int) substr($chosen_method, strlen(CA_PLUGIN_ID) + 1);
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_method_id);
        $free_shipping_threshold = $shipping_method->get_option('free_shipping_threshold');
        
        if (!empty($free_shipping_threshold) && is_numeric($free_shipping_threshold)) {
            $cart_subtotal = WC()->cart->get_subtotal();
            $remaining = floatval($free_shipping_threshold) - $cart_subtotal;
            
            wp_send_json_success([
                'free_shipping_enabled' => true,
                'threshold' => $free_shipping_threshold,
                'subtotal' => $cart_subtotal,
                'remaining' => $remaining,
                'qualifies' => $remaining <= 0,
                'remaining_formatted' => wc_price($remaining)
            ]);
        } else {
            wp_send_json_error('Envío gratuito no configurado');
        }
    } else {
        wp_send_json_error('Método de envío no es Correo Argentino');
    }
}

/**
 * Mostrar información del envío gratuito en el panel de administración
 */
add_action('woocommerce_admin_order_data_after_shipping_address', 'display_free_shipping_info_admin');
function display_free_shipping_info_admin($order) {
    $shipping_methods = $order->get_shipping_methods();
    
    foreach ($shipping_methods as $shipping_method) {
        if (strpos($shipping_method->get_method_id(), CA_PLUGIN_ID) === 0) {
            $is_free_shipping = $shipping_method->get_meta('is_free_shipping');
            $original_cost = $shipping_method->get_meta('original_cost');
            $free_shipping_threshold = $shipping_method->get_meta('free_shipping_threshold');
            
            if ($is_free_shipping && !empty($original_cost)) {
                echo '<div class="correoargentino-admin-info">';
                echo '<h4>' . __('Información de Envío Gratuito', 'correoargentino') . '</h4>';
                echo '<p><strong>' . __('Costo original del envío:', 'correoargentino') . '</strong> ' . wc_price($original_cost) . '</p>';
                echo '<p><strong>' . __('Umbral para envío gratuito:', 'correoargentino') . '</strong> ' . wc_price($free_shipping_threshold) . '</p>';
                echo '<p><strong>' . __('Subtotal de la orden:', 'correoargentino') . '</strong> ' . wc_price($order->get_subtotal()) . '</p>';
                echo '<p><strong>' . __('Estado:', 'correoargentino') . '</strong> <span style="color: green;">✓ ' . __('Envío gratuito aplicado', 'correoargentino') . '</span></p>';
                echo '</div>';
            }
            break;
        }
    }
}

/**
 * Hooks adicionales para WooCommerce Blocks
 */
add_action('woocommerce_blocks_cart_block_registry', 'add_additional_blocks_hooks');
function add_additional_blocks_hooks() {
    // Hook para el mini carrito
    add_action('woocommerce_mini_cart_contents', 'display_free_shipping_message_mini_cart', 5);
    
    // Hook para el carrito completo
    add_action('woocommerce_cart_contents', 'display_free_shipping_message_cart_blocks', 5);
    
    // Hook para el resumen del carrito
    add_action('woocommerce_cart_collaterals', 'display_free_shipping_message_cart_summary', 5);
}

add_action('woocommerce_blocks_checkout_block_registry', 'add_additional_checkout_blocks_hooks');
function add_additional_checkout_blocks_hooks() {
    // Hook para el resumen del checkout
    add_action('woocommerce_checkout_order_review', 'display_free_shipping_message_checkout_summary', 5);
    
    // Hook para el formulario de checkout
    add_action('woocommerce_checkout_before_customer_details', 'display_free_shipping_message_checkout_form', 5);
}

/**
 * Mostrar mensaje de envío gratuito en el mini carrito
 */
function display_free_shipping_message_mini_cart() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen_shipping_methods)) {
        return;
    }
    
    $chosen_method = $chosen_shipping_methods[0];
    if (strpos($chosen_method, CA_PLUGIN_ID) === 0) {
        $shipping_method_id = (int) substr($chosen_method, strlen(CA_PLUGIN_ID) + 1);
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_method_id);
        $free_shipping_threshold = $shipping_method->get_option('free_shipping_threshold');
        
        if (!empty($free_shipping_threshold) && is_numeric($free_shipping_threshold)) {
            $cart_subtotal = WC()->cart->get_subtotal();
            $remaining = floatval($free_shipping_threshold) - $cart_subtotal;
            
            if ($remaining > 0) {
                echo '<div class="woocommerce-info correoargentino-free-shipping-info mini-cart">';
                echo '<span class="dashicons dashicons-info"></span> ';
                printf(
                    __('¡Agregá productos por %s más y obtené envío gratuito!', 'correoargentino'),
                    wc_price($remaining)
                );
                echo '</div>';
            } else {
                echo '<div class="woocommerce-message correoargentino-free-shipping-success mini-cart">';
                echo '<span class="dashicons dashicons-yes-alt"></span> ';
                echo __('¡Envío gratuito!', 'correoargentino');
                echo '</div>';
            }
        }
    }
}

/**
 * Mostrar mensaje de envío gratuito en el carrito (bloques)
 */
function display_free_shipping_message_cart_blocks() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen_shipping_methods)) {
        return;
    }
    
    $chosen_method = $chosen_shipping_methods[0];
    if (strpos($chosen_method, CA_PLUGIN_ID) === 0) {
        $shipping_method_id = (int) substr($chosen_method, strlen(CA_PLUGIN_ID) + 1);
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_method_id);
        $free_shipping_threshold = $shipping_method->get_option('free_shipping_threshold');
        
        if (!empty($free_shipping_threshold) && is_numeric($free_shipping_threshold)) {
            $cart_subtotal = WC()->cart->get_subtotal();
            $remaining = floatval($free_shipping_threshold) - $cart_subtotal;
            
            if ($remaining > 0) {
                echo '<div class="woocommerce-info correoargentino-free-shipping-info cart-blocks">';
                echo '<span class="dashicons dashicons-info"></span> ';
                printf(
                    __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                    wc_price($remaining)
                );
                echo '</div>';
            } else {
                echo '<div class="woocommerce-message correoargentino-free-shipping-success cart-blocks">';
                echo '<span class="dashicons dashicons-yes-alt"></span> ';
                echo __('¡Felicitaciones! Tu pedido califica para envío gratuito con Correo Argentino.', 'correoargentino');
                echo '</div>';
            }
        }
    }
}

/**
 * Mostrar mensaje de envío gratuito en el resumen del carrito
 */
function display_free_shipping_message_cart_summary() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    $chosen_shipping_methods = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen_shipping_methods)) {
        return;
    }
    
    $chosen_method = $chosen_shipping_methods[0];
    if (strpos($chosen_method, CA_PLUGIN_ID) === 0) {
        $shipping_method_id = (int) substr($chosen_method, strlen(CA_PLUGIN_ID) + 1);
        $shipping_method = new WC_Correo_Argentino_Shipping_Method($shipping_method_id);
        $free_shipping_threshold = $shipping_method->get_option('free_shipping_threshold');
        
        if (!empty($free_shipping_threshold) && is_numeric($free_shipping_threshold)) {
            $cart_subtotal = WC()->cart->get_subtotal();
            $remaining = floatval($free_shipping_threshold) - $cart_subtotal;
            
            if ($remaining > 0) {
                echo '<div class="woocommerce-info correoargentino-free-shipping-info cart-summary">';
                echo '<span class="dashicons dashicons-info"></span> ';
                printf(
                    __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                    wc_price($remaining)
                );
                echo '</div>';
            } else {
                echo '<div class="woocommerce-message correoargentino-free-shipping-success cart-summary">';
                echo '<span class="dashicons dashicons-yes-alt"></span> ';
                echo __('¡Felicitaciones! Tu pedido califica para envío gratuito con Correo Argentino.', 'correoargentino');
                echo '</div>';
            }
        }
    }
}

/**
 * Mostrar mensaje de envío gratuito en el resumen del checkout
 */
function display_free_shipping_message_checkout_summary() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    // Solo mostrar si hay métodos de envío de Correo Argentino disponibles
    $available_methods = WC()->shipping()->get_shipping_methods();
    $has_ca_methods = false;
    $free_shipping_threshold = 0;
    
    foreach ($available_methods as $method) {
        if ($method instanceof WC_Correo_Argentino_Shipping_Method) {
            $has_ca_methods = true;
            $threshold = $method->get_option('free_shipping_threshold');
            if (!empty($threshold) && is_numeric($threshold)) {
                $free_shipping_threshold = max($free_shipping_threshold, floatval($threshold));
            }
        }
    }
    
    if ($has_ca_methods && $free_shipping_threshold > 0) {
        $cart_subtotal = WC()->cart->get_subtotal();
        $remaining = $free_shipping_threshold - $cart_subtotal;
        
        if ($remaining > 0) {
            echo '<div class="woocommerce-info correoargentino-free-shipping-info checkout-summary">';
            echo '<span class="dashicons dashicons-info"></span> ';
            printf(
                __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                wc_price($remaining)
            );
            echo '</div>';
        } else {
            echo '<div class="woocommerce-message correoargentino-free-shipping-success checkout-summary">';
            echo '<span class="dashicons dashicons-yes-alt"></span> ';
            echo __('¡Tu pedido califica para envío gratuito con Correo Argentino!', 'correoargentino');
            echo '</div>';
        }
    }
}

/**
 * Mostrar mensaje de envío gratuito en el formulario de checkout
 */
function display_free_shipping_message_checkout_form() {
    if (!WC()->cart->needs_shipping()) {
        return;
    }
    
    // Solo mostrar si hay métodos de envío de Correo Argentino disponibles
    $available_methods = WC()->shipping()->get_shipping_methods();
    $has_ca_methods = false;
    $free_shipping_threshold = 0;
    
    foreach ($available_methods as $method) {
        if ($method instanceof WC_Correo_Argentino_Shipping_Method) {
            $has_ca_methods = true;
            $threshold = $method->get_option('free_shipping_threshold');
            if (!empty($threshold) && is_numeric($threshold)) {
                $free_shipping_threshold = max($free_shipping_threshold, floatval($threshold));
            }
        }
    }
    
    if ($has_ca_methods && $free_shipping_threshold > 0) {
        $cart_subtotal = WC()->cart->get_subtotal();
        $remaining = $free_shipping_threshold - $cart_subtotal;
        
        if ($remaining > 0) {
            echo '<div class="woocommerce-info correoargentino-free-shipping-info checkout-form">';
            echo '<span class="dashicons dashicons-info"></span> ';
            printf(
                __('¡Agregá productos por %s más y obtené envío gratuito con Correo Argentino!', 'correoargentino'),
                wc_price($remaining)
            );
            echo '</div>';
        } else {
            echo '<div class="woocommerce-message correoargentino-free-shipping-success checkout-form">';
            echo '<span class="dashicons dashicons-yes-alt"></span> ';
            echo __('¡Tu pedido califica para envío gratuito con Correo Argentino!', 'correoargentino');
            echo '</div>';
        }
    }
}

/**
 * Mostrar el tracking y estado en "Mi Cuenta -> Ver Pedido"
 */
add_action('woocommerce_view_order', 'ca_display_tracking_in_customer_order', 10, 1);
function ca_display_tracking_in_customer_order($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) return;

    $tracking = $order->get_meta(CA_TRACKING_NUMBER);
    if (empty($tracking)) return;

    $orderServiceType = Utils::getOrderServiceType($order_id);
    $tracking_link = '';
    $tracking_text = esc_html($tracking);

    echo '<section class="woocommerce-customer-details" style="margin-top: 2em; margin-bottom: 2em; padding: 20px; border: 1px solid #e2e4e7; border-radius: 6px; background: #fafafa;">';
    echo '<h2 class="woocommerce-column__title" style="margin-top: 0;">' . esc_html__('Seguimiento del envío', 'correoargentino') . '</h2>';

    if ($orderServiceType === PAQ_AR) {
        $tracking_link = CA_TRACKING_URL . $tracking;
        echo '<p><strong>' . esc_html__('Número de seguimiento:', 'correoargentino') . '</strong> <a href="' . esc_url($tracking_link) . '" target="_blank">' . $tracking_text . '</a></p>';
        echo '<p>Podés consultar el estado de tu envío en la <a href="' . esc_url($tracking_link) . '" target="_blank">página oficial de Correo Argentino</a>.</p>';
    } else {
        // MiCorreo
        $transient_key = 'ca_tracking_' . md5($tracking);
        $tracking_data = get_transient($transient_key);
        
        if (false === $tracking_data) {
            try {
                $service = (new CorreoArgentinoServiceFactory())->get();
                if ($service && method_exists($service, 'getTracking')) {
                    $tracking_data = $service->getTracking($tracking);
                    if (!isset($tracking_data['error'])) {
                        set_transient($transient_key, $tracking_data, 3 * HOUR_IN_SECONDS);
                    }
                } else {
                    $tracking_data = ['error' => true];
                }
            } catch (Exception $e) {
                $tracking_data = ['error' => true];
            }
        }

        if (is_array($tracking_data) && !isset($tracking_data['error'])) {
            $shipment = isset($tracking_data[0]) ? $tracking_data[0] : $tracking_data;
            
            if (!empty($shipment['trackingNumber'])) {
                $tracking_link = 'https://www.correoargentino.com.ar/formularios/e-commerce?envio=' . $shipment['trackingNumber'];
                echo '<p><strong>' . esc_html__('Tracking Oficial:', 'correoargentino') . '</strong> <a href="' . esc_url($tracking_link) . '" target="_blank">' . esc_html($shipment['trackingNumber']) . '</a></p>';
            }

            if (!empty($shipment['events']) && is_array($shipment['events'])) {
                echo '<div style="margin-top: 15px; background: #fff; padding: 15px; border-radius: 4px; border: 1px solid #ddd;">';
                echo '<h3 style="margin-top: 0; font-size: 16px;">Historial de movimientos</h3>';
                echo '<ul style="margin: 0; padding-left: 20px;">';
                foreach ($shipment['events'] as $event) {
                    $date = isset($event['date']) ? esc_html($event['date']) : '';
                    $eventName = isset($event['event']) ? esc_html($event['event']) : '';
                    $branch = isset($event['branch']) ? esc_html($event['branch']) : '';
                    echo '<li style="margin-bottom: 8px;"><strong>' . $date . '</strong> - ' . $eventName . ' (' . $branch . ')</li>';
                }
                echo '</ul>';
                echo '</div>';
            } else {
                echo '<p>Aún no hay movimientos registrados en Correo Argentino. Por favor, revisá más tarde.</p>';
            }
        } else {
            echo '<p><strong>Referencia:</strong> ' . $tracking_text . '</p>';
        }
    }
    
    echo '</section>';
}

/**
 * Mostrar el tracking en los emails de WooCommerce
 */
add_action('woocommerce_email_order_meta', 'ca_display_tracking_in_emails', 10, 3);
function ca_display_tracking_in_emails($order, $sent_to_admin, $plain_text) {
    if ($sent_to_admin) return; // Solo para el cliente
    
    $tracking = $order->get_meta(CA_TRACKING_NUMBER);
    if (empty($tracking)) return;

    $orderServiceType = Utils::getOrderServiceType($order->get_id());
    
    if ($plain_text) {
        echo "\n" . __('--- Seguimiento del envío ---', 'correoargentino') . "\n";
        if ($orderServiceType === PAQ_AR) {
            echo __('Tu número de tracking es: ', 'correoargentino') . $tracking . "\n";
            echo __('Seguilo aquí: ', 'correoargentino') . CA_TRACKING_URL . $tracking . "\n";
        } else {
            echo __('Podés consultar el estado de tu envío ingresando a tu cuenta en la tienda.', 'correoargentino') . "\n";
        }
    } else {
        echo '<div style="margin-bottom: 40px;">';
        echo '<h2 style="color: #96588a; display: block; font-family: &quot;Helvetica Neue&quot;, Helvetica, Roboto, Arial, sans-serif; font-size: 18px; font-weight: bold; line-height: 130%; margin: 0 0 18px; text-align: left;">' . esc_html__('Seguimiento de tu envío', 'correoargentino') . '</h2>';
        
        if ($orderServiceType === PAQ_AR) {
            echo '<p>' . esc_html__('Tu paquete fue despachado por Correo Argentino.', 'correoargentino') . '</p>';
            echo '<p><strong>' . esc_html__('Número de Tracking:', 'correoargentino') . '</strong> <a href="' . esc_url(CA_TRACKING_URL . $tracking) . '">' . esc_html($tracking) . '</a></p>';
        } else {
            // MiCorreo
            echo '<p>' . esc_html__('Tu paquete está en preparación o ya fue despachado por Correo Argentino.', 'correoargentino') . '</p>';
            echo '<p>' . esc_html__('Podés conocer el estado actualizado y el código de seguimiento ingresando al detalle de tu pedido en nuestra tienda.', 'correoargentino') . '</p>';
            echo '<p><a href="' . esc_url($order->get_view_order_url()) . '">' . esc_html__('Ver estado del envío', 'correoargentino') . '</a></p>';
        }
        echo '</div>';
    }
}



