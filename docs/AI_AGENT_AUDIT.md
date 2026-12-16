# Auditoría e informe de integración — Agente IA en el sistema de facturación

**Fecha:** 2026-12-16 · **Fase:** FASE 1–9 completadas · **Estado:** ✅ Implementado y verificado (ver §17–§18)
**Método:** inspección directa del código original (lectura de archivos, greps y ejecución del sistema en local). **La auditoría (FASE 1) no modificó archivos funcionales; la implementación se hizo en FASE 2–8 con aprobación por fase.**

---

## 1. Resumen ejecutivo

El proyecto es un sistema de facturación de ferretería con:

- **Backend:** Laravel 12 + PHP 8.3 + MariaDB, API REST bajo `/backapi/api` (Sanctum + middleware `role:`).
- **Frontend:** SPA React 18 + Vite 6 + Tailwind CSS v4 (compilada en la raíz del repo).
- **Motor de IA previsto:** llama.cpp con API compatible OpenAI (`http://127.0.0.1:8080/v1/chat/completions`), aún no conectado.

**Hallazgos que condicionan el diseño del agente:**

1. **La fórmula de precios vive solo en el frontend** (`frontend/src/lib/format.js` + `lib/items.js`). El backend **no valida precios**: `InvoiceController::store()` confía en el `unit_price` que manda el navegador. El agente debe calcular precios **en PHP** y **revalidarlos antes de confirmar**.
2. **No existe capa de servicios:** toda la lógica comercial está en controladores. No hay `app/Services`, ni Policies, ni eventos/observadores.
3. **El stock nunca se mueve:** `products.stock` solo se edita manualmente; no hay descuentos por venta, ni tablas de movimientos. `consultar_stock` será informativo.
4. **No existe el concepto "borrador de venta"**: lo más parecido es `quotes` (presupuestos), pero **son registros comerciales visibles** en los listados del vendedor/admin — mezclar borradores del agente ahí contaminaría el negocio. Se proponen tablas propias `agent_*`.
5. **No hay throttle/rate-limiting** en ninguna ruta, ni tests de negocio (solo los `ExampleTest` del skeleton).

---

## 2. Arquitectura actual

### 2.1 Estructura del repo

```
/
├── index.html + assets/          # SPA compilada (build de frontend/)
├── router.php                    # servidor local PHP (creado en entorno de dev, no forma parte del repo original)
├── frontend/                     # FUENTE React + Vite + Tailwind v4
├── database/ferreteria.sql       # dump de la BD de negocio
├── backapi/                      # API Laravel 12
│   ├── app/Http/Controllers/     # 10 controladores (toda la lógica comercial)
│   ├── app/Http/Middleware/CheckRole.php
│   ├── app/Models/               # 10 modelos Eloquent
│   ├── app/Providers/AppServiceProvider.php
│   ├── bootstrap/app.php         # registro de alias de middleware 'role'
│   ├── routes/api.php            # rutas + control de roles
│   ├── database/migrations/      # 30 migraciones
│   ├── tests/                    # solo ExampleTest (Unit + Feature)
│   └── phpunit.xml               # tests con sqlite :memory:
└── docs/                         # (inexistente — se crea con este informe)
```

### 2.2 Backend — rutas y controladores (`backapi/routes/api.php`)

| Grupo de rutas | Middleware | Controlador |
|---|---|---|
| `POST /login`, `POST /logout`, `GET /user` | público / `auth:sanctum` | `AuthController` |
| `users` apiResource | `auth:sanctum` + `role:admin` | `UserController` |
| `GET/POST/PUT/DELETE /products` (+ `bulk`, `image-base64`) | `auth:sanctum`; escritura `role:admin` | `ProductController` |
| `currencies` apiResource | `auth:sanctum` | `CurrencyController` |
| `invoices` (CRUD + `anular` + `autorizar-anulacion`) | `auth:sanctum` + `role:admin,vendedor` | `InvoiceController` |
| `cuenta-corriente/*` | `role:admin` (o `/mia` para vendedor) | `AccountController` |
| `clients` (GET/POST/PUT + `seller` assignment) | `auth:sanctum` + `role:admin,vendedor,deposito` | `ClientController` |
| `quotes` (CRUD) | `auth:sanctum` + `role:admin,vendedor,deposito` | `QuoteController` |

- **Autenticación:** Sanctum con token Bearer (`personal_access_tokens`), creado en `AuthController::login` (líneas 12-31).
- **Autorización:** middleware alias `role` → `CheckRole` (`app/Http/Middleware/CheckRole.php:15-24`), registrado en `bootstrap/app.php:14-18`. **No hay Policies ni Gates.**
- **Roles reales** (validados en `UserController`): `admin`, `vendedor`, `deposito`, `cliente`, `distribuidor`.
- **CORS:** `config/cors.php` → `paths: ['api/*','backapi/*',…]`, `allowed_origins: ['*']`, `supports_credentials: true` (combinación inválida según spec CORS, pero es el comportamiento existente: **no tocar**; el agente será same-origin vía `/backapi`).
- **Sin throttling** en ninguna ruta.

### 2.3 Frontend (`frontend/`)

- **Router:** `react-router-dom` v6 declarativo; árbol completo en `src/App.jsx:30-133`.
  - `/login` → `Login` (sin Layout).
  - Ruta padre `ProtectedRoute roles=['admin','vendedor']` + `Layout` → `/admin/*` (Products, InvoiceForm, InvoicesList, QuotesList, Clients, Currencies, Users, CuentaCorriente, ClientAssignment) y `/vendedor/*` (facturación, facturas, presupuestos, clientes, cuenta corriente, mis-clientes).
  - Ruta padre `roles=['deposito']` + `Layout` → `/deposito/presupuestos*`.
  - `/client` → `ClientCatalog` (cliente/distribuidor, **sin Layout**).
- **Auth:** `src/context/AuthContext.jsx` (token en `localStorage['ferreteria_token']`), `src/api/client.js` (axios, `API_BASE='/backapi/api'`, header `Accept: application/json`, interceptor 401 → `/login`).
- **Componentes reutilizables:** `Layout` (sidebar `bg-slate-900`), `Modal` (`fixed inset-0 z-50 bg-black/40`), `ProtectedRoute`, `ClientSection`, `ProductsPanel`, `ItemsTable`, `PrintableDoc`, `ClientTypeBadge`. **No hay sistema de toasts** (el patrón de feedback son banners inline `bg-red-50`/`bg-green-50` y `window.confirm`).
- **Estilos:** Tailwind **v4** CSS-first (`@import "tailwindcss"` en `src/index.css`, sin `tailwind.config.js`). Acento `green-600/700`, texto `slate-*`. Iconos: `lucide-react`. Idioma: español rioplatense.
- **Impresión:** `src/index.css:17-54` oculta todo lo que no esté en `#print-area` → un chat flotante quedará oculto al imprimir (deseable).
- **Dependencias:** react 18.3.1, react-router-dom 6.30.6, axios 1.20.0, tailwindcss 4.3.3, lucide-react, jspdf. **No hay librerías de forms/toasts/state-manager.**
- **Mount point para el chat:** no existe layout global único. Opciones: `src/main.jsx` (cubre todas las rutas, tiene acceso a `AuthProvider` — **recomendado**), `src/App.jsx` (envolviendo `<Routes>`), o `components/Layout.jsx` (solo admin/vendedor/deposito).

### 2.4 Servido local (entorno de trabajo actual)

