<?php

declare(strict_types=1);

namespace ITHub\Api\Bootstrap;

use ITHub\Api\Controllers\ArchivadosController;
use ITHub\Api\Controllers\ArchivosController;
use ITHub\Api\Controllers\AuditoriaController;
use ITHub\Api\Controllers\AuthController;
use ITHub\Api\Controllers\BackupController;
use ITHub\Api\Controllers\ClientesController;
use ITHub\Api\Controllers\CrmController;
use ITHub\Api\Controllers\CobranzaController;
use ITHub\Api\Controllers\ConfigController;
use ITHub\Api\Controllers\CronController;
use ITHub\Api\Controllers\DashboardController;
use ITHub\Api\Controllers\ExportController;
use ITHub\Api\Controllers\FacturaImportController;
use ITHub\Api\Controllers\FacturasController;
use ITHub\Api\Controllers\HealthController;
use ITHub\Api\Controllers\McpController;
use ITHub\Api\Controllers\OAuthController;
use ITHub\Api\Controllers\ServiciosController;
use ITHub\Api\Controllers\UsuariosController;
use ITHub\Api\Middleware\JwtAuthMiddleware;
use ITHub\Api\Middleware\McpAuthMiddleware;
use ITHub\Api\Middleware\RateLimitMiddleware;
use ITHub\Api\Middleware\RoleMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Definición de rutas REST. El base path /api/v1 está seteado en App::build.
 */
