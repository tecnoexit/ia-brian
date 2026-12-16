# Runbook — Asistente IA de ventas (DistribuidoraD2)

Operación, configuración y troubleshooting del agente IA integrado en la
facturación. Complementa `docs/AI_AGENT_AUDIT.md` (diseño y decisiones).

- **Regla de oro:** el agente es **modo asistido**. Puede buscar clientes y
> productos, consultar precios/stock, calcular ventas, **preparar borradores** y
> **armar presupuestos desde listados informales de pedido** (los presupuestos son
> editables/eliminables y nunca equivalen a una factura), pero **nunca** confirma
> ventas, emite facturas ni modifica precios, impuestos o stock. La única vía para
> convertir un borrador en factura es el botón **"Confirmar venta"** de la interfaz →
> `POST /api/agent/drafts/{id}/confirm`, ejecutado por un usuario autenticado con rol
> `admin` o `vendedor` y facturando a través de `InvoiceService` (el mismo servicio que
> usa el formulario manual de facturación).

---

## 1. Arquitectura en una vista

```
Navegador (React SPA)
  └─ AgentChat (FAB "Asistente") ── POST /backapi/api/agent/chat ─────────────┐
                                                                            ▼
Laravel 12                                                       AgentController
  └─ AgentOrchestrator ── LlmClient ──► llama-server (OpenAI-compatible)     │
        │  bucle de tool-calling ≤ AGENT_MAX_TOOL_ROUNDS                      │
        └─ ToolRegistry (whitelist estricta + validación Laravel + auditoría) │
             ├─ buscar_cliente      ─► Client (misma lógica que ClientController)
             ├─ buscar_producto     ─► Product (+ filtros de visibilidad)
             ├─ analizar_pedido     ─► resuelve cliente+productos+cantidades en 1 llamada (sin precios/stock)
             ├─ consultar_precio    ─► PricingService
             ├─ consultar_stock     ─► Product.stock (informativo)
             ├─ calcular_venta      ─► PricingService
             ├─ preparar_borrador   ─► agent_drafts + agent_draft_items (transacción + TTL)
             ├─ consultar_borrador  ─► AgentDraftPolicy (ownership)
             └─ crear_presupuesto   ─► QuoteService (quotes + quote_items; presupuesto editable, NO factura)
                                                                            │
Tarjeta "Confirmar venta" (humano) ─► POST /api/agent/drafts/{id}/confirm ──┘
  └─ InvoiceService::confirmDraft()
       ├─ CAS pending→confirming (anti doble-confirmación) + índice único
       ├─ revalida precios vigentes (si cambió → 409 price_changed, NO factura)
       ├─ revalida stock (advierte, no bloquea)
       ├─ crea invoices + invoice_items (misma lógica que el flujo manual)
       ├─ marca agente status=confirmed + confirmed_invoice_id
       └─ audita en agent_action_logs (confirmar_borrador)
```

**Tablas nuevas (sólo `agent_*`, ninguna comercial):**

| Tabla | Contenido |
|---|---|
| `agent_conversations` | Conversaciones por usuario (`user_id`, `title`) |
| `agent_messages` | Mensajes `user` / `assistant` / `tool` (con `tool_name`, `tool_result`, `draft_id`) |
| `agent_drafts` | Borradores: snapshot de cliente/importes, `status`, `expires_at`, `confirmed_invoice_id` (unique) |
| `agent_draft_items` | Ítems del borrador (snapshot con `base_unit_price`, `price_adjust_percent`, `unit_price`, `total_price`) |
| `agent_action_logs` | Auditoría de tools (ok/error/denied) y confirmaciones (con `draft_id`, `invoice_id`) |

---

## 2. Variables de entorno (`backapi/.env`)

```dotenv
AGENT_ENABLED=true
LLM_BASE_URL=http://127.0.0.1:8081/v1
LLM_MODEL=local
LLM_API_KEY=local
LLM_TIMEOUT=120
LLM_MAX_TOKENS=1000
AGENT_MAX_TOOL_ROUNDS=8
AGENT_ROLES=admin,vendedor
AGENT_DRAFT_TTL_HOURS=24
```