- API + SPA en `http://127.0.0.1:8080` vía `php -S … router.php` (creado durante el setup local; en VPS va Apache con `.htaccess`).
- **Conflicto de puertos a considerar:** llama.cpp usa `127.0.0.1:8080` por defecto = mismo puerto que el SPA en local. En el VPS (Apache :80) no hay conflicto. Localmente habrá que usar otro puerto para llama.cpp o desactivar el agente (`AGENT_ENABLED=false`).
- PHP 8.3.6 en local vs `composer.lock` que exige ≥8.4 → `composer install` requiere `--ignore-platform-req=php` (funciona, verificado).

---

## 3. Modelo de datos relevante

### 3.1 Tablas de negocio (según migraciones)

**`clients`** — `id`, `name` (NOT NULL), `phone`, `email`, `address` (nullable), `active` (bool, default true), `type` (`regular|distribuidor`, default `regular`), `seller_id` (FK users, nullable), `assigned_by`/`assigned_at` (auditoría de asignación).
> **No existe columna de documento (CUIT/DNI/NIF).** Los identificadores disponibles para `buscar_cliente` son: **nombre, teléfono, email**. El prompt del agente debe contemplarlo.

**`products`** — `id`, `name`, `description`, `code` (**UNIQUE**), `price` (decimal 15,2 — **derivado**: `precio_lista*(1+impuesto/100)`), `precio_lista` (default 0), `impuesto` (% , default 0, puede ser negativo), `profit_margin` (default 0), `currency_id` (FK NOT NULL), `stock` (integer, default 0), `image_url`, `distribuidor_discount_enabled` (bool), `distribuidor_discount_percent` (0-100), `distribuidor_only` (**legacy**), `visibility` (`all|distribuidor_only|regular_only`, default `regular_only`).

**`currencies`** — `id`, `name`, `symbol`, `rate` (decimal 15,4), `factor` (% adicional de precio de venta, default 0).

**`invoices`** — `id`, `client_id` (nullable, snapshot funciona sin él), `client_name` (NOT NULL, snapshot), `client_phone`, `client_email`, `client_type` (snapshot `regular|distribuidor`), `seller_id` (NOT NULL, cascade), `payment_method` (`efectivo|cheque|transferencia|credito`, default `efectivo`), `subtotal`, `tax_rate` (default **21**), `tax_amount`, `total`, `notes`, `modification_reason`, **`void_status` (`vigente|pendiente|anulada`, default `vigente`)** + `void_reason`, `void_requested_by/at`, `void_authorized_by/at`.
> **No hay `status` de negocio ni soft deletes** (el `destroy()` borra físicamente).

**`invoice_items`** — `invoice_id` (cascade), `product_id` (nullable → `set null`), `product_name` (snapshot), `product_code`, `quantity` (default 1), `unit_price`, `base_unit_price` (nullable), `price_adjust_percent` (default 0, firmado), `total_price`, `notes`.
> Precio final = `round(base_unit_price * (1 + price_adjust_percent/100), 2)` → `InvoiceController::itemPrices()` (líneas 354-365).

**`quotes`** (presupuestos) — igual que invoices pero: `tax_rate` default **0**, **`estado` enum (`pendiente|aceptado|rechazado|vencido`)**, `sin_precios` (bool, se activa para rol `deposito`), `valid_until` (default +15 días), `payment_method` default `efectivo`.
> **No hay máquina de estados real:** el cliente envía cualquier `estado`; nadie cambia `valid_until` a `vencido` automáticamente (no hay comandos programados).

**`payments`** / **`seller_accounts`** — pagos a cuenta de vendedores (`void_status vigente|anulada`, `commission_adjustment`) y saldo inicial. Fórmula de cuenta corriente en `AccountController::accountSummary()` (líneas 173-194):
`balance = saldo_inicial + Σboletas vigentes − comisión (invoiced × commission_rate% + ajustes) − Σpagos vigentes`.

**`users`** — `role` (default `cliente`), `commission_rate` (decimal 5,2, default 0), `password` hashed.

### 3.2 Modelos Eloquent (`backapi/app/Models/`)

`User` (HasApiTokens; relación `clients()`), `Client` (`isDistribuidor()`, `invoices()`, `seller()`), `Product` (`currency()`; casts boolean/float), `Currency` (`products()`), `Invoice` (`client()`, `seller()`, `items()`, `voidRequestedBy()`, `voidAuthorizedBy()`), `InvoiceItem` (`invoice()`, `product()`), `Quote` (`client()`, `seller()`, `items()`; `$attributes estado='pendiente'`), `QuoteItem`, `Payment` (único scope del proyecto: `scopeVigentes()`), `SellerAccount`.

**Sin** accessores/mutadores, **sin** constants de estado, **sin** soft deletes, **sin** scopes globales, **sin** eventos/observadores.

### 3.3 Inventario

`products.stock` **es el único mecanismo y nunca se descuenta**: grep de `decrement|increment` en `backapi/app` → **0 resultados**. Solo cambia en `ProductController::store/update/bulkUpdate`, importación CSV y seeder. `InvoiceController`/`QuoteController` **no tocan `Product`**. No hay tablas de movimientos de stock.

---

## 4. Flujo de facturación actual (el que el agente debe reutilizar)

### 4.1 UI → API (`frontend/src/pages/InvoiceForm.jsx`)

1. Selección de cliente (`ClientSection`) + productos (`ProductsPanel`) + monedas (`GET /currencies`).
2. Al agregar un producto (`lib/items.js:4-28`):
   ```
   base  = round2( precio_lista × (1 + impuesto/100) × rate )          // costoBase
   ajuste = distribuidor_discount_percent  si (cliente distribuidor && descuento habilitado)
            profit_margin                   si no                        // defaultAdjustPercent
   unit_price = round2( base × (1 + ajuste/100) )
   ```
3. El usuario puede editar cantidades, `price_adjust_percent` y precios manualmente (`ItemsTable`).
4. Payload (`buildPayload`, líneas 271-292): `client_id, client_name, client_phone, client_email, payment_method, tax_rate (default 0), notes, seller_id, items[]`.
5. `POST /invoices` → **no hay paso de confirmación** (clic directo en "Guardar Factura").

### 4.2 Backend (`InvoiceController::store`, líneas 105-189)

1. Validación de reglas (líneas 107-126): `quantity` **entero ≥ 1**, `unit_price` numérico ≥ 0, `product_id` existe, `payment_method` en enum, etc.
2. Resolución de `client_type` snapshot desde `Client` (líneas 128-135).
3. `DB::transaction`:
   - Totales: `subtotal = Σ(qty × unit_price)`; `tax_amount = subtotal × tax_rate/100` (default **21** si no viene `tax_rate`); `total = subtotal + tax_amount`.
   - `seller_id` = usuario actual, salvo admin que puede facturar a nombre de un vendedor (`seller_id` explícito, líneas 150-153).
   - `Invoice::create` + `InvoiceItem::create` por ítem (con `base_unit_price` y `price_adjust_percent`).
4. **No** valida precios contra `products`, **no** valida stock, **no** descuenta stock.

### 4.3 Anulación en 2 pasos (auditoría existente)

`POST /invoices/{id}/anular` (vendedor dueño o admin, `void_reason` obligatorio) → `void_status='pendiente'`; `POST /invoices/{id}/autorizar-anulacion` (solo admin) → `void_status='anulada'` (deja de computar en cuenta corriente). **El agente no participa en este flujo.**

### 4.4 Presupuestos (`QuoteController`)

