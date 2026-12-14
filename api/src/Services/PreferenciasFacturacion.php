<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use ITHub\Api\Models\ConfigApp;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioCuota;

/**
 * Resuelve las preferencias de facturación y de avisos en tres niveles:
 *
 *   cuota  →  servicio  →  global (config_app)
 *
 * Cada nivel puede dejar el valor en NULL para heredar del siguiente.
 *
 *  - Facturación automática: el cron genera la factura provisoria cuando llega
 *    la fecha de la cuota. Si es manual, la cuota queda "lista para facturar".
 *    Los servicios con componentes variables son siempre manuales: hay que
 *    cargar los valores del mes antes de facturar.
 *  - Recordatorios a clientes: mails de vencimiento próximo / factura vencida.
 */
final class PreferenciasFacturacion
{
    public const CLAVE_FACTURACION_AUTOMATICA = 'facturacion_automatica';
    public const CLAVE_RECORDATORIOS_CLIENTES = 'recordatorios_clientes';

    public const ORIGEN_CUOTA = 'cuota';
    public const ORIGEN_SERVICIO = 'servicio';
    public const ORIGEN_GLOBAL = 'global';
    /** Forzado a manual porque el servicio tiene componentes variables */
    public const ORIGEN_COMPONENTES = 'componentes';

    /** Sin fila en config_app: facturación automática encendida (comportamiento histórico). */
    private const DEFAULT_FACTURACION_AUTOMATICA = true;
    /** Sin fila en config_app: no se le escribe a ningún cliente hasta que un admin lo active. */
    private const DEFAULT_RECORDATORIOS_CLIENTES = false;

    /**
     * @return array{facturacion_automatica: bool, recordatorios_clientes: bool}
     */
    public static function globales(): array
    {
        return [
            'facturacion_automatica' => self::leerBool(self::CLAVE_FACTURACION_AUTOMATICA, self::DEFAULT_FACTURACION_AUTOMATICA),
            'recordatorios_clientes' => self::leerBool(self::CLAVE_RECORDATORIOS_CLIENTES, self::DEFAULT_RECORDATORIOS_CLIENTES),
        ];
    }

    /**
     * @param array{facturacion_automatica: bool, recordatorios_clientes: bool}|null $globales para no releer config en un loop
     * @return array{valor: bool, origen: string}
     */
    public static function facturacionAutomatica(?ServicioCuota $cuota, ?Servicio $servicio, ?array $globales = null): array
    {
        if ($servicio !== null && ComponentesFactura::tieneVariables($servicio->componentes)) {
            return ['valor' => false, 'origen' => self::ORIGEN_COMPONENTES];
        }
        return self::resolver(
            $cuota?->facturacion_automatica,
            $servicio?->facturacion_automatica,
            ($globales ?? self::globales())['facturacion_automatica'],
        );
    }

    /**
     * @param array{facturacion_automatica: bool, recordatorios_clientes: bool}|null $globales
     * @return array{valor: bool, origen: string}
     */
    public static function recordatoriosClientes(?ServicioCuota $cuota, ?Servicio $servicio, ?array $globales = null): array
    {
        return self::resolver(
            $cuota?->recordatorios_clientes,
            $servicio?->recordatorios_clientes,
            ($globales ?? self::globales())['recordatorios_clientes'],
        );
    }

    /**
     * @return array{valor: bool, origen: string}
     */
    private static function resolver(mixed $deCuota, mixed $deServicio, bool $global): array
    {
        if ($deCuota !== null) {
            return ['valor' => (bool) $deCuota, 'origen' => self::ORIGEN_CUOTA];
        }
        if ($deServicio !== null) {
            return ['valor' => (bool) $deServicio, 'origen' => self::ORIGEN_SERVICIO];
        }
        return ['valor' => $global, 'origen' => self::ORIGEN_GLOBAL];
    }

    private static function leerBool(string $clave, bool $default): bool
    {
        $row = ConfigApp::where('clave', $clave)->first();
        if ($row === null || $row->valor === null || $row->valor === '') {
            return $default;
        }
        return in_array(strtolower(trim((string) $row->valor)), ['1', 'true', 'si', 'sí', 'on', 'yes'], true);
    }

    /**
     * Normaliza un override recibido por la API: true / false / null (heredar).
     * Devuelve [valido, valor].
     *
     * @return array{0: bool, 1: ?bool}
     */
    public static function parsearOverride(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === 'heredar') {
            return [true, null];
        }
        if (is_bool($raw)) {
            return [true, $raw];
        }
        if ($raw === 1 || $raw === '1' || $raw === 'true') {
            return [true, true];
        }
        if ($raw === 0 || $raw === '0' || $raw === 'false') {
            return [true, false];
        }
        return [false, null];
    }
}
