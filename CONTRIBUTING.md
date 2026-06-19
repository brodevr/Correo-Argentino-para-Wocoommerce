# 🤝 Guía de Contribuciones

¡Gracias por tu interés en contribuir a **Correo Argentino para WooCommerce**! Este documento te guiará en el proceso de contribución.

## 📋 Tabla de Contenidos

- [Tipos de Contribuciones](#tipos-de-contribuciones)
- [Proceso de Contribución](#proceso-de-contribución)
- [Estándares de Código](#estándares-de-código)
- [Commits y Pull Requests](#commits-y-pull-requests)
- [Testing](#testing)
- [Documentación](#documentación)
- [Código de Conducta](#código-de-conducta)

---

## 🎯 Tipos de Contribuciones

### 1. 🐛 Reportar Bugs

Un buen reporte de bug incluye:

- **Descripción clara** del problema
- **Pasos para reproducir** exactos
- **Comportamiento esperado** vs actual
- **Información del entorno**:
  - WordPress versión
  - WooCommerce versión
  - PHP versión
  - Otros plugins activos
- **Logs** de debug (si aplica)
- **Screenshots** o video (si es visual)

**Ejemplo de buen reporte:**
```
Título: El selector de sucursal no aparece en checkout de bloques

Descripción:
Al usar el bloque de checkout de WooCommerce Blocks, el selector 
de provincia y sucursal no se muestra cuando se selecciona un 
método de envío de tipo "sucursal".

Pasos:
1. Activa WooCommerce Blocks
2. Crea una página con el bloque de checkout
3. Selecciona un método de envío a sucursal
4. El selector no aparece

Esperado: Debería mostrarse el selector de provincia

Actual: No se muestra el selector

Entorno:
- WordPress 6.2
- WooCommerce 8.0
- PHP 8.1
- Otros plugins: Yoast SEO
```

### 2. ✨ Sugerir Mejoras

Proporciona:

- **Descripción del problema** que resuelve
- **Solución propuesta** detallada
- **Ejemplos de uso** si aplica
- **Beneficios esperados**
- **Posibles desventajas** o trade-offs

### 3. 📝 Documentación

Mejorar la documentación es muy valioso:

- Corregir errores tipográficos
- Aclarar instrucciones confusas
- Agregar ejemplos
- Traducir a otros idiomas
- Crear guías paso a paso

### 4. 💻 Código

Implementar:

- Correcciones de bugs
- Nuevas funcionalidades
- Optimizaciones de performance
- Mejoras de UX
- Tests

---

## 🔄 Proceso de Contribución

### Paso 1: Preparar el Entorno

```bash
# 1. Fork el repositorio desde GitHub
# 2. Clona tu fork
git clone https://github.com/tu-usuario/correo-argentino-para-wocoommerce.git
cd correo-argentino-para-wocoommerce

# 3. Agrega el upstream
git remote add upstream https://github.com/brodevr/correo-argentino-para-wocoommerce.git

# 4. Instala dependencias
composer install
npm install
```

### Paso 2: Crear una Rama

```bash
# Actualiza desde upstream
git fetch upstream
git checkout upstream/main

# Crea tu rama con nombre descriptivo
git checkout -b feature/tu-funcionalidad
# o para bugs:
git checkout -b fix/descripcion-del-bug
```

**Nombres de rama recomendados:**
- `feature/nueva-funcionalidad`
- `fix/descripcion-bug`
- `docs/mejora-documentacion`
- `refactor/nombre-componente`
- `test/cobertura-xyz`

### Paso 3: Implementar Cambios

1. **Haz cambios pequeños y enfocados**
   - Una funcionalidad por rama
   - Commits atómicos (un cambio lógico por commit)

2. **Sigue los estándares de código** (ver [Estándares de Código](#estándares-de-código))

3. **Prueba localmente**
   ```bash
   composer test
   composer lint
   npm run build
   ```

4. **Escribe tests** si aplica
   ```bash
   # Ver sección [Testing](#testing)
   ```

5. **Actualiza la documentación**
   - README si hay cambios de usuario
   - CHANGELOG.md
   - Archivos de docs si aplica

### Paso 4: Hacer Commits

```bash
# Agrega tus cambios
git add archivo1.php archivo2.js

# Commit con mensaje descriptivo
git commit -m "feat: agregar filtro por rango de precios"
```

**Formato de mensaje de commit:**
```
<tipo>(<alcance>): <descripción>

<cuerpo opcional>

<footer opcional>
```

**Tipos de commit:**
- `feat`: Nueva funcionalidad
- `fix`: Corrección de bug
- `docs`: Cambios de documentación
- `style`: Cambios de formato (no afectan funcionalidad)
- `refactor`: Refactorización sin cambios de funcionalidad
- `perf`: Mejoras de performance
- `test`: Agregar o modificar tests

**Ejemplos:**
```bash
git commit -m "feat(free-shipping): agregar validación de zona geográfica"
git commit -m "fix(blocks): resolver selector de sucursal no visible"
git commit -m "docs(readme): aclarar instrucciones de instalación"
git commit -m "refactor(api): extraer lógica de validación"
git commit -m "perf(logging): reducir escrituras en disco"
git commit -m "test(shipping): agregar tests para envío gratuito"
```

### Paso 5: Hacer Push

```bash
# Push a tu rama
git push origin feature/tu-funcionalidad
```

### Paso 6: Crear Pull Request

1. Ve a GitHub y crea un Pull Request
2. **Título claro y descriptivo**
3. **Descripción detallada** incluyendo:
   - Qué cambios hace
   - Por qué se hacen estos cambios
   - Cómo testearlo
   - Rompimiento de cambios (si aplica)
4. **Enlaza los issues** relevantes (`Fixes #123`)
5. **Solicita reviewers** si aplica

**Template de PR:**
```markdown
## Descripción
Describe brevemente los cambios principales.

## Tipo de Cambio
- [ ] Bug fix (corrección sin romper cambios)
- [ ] Nueva funcionalidad (sin romper cambios)
- [ ] Cambio que rompe compatibilidad (fix o feature)
- [ ] Actualización de documentación

## Testing
- [ ] Testeado localmente
- [ ] Agregados tests si aplica
- [ ] Documentación actualizada

## Checklist
- [ ] Código sigue los estándares del proyecto
- [ ] Documentación actualizada
- [ ] Changelog actualizado
- [ ] Sin variables sin usar
- [ ] Compatible con versiones soportadas

## Cómo Testear
Describe los pasos para testear los cambios:
1. ...
2. ...
3. ...

## Screenshots (si aplica)
Adjunta capturas de pantalla si hay cambios visuales.

## Issues Relacionados
Fixes #123
Related to #456
```

---

## 🏗️ Estándares de Código

### PHP

**Seguimos [PSR-12](https://www.php-fig.org/psr/psr-12/):**

```php
<?php
// Namespaces (si aplica)
namespace CorreoArgentino\Service;

// Clases con PascalCase
class MiCorreoService
{
    // Propiedades con $camelCase
    private $apiKey;
    
    // Métodos con camelCase
    public function getShippingRates($package)
    {
        // Código indentado con espacios (4)
        $rates = [];
        
        // Control de flujo con espacios
        if ($package['destination']['country'] === 'AR') {
            $rates = $this->calculateRates($package);
        }
        
        return $rates;
    }
}
```

**Linting:**
```bash
# Ejecutar PHP Codesniffer
composer lint

# O directamente
./vendor/bin/phpcs --standard=PSR12 Classes/ Service/
```

### JavaScript

**Usamos ES6+ con compatibilidad:**

```javascript
// Nombres en camelCase
const apiKey = process.env.API_KEY;

// Arrow functions cuando sea apropiado
const formatAddress = (address) => {
  return `${address.street}, ${address.city}`;
};

// Const por defecto, let si necesita reasignación
const maxRetries = 3;
let currentAttempt = 0;

// Comentarios claros para lógica compleja
// Observa cambios en el selector de método de envío
const observer = new MutationObserver(() => {
  // ...
});

// Exporta/importa modules
export { formatAddress };
```

**Linting:**
```bash
# ESLint
npm run lint

# Fix automático
npm run lint:fix
```

### CSS

**Usamos [BEM Methodology](https://getbem.com/):**

```css
/* Bloque */
.ca-shipping-selector { }

/* Elemento */
.ca-shipping-selector__label { }
.ca-shipping-selector__option { }

/* Modificador */
.ca-shipping-selector--active { }
.ca-shipping-selector__option--selected { }

/* Estructura completa */
.ca-free-shipping-message {
  padding: 1rem;
  background: #f0f0f0;
  
  &__amount {
    font-weight: bold;
    color: #333;
  }
  
  &__progress-bar {
    height: 4px;
    background: #ddd;
    margin: 0.5rem 0;
  }
  
  &__progress-bar--filled {
    background: #4CAF50;
  }
}
```

---

## ✍️ Commits y Pull Requests

### Mensajes de Commit Claros

✅ **Bien:**
```
feat: agregar validación de código postal
fix: resolver error en cálculo de peso
docs: mejorar instrucciones de instalación
perf: optimizar query de órdenes
```

❌ **Mal:**
```
cambios
arreglado
wip
actualizado
```

### Pull Request Etiquetas

Usa labels en GitHub:
- `bug` - Bug fix
- `feature` - Nueva funcionalidad
- `enhancement` - Mejora
- `documentation` - Documentación
- `help wanted` - Necesita ayuda
- `good first issue` - Bueno para principiantes

---

## 🧪 Testing

### Escribir Tests PHP

```php
<?php

namespace CorreoArgentino\Tests;

use PHPUnit\Framework\TestCase;
use CorreoArgentino\Service\MiCorreoService;

class MiCorreoServiceTest extends TestCase
{
    private $service;
    
    protected function setUp(): void
    {
        $this->service = new MiCorreoService();
    }
    
    public function testCalculateRatesWithValidPackage(): void
    {
        $package = [
            'destination' => ['country' => 'AR'],
            'contents' => [
                ['qty' => 1, 'data' => ['weight' => '1.5']]
            ]
        ];
        
        $rates = $this->service->getShippingRates($package);
        
        $this->assertNotEmpty($rates);
        $this->assertIsArray($rates);
    }
}
```

### Ejecutar Tests

```bash
# Todos los tests
composer test

# Tests específicos
composer test -- --filter testCalculateRates

# Con cobertura
composer test -- --coverage-html=coverage
```

### Cobertura Mínima

- Mínimo 70% para nuevas funcionalidades
- Mínimo 85% para funcionalidades críticas
- Todos los paths de error deben estar cubiertos

---

## 📚 Documentación

### Actualizar CHANGELOG.md

```markdown
## [3.0.4] - 2025-06-20

### Added
- Nueva validación de código postal
- Soporte para envíos a través de Correo Urgente

### Fixed
- Error en cálculo de envío gratuito con descuentos
- Mensaje no se actualiza en tiempo real

### Changed
- Mejorada UX del selector de sucursal

### Security
- Escapado correctamente de variables de usuario
```

### Documentar Funciones

```php
/**
 * Calcula las tarifas de envío para un paquete.
 *
 * @param array $package {
 *     Datos del paquete.
 *     
 *     @type array $destination {
 *         Destino del envío.
 *         
 *         @type string $country Código de país (ej: 'AR')
 *         @type string $state Provincia/Estado
 *         @type string $postcode Código postal
 *     }
 *     @type array $contents Array de productos
 * }
 *
 * @return array Array de tarifas con estructura:
 *         [
 *             'rate_id' => 'correo_argentino:micorreo',
 *             'label' => 'MiCorreo',
 *             'cost' => 1500,
 *         ]
 *
 * @throws \Exception Si no puede conectar a la API.
 */
public function getShippingRates(array $package): array
{
    // ...
}
```

---

## 📋 Código de Conducta

### Esperamos de todos:

✅ **Sé Respetuoso**
- Respeta opiniones diferentes
- No uses lenguaje ofensivo o discriminatorio
- Sé educado en tus respuestas

✅ **Sé Constructivo**
- Proporciona feedback útil
- Ayuda a otros a mejorar
- Admite tus errores

✅ **Sé Colaborativo**
- Trabaja bien con otros
- Comparte conocimiento
- Celebra logros ajenos

❌ **No Hagas**
- Acoso de ningún tipo
- Discriminación
- Spam o autopromoción
- Doxxing

### Violaciones

Si alguien viola el código de conducta:
1. Reporta a los mantenedores
2. Proporciona detalles específicos
3. Se tomará acción apropiad

---

## 🚀 Proceso de Review

### Qué Esperamos en los Reviews

1. **Código Funcional**
   - Implementa correctamente la funcionalidad
   - No introduce bugs
   - Pasa todos los tests

2. **Código Limpio**
   - Sigue estándares
   - Sin código muerto
   - Bien nombrado

3. **Performance**
   - Sin regresos de performance
   - Optimizaciones si aplica
   - Cuidado con loops anidados

4. **Seguridad**
   - Entrada validada
   - Salida escapada
   - Sin vulnerabilidades OWASP

5. **Documentación**
   - README actualizado
   - Código documentado
   - CHANGELOG actualizado

---

## 📞 Necesitas Ayuda?

- **Para reportar bugs**: [GitHub Issues](https://github.com/brodevr/correo-argentino-para-wocoommerce/issues)
- **Para preguntas**: [GitHub Discussions](https://github.com/brodevr/correo-argentino-para-wocoommerce/discussions)
- **Para chats**: Directamente a [@brodevr](https://github.com/brodevr)

---

## ❤️ Gracias por Contribuir!

Cada contribución, sin importar cuán pequeña, ayuda a hacer este proyecto mejor. ¡Gracias!

---

**Última actualización:** Junio 2025
