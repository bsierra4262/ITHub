# Schema de base de datos — ITHub

Estado **real** de las migraciones en `api/db/migrations/` al 2026-05-26.
Versión de Phinx más alta aplicada: `20260201000004`.

Motor: **MySQL 8.0** · charset `utf8mb4` · collation `utf8mb4_unicode_ci` · TZ `-03:00`.
Convenciones generales:

- PKs `bigint unsigned auto_increment`.
- Timestamps `created_at` / `updated_at` `datetime` (no `timestamp`, para evitar el rango 2038).
- Soft delete con `deleted_at datetime NULL` en entidades de negocio.
- FKs con prefijo `fk_<tabla_corta>_<col>`.
- Índices con prefijo `idx_<tabla_corta>_<col>` o `uq_<tabla_corta>_<col>` si es único.

---

## 1. `users`

Operadores del sistema. Roles fijos: `admin`, `cobranzas`, `ventas`, `visualizador`.

| Columna | Tipo | Null | Default | Notas |
|---|---|---|---|---|
| `id` | `bigint unsigned` | NO | auto | PK |
| `nombre` | `varchar(100)` | NO | | |
| `apellido` | `varchar(100)` | NO | | |
| `email` | `varchar(150)` | NO | | **único** (`uq_users_email`) |
| `password_hash` | `varchar(255)` | NO | | bcrypt de un valor aleatorio; no hay login con password |
| `rol` | `enum(admin, cobranzas, ventas, visualizador)` | NO | | idx |
| `activo` | `boolean` | NO | `true` | idx |
| `must_change_password` | `boolean` | NO | `false` | sin uso desde el login solo con Google |
| `failed_login_attempts` | `int` | NO | `0` | lockout 5 intentos |
| `locked_until` | `datetime` | SÍ | NULL | |
| `last_login` | `datetime` | SÍ | NULL | |
| `last_login_ip` | `varchar(45)` | SÍ | NULL | soporta IPv6 |
| `created_at` / `updated_at` | `datetime` | NO | | |

---

## 2. `clientes`

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `razon_social` | `varchar(200)` | NO | idx |
| `cuit` | `varchar(13)` | NO | **único** (`uq_clientes_cuit`) — formato `XX-XXXXXXXX-X` |
| `cuit_pais` | `varchar(20)` | SÍ | para clientes del exterior |
| `tipo_default` | `enum(tiposFactura)` | SÍ | tipo sugerido al crear factura |
| `direccion` | `varchar(255)` | SÍ | |
| `banco` | `varchar(100)` | SÍ | |
| `cbu` | `varchar(22)` | SÍ | |
| `alias` | `varchar(30)` | SÍ | |
| `plazo_pago_default` | `int` | SÍ | días |
| `mail_envio_factura` | `varchar(500)` | SÍ | lista de emails separados por `;` (mig. 20261211000002) |
| `contacto_envio_factura` | `varchar(150)` | SÍ | |
| `telefono_contacto_proveedores` | `varchar(50)` | SÍ | |
| `mail_gestion_cobranza` | `varchar(500)` | SÍ | lista de emails separados por `;` |
| `contacto_gestion_cobranza` | `varchar(150)` | SÍ | |
| `telefono_contacto_cobranza` | `varchar(50)` | SÍ | |
| `observaciones` | `longtext` | SÍ | |
| `activo` | `boolean` | NO `true` | idx |
| `created_at` / `updated_at` | `datetime` | NO | |
| `deleted_at` | `datetime` | SÍ | idx (soft delete) |

**Campos de mail (`mail_envio_factura`, `mail_gestion_cobranza`, acá y en `facturas_venta`):** aceptan varias
direcciones separadas por `;` o `,` (se guardan normalizadas como `a@x.com; b@y.com`, hasta 500 caracteres).
Validación y armado de destinatarios en `Helpers\EmailList`.

**Tipos de factura (enum compartido con `facturas_venta.tipo`):**
`A`, `B`, `E`, `CREDITO_MIPYME_A`, `CREDITO_MIPYME_B`, `NC_A`, `NC_B`, `NC_E`, `ND_A`, `ND_B`, `ND_E`, `NC_MIPYME_A`, `NC_MIPYME_B`, `ND_MIPYME_A`, `ND_MIPYME_B`.

---