Mismo patrón que facturas (transacción, `itemPrices`, snapshot). Sirven como "guardar para después" en la UI (`QuotesList` → botón "Facturar" → `InvoiceForm?quote=id` que **recalcula precios vigentes**). Útil como referencia del flujo "borrador → factura", pero **no se usarán como borradores del agente** (riesgo R12).

---

## 5. Reglas de precios, descuentos e impuestos (verificadas)

### 5.1 Fórmulas existentes (fuente de verdad: `frontend/src/lib/format.js`)

| Función | Fórmula | Uso real |
|---|---|---|
| `costoBase` (línea 45) | `precio_lista × (1+impuesto/100) × rate` | **base de los ítems de factura/presupuesto** (`lib/items.js:5`) |
| `defaultAdjustPercent` (línea 62) | `distribuidor_discount_percent` si distribuidor con descuento habilitado; si no `profit_margin` | **ajuste de los ítems** (`lib/items.js:6`) |
| `unitPriceFor` (línea 27) | `precio_lista × (1+impuesto/100) × (1+factor/100) × (1+profit_margin/100) × rate` (o variante distribuidor sin `factor` ni `profit_margin`) | preview en `ProductsPanel`/`ItemsEditor` |
| `catalogPrice` (línea 77) | `unitPriceFor` redondeado **hacia arriba a 0,5** para clientes regulares | solo catálogo `ClientCatalog` |

> **Inconsistencia existente (documentar, no corregir en FASE 1):** el panel de productos **muestra** `unitPriceFor` (incluye `factor`), pero el ítem que se envía al backend usa `costoBase + adjust` (sin `factor`). El agente debe replicar **la fórmula del ítem** (`costoBase + defaultAdjustPercent + round2`) porque es la que llega a `POST /invoices`, y ofrecer el mismo precio que vería el usuario en el formulario.

### 5.2 Impuestos

- Ítem: `unit_price` ya incluye `impuesto` de producto (vía `costoBase`).
- Documento: `tax_rate` lo elige el usuario en el form (**default 0** en `InvoiceForm.jsx:35`); el backend aplica `tax_rate` default **21** solo si el campo no viene. El agente debe usar **default 0** (igual que la UI) y permitir que el usuario lo indique.

### 5.3 Backend

`InvoiceController::itemPrices()` (líneas 354-365): `unit = round(base × (1 + pct/100), 2)` — **revalida/reescribe** el precio final a partir de `base_unit_price` + `price_adjust_percent`, pero **acepta cualquier `base` que mande el cliente**. Es el punto donde el agente debe inyectar su propio cálculo de `base`.

---

## 6. Servicios reutilizables (y lo que no existe)

**Existe y se reutiliza tal cual:**
- Modelos Eloquent de §3.2 (búsqueda de clientes/productos, snapshot, relaciones).
- Lógica de búsqueda de `ClientController::index` (name/email/phone LIKE, `active`, `type`) y `ProductController::index` (búsqueda multi-palabra AND sobre `name/code/description`, filtro de `visibility` por rol, ocultación de precios para `deposito`).
- `itemPrices()` y el patrón `DB::transaction` de `InvoiceController`/`QuoteController`.
- Validaciones de `InvoiceController::store` (reglas de ítems).
- Middleware `role:` + Sanctum.
- Frontend: `api/client.js` (axios + token), fórmulas de `lib/format.js` (referencia para el port PHP), patrones visuales (`Modal`, banners, botones green-600), `lucide-react`.
- Infra de tests: `phpunit.xml` con `sqlite :memory:` + `Http::fake` disponible (**guzzlehttp/guzzle ya está en el vendor** → `Illuminate\Support\Facades\Http` funciona sin instalar nada).

**No existe (habrá que crear, sin tocar lo comercial):**
- Capa `app/Services/` (actualmente cero servicios).
- Policies/Gates.
- Eventos/observadores/listeners.
- Rate limiting.
- Cualquier código de IA/LLM/chat (grep `chat|assistant|openai` → 0 resultados en todo el repo).
- Movimientos de stock, estados de factura con máquina de transiciones, scheduler.

---

## 7. Riesgos de integración

| # | Riesgo | Referencia | Mitigación propuesta |
|---|---|---|---|
| R1 | **Precios calculados solo en el frontend; backend confía en el `unit_price` recibido.** Si el LLM manda precios, se pierde la integridad. | `format.js`, `items.js`, `InvoiceController.php:354-365` | `PricingService` en PHP (port de `format.js`) + **revalidación total en la confirmación** (recalcular desde `products`/`currencies`; si difiere → 409 con nuevo resumen). Nunca aceptar importes del LLM. |
| R2 | **No hay servicio de facturación:** la lógica está dentro de `InvoiceController::store`. El spec exige confirmar "mediante el servicio de facturación existente". | `InvoiceController.php:105-189` | **FASE 5:** extraer a `app/Services/InvoiceService.php` con refactor de comportamiento idéntico (el controlador delega). Requiere aprobación explícita. |
| R3 | **Stock inerte:** no hay descuentos; `stock` puede estar desactualizado respecto a ventas reales. | grep `decrement\|increment` → 0 | `consultar_stock` = **informativo**; en confirmación: **advertir** si `qty > stock` pero no bloquear (para no ser más estricto que el flujo manual). *Pregunta abierta D2.* |
| R4 | Sin rate-limiting en el proyecto. | `routes/api.php` | `throttle:30,1` **solo** en rutas `/api/agent/*` (middleware built-in, sin tocar `AppServiceProvider`). |
| R5 | Sin Policies: el ownership hoy se resuelve en cada controlador. | estilo `InvoiceController::show:284` | Crear `AgentDraftPolicy` + `AgentConversationPolicy` (primeras del proyecto, archivos nuevos) y aplicar en el `AgentController`. |
| R6 | Estados en strings literales dispersos (`vigente/pendiente/anulada`, `pendiente/aceptado/…`). | migraciones + controllers | El agente usa los **mismos literales**; no introducir enums que rompan lecturas existentes. |
| R7 | Snapshots desnormalizados (`client_name`, `client_type`, `product_name`) — coherencia histórica. | `invoices`, `quotes` | Los borradores del agente guardan el mismo snapshot al confirmar. |
| R8 | CORS `allowed_origins:*` + `supports_credentials:true` (configuración cuestionable existente). | `config/cors.php:27,37` | **No modificar.** El agente es same-origin (`/backapi/api/agent/*`). |
| R9 | **Puerto 8080 en conflicto** localmente (SPA `router.php` vs llama.cpp). | entorno local | `AGENT_ENABLED=false` por defecto; en local usar otro puerto para llama.cpp. Nunca exponer llama.cpp a Internet. |
| R10 | `composer.lock` exige PHP ≥ 8.4; entorno local 8.3.6. | `composer.lock` (symfony v8) | Instalar sin cambiar lock (`--ignore-platform-req=php`) o instalar PHP 8.4 en VPS según README. No afecta al diseño del agente. |
| R11 | Sin eventos/observadores → no hay puntos de enganche para auditoría automática. | `app/` | Tabla propia `agent_action_logs` escrita explícitamente por el `AgentController`/herramientas. |
| R12 | **Reutilizar `quotes` como borradores contaminaría los listados comerciales** (ven todas las citas el vendedor/admin; `estado=pendiente` es un estado real de negocio). | `QuoteController::index`, `QuotesList.jsx` | **Tablas dedicadas `agent_drafts`/`agent_draft_items`** (no son tablas comerciales; no duplican `invoices`/`quotes`). |
| R13 | Prompt injection: el modelo podría intentar ejecutar SQL/archivos o manipular importes. | spec §6/§11 | Whitelist de 7 herramientas, sin SQL/shell/arbitrario; **validación Laravel de todos los argumentos** (ids existentes, quantity entero ≥ 1); acotar resultados (top N, campos mínimos); React escapa el render. |
| R14 | `LLM_MAX_TOKENS=1000` → respuestas/JSON truncados. | spec §10 | Validar respuestas del LLM; reintentar/limpiar JSON inválido; mensajes de error amigables sin filtrar datos sensibles. |
| R15 | Rol `deposito` **no ve precios**; `cliente/distribuidor` filtran por `visibility`. | `ProductController:112-147` | Los tools replican estos filtros según el rol del usuario autenticado. Propuesta: agente habilitado solo para `admin,vendedor` (que sí facturan). *Pregunta abierta D1.* |
| R16 | Sin toasts en la UI; feedback con banners inline. | `InvoiceForm.jsx:377-382` | El panel de chat usa su propio patrón de mensajes (burbujas) + banner de error interno, sin dependencias nuevas. |
| R17 | Reglas de impresión ocultan todo lo que no sea `#print-area`. | `index.css:17-54` | Chat montado como `fixed z-50` (se oculta al imprimir — correcto). |