| Variable | Default | Qué hace |
|---|---|---|
| `AGENT_ENABLED` | `false` en `.env.example` | **Interruptor maestro.** `false` → todos los endpoints `/api/agent/*` responden 503, el FAB no aparece en la UI y el sistema queda igual que sin la funcionalidad. `POST /api/agent/drafts/{id}/confirm` sigue disponible para facturar borradores ya existentes. |
| `LLM_BASE_URL` | `http://127.0.0.1:8081/v1` | Base de la API OpenAI-compatible de `llama-server`. **8081** para no chocar con el SPA local en 8080 (ver §3). |
| `LLM_MODEL` | `local` | `id` que expone `llama-server` en `GET /v1/models` (el wrapper devuelve siempre `local`, independiente del preset activo). |
| `LLM_API_KEY` | `local` | Se envía como `Authorization: Bearer …`. Con `llama-server` local sin auth es un placeholder; no es una credencial real. |
| `LLM_TIMEOUT` | `120` | Timeout (segundos) por request al LLM. |
| `LLM_MAX_TOKENS` | `1000` | Máximo de tokens de salida por turno. |
| `AGENT_MAX_TOOL_ROUNDS` | `8` | Tope de iteraciones de tool-calling por mensaje (evita bucles/cuelgues). |
| `AGENT_ROLES` | `admin,vendedor` | Roles con acceso al asistente (los mismos que facturan). `deposito`, `cliente`, `distribuidor` → 403. |
| `AGENT_DRAFT_TTL_HOURS` | `24` | Vigencia de un borrador. Vencido → no se puede confirmar (409). |

> Tras cambiar `.env` en un entorno con caché de configuración hay que ejecutar
> `php artisan config:clear` (o `php artisan config:cache` para regenerarla).

---

## 3. Servidor LLM local (`llama.cpp` con systemd)

El modelo corre como servicio `llama-server` y **escucha sólo en localhost:8081**.
El puerto 8081 evita el conflicto con el SPA en 8080 (riesgo R9 de la auditoría).

Archivo de configuración del servicio: `/etc/llama-server.env`

```dotenv
LLAMA_PORT=8081
LLAMA_SERVE_PRESET=lfm3vl
```

### Cambiar de modelo / preset

```bash
./llama-switch.sh qwen35        # o cualquier preset del script:
# qwen3 | qwen35 | gemma4 | lfm3 | lfm3-bf16 | lfm3vl | nemotron |
# vl8b | moe35b | cuda | agents | agents-q8
```

El script edita `LLAMA_SERVE_PRESET` en `/etc/llama-server.env`, reinicia el
servicio y espera a que `/health` responda. Al terminar muestra la IP/puerto y el
modelo.

```bash
./llama-switch.sh lfm3vl
```

### Verificación rápida

```bash
systemctl is-active llama-server                     # active
curl -s http://127.0.0.1:8081/health                 # {"status":"ok"}
curl -s http://127.0.0.1:8081/v1/models              # data[0].id == "local"
systemctl status llama-server --no-pager             # estado del proceso
journalctl -u llama-server -n 50 --no-pager          # últimos logs
```

### Preset actual y rendimiento

- Preset verificado con tool-calling nativo: **`lfm3vl`** (responde `id: local`).
- El tool-calling nativo de llama.cpp funciona (D5 resuelto): el modelo invoca
  las tools del whitelist y el backend las ejecuta. No hace falta el fallback de
  JSON estricto.
- **Latencia esperada:** ~50–100 s por turno con 3–4 tools (CPU/GPU mixta). Es
  normal que el indicador "Pensando…" dure decenas de segundos. Si se corta por
  timeout, subir `LLM_TIMEOUT` o usar un preset más liviano.

### Levantar el entorno local (sin Apache)

```bash
cd /home/ryzen/Documentos/briand2-main
php -S 127.0.0.1:8080 router.php    # SPA en / y API en /backapi/*
```

El SPA se sirve desde `index.html` + `assets/` de la raíz (build de Vite). Para
recompilar el frontend tras cambios:

```bash
cd frontend
npm ci && npm run build             # requiere Node 20+; escribe en ../
```

---

## 4. Habilitar / deshabilitar

```bash
# Apagar el asistente (el sistema queda como antes):
cd backapi
sed -i 's/^AGENT_ENABLED=.*/AGENT_ENABLED=false/' .env
php artisan config:clear

# Encender:
sed -i 's/^AGENT_ENABLED=.*/AGENT_ENABLED=true/' .env
php artisan config:clear
```

Comportamiento con `AGENT_ENABLED=false`:

- `POST /api/agent/chat`, `GET /api/agent/conversations`,
  `…/messages`, `GET /api/agent/drafts/{id}` → **503** con mensaje amigable.
