<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Integration;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\ConflictException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\CobranzaPropuesta;
use ITHub\Api\Models\Extracto;
use ITHub\Api\Models\ExtractoLinea;
use ITHub\Api\Models\FacturaVenta;
use ITHub\Api\Models\User;
use ITHub\Api\Services\AuditoriaService;
use ITHub\Api\Services\CobranzaService;
use ITHub\Api\Services\ExtractoService;
use ITHub\Api\Services\GoogleDriveService;
use ITHub\Api\Tests\Support\DatabaseTestCase;

/**
 * Gestión de cobranza asistida: carga de extractos, propuestas (de Claude o
 * manuales) y confirmación por una persona, que es lo único que toca la factura.
 */
final class CobranzaServiceTest extends DatabaseTestCase
{
    private CobranzaService $cobranza;
    private ExtractoService $extractos;
    private User $admin;
    private int $clienteId;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/ithub-extractos-' . bin2hex(random_bytes(4));
        $this->cobranza = $this->container->get(CobranzaService::class);
        // Drive no está configurado en los tests: se guarda en un directorio temporal
        $this->extractos = new ExtractoService(
            $this->container->get(GoogleDriveService::class),
            $this->container->get(AuditoriaService::class),
            $this->dir,
            true,
            5 * 1024 * 1024,
        );
        $this->admin = User::find($this->crearUsuario());
        $this->clienteId = $this->crearCliente();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function factura(float $total, array $override = []): int
    {
        static $n = 0;
        $n++;
        return (int) Capsule::table('facturas_venta')->insertGetId(array_merge([
            'numero_factura' => sprintf('A-0004-%08d', $n),
            'cliente_id' => $this->clienteId,
            'tipo' => 'A',
            'cuit' => '30500000007',
            'moneda' => 'ARS',
            'importe_sin_iva' => round($total / 1.21, 2),
            'importe_con_iva' => $total,
            'importe_total_pesos' => $total,
            'fecha_factura' => $this->fecha(-40),
            'vencimiento' => $this->fecha(-10),
            'estado' => 'vencida',
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ], $override));
    }

    private static function pdf(string $marca = 'a'): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% {$marca}\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    /** @return array<int, array<string,mixed>> */
    private static function renglones(): array
    {
        $textos = [
            'SALDO ANTERIOR  1.000.000,00',
            '04/09  TRANSF RECIBIDA CLIENTE UNO SA  1.210.000,00  2.210.000,00',
            '05/09  COMISION  -10.000,00  2.200.000,00',
            '10/09  TRANSF RECIBIDA CLIENTE DOS SA  500.000,00  2.700.000,00',
        ];
        $out = [];
        foreach ($textos as $i => $t) {
            $out[] = ['pagina' => 1, 'texto' => $t, 'x0' => 0.05, 'y0' => 0.2 + $i * 0.02, 'x1' => 0.95, 'y1' => 0.215 + $i * 0.02];
        }
        return $out;
    }

    private function subirExtracto(string $marca = 'a'): Extracto
    {
        return $this->extractos->subir(
            ['banco' => 'Banco Test', 'cuenta' => 'CC 123', 'periodo_hasta' => '2026-09-30', 'paginas' => 1],
            self::pdf($marca),
            'extracto.pdf',
            self::renglones(),
            $this->admin,
            $this->makeRequest(),
        );
    }

    private function lineaCredito(Extracto $e, float $importe): ExtractoLinea
    {
        return ExtractoLinea::query()->where('extracto_id', $e->id)->where('importe', $importe)->firstOrFail();
    }

    // ------------------------------------------------------------
    // Extractos
    // ------------------------------------------------------------

