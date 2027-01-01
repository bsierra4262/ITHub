# Endpoints REST — ITHub API

Estado **real** a partir de `api/src/Bootstrap/Routes.php` al 2026-05-26.

**Base URL:** `/api/v1`
**Auth:** Bearer JWT en header `Authorization`. Refresh en cookie HttpOnly `refresh_token` con path `/api/v1/auth`.
**Formato:** JSON UTF-8.
**Rate limits:** `login` 5/15min email + 20/15min IP · `general` 120/min.

Convenciones de respuesta:

```jsonc
// éxito
{ "data": ..., "meta": { ... } }

// error
{ "error": { "code": "VALIDATION_ERROR", "message": "...", "details": [...] } }
```

Códigos de roles: `admin`, `cobranzas`, `ventas`, `visualizador`.
Salvo aclaración, todo lo no-auth requiere JWT válido y aplica `general` rate limit.

---

## Health

| Método | Path | Auth | Roles | Descripción |
|---|---|---|---|---|
| GET | `/health` | No | — | Ping de liveness (DB + versión) |

---

## Auth (`/auth`)

| Método | Path | Auth | Roles | Rate | Descripción |
|---|---|---|---|---|---|
| GET | `/auth/metodos` | No | — | — | Con qué se ingresa: `{ithub: bool, google: bool}`. Lo consulta la pantalla de ingreso |
| GET | `/auth/ithub/login` | No | — | `general` | Redirige a ITHub (OpenID Connect, código + PKCE S256). `?next=/ruta` interna para volver. Ver `docs/ithub-login-setup.md` |
| GET | `/auth/ithub/callback` | No | — | `general` | Vuelta de ITHub: valida `state`, canjea el código, valida el id_token, aplica el rol del claim `rol`, setea las cookies y redirige al frontend. Si falla, redirige a `/login/?aviso=<motivo>` |
| POST | `/auth/ithub/logout` | No (firma del `logout_token`) | — | — | Aviso de cierre de ITHub (back-channel logout, form-urlencoded). 200 si se procesó, 400 si el token no es válido |
| POST | `/auth/google` | No | — | `login` | **Solo sin ITHub configurado** (con ITHub responde `GOOGLE_LOGIN_DISABLED`). `{credential}` (ID token de Google) → access JWT + cookie refresh. Solo cuentas Workspace del dominio y usuarios ya existentes. Errores: `GOOGLE_LOGIN_DISABLED`, `GOOGLE_TOKEN_INVALID`, `GOOGLE_EMAIL_UNVERIFIED`, `GOOGLE_DOMAIN`, `GOOGLE_USER_NOT_FOUND`, `USER_INACTIVE`, `ACCOUNT_LOCKED` |
| POST | `/auth/refresh` | Cookie | — | `refresh` | Rota refresh y devuelve nuevo access. Con ITHub: `ITHUB_SESION_CERRADA` si ITHub avisó el cierre, `ITHUB_REQUERIDO` para sesiones abiertas antes por Google |
| POST | `/auth/logout` | Cookie | — | — | Revoca el refresh actual. Con ITHub responde 200 con `{logout_url}` (salida de la sesión única); sin ITHub, 204 |
| GET | `/auth/me` | JWT | todos | — | Perfil del usuario |
| POST | `/auth/logout-all` | JWT | todos | — | Revoca toda la familia de refresh tokens del user |

---

## Clientes (`/clientes`)

| Método | Path | Roles | Descripción |
|---|---|---|---|
| GET | `/clientes` | todos | Lista paginada · query: `search`, `activo`, `page`, `per_page` |
| GET | `/clientes/{id}` | todos | Detalle |
| GET | `/clientes/{id}/facturas` | todos | Facturas del cliente · query: `estado`, `from`, `to`, `page` |
| POST | `/clientes` | admin, ventas | Alta |
| PUT | `/clientes/{id}` | admin, ventas | Edición |
| DELETE | `/clientes/{id}` | admin | Soft delete |

