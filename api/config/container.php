<?php

/**
 * Definiciones del container DI (PHP-DI).
 * Las claves `settings` y `basePath` se inyectan dinámicamente desde App::build.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Repositories\ClienteRepository;
use ITHub\Api\Repositories\FacturaRepository;
use ITHub\Api\Repositories\ServicioRepository;
use ITHub\Api\Services\AuditoriaService;
use ITHub\Api\Services\AuthService;
use ITHub\Api\Services\BackupService;
use ITHub\Api\Services\ClienteService;
use ITHub\Api\Services\CobranzaService;
use ITHub\Api\Services\ExtractoService;
use ITHub\Api\Services\DashboardService;
use ITHub\Api\Services\FacturaImportService;
use ITHub\Api\Services\GoogleIdTokenVerifier;
use ITHub\Api\Services\FacturaService;
use ITHub\Api\Services\CrmClient;
use ITHub\Api\Services\CrmNegociosService;
use ITHub\Api\Services\ItHubOidcClient;
use ITHub\Api\Services\JwtService;
use ITHub\Api\Services\ServicioAjusteService;
use ITHub\Api\Services\ServicioCuotaService;
use ITHub\Api\Services\ServicioService;
use ITHub\Api\Services\ExportService;
use ITHub\Api\Services\FacturacionAutomaticaService;
use ITHub\Api\Services\GoogleDriveService;
use ITHub\Api\Services\MailerService;
use ITHub\Api\Services\McpTools;
use ITHub\Api\Services\OAuthService;
use ITHub\Api\Services\NotificacionService;
use ITHub\Api\Services\RollingWindowService;
use ITHub\Api\Services\ServiciosMetricsService;
use ITHub\Api\Services\UsuarioService;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Monolog\Processor\UidProcessor;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ResponseFactory as SlimResponseFactory;

return [

    // ============================================================
    // PSR-17 Response factory (necesario para varios middlewares)
    // ============================================================
    ResponseFactoryInterface::class => function (): ResponseFactoryInterface {
        return new SlimResponseFactory();
    },

    // ============================================================
    // Logging (Monolog con rotación diaria + filtro de PII)
    // ============================================================
    LoggerInterface::class => function (ContainerInterface $c): LoggerInterface {
        $settings = $c->get('settings');
        $basePath = $c->get('basePath');

        $logger = new Logger('app');
        $logPath = $basePath . '/' . $settings['logging']['path'];
        if (!is_dir($logPath)) {
            @mkdir($logPath, 0750, true);
        }

        $level = match (strtolower($settings['logging']['level'])) {
            'debug' => Logger::DEBUG,
            'warning' => Logger::WARNING,
            'error' => Logger::ERROR,
            default => Logger::INFO,
        };

        $handler = new RotatingFileHandler(
            $logPath . '/app.log',
            $settings['logging']['retention_days'],
            $level
        );
        $handler->setFormatter(new LineFormatter(
            "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
            'Y-m-d H:i:s',
            true,
            true
        ));

        $logger->pushHandler($handler);
        $logger->pushProcessor(new UidProcessor(8));
        $logger->pushProcessor(new PsrLogMessageProcessor());
        // Filtro de PII (custom processor) – ofuscamos email, cuit y secretos
        $logger->pushProcessor(static function (\Monolog\LogRecord $record): \Monolog\LogRecord {
            return $record->with(context: \ITHub\Api\Support\PiiFilter::filter($record->context));
        });

        return $logger;
    },

    // ============================================================
    // Eloquent / Capsule
    // ============================================================
    Capsule::class => function (ContainerInterface $c): Capsule {
        $settings = $c->get('settings');
        $capsule = new Capsule();
        $capsule->addConnection($settings['db']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        return $capsule;
    },

    // Forzamos boot de Capsule cuando arranca la app (vía middleware)
    'eloquent.boot' => function (ContainerInterface $c): true {
        $c->get(Capsule::class);
        return true;
    },

    // ============================================================
    // Servicios de auth y auditoría
    // ============================================================
    JwtService::class => function (ContainerInterface $c): JwtService {
        return new JwtService($c);
    },

    AuditoriaService::class => function (): AuditoriaService {
        return new AuditoriaService();
    },

    GoogleIdTokenVerifier::class => fn (ContainerInterface $c) => new GoogleIdTokenVerifier(
        (string) ($c->get('settings')['google_login']['client_id'] ?? '')
    ),

    ItHubOidcClient::class => fn (ContainerInterface $c) => new ItHubOidcClient(
        (array) ($c->get('settings')['ithub'] ?? []),
        $c->get('basePath') . '/' . $c->get('settings')['storage']['cache']
    ),

    AuthService::class => function (ContainerInterface $c): AuthService {
        return new AuthService(
            $c,
            $c->get(JwtService::class),
            $c->get(AuditoriaService::class),
            $c->get(LoggerInterface::class)
        );
    },

    // ============================================================
    // Clientes
    // ============================================================
    ClienteRepository::class => fn () => new ClienteRepository(),
    ClienteService::class => fn (ContainerInterface $c) => new ClienteService(
        $c->get(ClienteRepository::class),
        $c->get(AuditoriaService::class)
    ),

    // ============================================================
    // Facturas
    // ============================================================
    FacturaRepository::class => fn () => new FacturaRepository(),
    FacturaService::class => fn (ContainerInterface $c) => new FacturaService(
        $c->get(FacturaRepository::class),
        $c->get(ClienteRepository::class),
        $c->get(AuditoriaService::class),
        $c->get(GoogleDriveService::class),
    ),
    // Gestión de cobranza asistida
    CobranzaService::class => fn (ContainerInterface $c) => new CobranzaService(
        $c->get(AuditoriaService::class),
    ),
    ExtractoService::class => fn (ContainerInterface $c) => new ExtractoService(
        $c->get(GoogleDriveService::class),
        $c->get(AuditoriaService::class),
        $c->get('basePath') . '/' . $c->get('settings')['storage']['extractos'],
        // Guardar en disco solo fuera de producción, cuando Drive no está configurado
        !$c->get('settings')['app']['is_production'],
        (int) $c->get('settings')['google_drive']['max_file_size_bytes'],
    ),

    // Conector MCP (Claude)
    OAuthService::class => fn (ContainerInterface $c) => new OAuthService(
        $c->get('settings'),
        $c->get(AuditoriaService::class),
    ),
    McpTools::class => fn (ContainerInterface $c) => new McpTools(
        $c->get(ClienteRepository::class),
        $c->get(FacturaRepository::class),
        $c->get(ServicioRepository::class),
        $c->get(DashboardService::class),
        $c->get(ServiciosMetricsService::class),
        $c->get(CobranzaService::class),
        $c->get(ExtractoService::class),
    ),

    FacturaImportService::class => fn (ContainerInterface $c) => new FacturaImportService(
        $c->get(FacturaService::class),
        $c->get(AuditoriaService::class),
        $c->get('basePath') . '/' . $c->get('settings')['storage']['imports'],
    ),

    // ============================================================
    // Dashboard
    // ============================================================
    DashboardService::class => fn () => new DashboardService(),
    ServiciosMetricsService::class => fn () => new ServiciosMetricsService(),

    // ============================================================
    // Servicios
    // ============================================================
    ServicioRepository::class => fn () => new ServicioRepository(),
    ServicioService::class => fn (ContainerInterface $c) => new ServicioService(
        $c->get(ServicioRepository::class),
        $c->get(AuditoriaService::class),
        $c->get(CrmClient::class)
    ),
    CrmClient::class => fn (ContainerInterface $c) => new CrmClient((array) ($c->get('settings')['crm'] ?? [])),
    CrmNegociosService::class => fn (ContainerInterface $c) => new CrmNegociosService(
        $c->get(CrmClient::class),
        $c->get(ClienteService::class)
    ),
    ServicioCuotaService::class => fn (ContainerInterface $c) => new ServicioCuotaService(
        $c->get(FacturaService::class),
        $c->get(AuditoriaService::class)
    ),
    ServicioAjusteService::class => fn (ContainerInterface $c) => new ServicioAjusteService(
        $c->get(AuditoriaService::class)
    ),

    // ============================================================
    // Usuarios (ABM admin)
    // ============================================================
    UsuarioService::class => fn (ContainerInterface $c) => new UsuarioService(
        $c,
        $c->get(AuditoriaService::class)
    ),

    // ============================================================
    // Mailer + Notificaciones
    // ============================================================
    MailerService::class => fn (ContainerInterface $c) => new MailerService(
        $c,
        $c->get(LoggerInterface::class)
    ),
    NotificacionService::class => fn (ContainerInterface $c) => new NotificacionService(
        $c,
        $c->get(MailerService::class),
        $c->get(LoggerInterface::class)
    ),
    RollingWindowService::class => fn (ContainerInterface $c) => new RollingWindowService(
        $c->get(LoggerInterface::class)
    ),

    // ============================================================
    // Google Drive
    // ============================================================
    GoogleDriveService::class => fn (ContainerInterface $c) => new GoogleDriveService(
        $c,
        $c->get(LoggerInterface::class)
    ),

    // ============================================================
    // Copia de seguridad de datos
    // ============================================================
    BackupService::class => fn (ContainerInterface $c) => new BackupService(
        $c->get(LoggerInterface::class)
    ),

    // ============================================================
    // Exports
    // ============================================================
    ExportService::class => fn (ContainerInterface $c) => new ExportService(
        $c,
        $c->get(FacturaRepository::class)
    ),

    // ============================================================
    // Facturación automática
    // ============================================================
    FacturacionAutomaticaService::class => fn (ContainerInterface $c) => new FacturacionAutomaticaService(
        $c->get(AuditoriaService::class),
        $c->get(LoggerInterface::class),
    ),
];
