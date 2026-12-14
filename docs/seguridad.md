# Arquitectura de seguridad — ITHub

> Documento de referencia para todo el equipo de desarrollo. Cualquier cambio que altere las garantías acá descritas requiere revisión.

Este documento describe las medidas de seguridad aplicadas en ITHub y cómo se mapean a **OWASP Top 10 (2021)**. Está pensado para defensa en profundidad: ningún control depende de un único mecanismo.

---

## 1. Modelo de amenazas resumido

**Activos protegidos:**
- Datos de facturación (montos, CUIT, fechas, contactos de cobranza)
- Credenciales de usuarios de la plataforma
- Token de Service Account de Google Drive
- Credenciales SMTP
- Acceso a la base de datos

**Actores hostiles considerados:**
- Atacante externo no autenticado (escaneo, fuerza bruta, injection)
- Atacante autenticado con rol limitado (escalada de privilegios)
- Atacante con acceso de red en LAN (MITM, sniffing)
- Insider con acceso a hosting (exfiltración)
- Bots automatizados (scraping, scanning)

---

## 2. Autenticación

### 2.1 Almacenamiento de passwords
- **bcrypt cost 12** (`password_hash($pw, PASSWORD_BCRYPT, ['cost' => 12])`)
- Rehash automático si baja el cost (`password_needs_rehash`)
- Nunca se loguea el password ni el hash

### 2.2 Política de complejidad
- Mínimo 12 caracteres
- Al menos 1 mayúscula, 1 minúscula, 1 dígito, 1 símbolo
- Bloqueo de los 1000 passwords más comunes (lista embebida)
- Validación tanto en frontend (UX) como en backend (autoridad)

### 2.3 JWT (access token)
- Algoritmo **HS256** (firma simétrica)
- Secret de **256 bits** generado con `random_bytes(32)`, almacenado en `.env`, rotable
- TTL **15 minutos**
- Claims: `sub` (user_id), `email`, `rol`, `iat`, `exp`, `jti`, `iss`, `aud`
- Validación obligatoria de `iss`, `aud`, `exp`, `nbf`
- Se transmite en header `Authorization: Bearer <jwt>` (nunca en URL ni en localStorage persistente)

### 2.4 Refresh token
- Token aleatorio de 256 bits (`random_bytes(32)`)
- **Guardado en DB como SHA-256** (`hash('sha256', $token)`)
- TTL **7 días**
- **Rotación obligatoria:** cada `/auth/refresh` invalida el refresh anterior y emite uno nuevo
- **Detección de reuso:** si llega un refresh ya marcado como `revoked_at`, se invalida toda la familia de tokens del usuario (posible robo) y se fuerza re-login
- Se transmite en **cookie HttpOnly + Secure + SameSite=Strict**, host-only (sin `Domain`, queda scoped a `apithub.intellihelp.tech`), `Path=/api/v1/auth`. La cookie CSRF (no-HttpOnly) sí lleva `Domain=.intellihelp.tech` para que el frontend en `ithub.intellihelp.tech` pueda leerla

### 2.5 Lockout / fuerza bruta
- No hay login con password, así que no hay credenciales que adivinar contra la API: la autenticación la hace Google
- `POST /auth/google` tiene rate limit de 20 intentos por IP cada 15 min
- Registro de cada intento rechazado en `auditoria` con acción `login_fallido` y el motivo
- Una cuenta con `locked_until` vigente no entra (se puede usar para bloquear a alguien a mano)

### 2.6 Sin passwords
- No existen `/auth/login` con password, `/auth/change-password` ni `/usuarios/{id}/reset-password`: se sacaron junto con la pantalla `/cambiar-password` y el script `reset_password.php`
- Alta de usuarios solo con email del dominio de Workspace (`GOOGLE_OAUTH_HOSTED_DOMAIN`); la API rechaza otros dominios
- `password_hash` sigue en la tabla por ser NOT NULL, pero se llena con el hash de un valor aleatorio y ningún endpoint lo valida
- `must_change_password` queda en la tabla sin uso (siempre `false`)