---

## Facturas (`/facturas`)

| Método | Path | Roles | Descripción |
|---|---|---|---|
| GET | `/facturas` | todos | Lista paginada · query: `search`, `cliente_id`, `tipo`, `estado`, `moneda`, `from`, `to`, `vencidas`, `page`, `per_page`, `sort` |
| GET | `/facturas/{id}` | todos | Detalle (con cliente + adjuntos) |
| GET | `/facturas/{id}/historial` | todos | Auditoría de la factura |
| POST | `/facturas` | admin, ventas | Alta |
| PUT | `/facturas/{id}` | todos | Edición — permisos finos resueltos en service (cobranzas edita subset: `fecha_pago`, `total_cobrado`, `observaciones`) |
| PATCH | `/facturas/{id}/check-cobranza` | admin, cobranzas | Marcar/desmarcar check de cobranza |
| DELETE | `/facturas/{id}` | admin | Soft delete |

---

## Servicios (`/servicios`)

CRUD y acciones de estado.

| Método | Path | Roles | Descripción |
|---|---|---|---|
| GET | `/servicios` | todos | Lista paginada · query: `cliente_id`, `tipo`, `estado`, `search`, `page` |
| GET | `/servicios/{id}` | todos | Detalle (con cliente, cuotas y ajustes) |
| POST | `/servicios` | admin, ventas | Alta + cronograma inicial generado |
| PUT | `/servicios/{id}` | admin, ventas | Edición de cabecera |
| DELETE | `/servicios/{id}` | admin | Soft delete |
| PATCH | `/servicios/{id}/pausar` | admin, ventas | Pausa el servicio (las cuotas no se generan) |
| PATCH | `/servicios/{id}/reanudar` | admin, ventas | Reanuda · body: `{ "modo": "correr_cronograma" \| "cancelar_pendientes" }` |
| PATCH | `/servicios/{id}/cancelar` | admin, ventas | Cancela servicio (cuotas pendientes → `cancelada`) |
| POST | `/servicios/{id}/extender` | admin, ventas | Extiende `fecha_fin` y genera cuotas nuevas |

### Negocios ganados en el CRM (`/crm`, admin + ventas)

El negocio nace y se gana en el CRM; acá se le cargan las cuotas. La API consulta al CRM con un pedido
firmado (`Services\CrmClient`, `CRM_API_KEY` y `CRM_API_SECRET`); no guarda copias. Sin esas variables
la integración queda apagada.

- `GET /crm/negocios-pendientes` — ganados en el CRM que no tienen servicio. `meta.habilitado` dice si está configurado. `502 CRM_NO_DISPONIBLE` si el CRM no contesta.
- `POST /crm/negocios/{id}/cliente` — el cliente con el CUIT de la empresa; lo crea si no existe.
- `POST /servicios` acepta `crm_negocio_id`: tiene que seguir ganado en el CRM y no estar ya cargado.

### Cuotas (`/servicios/{id}/cuotas/{cid}`)

| Método | Path | Roles | Descripción |
|---|---|---|---|
| PATCH | `…/cuotas/{cid}` | admin | Edita importe/fecha de una cuota pendiente |
| PATCH | `…/cuotas/{cid}/omitir` | admin | Marca como `omitida` |
| PATCH | `…/cuotas/{cid}/cancelar` | admin | Marca como `cancelada` |
| POST | `…/cuotas/{cid}/facturar` | admin, ventas | Crea factura desde la cuota → `factura_id` y estado `facturada` · con componentes variables: `componentes: [{id, cantidad?, importe?, nota?}]` |
| PATCH | `…/cuotas/{cid}/preferencias` | admin, ventas | Override de la cuota · body: `facturacion_automatica` y/o `recordatorios_clientes` (`true`, `false` o `null` = heredar) |

### Próximas a facturar