---

## 8. Arquitectura propuesta del agente (sobre el código real)

```
USUARIO (admin/vendedor)
   │  texto libre
   ▼
frontend/src/components/agent/AgentChat.jsx   ← montado en src/main.jsx (FAB + panel)
   │  POST /backapi/api/agent/chat  {conversation_id?, message}
   ▼
AgentController  (auth:sanctum + role + throttle + policies)
   │
   ▼
AgentOrchestrator ── bucle ≤ AGENT_MAX_TOOL_ROUNDS ──┐
   │                                                  │
   ├─► LlmClient (Http facade, timeout, errores) ─► llama.cpp /v1/chat/completions
   │
   ├─► ToolRegistry (whitelist estricta, validación de args)
   │        ├─ buscar_cliente      → Client query (replica ClientController::index)
   │        ├─ buscar_producto     → Product query (replica ProductController::index)
   │        ├─ consultar_precio    → PricingService::unitPriceFor(product, client)
   │        ├─ consultar_stock     → Product::stock (informativo)
   │        ├─ calcular_venta      → PricingService::calculateSale() (totales tipo InvoiceController)
   │        ├─ preparar_borrador   → INSERT agent_drafts (transacción, TTL, lock)
   │        └─ consultar_borrador  → SELECT con ownership
   │
   ├─► AgentConversation / AgentMessage   (memoria persistente por usuario)
   └─► AgentActionLog                     (auditoría de tools y confirmaciones)
                                                    │
   POST /api/agent/drafts/{id}/confirm ◄── botón del usuario (acción humana, NO tool del LLM)
        │  revalida precios/stock/cliente → transacción → InvoiceService::create (lógica original)
        ▼
   invoices + invoice_items  (mismo mecanismo comercial de siempre)
```

### 8.1 Decisiones de diseño ancladas al código

1. **Borradores en tablas `agent_*`** (5 tablas nuevas, ninguna comercial):
   - `agent_conversations`: `id`, `user_id` (owner), `title`, `timestamps`.
   - `agent_messages`: `id`, `conversation_id` (FK cascade), `role` (`user|assistant|tool`), `content` (text/JSON), `tool_name`, `tool_result` (JSON acotado), `draft_id` (nullable), `timestamps`.
   - `agent_drafts`: `id`, `user_id`, `conversation_id` (nullable), `client_id` (nullable), `client_name`, `client_type`, `payment_method`, `tax_rate`, `subtotal`, `tax_amount`, `total`, **`status` (`pending|confirming|confirmed|expired|cancelled`)**, `expires_at` (TTL configurable), `confirmed_invoice_id` (nullable, **unique**), `confirmed_at`, `timestamps`.
   - `agent_draft_items`: `id`, `draft_id` (FK cascade), `product_id` (nullable), `product_name`, `product_code`, `quantity`, `base_unit_price`, `price_adjust_percent`, `unit_price`, `total_price`, `notes`.
   - `agent_action_logs`: `id`, `user_id`, `conversation_id` (nullable), `action` (tool name o `confirm_draft`), `args` (JSON sanitizado), `status` (`ok|error|denied`), `draft_id`, `invoice_id`, `created_at`.
2. **Confirmación idempotente:** `UPDATE agent_drafts SET status='confirming' WHERE id=? AND status='pending' AND user_id=?` → si `affectedRows=0` → 409 (doble confirmación/ajeno). Dentro de `DB::transaction`: revalidar precios (recalcular con `PricingService`; si difiere del borrador → 409 `price_changed` con nuevo resumen **sin crear factura**), crear factura con `InvoiceService`, marcar `status='confirmed'` + `confirmed_invoice_id`. Si falla → rollback + status vuelve a `pending`.
3. **Expiración:** `expires_at = now() + AGENT_DRAFT_TTL_HOURS` (propuesta 24 h). El confirm rechaza `expired` (y puede marcarlo lazymente al consultar).
4. **Roles (propuesta D1):** `agent.enabled=true` + `role:admin,vendedor` (mismo alcance que facturación). Los tools replican filtros de visibilidad por si se amplía después.
5. **Endpoint chat:** `POST /api/agent/chat` con bucle de tool-calling en servidor (el navegador nunca ve tool-calls); respuesta final en texto + `draft_id` cuando corresponde.
6. **LlmClient:** `Illuminate\Support\Facades\Http` (guzzle ya instalado), `LLM_TIMEOUT`, manejo de `ConnectionException`/timeout/HTTP ≥ 500/JSON inválido → mensaje amigable + log sin prompt ni datos sensibles; `AGENT_ENABLED=false` → 503 inmediato.
7. **Memoria:** al armar el prompt se envían los últimos N mensajes + estado del borrador activo; el modelo recibe `user_id`/`client_id` ya resueltos por el backend (evita re-preguntar datos de la conversación y reduce datos personales en prompts).

---

## 9. Herramientas → implementación concreta

| Tool (spec §6) | Implementación | Validación de servidor (nunca confiar en el LLM) |
|---|---|---|
| `buscar_cliente(consulta)` | Query estilo `ClientController::index:25-32`: LIKE sobre `name/email/phone`, `active=true`, `limit` acotado (p.ej. 5), sin precios | `consulta` string ≥ 1; resultado solo `id, name, phone, email, type` |
| `buscar_producto(consulta)` | Query estilo `ProductController::index:40-58` (multi-palabra AND) + filtro `visibility` por rol | `consulta` string; resultado acotado (top 10, sin imágenes base64) |
| `consultar_precio(product_id, customer_id?)` | **`PricingService::unitPriceFor()`** (port PHP de `format.js:27-37`) respetando tipo de cliente | `product_id` → `exists:products,id`; `customer_id` → `exists:clients,id` |
| `consultar_stock(product_id, cantidad?)` | `Product::stock` + aviso si `cantidad > stock` (**informativo**, R3) | `product_id` existe; `cantidad` entero ≥ 1 |
| `calcular_venta(customer_id, items[])` | `PricingService::calculateSale()`: `base=costoBase`, `adjust=defaultAdjustPercent`, `unit=round2(base×(1+adj/100))`, `subtotal`, `tax_rate` (default 0), `tax_amount`, `total` — mismas fórmulas que §5 | valida cada item con las **mismas reglas** que `InvoiceController::store:107-126`; recalcula importes **él mismo** (ignora importes del LLM) |
| `preparar_borrador(customer_id, items[])` | INSERT `agent_drafts` + `agent_draft_items` en transacción, snapshot del cliente, `expires_at`, `status=pending` | todo lo anterior + ownership (`user_id` = autenticado) + `client.active=true` |
| `consultar_borrador(draft_id)` | SELECT con `AgentDraftPolicy::view` | `draft_id` existe + pertenece al usuario |