## 3. `facturas_venta`

Tabla central del sistema. Soporta facturas sueltas o vinculadas a una cuota de servicio.

| Columna | Tipo | Null | Default | Notas |
|---|---|---|---|---|
| `id` | `bigint unsigned` | NO | auto | PK |
| `numero_factura` | `varchar(50)` | NO | | **único** (`uq_fv_numero`) |
| `cliente_id` | `bigint unsigned` | NO | | FK → `clientes.id` RESTRICT |
| `tipo` | `enum(tiposFactura)` | NO | | idx |
| `cuit` | `varchar(13)` | NO | | snapshot al emitir |
| `cuit_pais` | `varchar(20)` | SÍ | | |
| `moneda` | `enum(ARS, USD)` | NO | `ARS` | idx |
| `importe_sin_iva` | `decimal(15,2)` | NO | `0` | |
| `importe_con_iva` | `decimal(15,2)` | NO | `0` | |
| `importe_total_pesos` | `decimal(15,2)` | NO | `0` | conversión USD→ARS al TDC |
| `tdc` | `decimal(10,4)` | SÍ | | tipo de cambio si moneda=USD |
| `retenciones` | `decimal(15,2)` | NO | `0` | |
| `total_cobrado` | `decimal(15,2)` | NO | `0` | |
| `detalle_factura` | `longtext` | SÍ | | |
| `numero_mes` | `tinyint unsigned` | SÍ | | 1–12, mes cubierto (mantenimientos) |
| `mes_cubierto` | `varchar(50)` | SÍ | | etiqueta libre ("Junio 2026") |
| `fecha_factura` | `date` | NO | | idx |
| `fecha_envio` | `date` | SÍ | | |
| `banco` | `varchar(100)` | SÍ | | snapshot |
| `vencimiento` | `date` | SÍ | | idx |
| `cbu` | `varchar(22)` | SÍ | | snapshot |
| `alias` | `varchar(30)` | SÍ | | snapshot |
| `plazo_pago` | `int` | SÍ | | |
| `fecha_pago` | `date` | SÍ | | idx |
| `direccion` / contactos | `varchar` | SÍ | | snapshot del cliente (los dos campos de mail son `varchar(500)`, lista separada por `;`) |
| `observaciones` | `longtext` | SÍ | | |
| `check_cobranza` | `boolean` | NO | `false` | idx — flag manual de cobranza |
| `check_cobranza_user_id` | `bigint unsigned` | SÍ | | FK → `users.id` SET NULL |
| `check_cobranza_fecha` | `datetime` | SÍ | | |
| `drive_folder_id` | `varchar(100)` | SÍ | | ID de la carpeta del cliente/factura en Drive |
| `estado` | `enum(borrador, emitida, cobrada, vencida, anulada)` | NO | `emitida` | idx |
| `servicio_cuota_id` | `bigint unsigned` | SÍ | | FK → `servicio_cuotas.id` SET NULL (mig. 20260201000004) |
| `created_by` / `updated_by` | `bigint unsigned` | NO | | FK → `users.id` RESTRICT |
| `created_at` / `updated_at` | `datetime` | NO | | |
| `deleted_at` | `datetime` | SÍ | | idx |

---

## 4. `factura_archivos`

Adjuntos físicos almacenados en Google Drive; acá guardamos sólo metadatos + IDs.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `factura_id` | `bigint unsigned` | NO | FK → `facturas_venta.id` CASCADE |
| `drive_file_id` | `varchar(100)` | NO | ID del file en Drive (idx) |
| `nombre_archivo` | `varchar(255)` | NO | |
| `mime_type` | `varchar(100)` | SÍ | |
| `tamanio_bytes` | `bigint unsigned` | SÍ | |
| `drive_view_url` | `varchar(500)` | SÍ | webViewLink |
| `drive_download_url` | `varchar(500)` | SÍ | webContentLink |
| `uploaded_by` | `bigint unsigned` | NO | FK → `users.id` RESTRICT |
| `created_at` | `datetime` | NO | |

---

## 5. `auditoria`