### 2.6b Login con Google (único login)
- Flujo de ID token de Google Identity Services (popup, sin redirect, sin client secret). Endpoint `POST /auth/google`
- La API verifica el token con `google/apiclient` (firma contra las claves públicas de Google, `exp`, `aud` = nuestro client id) y después exige: `email_verified`, `hd` **y** sufijo del email iguales al dominio configurado, usuario **existente y activo** en ITHub, sin lockout vigente. Nunca auto-registra
- Si pasa, abre la sesión (`AuthService::abrirSesion`): access en memoria, refresh en cookie HttpOnly, CSRF, auditoría con `via: google`
- Pantalla de consentimiento **Interna** en Google Cloud como segunda barrera (solo cuentas de la organización)
- Sin `GOOGLE_OAUTH_CLIENT_ID` el endpoint responde `GOOGLE_LOGIN_DISABLED` y **nadie puede entrar** (no hay camino alternativo)
- Detalle en `docs/google-login-setup.md`

### 2.6c Ingreso con ITHub (sesión única, si está configurado)
- Con `ITHUB_CLIENT_ID` + `ITHUB_CLIENT_SECRET` el ingreso es por ITHub (OpenID Connect, código + PKCE S256) y `POST /auth/google` queda apagado. Sin esas variables, todo sigue como en 2.6b
- Todo el flujo es server-side en la API: el canje del código (con el secreto, que vive solo en `api/.env` del servidor) y la validación del id_token. El frontend no ve tokens de ITHub
- id_token y logout_token: RS256 con la clave del `kid` de `/oauth/jwks` (caché 1 h, se vuelve a bajar si el kid no está), `iss`, `aud` = `facturacion`, `exp` (60 s de tolerancia) y `nonce`; el logout_token exige el evento de back-channel logout y que no traiga nonce. Algoritmos distintos de RS256 se rechazan (sin confusión HS256/none)
- `state`, `nonce` y verificador PKCE viajan en la cookie `ithub_oidc` (HttpOnly, Secure, `SameSite=Lax` porque la vuelta puede venir de Google vía ITHub, firmada con HMAC derivado de `JWT_SECRET`, 10 min, de un solo uso, `Path=/api/v1/auth/ithub`)
- `next` solo acepta rutas internas (sin esquema, host, `//` ni barra invertida): no hay open redirect
- ITHub decide el acceso y el rol (claim `rol`, uno de los 4 de la app). El usuario se crea en el primer ingreso; si existía, se le aplica el rol y se reactiva; todo queda en auditoría (`origen: ithub`)
- Back-channel logout: `POST /auth/ithub/logout` revoca los refresh de las sesiones con ese `sid` y las marca cerradas en `ithub_sesiones`; el access token lleva el `sid` y `JwtAuthMiddleware` lo rechaza en el pedido siguiente. Es la única ruta que acepta form-urlencoded (`JsonBodyMiddleware`): no usa cookies, la autentica la firma
- Con ITHub activo, las sesiones abiertas antes por Google no se renuevan (`ITHUB_REQUERIDO`): ITHub no podría cerrarlas
- Detalle en `docs/ithub-login-setup.md`

### 2.7 2FA TOTP (Fase 3)
- Tabla `users_2fa` opcional (no incluida en MVP)
- Algoritmo TOTP RFC 6238, 6 dígitos, ventana ±1
- Códigos de recuperación de un solo uso (10 códigos, hasheados)

---

## 3. Sesión en el cliente

### 3.1 Almacenamiento de tokens en navegador
| Token | Dónde | Por qué |
|---|---|---|
| Access JWT | Memoria (Zustand sin persistir) | Inmune a XSS persistente; se pierde al recargar pero se recupera automáticamente |
| Refresh | Cookie HttpOnly+Secure+SameSite=Strict | JavaScript no puede leerla; va sola en `/auth/refresh` |

> **No usamos `localStorage` ni `sessionStorage`** para tokens. La superficie de XSS en frontends modernos es demasiado grande para arriesgarse.

