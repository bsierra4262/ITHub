<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Unit;

use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\ServicioComponente;
use ITHub\Api\Services\ComponentesFactura;
use PHPUnit\Framework\TestCase;

/**
 * Desglose de una factura a partir de los componentes de un servicio (parte pura,
 * sin base): fijos escalados a la cuota, variables por cantidad o importe libre,
 * renglones del detalle y validación de los valores cargados.
 */
final class ComponentesFacturaTest extends TestCase
{
    /** @param array<string,mixed> $attrs */
    private static function comp(int $id, string $tipo, float $importe, array $attrs = []): ServicioComponente
    {
        $c = new ServicioComponente();
        $c->forceFill(array_merge([
            'id' => $id,
            'servicio_id' => 1,
            'orden' => $id,
            'nombre' => "Componente {$id}",
            'tipo' => $tipo,
            'importe' => $importe,
            'unidad' => null,
            'detalle' => null,
            'activo' => true,
        ], $attrs));
        return $c;
    }

    /** @return ServicioComponente[] mesa de ayuda + guardias + HHEE libre */
    private static function strix(): array
    {
        return [
            self::comp(1, 'fijo', 12110787.50, ['nombre' => 'Mesa de Ayuda', 'detalle' => '1.-Mesa de Ayuda - Mes de {MES_ANTERIOR} {ANIO_MES_ANTERIOR} - Mes {POS_EN_CICLO} de {TOTAL_CICLO}']),
            self::comp(2, 'fijo', 1584023.31, ['nombre' => 'Guardias Pasivas', 'detalle' => '2.-Guardias Pasivas tarifa base - Mes de {MES_ANTERIOR} {ANIO_MES_ANTERIOR}']),
            self::comp(3, 'variable_importe', 0, ['nombre' => 'HHEE', 'detalle' => '3.-Guardias Pasivas HHEE']),
        ];
    }

    private const PH = [
        '{MES_ANTERIOR}' => 'Diciembre',
        '{ANIO_MES_ANTERIOR}' => '2026',
        '{POS_EN_CICLO}' => '2',
        '{TOTAL_CICLO}' => '4',
    ];

    public function testSoloFijosSumanElImporteDeLaCuota(): void
    {
        $r = ComponentesFactura::construir(self::strix(), 13694810.81, [], self::PH);

        self::assertCount(2, $r['lineas']);
        self::assertSame(12110787.50, $r['lineas'][0]['importe']);
        self::assertSame(1584023.31, $r['lineas'][1]['importe']);
        self::assertSame(13694810.81, $r['importe_sin_iva']);
    }

    public function testElImporteLibreSeSumaYAgregaSuRenglon(): void
    {
        $r = ComponentesFactura::construir(self::strix(), 13694810.81, [3 => ['importe' => '14863.84']], self::PH);

        self::assertCount(3, $r['lineas']);
        self::assertSame(14863.84, $r['lineas'][2]['importe']);
        self::assertNull($r['lineas'][2]['cantidad']);
        self::assertSame(13709674.65, $r['importe_sin_iva']);
        self::assertSame(
            "1.-Mesa de Ayuda - Mes de Diciembre 2026 - Mes 2 de 4\n2.-Guardias Pasivas tarifa base - Mes de Diciembre 2026\n3.-Guardias Pasivas HHEE",
            $r['detalle'],
        );
    }

    public function testVariableEnCeroOVacioNoGeneraRenglon(): void
    {
        foreach ([['importe' => 0], ['importe' => ''], ['importe' => null], []] as $input) {
            $r = ComponentesFactura::construir(self::strix(), 13694810.81, [3 => $input], self::PH);
            self::assertCount(2, $r['lineas']);
            self::assertStringNotContainsString('HHEE', (string) $r['detalle']);
        }
    }

    public function testVariablePorCantidadMultiplicaPorLaTarifa(): void
    {
        $comps = [
            self::comp(1, 'fijo', 1226016.00, ['detalle' => '1. Soporte 20 Hs. Servicio Mes {MES_ANTERIOR} {ANIO_MES_ANTERIOR}.']),
            self::comp(2, 'variable_cantidad', 61300.80, ['unidad' => 'hrs', 'detalle' => '2. Soporte on Site. {CANTIDAD} {UNIDAD} extra a $ {TARIFA}.']),
        ];

        $r = ComponentesFactura::construir($comps, 1226016.00, [2 => ['cantidad' => '27']], self::PH);

        self::assertSame(27.0, $r['lineas'][1]['cantidad']);
        self::assertSame(61300.80, $r['lineas'][1]['precio_unitario']);
        self::assertSame(1655121.60, $r['lineas'][1]['importe']);
        self::assertSame(2881137.60, $r['importe_sin_iva']);
        self::assertStringContainsString('2. Soporte on Site. 27 hrs extra a $ 61.300,80.', (string) $r['detalle']);
    }

    public function testLaCantidadAceptaDecimales(): void
    {
        $comps = [self::comp(1, 'fijo', 1000), self::comp(2, 'variable_cantidad', 50000, ['detalle' => '{CANTIDAD} hs'])];

        $r = ComponentesFactura::construir($comps, 1000, [2 => ['cantidad' => 66.5]]);

        self::assertSame(3325000.0, $r['lineas'][1]['importe']);
        self::assertSame('66,5 hs', $r['lineas'][1]['detalle']);
    }