Bitácora inmutable de toda acción sensible.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `user_id` | `bigint unsigned` | SÍ | FK → `users.id` SET NULL (idx) |
| `entidad` | `varchar(50)` | NO | `clientes`, `facturas_venta`, `servicios`, etc. |
| `entidad_id` | `bigint unsigned` | SÍ | (`idx_aud_entidad` compuesto con `entidad`) |
| `accion` | `enum(...)` | NO | ver listado abajo (idx) |
| `campos_modificados` | `json` | SÍ | `{ campo: [antes, despues] }` |
| `ip` | `varchar(45)` | SÍ | |
| `user_agent` | `varchar(255)` | SÍ | |
| `request_id` | `varchar(64)` | SÍ | mismo que en logs |
| `created_at` | `datetime` | NO | idx |

**Acciones:** `crear`, `editar`, `eliminar`, `marcar_cobrada`, `login`, `login_fallido`, `logout`, `export`, `import`, `archivo_subido`, `archivo_eliminado`, `config_actualizada`, `cambio_password`, `reset_password`.

---

## 6. `config_app`

Configuración runtime editable desde panel admin. PK string.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `clave` | `varchar(100)` | NO | **PK** |
| `valor` | `longtext` | SÍ | serializado según `tipo` |
| `tipo` | `enum(string, int, bool, json)` | NO `string` | guía de deserialización |
| `descripcion` | `varchar(255)` | SÍ | |
| `updated_by` | `bigint unsigned` | SÍ | FK → `users.id` SET NULL |
| `updated_at` | `datetime` | NO | |

**Claves precargadas (`ConfigAppSeeder`):**
`drive_root_folder_id`, `smtp_host`, `smtp_port`, `smtp_user`, `smtp_pass`, `smtp_from`, `smtp_from_name`, `notif_dias_previos`, `notif_dias_vencida`, `notif_cc_emails`, `cron_hora_notif`, `facturacion_automatica`, `recordatorios_clientes`.

### Preferencias de facturación y avisos (tres niveles)

Dos preferencias booleanas se resuelven en cascada **cuota → servicio → configuración general**
(`Services\PreferenciasFacturacion`). En `servicios` y `servicio_cuotas` la columna es nullable: `NULL` = hereda del nivel anterior.

| Preferencia | Default general | Qué decide |
|---|---|---|
| `facturacion_automatica` | `1` (encendida) | si el cron genera sola la factura provisoria al llegar la fecha de la cuota, o la cuota queda "lista para facturar" a mano |
| `recordatorios_clientes` | `0` (apagados) | si el cron manda al cliente los recordatorios de pago (vencimiento próximo / factura vencida) de las facturas de esa cuota |

- Los servicios con componentes variables activos son **siempre manuales** (origen `componentes`), sin importar la preferencia.
- Las facturas sueltas (sin cuota de servicio) usan directamente el valor general para los recordatorios.
- El override por cuota se edita desde Facturas → Próximas a facturar (`PATCH /servicios/{id}/cuotas/{cid}/preferencias`, admin y ventas); el de servicio, en el alta/edición del servicio.

---

## 7. `refresh_tokens`

Refresh JWT rotativos con detección de reuso (familia de tokens).

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `user_id` | `bigint unsigned` | NO | FK → `users.id` CASCADE |
| `token_hash` | `char(64)` | NO | SHA-256 hex (**único**) |
| `family_id` | `char(36)` | NO | UUID v4, agrupa la familia |
| `expires_at` | `datetime` | NO | idx |
| `revoked_at` | `datetime` | SÍ | |
| `replaced_by_id` | `bigint unsigned` | SÍ | apunta al siguiente token de la cadena |
| `user_agent` | `varchar(255)` | SÍ | |
| `ip` | `varchar(45)` | SÍ | |
| `created_at` | `datetime` | NO | |

## 7b. `ithub_sesiones`

Sesiones abiertas con el ingreso de ITHub: una por familia de refresh tokens.
Sirve para cerrar la sesión cuando ITHub avisa (back-channel logout) y para
salir de ITHub sin confirmación (`id_token_hint`).

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `family_id` | `char(36)` | NO | PK, `refresh_tokens.family_id` |
| `user_id` | `bigint unsigned` | NO | FK → `users.id` CASCADE |
| `sid` | `varchar(128)` | NO | sid de la sesión de ITHub (idx) |
| `sub` | `varchar(64)` | NO | id de la persona en ITHub (idx) |
| `id_token` | `text` | NO | último id_token de ITHub de esa sesión |
| `created_at` | `datetime` | NO | |
| `cerrada_en` | `datetime` | SÍ | ITHub avisó el cierre |