    public function testAnalizarProponeDatosSinGuardarNada(): void
    {
        $lineas = array_merge(
            [['pagina' => 1, 'texto' => 'Banco Macro S.A.', 'x0' => 0.1, 'y0' => 0.01, 'x1' => 0.4, 'y1' => 0.02]],
            self::renglones(),
        );
        $sha = hash('sha256', self::pdf());

        $a = $this->extractos->analizar($lineas, 'resumen.pdf', $sha);

        self::assertSame('Banco Macro', $a['banco']);
        self::assertFalse($a['periodo_declarado']);
        self::assertSame('2026-09-04', $a['periodo_desde'], 'sin período declarado sale de los movimientos');
        self::assertSame(2, $a['creditos']);
        self::assertSame($a['movimientos'], $a['creditos'] + $a['debitos'] + $a['sin_tipo']);
        self::assertNull($a['duplicado']);
        self::assertSame(0, Extracto::query()->count());
        self::assertSame(0, ExtractoLinea::query()->count());

        // Con el archivo ya cargado, lo avisa
        $e = $this->subirExtracto();
        $a = $this->extractos->analizar($lineas, 'resumen.pdf', $sha);
        self::assertSame(['id' => $e->id, 'banco' => 'Banco Test'], $a['duplicado']);

        // Un hash con formato inválido se ignora; un PDF sin texto se rechaza
        self::assertNull($this->extractos->analizar($lineas, 'resumen.pdf', "x' OR 1=1")['duplicado']);
        $this->expectException(\ITHub\Api\Exceptions\ValidationException::class);
        $this->extractos->analizar([], 'vacio.pdf', null);
    }

    public function testSubirExtractoGuardaRenglonesInterpretados(): void
    {
        $e = $this->subirExtracto();

        self::assertSame('local', $e->almacen);
        self::assertSame('2026-09-04', $e->periodo_desde->format('Y-m-d'));
        self::assertSame(4, ExtractoLinea::query()->where('extracto_id', $e->id)->count());

        $credito = $this->lineaCredito($e, 1210000.00);
        self::assertTrue($credito->es_movimiento);
        self::assertSame('credito', $credito->tipo);
        self::assertSame('2026-09-04', $credito->fecha->format('Y-m-d'));
        self::assertEqualsWithDelta(0.05, $credito->x0, 0.0001);

        self::assertSame(self::pdf(), $this->extractos->contenido($e));

        $mov = $this->cobranza->movimientos(['extracto_id' => $e->id]);
        self::assertSame(2, $mov['total'], 'por defecto solo créditos');
        self::assertSame(1210000.0, $mov['items'][0]['disponible']);
    }

    public function testNoAceptaArchivosQueNoSonPdfNiDuplicados(): void
    {
        try {
            $this->extractos->subir(['banco' => 'X', 'paginas' => 1], '<html>hola</html>', 'x.pdf', self::renglones(), $this->admin, $this->makeRequest());
            self::fail('debía rechazar un archivo que no es PDF');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('archivo', $e->getDetails());
        }

        $this->subirExtracto();
        $this->expectException(ConflictException::class);
        $this->subirExtracto();
    }

    public function testUnPdfSinTextoSeRechaza(): void
    {
        $this->expectException(ValidationException::class);
        $this->extractos->subir(['banco' => 'X', 'paginas' => 1], self::pdf(), 'x.pdf', [], $this->admin, $this->makeRequest());
    }

    // ------------------------------------------------------------
    // Propuestas y confirmación
    // ------------------------------------------------------------

