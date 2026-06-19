# Correo Argentino para WooCommerce — Documentación del Plugin

**Versión:** 3.0.5  
**Servicio activo:** MiCorreo (autenticación por credenciales de usuario)  
**Compatibilidad declarada:** WooCommerce 7.0–9.4 · PHP 7.4+ · HPOS · Cart/Checkout Blocks

---

## Índice

1. [¿Qué hace este plugin?](#1-qué-hace-este-plugin)
2. [Arquitectura de archivos](#2-arquitectura-de-archivos)
3. [Autenticación con la API](#3-autenticación-con-la-api)
4. [Flujo de cotización de envío](#4-flujo-de-cotización-de-envío)
5. [Flujo del checkout — a domicilio](#5-flujo-del-checkout--a-domicilio)
6. [Flujo del checkout — a sucursal](#6-flujo-del-checkout--a-sucursal)
7. [Campos de dirección separados](#7-campos-de-dirección-separados)
8. [Cotizador de envío (Shortcode)](#8-cotizador-de-envío-shortcode)
9. [Importación automática de pedidos](#9-importación-automática-de-pedidos)
10. [Impresión de etiqueta / comprobante](#10-impresión-de-etiqueta--comprobante)
11. [Envío gratis](#11-envío-gratis)
12. [Panel de administración](#12-panel-de-administración)
13. [Constantes y opciones de la base de datos](#13-constantes-y-opciones-de-la-base-de-datos)
14. [Bugs corregidos en v3.0.4–3.0.5](#14-bugs-corregidos-en-v304305)

---

## 1. ¿Qué hace este plugin?

Integra Correo Argentino como método de envío en WooCommerce. Permite:

- **Cotización en tiempo real** de tarifas (Clásico / Expreso) directamente desde la API de Correo Argentino.
- **Dos modalidades de entrega:** a domicilio (homeDelivery) o retiro en sucursal (agency).
- **Campos de dirección separados:** Calle, Altura, Piso y Depto para reducir errores.
- **Cotizador en página de producto:** Shortcode `[correoargentino_cotizador]` para consultar tarifas sin añadir al carrito.
- **Importación automática** del pedido al sistema de Correo Argentino cuando cambia de estado.
- **Impresión de comprobante** de envío desde el panel de administración.
- **Envío gratis** configurable por umbral de monto de compra.

---

## 2. Arquitectura de archivos

```
correoargentino-shipping.php      ← Archivo principal (header del plugin, hooks de activación/desactivación,
                                     funciones de checkout clásico: choose_branch_handler, update_branch_handler,
                                     update_province_handler, ca_import_order, on_payment_complete_handler,
                                     on_order_processing_handler, on_order_cancelled_handler)

loader.php                        ← Carga todas las clases y archivos

lib/
  constants.php                   ← Todas las constantes (IDs de opción, URLs de API, límites de dimensión)
  utils.php                       ← Utilidades: conversión de unidades, normalización de CP, validación de token,
                                     canListRates(), isBranch(), getSettings(), getCredentials()

Classes/
  correoargentino-shipping-method.php  ← Clase WC_Correo_Argentino_Shipping_Method (extiende WC_Shipping_Method)
                                          calculate_shipping(), calculate_rates(), getDimensions(), fetchRates()
  correoargentino-shortcode-calculator.php ← Shortcode [correoargentino_cotizador] con AJAX para cotizar

Service/
  correoargentino-service-factory.php  ← Factory: devuelve la instancia correcta según servicio activo
  correoargentino-mi-correo-service.php ← Servicio MiCorreo: login, getRates, registerOrder, getBranches
  correoargentino-paq-ar-service.php   ← Servicio Paq.Ar: login, getRates, registerOrder, label, cancel
  correoargentino-service.interface.php ← Interfaces de contrato

Orders/
  correoargentino-metabox.php     ← Metabox en el pedido (tracking, botón "Imprimir etiqueta")
  correoargentino-label.php       ← Endpoint REST + handler de impresión (admin-post)
  correoargentino-branch.php      ← Renderiza selectores de provincia/sucursal en el checkout clásico
  correoargentino-orders.php      ← Menú admin y tabla de pedidos importados

Settings/
  correoargentino-settings-form.php   ← Formularios de configuración WooCommerce
  SettingsForm.php                    ← (legacy, en desuso)

Hooks/
  correoargentino-hooks.php       ← Centraliza todos los add_action / add_filter

Helper/
  correoargentino-logger.php      ← CorreoArgentinoLogger::info/debug/error/warning
  correoargentino-list-table.php  ← WP_List_Table para la tabla de pedidos admin

js/
  ca-blocks-branch.js             ← Selector de sucursal para WooCommerce Checkout Blocks
  ca-calculator.js                ← Cotizador de envío (shortcode frontend)
  free-shipping-messages.js       ← Mensajes dinámicos de envío gratis

css/
  woocommerce-correoargentino.css ← Estilos frontend
  ca-calculator.css               ← Estilos del cotizador de envío
```

---

## 3. Autenticación con la API

Este plugin usa el servicio **MiCorreo** de Correo Argentino.

### Credenciales del sistema (compartidas, hardcodeadas como fallback)

```
Usuario: WOOCOMMERCE
Password: Paneles55+
```

Estas son las credenciales del *sistema de integración* WooCommerce provistas por Correo Argentino, no las del comercio. Se usan solo para obtener un token de acceso genérico (endpoint `/token`).

> **Para sobreescribirlas** sin modificar el código, agregar en `wp-config.php`:
> ```php
> define('CA_USERNAME_MI_CORREO', 'TU_USUARIO');
> define('CA_PASSWORD_MI_CORREO', 'TU_PASSWORD');
> ```

### Flujo de autenticación

```
1. CorreoArgentinoMiCorreoService::__construct()
   → Lee credenciales de wp_options (CA_CREDENTIALS)
   → Si el token está vencido: llama renewToken()

2. renewToken() → login()
   → POST /token con Basic Auth (base64(usuario:password))
   → La API devuelve { token, expire }
   → expire viene en hora de Argentina (UTC-3) — se interpreta correctamente para evitar renovaciones innecesarias

3. El token se guarda en wp_options (CA_CREDENTIALS) y se usa en el header
   Authorization: Bearer {token}
```

### Validación del token

`isValidToken()` compara la fecha de expiración (interpretada como `America/Argentina/Buenos_Aires`) contra la hora actual UTC. Tiene un margen de 60 segundos para no usar tokens a punto de vencer.

---

## 4. Flujo de cotización de envío

Se dispara cada vez que WooCommerce necesita calcular el envío (al actualizar el checkout, al cambiar dirección, etc.).

```
WC_Correo_Argentino_Shipping_Method::calculate_shipping($package)
  │
  ├── Utils::canListRates()
  │     → Verifica: CA_IS_CONNECTED = 1 y datos de negocio completos
  │     → Si falla: no se muestran tarifas (sin error visible)
  │
  ├── getDimensions($package)
  │     → Itera los productos del paquete
  │     → Convierte peso y medidas a GRAMOS y CENTÍMETROS (respetando la unidad de la tienda)
  │     → Aplica mínimos (MIN_PRODUCT_WEIGHT, MIN_PRODUCT_HEIGHT, etc.) si algún valor es 0
  │     → Devuelve { weight, height, width, length }
  │
  ├── validateProductDimensions()
  │     → Verifica que el paquete no exceda el máximo permitido por Correo Argentino
  │     → MiCorreo: máx 50kg, 300cm
  │
  ├── updateDestinationPostcode()
  │     → Para envío a sucursal: usa el CP de la sucursal elegida (sesión)
  │     → Para domicilio: usa el CP del cliente (WooCommerce)
  │
  └── fetchRates(service, postalCode, dimensions, settings, instance_id)
        → Llama a la API DOS veces: una para 'D' (domicilio) y otra para 'S' (sucursal)
        → Filtra "Correo Argentino Hoy" (desactivado)
        → Si alguna falla, usa las que respondieron (resiliencia)
        → Cachea el resultado en la sesión WC (rateList_{instance_id})
        → Devuelve lista de tarifas con { serviceName, serviceCode, deliveredType, totalPrice }
```

**Endpoint API:** `POST https://api.correoargentino.com.ar/micorreo/v1/rates`

```json
{
  "customerId": "0000980418",
  "postalCodeOrigin": "1041",
  "postalCodeDestination": "1414",
  "deliveredType": "D",
  "dimensions": { "weight": 200, "height": 5, "width": 5, "length": 5 }
}
```

**Tipos de tarifas disponibles:**
| Código | Nombre | Entrega |
|--------|--------|---------|
| `CP D` | Correo Argentino Clásico a Domicilio | 2–5 días |
| `EP D` | Correo Argentino Expreso a Domicilio | 1–3 días |
| `CP S` | Correo Argentino Clásico a Sucursal | 2–5 días |
| `EP S` | Correo Argentino Expreso a Sucursal | 1–3 días |

---

## 5. Flujo del checkout — a domicilio

1. El cliente ingresa su CP → WC calcula el envío → aparecen las opciones de tarifa.
2. El cliente selecciona una tarifa (ej. "Correo Argentino clásico a domicilio $7.947").
3. Al hacer el pedido, la dirección del cliente se usa directamente.
4. `on_payment_complete_handler` o `on_order_processing_handler` importa el pedido automáticamente.

---

## 6. Flujo del checkout — a sucursal

### Por qué se reemplaza la dirección

Cuando el cliente elige envío "a sucursal", el paquete **va a la sucursal de Correo Argentino**, no al domicilio del cliente. Por eso el plugin reemplaza los campos de dirección de envío con los datos de la sucursal elegida, y los pone como `readonly` para que el cliente no los modifique accidentalmente.

### Flujo completo

```
1. El cliente selecciona una tarifa "a sucursal"
   → Aparece el selector de PROVINCIA (desplegable select2)

2. El cliente elige una provincia
   → AJAX: update_province_handler()
   → Guarda la provincia en sesión (CA_CHOSEN_PROVINCE_CODE)
   → Llama a la API: GET /agencies?provinceCode=X&customerId=Y
   → Devuelve lista de sucursales → aparece el selector de SUCURSAL

3. El cliente elige una sucursal
   → JS rellena directamente los campos del formulario:
     #shipping_city       → ciudad de la sucursal
     #shipping_address_1  → calle de la sucursal
     #shipping_address_2  → número de la calle
     #shipping_company    → nombre de la sucursal
     #shipping_postcode   → código postal de la sucursal
     #shipping_state      → provincia (mapeada a código WC)
   → toggleShippingAddress():
     - Checkea "Envío a dirección diferente"
     - Muestra el bloque de dirección de envío
     - Pone READONLY todos los campos excepto nombre/apellido
     - Muestra aviso explicativo al cliente
   → AJAX: update_branch_handler()
     - Guarda todos los datos en la sesión WC

4. WooCommerce recalcula totales → update_checkout event
   → PHP filter woocommerce_checkout_get_value reemplaza los valores
     desde la sesión (garantía server-side)

5. El cliente completa el pedido
   → woocommerce_checkout_create_order_shipping_item:
     guarda en metadatos del shipping item:
     - CA_CHOSEN_BRANCH (ID de la sucursal)
     - CA_CHOSEN_BRANCH_NAME
     - CA_CHOSEN_BRANCH_ZIP_CODE

6. Página de agradecimiento (order-received)
   → flush_chosen_branch_data():
     - Limpia la sesión de sucursal
     - Restaura la dirección original del cliente (solo usuarios logueados)
```

### Datos que se guardan en el pedido

| Metadato | Contenido |
|----------|-----------|
| `_correoargentino_chosen_branch` | ID de la sucursal |
| `_correoargentino_chosen_branch_name` | Nombre de la sucursal |
| `_correoargentino_chosen_branch_zip_code` | CP de la sucursal |
| `_correoargentino_chosen_service_type` | miCorreo / paq.ar |
| `_correoargentino_chosen_product_type` | CP (Clásico) / EP (Expreso) |

---

## 7. Campos de dirección separados

Desde v3.0.5, los campos de dirección se separan para reducir errores del cliente:

| Campo WooCommerce | Label nuevo | Uso para la API de Correo Argentino |
|---|---|---|
| `address_1` | **Calle** | `streetName` |
| `address_2` | **Altura** | `streetNumber` |
| `ca_floor` (nuevo) | **Piso** (opcional) | `floor` |
| `ca_apartment` (nuevo) | **Depto** (opcional) | `apartment` / `department` |

### Implementación dual

- **Checkout Clásico:** Los campos se añaden via `woocommerce_default_address_fields` (Piso y Depto) y se renderizan como campos nativos de WooCommerce.
- **Checkout Blocks (WC 8.6+):** Se registran usando `woocommerce_register_additional_checkout_field()` con IDs `correoargentino/ca_floor` y `correoargentino/ca_apartment`.

### Lectura en la API

Al importar el pedido, los servicios (`correoargentino-mi-correo-service.php` y `correoargentino-paq-ar-service.php`) buscan los valores en este orden:
1. Meta del pedido `_shipping_ca_floor` (checkout clásico)
2. Meta del pedido `correoargentino/ca_floor` (checkout blocks)
3. Fallback a datos del shipping data

---

## 8. Cotizador de envío (Shortcode)

Permite al cliente consultar las tarifas de envío desde la página de producto, sin necesidad de añadir al carrito.

### Uso

```
[correoargentino_cotizador]
```

Si se coloca dentro de un template de producto, detecta automáticamente el `product_id`. También acepta:

```
[correoargentino_cotizador product_id="123"]
```

### Flujo

```
1. El cliente ingresa su CP (4 dígitos) → clic en "Calcular"
2. JS envía AJAX → action: ca_quote_shipping
3. PHP obtiene peso/dimensiones del producto
4. Llama a la API de Correo Argentino (getRates) para tipo D y S
5. Devuelve las tarifas disponibles con precio y plazo estimado
6. JS renderiza los resultados en una lista
```

### Archivos involucrados

| Archivo | Rol |
|---|---|
| `Classes/correoargentino-shortcode-calculator.php` | Clase PHP: shortcode + AJAX handler |
| `js/ca-calculator.js` | Frontend: formulario + fetch + render |
| `css/ca-calculator.css` | Estilos del widget cotizador |

### Soporte para variaciones

Si el producto tiene variaciones, toma el peso y dimensiones del producto padre. Una mejora futura puede detectar la variación seleccionada.

---

## 9. Importación automática de pedidos

### Cuándo se importa

Configurable desde **WooCommerce → Ajustes → Envío → Correo Argentino → ¿Cuándo importar?**

| Opción | Cuándo |
|--------|--------|
| `completed` | Solo al pasar a "Completado" |
| `processing` | Solo al pasar a "Procesando" |
| `both` (default) | En el primero que ocurra |

La importación es **idempotente**: si el pedido ya tiene un número de tracking/referencia, no se reimporta.

### Qué hace la importación (`ca_import_order`)

```
ca_import_order($order_id, $context)
  │
  ├── Verifica que el pedido exista
  ├── Verifica que no tenga ya CA_TRACKING_NUMBER (idempotencia)
  ├── Utils::shouldProcessOrder() → verifica que el servicio del pedido coincida con el activo
  └── CorreoArgentinoServiceFactory::get()->registerOrder($order_id)
        → POST /shipping/import con datos del pedido:
          - Remitente: datos del negocio configurados en el plugin
          - Destinatario: datos de facturación/envío del cliente
          - Envío: tipo (D/S), dimensiones, peso, CP, valor declarado
        → Si OK (HTTP 200): guarda CA_TRACKING_NUMBER en el pedido
        → Si error: guarda CA_ORDER_API_ERROR en el pedido y loguea
```

### Procesamiento manual

Desde el menú **Correo Argentino → Pedidos** en el admin, se pueden importar pedidos manualmente en bulk (hasta 10 a la vez).

---

## 8. Impresión de etiqueta / comprobante

### Acceso

En cada pedido con Correo Argentino: metabox lateral → botón **"Imprimir etiqueta"**.

Requiere: `manage_woocommerce` + nonce válido.

### Para MiCorreo (servicio actual)

La API de MiCorreo **no expone endpoint de etiqueta/rótulo** en esta integración. El plugin genera un **comprobante imprimible en HTML** que incluye:

- Datos del remitente (configurados en el plugin)
- Datos del destinatario (cliente)
- Si fue a sucursal: nombre y CP de la sucursal
- Lista de productos del pedido
- Número de referencia

Al abrir el comprobante, el navegador dispara automáticamente el diálogo de impresión. El usuario puede elegir "Guardar como PDF".

### Para Paq.Ar (si se cambia de servicio en el futuro)

Llama al endpoint `POST /labels` con el tracking number → intenta decodificar la respuesta como PDF base64 → devuelve `Content-Type: application/pdf`.

---

## 9. Envío gratis

Configurable **por instancia** del método de envío (en la configuración de la zona de envío).

### Cómo funciona

- Si el subtotal del carrito ≥ umbral → el costo de envío se fuerza a $0.
- La etiqueta del método cambia a "Correo Argentino [tipo] - Envío gratuito".
- Se muestran mensajes informativos en carrito y checkout indicando cuánto falta para el envío gratis.

### Campo en el pedido

El item de envío guarda en metadatos:
- `is_free_shipping`: true/false
- `original_cost`: costo real antes del descuento
- `free_shipping_threshold`: umbral configurado

---

## 10. Panel de administración

### Menú: Correo Argentino

| Submenú | URL | Contenido |
|---------|-----|-----------|
| Correo Argentino | `/wp-admin/?page=correoargentino-orders` | Tabla de pedidos importados con estado y tracking |
| Conexión API | WC Settings → Envío → Correo Argentino | Formulario de conexión a MiCorreo / Paq.Ar |
| Datos comerciales | WC Settings → Envío → Correo Argentino → form=business | Dirección y datos del negocio |

### Metabox en cada pedido

Muestra:
- Referencia/tracking number (con link para Paq.Ar)
- Estado de importación
- Botón "Imprimir etiqueta" (si hay tracking)
- Botón "Cancelar" (solo Paq.Ar)

### Configuración del método de envío (por zona)

En cada instancia del método (WC → Ajustes → Envío → zona → Correo Argentino):

| Campo | Descripción |
|-------|-------------|
| Título | Nombre que ve el cliente |
| Tipo de servicio | Clásico (C) o Expreso (E) |
| Método de envío | Domicilio (D) o Sucursal (S) |
| Umbral envío gratis | Monto mínimo para envío gratis ($0 = desactivado) |

---

## 11. Constantes y opciones de la base de datos

### Opciones globales (wp_options)

| Opción | Descripción |
|--------|-------------|
| `woocommerce_correoargentino_shipping_method_is_connected` | 1 = conectado |
| `woocommerce_correoargentino_shipping_method_service_type` | `miCorreo` o `paq.ar` |
| `woocommerce_correoargentino_shipping_method_use_rates` | 1 = cotizador activo |
| `woocommerce_correoargentino_shipping_method_import_trigger` | `completed`, `processing` o `both` |
| `woocommerce_correoargentino_shipping_method_credentials` | Serializado: auth_hash, access_token, expire |
| `woocommerce_correoargentino_shipping_method_settings` | Serializado: datos del negocio (nombre, dirección, CP, etc.) |
| `woocommerce_correoargentino_shipping_method_business_details_filled` | 1 = configurado |

### Claves de sesión WooCommerce (por compra)

| Clave | Descripción |
|-------|-------------|
| `_correoargentino_chosen_branch` | ID de la sucursal elegida |
| `_correoargentino_chosen_branch_name` | Nombre de la sucursal |
| `_correoargentino_chosen_branch_zip_code` | CP de la sucursal |
| `_correoargentino_chosen_branch_city` | Ciudad de la sucursal |
| `_correoargentino_chosen_branch_state` | Provincia de la sucursal |
| `_correoargentino_chosen_branch_street_name` | Calle de la sucursal |
| `_correoargentino_chosen_branch_street_number` | Número de la sucursal |
| `_correoargentino_chosen_province_code` | Código de provincia seleccionada |
| `_correoargentino_chosen_service_type` | Servicio activo al momento del pedido |
| `_correoargentino_chosen_product_type` | CP o EP |
| `rateList_{instance_id}` | Caché de tarifas por instancia |

---

## 14. Bugs corregidos en v3.0.4–3.0.5

| Bug | Síntoma | Fix |
|-----|---------|-----|
| `TypeError: string * int` (PHP 8) | El checkout crasheaba si algún producto no tenía peso cargado | Casteo `(float)` y `(int)` antes de multiplicar |
| Dimensiones en 0 | La API respondía sin tarifas → sin métodos de envío → checkout bloqueado | `getDimensions()` usa mínimos (1g, 10cm) y respeta la unidad de la tienda |
| `wp_send_json` en hook de carrito | El checkout quedaba cargando infinitamente | Desactivado `update_free_shipping_messages` del hook `woocommerce_cart_updated` |
| `select2` daba 404 | El selector de sucursal no funcionaba | Se usa el `selectWoo` nativo de WooCommerce |
| Bug de zona horaria en el token | El token se renovaba 3 veces más de lo necesario → fallos intermitentes | `isValidToken()` interpreta la fecha en hora de Argentina (UTC-3) |
| `session_start()` duplicado | Conflicto de sesión durante el checkout | Eliminado del archivo de la clase de envío |
| `Class not found` en AJAX | El checkout quedaba cargando infinitamente | Cargador global `ca_ensure_shipping_method_class_loaded()` en `woocommerce_init` |
| `die()` si WooCommerce no está | Pantalla blanca en el admin | Reemplazado por `admin_notice` + `return` |
| HPOS no declarado | WooCommerce marcaba el plugin como "incompatible" | Declaración en `before_woocommerce_init` |
| Select2 huérfano al cambiar método | El dropdown flotaba arriba de la página (posición 0,0) | Destruir select2 antes de `update_checkout` con clases específicas |
| Provincia desaparece al alternar envío | `.select2-container--open` cleanup destruía el select nativo | Restringir limpieza solo a selectores del plugin |
| Campos de dirección confusos | Un solo campo "Dirección" para calle+número+piso | Separar en 4 campos: Calle, Altura, Piso, Depto |

---

*Documentación generada el 2 de junio de 2026. Plugin versión 3.0.5.*