---

## 8. `servicios`

Acuerdo comercial con un cliente. Dos tipos: `proyecto` o `mantenimiento`.

| Columna | Tipo | Null | Default | Notas |
|---|---|---|---|---|
| `id` | `bigint unsigned` | NO | auto | PK |
| `cliente_id` | `bigint unsigned` | NO | | FK → `clientes.id` RESTRICT |
| `crm_negocio_id` | `bigint unsigned` | SÍ | `NULL` | negocio ganado del CRM del que salió; único; `NULL` = a mano (mig. 20261231000001) |
| `tipo` | `enum(proyecto, mantenimiento)` | NO | | idx |
| `nombre` | `varchar(200)` | NO | | |
| `descripcion` | `longtext` | SÍ | | |
| `moneda` | `enum(ARS, USD)` | NO | `ARS` | |
| `importe_base` | `decimal(15,2)` | NO | | proyecto: total · mantenimiento: por cuota vigente |
| `fecha_inicio` | `date` | NO | | idx |
| `fecha_fin` | `date` | SÍ | | `NULL` = mantenimiento indefinido (idx) |
| `modo_facturacion` | `enum(mes_calendario, intervalo_dias)` | SÍ | | solo mantenimiento |
| `dia_facturacion` | `tinyint unsigned` | SÍ | | 1–31, modo `mes_calendario` |
| `intervalo_dias` | `int` | SÍ | | modo `intervalo_dias` |
| `frecuencia_ajuste_meses` | `int` | SÍ | | `NULL` = sin ajustes programados |
| `aviso_dias_previos` | `int` | SÍ | | override del default global de avisos (se guarda, pero `NotificacionService` todavía usa solo `notif_dias_previos` global) |
| `facturacion_automatica` | `boolean` | SÍ | `NULL` | `NULL` = hereda la configuración general (mig. 20261211000003) |
| `recordatorios_clientes` | `boolean` | SÍ | `NULL` | `NULL` = hereda la configuración general |
| `estado` | `enum(activo, pausado, completado, cancelado)` | NO `activo` | idx |
| `pausado_at` | `datetime` | SÍ | | usado para correr cronograma al reanudar |
| `observaciones` | `longtext` | SÍ | | |
| `created_by` / `updated_by` | `bigint unsigned` | NO | | FK → `users.id` RESTRICT |
| `created_at` / `updated_at` | `datetime` | NO | | |
| `deleted_at` | `datetime` | SÍ | | idx |

---

## 9. `servicio_cuotas`

Cronograma de facturación. Una cuota → una factura por defecto.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `servicio_id` | `bigint unsigned` | NO | FK → `servicios.id` CASCADE (idx) |
| `numero_cuota` | `int unsigned` | NO | (`uq_sc_servicio_numero` con `servicio_id`) |
| `total_cuotas` | `int unsigned` | SÍ | NULL en mantenimientos indefinidos |
| `porcentaje` | `decimal(5,2)` | SÍ | solo proyectos |
| `importe` | `decimal(15,2)` | NO | en la moneda del servicio |
| `fecha_prevista` | `date` | NO | idx |
| `factura_id` | `bigint unsigned` | SÍ | FK → `facturas_venta.id` SET NULL (idx) |
| `estado` | `enum(pendiente, facturada, omitida, cancelada)` | NO `pendiente` | idx |
| `etiqueta` | `varchar(100)` | SÍ | "Anticipo", "Hito 1", "Junio 2026" |
| `es_proporcional` | `boolean` | NO `false` | última cuota corta |
| `dias_cubiertos` | `int unsigned` | SÍ | para proporcionales en modo `intervalo_dias` |
| `facturacion_automatica` | `boolean` | SÍ | override de la cuota; `NULL` = hereda del servicio / configuración general |
| `recordatorios_clientes` | `boolean` | SÍ | override de la cuota; `NULL` = hereda del servicio / configuración general |
| `observaciones` | `longtext` | SÍ | |
| `created_at` / `updated_at` | `datetime` | NO | |

Regla: cuotas en estado `facturada`, `omitida` o `cancelada` **nunca se modifican** por ajustes futuros.

---

## 10. `servicio_ajustes`