    public function testProponerNoTocaLaFacturaYConfirmarLaCobra(): void
    {
        $e = $this->subirExtracto();
        $fid = $this->factura(1210000.00);
        $linea = $this->lineaCredito($e, 1210000.00);

        $p = $this->cobranza->proponer([
            'factura_id' => $fid,
            'disposicion' => 'pago_verificado',
            'extracto_linea_id' => $linea->id,
            'criterio' => 'Transferencia del 04/09 por el total exacto de la factura.',
        ], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE, $this->makeRequest());

        self::assertSame('pendiente', $p->estado);
        self::assertSame('1210000.00', $p->importe_imputado);
        self::assertSame('Banco Test', $p->mov_banco);

        $f = FacturaVenta::find($fid);
        self::assertFalse($f->check_cobranza, 'proponer no modifica la factura');
        self::assertSame('0.00', $f->total_cobrado);

        $pend = $this->cobranza->pendientes();
        self::assertCount(1, $pend);
        self::assertSame(1210000.0, $pend[0]['saldo']);
        self::assertSame($linea->id, $pend[0]['propuestas'][0]['movimiento']['linea']['id']);

        $r = $this->cobranza->confirmar($p->id, [], $this->admin, $this->makeRequest());

        $f = FacturaVenta::find($fid);
        self::assertTrue($f->check_cobranza);
        self::assertSame('cobrada', $f->estado);
        self::assertSame('1210000.00', $f->total_cobrado);
        self::assertSame('2026-09-04', $f->fecha_pago->format('Y-m-d'));
        self::assertSame('Banco Test', $f->banco);
        self::assertSame($this->admin->id, $f->check_cobranza_user_id);
        self::assertSame('confirmada', $r['propuesta']['estado']);
        self::assertSame([], $this->cobranza->pendientes());

        self::assertSame(1, Capsule::table('auditoria')->where('entidad', 'factura')->where('accion', 'marcar_cobrada')->count());

        $this->expectException(ConflictException::class);
        $this->cobranza->confirmar($p->id, [], $this->admin, $this->makeRequest());
    }

    public function testPagoParcialDejaSaldoYUnSegundoPagoLaCierra(): void
    {
        $fid = $this->factura(1000000.00);

        $p1 = $this->cobranza->proponer([
            'factura_id' => $fid,
            'disposicion' => 'pago_verificado',
            'movimiento' => ['fecha' => '2026-09-10', 'importe' => 500000, 'texto' => 'TRANSF CLIENTE DOS', 'banco' => 'Galicia'],
            'criterio' => 'Pago a cuenta: la mitad del total.',
        ], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);
        self::assertNull($p1->extracto_linea_id, 'movimiento transcripto desde el chat');

        $r = $this->cobranza->confirmar($p1->id, [], $this->admin, $this->makeRequest());
        self::assertFalse($r['factura']['check_cobranza']);
        self::assertSame(500000.0, $r['factura']['saldo']);

        $p2 = $this->cobranza->proponer([
            'factura_id' => $fid,
            'disposicion' => 'pago_verificado',
            'movimiento' => ['fecha' => '2026-09-25', 'importe' => 500000, 'texto' => 'TRANSF CLIENTE DOS'],
        ], $this->admin, CobranzaPropuesta::ORIGEN_MANUAL);
        $r = $this->cobranza->confirmar($p2->id, [], $this->admin, $this->makeRequest());

        self::assertTrue($r['factura']['check_cobranza']);
        self::assertSame(1000000.0, $r['factura']['total_cobrado']);
        self::assertSame('2026-09-25', FacturaVenta::find($fid)->fecha_pago->format('Y-m-d'));
    }

    public function testPagoConRetenciones(): void
    {
        $fid = $this->factura(1000000.00);
        $p = $this->cobranza->proponer([
            'factura_id' => $fid,
            'disposicion' => 'pago_verificado',
            'movimiento' => ['fecha' => '2026-09-10', 'importe' => 950000, 'texto' => 'TRANSF'],
            'retenciones' => 50000,
            'criterio' => 'Entraron 950.000; la diferencia coincide con retenciones de IIBB y Ganancias.',
        ], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);

        // Quien revisa corrige las retenciones y decide que igual queda cobrada
        $r = $this->cobranza->confirmar($p->id, ['retenciones' => 45000, 'cierra' => true, 'nota_revision' => 'Retención real 45.000'], $this->admin, $this->makeRequest());

        $f = FacturaVenta::find($fid);
        self::assertSame('950000.00', $f->total_cobrado);
        self::assertSame('45000.00', $f->retenciones);
        self::assertTrue($f->check_cobranza);
        self::assertEquals([50000.0, 45000.0], $r['propuesta']['aplicado']['corregido']['retenciones']);
    }