- El componente `AgentChat` consulta `/api/agent/conversations` al montar, recibe
  503 y **no renderiza el FAB** (cero superficie visible).
- `POST /api/agent/drafts/{id}/confirm` **sigue funcionando** para que un borrador
  ya preparado pueda facturarse aunque el LLM esté apagado.

---

## 5. Endpoints del agente (bajo `/backapi/api`)

Todos requieren `Authorization: Bearer <token de Sanctum>` + rol en `AGENT_ROLES`
+ `throttle:30,1` (30 requests/minuto por usuario).

| Método | Ruta | Respuesta / notas |
|---|---|---|
| `POST` | `/agent/chat` | Body `{message, conversation_id?}`. Devuelve `{conversation_id, reply, used_tools, draft_id, quote_id}`. Errores: 422 body inválido, 401 sin token, 403 rol, 503 deshabilitado, 502 error del LLM (con `reply` amigable). |
| `GET` | `/agent/conversations` | Lista (máx. 50) de conversaciones propias con `title` y `updated_at`. |
| `GET` | `/agent/conversations/{id}/messages` | Historial propio: mensajes con `role`, `content`, `tool_name`, `draft_id`. Conversación ajena → 404. |
| `GET` | `/agent/drafts/{id}` | Detalle de borrador propio (aplica expiración perezosa). Ajeno → 404. |
| `POST` | `/agent/drafts/{id}/confirm` | Confirma y factura. **Sólo humano.** 201 `{message, invoice, stock_warnings, price_changes}`; 409 `price_changed:true` con `price_changes` + `draft` actualizado (no facturó: revisar y reconfirmar); 409 ya facturado / vencido / cancelado / en curso; 404 ajeno; 403 rol; 401 sin token. |

### Flujo de estados de un borrador

```
pending ──(confirm: precios ok)──► confirming ──► confirmed
   │                                    │
   │                                    └─(error)──► pending (rollback)
   ├──(TTL vencido / consulta)──► expired
   └──(cancelado)──► cancelled
```

- La transición `pending → confirming` es un **CAS** (`UPDATE … WHERE status='pending'`);
  si otra petición ya la tomó → 409. Además `agent_drafts.confirmed_invoice_id`
  es **UNIQUE**: una sola factura por borrador incluso a nivel de BD.
- Si el precio del catálogo cambió desde que se preparó el borrador, `confirm`
  devuelve **409 `price_changed`**, actualiza el snapshot del borrador al precio
  vigente y vuelve a `pending`. El usuario ve el nuevo resumen y debe confirmar
  de nuevo.
- Si la cantidad supera el stock, se **advierte** en `stock_warnings` y la factura
  se crea igual (decisión D2; el sistema no descuenta stock en ningún flujo).

### Presupuestos desde pedidos informales (FASE 9)

El flujo más usado: el vendedor pega el listado informal de un pedido en el chat
(ej. `"Pedido para Juan Pérez:\n10 bolsas de cemento\n5 discos de corte 4.5"`).

1. El orquestador pide al modelo interpretar cada línea (cantidad + descripción) y
   llamar **`analizar_pedido`** con todo el pedido y el cliente mencionado. Esa tool,
   en una sola llamada, busca cada descripción en el catálogo y el cliente, clasifica
   cada ítem/cliente como `unico | varios | sin_resultados | sin_datos` y devuelve
   candidatos (sólo id, nombre y código) y `faltantes`. No devuelve precios, totales
   ni stock: en esta etapa el foco es reconocer **cantidades, productos y cliente**.
2. Si falta el cliente, hay productos ambiguos (`varios`) o no encontrados
   (`sin_resultados`), devuelve `listo_para_crear=false` + `faltantes` y el agente
   **pregunta al vendedor** (para qué cliente es, cuál de los productos, otra
   descripción o código). Nunca elige un producto al azar ni supone.
3. Cuando todo está resuelto, `analizar_pedido` devuelve `listo_para_crear=true` y
   `propuesta` con `customer_id`, `product_id`, nombre y cantidad; el agente muestra
   el cliente y la lista de productos con cantidades (sin precios ni stock) y pide
   **confirmación explícita del vendedor**.
