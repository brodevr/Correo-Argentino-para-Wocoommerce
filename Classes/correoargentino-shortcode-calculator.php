<?php
/**
 * Correo Argentino – Cotizador de Envíos (Shortcode)
 *
 * Uso: [correoargentino_cotizador]
 *
 * Puede usarse en la página de producto (single_product) o en cualquier
 * página/post. Si se coloca dentro de un single product, toma automáticamente
 * el peso y dimensiones del producto actual. También acepta un atributo
 * product_id para especificar un producto manualmente:
 *
 *   [correoargentino_cotizador product_id="123"]
 *
 * @package CorreoArgentino
 */
defined('ABSPATH') || exit;

class CorreoArgentinoCalculator
{
    /**
     * Bootstrap: registra shortcode, estilos, scripts y endpoint AJAX.
     */
    public static function init()
    {
        add_shortcode('correoargentino_cotizador', [__CLASS__, 'render']);

        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueueAssets']);

        // AJAX (logueados y no logueados)
        add_action('wp_ajax_ca_quote_shipping', [__CLASS__, 'ajaxQuote']);
        add_action('wp_ajax_nopriv_ca_quote_shipping', [__CLASS__, 'ajaxQuote']);
    }

    /* ------------------------------------------------------------------ */
    /* Assets                                                              */
    /* ------------------------------------------------------------------ */

