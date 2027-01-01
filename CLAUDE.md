# CLAUDE.md — Memoria del proyecto ITHub

> Este archivo lo lee Claude Code en cada sesión para no perder contexto entre conversaciones. Ediciones manuales bienvenidas.

## 🧭 Working style del owner (Nico)

- **Idioma:** español rioplatense (argentino) en toda la comunicación y código user-facing.
- **Preguntá antes de asumir.** Ante cualquier duda funcional o sugerencia, plantearla — no decidir unilateralmente. Esto incluye:
  - Reglas de negocio dudosas
  - Trade-offs UX (ej: "modal vs nueva página")
  - Performance vs simplicidad
  - Cambios de schema o renombres
- **Sugerencias bienvenidas.** Si veo una mejora razonable a algo ya implementado, proponerla.
- **Seguridad prioritaria.** Ante cualquier compromiso, default al lado más seguro y avisar.
- **Commits con mensaje descriptivo** en español, sin emojis en mensajes de commit.
- **No agregar emojis al código** salvo que se pidan explícitamente. Sí en el chat para claridad.

## 🏗️ Stack confirmado

- **Backend:** PHP 8.2 + Slim 4 + Eloquent + MySQL 8 + Phinx + firebase/php-jwt v7
- **Frontend:** Next.js 14 (App Router) + TypeScript strict + Tailwind + Saira + Recharts + Zustand + Axios
- **Package manager web:** **pnpm 9** (no npm). `onlyBuiltDependencies` whitelist en package.json.
- **Deploy:** Hostinger. Frontend como Static Export (`output: 'export'`).
- **Dominios:** `facturacion.intellihelp.tech` (web) + `apithub.intellihelp.tech` (api). `ithub.intellihelp.tech` es el portal central de Intellihelp (otro repo), no esta app
- **Admin inicial:** `nbaldelli@intellihelp.tech` — password: NO se documenta en el repo (rotar la que estuvo expuesta aquí hasta 2026-07)

## 🎨 Branding

- Fondo `#FFFFFF`, primario `#663399`, texto `#161922`, acento `#9CC930`
- Fuente única: **Saira**
- Verde `#9CC930` solo para indicadores positivos, NO grandes áreas
- Sin emojis en la UI

## 🔒 Seguridad — decisiones tomadas

- JWT HS256 con refresh rotation y detección de reuso
- Access token solo en memoria (no localStorage)
- Refresh en cookie HttpOnly + SameSite=Strict, scoped a `/api/v1/auth`
- CORS con whitelist estricta, headers Strict-Transport-Security + CSP + COOP
- **Login solo con Google Workspace (@intellihelp.tech).** Sin login con password, sin cambio ni reset de password. Usuarios dados de alta en /usuarios solo con email del dominio. Ver `docs/google-login-setup.md`
- **Ingreso con ITHub (sesión única) si está configurado** (`ITHUB_CLIENT_ID` + `ITHUB_CLIENT_SECRET` en `api/.env`): OIDC código + PKCE, canje y validación del id_token en la API, rol del claim `rol`, back-channel logout. Con ITHub, `/auth/google` queda apagado. Nunca vuelve el login con password. Ver `docs/ithub-login-setup.md`
- Rate limit: /auth/google 20/15min IP, general 120/min
- Mass assignment whitelist con `$fillable` en todos los modelos
- Auditoría de toda acción sensible (con IP + request_id + diff before/after)
- 2 usuarios MySQL: runtime con privilegios mínimos + migrate solo via SSH
- Ver `docs/seguridad.md` para detalle completo

## 📋 Modelo de datos — confirmado

### Entidades base
- `users` (4 roles: admin / cobranzas / ventas / visualizador)
- `clientes`, `facturas_venta`, `factura_archivos`
- `auditoria`, `config_app`, `refresh_tokens`

### Servicios (en desarrollo)
- `servicios`: tipo (proyecto/mantenimiento), moneda, importe_total, frecuencia_ajuste_meses, **fecha_fin nullable** (mantenimientos indefinidos permitidos)
- `servicio_cuotas`: cronograma de cobro, una cuota → una factura por defecto
- `servicio_ajustes`: historial de cambios de precio (programado o espontáneo)
- `servicio_componentes`: desglose opcional de un mantenimiento en componentes `fijo` / `variable_cantidad` / `variable_importe`
- `factura_componentes`: desglose (snapshot) de cada factura generada desde un servicio con componentes