4. Recién con la confirmación del vendedor, el agente vuelve a llamar
   `analizar_pedido` (IDs frescos) y llama **`crear_presupuesto`**, que crea
   un registro real en `quotes` + `quote_items` a través de `QuoteService` (mismo
   camino que el formulario manual). Los precios y totales se calculan en el
   servidor (`PricingService`) en este paso y se devuelven recién en el resultado
   de `crear_presupuesto`.
   - **Asignación de vendedor (admin):** si el usuario actual es `admin`,
     `analizar_pedido` incluye `vendedores` (id, nombre, `role_label`, `actual`;
     vendedores y administradores) y el agente pregunta en el paso 4 **a qué
     vendedor asignar** el presupuesto (incluye al propio admin). `crear_presupuesto`
     exige `seller_id` para admin: si falta, responde error `Falta seller_id…`
     con las opciones. Un `vendedor` autenticado siempre crea a su nombre
     (cualquier `seller_id` enviado se ignora). El `seller_id` debe tener rol
     `admin` o `vendedor`.
   - `estado = pendiente`, `valid_until = hoy + 15 días`, `seller_id` = usuario
     autenticado, `tax_rate` default 0 (o el indicado, normalizado si viene fracción),
     `payment_method` default `efectivo`.
   - Solo acepta `customer_id` + `items: [{product_id, quantity}]` (más `tax_rate`,
     `payment_method`, `notes` opcionales): **los precios/importes los calcula el
     servidor**; cualquier importe inyectado por el LLM se ignora.
   - Cliente inactivo, cantidades inválidas o productos inexistentes → error amigable
     y no se persiste nada.
   - **No crea facturas ni modifica stock y en esta etapa no devuelve advertencias de
     stock** (el foco del presupuesto es cantidad/productos/cliente; D2 sigue vigente
     para el flujo de borradores de venta). El presupuesto queda visible/editable en
     **Presupuestos**; la tarjeta del chat (`QuoteSummaryCard`) muestra el resumen y
     el botón **"Abrir presupuesto"** (`/admin/presupuestos/{id}/editar` o
     `/vendedor/presupuestos/{id}/editar`). Desde ahí el vendedor puede editarlo,
     eliminarlo o convertirlo en factura con el botón existente del formulario.
   - Se audita en `agent_action_logs` (`action=crear_presupuesto`, `quote_id`) y el
     mensaje tool guarda `quote_id` para renderizar la tarjeta en el historial.

También están disponibles las tools individuales `buscar_cliente`, `buscar_producto`,
`consultar_precio`, `consultar_stock`, `calcular_venta`, `preparar_borrador` y
`consultar_borrador` para consultas sueltas. La búsqueda de productos tolera texto
informal (plurales simples, artículos/preposiciones, cantidades incluidas) y ordena
por mejores coincidencias.

---

## 6. Pruebas

```bash
cd backapi
php artisan test                              # suite completa (~98 tests)
php artisan test tests/Unit/Agent tests/Feature/Agent   # sólo agente
```

- Los tests usan SQLite en memoria (`phpunit.xml` + `RefreshDatabase`) y
  `Http::fake` para el LLM: nunca tocan la BD de negocio ni el servidor real.
- Requiere extensión `php8.3-sqlite3` / `pdo_sqlite`.
- `tests/TestCase.php` fija `URL::forceRootUrl('http://localhost')` porque
  `APP_URL` lleva el prefijo `/backapi`; sin eso todas las rutas de test dan 404.
- Coberturas clave: whitelist, validación de argumentos, ownership, roles, 503,
  502, límite de rondas, cálculo de importes (`PricingService`), borradores,
  TTL, doble confirmación, `price_changed`, stock, auditoría, rate limit,
  inyección de prompts y regresión del flujo manual (`InvoiceStoreRegressionTest`).

Build del frontend:

```bash
cd frontend && npm ci && npm run build        # Node 20+
```

---

## 7. Seguridad operativa

- **No exponer `llama-server` a Internet.** Debe escuchar en `127.0.0.1` (o
  red interna) y el puerto no se abre en el firewall/security group del VPS.
  La API del agente la consume el backend Laravel, no el navegador directamente
  contra el LLM.
- El LLM **no tiene SQL, archivos, comandos ni acceso arbitrario**: cada tool es
  una clase registrada en `ToolRegistry::make()` con validación Laravel de
  argumentos. Un nombre fuera de la whitelist se deniega y se audita (`denied`).
- `crear_presupuesto` sólo crea presupuestos editables (`quotes`) con precios del
  servidor y bajo el usuario autenticado; no puede facturar ni tocar stock, y el
  prompt exige confirmación explícita del vendedor antes de invocarla.
- Los importes, precios, stock, `user_id`, `client_id` y `draft_id` se resuelven
  y validan siempre en el servidor; el LLM sólo aporta IDs y cantidades.
