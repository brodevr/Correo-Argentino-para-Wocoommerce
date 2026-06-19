<?php

/**
 *
 */
class CorreoArgentinoPaqArService implements CorreoArgentinoServicePaqArInterface
{

    /**
     * @var
     */
    public $client;


    /**
     * @var string
     */
    public $url;

    /**
     * @var false mixed void
     */
    private $agreement;

    /**
     * @var false mixed void
     */
    private $apiKey;


    /**
     * CorreoArgentinoService constructor.
     */
    public function __construct()
    {
        $credentials = maybe_unserialize(get_option(CA_CREDENTIALS));
        if (!is_array($credentials)) {
            $credentials = [];
        }
        $this->url = (int)($credentials['sandbox'] ?? 0) === 1 ? CA_PAQ_AR_API_SANDBOX_URL : CA_PAQ_AR_API_URL;

        if (isset($_POST[CA_AGREEMENT_FIELD]) && isset($_POST[CA_APIKEY_FIELD])) {
            $this->agreement = sanitize_text_field(wp_unslash($_POST[CA_AGREEMENT_FIELD]));
            $this->apiKey = sanitize_text_field(wp_unslash($_POST[CA_APIKEY_FIELD]));
            if (isset($_POST[CA_SANDBOX_FIELD])) {
                $this->url = CA_PAQ_AR_API_SANDBOX_URL;
            }
        } else {
            $this->agreement = $credentials['agreement'] ?? '';
            $this->apiKey = $credentials['api_key'] ?? '';
        }
    }


    /**
     * @return mixed|null
     */
    public function login()
    {
        $request = wp_remote_get(
            $this->url . '/auth',
            [
                'method' => 'GET',
                'headers' => $this->setHeaders(),
                'timeout' => 12,
            ]
        );
        if (is_wp_error($request)) {
            CorreoArgentinoLogger::error('Error de red en login Paq.Ar', [
                'error' => $request->get_error_message(),
            ]);
            return ['status' => 0, 'message' => $request->get_error_message()];
        }
        $response = json_decode(wp_remote_retrieve_body($request), true);
        if (!is_array($response)) {
            $response = [];
        }
        $response['status'] = wp_remote_retrieve_response_code($request);
        $response['message'] = wp_remote_retrieve_response_message($request);

        return $response;
    }

    /**
     * @return array
     */
    public function setHeaders($headers = [])
    {
        $defaultHeaders = [
            "Content-Type" => "application/json",
            "Accept" => "application/json",
            "Connection" => "keep-alive",
            "Authorization" => "Apikey " . $this->apiKey,
            "Agreement" => $this->agreement
        ];

        return array_merge($defaultHeaders, $headers);
    }

    public function getBranches($query = [])
    {
        $defaultQuery = ["pickup_availability" => 1];
        $query = array_merge($defaultQuery, $query);
        $request = wp_remote_get(
            add_query_arg($query, $this->url . '/agencies'),
            [
                'method' => 'GET',
                'headers' => $this->setHeaders(),
                'timeout' => 12,
            ]
        );

        if (is_wp_error($request) || wp_remote_retrieve_response_code($request) != 200) {
            CorreoArgentinoLogger::error('Error al obtener sucursales Paq.Ar', [
                'error' => is_wp_error($request) ? $request->get_error_message() : wp_remote_retrieve_response_code($request),
            ]);
            return false;
        }

        return json_decode(wp_remote_retrieve_body($request), true);
    }

