<?php

/**
 * Plugin Name: Correo Argentino oficial WooCommerce (Mejorado)
 * Plugin URI: https://www.correoargentino.com.ar/integraciones/woocommerce
 * Description: Plugin mejorado de Correo Argentino. Incluye cotizador de envíos en productos, tracking en frontend para clientes, separación de campos (Piso/Depto) y compatibilidad total con Checkout Blocks.
 * Author: Aristides
 * Author URI: https://www.correoargentino.com.ar/
 * Version: 3.0.5
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 9.4
 * Text Domain: correoargentino
 *
 * Changelog 3.0.5:
 *   - Mejoras en Checkout: separación de campos (Calle, Altura, Piso, Depto).
 *   - Corrección del selector de sucursales (Select2) y limpieza de bugs en campos de estado.
 *   - Nuevo Shortcode Cotizador de envíos en productos.
 *   - Integración de API de Tracking en tiempo real para clientes y administradores.
 *   - Actualización de límites de peso y dimensiones para MiCorreo.
 *
 * Woo:
 */

if (!defined('WPINC')) {
    die('security by preventing any direct access to your plugin file');
}

if (!defined('CA_PLUGIN_VERSION')) {
    define('CA_PLUGIN_VERSION', '3.0.4');
}

/**
 * Verifica si WooCommerce está activo (contemplando multisitio).
 *
 * @return bool
 */
function ca_is_woocommerce_active()
{
    $active = (array) apply_filters('active_plugins', get_option('active_plugins', array()));
    if (in_array('woocommerce/woocommerce.php', $active, true)) {
        return true;
    }
    if (is_multisite()) {
        $network = (array) get_site_option('active_sitewide_plugins', array());
        if (isset($network['woocommerce/woocommerce.php'])) {
            return true;
        }
    }
    return false;
}

// Declarar compatibilidad con HPOS (custom order tables) y Cart/Checkout Blocks.
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

// Guarda de PHP: avisar en el admin en vez de tumbar el sitio con un fatal.
if (version_compare(PHP_VERSION, '7.4', '<')) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p>'
            . esc_html__('Correo Argentino requiere PHP 7.4 o superior.', 'correoargentino')
            . '</p></div>';
    });
    return;
}

// Guarda de WooCommerce: si no está activo, avisar y NO cargar el resto (sin die()).
if (!ca_is_woocommerce_active()) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p>'
            . esc_html__('Correo Argentino requiere que WooCommerce esté instalado y activo.', 'correoargentino')
            . '</p></div>';
    });
    return;
}

require_once plugin_dir_path(__FILE__) . 'loader.php';


register_activation_hook(__FILE__, function () {
    $settingsInitialValues = [
        'customer_id' => null,
        'first_name' => null,
        'last_name' => null,
        'business_name' => null,
        'email' => null,
        'password' => null,
        'state' => null,
        'state_code' => null,
        'city_name' => null,
        'department' => null,
        'floor' => null,
        'street_name' => null,
        'street_number' => null,
        'zip_code' => null,
        'cellphone' => null,
        'phone' => null,
        'observation' => null,
        'free_shipping_threshold' => null,
    ];

    $credentialsInitialValues = [
        "sandbox" => 0,
        "api_key" => null,
        "agreement" => null,
        "auth_hash" => base64_encode(CA_USERNAME_MI_CORREO . ':' . CA_PASSWORD_MI_CORREO),
        "access_token" => null,
        "expire" => null
    ];

    //Add customer with a proper role to see the rates on the fly
    $role = get_role('customer'); // Use 'customer' as the role for customers.

    if ($role) {
        $role->add_cap('manage_' . CA_PLUGIN_ID);
    }

    add_option(CA_SETTINGS, serialize($settingsInitialValues));
    add_option(CA_CREDENTIALS, serialize($credentialsInitialValues));
    add_option(CA_SERVICE_TYPE, null);
    add_option(CA_USE_RATES, null);
    add_option(CA_IS_CONNECTED, 0);
    add_option(CA_BUSINESS_DETAILS_FILLED, 0);
    update_option(WC_SHIPPING_DEBUG_MODE, 'yes');
    update_option(WC_SHIPPING_TO_DESTINATION, 'shipping');
});

register_activation_hook(__FILE__, 'override_woocommerce_pages_activation');

function override_woocommerce_pages_activation()
{
    if (class_exists('WooCommerce')) {
        $pages = array(
            'cart' => '<!-- wp:shortcode -->[woocommerce_cart]<!-- /wp:shortcode -->',
            'checkout' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
        );

        foreach ($pages as $page_slug => $default_content) {
            $page_id = wc_get_page_id($page_slug);

            if ($page_id > 0) {
                $page_data = array(
                    'ID' => $page_id,
                    'post_content' => $default_content,
                );

                wp_update_post($page_data);
            }
        }
    }
}