- No se registran prompts ni datos sensibles en logs de error; los errores del
  LLM se traducen a mensajes amigables sin filtrar la URL/servidor.
- CORS no se tocó (`config/cors.php` existente); el agente es same-origin bajo
  `/backapi/api/agent/*`.
- Rate limiting: `throttle:30,1` sólo en el grupo `/api/agent/*`.
- `backapi/.htaccess` sigue bloqueando `.env`, `app/`, `config/`, `vendor/`, etc.
- Las conversaciones y borradores son privados por usuario (Policies:
  `AgentConversationPolicy`, `AgentDraftPolicy`); un acceso ajeno responde 404/“no encontrado”.

---

## 8. Backups y limpieza

El agente **no duplica datos comerciales**: facturas e ítems siguen viviendo sólo
en `invoices` / `invoice_items`. Las tablas `agent_*` contienen conversaciones,
borradores y auditoría.

Backup opcional de las tablas del agente (además del backup normal de la BD):

```bash
mysqldump -u ferreteria_app -p ferreteria \
  agent_conversations agent_messages agent_drafts agent_draft_items agent_action_logs \
  > backup_agent_$(date +%F).sql
```

- Borrar un borrador o una conversación **no** borra una factura ya confirmada:
  `confirmed_invoice_id` es una FK desde `agent_drafts` hacia `invoices`
  (`nullOnDelete`), y las facturas no referencian tablas `agent_*`.
- Limpieza manual opcional de conversaciones viejas (ej. > 90 días):

```sql
DELETE FROM agent_conversations WHERE updated_at < NOW() - INTERVAL 90 DAY;
-- agent_messages / borradores de conversaciones eliminadas:
-- revisar primero; agent_drafts.conversation_id queda NULL (nullOnDelete).
```

---

## 9. Troubleshooting

| Síntoma | Causa probable | Qué hacer |
|---|---|---|
| `503` en `/api/agent/*` y no aparece el FAB | `AGENT_ENABLED=false` | Poner `AGENT_ENABLED=true` en `backapi/.env` y `php artisan config:clear`. |
| `502` con "El servidor de IA devolvió una respuesta inválida o incompleta." | `llama-server` caído, puerto equivocado o respuesta no OpenAI | `systemctl is-active llama-server`, `curl http://127.0.0.1:8081/health`, verificar `LLM_BASE_URL` y que `curl …/v1/models` devuelva `local`. |
| Respuesta tarda > 2 min / timeout | Modelo grande o 4-5 tools en CPU | Es esperable ~50–100 s por turno con `lfm3vl`. Subir `LLM_TIMEOUT`, simplificar el pedido o cambiar a un preset más liviano (`./llama-switch.sh lfm3`). |
| "Llegué al límite de pasos para esta consulta." | Se agotó `AGENT_MAX_TOOL_ROUNDS` | Simplificar el pedido o subir `AGENT_MAX_TOOL_ROUNDS` (default 8). Si ya se creó un borrador o presupuesto, el mensaje indica "Guardé el borrador (nº N)…" / "Creé el presupuesto (nº N)…". |
| El borrador guarda IVA mal (0.21 en vez de 21) | El LLM envía la tasa como fracción | Ya está normalizado: `PricingService::normalizeTaxRate()` convierte valores en (0,1) a porcentaje y deja `tax_rate_note` en la respuesta. El prompt además pide porcentaje entero. |
| Confirmar devuelve `409 price_changed` | Cambió el precio del producto desde que se preparó el borrador | Es intencional: no se facturó. El borrador se actualizó al precio vigente; revisar la tarjeta y volver a confirmar. |
| Confirmar devuelve `409` "ya fue facturado" / "venció" | Doble click o TTL vencido | Verificar en la tarjeta el estado (`Facturado`/`Vencido`). Si venció, pedir un borrador nuevo al asistente. |
| `429 Too Many Requests` | Más de 30 requests/minuto del mismo usuario al agente | Esperar un minuto. El límite es sólo para `/api/agent/*`. |
| El FAB no aparece aun con `AGENT_ENABLED=true` | Usuario sin rol permitido, caché de config, o build viejo del SPA | Roles habilitados en `AGENT_ROLES` (`admin,vendedor`). `php artisan config:cache`. Recompilar frontend (`npm run build`) y desplegar `index.html` + `assets/`. |
| `routing` 404 en todos los tests | `APP_URL` con prefijo `/backapi` en `phpunit.xml`/entorno | Mantener `URL::forceRootUrl('http://localhost')` en `tests/TestCase.php`. |
| Error al compilar frontend con Node 18 | `@tailwindcss/oxide` exige Node ≥ 20 | Usar Node 20+ (`node --version`). En local se instaló Node 20 vía NodeSource. |

