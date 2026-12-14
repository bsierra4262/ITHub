<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Integration;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\FacturaVenta;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioCuota;
use ITHub\Api\Models\User;
use ITHub\Api\Services\FacturacionAutomaticaService;
use ITHub\Api\Services\NotificacionService;
use ITHub\Api\Services\PreferenciasFacturacion;
use ITHub\Api\Services\ServicioCuotaService;
use ITHub\Api\Services\ServicioService;
use ITHub\Api\Tests\Support\DatabaseTestCase;

/**
 * Preferencias de facturación y de avisos en tres niveles
 * (cuota → servicio → global): resolución, cron de facturación automática,
 * recordatorios a clientes y override por cuota.
 */
final class PreferenciasFacturacionTest extends DatabaseTestCase
{
    private FacturacionAutomaticaService $cron;
    private ServicioCuotaService $cuotas;
    private User $admin;
    private int $clienteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cron = $this->container->get(FacturacionAutomaticaService::class);
        $this->cuotas = $this->container->get(ServicioCuotaService::class);
        $this->admin = User::find($this->crearUsuario());
        $this->clienteId = $this->crearCliente([
            'plazo_pago_default' => 30,
            'mail_gestion_cobranza' => 'cobranzas@cliente.test; pagos@cliente.test',
        ]);
    }

    private function config(string $clave, string $valor): void
    {
        Capsule::table('config_app')->updateOrInsert(
            ['clave' => $clave],
            ['valor' => $valor, 'tipo' => 'bool', 'updated_at' => $this->now()],
        );
    }

    private function servicio(array $override = []): int
    {
        return $this->crearServicio($this->clienteId, $this->admin->id, array_merge(['fecha_inicio' => $this->fecha(-40)], $override));
    }

    // ------------------------------------------------------------
    // Resolución
    // ------------------------------------------------------------

    public function testSinConfiguracionLosDefaultsSonFacturacionAutomaticaYSinRecordatorios(): void
    {
        self::assertSame(
            ['facturacion_automatica' => true, 'recordatorios_clientes' => false],
            PreferenciasFacturacion::globales(),
        );
    }

    public function testLaCuotaLeGanaAlServicioYElServicioAlGlobal(): void
    {
        $this->config('facturacion_automatica', '1');
        $sid = $this->servicio(['facturacion_automatica' => 0, 'recordatorios_clientes' => 1]);
        $hereda = ServicioCuota::with('servicio.componentes')->find($this->crearCuota($sid, 1, $this->fecha(5)));
        $propia = ServicioCuota::with('servicio.componentes')->find($this->crearCuota($sid, 2, $this->fecha(35), ['facturacion_automatica' => 1, 'recordatorios_clientes' => 0]));

        self::assertSame(['valor' => false, 'origen' => 'servicio'], PreferenciasFacturacion::facturacionAutomatica($hereda, $hereda->servicio));
        self::assertSame(['valor' => true, 'origen' => 'cuota'], PreferenciasFacturacion::facturacionAutomatica($propia, $propia->servicio));
        self::assertSame(['valor' => true, 'origen' => 'servicio'], PreferenciasFacturacion::recordatoriosClientes($hereda, $hereda->servicio));
        self::assertSame(['valor' => false, 'origen' => 'cuota'], PreferenciasFacturacion::recordatoriosClientes($propia, $propia->servicio));

        $sinOverride = Servicio::with('componentes')->find($this->servicio());
        self::assertSame(['valor' => true, 'origen' => 'global'], PreferenciasFacturacion::facturacionAutomatica(null, $sinOverride));
        self::assertSame(['valor' => false, 'origen' => 'global'], PreferenciasFacturacion::recordatoriosClientes(null, $sinOverride));
    }

    public function testConComponentesVariablesSiempreEsManual(): void
    {
        $sid = $this->servicio(['facturacion_automatica' => 1]);
        Capsule::table('servicio_componentes')->insert([
            ['servicio_id' => $sid, 'orden' => 1, 'nombre' => 'Abono', 'tipo' => 'fijo', 'importe' => 1000, 'activo' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()],
            ['servicio_id' => $sid, 'orden' => 2, 'nombre' => 'HHEE', 'tipo' => 'variable_importe', 'importe' => 0, 'activo' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()],
        ]);
        $cuota = ServicioCuota::with('servicio.componentes')->find($this->crearCuota($sid, 1, $this->fecha(0), ['facturacion_automatica' => 1]));

        self::assertSame(['valor' => false, 'origen' => 'componentes'], PreferenciasFacturacion::facturacionAutomatica($cuota, $cuota->servicio));
    }

    // ------------------------------------------------------------
    // Cron de facturación automática
    // ------------------------------------------------------------

    public function testElCronRespetaGlobalServicioYCuota(): void
    {
        $this->config('facturacion_automatica', '0'); // global manual

        $heredaGlobal = $this->crearCuota($this->servicio(), 1, $this->fecha(-1));
        $servicioAuto = $this->crearCuota($this->servicio(['facturacion_automatica' => 1]), 1, $this->fecha(-1));
        $sidAuto = $this->servicio(['facturacion_automatica' => 1]);
        $cuotaManual = $this->crearCuota($sidAuto, 1, $this->fecha(-1), ['facturacion_automatica' => 0]);
        $cuotaAuto = $this->crearCuota($this->servicio(), 1, $this->fecha(0), ['facturacion_automatica' => 1]);

        $resumen = $this->cron->procesar();

        self::assertSame(2, $resumen['facturas_creadas']);
        self::assertSame(2, $resumen['en_manual']);
        self::assertSame('pendiente', ServicioCuota::find($heredaGlobal)->estado);
        self::assertSame('facturada', ServicioCuota::find($servicioAuto)->estado);
        self::assertSame('pendiente', ServicioCuota::find($cuotaManual)->estado);
        self::assertSame('facturada', ServicioCuota::find($cuotaAuto)->estado);
    }

    // ------------------------------------------------------------
    // Override por cuota
    // ------------------------------------------------------------

    public function testPreferenciasDeUnaCuotaSeGuardanYSePuedenVolverAHeredar(): void
    {
        $sid = $this->servicio();
        $cid = $this->crearCuota($sid, 1, $this->fecha(10));

        $cuota = $this->cuotas->preferencias($sid, $cid, ['facturacion_automatica' => false, 'recordatorios_clientes' => 'true'], $this->admin, $this->makeRequest());
        self::assertFalse($cuota->facturacion_automatica);
        self::assertTrue($cuota->recordatorios_clientes);

        $cuota = $this->cuotas->preferencias($sid, $cid, ['facturacion_automatica' => null], $this->admin, $this->makeRequest());
        self::assertNull($cuota->facturacion_automatica);
        self::assertTrue($cuota->recordatorios_clientes, 'lo que no viene no se toca');
    }

    public function testPreferenciasRechazaValoresInvalidosYCuotasYaFacturadas(): void
    {
        $sid = $this->servicio();
        $pendiente = $this->crearCuota($sid, 1, $this->fecha(10));
        $facturada = $this->crearCuota($sid, 2, $this->fecha(-10), ['estado' => 'facturada']);

        foreach ([[$pendiente, ['facturacion_automatica' => 'quizas']], [$pendiente, []], [$facturada, ['facturacion_automatica' => true]]] as [$cid, $data]) {
            try {
                $this->cuotas->preferencias($sid, $cid, $data, $this->admin, $this->makeRequest());
                self::fail('Se esperaba ValidationException');
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }

        // Los recordatorios sí se pueden cambiar con la cuota ya facturada
        $cuota = $this->cuotas->preferencias($sid, $facturada, ['recordatorios_clientes' => false], $this->admin, $this->makeRequest());
        self::assertFalse($cuota->recordatorios_clientes);
    }

    public function testElServicioGuardaSusPreferenciasEnAltaYEdicion(): void
    {
        $servicios = $this->container->get(ServicioService::class);
        $servicio = $servicios->create([
            'tipo' => 'mantenimiento', 'cliente_id' => $this->clienteId, 'nombre' => 'Soporte', 'importe_base' => 1000,
            'fecha_inicio' => $this->fecha(1), 'modo_facturacion' => 'mes_calendario', 'dia_facturacion' => 1,
            'facturacion_automatica' => false,
        ], $this->admin, $this->makeRequest());
        self::assertFalse($servicio->facturacion_automatica);
        self::assertNull($servicio->recordatorios_clientes);

        $servicio = $servicios->update($servicio->id, ['facturacion_automatica' => null, 'recordatorios_clientes' => true], $this->admin, $this->makeRequest());
        self::assertNull($servicio->facturacion_automatica);
        self::assertTrue($servicio->recordatorios_clientes);
        self::assertSame(12, $servicio->cuotas->count(), 'cambiar preferencias no regenera el cronograma');
    }

    // ------------------------------------------------------------
    // Recordatorios a clientes
    // ------------------------------------------------------------

    /** Factura que vence hoy, ligada a una cuota del servicio. */
    private function facturaQueVenceHoy(int $servicioId, array $cuotaOverride = []): int
    {
        static $n = 0;
        $n++;
        $cuotaId = $this->crearCuota($servicioId, $n, $this->fecha(-30), array_merge(['estado' => 'facturada'], $cuotaOverride));
        $facturaId = (int) Capsule::table('facturas_venta')->insertGetId([
            'numero_factura' => "A-0001-0000{$n}", 'cliente_id' => $this->clienteId, 'tipo' => 'A', 'cuit' => '30-71140975-7',
            'moneda' => 'ARS', 'importe_sin_iva' => 1000, 'importe_con_iva' => 1210, 'importe_total_pesos' => 1210,
            'fecha_factura' => $this->fecha(-30), 'vencimiento' => $this->fecha(0), 'estado' => 'emitida', 'check_cobranza' => 0,
            'servicio_cuota_id' => $cuotaId, 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);
        Capsule::table('servicio_cuotas')->where('id', $cuotaId)->update(['factura_id' => $facturaId]);
        return $facturaId;
    }

    /** Facturas para las que el cron INTENTÓ avisar (queda registro, ok o error por SMTP sin configurar). */
    private function facturasNotificadas(): array
    {
        // Días explícitos: que el test no dependa de NOTIF_DIAS_* del entorno
        foreach (['notif_dias_previos' => '[0]', 'notif_dias_vencida' => '[]'] as $clave => $valor) {
            Capsule::table('config_app')->updateOrInsert(
                ['clave' => $clave],
                ['valor' => $valor, 'tipo' => 'json', 'updated_at' => $this->now()],
            );
        }
        $this->container->get(NotificacionService::class)->dispatch();
        return Capsule::table('notificaciones_enviadas')
            ->where('entidad', 'factura')
            ->pluck('entidad_id')
            ->map(fn ($id) => (int) $id)
            ->unique()->sort()->values()->all();
    }

    public function testConElGlobalApagadoNoSeLeEscribeANingunClienteSalvoOverride(): void
    {
        $sinOverride = $this->facturaQueVenceHoy($this->servicio());
        $servicioActivo = $this->facturaQueVenceHoy($this->servicio(['recordatorios_clientes' => 1]));
        $cuotaApagada = $this->facturaQueVenceHoy($this->servicio(['recordatorios_clientes' => 1]), ['recordatorios_clientes' => 0]);
        $cuotaActiva = $this->facturaQueVenceHoy($this->servicio(), ['recordatorios_clientes' => 1]);

        $notificadas = $this->facturasNotificadas();

        self::assertNotContains($sinOverride, $notificadas);
        self::assertNotContains($cuotaApagada, $notificadas);
        self::assertSame([$servicioActivo, $cuotaActiva], $notificadas);
    }

    public function testConElGlobalEncendidoSeAvisaSalvoQueElServicioOLaCuotaLoApaguen(): void
    {
        $this->config('recordatorios_clientes', '1');
        $sinOverride = $this->facturaQueVenceHoy($this->servicio());
        $servicioApagado = $this->facturaQueVenceHoy($this->servicio(['recordatorios_clientes' => 0]));

        $notificadas = $this->facturasNotificadas();

        self::assertSame([$sinOverride], $notificadas);
        self::assertNotContains($servicioApagado, $notificadas);
        self::assertSame(1, FacturaVenta::count() - 1);
    }
}
