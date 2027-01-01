<?php

/**
 * Configuración global de la API.
 * Lee del entorno (.env cargado en App::build).
 * Valida claves obligatorias y aborta si faltan.
 */

declare(strict_types=1);

/**
 * Helper para leer del entorno con default y casting de tipo.
 */
function env_get(string $key, mixed $default = null, string $cast = 'string'): mixed
{
    $value = $_ENV[$key] ?? getenv($key);
    if ($value === false || $value === null || $value === '') {
        return $default;
    }
    return match ($cast) {
        'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default,
        'int' => (int) $value,
        // Filtro estricto: array_filter a secas descarta el "0" (ej. NOTIF_DIAS_PREVIOS=3,1,0)
        'array' => array_values(array_filter(
            array_map('trim', explode(',', (string) $value)),
            static fn (string $v): bool => $v !== '',
        )),
        default => (string) $value,
    };
}

/**
 * Aborta si falta una variable obligatoria.
 */
function env_required(string $key): string
{
    $value = $_ENV[$key] ?? getenv($key);
    if ($value === false || $value === null || $value === '') {
        throw new RuntimeException("Variable de entorno obligatoria no definida: {$key}");
    }
    return (string) $value;
}

$env = env_get('APP_ENV', 'production');
$isProduction = $env === 'production';

