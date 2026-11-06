<?php

/**
 * Importa una copia de seguridad de datos (JSON ithub-backup) desde la consola,
 * sin pasar por la API. Mismo servicio y mismas validaciones que POST /backup/import.
 *
 * Uso:
 *   php scripts/import_backup_cli.php <ruta.json> <email_admin_actor>
 *
 * En Docker (local):
 *   docker compose exec api php scripts/import_backup_cli.php /tmp/ithub-backup.json admin@intellihelp.tech
 *
 * ATENCION: reemplaza TODOS los datos de negocio del entorno (ver BackupService).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Bootstrap\App;
use ITHub\Api\Models\User;
use ITHub\Api\Services\BackupService;

$ruta = (string) ($argv[1] ?? '');
$email = strtolower(trim((string) ($argv[2] ?? '')));

if ($ruta === '' || $email === '') {
    fwrite(STDERR, "Uso: php scripts/import_backup_cli.php <ruta.json> <email_admin_actor>\n");
    exit(1);
}
if (!is_readable($ruta)) {
    fwrite(STDERR, "No se puede leer {$ruta}\n");
    exit(1);
}

try {
    $slim = (new App(dirname(__DIR__)))->build();
    $container = $slim->getContainer();
    $container?->get(Capsule::class);

    $actor = User::where('email', $email)->first();
    if ($actor === null) {
        fwrite(STDERR, "No existe el usuario {$email} en este entorno.\n");
        exit(1);
    }

    $payload = json_decode((string) file_get_contents($ruta), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
        fwrite(STDERR, "El archivo no contiene un objeto JSON.\n");
        exit(1);
    }

    /** @var BackupService $service */
    $service = $container->get(BackupService::class);
    $resumen = $service->import($payload, $actor);

    echo json_encode($resumen, JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    if (method_exists($e, 'getErrors')) {
        fwrite(STDERR, json_encode($e->getErrors(), JSON_UNESCAPED_UNICODE) . "\n");
    }
    exit(1);
}