### 3.2 Flujo de recarga
1. Browser carga la app
2. `authStore` está vacío → llamada silenciosa `POST /auth/refresh` (cookie va sola)
3. Si 200 → access en memoria, continúa
4. Si 401 → redirige a `/login`

El refresh es **single-flight** en el cliente (`tryRefresh` en `lib/api.ts`): `hydrate()` y el interceptor de 401 comparten la misma promesa, y el interceptor de request espera un refresh en curso antes de salir sin `Authorization`. Dos refresh en paralelo con la misma cookie dispararían la detección de reuso del backend y cerrarían la sesión.

### 3.2b Sesión expirada a mitad de trabajo
- Si un refresh falla habiendo habido sesión (refresh vencido o familia revocada), `AppShell` **no desmonta la página**: muestra un aviso bloqueante "Tu sesión expiró" y deja lo que el usuario tenía en pantalla
- El botón lleva a `/login?next=<ruta actual>`; tras el login se vuelve a esa ruta. `next` solo acepta rutas internas (`/...`, sin `//` ni esquema) para no ser un open redirect
- Los forms de alta (factura, servicio) guardan un borrador en `sessionStorage` (`useFormDraft`) con debounce; se restaura al volver y se borra al guardar OK o cancelar. `sessionStorage` vive solo en la pestaña y nunca sale del browser

### 3.3 Logout
- `POST /auth/logout` → server marca `revoked_at` en el refresh actual y `Set-Cookie` con `Max-Age=0`
- Frontend limpia el `authStore` y redirige a `/login`
- `POST /auth/logout-all` revoca todos los refresh del usuario (panel de admin: "cerrar todas mis sesiones")

---

## 4. Transporte (HTTPS)

- **HTTPS obligatorio.** El backend redirige `http://` → `https://` con 301.
- **HSTS:** `Strict-Transport-Security: max-age=31536000; includeSubDomains; preload`
- TLS 1.2+ mínimo (configurar en Hostinger Panel → SSL)
- Certificados Let's Encrypt automáticos (Hostinger los provee)
- Renovación automática verificada mensualmente

---

## 5. Cabeceras de seguridad

Aplicadas globalmente por `SecurityHeadersMiddleware`:

```
Strict-Transport-Security: max-age=31536000; includeSubDomains; preload
X-Content-Type-Options: nosniff
X-Frame-Options: DENY
Referrer-Policy: strict-origin-when-cross-origin
Permissions-Policy: geolocation=(), camera=(), microphone=(), payment=()
Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'   (API: solo JSON, no renderiza nada)
X-Permitted-Cross-Domain-Policies: none
Cross-Origin-Opener-Policy: same-origin
Cross-Origin-Resource-Policy: same-site
```

Cabeceras removidas:
- `X-Powered-By` (PHP)
- `Server` (Apache, dejamos solo "Apache")

**Frontend** (static export, sin PHP): las cabeceras las pone el `.htaccess` versionado en `web/public/.htaccess` (Next lo copia a `out/` en cada build). Incluye HSTS, nosniff, `X-Frame-Options: DENY`, Referrer-Policy, Permissions-Policy y esta CSP:

```
Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://accounts.google.com; style-src 'self' 'unsafe-inline' https://accounts.google.com; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self' https://apithub.intellihelp.tech https://accounts.google.com; frame-src https://accounts.google.com; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'; upgrade-insecure-requests
```

- `'unsafe-inline'` en script/style: Next static export inyecta scripts y estilos inline y no hay nonces sin server. No se permite `eval`
- `font-src 'self'`: Saira se sirve local vía `next/font` (no se carga Google Fonts en runtime)
- `connect-src`: solo el propio origen, el API y Google. Si cambia el subdominio del API hay que actualizarla
- `https://accounts.google.com` en script/style/frame/connect: único origen externo, lo necesita el botón de "Iniciar sesión con Google" (ver 2.6b). Si se desactiva el login con Google se puede quitar

---

## 6. CORS