Historial de cambios de tarifa. Tipos: `programado` (por ciclo) o `espontaneo` (ad-hoc).

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `servicio_id` | `bigint unsigned` | NO | FK → `servicios.id` CASCADE (idx) |
| `tipo` | `enum(programado, espontaneo)` | NO | |
| `fecha_aplicacion` | `date` | NO | desde cuándo rige (idx) |
| `cuota_desde_id` | `bigint unsigned` | SÍ | FK → `servicio_cuotas.id` SET NULL |
| `importe_anterior` | `decimal(15,2)` | NO | en moneda del servicio |
| `importe_nuevo` | `decimal(15,2)` | NO | |
| `porcentaje_variacion` | `decimal(8,4)` | SÍ | `(nuevo - anterior) / anterior * 100` |
| `componentes` | `longtext` (JSON) | SÍ | Servicios con componentes: `[{componente_id, nombre, tipo, unidad, detalle, importe_anterior, importe_nuevo, eliminar}]` |
| `aplicado` | `boolean` | NO `false` | idx |
| `aplicado_at` | `datetime` | SÍ | |
| `aplicado_por` | `bigint unsigned` | SÍ | FK → `users.id` SET NULL |
| `observaciones` | `longtext` | SÍ | |
| `created_by` | `bigint unsigned` | NO | FK → `users.id` RESTRICT |
| `created_at` / `updated_at` | `datetime` | NO | |

---

## 11. `servicio_componentes`

Desglose opcional de un servicio de mantenimiento. La suma de los componentes `fijo` activos es el `importe_base` del servicio (y el importe de cada cuota). Los importes se cambian con un ajuste de precio. Un servicio con componentes variables activos no se factura solo: la cuota espera la carga del mes.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `servicio_id` | `bigint unsigned` | NO | FK → `servicios.id` CASCADE (idx con `orden`) |
| `orden` | `int unsigned` | NO `1` | orden de los renglones |
| `nombre` | `varchar(150)` | NO | |
| `tipo` | `enum(fijo, variable_cantidad, variable_importe)` | NO `fijo` | |
| `importe` | `decimal(15,2)` | NO `0` | fijo: importe mensual; variable_cantidad: precio unitario; variable_importe: sin uso |
| `unidad` | `varchar(30)` | SÍ | solo variable_cantidad (hora, visita) |
| `detalle` | `longtext` | SÍ | renglón del detalle de factura; admite los placeholders del template más `{CANTIDAD}`, `{UNIDAD}`, `{TARIFA}`, `{IMPORTE}`, `{NOTA}` |
| `activo` | `boolean` | NO `true` | los quitados quedan inactivos (no se borran) |
| `created_at` / `updated_at` | `datetime` | NO | |

---

## 12. `factura_componentes`

Desglose de una factura generada desde un servicio con componentes. Es un snapshot de lo facturado.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `factura_id` | `bigint unsigned` | NO | FK → `facturas_venta.id` CASCADE (idx con `orden`) |
| `servicio_componente_id` | `bigint unsigned` | SÍ | FK → `servicio_componentes.id` SET NULL (idx) |
| `orden` | `int unsigned` | NO `1` | |
| `nombre` | `varchar(150)` | NO | snapshot |
| `tipo` | `enum(fijo, variable_cantidad, variable_importe)` | NO `fijo` | snapshot |
| `cantidad` | `decimal(12,2)` | SÍ | solo variable_cantidad |
| `precio_unitario` | `decimal(15,2)` | SÍ | solo variable_cantidad |
| `importe` | `decimal(15,2)` | NO | sin IVA, en la moneda de la factura |
| `detalle` | `longtext` | SÍ | renglón ya resuelto |
| `created_at` / `updated_at` | `datetime` | NO | |

---

## 13. `extractos`