register_uninstall_hook(__FILE__, 'override_woocommerce_pages_deactivation');

function override_woocommerce_pages_deactivation()
{
    if (class_exists('WooCommerce')) {
        $pages = array(
            'cart' => '[woocommerce_cart]',
            'checkout' => '[woocommerce_checkout]',
        );

        foreach ($pages as $page_slug => $default_content) {
            $page_id = wc_get_page_id($page_slug);

            if ($page_id > 0 && get_post_meta($page_id, '_override_created', true) === 'yes') {
                $page_data = array(
                    'ID' => $page_id,
                    'post_content' => $default_content,
                );

                wp_update_post($page_data);
            }
        }
    }
}


// This deletes all the initial plugin settings
register_deactivation_hook(__FILE__, function () {
    // Remove custom capability on plugin deactivation.
    $role = get_role('customer');
    $role->remove_cap('manage_' . CA_PLUGIN_ID);

    delete_option(CA_SETTINGS);
    delete_option(CA_CREDENTIALS);
    delete_option(CA_SERVICE_TYPE);
    delete_option(CA_USE_RATES);
    delete_option(CA_IS_CONNECTED);
    delete_option(CA_BUSINESS_DETAILS_FILLED);
});


function Correo_Argentino_Shipping_Method()
{
    require_once plugin_dir_path(__FILE__) . '/Classes/correoargentino-shipping-method.php';
}

function correoargentino_validate_order($posted)
{
    $packages = WC()->shipping->get_packages();
    $chosen_methods = WC()->session->get('chosen_shipping_methods');

    if (is_array($chosen_methods) && in_array('correoargentino', $chosen_methods)) {
        foreach ($packages as $i => $package) {
            if ($chosen_methods[$i] != "correoargentino") {
                continue;
            }
            $Correo_Argentino_Shipping_Method = new WC_Correo_Argentino_Shipping_Method();
            $weightLimit = (int)$Correo_Argentino_Shipping_Method->settings['weight'];
            $weight = 0;
            foreach ($package['contents'] as $values) {
                $item = $values['data'];
                $weight = $weight + (float) $item->get_weight() * (int) $values['quantity'];
            }
            $weight = wc_get_weight($weight, 'kg');
            if ($weight > $weightLimit) {
                $message = sprintf(__('OOPS, %d kg increase the maximum weight of %d kg for %s', 'correoargentino'), $weight, $weightLimit, $Correo_Argentino_Shipping_Method->title);
                $messageType = "error";
                if (!wc_has_notice($message, $messageType)) {
                    wc_add_notice($message, $messageType);
                }
            }
        }
    }
}


function add_select2_scripts()
{
    if (is_cart() || is_checkout()) {
        // Usar el selectWoo / select2 que YA incluye WooCommerce. La copia local del
        // plugin (js/select2-4.1.0-rc.0/) no existe y devolvía 404, rompiendo el
        // selector de sucursal. selectWoo provee el método .select2() que usa el JS.
        if (wp_script_is('selectWoo', 'registered') || wp_script_is('selectWoo', 'enqueued')) {
            wp_enqueue_script('selectWoo');
        } elseif (wp_script_is('select2', 'registered')) {
            wp_enqueue_script('select2');
        }
        if (wp_style_is('select2', 'registered')) {
            wp_enqueue_style('select2');
        }
        wp_enqueue_style('select2-override-css', plugin_dir_url(__FILE__) . 'css/select2-override.css', array(), '4.1.0-rc.0',);
    }
}


function enqueue_admin_scripts()
{
    if (is_admin()) {
        wp_enqueue_style('validate-css', plugin_dir_url(__FILE__) . 'css/validate.css', array(), time());
        wp_enqueue_script('validate', 'https://cdnjs.cloudflare.com/ajax/libs/jquery-validate/1.19.3/jquery.validate.min.js', ['jquery'], '4.1.0-rc.0', true);
        wp_enqueue_script('validate-methods', 'https://cdnjs.cloudflare.com/ajax/libs/jquery-validate/1.19.3/additional-methods.min.js', 'jquery', '4.1.0-rc.0', true);
        wp_enqueue_script('masked-input', plugin_dir_url(__FILE__) . 'js/jquery.mask.min.js', ['jquery'], '4.1.0-rc.0', true);
        wp_enqueue_script('validate-config-form', plugin_dir_url(__FILE__) . 'js/validate-config-form.js', ['jquery'], time(), true);
        wp_enqueue_script('state-select2', plugin_dir_url(__FILE__) . 'js/select2-init.js', ['jquery'], time(), true);
        wp_enqueue_script('service-selector', plugin_dir_url(__FILE__) . 'js/service-selector.js', ['jquery'], time(), true);
        wp_enqueue_style('woocommerce-correoargentino-css', plugin_dir_url(__FILE__) . 'css/woocommerce-correoargentino.css', array(), time());
    }
}