```
Access-Control-Allow-Origin: https://ithub.intellihelp.tech
Access-Control-Allow-Credentials: true
Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS
Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token
Access-Control-Max-Age: 86400
```

- Whitelist explícita por env (`FRONTEND_URL`)
- En desarrollo: `http://localhost:3000` también permitido si `APP_ENV=local`

---

## 7. Rate limiting

Implementado con `RateLimitMiddleware` (cache en `storage/ratelimit/` con tokens bucket por clave compuesta).

| Endpoint | Clave | Límite |
|---|---|---|
| `POST /auth/google` | IP | 20 / 15 min |
| `POST /auth/refresh` | IP | 20 / min |
| `GET /auth/ithub/login` y `/callback` | IP | 120 / min (perfil general: una oficina comparte IP) |
| `POST /facturas/import/*` | user_id | 10 / h |
| Resto autenticado | user_id | 120 / min |

Respuesta cuando se excede: HTTP 429 con `Retry-After`.

---

## 8. Autorización

### 8.1 Middleware de roles
`RoleMiddleware(['admin', 'cobranzas'])` se aplica por ruta. Sin token o sin rol válido → 401/403.

### 8.2 Resource-level checks
Ejemplo: `PUT /facturas/{id}`.

```php
// FacturaService::update
if ($user->rol === 'ventas') {
    if ($factura->created_by !== $user->id) throw new ForbiddenException();
    if ($factura->check_cobranza) throw new ForbiddenException(); // ya cobrada
}
if ($user->rol === 'cobranzas') {
    // Filtrar el DTO a solo campos permitidos
    $dto = $dto->only(['total_cobrado', 'fecha_pago', 'check_cobranza', 'observaciones']);
}
```

El frontend oculta acciones, pero **el backend nunca confía en el cliente**.

### 8.3 Mass assignment
Todos los modelos Eloquent definen `$fillable` explícito (lista blanca). Nunca usamos `$guarded = []`.

---

## 9. Inyección y validación de entrada

### 9.1 SQL Injection
- **Eloquent ORM** (PDO con prepared statements debajo)
- Si se usa SQL raw para reports complejos: SIEMPRE con `DB::select('... ?', [$param])`
- Nunca concatenamos strings de usuario en SQL

### 9.2 XSS
- Frontend renderiza con React (auto-escape de `{}`)
- Campos que pueden contener HTML enriquecido (`observaciones`, `detalle_factura`): se renderizan como texto plano por defecto. Si en el futuro queremos formato, se sanitiza con DOMPurify
- API valida que `observaciones` no contenga etiquetas script/iframe/object/embed antes de guardar (defensa en profundidad)

### 9.3 Validación
- **Respect/Validation** en backend para todos los inputs
- **Zod** en frontend (mejor UX, no es la autoridad)
- Tipos enumerados se validan contra lista cerrada
- CUIT: validador de checksum argentino
- Fechas: formato ISO 8601 y rango razonable (1900–2100)
- Montos: regex `^\d{1,13}(\.\d{1,2})?$`

### 9.4 JSON only
- Todos los endpoints excepto uploads aceptan **solo `application/json`**
- El middleware `JsonBodyMiddleware` rechaza con 415 cualquier otro content-type
- Esto bloquea CSRF clásico que usa form-urlencoded

---

## 10. CSRF

| Endpoint | Mecanismo |
|---|---|
| Endpoints con Bearer JWT | Inmunes a CSRF: el browser no envía Authorization automáticamente |
| `POST /auth/refresh` (cookie) | Double-submit token (`X-CSRF-Token` debe coincidir con `csrf_token` cookie no-HttpOnly) |
| `POST /auth/logout` (cookie) | Mismo mecanismo |
| Cookies | `SameSite=Strict` como segunda capa |

---

## 11. Uploads de archivos