**El LLM no tiene acceso a SQL, archivos, comandos ni métodos arbitrarios:** cada tool es una clase/método registrado en `ToolRegistry` con esquema JSON de argumentos; cualquier nombre fuera de la lista blanca → rechazo + log en `agent_action_logs`.

---

## 10. Archivos a crear

### Backend (`backapi/`)

| Archivo | Propósito |
|---|---|
| `config/agent.php` | Lee env: `AGENT_ENABLED`, `LLM_BASE_URL`, `LLM_MODEL`, `LLM_API_KEY`, `LLM_TIMEOUT`, `LLM_MAX_TOKENS`, `AGENT_MAX_TOOL_ROUNDS` + propuestos `AGENT_ROLES`, `AGENT_DRAFT_TTL_HOURS` |
| `app/Services/Agent/LlmClient.php` | Cliente HTTP OpenAI-compatible (Http facade): timeout, errores, validación de respuesta, log seguro |
| `app/Services/Agent/AgentOrchestrator.php` | Bucle de tool-calling ≤ `AGENT_MAX_TOOL_ROUNDS`, armado de prompt, persistencia de mensajes, límites |
| `app/Services/Agent/ToolRegistry.php` | Whitelist + esquemas JSON + dispatch con validación Laravel + `AgentActionLog` |
| `app/Services/Agent/Tools/BuscarCliente.php` | tool `buscar_cliente` |
| `app/Services/Agent/Tools/BuscarProducto.php` | tool `buscar_producto` |
| `app/Services/Agent/Tools/ConsultarPrecio.php` | tool `consultar_precio` |
| `app/Services/Agent/Tools/ConsultarStock.php` | tool `consultar_stock` |
| `app/Services/Agent/Tools/CalcularVenta.php` | tool `calcular_venta` |
| `app/Services/Agent/Tools/PrepararBorrador.php` | tool `preparar_borrador` |
| `app/Services/Agent/Tools/ConsultarBorrador.php` | tool `consultar_borrador` |
| `app/Services/PricingService.php` | Port a PHP de `lib/format.js` + `lib/items.js` (costoBase, unitPriceFor, defaultAdjustPercent, round2, calculateSale) |
| `app/Services/InvoiceService.php` | **(FASE 5)** extracción de `InvoiceController::store` — misma validación, mismos totales, misma transacción |
| `app/Http/Controllers/AgentController.php` | `chat`, `conversations`, `messages`, `showDraft`, `confirmDraft` (con revalidación + doble-confirm + auditoría) |
| `app/Models/AgentConversation.php`, `AgentMessage.php`, `AgentDraft.php`, `AgentDraftItem.php`, `AgentActionLog.php` | Modelos Eloquent de las tablas agent_* |
| `app/Policies/AgentDraftPolicy.php`, `AgentConversationPolicy.php` | Ownership y permisos (primeras Policies del proyecto) |
| `database/migrations/2026_12_16_000001_create_agent_conversations_table.php` | … + `agent_messages` |
| `database/migrations/2026_12_16_000002_create_agent_drafts_table.php` | … + `agent_draft_items` |
| `database/migrations/2026_12_16_000003_create_agent_action_logs_table.php` | auditoría |
| `tests/Feature/Agent/*.php` + `tests/Unit/Agent/*.php` | ver §12 |

### Frontend (`frontend/src/`)

| Archivo | Propósito |
|---|---|
| `api/agent.js` | Endpoints del agente reutilizando `client.js` (axios + token) |
| `components/agent/AgentChat.jsx` | FAB flotante + panel lateral (`fixed z-50`, estilo green-600/slate, `lucide-react`, responsive móvil) |
| `components/agent/MessageList.jsx` | Burbujas, indicador de procesamiento, errores comprensibles |
| `components/agent/DraftSummaryCard.jsx` | Resumen de venta (cliente, ítems, cantidades, precios, total) + botones **"Revisar borrador"** y **"Confirmar venta"** (acción humana explícita) |

### Documentación

| Archivo | Propósito |
|---|---|
| `docs/AI_AGENT_AUDIT.md` | Este informe (FASE 1) |
| `docs/AI_AGENT_RUNBOOK.md` | **(FASE 8)** operación: levantar llama.cpp, variables, troubleshooting |

---

## 11. Archivos existentes a modificar

| Archivo | Cambio | Fase | Riesgo |
|---|---|---|---|
| `backapi/routes/api.php` | **Anexar** grupo `/agent` (`auth:sanctum` + `role` + `throttle:30,1` + policies). Solo aditivo, al final del archivo | 3 | Bajo |
| `backapi/app/Http/Controllers/InvoiceController.php` | `store()` delega a `InvoiceService` (**refactor de comportamiento idéntico**; validación, totales y transacción permanecen iguales) | 5 | Medio — requiere aprobación (D3) + tests de regresión |
| `backapi/.env.example` | Agregar bloque `AGENT_*` / `LLM_*` con `AGENT_ENABLED=false` | 2 | Nulo |
| `frontend/src/main.jsx` | Montar `<AgentChat/>` dentro de `AuthProvider` (2 líneas; el componente se oculta en `/login` y sin sesión) | 6 | Bajo |
| `README.md` | Sección "Asistente IA" (variables, roles, límites) | 8 | Nulo |

**No se modifica:** `bootstrap/app.php`, `config/cors.php`, `phpunit.xml`, migraciones existentes, modelos comerciales, `QuoteController`, `ProductController`, `AccountController`, datos de producción, configuraciones del servidor, `composer.json` (guzzle ya está; **cero dependencias nuevas**).

---

## 12. Pruebas obligatorias → archivos concretos

Infra: `sqlite :memory:` (ya configurado en `phpunit.xml`), `RefreshDatabase`, **`Http::fake` para simular llama.cpp** (respuestas OpenAI-con `tool_calls`), datos creados con `Model::create` (solo existe `UserFactory`). Nunca tocar la BD MariaDB de negocio.