    public function testCuotaProporcionalEscalaLosFijosYElUltimoAbsorbeElRedondeo(): void
    {
        $comps = [self::comp(1, 'fijo', 100.00), self::comp(2, 'fijo', 100.00), self::comp(3, 'fijo', 100.00)];

        $r = ComponentesFactura::construir($comps, 100.00, []);

        self::assertSame([33.33, 33.33, 33.34], array_column($r['lineas'], 'importe'));
        self::assertSame(100.00, $r['importe_sin_iva']);
    }

    public function testSinDetalleEnNingunComponenteDevuelveDetalleNull(): void
    {
        $r = ComponentesFactura::construir([self::comp(1, 'fijo', 500)], 500, []);

        self::assertNull($r['detalle']);
        self::assertNull($r['lineas'][0]['detalle']);
    }

    public function testComponenteSinDetalleUsaSuNombreSiOtroTieneTemplate(): void
    {
        $comps = [self::comp(1, 'fijo', 500, ['nombre' => 'Abono', 'detalle' => 'Abono {MES_ANTERIOR}']), self::comp(2, 'fijo', 100, ['nombre' => 'Licencias'])];

        $r = ComponentesFactura::construir($comps, 600, [], self::PH);

        self::assertSame("Abono Diciembre\nLicencias", $r['detalle']);
    }

    public function testLaNotaSeAgregaAlRenglonOReemplazaElPlaceholder(): void
    {
        $a = ComponentesFactura::construir(self::strix(), 100, [3 => ['importe' => 10, 'nota' => '(4 hs Juan)']], self::PH);
        self::assertSame('3.-Guardias Pasivas HHEE (4 hs Juan)', $a['lineas'][2]['detalle']);

        $comps = [self::comp(1, 'fijo', 100), self::comp(2, 'variable_importe', 0, ['detalle' => 'HHEE: {NOTA} | total {IMPORTE}'])];
        $b = ComponentesFactura::construir($comps, 100, [2 => ['importe' => 1500.5, 'nota' => '2 hs']]);
        self::assertSame('HHEE: 2 hs | total 1.500,50', $b['lineas'][1]['detalle']);
    }

    public function testLosInactivosSeIgnoran(): void
    {
        $comps = [self::comp(1, 'fijo', 800), self::comp(2, 'fijo', 200, ['activo' => false])];

        $r = ComponentesFactura::construir($comps, 800, []);

        self::assertCount(1, $r['lineas']);
        self::assertSame(800.0, $r['lineas'][0]['importe']);
    }

    public function testRechazaValoresInvalidosYComponentesAjenos(): void
    {
        $casos = [
            'componentes.3.importe' => [3 => ['importe' => -5]],
            'componentes.99' => [99 => ['importe' => 10]],
        ];
        foreach ($casos as $clave => $inputs) {
            try {
                ComponentesFactura::construir(self::strix(), 100, $inputs);
                self::fail("Se esperaba ValidationException para {$clave}");
            } catch (ValidationException $e) {
                self::assertArrayHasKey($clave, $e->getDetails());
            }
        }

        $comps = [self::comp(1, 'fijo', 100), self::comp(2, 'variable_cantidad', 10)];
        $this->expectException(ValidationException::class);
        ComponentesFactura::construir($comps, 100, [2 => ['cantidad' => 'muchas']]);
    }

    public function testSinPermisoNoSePuedeCargarImporteLibre(): void
    {
        try {
            ComponentesFactura::construir(self::strix(), 100, [3 => ['importe' => 10]], [], permitirImporteLibre: false);
            self::fail('Se esperaba ValidationException');
        } catch (ValidationException $e) {
            self::assertSame('Tu rol no puede cargar importes libres', $e->getDetails()['componentes.3.importe']);
        }

        // En cero no hay nada que rechazar
        $r = ComponentesFactura::construir(self::strix(), 100, [3 => ['importe' => 0]], [], permitirImporteLibre: false);
        self::assertCount(2, $r['lineas']);
    }

    public function testNormalizarInputsDescartaBasura(): void
    {
        $out = ComponentesFactura::normalizarInputs([
            ['id' => '5', 'cantidad' => '3'],
            ['id' => 6, 'importe' => 100, 'nota' => '  algo  '],
            ['cantidad' => 9],
            'texto',
        ]);

        self::assertSame([5, 6], array_keys($out));
        self::assertSame('3', $out[5]['cantidad']);
        self::assertSame('algo', $out[6]['nota']);
        self::assertSame([], ComponentesFactura::normalizarInputs('x'));
    }

    public function testTieneVariablesYSumaFijos(): void
    {
        self::assertTrue(ComponentesFactura::tieneVariables(self::strix()));
        self::assertFalse(ComponentesFactura::tieneVariables([self::comp(1, 'fijo', 10), self::comp(2, 'variable_importe', 0, ['activo' => false])]));
        self::assertSame(13694810.81, ComponentesFactura::sumaFijos(self::strix()));
    }

    public function testRenderTemplateResuelveInputsConSuDefault(): void
    {
        self::assertSame(
            'Mes Diciembre - 0 hs - []',
            ComponentesFactura::renderTemplate('Mes {MES_ANTERIOR} - {INPUT:horas:0} hs - [{INPUT:x}]', self::PH),
        );
    }
}