### Decisiones funcionales clave sobre Servicios
- **Proyectos**: alcance cerrado, cuotas con porcentajes que suman 100%, fechas previstas se cargan una por una al crear (editables después)
- **Mantenimientos**: modo `mes_calendario` (default, día configurable) o `intervalo_dias`
- **Mantenimientos indefinidos**: rolling window de 12 cuotas hacia adelante, extendido por cron mensualmente
- **Etiqueta de cuota** en mantenimientos indefinidos: solo mes calendario ("Junio 2026")
- **Ajuste de precio**: cualquiera de los dos modos (monto absoluto o %), el sistema calcula el otro. El admin **elige la cuota específica desde la cual aplica**
- **Frecuencia de ajuste** es editable durante la vida del servicio
- **TDC en USD**: ajustes se cargan en USD, conversión al TDC del día de la factura
- **Pausa de servicio**: el admin decide en el modal de "Reanudar" si cancela cuotas o corre el cronograma
- **Renovación**: botón "Extender" en el servicio existente (no se cierra y crea nuevo)
- **Auto-completar**: cuando todas las cuotas resolvieron (facturada/omitida/cancelada), el servicio pasa a `completado`. Indefinidos no se autocompletan.
- **Cancelación de servicio** → cuotas pendientes pasan a `cancelada` automáticamente
- **Cuotas facturadas o canceladas u omitidas no se modifican** por ajustes futuros
- **Cron de recordatorios**: configurable global + override por servicio. También avisa cuando hay un ajuste programado próximo
- **Roles**: admin + ventas crean/editan servicios y ajustes; cobranzas solo lectura
- **Componentes**: el `importe_base` de un servicio con componentes es la suma de sus fijos; los importes se cambian solo por ajuste (un % general que propone cada componente, corregible a mano, con altas y bajas)
- **Componentes variables**: horas extra por tarifa (`variable_cantidad`) o importe libre (`variable_importe`, solo admin). Se cargan al facturar la cuota a mano; el cron NO factura solos los servicios con variables (la cuota queda "lista para facturar")
- **IVA al facturar una cuota**: siempre sale de `iva_porcentaje` del servicio, tanto en el cron como en el flujo manual
- **Facturación automática vs manual y recordatorios al cliente**: dos preferencias en tres niveles, cuota → servicio → configuración general (`config_app`: `facturacion_automatica` default encendida, `recordatorios_clientes` default apagados). `NULL` = hereda. Se resuelven en `PreferenciasFacturacion`. Servicios con componentes variables: siempre manual
- **Próximas a facturar** (`/facturas/proximas`): cuotas pendientes de servicios activos; ahí se pisa la preferencia de una cuota puntual y se factura a mano (admin + ventas)
- **Mails de cliente / factura** (`mail_envio_factura`, `mail_gestion_cobranza`): lista de direcciones separadas por `;` (hasta 500), validada con `Helpers\EmailList`

### Negocios ganados del CRM
- **El negocio nace en el CRM y es el hilo de todas las apps.** `servicios.crm_negocio_id` lo vincula (NULL = a mano o histórico; único). Lo que se asocie a un negocio desde otras apps (pólizas, compras) usa ese id
- **Facturación pregunta, no copia**: `Services\CrmClient` consulta al CRM con pedidos firmados. "Pendiente" = ganado allá menos lo cargado acá
- El cliente se reconoce por CUIT (el CRM lo exige para ganar). Siempre completa una persona (admin + ventas): nada se carga ni se factura solo
- Borrar un servicio deja el negocio otra vez pendiente

### Cobranza asistida y conector de Claude (MCP)
- `extractos`, `extracto_lineas`: extractos bancarios en PDF (archivo en Drive, carpeta Extractos) con cada renglón y su posición en la página
- `cobranza_propuestas`: lo que Claude o una persona proponen para una factura (`pago_verificado` / `sigue_impago` / `con_error`) con su criterio
- `oauth_clientes`, `oauth_conexiones`, `oauth_codigos`: login OAuth del conector

### Decisiones funcionales clave sobre Cobranza y el conector
- **Claude solo lee y propone.** El conector consulta todo (clientes, negocios, facturas, próximas a facturar, estadísticas, extractos) y deja propuestas de cobranza. Nunca marca una factura como cobrada ni crea o edita facturas: no hay herramienta que lo haga
- **Siempre confirma una persona** (admin + cobranzas) en Facturas → Cobranza: lista de pendientes y, al elegir una, modo confirmación con la propuesta, su criterio y el extracto en la posición del pago. Puede confirmar, corregir (cambiar la disposición exige escribir el criterio) o descartar
- **Criterio** = explicación de cada propuesta. No hay reglas guardadas por cliente
- **Casos de pago**: un pago que cubre varias facturas, retenciones, pago parcial y varios pagos para una factura. `total_cobrado` = lo que entró al banco; `retenciones` aparte; saldo = total − cobrado − retenciones
- **Extractos**: PDF con texto, se cargan en ITHub de a varios (el navegador lee los renglones con pdf.js). Banco, cuenta y período se reconocen solos (`ExtractoDetector`) y se revisan antes de cargar; un archivo ya cargado o sin movimientos queda sin tildar. Si el extracto no está cargado, Claude puede dejar el renglón transcripto desde el chat
- **Conector**: MCP remoto en `<APP_URL>/api/v1/mcp` con login OAuth propio (PKCE, redirect URIs solo de Claude). Lo autorizan los roles de `MCP_ROLES` (default admin). Se corta desde Configuración → Conexiones de Claude
- **Facturación asistida**: vista de Próximas a facturar (`?modo=asistida`) para emitir a mano las cuotas manuales, todo en una pantalla. Es solo web: Claude únicamente consulta
- Detalle de seguridad en `docs/seguridad.md` §21

## 📦 Importante para tareas futuras

- Ante cualquier feature, primero **leer este archivo** y los `docs/seguridad.md` correspondientes
- Antes de modificar schema, asegurarse de no romper FKs existentes
- Todo cambio que afecte autenticación debe revalidarse contra OWASP Top 10