    public function testUnPagoCubreVariasFacturas(): void
    {
        $e = $this->subirExtracto();
        $linea = $this->lineaCredito($e, 1210000.00);
        $a = $this->factura(1000000.00);
        $b = $this->factura(210000.00);

        $pa = $this->cobranza->proponer(['factura_id' => $a, 'disposicion' => 'pago_verificado', 'extracto_linea_id' => $linea->id, 'importe_imputado' => 1000000, 'criterio' => 'Una transferencia por las dos facturas.'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);
        $pb = $this->cobranza->proponer(['factura_id' => $b, 'disposicion' => 'pago_verificado', 'extracto_linea_id' => $linea->id, 'importe_imputado' => 210000, 'criterio' => 'Una transferencia por las dos facturas.'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);

        $mov = $this->cobranza->movimientos(['extracto_id' => $e->id, 'importe_min' => 1210000]);
        self::assertSame(1210000.0, $mov['items'][0]['imputado']['propuesto']);
        self::assertSame(0.0, $mov['items'][0]['disponible']);

        $this->cobranza->confirmar($pa->id, [], $this->admin, $this->makeRequest());
        $this->cobranza->confirmar($pb->id, [], $this->admin, $this->makeRequest());

        self::assertTrue(FacturaVenta::find($a)->check_cobranza);
        self::assertTrue(FacturaVenta::find($b)->check_cobranza);

        // No se puede imputar más que el movimiento
        $c = $this->factura(100.00);
        $this->expectException(ValidationException::class);
        $this->cobranza->proponer(['factura_id' => $c, 'disposicion' => 'pago_verificado', 'extracto_linea_id' => $linea->id, 'importe_imputado' => 2000000, 'criterio' => 'x'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);
    }

    public function testSigueImpagoNoTocaLaFacturaYCambiarLaDisposicionPideCriterio(): void
    {
        $fid = $this->factura(300000.00);
        $p = $this->cobranza->proponer([
            'factura_id' => $fid,
            'disposicion' => 'sigue_impago',
            'criterio' => 'No hay ningún crédito de este cliente en los extractos de septiembre.',
        ], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);

        // Cambiar a "pago verificado" sin explicar: no
        try {
            $this->cobranza->confirmar($p->id, [
                'disposicion' => 'pago_verificado',
                'movimiento' => ['fecha' => '2026-09-12', 'importe' => 300000, 'texto' => 'DEPOSITO'],
            ], $this->admin, $this->makeRequest());
            self::fail('debía pedir el criterio');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('nota_revision', $e->getDetails());
        }

        $r = $this->cobranza->confirmar($p->id, [], $this->admin, $this->makeRequest());
        self::assertSame('confirmada', $r['propuesta']['estado']);
        $f = FacturaVenta::find($fid);
        self::assertFalse($f->check_cobranza);
        self::assertSame('0.00', $f->total_cobrado);

        $pend = $this->cobranza->pendientes();
        self::assertSame('sigue_impago', $pend[0]['ultima_revision']['disposicion']);
        self::assertSame([], $pend[0]['propuestas']);
    }

    public function testCorregirADepositoVerificadoConCriterioNuevo(): void
    {
        $fid = $this->factura(300000.00);
        $p = $this->cobranza->proponer(['factura_id' => $fid, 'disposicion' => 'con_error', 'criterio' => 'El importe recibido no coincide con ninguna factura.'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);

        $r = $this->cobranza->confirmar($p->id, [
            'disposicion' => 'pago_verificado',
            'movimiento' => ['fecha' => '2026-09-12', 'importe' => 300000, 'texto' => 'DEPOSITO EN EFECTIVO'],
            'nota_revision' => 'Pagaron por depósito en efectivo, lo confirmó el cliente por mail.',
        ], $this->admin, $this->makeRequest());

        self::assertTrue($r['factura']['check_cobranza']);
        self::assertSame(['con_error', 'pago_verificado'], $r['propuesta']['aplicado']['corregido']['disposicion']);
    }

    public function testLaUltimaPropuestaDelMismoOrigenReemplazaLaAnterior(): void
    {
        $fid = $this->factura(300000.00);
        $mov = ['fecha' => '2026-09-12', 'importe' => 300000, 'texto' => 'TRANSF'];

        $p1 = $this->cobranza->proponer(['factura_id' => $fid, 'disposicion' => 'sigue_impago', 'criterio' => 'Sin movimientos.'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);
        $p2 = $this->cobranza->proponer(['factura_id' => $fid, 'disposicion' => 'pago_verificado', 'movimiento' => $mov, 'criterio' => 'Apareció la transferencia.'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);
        $p3 = $this->cobranza->proponer(['factura_id' => $fid, 'disposicion' => 'pago_verificado', 'movimiento' => $mov, 'criterio' => 'Mismo movimiento, mejor explicado.'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);
        $manual = $this->cobranza->proponer(['factura_id' => $fid, 'disposicion' => 'sigue_impago'], $this->admin, CobranzaPropuesta::ORIGEN_MANUAL);

        self::assertSame('reemplazada', $p1->fresh()->estado);
        self::assertSame('reemplazada', $p2->fresh()->estado);
        self::assertSame('pendiente', $p3->fresh()->estado);
        self::assertSame('pendiente', $manual->fresh()->estado, 'lo manual no lo pisa Claude ni al revés');
    }

    public function testReglasDeProponerYDescartar(): void
    {
        $cobrada = $this->factura(100.00, ['check_cobranza' => 1, 'estado' => 'cobrada']);
        try {
            $this->cobranza->proponer(['factura_id' => $cobrada, 'disposicion' => 'sigue_impago', 'criterio' => 'x'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);
            self::fail('una factura cobrada no admite propuestas');
        } catch (ConflictException) {
        }

        $fid = $this->factura(100.00);
        try {
            $this->cobranza->proponer(['factura_id' => $fid, 'disposicion' => 'pago_verificado'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);
            self::fail('Claude tiene que explicar el criterio y dar el movimiento');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('criterio', $e->getDetails());
            self::assertArrayHasKey('movimiento', $e->getDetails());
        }

        $otro = User::find($this->crearUsuario(['rol' => 'cobranzas']));
        $manual = $this->cobranza->proponer(['factura_id' => $fid, 'disposicion' => 'sigue_impago'], $otro, CobranzaPropuesta::ORIGEN_MANUAL);

        // Claude solo retira lo que propuso Claude
        try {
            $this->cobranza->descartar($manual->id, null, $this->admin, null, CobranzaPropuesta::ORIGEN_CLAUDE);
            self::fail('no debía poder retirar una propuesta ajena');
        } catch (ConflictException) {
        }

        $d = $this->cobranza->descartar($manual->id, 'Cargada por error', $this->admin, $this->makeRequest());
        self::assertSame('descartada', $d->estado);
        self::assertSame($this->admin->id, $d->revisado_por);
    }

    public function testNoSeBorraUnExtractoConPropuestasSinRevisar(): void
    {
        $e = $this->subirExtracto();
        $fid = $this->factura(500000.00);
        $linea = $this->lineaCredito($e, 500000.00);
        $p = $this->cobranza->proponer(['factura_id' => $fid, 'disposicion' => 'pago_verificado', 'extracto_linea_id' => $linea->id, 'criterio' => 'Coincide el importe.'], $this->admin, CobranzaPropuesta::ORIGEN_CLAUDE);

        try {
            $this->extractos->eliminar($e->id, $this->admin, $this->makeRequest());
            self::fail('debía frenar el borrado');
        } catch (ConflictException) {
        }

        $this->cobranza->confirmar($p->id, [], $this->admin, $this->makeRequest());
        $this->extractos->eliminar($e->id, $this->admin, $this->makeRequest());

        self::assertNull(Extracto::find($e->id));
        self::assertSame([], glob($this->dir . '/*.pdf') ?: []);
        // La propuesta confirmada conserva su copia del movimiento
        $det = $this->cobranza->detalleFactura($fid);
        self::assertSame(500000.0, $det['propuestas'][0]['movimiento']['importe']);
        self::assertNull($det['propuestas'][0]['movimiento']['linea']);
    }
}