final class Routes
{
    public static function register(App $app): void
    {
        // Health (público)
        $app->get('/health', [HealthController::class, 'check']);

        // ============================================================
        // CRON (público — auth via header X-Cron-Token + IP allowlist
        //   o JWT admin para gatillo manual desde la UI)
        // ============================================================
        $app->post('/cron/recordatorios', [CronController::class, 'recordatorios']);
        $app->post('/cron/recalcular', [CronController::class, 'recalcular']);
        $app->post('/cron/rolling-window', [CronController::class, 'rollingWindow']);
        $app->post('/cron/facturar-automatico', [CronController::class, 'facturarAutomatico']);
        $app->post('/cron/diario', [CronController::class, 'diario']);

        // ============================================================
        // CONECTOR MCP (Claude)
        //   - /mcp: JSON-RPC, autenticado con el access token OAuth del conector
        //   - /oauth/*: servidor de autorización (metadatos, registro, token)
        //   Los metadatos también se sirven en /.well-known/... (WellKnownMiddleware)
        // ============================================================
        $app->post('/mcp', [McpController::class, 'handle'])
            ->add(new RateLimitMiddleware('mcp'))
            ->add(McpAuthMiddleware::class);
        $app->map(['GET', 'DELETE'], '/mcp', [McpController::class, 'metodoNoPermitido'])
            ->add(McpAuthMiddleware::class);

        $app->group('/oauth', function (RouteCollectorProxy $g): void {
            $g->get('/resource-metadata', [OAuthController::class, 'resourceMetadata']);
            $g->get('/server-metadata', [OAuthController::class, 'serverMetadata']);
            $g->post('/register', [OAuthController::class, 'register'])
                ->add(new RateLimitMiddleware('oauth'));
            $g->get('/authorize', [OAuthController::class, 'authorize'])
                ->add(new RateLimitMiddleware('oauth'));
            $g->post('/token', [OAuthController::class, 'token'])
                ->add(new RateLimitMiddleware('oauth'));
            $g->post('/revoke', [OAuthController::class, 'revoke'])
                ->add(new RateLimitMiddleware('oauth'));
        });

        // ============================================================
        // AUTH (rutas públicas con rate limit estricto)
        // ============================================================
        $app->group('/auth', function (RouteCollectorProxy $g): void {
            // Con qué se ingresa (lo consulta la pantalla de ingreso)
            $g->get('/metodos', [AuthController::class, 'metodos']);

            // Ingreso con ITHub (sesión única). login/callback son navegaciones
            // del navegador; el aviso de cierre lo manda ITHub por detrás.
            // (perfil general por IP: el de login permite muy pocos y una oficina
            // comparte IP; cada ingreso pasa dos veces por acá)
            $g->get('/ithub/login', [AuthController::class, 'ithubLogin'])
                ->add(new RateLimitMiddleware('general'));
            $g->get('/ithub/callback', [AuthController::class, 'ithubCallback'])
                ->add(new RateLimitMiddleware('general'));
            $g->post('/ithub/logout', [AuthController::class, 'ithubAvisoCierre']);

            // Login con Google Workspace (solo sin ITHub). Rate limit por IP (no hay email en el body)
            $g->post('/google', [AuthController::class, 'google'])
                ->add(new RateLimitMiddleware('login'));
            $g->post('/refresh', [AuthController::class, 'refresh'])
                ->add(new RateLimitMiddleware('refresh'));
            $g->post('/logout', [AuthController::class, 'logout']);

            // Rutas autenticadas
            $g->get('/me', [AuthController::class, 'me'])
                ->add(JwtAuthMiddleware::class);
            $g->post('/logout-all', [AuthController::class, 'logoutAll'])
                ->add(JwtAuthMiddleware::class);
        });

        // ============================================================
        // RUTAS PROTEGIDAS (todas requieren JWT)
        // ============================================================
        $app->group('', function (RouteCollectorProxy $g): void {
            // ----- Clientes -----
            $g->get('/clientes', [ClientesController::class, 'index']);
            $g->get('/clientes/{id:[0-9]+}', [ClientesController::class, 'show']);
            $g->get('/clientes/{id:[0-9]+}/facturas', [ClientesController::class, 'facturas']);
            $g->post('/clientes', [ClientesController::class, 'store'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->put('/clientes/{id:[0-9]+}', [ClientesController::class, 'update'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->delete('/clientes/{id:[0-9]+}', [ClientesController::class, 'destroy'])
                ->add(new RoleMiddleware(['admin']));

            // ----- Facturas -----
            $g->get('/cuotas-facturables', [FacturasController::class, 'cuotasFacturables']);
            // Próximas a facturar: cuotas pendientes con su modo de facturación y avisos efectivos
            $g->get('/cuotas-proximas', [FacturasController::class, 'cuotasProximas']);
            $g->get('/preferencias-facturacion', [FacturasController::class, 'preferenciasFacturacion']);
            $g->get('/facturas', [FacturasController::class, 'index']);
            $g->get('/facturas/{id:[0-9]+}', [FacturasController::class, 'show']);
            $g->get('/facturas/{id:[0-9]+}/historial', [FacturasController::class, 'historial']);
            $g->post('/facturas', [FacturasController::class, 'store'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->put('/facturas/{id:[0-9]+}', [FacturasController::class, 'update']);
            // ↑ permisos finos resueltos en el service según rol (cobranzas edita subset)
            $g->patch('/facturas/{id:[0-9]+}/check-cobranza', [FacturasController::class, 'checkCobranza'])
                ->add(new RoleMiddleware(['admin', 'cobranzas']));
            // POST (no PATCH): PHP solo parsea multipart/form-data ($_FILES) en POST,
            // y este endpoint recibe el PDF de la factura.
            $g->post('/facturas/{id:[0-9]+}/marcar-enviada', [FacturasController::class, 'marcarEnviada'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->delete('/facturas/{id:[0-9]+}', [FacturasController::class, 'destroy'])
                ->add(new RoleMiddleware(['admin']));

            // ----- Conector MCP: consentimiento y conexiones (con sesión de la web) -----
            $g->get('/oauth/solicitud', [OAuthController::class, 'solicitud']);
            $g->post('/oauth/consentir', [OAuthController::class, 'consentir']);
            $g->get('/oauth/conexiones', [OAuthController::class, 'conexiones']);
            $g->delete('/oauth/conexiones/{id:[0-9]+}', [OAuthController::class, 'revocarConexion']);

            // ----- Gestión de cobranza asistida (admin + cobranzas) -----
            // Propuestas de Claude (conector MCP) o manuales; siempre las confirma una persona.
            $g->group('/cobranza', function (RouteCollectorProxy $c): void {
                $c->get('/pendientes', [CobranzaController::class, 'pendientes']);
                $c->get('/facturas/{id:[0-9]+}', [CobranzaController::class, 'factura']);
                $c->get('/movimientos', [CobranzaController::class, 'movimientos']);
                $c->post('/propuestas', [CobranzaController::class, 'proponer']);
                $c->post('/propuestas/{id:[0-9]+}/confirmar', [CobranzaController::class, 'confirmar']);
                $c->post('/propuestas/{id:[0-9]+}/descartar', [CobranzaController::class, 'descartar']);

                $c->get('/extractos', [CobranzaController::class, 'extractos']);
                $c->post('/extractos', [CobranzaController::class, 'subirExtracto'])
                    ->add(new RateLimitMiddleware('extractos'));
                $c->post('/extractos/analizar', [CobranzaController::class, 'analizarExtracto']);
                $c->get('/extractos/{id:[0-9]+}', [CobranzaController::class, 'extracto']);
                $c->get('/extractos/{id:[0-9]+}/lineas', [CobranzaController::class, 'extractoLineas']);
                $c->get('/extractos/{id:[0-9]+}/archivo', [CobranzaController::class, 'extractoArchivo']);
                // Borrar un extracto elimina el archivo de respaldo: solo admin
                $c->delete('/extractos/{id:[0-9]+}', [CobranzaController::class, 'eliminarExtracto'])
                    ->add(new RoleMiddleware(['admin']));
            })->add(new RoleMiddleware(['admin', 'cobranzas']));

            // ----- Export de facturas -----
            $g->get('/facturas/export', [ExportController::class, 'facturas']);

            // ----- Import de facturas históricas (admin + ventas, mismos roles que el alta) -----
            $g->get('/facturas/import/plantilla', [FacturaImportController::class, 'plantilla'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->post('/facturas/import/preview', [FacturaImportController::class, 'preview'])
                ->add(new RateLimitMiddleware('import'))
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->post('/facturas/import/confirm', [FacturaImportController::class, 'confirm'])
                ->add(new RateLimitMiddleware('import'))
                ->add(new RoleMiddleware(['admin', 'ventas']));

            // ----- Adjuntos de facturas (Google Drive) -----
            $g->get('/facturas/{id:[0-9]+}/archivos', [ArchivosController::class, 'index']);
            $g->post('/facturas/{id:[0-9]+}/archivos', [ArchivosController::class, 'store'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->delete('/facturas/{id:[0-9]+}/archivos/{archivoId:[0-9]+}', [ArchivosController::class, 'destroy'])
                ->add(new RoleMiddleware(['admin']));

            // ----- Negocios ganados en el CRM, pendientes de cargar -----
            $g->get('/crm/negocios-pendientes', [CrmController::class, 'pendientes'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->post('/crm/negocios/{id:[0-9]+}/cliente', [CrmController::class, 'prepararCliente'])
                ->add(new RoleMiddleware(['admin', 'ventas']));

            // ----- Servicios -----
            $g->get('/servicios', [ServiciosController::class, 'index']);
            $g->get('/servicios/{id:[0-9]+}', [ServiciosController::class, 'show']);
            $g->post('/servicios', [ServiciosController::class, 'store'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->put('/servicios/{id:[0-9]+}', [ServiciosController::class, 'update'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->delete('/servicios/{id:[0-9]+}', [ServiciosController::class, 'destroy'])
                ->add(new RoleMiddleware(['admin']));

            // Acciones de estado del servicio
            $g->patch('/servicios/{id:[0-9]+}/pausar', [ServiciosController::class, 'pausar'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->patch('/servicios/{id:[0-9]+}/reanudar', [ServiciosController::class, 'reanudar'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->patch('/servicios/{id:[0-9]+}/cancelar', [ServiciosController::class, 'cancelar'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->post('/servicios/{id:[0-9]+}/extender', [ServiciosController::class, 'extender'])
                ->add(new RoleMiddleware(['admin', 'ventas']));

            // Acciones sobre cuotas del cronograma
            $g->patch('/servicios/{id:[0-9]+}/cuotas/{cid:[0-9]+}', [ServiciosController::class, 'editarCuota'])
                ->add(new RoleMiddleware(['admin']));
            $g->patch('/servicios/{id:[0-9]+}/cuotas/{cid:[0-9]+}/omitir', [ServiciosController::class, 'omitirCuota'])
                ->add(new RoleMiddleware(['admin']));
            $g->patch('/servicios/{id:[0-9]+}/cuotas/{cid:[0-9]+}/cancelar', [ServiciosController::class, 'cancelarCuota'])
                ->add(new RoleMiddleware(['admin']));
            $g->post('/servicios/{id:[0-9]+}/cuotas/{cid:[0-9]+}/facturar', [ServiciosController::class, 'facturarCuota'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            // Override por cuota: facturación automática/manual y recordatorios al cliente
            $g->patch('/servicios/{id:[0-9]+}/cuotas/{cid:[0-9]+}/preferencias', [ServiciosController::class, 'preferenciasCuota'])
                ->add(new RoleMiddleware(['admin', 'ventas']));

            // Ajustes de tarifa
            $g->get('/servicios/{id:[0-9]+}/ajustes', [ServiciosController::class, 'listarAjustes']);
            $g->post('/servicios/{id:[0-9]+}/ajustes', [ServiciosController::class, 'crearAjuste'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->post('/servicios/{id:[0-9]+}/ajustes/{aid:[0-9]+}/aplicar', [ServiciosController::class, 'aplicarAjuste'])
                ->add(new RoleMiddleware(['admin', 'ventas']));
            $g->delete('/servicios/{id:[0-9]+}/ajustes/{aid:[0-9]+}', [ServiciosController::class, 'eliminarAjuste'])
                ->add(new RoleMiddleware(['admin']));

            // ----- Dashboard -----
            $g->get('/dashboard/kpis', [DashboardController::class, 'kpis']);
            $g->get('/dashboard/tendencias', [DashboardController::class, 'tendencias']);
            $g->get('/dashboard/aging', [DashboardController::class, 'aging']);
            $g->get('/dashboard/top-clientes', [DashboardController::class, 'topClientes']);
            $g->get('/dashboard/distribucion-tipo', [DashboardController::class, 'distribucionTipo']);
            $g->get('/dashboard/distribucion-moneda', [DashboardController::class, 'distribucionMoneda']);

            // Dashboard de Servicios (chunk 7)
            $g->get('/dashboard/servicios-activos', [DashboardController::class, 'serviciosActivos']);
            $g->get('/dashboard/cuotas-mes', [DashboardController::class, 'cuotasDelMes']);
            $g->get('/dashboard/ajustes-proximos', [DashboardController::class, 'ajustesProximos']);
            $g->get('/dashboard/mrr', [DashboardController::class, 'mrr']);

            // ----- Usuarios (admin only) -----
            $g->get('/usuarios', [UsuariosController::class, 'index'])
                ->add(new RoleMiddleware(['admin']));
            $g->get('/usuarios/{id:[0-9]+}', [UsuariosController::class, 'show'])
                ->add(new RoleMiddleware(['admin']));
            $g->post('/usuarios', [UsuariosController::class, 'store'])
                ->add(new RoleMiddleware(['admin']));
            $g->put('/usuarios/{id:[0-9]+}', [UsuariosController::class, 'update'])
                ->add(new RoleMiddleware(['admin']));
            $g->patch('/usuarios/{id:[0-9]+}/activar', [UsuariosController::class, 'activar'])
                ->add(new RoleMiddleware(['admin']));
            $g->delete('/usuarios/{id:[0-9]+}', [UsuariosController::class, 'destroy'])
                ->add(new RoleMiddleware(['admin']));

            // ----- Config (admin only) -----
            $g->get('/config', [ConfigController::class, 'index'])
                ->add(new RoleMiddleware(['admin']));
            $g->put('/config/{clave:[a-z_0-9]+}', [ConfigController::class, 'update'])
                ->add(new RoleMiddleware(['admin']));

            // ----- Auditoria (admin only) -----
            $g->get('/auditoria', [AuditoriaController::class, 'index'])
                ->add(new RoleMiddleware(['admin']));

            // ----- Archivados (admin only) -----
            $g->get('/archivados', [ArchivadosController::class, 'index'])
                ->add(new RoleMiddleware(['admin']));
            $g->post('/archivados/{entidad:[a-z]+}/{id:[0-9]+}/restaurar', [ArchivadosController::class, 'restaurar'])
                ->add(new RoleMiddleware(['admin']));

            // ----- Copia de seguridad de datos (admin only) -----
            $g->get('/backup/export', [BackupController::class, 'export'])
                ->add(new RoleMiddleware(['admin']));
            $g->post('/backup/import', [BackupController::class, 'import'])
                ->add(new RateLimitMiddleware('import'))
                ->add(new RoleMiddleware(['admin']));

            // ----- Cron manual desde UI (admin) -----
            $g->post('/admin/cron/recordatorios', [CronController::class, 'recordatorios'])
                ->add(new RoleMiddleware(['admin']));
            $g->post('/admin/cron/recalcular', [CronController::class, 'recalcular'])
                ->add(new RoleMiddleware(['admin']));
            $g->post('/admin/cron/rolling-window', [CronController::class, 'rollingWindow'])
                ->add(new RoleMiddleware(['admin']));
            $g->post('/admin/cron/facturar-automatico', [CronController::class, 'facturarAutomatico'])
                ->add(new RoleMiddleware(['admin']));
            $g->post('/admin/cron/diario', [CronController::class, 'diario'])
                ->add(new RoleMiddleware(['admin']));
        })
            // Orden de ejecución (LIFO): JwtAuth → RateLimit → ruta
            ->add(new RateLimitMiddleware('general'))
            ->add(JwtAuthMiddleware::class);

        // ============================================================
        // FALLBACK 404 JSON
        // ============================================================
        $app->map(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], '/{routes:.+}', function (
            ServerRequestInterface $req,
            ResponseInterface $res
        ): ResponseInterface {
            $res->getBody()->write(json_encode([
                'error' => ['code' => 'NOT_FOUND', 'message' => 'Recurso no encontrado'],
            ], JSON_UNESCAPED_UNICODE));
            return $res
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withStatus(404);
        });
    }
}