function get_edit_address_url()
{
    $user_id = get_current_user_id();

    if ($user_id) {
        $endpoint = 'edit-address/shipping/';
        return wc_get_account_endpoint_url($endpoint);
    }

    return false;
}

/**
 * This method sets the branch ID through
 */
function choose_branch_handler()
{
    if (is_cart() || is_checkout()) {
        $addressUrl = get_edit_address_url();
?>
        <script type="text/javascript">
            jQuery(function($) {

                /**
                 * Set Shipping message
                 */
                function branchSelected(branch) {
                    const {
                        id,
                        zip_code,
                        name,
                        street_name,
                        street_number,
                        city,
                        state
                    } = branch
                    $('#woocommerce_correoargentino_branch_zip_code_hidden').val(zip_code);
                    let shipping_address_message = 'Cargando sucursal...'
                    if (name) {
                        shipping_address_message = `Enviar a sucursal <strong>${name}, ${street_name} ${street_number}, ${city}, ${state} (${id}), ${zip_code}</strong>.`;
                    }
                    if (id !== 'NONE') {
                        $('.woocommerce-shipping-destination').empty().html(shipping_address_message).show();
                        $('#correo_argentino_review_order_section_address').empty().html(shipping_address_message).show();
                    } else {
                        $('.woocommerce-shipping-destination').empty().show();
                        $('#correo_argentino_review_order_section_address').empty().show();
                    }
                }

                const path = "<?php echo esc_url(admin_url('admin-ajax.php')); ?>";
                const caBranchNonce = "<?php echo esc_js(wp_create_nonce('ca_branch_nonce')); ?>";
                const province_select = '.correoargentino_province_select';
                const agency_select = '.correoargentino_branch_select';
                const edit_address_path = "<?php echo esc_url($addressUrl); ?>";

                function loadProvincesSelect2() {
                    $(province_select).select2().off('select2:select').on('select2:select', function(e) {
                        const province_code = $(province_select).val();

                        if (!province_code || province_code === "NONE") {
                            throw new Error('None province selected');
                        }

                        $(agency_select).attr("disabled", true);
                        jQuery.ajax({
                            type: "post",
                            dataType: "json",
                            url: path,
                            data: {
                                action: "update_province_handler",
                                province_code,
                                nonce: caBranchNonce,
                            },
                            success: function(response) {
                                $(agency_select).empty();
                                let selectedAgency = null
                                if (response) {
                                    response.province_list.forEach((data) => {
                                        let newOption = new Option(data.text, data.id, false, false);
                                        newOption.dataset.branchName = data.agency_name;
                                        newOption.dataset.branchZipCode = data.agency_zip_code;
                                        newOption.dataset.branchCity = data.agency_city;
                                        newOption.dataset.branchState = data.agency_state;
                                        newOption.dataset.branchStreetName = data.agency_street_name;
                                        newOption.dataset.branchStreetNumber = data.agency_street_number;
                                        newOption.dataset.branchChosenProductType = data.agency_chosen_product_type;
                                        const selected = data.id === response.branch_id
                                        newOption.selected = selected
                                        if (selected) {
                                            selectedAgency = data
                                        }
                                        $(agency_select).append(newOption).trigger('change');
                                    });
                                    if (selectedAgency) {
                                        branchSelected({
                                            id: selectedAgency.id,
                                            zip_code: selectedAgency.agency_zip_code,
                                            name: selectedAgency.agency_name,
                                            street_name: selectedAgency.agency_street_name,
                                            street_number: selectedAgency.agency_street_number,
                                            city: selectedAgency.agency_city,
                                            state: selectedAgency.agency_state
                                        })
                                    } else {
                                        branchSelected({
                                            id: 'NONE'
                                        })
                                    }
                                }
                                $(agency_select).attr("disabled", false);
                            },
                            error: function(error) {
                                console.error(error);
                            }
                        });

                    });

                    if ($(province_select).val() !== 'NONE') {
                        $(province_select).trigger('select2:select');
                    }
                }

                function loadAgencySelect2() {
                    $(agency_select).select2().off('select2:select').on('select2:select', function(e) {
                        const id = $(agency_select).val();
                        const name = getBranchName();
                        const zip_code = getBranchZipCode();
                        const city = getBranchCity();
                        const state = getBranchState();
                        const street_name = getBranchStreetName();
                        const street_number = getBranchStreetNumber();
                        const chosen_product_type = getChosenProductType();

                        try {
                            validateArguments({
                                id,
                                name,
                                zip_code,
                                city,
                                state,
                                street_name,
                                street_number
                            });
                        } catch (error) {
                            console.log(error.message);
                        }

                        // Los datos de la sucursal se guardan en la sesión via AJAX
                        // (update_branch_handler). NO escribimos en los campos de shipping
                        // porque eso dispara update_checkout y rompe el select de Provincia.

                        // Loading for setting shipping address
                        $('.woocommerce-shipping-destination').html('Cargando...');
                        jQuery.ajax({
                            type: "post",
                            dataType: "json",
                            url: path,
                            data: {
                                action: "update_branch_handler",
                                nonce: caBranchNonce,
                                branch_id: id,
                                branch_name: name,
                                branch_city: city,
                                branch_state: state,
                                branch_zip_code: zip_code,
                                branch_street_name: street_name,
                                branch_street_number: street_number,
                                branch_chosen_product_type: chosen_product_type
                            },
                            success: function(response) {
                                branchSelected({
                                    id: id,
                                    zip_code: zip_code,
                                    name: name,
                                    street_name: street_name,
                                    street_number: street_number,
                                    city: city,
                                    state: state
                                })
                                <?php if (is_cart()) { ?>
                                    $('.shipping_method:checked').change();
                                <?php } else { ?>
                                    $(document.body).trigger('update_checkout')
                                <?php } ?>
                            },
                            error: function(error) {
                                console.error(error);
                                $('.woocommerce-shipping-destination').empty();
                            }
                        });
                    });

                    function getBranchName() {
                        return $(agency_select + ' option:selected').data('branch-name');
                    }

                    function getBranchStreetName() {
                        return $(agency_select + ' option:selected').data('branch-street-name');
                    }

                    function getBranchStreetNumber() {
                        return $(agency_select + ' option:selected').data('branch-street-number');
                    }

                    function getBranchCity() {
                        return $(agency_select + ' option:selected').data('branch-city');
                    }

                    function getBranchState() {
                        return $(agency_select + ' option:selected').data('branch-state');
                    }

                    function getBranchZipCode() {
                        return $(agency_select + ' option:selected').data('branch-zip-code');
                    }

                    function getChosenProductType() {
                        return $(agency_select + ' option:selected').data('branch-chosen-product-type');
                    }

                    function validateArguments({
                        id,
                        name,
                        zip_code,
                        city,
                        state,
                        street_name,
                        street_number
                    }) {
                        const requiredArguments = ['id', 'name', 'zip_code', 'city', 'state', 'street_name', 'street_number'];
                        const missingArguments = [];
                        const argValues = { id, name, zip_code, city, state, street_name, street_number };

                        requiredArguments.forEach(arg => {
                            if (!argValues[arg]) {
                                missingArguments.push(arg);
                            }
                        });

                        if (missingArguments.length > 0) {
                            const errorMessage = 'Error on arguments. Missing: ' + missingArguments.join(', ');
                            throw new Error(errorMessage);
                        }
                    }
                }

                loadProvincesSelect2();
                loadAgencySelect2();

                // Destruir select2 antes de que WooCommerce reemplace el DOM para evitar orphaned containers
                $(document.body).on('update_checkout', function() {
                    $('.correoargentino_province_select, .correoargentino_branch_select').each(function() {
                        if ($(this).hasClass('select2-hidden-accessible')) {
                            $(this).select2('destroy');
                        }
                    });
                });

                $(document.body).on('updated_cart_totals updated_checkout', function() {
                    loadProvincesSelect2();
                    loadAgencySelect2();
                });

            });
        </script>
<?php
    }
}