    public function getRates($postalCode, $deliveryType, $dimensions, $settings = null)
    {
        /*$body = [
            "agreement" => "string",
            "deliveryType" => "string",
            "parcels" => [
                [
                    "declaredValue" => "string",
                    "dimensions" => [
                        "depth" => "string",
                        "height" => "string",
                        "width" => "string"
                    ],
                    "weight" => "string"
                ]
            ],
            "senderData" => [
                "zipCode" => "string"
            ],
            "serviceType" => "string",
            "shippingData" => [
                "zipCode" => "string"
            ]
        ];
        $res = $this->client->post('/rates', ['body' => json_encode($body)]);
        $code = $res->getStatusCode();
        if ($code == 200) {
            return $res->json();
        }
        return $code;*/
        return [
            "customerId" => "",
            "validTo" => "",
            "rates" => [
                [
                    "deliveredType" => "$deliveryType",
                    "productType" => "CP",
                    "productName" => "Correo Argentino Clasico",
                    "price" => 0,
                    "deliveryTimeMin" => "2",
                    "deliveryTimeMax" => "5"
                ],
                [
                    "deliveredType" => "$deliveryType",
                    "productType" => "EP",
                    "productName" => "Correo Argentino Expreso",
                    "price" => 0,
                    "deliveryTimeMin" => "1",
                    "deliveryTimeMax" => "3"
                ],
            ]
        ];
    }

    /**
     * @param $tracking
     * @return mixed
     */
    public function label($tracking)
    {
        $body = [["trackingNumber" => $tracking]];
        $request = wp_remote_post(
            $this->url . '/labels',
            [
                'method' => 'POST',
                'headers' => $this->setHeaders(),
                'body' => json_encode(($body)),
                'timeout' => 20,
            ]
        );

        if (is_wp_error($request) || wp_remote_retrieve_response_code($request) != 200) {
            CorreoArgentinoLogger::error('Error al obtener etiqueta Paq.Ar', [
                'error' => is_wp_error($request) ? $request->get_error_message() : wp_remote_retrieve_response_code($request),
            ]);
            return false;
        }

        return json_decode(wp_remote_retrieve_body($request), true);
    }

    /**
     * @param $tracking
     * @return mixed
     */
    public function cancel($tracking)
    {

        $request = wp_remote_post(
            $this->url . '/orders/' . $tracking . '/cancel',
            [
                'method' => 'PATCH',
                'headers' => $this->setHeaders(),
                'timeout' => 15,
            ]
        );

        if (is_wp_error($request) || wp_remote_retrieve_response_code($request) != 200) {
            CorreoArgentinoLogger::error('Error al cancelar envío Paq.Ar', [
                'error' => is_wp_error($request) ? $request->get_error_message() : wp_remote_retrieve_response_code($request),
            ]);
            return false;
        }

        return true;
    }