---

## 10. Checklist de despliegue (VPS)

1. **Código:** `git pull` (o `./deploy.sh`). El build del frontend ya viene
   commiteado en la raíz (`index.html` + `assets/`); si el frontend cambió,
   recompilar en local con Node 20+ antes de commitear: `npm ci && npm run build`.
2. **Backend:** `cd backapi && composer install --no-dev --optimize-autoloader`.
3. **Migraciones:** `php artisan migrate --force` (crea las tablas `agent_*`;
   aditivo, no borra datos).
4. **`.env` de producción:** copiar el bloque de §2 con `AGENT_ENABLED=false`
   hasta validar que el LLM funciona; `LLM_BASE_URL=http://127.0.0.1:8081/v1`,
   `LLM_MODEL=local`, `LLM_API_KEY` no vacío.
5. **LLM:** instalar/levantar `llama-server` con systemd en el mismo VPS
   escuchando **sólo** en `127.0.0.1:8081` (no abrir el puerto en el firewall).
   Verificar `curl -s http://127.0.0.1:8081/health`.
6. **Caché Laravel:** `php artisan config:cache && php artisan route:cache && php artisan view:cache`.
7. **Permisos:** `chown -R www-data:www-data /var/www/ferreteriad2`.
8. **Tests:** `cd backapi && php artisan test` (requiere `pdo_sqlite`).
9. **Habilitar:** poner `AGENT_ENABLED=true` en `backapi/.env` y
   `php artisan config:cache` (o `config:clear`).
10. **Smoke test:**
    - Login de admin/vendedor → aparece el FAB "Asistente".
    - `GET /backapi/api/agent/conversations` con token → 200.
    - Pedir un borrador por chat → aparece la tarjeta con "Pendiente de confirmación".
    - "Revisar borrador" → ítems y totales.
    - "Confirmar venta" → "Sí, confirmar venta" → tarjeta "Facturado" + nº de factura.
    - Verificar en Facturas que la factura coincide con el flujo manual.
    - Verificar que un rol `deposito` recibe 403 y que un borrador ajeno da 404.
11. **Rollback:** `AGENT_ENABLED=false` + `config:cache`. Las tablas `agent_*`
    pueden dejarse (inofensivas); las facturas confirmadas siguen en `invoices`.

---

## 11. Historial de implementación

| Fase | Estado | Resumen |
|---|---|---|
| FASE 1 — Auditoría | ✅ | Informe `docs/AI_AGENT_AUDIT.md` con riesgos y plan. |
| FASE 2 — `LlmClient` + config | ✅ | Cliente OpenAI-compatible (`Http`), configuración `AGENT_*`/`LLM_*`, `LlmException`. |
| FASE 3 — Orquestador + tools de consulta | ✅ | `ToolRegistry`, `AgentOrchestrator`, `AgentController`, tools públicas, persistencia de conversaciones y auditoría. |
| FASE 4 — Borradores | ✅ | Tablas `agent_drafts`/`agent_draft_items`, `PricingService`, `calcular_venta`, `preparar_borrador`, `consultar_borrador`, endpoint de detalle. |
| FASE 5 — Confirmación con facturación | ✅ | `InvoiceService`, refactor de `InvoiceController` con regresión, `confirm`, revalidación de precio/stock, doble confirmación, auditoría. |
| FASE 6 — Interfaz conversacional | ✅ | `api/agent.js`, `AgentChat`, `MessageList`, `DraftSummaryCard`, montaje en `main.jsx`. |
| FASE 7 — Seguridad y pruebas | ✅ | Policies de ownership, tests de rate limit, inyección de prompts, argumentos maliciosos, deshabilitado. |
| FASE 8 — Documentación | ✅ | Este runbook + secciones en `README.md` + `docs/AI_AGENT_AUDIT.md`. |
| FASE 9 — Presupuestos desde pedido informal | ✅ | `QuoteService` (extraído de `QuoteController` con regresión), tools `analizar_pedido` / `crear_presupuesto`, `quote_id` en mensajes/auditoría/chat, `QuoteSummaryCard` y flujo conversacional con confirmación del cliente (sin advertencia de stock en esta etapa). |