// ─────────────────────────────────────────────────────────────────────────────
// REST API callbacks (Checkout de Bloques)
// Equivalentes a los handlers de admin-ajax pero accesibles desde /wp-json/
// sin restricciones a nivel servidor (Nginx/Hostinger).
// ─────────────────────────────────────────────────────────────────────────────

/**
 * GET /wp-json/correoargentino/v1/branches?province_code=B
 *
 * Guarda la provincia en sesión y devuelve la lista de sucursales.
 *
 * @param WP_REST_Request $request
 * @return WP_REST_Response
 */
function ca_rest_get_branches(WP_REST_Request $request)
{
    // La REST API de WP no inicializa la sesión de WooCommerce automáticamente.
    // La necesitamos para guardar CA_CHOSEN_PROVINCE_CODE y leer CA_CHOSEN_BRANCH.
    if (!WC()->session) {
        return new WP_REST_Response(['data' => 'fail', 'province_list' => [], 'branch_id' => null], 200);
    }
    if (!WC()->session->has_session()) {
        WC()->session->set_customer_session_cookie(true);
    }

    $province_code = $request->get_param('province_code');

    if ($province_code !== WC()->session->get(CA_CHOSEN_PROVINCE_CODE)) {
        Utils::unset_wc_chosen_branch_values();
    }
    WC()->session->set(CA_CHOSEN_PROVINCE_CODE, $province_code);

    $province_list = CorreoArgentinoBranch::listBranches();

    return new WP_REST_Response([
        'data'          => count($province_list) > 0 ? 'ok' : 'fail',
        'province_code' => $province_code,
        'province_list' => $province_list,
        'branch_id'     => WC()->session->get(CA_CHOSEN_BRANCH),
    ], 200);
}