    public static function enqueueAssets()
    {
        // Solo cargar en páginas que contengan el shortcode o en single product
        if (!is_singular()) {
            return;
        }

        global $post;
        if ($post && (has_shortcode($post->post_content, 'correoargentino_cotizador') || is_product())) {
            wp_enqueue_style(
                'ca-calculator-css',
                plugin_dir_url(__DIR__) . 'css/ca-calculator.css',
                [],
                CA_PLUGIN_VERSION
            );

            wp_enqueue_script(
                'ca-calculator-js',
                plugin_dir_url(__DIR__) . 'js/ca-calculator.js',
                [],
                CA_PLUGIN_VERSION,
                true
            );

            wp_localize_script('ca-calculator-js', 'caCalculator', [
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce'    => wp_create_nonce('ca_quote_nonce'),
                'i18n'     => [
                    'placeholder'  => 'Ingresá tu código postal',
                    'button'       => 'Calcular envío',
                    'loading'      => 'Consultando tarifas…',
                    'noResults'    => 'No se encontraron tarifas para ese código postal.',
                    'errorGeneric' => 'Ocurrió un error al consultar las tarifas. Intentá de nuevo.',
                    'days'         => 'días hábiles',
                    'free'         => 'Gratis',
                    'toHome'       => 'A domicilio',
                    'toBranch'     => 'A sucursal',
                ],
            ]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Render del shortcode                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Renderiza el HTML del cotizador.
     *
     * @param array $atts Atributos del shortcode.
     * @return string HTML
     */
    public static function render($atts = [])
    {
        $atts = shortcode_atts([
            'product_id' => 0,
        ], $atts, 'correoargentino_cotizador');

        $product_id = absint($atts['product_id']);

        // Si no se especificó product_id, intentar obtener el del contexto actual.
        if (!$product_id) {
            global $product;
            if ($product && is_a($product, 'WC_Product')) {
                $product_id = $product->get_id();
            } else {
                global $post;
                if ($post && $post->post_type === 'product') {
                    $product_id = $post->ID;
                }
            }
        }

        if (!$product_id) {
            return '<!-- correoargentino_cotizador: no product_id -->';
        }

        ob_start();
        ?>
        <div class="ca-calculator" id="ca-calculator-<?php echo esc_attr($product_id); ?>" data-product-id="<?php echo esc_attr($product_id); ?>">
            <div class="ca-calculator__header">
                <span class="ca-calculator__icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="1" y="3" width="15" height="13"></rect>
                        <polygon points="16 8 20 8 23 11 23 16 16 16 16 8"></polygon>
                        <circle cx="5.5" cy="18.5" r="2.5"></circle>
                        <circle cx="18.5" cy="18.5" r="2.5"></circle>
                    </svg>
                </span>
                <span class="ca-calculator__title">Calculá el costo de envío</span>
            </div>
            <div class="ca-calculator__form">
                <input
                    type="text"
                    class="ca-calculator__input"
                    id="ca-calc-zipcode-<?php echo esc_attr($product_id); ?>"
                    maxlength="4"
                    inputmode="numeric"
                    pattern="[0-9]*"
                    placeholder="Código postal"
                    autocomplete="postal-code"
                />
                <button type="button" class="ca-calculator__btn" id="ca-calc-btn-<?php echo esc_attr($product_id); ?>">
                    Calcular
                </button>
            </div>
            <div class="ca-calculator__results" id="ca-calc-results-<?php echo esc_attr($product_id); ?>"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    /* ------------------------------------------------------------------ */
    /* AJAX Handler                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Endpoint AJAX para cotizar envío de un producto.
     */
    public static function ajaxQuote()
    {
        check_ajax_referer('ca_quote_nonce', 'nonce');

        $product_id  = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
        $postal_code = isset($_POST['postal_code']) ? sanitize_text_field($_POST['postal_code']) : '';
        $quantity    = isset($_POST['quantity']) ? max(1, absint($_POST['quantity'])) : 1;

        if (!$product_id || !$postal_code) {
            wp_send_json_error(['message' => 'Faltan datos requeridos.']);
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            wp_send_json_error(['message' => 'Producto no encontrado.']);
        }

        // Calcular dimensiones del producto
        $dimensions = self::getProductDimensions($product, $quantity);

        // Obtener CP de origen del comercio
        $settings = Utils::getSettings();
        $origin_zip = Utils::normalizeZipCode($settings['zip_code'] ?? '');

        if (empty($origin_zip)) {
            wp_send_json_error(['message' => 'El comercio no tiene configurado un CP de origen.']);
        }

        // Llamar a la API de Correo Argentino
        try {
            $service = (new CorreoArgentinoServiceFactory())->get();
        } catch (\Exception $e) {
            wp_send_json_error(['message' => 'Error al conectar con Correo Argentino.']);
        }

        $rates_home   = $service->getRates(Utils::normalizeZipCode($postal_code), 'D', $dimensions, $settings);
        $rates_branch = $service->getRates(Utils::normalizeZipCode($postal_code), 'S', $dimensions, $settings);

        $home_list   = (isset($rates_home['rates']) && is_array($rates_home['rates'])) ? $rates_home['rates'] : [];
        $branch_list = (isset($rates_branch['rates']) && is_array($rates_branch['rates'])) ? $rates_branch['rates'] : [];

        // Filtrar "Correo Argentino Hoy"
        $home_list = array_filter($home_list, function ($r) {
            return isset($r['productName']) && $r['productName'] !== 'Correo Argentino Hoy';
        });

        $results = [];

        foreach ($home_list as $rate) {
            $results[] = [
                'name'           => $rate['productName'] ?? '',
                'price'          => (float) ($rate['price'] ?? 0),
                'delivery_min'   => $rate['deliveryTimeMin'] ?? '',
                'delivery_max'   => $rate['deliveryTimeMax'] ?? '',
                'delivery_type'  => 'D',
            ];
        }

        foreach ($branch_list as $rate) {
            $results[] = [
                'name'           => $rate['productName'] ?? '',
                'price'          => (float) ($rate['price'] ?? 0),
                'delivery_min'   => $rate['deliveryTimeMin'] ?? '',
                'delivery_max'   => $rate['deliveryTimeMax'] ?? '',
                'delivery_type'  => 'S',
            ];
        }

        if (empty($results)) {
            wp_send_json_error(['message' => 'No se encontraron tarifas para ese código postal.']);
        }

        wp_send_json_success(['rates' => $results]);
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Calcula las dimensiones de un producto para la API de Correo Argentino.
     *
     * @param WC_Product $product
     * @param int $quantity
     * @return array [weight, height, width, length]
     */
    private static function getProductDimensions($product, $quantity = 1)
    {
        $w  = (float) $product->get_weight();
        $h  = (float) $product->get_height();
        $wi = (float) $product->get_width();
        $l  = (float) $product->get_length();

        $wg = $w > 0 ? wc_get_weight($w, 'g') : MIN_PRODUCT_WEIGHT;
        $hc = $h > 0 ? wc_get_dimension($h, 'cm') : MIN_PRODUCT_HEIGHT;
        $wc = $wi > 0 ? wc_get_dimension($wi, 'cm') : MIN_PRODUCT_WIDTH;
        $lc = $l > 0 ? wc_get_dimension($l, 'cm') : MIN_PRODUCT_LENGTH;

        return [
            'weight' => max($wg * $quantity, MIN_PRODUCT_WEIGHT),
            'height' => max(ceil($hc) * $quantity, MIN_PRODUCT_HEIGHT),
            'width'  => max(ceil($wc), MIN_PRODUCT_WIDTH),
            'length' => max(ceil($lc), MIN_PRODUCT_LENGTH),
        ];
    }
}