return [
    'app' => [
        'name' => env_get('APP_NAME', 'ITHub API'),
        'env' => $env,
        'debug' => env_get('APP_DEBUG', false, 'bool'),
        'url' => env_required('APP_URL'),
        'frontend_url' => env_required('FRONTEND_URL'),
        'timezone' => env_get('TIMEZONE', 'America/Argentina/Buenos_Aires'),
        'is_production' => $isProduction,
    ],

    'db' => [
        'driver' => env_get('DB_DRIVER', 'mysql'),
        'host' => env_required('DB_HOST'),
        'port' => env_get('DB_PORT', 3306, 'int'),
        'database' => env_required('DB_NAME'),
        'username' => env_required('DB_USER'),
        'password' => env_required('DB_PASS'),
        'charset' => env_get('DB_CHARSET', 'utf8mb4'),
        'collation' => env_get('DB_COLLATION', 'utf8mb4_unicode_ci'),
        'prefix' => '',
        'options' => [
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false, // prepared statements reales
        ],
    ],

    'jwt' => [
        'secret' => env_required('JWT_SECRET'),
        'algo' => 'HS256',
        'issuer' => env_required('JWT_ISSUER'),
        'audience' => env_required('JWT_AUDIENCE'),
        'access_ttl' => env_get('JWT_ACCESS_TTL', 900, 'int'),
        'refresh_ttl' => env_get('JWT_REFRESH_TTL', 604800, 'int'),
    ],

    'cookie' => [
        'domain' => env_required('COOKIE_DOMAIN'),
        'secure' => env_get('COOKIE_SECURE', true, 'bool'),
        'samesite' => env_get('COOKIE_SAMESITE', 'Strict'),
        'httponly' => true,
        'refresh_path' => '/api/v1/auth',
        'refresh_name' => 'ithub_refresh',
        'csrf_name' => 'ithub_csrf',
    ],

    'cors' => [
        'allowed_origins' => array_filter([
            env_required('FRONTEND_URL'),
            $env === 'local' ? 'http://localhost:3000' : null,
        ]),
        'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        'allowed_headers' => ['Content-Type', 'Authorization', 'X-CSRF-Token', 'X-Request-ID'],
        'exposed_headers' => ['X-Request-ID'],
        'allow_credentials' => true,
        'max_age' => 86400,
    ],

    'security' => [
        'hsts_max_age' => env_get('HSTS_MAX_AGE', 31536000, 'int'),
        'enable_hsts' => env_get('ENABLE_HSTS', true, 'bool'),
        'admin_ip_allowlist' => env_get('ADMIN_IP_ALLOWLIST', [], 'array'),
        // Solo para el hash aleatorio de password_hash (columna NOT NULL). No hay
        // login con password: el unico acceso es con Google Workspace.
        'bcrypt_cost' => 12,
    ],

    'ratelimit' => [
        // [limit, window_seconds]
        'login_per_email' => [5, 900],     // 5 / 15 min
        'login_per_ip' => [20, 900],
        'refresh_per_ip' => [20, 60],
        'import' => [10, 3600],
        'extractos' => [60, 3600],          // carga de extractos (varios bancos por tanda)
        'general_per_user' => [120, 60],
        'oauth_per_ip' => [30, 600],        // registro / token / authorize del conector
        'mcp_per_user' => [90, 60],         // llamadas de Claude al conector
    ],

    // Conector MCP para Claude (login OAuth propio, independiente del de la web)
    'mcp' => [
        // Redirect URIs aceptadas: solo las de Claude. Cualquier otra se rechaza.
        'redirect_uris' => array_values(array_unique(array_merge(
            ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'],
            env_get('MCP_EXTRA_REDIRECT_URIS', [], 'array'),
        ))),
        // Roles que pueden autorizar el conector
        'roles' => env_get('MCP_ROLES', ['admin'], 'array'),
        'access_ttl' => env_get('MCP_ACCESS_TTL', 3600, 'int'),          // 1 hora
        'refresh_ttl' => env_get('MCP_REFRESH_TTL', 2592000, 'int'),     // 30 días sin uso
        'code_ttl' => 120,
    ],

    'cron' => [
        'token' => env_required('CRON_TOKEN'),
        'allowed_ips' => env_get('CRON_ALLOWED_IPS', ['127.0.0.1', '::1'], 'array'),
    ],

    'google_drive' => [
        'service_account_path' => env_get('GOOGLE_SERVICE_ACCOUNT_JSON_PATH', 'storage/credentials/service-account.json'),
        'impersonate_user' => env_get('GOOGLE_IMPERSONATE_USER', ''),
        'allowed_mimes' => [
            'application/pdf',
            'image/png',
            'image/jpeg',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-excel',
            'text/csv',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ],
        'max_file_size_bytes' => 25 * 1024 * 1024, // 25 MB
    ],

    // Login con Google (Sign in with Google, solo cuentas del dominio).
    // Sin client_id el endpoint /auth/google responde GOOGLE_LOGIN_DISABLED.
    'google_login' => [
        'client_id' => env_get('GOOGLE_OAUTH_CLIENT_ID', ''),
        'hosted_domain' => env_get('GOOGLE_OAUTH_HOSTED_DOMAIN', 'intellihelp.tech'),
    ],

    // Ingreso con ITHub (sesión única de Intellihelp, OpenID Connect). Con
    // client_id y client_secret el ingreso pasa por ITHub y /auth/google queda
    // apagado; sin ellos sigue el login con Google de siempre. El secreto vive
    // solo en api/.env del servidor (ver docs/ithub-login-setup.md).
    'ithub' => [
        'issuer' => rtrim((string) env_get('ITHUB_ISSUER', 'https://ithub.intellihelp.tech'), '/'),
        'client_id' => env_get('ITHUB_CLIENT_ID', ''),
        'client_secret' => env_get('ITHUB_CLIENT_SECRET', ''),
        // Callback de la API registrado en ITHub (coincidencia exacta)
        'redirect_uri' => env_get(
            'ITHUB_REDIRECT_URI',
            rtrim(env_required('APP_URL'), '/') . '/api/v1/auth/ithub/callback'
        ),
        // Adónde vuelve ITHub después de cerrar la sesión (registrada en ITHub)
        'post_logout_uri' => env_get(
            'ITHUB_POST_LOGOUT_URI',
            rtrim(env_required('FRONTEND_URL'), '/') . '/login/'
        ),
    ],

    // CRM: negocios ganados para facturar (ver Services\CrmClient). La clave y el
    // secreto se generan en el CRM → API, permiso "Negocios ganados (Facturación)".
    // Vacíos = integración apagada.
    'crm' => [
        'url' => rtrim((string) env_get('CRM_URL', 'https://intellihelp.tech/crm'), '/'),
        'api_key' => env_get('CRM_API_KEY', ''),
        'api_secret' => env_get('CRM_API_SECRET', ''),
    ],

    'smtp' => [
        'host' => env_get('SMTP_HOST', ''),
        'port' => env_get('SMTP_PORT', 587, 'int'),
        'user' => env_get('SMTP_USER', ''),
        'pass' => env_get('SMTP_PASS', ''),
        'from' => env_get('SMTP_FROM', ''),
        'from_name' => env_get('SMTP_FROM_NAME', 'ITHub'),
        'encryption' => env_get('SMTP_ENCRYPTION', 'tls'),
    ],

    'notifications' => [
        'dias_previos' => env_get('NOTIF_DIAS_PREVIOS', [3, 1, 0], 'array'),
        'dias_vencida' => env_get('NOTIF_DIAS_VENCIDA', [1, 7, 15, 30], 'array'),
        'cc_emails' => env_get('NOTIF_CC_EMAILS', [], 'array'),
    ],

    'logging' => [
        'level' => env_get('LOG_LEVEL', 'info'),
        'retention_days' => env_get('LOG_RETENTION_DAYS', 90, 'int'),
        'path' => 'storage/logs',
    ],

    'storage' => [
        'logs' => 'storage/logs',
        'cache' => 'storage/cache',
        'exports' => 'storage/exports',
        'imports' => 'storage/imports',
        'extractos' => 'storage/extractos',
        'ratelimit' => 'storage/ratelimit',
        'credentials' => 'storage/credentials',
    ],
];
