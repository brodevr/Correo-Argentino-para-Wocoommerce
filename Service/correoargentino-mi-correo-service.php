<?php

class CorreoArgentinoMiCorreoService implements CorreoArgentinoServiceMiCorreoInterface
{
    public $client;
    public $url;
    private $username;
    private $password;
    private $authHash;
    private $accessToken;

    public function __construct()
    {
        $credentials = maybe_unserialize(get_option(CA_CREDENTIALS));
        $this->url = (int)$credentials['sandbox'] === 1 ? CA_MI_CORREO_API_SANDBOX_URL : CA_MI_CORREO_API_URL;
        $this->authHash = $credentials['auth_hash'];
        // Tomá el token actual; si está vencido, renewToken() lo actualiza in situ.
        $this->accessToken = $credentials['access_token'] ?? null;
        if (!empty($credentials['access_token']) && !$this->isValidToken()) {
            $this->renewToken();
        }
    }

    /**
     * @throws Exception
     */
    public static function isValidToken(): bool
    {
        $credentials = maybe_unserialize(get_option(CA_CREDENTIALS));
        if (empty($credentials['access_token']) || empty($credentials['expire'])) {
            return false;
        }
        try {
            // La API devuelve 'expire' en hora de Argentina (UTC-3) y SIN zona horaria.
            // Si se interpreta como UTC (default de PHP acá), el token parece vencido
            // ~3h antes de tiempo y se renueva en cada request, generando tokens
            // inconsistentes y fallos intermitentes en la cotización de envío.
            // Lo interpretamos explícitamente como hora de Argentina.
            $tz = new DateTimeZone('America/Argentina/Buenos_Aires');
            $expires = new DateTime($credentials['expire'], $tz);
            $now = new DateTime('now');
            // Margen de 60s para no usar un token a punto de expirar.
            return ($expires->getTimestamp() - 60) > $now->getTimestamp();
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * @return bool
     */
    public function renewToken(): bool
    {
        $response = $this->login();
        $credentials = Utils::getCredentials();
        if ($response && isset($response['token'])) {
            $credentials["access_token"] = $response["token"];
            $credentials["expire"] = $response["expire"];
            $data = maybe_serialize($credentials);
            update_option(CA_CREDENTIALS, $data);
            // Usar el token recién renovado en esta misma instancia (antes quedaba
            // usando el token viejo de la variable local del constructor → fallos).
            $this->accessToken = $response["token"];
            return true;
        }
        return false;
    }

    public function login()
    {
        $headers = $this->setHeaders([
            "Authorization" => "Basic " . $this->authHash
        ]);

        $request = wp_remote_post(
            $this->url . '/token',
            [
                'method' => 'POST',
                'headers' => $headers,
                'timeout' => 12,
            ]
        );

        if (is_wp_error($request)) {
            CorreoArgentinoLogger::error('Error de red al obtener token MiCorreo', [
                'error' => $request->get_error_message(),
            ]);
            return null;
        }

        return json_decode(wp_remote_retrieve_body($request), true);
    }

    public function setHeaders($headers = [])
    {
        $defaultHeaders = [
            "Content-Type" => "application/json",
            "Accept" => "application/json",
            "Connection" => "keep-alive",
        ];
        return array_merge($defaultHeaders, $headers);
    }

    public function registerOrder($orderId)
    {
        CorreoArgentinoLogger::info("=== INICIO importación de pedido (MiCorreo) ===", ['order_id' => $orderId]);

        $order = wc_get_order($orderId);
        if (!$order) {
            CorreoArgentinoLogger::error('registerOrder: pedido inexistente', ['order_id' => $orderId]);
            return ['status' => 0, 'message' => 'Pedido inexistente', 'error' => true];
        }
        $shippingItems = $order->get_items('shipping');
        $ca_data = $order->get_meta('ca_data');
        $orderData = $order->get_data();
        $shippingData = isset($orderData['shipping']) && is_array($orderData['shipping']) ? $orderData['shipping'] : [];
        $billing = isset($orderData['billing']) && is_array($orderData['billing']) ? $orderData['billing'] : [];
        $branchId = $order->get_meta(CA_CHOSEN_BRANCH);
        $shippingMethods = $order->get_shipping_methods();
        $chosenShippingMethod = reset($shippingMethods);
        $productType = $chosenShippingMethod ? $chosenShippingMethod->get_meta(CA_CHOSEN_PRODUCT_TYPE) : '';
        $items = $order->get_items();
        $shippingMethod = $order->get_shipping_method();

        CorreoArgentinoLogger::debug("Datos del pedido recopilados", [
            'shipping_method'  => $shippingMethod,
            'product_type'     => $productType,
            'branch_id'        => $branchId,
            'shipping_address' => $shippingData,
            'billing_email'    => $billing['email'] ?? '',
        ]);

        // La API requiere streetName con calle+altura concatenados y streetNumber en '0'
        $streetName = $shippingData['address_1'] ?? '';
        $streetNumber = !empty($shippingData['address_2']) ? $shippingData['address_2'] : '0';
        $fullAddress = trim("{$streetName} {$streetNumber}");

        $isBranch = stripos((string) $shippingMethod, BRANCH);

        CorreoArgentinoLogger::debug("Tipo de entrega determinado", [
            'es_sucursal'   => $isBranch !== false ? 'Sí' : 'No',
            'full_address'  => $fullAddress,
        ]);

        if (!is_array($ca_data)) {
            $ca_data = [];
        }
        $settings = array_merge(Utils::getSettings(), $ca_data);
    
        $recipient = [
            "name" => trim(($billing['first_name'] ?? '') . ' ' . ($billing['last_name'] ?? '')),
            "email" => $billing['email'] ?? '',
            "phone" => $shippingData['phone'] ?? ($billing['phone'] ?? ''),
            "cellPhone" => $shippingData['phone'] ?? ($billing['phone'] ?? ''),
        ];
    
        $weight = 0;
        $height = 0;
        $restDimensions = [];
    
        foreach ($items as $item) {
            $product = $item->get_product();
            $quantity = $item->get_quantity();
    
            $productWeight = Utils::fromKgToGrams($product->get_weight());
            $dimensions = [
                floatval($product->get_length()),
                floatval($product->get_width()),
                floatval($product->get_height())
            ];
            $dimensions = array_map('ceil', $dimensions);
            sort($dimensions);
    
            $weight += $productWeight * $quantity;
            $height += $dimensions[0] * $quantity;
    
            for ($i = 0; $i < $quantity; $i++) {
                $restDimensions[] = [$dimensions[1], $dimensions[2]];
            }

            CorreoArgentinoLogger::debug("Producto procesado", [
                'nombre'     => $item->get_name(),
                'cantidad'   => $quantity,
                'peso_g'     => $productWeight,
                'dimensiones'=> $dimensions,
            ]);
        }
    
        $widths = array_column($restDimensions, 0);
        $lengths = array_column($restDimensions, 1);

        $width = !empty($widths) ? max($widths) : MIN_PRODUCT_WIDTH;
        $length = !empty($lengths) ? max($lengths) : MIN_PRODUCT_LENGTH;
        if ($weight <= 0) {
            $weight = MIN_PRODUCT_WEIGHT;
        }
        if ($height <= 0) {
            $height = MIN_PRODUCT_HEIGHT;
        }

        $declaredValueTotal = array_reduce($items, function ($carry, $item) {
            $carry += (float)$item->get_total();
            return $carry;
        }, 0);

        CorreoArgentinoLogger::debug("Totales del envío calculados", [
            'peso_total_g'    => $weight,
            'alto'            => $height,
            'largo'           => $length,
            'ancho'           => $width,
            'valor_declarado' => $declaredValueTotal,
        ]);
    
        // Obtener piso y depto de los custom fields clásicos o de bloques
        $custom_floor = $order->get_meta('_shipping_ca_floor') ?: $order->get_meta('correoargentino/ca_floor');
        $custom_apartment = $order->get_meta('_shipping_ca_apartment') ?: $order->get_meta('correoargentino/ca_apartment');

        $shipping = [
            "deliveryType" => $isBranch ? "S" : "D",
            "productType" => $productType,
            "declaredValue" => $declaredValueTotal,
            "weight" => $weight,
            "height" => $height,
            "length" => $length,
            "width" => $width,
            "agency" => "$branchId",
            "address" => [
                "streetName" => $fullAddress,
                "streetNumber" => '0',
                "floor" => substr($custom_floor ?: ($shippingData['floor'] ?? ''), 0, 3),
                "apartment" => substr($custom_apartment ?: ($shippingData["department"] ?? ''), 0, 3),
                "city" => $shippingData['city'] ?? '',
                "provinceCode" => $shippingData['state'] ?? '',
                "postalCode" => Utils::normalizeZipCode($shippingData['postcode'] ?? '')
            ],
        ];

        $sender = [
            "name" => trim(($settings['first_name'] ?? '') . " " . ($settings['last_name'] ?? '')),
            "phone" => Utils::cleanPhone($settings['phone'] ?? ''),
            "cellPhone" => Utils::cleanPhone($settings['cellphone'] ?? ''),
            "email" => $settings['email'] ?? '',
            "originAddress" => [
                "streetName" => $settings['street_name'] ?? '',
                "streetNumber" => $settings['street_number'] ?? '',
                "floor" => $settings['floor'] ?? '',
                "apartment" => $settings['department'] ?? '',
                "city" => $settings['city_name'] ?? '',
                "provinceCode" => $settings['state'] ?? '',
                "postalCode" => Utils::normalizeZipCode($settings['zip_code'] ?? '')
            ]
        ];

        $extOrderId = $orderId;
        $body = [
            "customerId" => $settings['customer_id'] ?? '',
            "extOrderId" => strval($extOrderId),
            "orderNumber" => $orderId,
            "sender" => $sender,
            "recipient" => $recipient,
            "shipping" => $shipping
        ];

        CorreoArgentinoLogger::info("Enviando request a la API de MiCorreo", [
            'url'  => $this->url . '/shipping/import',
            'body' => $body,
        ]);
    
        $headers = $this->setHeaders([
            "Authorization" => "Bearer " . $this->accessToken,
            "Content-Type" => "application/json"
        ]);
    
        $request = wp_remote_post(
            $this->url . '/shipping/import',
            [
                'method' => 'POST',
                'headers' => $headers,
                'body' => json_encode($body),
                'timeout' => 20,
            ]
        );

        if (is_wp_error($request)) {
            $msg = $request->get_error_message();
            $order->update_meta_data(CA_ORDER_API_ERROR, $msg);
            $order->save();
            CorreoArgentinoLogger::error("❌ Error de red al importar el pedido", [
                'order_id' => $orderId,
                'error'    => $msg,
            ]);
            return ['status' => 0, 'message' => $msg, 'api_error_message' => $msg, 'error' => true];
        }

        $response = json_decode(wp_remote_retrieve_body($request), true);
        if (!is_array($response)) {
            $response = [];
        }
        $response["status"] = wp_remote_retrieve_response_code($request);
        $apiMessage = isset($response['message']) ? $response['message'] : '';

        if ($response["status"] == 200) {
            $response['reference'] = $extOrderId;
            $order->update_meta_data(CA_TRACKING_NUMBER, $extOrderId);
            $order->delete_meta_data(CA_ORDER_API_ERROR);
            $order->save();

            CorreoArgentinoLogger::info("✅ Pedido importado exitosamente", [
                'order_id'  => $orderId,
                'reference' => $extOrderId,
                'status'    => $response['status'],
            ]);
        } else {
            $order->update_meta_data(CA_ORDER_API_ERROR, $apiMessage);
            $order->save();
            $response['api_error_message'] = $apiMessage;

            CorreoArgentinoLogger::error("❌ Error al importar el pedido", [
                'order_id'      => $orderId,
                'http_status'   => $response['status'],
                'mensaje_error' => $apiMessage !== '' ? $apiMessage : 'Sin mensaje',
                'respuesta_api' => $response,
            ]);
        }

        CorreoArgentinoLogger::info("=== FIN importación de pedido (MiCorreo) ===", ['order_id' => $orderId]);
    
        return $response;
    }
    
    

    /**
     * @throws Exception
     */
    public function getRates($postalCode, $deliveryType, $dimensions, $settings = null)
    {
        if (get_option(CA_USE_RATES) == 0) {
            // No use rates
            return $this->emptyRates($deliveryType);
        }
        return $this->getCalculatedRates($postalCode, $deliveryType, $dimensions, $settings);
    }

    private function emptyRates(string $deliveryType): array
    {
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

    public function getCalculatedRates($postalCode, $deliveryType, $dimensions, $settings = null)
    {
        $dimensions = array_map(function ($dimension) {
            return Utils::toInteger($dimension);
        }, $dimensions);


        $settings = array_merge(Utils::getSettings(), (array) $settings);

        if (empty($this->accessToken)) {
            CorreoArgentinoLogger::error('getCalculatedRates: access token no válido o indefinido');
            return ['status' => 0, 'message' => 'no token', 'rates' => []];
        }

        $headers = $this->setHeaders([
            "Authorization" => "Bearer " . $this->accessToken
        ]);

        $body = [
            "customerId" => $settings["customer_id"] ?? '',
            "postalCodeOrigin" => Utils::normalizeZipCode($settings["zip_code"] ?? ''),
            "postalCodeDestination" => Utils::normalizeZipCode($postalCode),
            "deliveredType" => $deliveryType,
            "dimensions" => $dimensions
        ];

        $request = wp_safe_remote_post(
            $this->url . '/rates',
            [
                'method' => 'POST',
                'headers' => $headers,
                'body' => json_encode($body),
                'timeout' => 12,
            ]
        );

        if (is_wp_error($request)) {
            CorreoArgentinoLogger::error('Error de red al cotizar tarifas MiCorreo', [
                'error' => $request->get_error_message(),
                'deliveryType' => $deliveryType,
            ]);
            return ['status' => 0, 'message' => $request->get_error_message(), 'rates' => []];
        }

        $response = json_decode(wp_remote_retrieve_body($request), true);
        if (!is_array($response)) {
            $response = [];
        }
        $response['status'] = wp_remote_retrieve_response_code($request);
        $response['message'] = wp_remote_retrieve_response_message($request);
        return $response;
    }

    public function getBranches($query = [])
    {
        $defaultQuery = ["services" => 'pickup_availability'];
        $query = array_merge($defaultQuery, $query);
        $headers = $this->setHeaders([
            "Authorization" => "Bearer " . $this->accessToken
        ]);
        $request = wp_remote_get(
            add_query_arg($query, $this->url . '/agencies'),
            [
                'method' => 'GET',
                'headers' => $headers,
                'timeout' => 12,
            ]
        );
        if (is_wp_error($request)) {
            CorreoArgentinoLogger::error('Error de red al obtener sucursales MiCorreo', [
                'error' => $request->get_error_message(),
            ]);
            return [];
        }
        $response = json_decode(wp_remote_retrieve_body($request), true);
        return is_array($response) ? $response : [];
    }

    public function createAccount($body)
    {
        $headers = $this->setHeaders([
            "Authorization" => "Bearer " . $this->accessToken,
            "Content-Type" => "application/json"
        ]);

        $request = wp_remote_post(
            $this->url . '/register?t=' . time(),
            [
                'method' => 'POST',
                'headers' => $headers,
                'body' => json_encode($body),
                'timeout' => 12,
            ]
        );
        if (is_wp_error($request)) {
            CorreoArgentinoLogger::error('Error de red al crear cuenta MiCorreo', [
                'error' => $request->get_error_message(),
            ]);
            return ['status' => 0, 'message' => $request->get_error_message()];
        }
        $response = json_decode(wp_remote_retrieve_body($request), true);
        $statusCode = wp_remote_retrieve_response_code($request);

        return [
            'status' => $statusCode,
            'message' => is_array($response) && isset($response["message"]) ? $response["message"] : ''
        ];

    }

    public function userValidate($email, $password)
    {

        $headers = $this->setHeaders([
            "Authorization" => "Bearer " . $this->accessToken
        ]);

        $request = wp_remote_post(
            $this->url . '/users/validate',
            [
                'method' => 'POST',
                'headers' => $headers,
                'body' => json_encode(["email" => $email, "password" => $password]),
                'timeout' => 12,
            ]
        );

        if (is_wp_error($request)) {
            CorreoArgentinoLogger::error('Error de red al validar usuario MiCorreo', [
                'error' => $request->get_error_message(),
            ]);
            return ['status' => 0, 'message' => $request->get_error_message()];
        }

        $response = json_decode(wp_remote_retrieve_body($request), true);
        if (!is_array($response)) {
            $response = [];
        }
        $response["status"] = wp_remote_retrieve_response_code($request);
        $response["message"] = wp_remote_retrieve_response_message($request);
        return $response;
    }

    public function getTracking($shippingId)
    {
        $headers = $this->setHeaders([
            "Authorization" => "Bearer " . $this->accessToken,
            "Content-Type" => "application/json"
        ]);

        // La API de MiCorreo espera un GET con JSON body (no query params).
        // wp_remote_get con 'body' => array lo convierte a query string (→ HTTP 500).
        // wp_remote_request con 'body' => json_encode(string) crashea http_build_query en PHP 8.
        // Solución: usar curl directamente para enviar GET con JSON body.
        $url = $this->url . '/shipping/tracking';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'GET',
            CURLOPT_POSTFIELDS     => json_encode(['shippingId' => $shippingId]),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->accessToken,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            CorreoArgentinoLogger::error('Error de red al obtener tracking MiCorreo', [
                'error' => $curlError,
            ]);
            return ['error' => true, 'message' => $curlError];
        }

        $response = json_decode($body, true);
        if (!is_array($response)) {
            return ['error' => true, 'message' => 'Respuesta inválida de la API (HTTP ' . $httpCode . ')'];
        }
        if (isset($response['error']) && $response['error'] !== false) {
            return ['error' => true, 'message' => $response['error']];
        }
        return $response;
    }
}