    /**
     * @param $orderId
     * @return array|mixed
     */
    public function registerOrder($orderId)
    {
        CorreoArgentinoLogger::info("=== INICIO importación de pedido (PaqAr) ===", ['order_id' => $orderId]);

        $order = wc_get_order($orderId);
        if (!$order) {
            CorreoArgentinoLogger::error('registerOrder (PaqAr): pedido inexistente', ['order_id' => $orderId]);
            return ['error' => true, 'error_body' => json_encode(['message' => 'Pedido inexistente'])];
        }
        $shippingItems = $order->get_items('shipping');
        $shippingItem = reset($shippingItems);
        $ca_data = $shippingItem ? $shippingItem->get_meta('ca_data') : [];
        if (!is_array($ca_data)) {
            $ca_data = [];
        }
        $orderData = $order->get_data();
        $branch_id = $order->get_meta(CA_CHOSEN_BRANCH);
        $shipping = isset($orderData['shipping']) && is_array($orderData['shipping']) ? $orderData['shipping'] : [];
        $billing = isset($orderData['billing']) && is_array($orderData['billing']) ? $orderData['billing'] : [];
        $items = $order->get_items();
        $shippingMethod = $order->get_shipping_method();
        $isBranch = stripos((string) $shippingMethod, BRANCH);
        $dataStore = array_merge(Utils::getSettings(), $ca_data);

        CorreoArgentinoLogger::debug("Datos del pedido recopilados", [
            'shipping_method'  => $shippingMethod,
            'branch_id'        => $branch_id,
            'es_sucursal'      => $isBranch !== false ? 'Sí' : 'No',
            'shipping_address' => $shipping,
            'billing_email'    => $billing['email'] ?? '',
        ]);

        $products = array_values(
            array_map(function ($item) {
                $total = $item->get_total();
                $dimension = $item->get_product()->get_dimensions(false);
                $product_name = $item->get_name();
                $weight = $item->get_product()->get_weight();

                CorreoArgentinoLogger::debug("Producto procesado (PaqAr)", [
                    'nombre'        => $product_name,
                    'valor'         => $total,
                    'peso_kg'       => $weight,
                    'dimensiones'   => $dimension,
                ]);

                return [
                    "declaredValue" => floatval($total),
                    "dimensions" => [
                        "depth" => Utils::dimensionToInteger(empty($dimension['length']) ? 1 : $dimension['length']),
                        "height" => Utils::dimensionToInteger(empty($dimension['height']) ? 1 : $dimension['height']),
                        "width" => Utils::dimensionToInteger(empty($dimension['width']) ? 1 : $dimension['width']),
                    ],
                    "productCategory" => $product_name,
                    "productWeight" => Utils::fromKgToGrams($weight)
                ];
            }, $items)
        );

        $streetName = $shipping['address_1'] ?? '';
        $altura = !empty($shipping['address_2']) ? $shipping['address_2'] : '0';
        $fullAddress = trim("{$streetName} {$altura}");

        CorreoArgentinoLogger::debug("Dirección completa construida", [
            'full_address' => $fullAddress,
        ]);

        $custom_floor = $order->get_meta('_shipping_ca_floor') ?: $order->get_meta('correoargentino/ca_floor');
        $custom_apartment = $order->get_meta('_shipping_ca_apartment') ?: $order->get_meta('correoargentino/ca_apartment');

        if ($isBranch) {
            $branch = $this->getBranch($branch_id);
            if (!$branch || !isset($branch['location'])) {
                throw new Exception("Sucursal no encontrada o sin datos de ubicación (branch_id: {$branch_id})");
            }
            $location = $branch['location'];
            $shippingData = [
                "address" => [
                    "cityName" => $location['city_name'] ?? 'CABA',
                    "department" => "",
                    "floor" => "",
                    "state" => "B",
                    "streetName" => $fullAddress, 
                    "streetNumber" => 0,
                    "zipCode" => Utils::normalizeZipCode($location['zip_code'] ?? '1407')
                ],
                "areaCodeCellphone" => "54",
                "areaCodePhone" => "54",
                "phoneNumber" => $shipping['phone'] ?? ($billing['phone'] ?? ''),
                "cellphoneNumber" => $shipping['phone'] ?? ($billing['phone'] ?? ''),
                "email" => $billing['email'] ?? '',
                "name" => trim(($billing['first_name'] ?? '') . ' ' . ($billing['last_name'] ?? '')),
                "observation" => "agency",
            ];
        } else {
            $shippingData = [
                "address" => [
                    "cityName" => $shipping['city'] ?? 'CABA',
                    "department" => substr($custom_apartment ?: '', 0, 3),
                    "floor" => substr($custom_floor ?: '', 0, 3),
                    "state" => $shipping['state'] ?? '',
                    "streetName" => $fullAddress,
                    "streetNumber" => 0,
                    "zipCode" => $shipping['postcode'] ?? ''
                ],
                "areaCodeCellphone" => "54",
                "areaCodePhone" => "54",
                "phoneNumber" => $shipping['phone'] ?? ($billing['phone'] ?? ''),
                "cellphoneNumber" => $shipping['phone'] ?? ($billing['phone'] ?? ''),
                "email" => $billing['email'] ?? '',
                "name" => trim(($billing['first_name'] ?? '') . ' ' . ($billing['last_name'] ?? '')),
                "observation" => $orderData['customer_note'] ?? '',
            ];
        }
        $cellphone = !empty($dataStore['cellphone']) ? explode('-', $dataStore['cellphone']) : ['', ''];
        $phone = !empty($dataStore['phone']) ? explode('-', $dataStore['phone']) : ['', ''];
        $senderData = [
            "address" => [
                "cityName" => $dataStore['city_name'] ?? '',
                "department" => $dataStore['department'] ?? '',
                "floor" => $dataStore['floor'] ?? '',
                "state" => $dataStore['state'] ?? '',
                "streetName" => $dataStore['street_name'] ?? '',
                "streetNumber" => $dataStore['street_number'] ?? '',
                "zipCode" => Utils::normalizeZipCode($dataStore['zip_code'] ?? ''),
            ],
            "businessName" => $dataStore['business_name'] ?? '',
            "areaCodeCellphone" => $cellphone[0] ?? '',
            "cellphoneNumber" => $cellphone[1] ?? '',
            "areaCodePhone" => $phone[0] ?? '',
            "phoneNumber" => $phone[1] ?? '',
            "email" => $dataStore['email'] ?? '',
            "observation" => $dataStore['observation'] ?? ''
        ];

        $body = [
            "sellerId" => "",
            "trackingNumber" => "",
            "order" => [
                "agencyId" => $isBranch ? $branch_id : null,
                "deliveryType" => $isBranch ? AGENCY : HOME_DELIVERY,
                "parcels" => $products,
                "shipmentClientId" => "A0000",
                "serviceType" => "CP",
                "saleDate" => date('Y-m-d\TH:i:sO'),
                "senderData" => $senderData,
                "shippingData" => $shippingData,
            ]
        ];

        CorreoArgentinoLogger::info("Enviando request a la API de PaqAr", [
            'url'  => $this->url . '/orders',
            'body' => $body,
        ]);

        $request = wp_remote_post(
            $this->url . '/orders',
            [
                'method' => 'POST',
                'headers' => $this->setHeaders(),
                'body' => json_encode($body),
                'timeout' => 20,
            ]
        );

        if (is_wp_error($request) || wp_remote_retrieve_response_code($request) != 200) {
            $error_message = is_wp_error($request) ? $request->get_error_message() : '';
            $raw_body = is_wp_error($request) ? '' : wp_remote_retrieve_body($request);
            $error_body = json_decode($raw_body);
            if (isset($error_body->message)) {
                $error_message = $error_body->message;
                $order->update_meta_data(CA_ORDER_API_ERROR, $error_body->message);
                $order->save();
            }

            CorreoArgentinoLogger::error("❌ Error al importar el pedido (PaqAr)", [
                'order_id'       => $orderId,
                'http_status'    => is_wp_error($request) ? 0 : wp_remote_retrieve_response_code($request),
                'mensaje_error'  => $error_message !== '' ? $error_message : 'Sin mensaje',
                'respuesta_raw'  => $raw_body,
            ]);

            return [
                "error" => true,
                "error_body" => $raw_body !== '' ? $raw_body : json_encode(['message' => $error_message]),
            ];
        }

        $response = json_decode(wp_remote_retrieve_body($request), true);
        if (!is_array($response)) {
            $response = [];
        }
        $trackingNumber = $response["trackingNumber"] ?? '';
        $order->update_meta_data(CA_TRACKING_NUMBER, $trackingNumber);
        $order->save();

        CorreoArgentinoLogger::info("✅ Pedido importado exitosamente (PaqAr)", [
            'order_id'        => $orderId,
            'tracking_number' => $trackingNumber,
        ]);
        CorreoArgentinoLogger::info("=== FIN importación de pedido (PaqAr) ===", ['order_id' => $orderId]);

        return $response;
    }

    public function getBranch($branch_id)
    {
        $file = plugin_dir_path(__FILE__) . '../Mock/agencies.json';
        if (!file_exists($file)) {
            return null;
        }
        $agencies = json_decode(file_get_contents($file), true);
        if (!is_array($agencies)) {
            return null;
        }

        $find = null;

        foreach ($agencies as $data) {
            if (isset($data['agency_id']) && $branch_id == $data['agency_id']) {
                $find = $data;
                break;
            }
        }

        return $find;
    }
}
