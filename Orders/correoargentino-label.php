<?php

defined('ABSPATH') || exit;

/**
 * Impresión de etiqueta / comprobante de envío de Correo Argentino.
 *
 * - Paq.Ar: intenta obtener el rótulo PDF oficial desde la API.
 * - MiCorreo (o si no hay PDF): genera un comprobante imprimible en HTML
 *   (el navegador permite "Imprimir → Guardar como PDF"), sin dependencias.
 *
 * El acceso es seguro: requiere capability 'manage_woocommerce' + nonce.
 */
class CorreoArgentinoLabel
{
    /**
     * Registra la ruta REST (se mantiene por compatibilidad, ahora con permiso).
     *
     * @return void
     */
    public static function create($arg = null)
    {
        register_rest_route(
            'correoagentino',
            '/labels',
            array(
                'methods'  => 'POST',
                'callback' => [__CLASS__, 'content'],
                'permission_callback' => function () {
                    return current_user_can('manage_woocommerce');
                },
            )
        );
    }

    /**
     * Callback REST (no expone datos sensibles).
     *
     * @return WP_REST_Response
     */
    public static function content($request = null)
    {
        return new WP_REST_Response(['ok' => true], 200);
    }

    /**
     * URL segura (con nonce) para el botón "Imprimir etiqueta".
     *
     * @param int $order_id
     * @return string
     */
    public static function getPrintUrl($order_id)
    {
        $order_id = absint($order_id);
        return wp_nonce_url(
            admin_url('admin-post.php?action=ca_print_label&order_id=' . $order_id),
            'ca_print_label_' . $order_id
        );
    }