| Método | Path | Roles | Descripción |
|---|---|---|---|
| GET | `/cuotas-proximas` | todos | Cuotas pendientes de servicios activos hasta `dias` hacia adelante (default 45) · query: `dias`, `cliente_id` · cada una con `facturacion {automatica, origen}`, `recordatorios {activos, origen}` (`origen`: cuota / servicio / global / componentes), `lista_para_facturar` y `fecha_cumplida` |
| GET | `/preferencias-facturacion` | todos | Valores generales de `facturacion_automatica` y `recordatorios_clientes` |

### Ajustes de tarifa (`/servicios/{id}/ajustes`)

| Método | Path | Roles | Descripción |
|---|---|---|---|
| GET | `…/ajustes` | todos | Lista ajustes del servicio |
| POST | `…/ajustes` | admin, ventas | Crea ajuste · body: `{ tipo, fecha_aplicacion, cuota_desde_id, importe_nuevo \| porcentaje, observaciones }` |
| POST | `…/ajustes/{aid}/aplicar` | admin, ventas | Aplica el ajuste (recalcula cuotas pendientes ≥ `cuota_desde_id`) |
| DELETE | `…/ajustes/{aid}` | admin | Elimina un ajuste no aplicado |

---

## Dashboard (`/dashboard`)

### Facturación

| Método | Path | Roles | Descripción |
|---|---|---|---|
| GET | `/dashboard/kpis` | todos | DSO, ADD, tasa recuperación, total emitido, total cobrado, etc. · query: `from`, `to`, `moneda` |
| GET | `/dashboard/tendencias` | todos | Serie temporal facturado vs cobrado · query: `granularidad` (`mes` / `trimestre`), `from`, `to` |
| GET | `/dashboard/aging` | todos | Buckets de vencimiento: corriente, 1–30, 31–60, 61–90, >90 |
| GET | `/dashboard/top-clientes` | todos | Top N por facturación · query: `limit`, `from`, `to` |
| GET | `/dashboard/distribucion-tipo` | todos | Reparto por tipo de factura |
| GET | `/dashboard/distribucion-moneda` | todos | Reparto ARS vs USD |

### Servicios (Chunk 7)

| Método | Path | Roles | Descripción |
|---|---|---|---|
| GET | `/dashboard/servicios-activos` | todos | Conteo de servicios vigentes (activos + pausados) con desglose por tipo + cantidad de indefinidos |
| GET | `/dashboard/cuotas-mes` | todos | Cuotas pendientes a facturar en el mes corriente · query: `mes=YYYY-MM` (opcional, default mes actual) |
| GET | `/dashboard/ajustes-proximos` | todos | Ajustes de tarifa programados aún no aplicados · query: `dias=N` (default 30, max 365) |
| GET | `/dashboard/mrr` | todos | MRR/ARR estimado de mantenimientos activos, desglosado por moneda (sin conversión consolidada) |

**Flexibilidad del módulo (`ServiciosMetricsService`):** las definiciones que más probablemente cambien están como constantes públicas. Modificar la métrica = editar una sola constante:

- `ESTADOS_VIGENTES` — qué estados cuentan en `/servicios-activos` (hoy: `activo + pausado`)
- `ESTADOS_PARA_MRR` — qué estados suman al MRR (hoy: solo `activo`)
- `DIAS_POR_MES_NORMALIZACION` — divisor para normalizar `intervalo_dias` a mensual (hoy: 30)
- `VENTANA_AJUSTES_DIAS_DEFAULT` — ventana por defecto de ajustes próximos (hoy: 30)

---

## Cobranza (`/cobranza`)

Roles: admin + cobranzas. Es la única vía por la que una propuesta se convierte en un cobro.