| # | Caso del spec | Archivo de test |
|---|---|---|
| 1 | Búsqueda de clientes | `tests/Unit/Agent/Tools/BuscarClienteTest.php` |
| 2 | Búsqueda de productos | `tests/Unit/Agent/Tools/BuscarProductoTest.php` |
| 3 | Coincidencias ambiguas (varios → el agente pide aclaración) | `tests/Feature/Agent/OrchestratorAmbiguousTest.php` |
| 4 | Consulta de precios (regular, distribuidor, con `factor`) | `tests/Unit/Agent/PricingServiceTest.php` + `ConsultarPrecioTest.php` |
| 5 | Consulta de stock | `tests/Unit/Agent/Tools/ConsultarStockTest.php` |
| 6 | Cálculo de importes (subtotal/IVA/total vs fórmula) | `tests/Unit/Agent/Tools/CalcularVentaTest.php` |
| 7 | Creación de borradores (persistencia, snapshot, TTL) | `tests/Feature/Agent/DraftCreateTest.php` |
| 8 | Rechazo de cantidades inválidas (0, negativas, texto) | `tests/Feature/Agent/DraftValidationTest.php` |
| 9 | Usuario sin permisos (roles `cliente/deposito/distribuidor` → 403) | `tests/Feature/Agent/AgentAuthTest.php` |
| 10 | Confirmación no autorizada (borrador ajeno → 403/404) | `tests/Feature/Agent/DraftConfirmTest.php` |
| 11 | Doble confirmación (segunda → 409, **una sola** factura) | `tests/Feature/Agent/DraftConfirmTest.php` |
| 12 | Error de conexión con llama.cpp (timeout/conexión/500/JSON inválido) | `tests/Unit/Agent/LlmClientTest.php` + `AgentChatErrorTest.php` |
| 13 | Continuidad de conversaciones (historial + contexto sin re-preguntar) | `tests/Feature/Agent/ConversationMemoryTest.php` |
| 14 | Revalidación de precios antes de confirmar (cambio de precio → 409 `price_changed`) | `tests/Feature/Agent/DraftConfirmTest.php` |

Complementarios: `AgentRateLimitTest` (throttle), `ToolWhitelistTest` (tool no registrada → rechazo + log), `DraftExpiryTest` (TTL), `OrchestratorMaxRoundsTest` (límite de iteraciones).

---

## 13. Plan de implementación (FASE 2 → 8)

Cada fase termina con: **archivos creados/modificados, tests ejecutados, errores documentados** y **espera de aprobación** antes de la siguiente (especialmente antes de FASE 5, que toca `InvoiceController`).

- **FASE 2 — Integración con llama.cpp:** `config/agent.php` + bloque en `.env.example` + `LlmClient` (Http facade, timeout, errores, validación). Pruebas: `LlmClientTest` con `Http::fake`. Verificación manual con el servidor real cuando haya modelo (respetando D4/puerto).
- **FASE 3 — Orquestador + tools de consulta:** `ToolRegistry`, `AgentOrchestrator`, tools `buscar_cliente`, `buscar_producto`, `consultar_precio`, `consultar_stock`, endpoint `POST /api/agent/chat` (sin borradores aún), tablas de conversación + mensajes, rutas anexadas. Pruebas 1, 2, 4, 5, 12, 13 + whitelist.
- **FASE 4 — Borradores:** migraciones/models `agent_drafts(+items)`, `PricingService`, tools `calcular_venta`, `preparar_borrador`, `consultar_borrador`, `GET /api/agent/drafts/{id}`. Pruebas 6, 7, 8 + expiry.
- **FASE 5 — Integración con facturación:** extracción de `InvoiceService` (con tests de regresión del flujo actual) + `POST /api/agent/drafts/{id}/confirm` con revalidación de precios, transacción, bloqueo anti-doble-confirmación, `agent_action_logs`. Pruebas 10, 11, 14 + regresión de `POST /invoices` existente. ⚠️ **Requiere aprobación previa (D3).**
- **FASE 6 — Interfaz conversacional:** `AgentChat` (FAB + panel responsive), historial, indicador de procesamiento, `DraftSummaryCard` con revisión y confirmación explícita, montaje en `main.jsx`. Prueba manual completa del flujo del §15 + `npm run build`.
- **FASE 7 — Seguridad y pruebas:** policies completas, throttle, sanitización de args/resultados, tests faltantes (rate limit, roles, inyección de prompts), suite completa en verde.
- **FASE 8 — Documentación y despliegue:** `README` + `docs/AI_AGENT_RUNBOOK.md` (llama.cpp en VPS sin exponer a Internet, `AGENT_ENABLED`, backups de `agent_*`), checklist de despliegue. **Sin cambios destructivos.**

---

## 14. Criterios de aceptación globales

1. El flujo manual de facturación existente sigue **idéntico** (tests de regresión en verde tras FASE 5).
2. El LLM jamás puede crear/modificar facturas: solo el endpoint `confirm` (usuario autenticado, rol válido) ejecuta la creación, vía `InvoiceService`.
3. Ningún importe/stock/id llega de la BD solo porque lo dijo el modelo: todo se recalcula y valida en el backend.
4. Borradores solo visibles por su dueño; doble confirmación imposible (una sola factura).
5. `AGENT_ENABLED=false` → el sistema queda exactamente como hoy (sin superficie nueva expuesta).
6. Cero dependencias nuevas en `composer.json` / `package.json`.
7. Suite de tests completa en verde con sqlite (sin tocar la BD de negocio).

---

## 15. Escenario final (definición de éxito)

> Usuario escribe: *"Prepará una venta para Juan Pérez con 10 bolsas de cemento y 5 discos de corte"*.
> El agente: busca el cliente (resuelve ambigüedad si hay 2 "Juan"), busca los productos por nombre/código, consulta precio vigente (según tipo de cliente y moneda) y stock, calcula subtotal/IVA/total con la fórmula real, crea un borrador persistente y responde con un **resumen** + tarjeta de borrador.
> El usuario revisa ("Revisar borrador") y presiona **"Confirmar venta"** → el backend revalida precios/cliente/stock, ejecuta la transacción con `InvoiceService` (mismo mecanismo de siempre), registra auditoría y enlaza la factura creada. **El agente nunca confirma por sí mismo.**

---

## 16. Decisiones abiertas (requieren tu respuesta antes/pro durante FASE 2)

- **D1 — Roles con acceso al agente:** ✅ Resuelto: `admin,vendedor` (aprobado).
- **D2 — Stock en la confirmación:** ✅ Resuelto: **advertir, no bloquear** (aprobado; implementado y probado).
- **D3 — FASE 5:** ✅ Aprobado y **ejecutado**: `app/Services/InvoiceService.php` extraído de `InvoiceController` con tests de regresión del flujo manual en verde.
- **D4 — Persistencia:** ✅ Resuelto: tablas dedicadas `agent_*` (aprobado; creadas).
- **D5 — Tool calling nativo:** ✅ **Resuelto en local**: el preset `lfm3vl` de `llama-server` SÍ soporta tool-calling nativo (verificado con llamada real: `buscar_cliente` → respuesta con datos reales). No hace falta el fallback a JSON estricto.

### Actualización post-conexión real (2026-12-16)

- **Puerto (R9):** `llama-server` corre en **8081** (`/etc/llama-server.env` → `LLAMA_PORT=8081`), sin conflicto con el SPA en 8080. `LLM_BASE_URL=http://127.0.0.1:8081/v1` y `LLM_MODEL=local` ya están en `.env`/`.env.example`. El modelo se expone como id `local`.
- **Hallazgo corregido:** el LLM envía `tax_rate` como fracción (0.21 en vez de 21) → `PricingService::normalizeTaxRate()` lo convierte a porcentaje dejando `tax_rate_note` en la respuesta; regresión cubierta por tests.
- **Hallazgo corregido:** si se agota `AGENT_MAX_TOOL_ROUNDS` pero ya hay un borrador, el reply ahora lo informa con su número.
- **Latencia real:** ~50-100 s por turno con 3-4 tools en `lfm3vl` (Q8 en CPU/GPU mixta); el timeout de 120 s es correcto.

---

## 17. Estado final de implementación (FASE 2–8 completadas)

**Fecha de cierre:** 2026-12-16 · **Suite:** 98 tests / 387 aserciones en verde (SQLite en memoria, LLM simulado con `Http::fake`). **Frontend:** `npm run build` OK (Node 20+).