Extractos bancarios en PDF cargados desde la solapa Cobranza. El archivo vive en Google Drive (carpeta `Extractos/<banco>/<año>/`); en desarrollo, si Drive no está configurado, en `storage/extractos/`.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `banco` | `varchar(80)` | NO | |
| `cuenta` | `varchar(80)` | SÍ | |
| `periodo_desde` / `periodo_hasta` | `date` | SÍ | `periodo_hasta` se usa para inferir el año cuando el extracto trae fechas `dd/mm` |
| `nombre_archivo` | `varchar(255)` | NO | |
| `mime_type` | `varchar(100)` | NO | siempre `application/pdf` |
| `tamanio_bytes` | `bigint unsigned` | NO | |
| `sha256` | `char(64)` | NO | idx; impide cargar dos veces el mismo archivo |
| `paginas` | `int unsigned` | NO | |
| `almacen` | `enum(drive, local)` | NO | `local` solo fuera de producción |
| `drive_file_id` | `varchar(100)` | SÍ | oculto en las respuestas |
| `ruta_local` | `varchar(255)` | SÍ | oculto en las respuestas |
| `observaciones` | `longtext` | SÍ | |
| `uploaded_by` | `bigint unsigned` | NO | FK → `users.id` RESTRICT |
| `created_at` / `updated_at` / `deleted_at` | `datetime` | | soft delete |

---

## 14. `extracto_lineas`

Renglones de texto de cada extracto, leídos en el navegador con pdf.js, con su posición en la página. `ExtractoParser` marca cuáles son movimientos.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `extracto_id` | `bigint unsigned` | NO | FK → `extractos.id` CASCADE |
| `pagina` / `orden` | `int unsigned` | NO | |
| `texto` | `varchar(600)` | NO | |
| `x0` / `y0` / `x1` / `y1` | `decimal(7,5)` | NO | fracción 0..1 del ancho / alto de la página, origen arriba a la izquierda |
| `es_movimiento` | `tinyint(1)` | NO `0` | renglón con fecha y al menos un importe |
| `fecha` | `date` | SÍ | |
| `importe` | `decimal(15,2)` | SÍ | valor absoluto |
| `tipo` | `enum(credito, debito, desconocido)` | SÍ | |
| `saldo` | `decimal(15,2)` | SÍ | cuando el renglón trae saldo |

---

## 15. `cobranza_propuestas`

Propuestas de cobranza: lo que Claude (por el conector) o una persona dicen de una factura. No tocan la factura: recién al confirmarla una persona (admin o cobranzas) se imputa el pago.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `factura_id` | `bigint unsigned` | NO | FK → `facturas_venta.id` CASCADE |
| `disposicion` | `enum(pago_verificado, sigue_impago, con_error)` | NO | |
| `estado` | `enum(pendiente, confirmada, descartada, reemplazada)` | NO `pendiente` | |
| `origen` | `enum(claude, manual)` | NO | |
| `extracto_linea_id` | `bigint unsigned` | SÍ | FK → `extracto_lineas.id` SET NULL. NULL = movimiento transcripto desde el chat |
| `mov_fecha` / `mov_importe` / `mov_texto` / `mov_banco` | | SÍ | copia del movimiento (sobrevive al borrado del extracto) |
| `importe_imputado` | `decimal(15,2)` | SÍ | parte del movimiento que paga esta factura |
| `retenciones` | `decimal(15,2)` | SÍ | lo retenido por el cliente (no entró al banco) |
| `criterio` | `text` | SÍ | explicación de la propuesta (obligatoria para Claude) |
| `nota_revision` | `text` | SÍ | criterio de quien revisó (obligatorio si cambió la disposición) |
| `aplicado` | `text` (JSON) | SÍ | antes / después de la factura y qué se corrigió al confirmar |
| `created_by` | `bigint unsigned` | NO | FK → `users.id` RESTRICT (para Claude: el usuario que autorizó el conector) |
| `revisado_por` / `revisado_at` | | SÍ | FK → `users.id` SET NULL |
| `created_at` / `updated_at` | `datetime` | NO | |

Al confirmar un pago: `total_cobrado += importe_imputado`, `retenciones += retenciones`, `fecha_pago` = la más reciente, `banco` = el del movimiento. Saldo = `importe_total_pesos − total_cobrado − retenciones`. La factura pasa a cobrada si quien revisa lo indica (por defecto, cuando el saldo queda en cero).

---

## 16. `oauth_clientes`

Aplicaciones registradas para el conector MCP (registro dinámico; hoy solo Claude). Son clientes públicos: sin secreto.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `client_id` | `varchar(64)` | NO | unique |
| `nombre` | `varchar(120)` | NO | |
| `redirect_uris` | `text` (JSON) | NO | solo las de la lista cerrada de `settings.mcp.redirect_uris` |
| `created_ip` | `varchar(45)` | SÍ | |
| `created_at` / `updated_at` | `datetime` | NO | |