| Método | Path | Descripción |
|---|---|---|
| GET | `/cobranza/pendientes` | Facturas sin cobrar (emitidas / vencidas) con sus propuestas pendientes y la última revisión · query: `cliente_id`, `search`, `con_propuesta`, `vencidas` |
| GET | `/cobranza/facturas/{id}` | Detalle para el modo confirmación: saldo, contacto de cobranza e historial completo de propuestas |
| GET | `/cobranza/movimientos` | Movimientos de los extractos cargados · query: `extracto_id`, `tipo` (`credito` default / `no_debito` / otro = todos), `texto`, `importe_min`, `importe_max`, `fecha_desde`, `fecha_hasta`, `sin_imputar`, `page`, `per_page` · cada uno con `imputado` y `disponible` |
| POST | `/cobranza/propuestas` | Propuesta manual (`origen: manual`) · body: `factura_id`, `disposicion`, `criterio`, `extracto_linea_id` o `movimiento {fecha, importe, texto, banco}`, `importe_imputado`, `retenciones` |
| POST | `/cobranza/propuestas/{id}/confirmar` | Confirma (o corrige y confirma) · body opcional: `disposicion`, `extracto_linea_id` / `movimiento`, `importe_imputado`, `retenciones`, `cierra`, `nota_revision` (obligatoria si cambia la disposición) → `{propuesta, factura}` |
| POST | `/cobranza/propuestas/{id}/descartar` | Descarta sin tocar la factura · body: `nota_revision` |
| GET | `/cobranza/extractos` | Extractos cargados, con cantidad de movimientos y créditos |
| POST | `/cobranza/extractos` | Carga un extracto (multipart): `archivo` (PDF), `banco`, `cuenta`, `periodo_desde`, `periodo_hasta`, `paginas`, `lineas` (JSON con `pagina`, `texto`, `x0`, `y0`, `x1`, `y1` de cada renglón) · 409 `EXTRACTO_DUPLICADO` |
| POST | `/cobranza/extractos/analizar` | Reconoce un PDF antes de cargarlo, sin guardar nada · body: `lineas` (los mismos renglones que la carga), `nombre_archivo`, `sha256` → `banco`, `cuenta`, `periodo_desde`, `periodo_hasta`, `periodo_declarado`, `movimientos`, `creditos`, `debitos`, `sin_tipo`, `duplicado`. Lo no reconocido viene en `null` |
| GET | `/cobranza/extractos/{id}` | Datos de un extracto |
| GET | `/cobranza/extractos/{id}/lineas` | Renglones del extracto |
| GET | `/cobranza/extractos/{id}/archivo` | El PDF (inline, sin caché) |
| DELETE | `/cobranza/extractos/{id}` | **Solo admin.** Borra el extracto y su archivo · 409 `EXTRACTO_CON_PROPUESTAS` si tiene propuestas pendientes |

---

## Conector de Claude (MCP + OAuth)

Dirección del conector: `<APP_URL>/api/v1/mcp`. Detalle de seguridad en `docs/seguridad.md` §21.

### Servidor MCP

| Método | Path | Auth | Descripción |
|---|---|---|---|
| POST | `/mcp` | token del conector (`Authorization: Bearer ithub_at_…`) | JSON-RPC (Streamable HTTP sin estado): `initialize`, `ping`, `tools/list`, `tools/call`. Sin token: 401 + `WWW-Authenticate` con `resource_metadata` |
| GET / DELETE | `/mcp` | | 405 (no hay sesiones ni SSE) |

Herramientas (todas de lectura salvo las dos últimas, que solo dejan o retiran propuestas): `resumen`, `estadisticas`, `buscar_clientes`, `ver_cliente`, `buscar_facturas`, `ver_factura`, `buscar_negocios`, `ver_negocio`, `proximas_a_facturar`, `cobranza_pendientes`, `listar_extractos`, `movimientos_extracto`, `renglones_extracto`, `proponer_cobranza`, `retirar_propuesta`.

### OAuth 2.1 (público, sin sesión web)