### 11.1 Validación
| Control | Valor |
|---|---|
| Tamaño máximo | 25 MB |
| MIME whitelist | `application/pdf`, `image/png`, `image/jpeg`, `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`, `application/vnd.ms-excel`, `text/csv`, `application/msword`, `application/vnd.openxmlformats-officedocument.wordprocessingml.document` |
| Verificación | Validar tanto Content-Type como **magic bytes** (`finfo`), no solo la extensión |
| Nombre | Regex `[^A-Za-z0-9._-]` → `_`, máximo 200 chars, sin `..`, sin paths |
| Almacenamiento | Stream directo a Google Drive, **no se persiste localmente** |

### 11.2 Service Account
- JSON en `storage/credentials/service-account.json`, **chmod 0600**, fuera del web root
- Scope mínimo: `drive.file` (solo archivos creados por la app, no acceso global a Drive)
- Domain-wide delegation con `impersonate user` específico (no admin general)

---

## 12. Secretos y configuración

### 12.1 `.env`
- Nunca commiteado (gitignore lo bloquea)
- Permisos `0640`, owner del usuario PHP
- Cargado con vlucas/phpdotenv, validado al boot (claves obligatorias)

### 12.2 Rotación
| Secreto | Frecuencia |
|---|---|
| `JWT_SECRET` | Cada 6 meses o ante sospecha |
| `CRON_TOKEN` | Cada 6 meses |
| `SMTP_PASS` | Según política IT |
| Service Account JSON | Cuando rote en Google Cloud |

Rotación de `JWT_SECRET` **invalida todas las sesiones activas** (deseable como kill switch).

### 12.3 Base de datos
Dos usuarios MySQL:

| Usuario | Privilegios | Uso |
|---|---|---|
| `ithub_app` | `SELECT, INSERT, UPDATE, DELETE` en DB de la app | Runtime |
| `ithub_migrate` | `ALL` en DB de la app | Solo migraciones (vía SSH) |

Ningún usuario tiene `SUPER`, `FILE`, ni acceso a `mysql` schema.

---

## 13. Auditoría y logging

### 13.1 Tabla `auditoria`
Cada acción sensible registra:
- `user_id` (NULL para cron / sistema)
- `entidad` + `entidad_id`
- `accion`
- `campos_modificados` (JSON con diff antes/después)
- `ip`, `user_agent`
- `created_at`

**Acciones registradas:** crear/editar/eliminar entidades, login, login fallido, logout, export, import, marcar cobrada, subir/eliminar archivo, cambios de config, cambio de password, reset password.

### 13.2 Monolog
- Channel `app`: errores y warnings, archivo rotativo diario en `storage/logs/app-YYYY-MM-DD.log`
- Channel `security`: eventos de seguridad (login fallido, lockout, rate-limit excedido)
- Retención: 90 días
- **Filtros de PII:** se enmascaran emails (`u***@dominio.com`), CUITs (`20-***-***-9`) y passwords/secrets antes de serializar

### 13.3 Errores
- En producción, las respuestas NUNCA exponen stack trace
- Cada error tiene un `request_id` (UUID v4) devuelto al cliente
- El stack trace queda en `storage/logs/` correlacionado por `request_id`

---

## 14. Cron

- Endpoint `/cron/check-vencimientos` autenticado con `X-Cron-Token` (token aleatorio de 64 chars en env)
- Comparación con `hash_equals` (constant time)
- Validación adicional: solo acepta requests con `REMOTE_ADDR` en `127.0.0.1` / `::1`
- Si Hostinger ejecuta el cron via HTTP, se permite también el IP saliente del hosting (configurable)

---

## 15. Backups

- Script `api/scripts/backup.sh` que:
  1. `mysqldump` de la DB
  2. `gzip` del dump
  3. Cifrado con `gpg --symmetric --cipher-algo AES256` (passphrase en env separado)
  4. Sube a Drive en carpeta `backups/` con timestamp
  5. Elimina backups locales > 7 días
- Cron diario a las 03:00 AM
- Restauración documentada en `docs/deploy-hostinger.md`

---

## 16. Dependencias

