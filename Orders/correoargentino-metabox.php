<?php

defined('ABSPATH') || exit;


class CorreoArgentinoMetabox
{
    public static function create($arg)
    {

        $order_types = wc_get_order_types('order-meta-boxes');
        $order_types[] = 'woocommerce_page_wc-orders';
        foreach ($order_types as $type) {
            add_meta_box(
                'correoargentino_metabox',
                __('Correo Argentino', 'correoargentino'),
                array(__CLASS__, 'content'),
                $type,
                'side',
                'high'
            );
        }

    }


    public static function content($post_or_order, $metabox = null)
    {
        // HPOS-safe: el callback puede recibir un WC_Order (HPOS) o un WP_Post (legacy).
        if ($post_or_order instanceof WC_Order) {
            $order = $post_or_order;
        } else {
            $maybe_id = is_object($post_or_order) ? ($post_or_order->ID ?? 0) : $post_or_order;
            $order = wc_get_order($maybe_id);
        }

        if (empty($order)) {
            return false;
        }

        $order_id = $order->get_id();
        $currentServiceType = Utils::getCurrentServiceType();
        $chosenServiceType = $order->get_meta(CA_CHOSEN_SERVICE_TYPE);
        $orderServiceType = Utils::getOrderServiceType($order_id);

        $shippingMethods = $order->get_shipping_methods();

        if (empty($shippingMethods)) {
            echo esc_html__('The order does not have Correo Argentino as the shipping method', 'correoargentino');
            return true;
        }

        $shippingMethod = reset($shippingMethods);

        if ($shippingMethod->get_method_id() !== 'correoargentino_shipping_method') {
            echo esc_html__('The order does not have Correo Argentino as the shipping method.', 'correoargentino');
            return true;
        }

        $tracking = $order->get_meta(CA_TRACKING_NUMBER);

        if (empty($tracking)) {
            echo $orderServiceType === PAQ_AR
                ? esc_html__('La orden no ha sido preimpuesta aún.', 'correoargentino')
                : esc_html__('La orden no ha sido importada aún.', 'correoargentino');
        }

        $adminUrl = get_admin_url();
        $label = $orderServiceType === PAQ_AR ? esc_html__("Tracking", 'correoargentino') : esc_html__('Referencia', 'correoargentino');
        $actionUrl = $adminUrl . 'admin.php?id=' . $order_id . '&page=correoargentino-orders&action=';

        $isBranch = $order->get_meta(CA_CHOSEN_BRANCH) !== '';
        if ($isBranch) {
            echo '<style>.order_data_column:nth-child(3) h3 a { display: none; }</style>';
        }

        echo "<div class=''>";

        if (!empty($tracking)) {
            echo "<p>$label: ";
            if ($orderServiceType === PAQ_AR) {
                $tracking_display = '<a href="' . CA_TRACKING_URL . $tracking . '" target="_blank" rel="noopener noreferrer">' . $tracking . '</a>';
            } else {
                $tracking_display = esc_html($tracking);
            }
            echo $tracking_display;
            echo "</p>";

            // Fetch and display live tracking for MiCorreo
            if ($orderServiceType !== PAQ_AR) {
                try {
                    $transient_key = 'ca_tracking_' . md5($tracking);
                    $tracking_data = get_transient($transient_key);

                    if (false === $tracking_data) {
                        $service = (new CorreoArgentinoServiceFactory())->get();
                        if ($service && method_exists($service, 'getTracking')) {
                            $tracking_data = $service->getTracking($tracking);
                            // Cache successful responses for 3 hours
                            if (!isset($tracking_data['error'])) {
                                set_transient($transient_key, $tracking_data, 3 * HOUR_IN_SECONDS);
                            }
                        } else {
                            $tracking_data = ['error' => true];
                        }
                    }

                    if (is_array($tracking_data) && !isset($tracking_data['error'])) {
                        // API returns an array of objects
                        $shipment = isset($tracking_data[0]) ? $tracking_data[0] : $tracking_data;

                        if (!empty($shipment['trackingNumber'])) {
                            echo "<p><strong>Tracking Oficial:</strong> " . esc_html($shipment['trackingNumber']) . "</p>";
                        }

                        if (!empty($shipment['events']) && is_array($shipment['events'])) {
                            echo "<div style='margin-top: 10px; padding: 10px; background: #fff; border: 1px solid #ccc; max-height: 200px; overflow-y: auto;'>";
                            echo "<h4 style='margin: 0 0 8px 0;'>Historial de Estados:</h4>";
                            echo "<ul style='margin: 0; padding-left: 15px; font-size: 12px; list-style-type: disc;'>";
                            foreach ($shipment['events'] as $event) {
                                $date      = isset($event['date'])   ? esc_html($event['date'])   : '';
                                $eventName = isset($event['event'])  ? esc_html($event['event'])  : '';
                                $branch    = isset($event['branch']) ? esc_html($event['branch']) : '';
                                echo "<li style='margin-bottom: 6px;'><strong>{$date}</strong><br>{$eventName} - <em>{$branch}</em></li>";
                            }
                            echo "</ul>";
                            echo "</div>";
                        } else {
                            echo "<p style='color: #666; font-style: italic;'>Aún no hay eventos registrados en Correo Argentino.</p>";
                        }
                    }
                } catch (Exception $e) {
                    // Silenciar errores de tracking para no romper la UI del pedido.
                    // El pedido sigue siendo visible; solo el tracking en tiempo real falla.
                }
            }
        }
        $statusStartsInCancel = CorreoArgentinoOrderTable::statusStartsIn($order->get_status(), 'cancel');
        $statusStartsInCompleted = CorreoArgentinoOrderTable::statusStartsIn($order->get_status(), 'complet');

        echo "<p>";

        // Botón de impresión de etiqueta / comprobante para CUALQUIER servicio activo,
        // disponible una vez que el pedido fue importado (tiene referencia/tracking).
        if (!empty($tracking)) {
            $printUrl = CorreoArgentinoLabel::getPrintUrl($order_id);
            echo "<a class='button button-primary button-block' href='" . esc_url($printUrl) . "' target='_blank' rel='noopener'>"
                . esc_html__("Imprimir etiqueta", 'correoargentino') . "</a>&nbsp;";
        }

        // Cancelar: sólo Paq.Ar (MiCorreo no expone cancelación en esta integración).
        if ($statusStartsInCompleted && !$statusStartsInCancel && !empty($tracking) && $orderServiceType == PAQ_AR) {
            echo "<a class='button' href='" . esc_url($actionUrl . "cancel") . "'>" . esc_html__("Cancelar", 'correoargentino') . "</a>";
        }

        echo "</p>";

        echo "</div>";
    }

}