| Método | Path | Descripción |
|---|---|---|
| GET | `/.well-known/oauth-protected-resource[/api/v1/mcp]` | Metadata del recurso (RFC 9728). También bajo `/api/v1/.well-known/…` |
| GET | `/.well-known/oauth-authorization-server[/api/v1]` | Metadata del servidor de autorización (RFC 8414). También bajo `/api/v1/.well-known/…` |
| POST | `/oauth/register` | Registro dinámico. Solo acepta las redirect URIs de Claude |
| GET | `/oauth/authorize` | Valida la solicitud (PKCE S256 obligatorio) y redirige a `<FRONTEND_URL>/conectar/` |
| POST | `/oauth/token` | `authorization_code` y `refresh_token` (form-urlencoded). Refresh rotativo |
| POST | `/oauth/revoke` | Revoca la conexión del token dado |

### OAuth (con sesión web)

| Método | Path | Roles | Descripción |
|---|---|---|---|
| GET | `/oauth/solicitud` | todos | Datos de la solicitud para la pantalla de autorización (`puede_conectar` según `MCP_ROLES`) |
| POST | `/oauth/consentir` | todos (permitir: solo `MCP_ROLES`) | body: `solicitud {…}`, `decision` (`permitir` / `cancelar`) → `{redirect_to}` |
| GET | `/oauth/conexiones` | todos | Conexiones activas (admin ve todas, el resto las propias) + `url_conector` |
| DELETE | `/oauth/conexiones/{id}` | todos | Corta una conexión (admin cualquiera, el resto las propias) |

---

## Fallback

| Método | Path | Respuesta |
|---|---|---|
| `*` | `/{routes:.+}` | `404 { "error": { "code": "NOT_FOUND" } }` |

---

## Pendientes (no implementados aún)

Endpoints del spec original que **todavía no existen** en el router:

### Adjuntos (Google Drive)
- `GET /facturas/{id}/archivos` — listar adjuntos
- `POST /facturas/{id}/archivos` — subir multipart, crea estructura `Año/Mes/Cliente/` en Drive
- `GET /facturas/{id}/archivos/{aid}` — redirige a `drive_view_url`
- `DELETE /facturas/{id}/archivos/{aid}` — borra de Drive + tabla

### Exportes
- `GET /facturas/export?formato=xlsx|pdf|csv` — bajada del listado filtrado
- `GET /clientes/export?formato=xlsx|csv`
- `GET /servicios/{id}/cronograma/export?formato=xlsx|pdf`
- `GET /dashboard/export?formato=xlsx|pdf` — reporte ejecutivo

### Importación histórica (admin + ventas)
- `GET /facturas/import/plantilla` — xlsx con cabeceras, 2 filas de ejemplo y hoja de instrucciones
- `POST /facturas/import/preview` — multipart `archivo` (xlsx/csv, 5 MB, 2000 filas) → `{token, resumen, columnas_ignoradas, filas[{n, datos, cliente, cobrada, estado_previsto, errores}]}`.
  Nada se guarda. Cliente por CUIT; número único en la base y en el archivo; mismo validador que el alta manual.
- `POST /facturas/import/confirm` — `{token, omitir_con_error}` → crea las facturas en una transacción (todo o nada;
  con `omitir_con_error` solo las válidas). Token de 1 h, del usuario que hizo la preview. Las históricas no se
  asocian a cuotas; `cobrada`/`fecha_pago` → cobrada con check; vencimiento pasado → vencida; sino emitida.

### Config y administración
- `GET /config` — todas las claves (admin)
- `PUT /config/{clave}` — actualizar (admin)
- `GET /users` — listado (admin)
- `POST /users` — alta (admin)
- `PUT /users/{id}` — edición (admin)
- `DELETE /users/{id}` — desactivar (admin)

### Auditoría
- `GET /auditoria` — listado filtrable (admin) · query: `entidad`, `accion`, `user_id`, `from`, `to`

### Notificaciones (cron + endpoint manual)
- `POST /notificaciones/disparar` — endpoint protegido para correr cron manualmente desde panel admin
- Job CLI `scripts/cron_notificaciones.php` invocado por crontab Hostinger

### Servicios — mantenimientos indefinidos
- Job CLI `scripts/cron_rolling_window.php` — extiende cuotas mensualmente

Confirmar prioridad antes de implementar.