- `composer audit` corre en pre-commit (Husky no aplica, lo dejamos como Make target)
- `npm audit --production` antes de cada deploy
- Pin de versiones exactas en `composer.json` y `package.json`
- Dependabot configurado en `.github/dependabot.yml`

---

## 17. Inputs de import (Excel/CSV)

Datos externos = untrusted:
- Validación de encabezados estricta
- Cada celda pasa por el validador del campo correspondiente
- CUIT: checksum
- Fechas: rango 1900–2100
- Montos: regex
- Formato CSV: el parser ignora fórmulas (`=`, `+`, `-`, `@` al inicio) → previene **CSV injection** cuando se exporta de vuelta
- Excel: PhpSpreadsheet con `setReadDataOnly(true)` y desactivando cálculos

---

## 18. Información expuesta

- `phpinfo()` deshabilitado en producción
- Endpoint `/api/v1/health` solo devuelve `{ "ok": true }`, nunca versiones
- `Server` y `X-Powered-By` removidos
- Errores 500 genéricos en prod

---

## 19. Defensa en profundidad — checklist de deploy

Antes de pasar a producción:

- [ ] `.env` con secretos rotados (no los del ejemplo)
- [ ] `JWT_SECRET` generado con `openssl rand -base64 32`
- [ ] `CRON_TOKEN` generado con `openssl rand -hex 32`
- [ ] DB user de runtime con privilegios mínimos
- [ ] Service Account JSON con chmod 600 fuera del web root
- [ ] HTTPS forzado en hPanel
- [ ] HSTS activo
- [ ] `APP_DEBUG=false`
- [ ] `display_errors = Off`
- [ ] Backup automático configurado y probado restauración
- [ ] Cron jobs configurados
- [ ] Adminer / phpMyAdmin no accesibles públicamente
- [ ] Carpeta `/storage/`, `/db/`, `/config/`, `/src/`, `/vendor/` no servidas por Apache (verificable con curl)
- [ ] Test de SSL Labs grado A o superior
- [ ] Test de securityheaders.com grado A o superior

---

## 20. Mapping OWASP Top 10 (2021)

| Riesgo | Mitigación |
|---|---|
| A01 Broken Access Control | RoleMiddleware + resource-level checks server-side, mass assignment con fillable, soft deletes |
| A02 Cryptographic Failures | bcrypt cost 12, JWT HS256 256-bit, SHA-256 para refresh tokens, HTTPS+HSTS, TLS 1.2+ |
| A03 Injection | Eloquent ORM (PDO prepared), Respect/Validation, CSV injection prevention, magic-bytes en uploads |
| A04 Insecure Design | Threat model documentado, separation of concerns, validación doble |
| A05 Security Misconfiguration | Headers de seguridad, X-Powered-By off, errores genéricos, .htaccess de bloqueo, two DB users |
| A06 Vulnerable Components | composer audit + npm audit en CI, pin de versiones, Dependabot |
| A07 Auth Failures | bcrypt, política de password, lockout, rate limit, refresh rotation con reuse detection |
| A08 Software & Data Integrity | JWT firmado, refresh hasheado, validación de magic bytes, pin de deps |
| A09 Logging Failures | Monolog + tabla auditoria, retención 90d, filtros de PII |
| A10 SSRF | Whitelist de URLs en imports, sin fetch arbitrario de URLs del usuario |

---

## 21. Conector de Claude (MCP) y cobranza asistida

### 21.1 Qué puede hacer el conector

- Leer: clientes, negocios, facturas, próximas a facturar, estadísticas y movimientos de los extractos cargados.
- Escribir: únicamente propuestas de cobranza (`cobranza_propuestas`) y retirar las propias que sigan pendientes.
- No puede marcar una factura como cobrada, ni crear, editar o anular facturas, clientes o negocios. Ninguna herramienta lo hace: no depende de que el modelo "se porte bien".
- Una propuesta no modifica la factura. El cobro se aplica solo cuando una persona (admin o cobranzas) la confirma en la solapa Cobranza, y queda auditado quién, cuándo y qué corrigió.

### 21.2 Login del conector (OAuth 2.1)

