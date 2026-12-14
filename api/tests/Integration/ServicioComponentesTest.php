<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Integration;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\FacturaComponente;
use ITHub\Api\Models\FacturaVenta;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioAjuste;
use ITHub\Api\Models\ServicioComponente;
use ITHub\Api\Models\ServicioCuota;
use ITHub\Api\Models\User;
use ITHub\Api\Services\FacturacionAutomaticaService;
use ITHub\Api\Services\ServicioAjusteService;
use ITHub\Api\Services\ServicioCuotaService;
use ITHub\Api\Services\ServicioService;
use ITHub\Api\Tests\Support\DatabaseTestCase;

/**
 * Servicios desglosados en componentes (fijos + variables) contra la base:
 * alta y edición, ajustes por componente, facturación manual de una cuota
 * (con IVA y carga de variables) y facturación automática.
 */
final class ServicioComponentesTest extends DatabaseTestCase
{
    private ServicioService $servicios;
    private ServicioAjusteService $ajustes;
    private ServicioCuotaService $cuotas;
    private FacturacionAutomaticaService $cron;
    private User $admin;
    private int $clienteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->servicios = $this->container->get(ServicioService::class);
        $this->ajustes = $this->container->get(ServicioAjusteService::class);
        $this->cuotas = $this->container->get(ServicioCuotaService::class);
        $this->cron = $this->container->get(FacturacionAutomaticaService::class);
        $this->admin = User::find($this->crearUsuario());
        $this->clienteId = $this->crearCliente(['plazo_pago_default' => 30]);
    }

    /** @param array<string,mixed> $override */
    private function comp(int $servicioId, string $tipo, float $importe, array $override = []): int
    {
        static $orden = 0;
        return (int) Capsule::table('servicio_componentes')->insertGetId(array_merge([
            'servicio_id' => $servicioId,
            'orden' => ++$orden,
            'nombre' => ucfirst($tipo) . ' ' . $orden,
            'tipo' => $tipo,
            'importe' => $importe,
            'activo' => 1,
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ], $override));
    }

    /**
     * Servicio tipo STRIX: dos fijos (800 + 200) y un variable de importe libre.
     * @return array{servicio:int, mesa:int, guardias:int, hhee:int}
     */
    private function servicioTipoStrix(array $override = []): array
    {
        $id = $this->crearServicio($this->clienteId, $this->admin->id, array_merge([
            'importe_base' => 1000.00,
            'fecha_inicio' => $this->fecha(-40),
            'frecuencia_ajuste_meses' => 4,
        ], $override));
        return [
            'servicio' => $id,
            'mesa' => $this->comp($id, 'fijo', 800, ['nombre' => 'Mesa de Ayuda', 'detalle' => '1.-Mesa de Ayuda {MES_ANTERIOR}']),
            'guardias' => $this->comp($id, 'fijo', 200, ['nombre' => 'Guardias', 'detalle' => '2.-Guardias {MES_ANTERIOR}']),
            'hhee' => $this->comp($id, 'variable_importe', 0, ['nombre' => 'HHEE', 'detalle' => '3.-HHEE']),
        ];
    }

    /** @return array<string,string> */
    private function detalles(callable $fn): array
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return $e->getDetails();
        }
        self::fail('Se esperaba ValidationException');
    }

    // ------------------------------------------------------------
    // Alta y edición
    // ------------------------------------------------------------

    public function testAltaConComponentesCalculaElImporteBaseYLasCuotas(): void
    {
        $servicio = $this->servicios->create([
            'tipo' => 'mantenimiento',
            'cliente_id' => $this->clienteId,
            'nombre' => 'Mesa de ayuda',
            'importe_base' => 1, // se ignora: manda la suma de los fijos
            'fecha_inicio' => $this->fecha(1),
            'modo_facturacion' => 'mes_calendario',
            'dia_facturacion' => 1,
            'componentes' => [
                ['nombre' => 'Mesa de Ayuda', 'tipo' => 'fijo', 'importe' => 800],
                ['nombre' => 'Guardias', 'tipo' => 'fijo', 'importe' => 200.50],
                ['nombre' => 'Horas extra', 'tipo' => 'variable_cantidad', 'importe' => 50, 'unidad' => 'hora'],
                ['nombre' => 'HHEE', 'tipo' => 'variable_importe', 'importe' => 999],
            ],
        ], $this->admin, $this->makeRequest());

        self::assertSame('1000.50', (string) $servicio->importe_base);
        self::assertCount(4, $servicio->componentes);
        self::assertSame([1, 2, 3, 4], $servicio->componentes->pluck('orden')->all());
        self::assertSame('0.00', (string) $servicio->componentes[3]->importe, 'variable_importe no guarda importe');
        self::assertSame('hora', $servicio->componentes[2]->unidad);
        self::assertSame('1000.50', (string) $servicio->cuotas->first()->importe);
    }

    public function testAltaRechazaComponentesSinFijoOEnProyectos(): void
    {
        $base = [
            'tipo' => 'mantenimiento',
            'cliente_id' => $this->clienteId,
            'nombre' => 'X',
            'fecha_inicio' => $this->fecha(1),
            'modo_facturacion' => 'mes_calendario',
            'dia_facturacion' => 1,
        ];

        $d = $this->detalles(fn () => $this->servicios->create($base + [
            'componentes' => [['nombre' => 'HHEE', 'tipo' => 'variable_importe']],
        ], $this->admin, $this->makeRequest()));
        self::assertArrayHasKey('componentes', $d);

        $d = $this->detalles(fn () => $this->servicios->create($base + [
            'componentes' => [['nombre' => '', 'tipo' => 'fijo', 'importe' => 0]],
        ], $this->admin, $this->makeRequest()));
        self::assertArrayHasKey('componentes.0.nombre', $d);
        self::assertArrayHasKey('componentes.0.importe', $d);
    }

    public function testEditarPermiteRenombrarYAgregarVariablesAunConCuotasFacturadas(): void
    {
        $s = $this->servicioTipoStrix();
        $this->crearCuota($s['servicio'], 1, $this->fecha(-10), ['estado' => 'facturada']);

        $servicio = $this->servicios->update($s['servicio'], ['componentes' => [
            ['id' => $s['mesa'], 'nombre' => 'Mesa de Ayuda On-Site', 'tipo' => 'fijo', 'importe' => 800, 'detalle' => 'nuevo texto'],
            ['id' => $s['guardias'], 'nombre' => 'Guardias', 'tipo' => 'fijo', 'importe' => 200],
            ['nombre' => 'Horas extra', 'tipo' => 'variable_cantidad', 'importe' => 75, 'unidad' => 'hs'],
        ]], $this->admin, $this->makeRequest());

        $activos = $servicio->componentes->where('activo', true)->values();
        self::assertSame(['Mesa de Ayuda On-Site', 'Guardias', 'Horas extra'], $activos->pluck('nombre')->all());
        self::assertSame('nuevo texto', $activos[0]->detalle);
        self::assertFalse(ServicioComponente::find($s['hhee'])->activo, 'el que no vino queda inactivo, no borrado');
        self::assertSame('1000.00', (string) $servicio->importe_base);
    }

    public function testEditarNoDejaCambiarLaSumaDeFijosSiHayCuotasFacturadas(): void
    {
        $s = $this->servicioTipoStrix();
        $this->crearCuota($s['servicio'], 1, $this->fecha(-10), ['estado' => 'facturada']);

        $d = $this->detalles(fn () => $this->servicios->update($s['servicio'], ['componentes' => [
            ['id' => $s['mesa'], 'nombre' => 'Mesa', 'tipo' => 'fijo', 'importe' => 900],
            ['id' => $s['guardias'], 'nombre' => 'Guardias', 'tipo' => 'fijo', 'importe' => 200],
        ]], $this->admin, $this->makeRequest()));

        self::assertArrayHasKey('cronograma', $d);
        self::assertSame('800.00', (string) ServicioComponente::find($s['mesa'])->importe);
    }

    public function testEditarRechazaUnComponenteDeOtroServicio(): void
    {
        $a = $this->servicioTipoStrix();
        $b = $this->servicioTipoStrix();

        $d = $this->detalles(fn () => $this->servicios->update($a['servicio'], ['componentes' => [
            ['id' => $b['mesa'], 'nombre' => 'Ajeno', 'tipo' => 'fijo', 'importe' => 1000],
        ]], $this->admin, $this->makeRequest()));

        self::assertArrayHasKey('componentes.' . $b['mesa'], $d);
    }

    // ------------------------------------------------------------
    // Ajustes
    // ------------------------------------------------------------

    public function testAjustePorPorcentajeMueveTodosLosComponentesConPrecio(): void
    {
        $s = $this->servicioTipoStrix();
        $tarifa = $this->comp($s['servicio'], 'variable_cantidad', 50, ['nombre' => 'Horas extra']);
        $facturada = $this->crearCuota($s['servicio'], 1, $this->fecha(-5), ['estado' => 'facturada']);
        $pendiente = $this->crearCuota($s['servicio'], 2, $this->fecha(20));

        $ajuste = $this->ajustes->create($s['servicio'], [
            'tipo' => 'espontaneo', 'modo' => 'porcentaje', 'valor' => 10, 'fecha_aplicacion' => $this->fecha(0),
        ], $this->admin, $this->makeRequest());

        self::assertTrue($ajuste->aplicado);
        self::assertSame('1100.00', (string) $ajuste->importe_nuevo);
        self::assertSame('10.0000', (string) $ajuste->porcentaje_variacion);
        self::assertCount(4, $ajuste->componentes);
        self::assertSame('880.00', (string) ServicioComponente::find($s['mesa'])->importe);
        self::assertSame('220.00', (string) ServicioComponente::find($s['guardias'])->importe);
        self::assertSame('55.00', (string) ServicioComponente::find($tarifa)->importe);
        self::assertSame('1100.00', (string) Servicio::find($s['servicio'])->importe_base);
        self::assertSame('1100.00', (string) ServicioCuota::find($pendiente)->importe);
        self::assertSame('1000.00', (string) ServicioCuota::find($facturada)->importe, 'las facturadas no se tocan');
    }

    public function testAjusteConCorreccionManualAltaYBajaDeComponentes(): void
    {
        $s = $this->servicioTipoStrix();
        $pendiente = $this->crearCuota($s['servicio'], 1, $this->fecha(20));

        $ajuste = $this->ajustes->create($s['servicio'], [
            'tipo' => 'espontaneo', 'modo' => 'porcentaje', 'valor' => 10, 'fecha_aplicacion' => $this->fecha(0),
            'componentes' => [
                ['id' => $s['mesa'], 'importe_nuevo' => 900],          // corregido a mano (el 10% daría 880)
                ['id' => $s['guardias'], 'eliminar' => true],
                ['nombre' => 'Monitoreo', 'tipo' => 'fijo', 'importe_nuevo' => 150, 'detalle' => '3.-Monitoreo'],
            ],
        ], $this->admin, $this->makeRequest());

        self::assertSame('1050.00', (string) $ajuste->importe_nuevo);
        self::assertSame('5.0000', (string) $ajuste->porcentaje_variacion);
        self::assertSame('900.00', (string) ServicioComponente::find($s['mesa'])->importe);
        self::assertFalse(ServicioComponente::find($s['guardias'])->activo);
        $nuevo = ServicioComponente::where('servicio_id', $s['servicio'])->where('nombre', 'Monitoreo')->first();
        self::assertNotNull($nuevo);
        self::assertSame('150.00', (string) $nuevo->importe);
        self::assertSame('1050.00', (string) Servicio::find($s['servicio'])->importe_base);
        self::assertSame('1050.00', (string) ServicioCuota::find($pendiente)->importe);
    }

    public function testAjustePorMontoRepartePropocionalYDaExactoElTotal(): void
    {
        $id = $this->crearServicio($this->clienteId, $this->admin->id, ['importe_base' => 300, 'fecha_inicio' => $this->fecha(-40)]);
        $a = $this->comp($id, 'fijo', 100);
        $b = $this->comp($id, 'fijo', 100);
        $c = $this->comp($id, 'fijo', 100);
        $this->crearCuota($id, 1, $this->fecha(20));

        $ajuste = $this->ajustes->create($id, [
            'tipo' => 'espontaneo', 'modo' => 'monto', 'valor' => 400, 'fecha_aplicacion' => $this->fecha(0),
        ], $this->admin, $this->makeRequest());

        self::assertSame('400.00', (string) $ajuste->importe_nuevo);
        self::assertSame(['133.33', '133.33', '133.34'], [
            (string) ServicioComponente::find($a)->importe,
            (string) ServicioComponente::find($b)->importe,
            (string) ServicioComponente::find($c)->importe,
        ]);
    }

    public function testAjusteProgramadoQuedaPendienteYSeAplicaDespues(): void
    {
        $s = $this->servicioTipoStrix();
        $this->crearCuota($s['servicio'], 1, $this->fecha(20));

        $ajuste = $this->ajustes->create($s['servicio'], [
            'tipo' => 'programado', 'modo' => 'porcentaje', 'valor' => 50, 'fecha_aplicacion' => $this->fecha(15),
        ], $this->admin, $this->makeRequest());

        self::assertFalse($ajuste->aplicado);
        self::assertSame('800.00', (string) ServicioComponente::find($s['mesa'])->importe);

        $this->ajustes->aplicar($s['servicio'], $ajuste->id, $this->admin, $this->makeRequest());

        self::assertSame('1200.00', (string) ServicioComponente::find($s['mesa'])->importe);
        self::assertSame('1500.00', (string) Servicio::find($s['servicio'])->importe_base);
    }

    public function testAjusteViejoSinDetallePorComponenteEscalaAlAplicar(): void
    {
        // Ajuste importado (o anterior al desglose): no trae componentes.
        $s = $this->servicioTipoStrix();
        $cuota = $this->crearCuota($s['servicio'], 1, $this->fecha(20));
        $ajusteId = (int) Capsule::table('servicio_ajustes')->insertGetId([
            'servicio_id' => $s['servicio'], 'tipo' => 'programado', 'fecha_aplicacion' => $this->fecha(15),
            'cuota_desde_id' => $cuota, 'importe_anterior' => 1000, 'importe_nuevo' => 1250,
            'porcentaje_variacion' => 25, 'aplicado' => 0, 'created_by' => $this->admin->id,
            'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);

        $this->ajustes->aplicar($s['servicio'], $ajusteId, $this->admin, $this->makeRequest());

        self::assertSame('1000.00', (string) ServicioComponente::find($s['mesa'])->importe);
        self::assertSame('250.00', (string) ServicioComponente::find($s['guardias'])->importe);
        self::assertSame('1250.00', (string) ServicioCuota::find($cuota)->importe);
    }

    public function testAjusteConComponentesEnServicioSinDesgloseSeRechaza(): void
    {
        $id = $this->crearServicio($this->clienteId, $this->admin->id, ['fecha_inicio' => $this->fecha(-40)]);
        $this->crearCuota($id, 1, $this->fecha(20));

        $d = $this->detalles(fn () => $this->ajustes->create($id, [
            'tipo' => 'espontaneo', 'fecha_aplicacion' => $this->fecha(0),
            'componentes' => [['nombre' => 'Nuevo', 'tipo' => 'fijo', 'importe_nuevo' => 10]],
        ], $this->admin, $this->makeRequest()));

        self::assertArrayHasKey('componentes', $d);
    }

    // ------------------------------------------------------------
    // Facturar una cuota a mano
    // ------------------------------------------------------------

    public function testFacturarCuotaSumaElVariableAplicaIvaYGuardaElDesglose(): void
    {
        $s = $this->servicioTipoStrix();
        $cuota = $this->crearCuota($s['servicio'], 1, $this->fecha(0));

        $factura = $this->cuotas->facturar($s['servicio'], $cuota, [
            'numero_factura' => 'A-0004-00000500',
            'tipo' => 'A',
            'componentes' => [['id' => $s['hhee'], 'importe' => 150.50, 'nota' => '(3 hs)']],
            // intento de pisar importes: con componentes se ignora
            'importe_sin_iva' => 1, 'importe_con_iva' => 1,
        ], $this->admin, $this->makeRequest());

        self::assertSame('1150.50', (string) $factura->importe_sin_iva);
        self::assertSame('1392.11', (string) $factura->importe_con_iva); // 1150.50 * 1.21 = 1392.105
        self::assertSame('1392.11', (string) $factura->importe_total_pesos);

        $lineas = FacturaComponente::where('factura_id', $factura->id)->orderBy('orden')->get();
        self::assertSame(['Mesa de Ayuda', 'Guardias', 'HHEE'], $lineas->pluck('nombre')->all());
        self::assertSame(['800.00', '200.00', '150.50'], $lineas->map(fn ($l) => (string) $l->importe)->all());
        self::assertSame($s['hhee'], $lineas[2]->servicio_componente_id);
        self::assertSame('3.-HHEE (3 hs)', $lineas[2]->detalle);
        self::assertStringContainsString("\n3.-HHEE (3 hs)", (string) $factura->detalle_factura);
        self::assertSame('facturada', ServicioCuota::find($cuota)->estado);
    }

    public function testFacturarCuotaPorCantidadYEnDolares(): void
    {
        $id = $this->crearServicio($this->clienteId, $this->admin->id, ['importe_base' => 100, 'moneda' => 'USD', 'fecha_inicio' => $this->fecha(-40)]);
        $this->comp($id, 'fijo', 100);
        $horas = $this->comp($id, 'variable_cantidad', 10, ['unidad' => 'hora']);
        $cuota = $this->crearCuota($id, 1, $this->fecha(0), ['importe' => 100]);

        $factura = $this->cuotas->facturar($id, $cuota, [
            'numero_factura' => 'A-0004-00000501', 'tipo' => 'A', 'tdc' => 1500,
            'componentes' => [['id' => $horas, 'cantidad' => 2.5]],
        ], $this->admin, $this->makeRequest());

        self::assertSame('125.00', (string) $factura->importe_sin_iva);
        self::assertSame('151.25', (string) $factura->importe_con_iva);
        self::assertSame('226875.00', (string) $factura->importe_total_pesos);
        $linea = FacturaComponente::where('factura_id', $factura->id)->where('tipo', 'variable_cantidad')->first();
        self::assertSame(['2.50', '10.00', '25.00'], [(string) $linea->cantidad, (string) $linea->precio_unitario, (string) $linea->importe]);
    }

    public function testFacturarCuotaSinComponentesAplicaElIvaDelServicio(): void
    {
        $id = $this->crearServicio($this->clienteId, $this->admin->id, ['fecha_inicio' => $this->fecha(-40)]);
        $cuota = $this->crearCuota($id, 1, $this->fecha(0), ['importe' => 1000]);

        $factura = $this->cuotas->facturar($id, $cuota, [
            'numero_factura' => 'A-0004-00000502', 'tipo' => 'A',
        ], $this->admin, $this->makeRequest());

        self::assertSame('1000.00', (string) $factura->importe_sin_iva);
        self::assertSame('1210.00', (string) $factura->importe_con_iva);
        self::assertSame('1210.00', (string) $factura->importe_total_pesos);
        self::assertSame(0, FacturaComponente::where('factura_id', $factura->id)->count());
    }

    public function testVentasNoPuedeCargarImporteLibreNiPisarImportes(): void
    {
        $ventas = User::find($this->crearUsuario(['rol' => 'ventas']));
        $s = $this->servicioTipoStrix();
        $cuota = $this->crearCuota($s['servicio'], 1, $this->fecha(0));

        $d = $this->detalles(fn () => $this->cuotas->facturar($s['servicio'], $cuota, [
            'numero_factura' => 'A-0004-00000503', 'tipo' => 'A',
            'componentes' => [['id' => $s['hhee'], 'importe' => 500]],
        ], $ventas, $this->makeRequest()));
        self::assertArrayHasKey('componentes.' . $s['hhee'] . '.importe', $d);
        self::assertSame('pendiente', ServicioCuota::find($cuota)->estado);

        $factura = $this->cuotas->facturar($s['servicio'], $cuota, [
            'numero_factura' => 'A-0004-00000503', 'tipo' => 'A', 'importe_sin_iva' => 5, 'importe_con_iva' => 5,
        ], $ventas, $this->makeRequest());
        self::assertSame('1000.00', (string) $factura->importe_sin_iva);
        self::assertSame('1210.00', (string) $factura->importe_con_iva);
    }

    // ------------------------------------------------------------
    // Facturación automática
    // ------------------------------------------------------------

    public function testElCronNoFacturaSolosLosServiciosConVariables(): void
    {
        $s = $this->servicioTipoStrix();
        $cuota = $this->crearCuota($s['servicio'], 1, $this->fecha(-1));

        $resumen = $this->cron->procesar();

        self::assertSame(0, $resumen['facturas_creadas']);
        self::assertSame(1, $resumen['esperan_carga']);
        self::assertSame('pendiente', ServicioCuota::find($cuota)->estado);
        self::assertSame(0, FacturaVenta::count());
    }

    public function testElCronFacturaLosServiciosDeSoloFijosConSuDesglose(): void
    {
        $s = $this->servicioTipoStrix();
        Capsule::table('servicio_componentes')->where('id', $s['hhee'])->update(['activo' => 0]);
        $cuota = $this->crearCuota($s['servicio'], 1, $this->fecha(0));

        $resumen = $this->cron->procesar();

        self::assertSame(1, $resumen['facturas_creadas']);
        self::assertSame(0, $resumen['esperan_carga']);
        $factura = FacturaVenta::where('servicio_cuota_id', $cuota)->first();
        self::assertSame('1210.00', (string) $factura->importe_con_iva);
        self::assertSame(2, FacturaComponente::where('factura_id', $factura->id)->count());
        self::assertStringStartsWith('1.-Mesa de Ayuda ', (string) $factura->detalle_factura);
        self::assertStringContainsString("\n2.-Guardias ", (string) $factura->detalle_factura);
    }
}