### Fases

| Fase | Estado | Entregables |
|---|---|---|
| FASE 2 | ✅ | `config/agent.php`, `LlmClient`, `LlmException`, `LlmClientTest`, bloque `AGENT_*`/`LLM_*` en `.env.example` y `.env`. |
| FASE 3 | ✅ | `PricingService`, `ToolContext`, `Tools/Tool`, 4 tools de consulta, `ToolRegistry` (whitelist + validación + auditoría + truncado), `AgentOrchestrator`, `AgentController` (chat/conversations/messages), modelos/migraciones `agent_conversations`, `agent_messages`, `agent_action_logs`, grupo de rutas `/agent` con `role:admin,vendedor` + `throttle:30,1`. |
| FASE 4 | ✅ | Migración/modelos `agent_drafts` + `agent_draft_items` (`confirmed_invoice_id` UNIQUE), tools `calcular_venta`, `preparar_borrador`, `consultar_borrador`, `GET /api/agent/drafts/{id}`, `draft_id` propagado al chat y al historial, expiración perezosa por TTL, `PricingService::normalizeTaxRate` para tasas en fracción. |
| FASE 5 | ✅ | `InvoiceService` (extracción de `InvoiceController::store`/`update`, comportamiento idéntico), `InvoiceStoreRegressionTest` (9 tests antes y después del refactor), `POST /api/agent/drafts/{id}/confirm` con ownership, CAS `pending→confirming`, transacción, revalidación de precios (409 `price_changed` sin facturar: actualiza el borrador y pide reconfirmar), revalidación de stock (advierte, no bloquea — D2), auditoría `confirmar_borrador` con `invoice_id`, funciona con `AGENT_ENABLED=false`. |
| FASE 6 | ✅ | `frontend/src/api/agent.js`, `components/agent/AgentChat.jsx` (FAB + panel lateral responsive, historial, nueva conversación, indicador de procesamiento, banner de errores, oculto sin sesión / rol no permitido / `AGENT_ENABLED=false`), `MessageList.jsx` (burbujas + `**negrita**`/`` `código` `` sin HTML crudo), `DraftSummaryCard.jsx` (resumen, "Revisar borrador", doble paso "Confirmar venta" → "Sí, confirmar venta", estado facturado, warnings de stock, manejo de 409 `price_changed`), montaje en `src/main.jsx`. |
| FASE 7 | ✅ | `AgentDraftPolicy` y `AgentConversationPolicy` (registradas en `AppServiceProvider`; usadas en controller y en `consultar_borrador`), `AgentSecurityTest` (rate limit 30/min, inyección de prompt sin efectos comerciales, LLM no puede confirmar ni con borrador existente, argumentos maliciosos/SQL-ish, policies, 503 en endpoints de lectura). |
| FASE 8 | ✅ | `docs/AI_AGENT_RUNBOOK.md` (operación de llama.cpp, variables, endpoints, seguridad, backups, troubleshooting, checklist de despliegue), sección "Asistente IA de ventas" en `README.md`, estado final en este informe. |

### Verificación en vivo (llama-server en 8081, preset `lfm3vl`)

- `ping` del `LlmClient` real → `true`; tool-calling nativo: `buscar_cliente` invocada por el modelo con resultados reales y pedido de aclaración ante ambigüedad.
- Flujo completo desde la UI: pedido en el chat → `buscar_cliente` + `buscar_producto` + `preparar_borrador` → tarjeta de borrador "Pendiente de confirmación" → "Revisar borrador" (ítems, IVA, vencimiento) → "Confirmar venta" → "Sí, confirmar venta" → tarjeta "Facturado" con nº de factura; verificado también por API (201 + 409 en segundo intento). El modelo se negó explícitamente a confirmar por sí mismo y advirtió stock insuficiente sin bloquear.
- El borrador #1 de una prueba previa a la normalización de `tax_rate` quedó localmente con IVA 0.21%; es data local de prueba (no afecta código ni tests).
- Latencia real observada: ~50–100 s por turno con 3–4 tools → `LLM_TIMEOUT=120` adecuado.

### Criterios de aceptación (§14)

1. Flujo manual idéntico: ✅ `InvoiceStoreRegressionTest` (9 tests) verde antes/después de extraer `InvoiceService`.
2. El LLM jamás factura: ✅ sin tool de confirmación; intentos con nombres fuera de whitelist → `denied` + auditado; sólo `POST /drafts/{id}/confirm` humano crea factura vía `InvoiceService`.
3. Nada viene de la BD por dichos del modelo: ✅ precios/importes/stock se recalculan con `PricingService`; argumentos validados con reglas Laravel; en confirm se revalidan precios/stock.
4. Ownership y doble confirmación: ✅ Policies + 404 ajeno; CAS + UNIQUE `confirmed_invoice_id` + test de doble confirmación.
5. `AGENT_ENABLED=false`: ✅ 503 en todos los endpoints del agente y FAB no renderizado; la UI queda igual que sin la funcionalidad.
6. Cero dependencias nuevas: ✅ sin cambios en `composer.json`/`package.json`.
7. Suite completa en verde con SQLite: ✅ 98 tests / 387 aserciones.


---

## 18. Ampliación FASE 9 — Presupuestos desde listados informales de pedido

**Motivación:** el caso de uso principal para el vendedor es pegar un listado informal de pedido (cantidad + descripción, a veces con abreviaturas/errores) y que el agente lo convierta en un **presupuesto** tras confirmar cliente y productos.

### Flujo implementado