- Clientes públicos con registro dinámico, **sin secreto**, y **PKCE S256 obligatorio** (se rechaza `plain` o la falta de challenge).
- **Lista cerrada de redirect URIs**: solo `https://claude.ai/api/mcp/auth_callback` y `https://claude.com/api/mcp/auth_callback` (más `MCP_EXTRA_REDIRECT_URIS` si se define; `localhost` solo fuera de producción). Una redirect ajena se rechaza en el registro y en `authorize`, sin redirigir.
- La autorización exige la sesión normal de ITHub (mismo login, lockout y rate limit) y un consentimiento explícito en `/conectar/`. Solo los roles de `MCP_ROLES` (default: `admin`) pueden autorizar.
- Códigos de autorización de un solo uso, 120 segundos, guardados como hash. Si un código se presenta dos veces, se revoca la conexión que se había emitido con él.
- Tokens opacos (`ithub_at_…`, `ithub_rt_…`) de 256 bits, guardados como SHA-256. Access 1 hora; refresh 30 días sin uso, **rotativo con detección de reuso** (un refresh viejo corta toda la conexión).
- En cada llamada se revalida al usuario: activo, con rol permitido y sin cambio de password pendiente. Si deja de cumplir, el token deja de servir.
- Cambiar la password revoca todas las conexiones del usuario. Restaurar un backup también las borra.
- Credenciales separadas: el JWT de la web no sirve en `/mcp` y el token del conector no sirve en el resto de la API.
- Rate limit propio: `oauth_per_ip` 30 / 10 min y `mcp_per_user` 90 / min.
- Auditoría: alta y baja de conexiones (`oauth_conexion`), propuestas, confirmaciones y descartes (`cobranza_propuesta`), carga y borrado de extractos (`extracto`).
- Las conexiones se ven y se cortan en Configuración → Conexiones de Claude.

### 21.3 Extractos bancarios

- Carga de a varios: cada archivo se analiza y se sube por separado, con las mismas validaciones. Límite propio de 60 cargas por hora por usuario (`ratelimit.extractos`).
- El banco, la cuenta y el período que propone el sistema (`ExtractoDetector`) son una sugerencia que quien carga revisa; de la cuenta solo se guarda el tipo y los últimos 4 dígitos.
- Solo PDF: se validan los magic bytes (`%PDF-`) y el tipo detectado por `finfo`, además del tamaño máximo.
- Se guardan en Google Drive (carpeta Extractos). El navegador nunca recibe links de Drive: el PDF se sirve por la API, autenticado, `Cache-Control: private, no-store`.
- Guardado en disco (`storage/extractos/`) solo fuera de producción y solo si Drive no está configurado. En producción, sin Drive la carga se rechaza.
- El PDF se dibuja con pdf.js ≥ 4.2.67 (la 3.x es vulnerable a CVE-2024-4367) con `isEvalSupported: false`, servido desde el mismo origen (`/pdfjs/`), compatible con la CSP `script-src 'self'`.
- El texto de los renglones lo extrae el navegador y lo interpreta el servidor; es dato, no instrucción. Lo que Claude lee de un extracto puede contener texto arbitrario (referencias de transferencias): por eso el conector no tiene ninguna herramienta que cobre o modifique facturas.

### 21.4 Checklist de deploy del conector

- [ ] `APP_URL` y `FRONTEND_URL` correctos en el `.env` (de ahí salen el issuer y la pantalla de autorización)
- [ ] `curl -i https://apithub.intellihelp.tech/.well-known/oauth-authorization-server/api/v1` responde 200 con JSON (si da 403, el hosting está bloqueando `.well-known`: igual funciona por `/api/v1/.well-known/…`, pero avisar)
- [ ] `curl -i -X POST https://apithub.intellihelp.tech/api/v1/mcp` responde 401 con `WWW-Authenticate`
- [ ] `curl -i https://apithub.intellihelp.tech/.env` sigue dando 403
- [ ] Drive configurado (si no, no se pueden cargar extractos en producción)