/**
 * POST /wp-json/correoargentino/v1/branch
 *
 * Guarda la sucursal elegida en la sesión de WooCommerce.
 *
 * @param WP_REST_Request $request
 * @return WP_REST_Response
 */
function ca_rest_save_branch(WP_REST_Request $request)
{
    if (!WC()->session) {
        return new WP_REST_Response(['data' => 'fail'], 200);
    }
    if (!WC()->session->has_session()) {
        WC()->session->set_customer_session_cookie(true);
    }

    $branch_id           = $request->get_param('branch_id')           ?? null;
    $branch_name         = $request->get_param('branch_name')         ?? null;
    $branch_zip_code     = $request->get_param('branch_zip_code')     ?? null;
    $branch_city         = $request->get_param('branch_city')         ?? null;
    $branch_state        = $request->get_param('branch_state')        ?? null;
    $branch_street_name  = $request->get_param('branch_street_name')  ?? null;
    $branch_street_number = $request->get_param('branch_street_number') ?? null;
    $chosen_product_type = $request->get_param('branch_chosen_product_type') ?? null;
    $current_service_type = Utils::getCurrentServiceType();

    WC()->session->set(CA_CHOSEN_BRANCH, $branch_id);
    WC()->session->set(CA_CHOSEN_BRANCH_NAME, $branch_name);
    WC()->session->set(CA_CHOSEN_BRANCH_STREET_NAME, $branch_street_name);
    WC()->session->set(CA_CHOSEN_BRANCH_STREET_NUMBER, $branch_street_number);
    WC()->session->set(CA_CHOSEN_BRANCH_CITY, $branch_city);
    WC()->session->set(CA_CHOSEN_BRANCH_STATE, $branch_state);
    WC()->session->set(CA_CHOSEN_BRANCH_ZIP_CODE, $branch_zip_code);
    WC()->session->set(CA_CHOSEN_SERVICE_TYPE, $current_service_type);
    WC()->session->set(CA_CHOSEN_PRODUCT_TYPE, $chosen_product_type);

    $totals = WC()->cart ? WC()->cart->get_totals() : [];

    return new WP_REST_Response([
        'data'                       => 'ok',
        'branch_id'                  => $branch_id,
        'branch_name'                => $branch_name,
        'branch_city'                => $branch_city,
        'branch_state'               => $branch_state,
        'branch_zip_code'            => $branch_zip_code,
        'branch_street_name'         => $branch_street_name,
        'branch_street_number'       => $branch_street_number,
        'branch_chosen_product_type' => $chosen_product_type,
        'current_service_type'       => $current_service_type,
        'shipping_total'             => isset($totals['shipping_total']) ? wc_price($totals['shipping_total']) : '',
        'cart_total'                 => isset($totals['total']) ? wc_price($totals['total']) : '',
    ], 200);
}

// ─────────────────────────────────────────────────────────────────────────────

/**
 *
 */