    /**
     * Handler de admin-post: imprime la etiqueta/comprobante del pedido.
     *
     * @return void
     */
    public static function printLabel()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('No tenés permisos para realizar esta acción.', 'correoargentino'));
        }

        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        check_admin_referer('ca_print_label_' . $order_id);

        $order = wc_get_order($order_id);
        if (!$order) {
            wp_die(esc_html__('Pedido inexistente.', 'correoargentino'));
        }

        $serviceType = Utils::getOrderServiceType($order_id);
        $tracking = $order->get_meta(CA_TRACKING_NUMBER);

        // Paq.Ar: intentar el rótulo PDF oficial.
        if ($serviceType === PAQ_AR && !empty($tracking)) {
            $service = (new CorreoArgentinoServiceFactory())->get();
            $label = $service->label($tracking);
            $pdf = self::extractPdf($label);
            if ($pdf !== null) {
                nocache_headers();
                header('Content-Type: application/pdf');
                header('Content-Disposition: inline; filename="etiqueta-' . $order_id . '.pdf"');
                echo $pdf; // binario PDF
                exit;
            }
        }

        // Fallback universal (MiCorreo o sin PDF): comprobante imprimible.
        self::renderHtmlLabel($order, $tracking);
        exit;
    }

    /**
     * Extrae un PDF binario desde la respuesta de la API (base64 en alguna clave).
     *
     * @param mixed $label
     * @return string|null
     */
    private static function extractPdf($label)
    {
        if (!is_array($label)) {
            return null;
        }
        foreach (['pdf', 'label', 'content', 'file', 'base64'] as $key) {
            if (!empty($label[$key]) && is_string($label[$key])) {
                $decoded = base64_decode($label[$key], true);
                if ($decoded !== false && strncmp($decoded, '%PDF', 4) === 0) {
                    return $decoded;
                }
            }
        }
        return null;
    }

    /**
     * Renderiza un comprobante de envío imprimible (HTML).
     *
     * @param WC_Order $order
     * @param string   $tracking
     * @return void
     */
    private static function renderHtmlLabel($order, $tracking)
    {
        $settings = Utils::getSettings();
        $shipping = $order->get_address('shipping');
        $billing  = $order->get_address('billing');

        $isBranch = !empty($order->get_meta(CA_CHOSEN_BRANCH));
        $branchName = $order->get_meta(CA_CHOSEN_BRANCH_NAME);
        $branchZip  = $order->get_meta(CA_CHOSEN_BRANCH_ZIP_CODE);

        $recipientName = trim(($shipping['first_name'] ?? '') . ' ' . ($shipping['last_name'] ?? ''));
        if ($recipientName === '') {
            $recipientName = trim(($billing['first_name'] ?? '') . ' ' . ($billing['last_name'] ?? ''));
        }

        $senderName = trim(($settings['first_name'] ?? '') . ' ' . ($settings['last_name'] ?? ''));
        if ($senderName === '') {
            $senderName = $settings['business_name'] ?? get_bloginfo('name');
        }

        $reference = !empty($tracking) ? $tracking : (string) $order->get_id();

        // Construir filas de productos.
        $itemsRows = '';
        foreach ($order->get_items() as $item) {
            $itemsRows .= '<tr><td>' . esc_html($item->get_name()) . '</td><td style="text-align:center;">'
                . esc_html($item->get_quantity()) . '</td></tr>';
        }

        $title = esc_html__('Comprobante de envío - Correo Argentino', 'correoargentino');

        // Salida HTML imprimible.
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">';
        echo '<title>' . $title . ' #' . esc_html($order->get_id()) . '</title>';
        echo '<style>
            * { box-sizing: border-box; }
            body { font-family: Arial, Helvetica, sans-serif; color:#111; margin:0; padding:24px; }
            .label { max-width: 700px; margin: 0 auto; border:2px solid #111; padding:20px; }
            .head { display:flex; justify-content:space-between; align-items:center; border-bottom:2px solid #111; padding-bottom:10px; margin-bottom:14px; }
            .head h1 { font-size:18px; margin:0; }
            .ref { font-size:22px; font-weight:bold; }
            .box { border:1px solid #555; padding:10px 12px; margin-bottom:12px; }
            .box h2 { font-size:12px; text-transform:uppercase; letter-spacing:1px; margin:0 0 6px; color:#555; }
            .box p { margin:2px 0; font-size:14px; }
            table { width:100%; border-collapse:collapse; margin-top:6px; }
            th, td { border:1px solid #999; padding:6px 8px; font-size:13px; }
            th { background:#f0f0f0; text-align:left; }
            .delivery { font-size:15px; font-weight:bold; margin:8px 0; }
            .noprint { margin: 18px auto; max-width:700px; text-align:center; }
            button { padding:10px 20px; font-size:15px; cursor:pointer; }
            @media print { .noprint { display:none; } body { padding:0; } .label { border:none; } }
        </style></head><body>';

        echo '<div class="noprint"><button onclick="window.print()">'
            . esc_html__('Imprimir / Guardar como PDF', 'correoargentino') . '</button></div>';

        echo '<div class="label">';
        echo '<div class="head"><h1>' . $title . '</h1>'
            . '<div><div style="font-size:11px;color:#555;text-transform:uppercase;">'
            . esc_html__('Referencia', 'correoargentino') . '</div>'
            . '<div class="ref">' . esc_html($reference) . '</div></div></div>';

        echo '<div class="delivery">'
            . ($isBranch
                ? esc_html__('Entrega: A SUCURSAL', 'correoargentino')
                : esc_html__('Entrega: A DOMICILIO', 'correoargentino'))
            . '</div>';

        // Remitente
        echo '<div class="box"><h2>' . esc_html__('Remitente', 'correoargentino') . '</h2>';
        echo '<p><strong>' . esc_html($senderName) . '</strong></p>';
        echo '<p>' . esc_html(trim(($settings['street_name'] ?? '') . ' ' . ($settings['street_number'] ?? ''))) . '</p>';
        echo '<p>' . esc_html(trim(($settings['city_name'] ?? '') . ' (' . ($settings['zip_code'] ?? '') . ')')) . '</p>';
        echo '<p>' . esc_html($settings['email'] ?? '') . ' · ' . esc_html($settings['phone'] ?? '') . '</p>';
        echo '</div>';

        // Destinatario
        echo '<div class="box"><h2>' . esc_html__('Destinatario', 'correoargentino') . '</h2>';
        echo '<p><strong>' . esc_html($recipientName) . '</strong></p>';
        if ($isBranch && !empty($branchName)) {
            echo '<p>' . esc_html__('Sucursal', 'correoargentino') . ': ' . esc_html($branchName) . '</p>';
            echo '<p>' . esc_html__('CP sucursal', 'correoargentino') . ': ' . esc_html($branchZip) . '</p>';
        } else {
            echo '<p>' . esc_html(trim(($shipping['address_1'] ?? '') . ' ' . ($shipping['address_2'] ?? ''))) . '</p>';
            echo '<p>' . esc_html(trim(($shipping['city'] ?? '') . ' ' . ($shipping['state'] ?? '') . ' (' . ($shipping['postcode'] ?? '') . ')')) . '</p>';
        }
        echo '<p>' . esc_html($billing['phone'] ?? '') . ' · ' . esc_html($billing['email'] ?? '') . '</p>';
        echo '</div>';

        // Items
        echo '<div class="box"><h2>' . esc_html__('Contenido', 'correoargentino') . '</h2>';
        echo '<table><thead><tr><th>' . esc_html__('Producto', 'correoargentino')
            . '</th><th style="text-align:center;width:80px;">' . esc_html__('Cant.', 'correoargentino')
            . '</th></tr></thead><tbody>' . $itemsRows . '</tbody></table>';
        echo '</div>';

        echo '<p style="font-size:11px;color:#777;text-align:center;margin-top:10px;">'
            . esc_html__('Pedido', 'correoargentino') . ' #' . esc_html($order->get_id())
            . ' · ' . esc_html(wc_format_datetime($order->get_date_created())) . '</p>';

        echo '</div>'; // .label
        echo '<script>window.addEventListener("load",function(){setTimeout(function(){window.print();},400);});</script>';
        echo '</body></html>';
    }
}