---

## 17. `oauth_conexiones`

Una fila por conexión autorizada (usuario + aplicación). Guarda solo hashes SHA-256 de los tokens.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `oauth_cliente_id` | `bigint unsigned` | NO | FK → `oauth_clientes.id` CASCADE |
| `user_id` | `bigint unsigned` | NO | FK → `users.id` CASCADE |
| `access_hash` / `access_expires_at` | `char(64)` / `datetime` | NO | unique; vence a la hora |
| `refresh_hash` / `refresh_expires_at` | `char(64)` / `datetime` | NO | unique; 30 días sin uso |
| `refresh_anterior_hash` | `char(64)` | SÍ | para detectar reuso del refresh ya rotado |
| `revocada_at` / `motivo_revocacion` | | SÍ | `revocada_desde_web`, `revocada_por_cliente`, `reuso_refresh`, `codigo_reusado`, `usuario_sin_permiso`, `cambio_password` |
| `ultimo_uso_at` / `ultimo_uso_ip` | | SÍ | |
| `created_at` / `updated_at` | `datetime` | NO | |

---

## 18. `oauth_codigos`

Códigos de autorización de un solo uso (120 segundos), guardados como hash.

| Columna | Tipo | Null | Notas |
|---|---|---|---|
| `id` | `bigint unsigned` | NO | PK |
| `codigo_hash` | `char(64)` | NO | unique |
| `oauth_cliente_id` / `user_id` | `bigint unsigned` | NO | FK CASCADE |
| `redirect_uri` | `varchar(500)` | NO | |
| `code_challenge` | `varchar(128)` | NO | PKCE S256 |
| `expires_at` | `datetime` | NO | |
| `usado_at` | `datetime` | SÍ | |
| `oauth_conexion_id` | `bigint unsigned` | SÍ | FK SET NULL; si el código se reusa, se revoca esa conexión |
| `created_at` | `datetime` | NO | |

---

## Diagrama de relaciones (resumen)

```
users ─┬─< facturas_venta.created_by / updated_by / check_cobranza_user_id
       ├─< servicios.created_by / updated_by
       ├─< servicio_ajustes.created_by / aplicado_por
       ├─< factura_archivos.uploaded_by
       ├─< auditoria.user_id
       ├─< config_app.updated_by
       ├─< refresh_tokens.user_id
       ├─< ithub_sesiones.user_id
       ├─< extractos.uploaded_by
       ├─< cobranza_propuestas.created_by / revisado_por
       └─< oauth_conexiones.user_id / oauth_codigos.user_id

clientes ──< facturas_venta.cliente_id
         └──< servicios.cliente_id

servicios ──< servicio_cuotas.servicio_id
          ├──< servicio_ajustes.servicio_id
          └──< servicio_componentes.servicio_id

servicio_componentes ──< factura_componentes.servicio_componente_id

servicio_cuotas ──< facturas_venta.servicio_cuota_id   (1-1 lógico)
                └──< servicio_ajustes.cuota_desde_id

facturas_venta ──< factura_archivos.factura_id
               ├──< factura_componentes.factura_id
               └──< cobranza_propuestas.factura_id

extractos ──< extracto_lineas.extracto_id ──< cobranza_propuestas.extracto_linea_id

oauth_clientes ──< oauth_conexiones.oauth_cliente_id ──< oauth_codigos.oauth_conexion_id
```

---

## Pendientes de schema (no migrados aún)

Para los módulos que faltan del MVP probablemente necesitemos:

- `notificaciones_enviadas` — para no duplicar avisos por SMTP (idempotencia del cron). Campos sugeridos: `id`, `tipo` (enum `vencimiento_proximo` / `vencida` / `ajuste_proximo`), `entidad`, `entidad_id`, `enviada_at`, `destinatarios`, `ok`, `error_msg`.
- `imports_historicos` — para trazar imports masivos de Excel. Campos sugeridos: `id`, `archivo_nombre`, `filas_total`, `filas_ok`, `filas_error`, `errores_json`, `user_id`, `created_at`.
- `password_resets` (si se implementa reset por email) — `id`, `user_id`, `token_hash`, `expires_at`, `used_at`.

Confirmar antes de crear migración.