function update_branch_handler()
{
    check_ajax_referer('ca_branch_nonce', 'nonce');

    $branch_id = null;
    $branch_name = null;
    $branch_street_name = null;
    $branch_street_number = null;
    $branch_zip_code = null;
    $branch_city = null;
    $branch_state = null;
    $current_service_type = null;
    $chosen_product_type = null;

    if (isset($_POST['branch_id']) && isset($_POST["branch_name"]) && isset($_POST["branch_zip_code"])) {
        $branch_id = sanitize_text_field($_POST['branch_id']);
        $branch_name = sanitize_text_field($_POST['branch_name']);
        $branch_zip_code = sanitize_text_field($_POST['branch_zip_code']);
        $branch_city = sanitize_text_field($_POST['branch_city']);
        $branch_state = sanitize_text_field($_POST['branch_state']);
        $branch_street_name = sanitize_text_field($_POST['branch_street_name']);
        $branch_street_number = sanitize_text_field($_POST['branch_street_number']);
        $chosen_product_type = sanitize_text_field($_POST['branch_chosen_product_type']);
        $current_service_type = Utils::getCurrentServiceType();
    }

    WC()->session->set(CA_CHOSEN_BRANCH, $branch_id);
    WC()->session->set(CA_CHOSEN_BRANCH_NAME, $branch_name);
    WC()->session->set(CA_CHOSEN_BRANCH_STREET_NAME, $branch_street_name);
    WC()->session->set(CA_CHOSEN_BRANCH_STREET_NUMBER, $branch_street_number);
    WC()->session->set(CA_CHOSEN_BRANCH_CITY, $branch_city);
    WC()->session->set(CA_CHOSEN_BRANCH_STATE, $branch_state);
    WC()->session->set(CA_CHOSEN_BRANCH_ZIP_CODE, $branch_zip_code);
    WC()->session->set(CA_CHOSEN_SERVICE_TYPE, $current_service_type);
    WC()->session->set(CA_CHOSEN_PRODUCT_TYPE, $chosen_product_type);

    $totals = WC()->cart->get_totals();
    wp_send_json([
        'data' => 'ok',
        'branch_id' => $branch_id,
        "branch_name" => $branch_name,
        "branch_city" => $branch_city,
        "branch_state" => $branch_state,
        "branch_zip_code" => $branch_zip_code,
        "branch_street_name" => $branch_street_name,
        "branch_street_number" => $branch_street_number,
        "branch_chosen_product_type" => $chosen_product_type,
        "current_service_type" => $current_service_type,
        "shipping_total" => wc_price($totals["shipping_total"]),
        "fee_total" => wc_price($totals["fee_total"]),
        "cart_total" => wc_price($totals["total"]),
        "totals" => $totals
    ]);
    wp_die();
}

function update_province_handler()
{
    check_ajax_referer('ca_branch_nonce', 'nonce');

    $province_code = null;
    $province_list = [];
    if (isset($_POST['province_code'])) {
        $province_code = sanitize_text_field($_POST['province_code']);
        if ($province_code != WC()->session->get(CA_CHOSEN_PROVINCE_CODE)) {
            // State chenged
            Utils::unset_wc_chosen_branch_values();
        }
        WC()->session->set(CA_CHOSEN_PROVINCE_CODE, $province_code);
        $province_list = CorreoArgentinoBranch::listBranches();
    }
    $response = count($province_list) > 0 ? [
        'data' => 'ok',
        'province_code' => $province_code,
        'province_list' => $province_list,
        'branch_id' => WC()->session->get(CA_CHOSEN_BRANCH)
    ] : [
        'data' => 'fail',
        'province_code' => $province_code,
        'province_list' => $province_list,
        'branch_id' => WC()->session->get(CA_CHOSEN_BRANCH)
    ];
    wp_send_json($response);
    wp_die();
}

function process_orders_handler()
{
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error('Sin permiso', 403);
        wp_die();
    }

    check_ajax_referer('ca_process_order_nonce', 'nonce');

    $orderId = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
    if (!$orderId) {
        wp_send_json_error('ID de pedido inválido', 400);
        wp_die();
    }

    CorreoArgentinoLogger::info("[MANUAL] Importación de pedido iniciada desde el panel de administración", ['order_id' => $orderId]);

    $service = (new CorreoArgentinoServiceFactory())->get();
    $response = $service->registerOrder($orderId);

    $data = [
        'status' => 'ok',
        'message' => 'Successful operation',
        'reference' => $response['reference'],
        'order_id' => $orderId,
        'api_error_message' => $response['api_error_message']
    ];

    if (isset($response) && $response["error"] === true) {
        $error = json_decode($response["error_body"]);
        $errorMessage = $error->message;

        $data = [
            'status' => 'fail',
            'message' => $errorMessage,
            'reference' => null,
            'order_id' => $orderId,
            'api_error_message' => $response['api_error_message']
        ];

        CorreoArgentinoLogger::error("[MANUAL] Importación fallida", [
            'order_id'      => $orderId,
            'error_message' => $errorMessage,
        ]);
    } else {
        CorreoArgentinoLogger::info("[MANUAL] Importación exitosa", [
            'order_id'  => $orderId,
            'reference' => $response['reference'],
        ]);
    }

    wp_send_json(array(
        'data' => $data,
    ), $data['status'] === 'ok' ? 201 : 400);
    wp_die();
}