1. El vendedor pega el pedido en el chat. El agente extrae cantidad + descripción por ítem y llama **una sola vez** a `analizar_pedido(items:[{descripcion,cantidad}], cliente?, tax_rate?)`.
2. `analizar_pedido` (TOOL determinística, no crea nada) busca cada descripción en el catálogo y el cliente, clasifica cada uno como `unico | varios | sin_resultados | sin_datos`, devuelve candidatos y `faltantes`. Si falta cliente o hay ambigüedad, el agente pregunta mostrando opciones (nombre/código); nunca elige al azar.
3. Si todo está resuelto (`listo_para_crear=true`), devuelve `propuesta` con `customer_id`, `product_id`, `precio_unitario`, `total_linea`, subtotal, IVA y total calculados con `PricingService`, y advertencias de stock (D2).
4. El agente muestra el resumen y pide confirmación explícita del cliente/listado. Recién con la confirmación vuelve a llamar `analizar_pedido` (IDs frescos) y luego **`crear_presupuesto(customer_id, items:[{product_id, quantity}], tax_rate?, payment_method?, notes?)`**, que crea un registro real en `quotes` + `quote_items` con **`QuoteService`** (mismo camino que el formulario manual).
5. `crear_presupuesto` valida con reglas Laravel, recalcula precios en servidor (ignora importes del LLM), rechaza cliente inactivo/cantidades inválidas, guarda `estado=pendiente`, `valid_until=+15 días`, `seller_id` = usuario autenticado, `tax_rate` default 0 (normaliza fracciones), audita `crear_presupuesto` con `quote_id`, y devuelve `quote_id`. **No crea facturas ni modifica stock.**
6. En la UI aparece `QuoteSummaryCard` (Presupuesto #id, ítems, totales, "Abrir presupuesto" → `/admin|/vendedor/presupuestos/{id}/editar`), tanto en vivo como al reabrir el historial (`quote_id` persistido en `agent_messages`).

### Archivos nuevos / modificados en FASE 9

- **Services:** `app/Services/QuoteService.php` (extracción de `QuoteController::store/update` + `createForAgent`), `app/Services/Agent/Tools/AnalizarPedido.php`, `app/Services/Agent/Tools/BuscarProductos.php`, `app/Services/Agent/Tools/CrearPresupuesto.php`.
- **Modificados:** `app/Http/Controllers/QuoteController.php` (delega en `QuoteService`), `app/Services/Agent/Tools/BuscarProducto.php` (búsqueda informal: plurales, stopwords gramaticales, fallback OR rankeado, `find()` reutilizable), `app/Services/Agent/Tools/BuscarCliente.php` (`find()` reutilizable), `app/Services/Agent/ToolRegistry.php` (tools nuevas + `quote_id` en auditoría), `app/Services/Agent/AgentOrchestrator.php` (prompt de presupuestos + `quote_id` en respuesta/mensajes; default de rondas 8), `app/Http/Controllers/AgentController.php` (expone `quote_id` en historial), `app/Models/AgentMessage.php` y `AgentActionLog.php`, `config/agent.php` (`max_tool_rounds` default 8), `.env`/`.env.example` (`AGENT_MAX_TOOL_ROUNDS=8`).
- **Migración:** `database/migrations/2026_12_16_000005_add_quote_id_to_agent_tables.php` (columna nullable + índice `quote_id` en `agent_messages` y `agent_action_logs`).
- **Frontend:** `frontend/src/components/agent/QuoteSummaryCard.jsx`; `MessageList.jsx` (tarjeta presupuesto + sugerencias para pegar pedido); `AgentChat.jsx` (`quote_id` en vivo/historial, textos).
- **Tests:** `tests/Feature/Quote/QuoteStoreRegressionTest.php` (8 tests: flujo manual antes/después del refactor), `tests/Unit/Agent/Tools/AnalizarPedidoTest.php` (6), `tests/Unit/Agent/Tools/BuscarProductosTest.php` (5), `tests/Unit/Agent/Tools/CrearPresupuestoTest.php` (8), `tests/Feature/Agent/QuoteChatTest.php` (2). Suite total: **127 tests / 617 aserciones en verde**.

### Prueba real con llama-server (preset `lfm3vl`, 8081)

- Pedido real: `"Pedido para juan pablo rios:\n2 clavos 10mm x 5000u\n1 cemento de contacto 125cc"`.
- Turno 1 (~2m54): el modelo llamó `analizar_pedido`, devolvió propuesta con precios del servidor + advertencia de stock y preguntó confirmación; `quote_id=null` (no creó nada).
- Turno 2 (~2m12): tras confirmar el vendedor, el modelo llamó `analizar_pedido` + `crear_presupuesto` y respondió éxito. Se creó el **presupuesto #731** (cliente juan pablo rios, estado pendiente, vendedor = usuario autenticado, 2 × clavo 10mm a $5.200 y 1 × cemento de contacto 125cc a $2.890,14, total $13.290,14, IVA 0%, 0 facturas). `agent_action_logs` y `agent_messages.quote_id` enlazados; la tarjeta del chat navega a `/admin/presupuestos/731/editar`.
- **Limitación observada del modelo local:** en el texto de la primera respuesta el modelo citó mal el precio unitario del cemento ($1.820,32 en vez de $2.890,14) aunque el presupuesto real quedó correcto (el servidor calcula los importes). Se agregó al prompt la instrucción de copiar textualmente los valores devueltos por las tools sin recalcularlos. El backend es la fuente de verdad.

### Ajuste posterior FASE 9 — Enfoque en cantidad/productos/cliente (sin stock ni precios en el análisis)

Tras la prueba real se ajustó el flujo de presupuestos para reducir el "pensamiento" del modelo local y enfocarlo en lo que importa en esta etapa:

- **`analizar_pedido`** ya no calcula precios, totales ni IVA ni advierte stock: devuelve sólo candidatos (`id`, `nombre`, `código`), `propuesta` con `customer_id` + `product_id` + `cantidad`, y `faltantes` redactados para preguntarle al vendedor (incluido "¿para qué cliente es?"). No usa `PricingService` ni expone `stock`.
- **`crear_presupuesto`** tampoco devuelve `stock_warnings`: en esta etapa no se advierte stock en el flujo de presupuesto (D2 sigue aplicando al flujo de borradores de venta/factura).
- **Prompt del orquestador**: foco explícito en reconocer **cantidades y productos**, confirmar el **cliente** y **preguntar al vendedor** ante cualquier duda en vez de suponer/razonar; en la confirmación previa no se muestran precios ni stock (sólo cliente + productos + cantidades); los importes se muestran recién después de `crear_presupuesto`, copiando el total devuelto por la herramienta (no se recalculan).
- **Tools**: se retiró `buscar_productos` de la whitelist (clase y test eliminados) para no confundir al modelo local con dos herramientas de búsqueda en el flujo de pedido; `analizar_pedido` es la única herramienta de pedidos/presupuestos (whitelist final: 9 tools).
- **Tests actualizados**: se reemplazaron los tests de advertencia de stock/precios en análisis por aserciones de que NO se exponen ni se advierten; `crear_presupuesto` verifica que no devuelve `stock_warnings` y crea el presupuesto igual aunque la cantidad supere el stock.
- **Asignación de vendedor para admin:** nuevo `App\Services\Agent\SellerDirectory` (`options()` con id, nombre, rol, `actual`); `analizar_pedido` devuelve `vendedores` y lo indica en `nota` sólo si el usuario es `admin`; `crear_presupuesto` acepta `seller_id` obligatorio para admin (sin él devuelve error + lista de vendedores; valida rol `admin|vendedor`), y para un vendedor autenticado ignora `seller_id` y crea a su nombre. Prompt actualizado: el admin pregunta a qué vendedor asignar y la respuesta final copia `seller_name`. `QuoteSummaryCard` muestra "Vendedor: …". **Suite final: 124 tests / 646 aserciones en verde.**
- **Verificación real con admin (`admin@sys.com`):** conversación 10 → el agente analizó el pedido, mostró productos y cantidades **sin precios ni stock**, pidió confirmación y listó opciones de vendedor (`Administrador`, `Admin Local`, `alvaro`, `Vendedor`); al responder `"Sí, confirmado. Asignalo a alvaro."` creó el **presupuesto #733** con `seller_id=6` (`alvaro`), total $13.290,14, estado pendiente, 0 facturas. Verificado en DB (quote 733 → seller_id 6 alvaro) y API.
- **Verificación real posterior (llama-server 8081, `lfm3vl`)**:
  - Pedido sin cliente (`"Pedido:\n2 clavos 10mm x 5000u\n1 cemento de contacto 125cc"`): el agente llamó `analizar_pedido` y preguntó **"¿Para qué cliente es este presupuesto?"**, sin mencionar precios ni stock (~1m48).
  - Pedido con cliente (`"Pedido para juan pablo rios: …"`): respondió corto pidiendo confirmación de productos y cantidades, **sin precios, totales ni advertencia de stock** (~2m05).
  - Al responder `"Sí, confirmado."`: creó el **presupuesto #732** (juan pablo rios, 2 × clavo 10mm $5.200, 1 × cemento de contacto 125cc $2.890,14, total $13.290,14, estado pendiente, 0 facturas) con respuesta breve (~60s). Verificado que `agent_messages.quote_id=732`, `agent_action_logs` y que las respuestas no contienen la palabra "stock".