/**
 * @param $order_id
 */
function new_order_handler($order_id)
{
    $order = new WC_Order($order_id);
    $current_branch = WC()->session->get(CA_CHOSEN_BRANCH);
    $current_branch_name = WC()->session->get(CA_CHOSEN_BRANCH_NAME);
    $current_branch_zip_code = WC()->session->get(CA_CHOSEN_BRANCH_ZIP_CODE);
    $current_service_type = WC()->session->get(CA_CHOSEN_SERVICE_TYPE);
    $chosen_product_type = WC()->session->get(CA_CHOSEN_PRODUCT_TYPE);
    $order->update_meta_data(CA_CHOSEN_BRANCH, $current_branch);
    $order->update_meta_data(CA_CHOSEN_BRANCH_NAME, $current_branch_name);
    $order->update_meta_data(CA_CHOSEN_BRANCH_ZIP_CODE, $current_branch_zip_code);
    $order->update_meta_data(CA_CHOSEN_SERVICE_TYPE, $current_service_type);
    $order->update_meta_data(CA_CHOSEN_PRODUCT_TYPE, $chosen_product_type);
    $order->save();
    Utils::unset_wc_chosen_branch_values();
}

/**
 * @param $order_id
 * @return bool | void
 * @throws Exception
 */

/**
 * Estado(s) en los que se importa automáticamente el pedido a Correo Argentino.
 * Valores: 'completed', 'processing' o 'both'. Default 'both'.
 * Sobreescribible con el filtro 'correoargentino_import_trigger'.
 *
 * @return string
 */
function ca_get_import_trigger()
{
    $value = get_option(CA_IMPORT_TRIGGER, 'both');
    if (!in_array($value, ['completed', 'processing', 'both'], true)) {
        $value = 'both';
    }
    return apply_filters('correoargentino_import_trigger', $value);
}

/**
 * Importa un pedido a Correo Argentino de forma idempotente.
 * No reimporta si el pedido ya tiene número de seguimiento.
 *
 * @param int    $order_id
 * @param string $context  Etiqueta para los logs (p. ej. 'completed' o 'processing').
 * @return bool
 */
function ca_import_order($order_id, $context = '')
{
    CorreoArgentinoLogger::info("[AUTO] Evaluando importación automática", [
        'order_id' => $order_id,
        'contexto' => $context,
    ]);

    $order = wc_get_order($order_id);
    if (!$order) {
        return false;
    }

    // Idempotencia: si ya fue importado (tiene tracking/referencia), no repetir.
    if (!empty($order->get_meta(CA_TRACKING_NUMBER))) {
        CorreoArgentinoLogger::info("[AUTO] Pedido ya importado, se omite", ['order_id' => $order_id]);
        return true;
    }

    if (!Utils::shouldProcessOrder($order_id)) {
        CorreoArgentinoLogger::info("[AUTO] Pedido omitido (servicio no coincide)", ['order_id' => $order_id]);
        return false;
    }

    CorreoArgentinoLogger::info("[AUTO] Iniciando importación automática", ['order_id' => $order_id]);

    $service = (new CorreoArgentinoServiceFactory())->get();
    $response = $service->registerOrder($order_id);

    if (is_array($response) && isset($response["error"]) && $response["error"] === true) {
        $error_body = json_decode($response["error_body"] ?? '');
        $ca_error = isset($error_body->message) ? $error_body->message : 'Error desconocido';

        CorreoArgentinoLogger::error("[AUTO] Importación automática fallida", [
            'order_id'      => $order_id,
            'error_message' => $ca_error,
        ]);

        if (class_exists('WC_Admin_Notices')) {
            WC_Admin_Notices::add_custom_notice('ca_error', "Error al preimponer la orden: " . $ca_error);
        }
        return false;
    }

    CorreoArgentinoLogger::info("[AUTO] Importación automática exitosa", ['order_id' => $order_id]);
    return true;
}

/**
 * Handler para el estado "Completado".
 * @param int $order_id
 * @return bool|void
 */
function on_payment_complete_handler($order_id)
{
    if (!in_array(ca_get_import_trigger(), ['completed', 'both'], true)) {
        return;
    }
    return ca_import_order($order_id, 'completed');
}

/**
 * Handler para el estado "Procesando".
 * @param int $order_id
 * @return bool|void
 */
function on_order_processing_handler($order_id)
{
    if (!in_array(ca_get_import_trigger(), ['processing', 'both'], true)) {
        return;
    }
    return ca_import_order($order_id, 'processing');
}

/**
 * @param $order_id
 * @return bool
 */
function on_order_cancelled_handler($order_id)
{
    if (Utils::getCurrentServiceType() === MI_CORREO) {
        return true;
    }
    $order = wc_get_order($order_id);
    $tracking = $order->get_meta(CA_TRACKING_NUMBER);
    if ($tracking) {
        $service = (new CorreoArgentinoServiceFactory())->get();
        $result = $service->cancel($tracking);
        if ($result) {
            return true;
        }
        return false;
    }
    return false;
}

/**
 * Enqueue scripts and styles
 */
function correoargentino_enqueue_scripts() {
    // Solo cargar en páginas relevantes
    if (is_cart() || is_checkout() || is_shop() || is_product()) {
        wp_enqueue_style('correoargentino-styles', plugin_dir_url(__FILE__) . 'css/woocommerce-correoargentino.css', array(), '3.0.3');
        
        wp_enqueue_script('correoargentino-free-shipping', plugin_dir_url(__FILE__) . 'js/free-shipping-messages.js', array('jquery'), '3.0.3', true);
        
        // Localizar script con variables AJAX
        wp_localize_script('correoargentino-free-shipping', 'wc_correoargentino_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wc_correoargentino_nonce')
        ));
    }
}
add_action('wp_enqueue_scripts', 'correoargentino_enqueue_scripts');

/**
 * Enqueue the Blocks branch selector script.
 *
 * This provides the province+branch selects for the WooCommerce Blocks checkout,
 * which does not fire the classic woocommerce_after_shipping_rate hook.
 */
function correoargentino_enqueue_blocks_branch_script() {
    if (!is_checkout() && !is_cart()) {
        return;
    }

    if (!Utils::isConnected()) {
        return;
    }

    // Build provinces list for JS
    $provinces_raw = Utils::getProvinces(); // ['code' => 'name', ...]
    $provinces_js  = [];
    foreach ($provinces_raw as $code => $name) {
        $provinces_js[] = ['code' => $code, 'name' => $name];
    }

    // Detect which active shipping rate IDs correspond to "sucursal" (branch) delivery.
    // We iterate over all zones and their methods looking for CA methods with metodo_envio === 'S'.
    $branch_rate_ids = [];
    $zones = WC_Shipping_Zones::get_zones();
    // Also add the "rest of world" zone (id 0)
    $zones[] = ['zone_id' => 0];

    foreach ($zones as $zone_data) {
        $zone    = new WC_Shipping_Zone($zone_data['zone_id']);
        $methods = $zone->get_shipping_methods(true); // true = enabled only

        foreach ($methods as $method) {
            if ($method->id !== CA_PLUGIN_ID) {
                continue;
            }
            $metodo_envio = $method->get_option('metodo_envio');
            if ($metodo_envio === 'S') {
                // Rate ID format used by WC Blocks: "correoargentino_shipping_method:X"
                $branch_rate_ids[] = CA_PLUGIN_ID . ':' . $method->instance_id;
                $branch_rate_ids[] = CA_PLUGIN_ID . '_' . $method->instance_id;
            }
        }
    }

    wp_enqueue_script(
        'ca-blocks-branch',
        plugin_dir_url(__FILE__) . 'js/ca-blocks-branch.js',
        [],           // no jQuery dependency — pure vanilla JS
        '3.0.7',
        true          // in footer
    );

    wp_localize_script('ca-blocks-branch', 'caBlocksBranch', [
        // REST API (Checkout Blocks): evita el 401 de Nginx en /wp-admin/admin-ajax.php
        'rest_url'       => esc_url_raw(rest_url('correoargentino/v1')),
        'rest_nonce'     => wp_create_nonce('wp_rest'),
        // admin-ajax (checkout clásico, se conserva)
        'ajax_url'       => admin_url('admin-ajax.php'),
        'nonce'          => wp_create_nonce('ca_branch_nonce'),
        'provinces'      => $provinces_js,
        'branch_rate_ids'=> $branch_rate_ids,
        'debug'          => defined('WP_DEBUG') && WP_DEBUG,
        'i18n'           => [
            'title'          => __('Seleccioná la sucursal de destino', 'correoargentino'),
            'selectProvince' => __('Seleccioná la provincia destino', 'correoargentino'),
            'selectBranch'   => __('Seleccioná la sucursal destino', 'correoargentino'),
            'branchSelected' => __('Sucursal seleccionada: %s', 'correoargentino'),
        ],
    ]);
}
add_action('wp_enqueue_scripts', 'correoargentino_enqueue_blocks_branch_script');

