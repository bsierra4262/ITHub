<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Unit;

use ITHub\Api\Services\ExtractoDetector;
use PHPUnit\Framework\TestCase;

/**
 * Reconocimiento de banco, cuenta y período de un extracto. Los textos imitan
 * los formatos de distintos bancos (datos inventados).
 */
final class ExtractoDetectorTest extends TestCase
{
    /**
     * @param array<int, string|array{0:int,1:string}> $textos texto (página 1) o [página, texto]
     * @return array{banco: ?string, cuenta: ?string, periodo_desde: ?string, periodo_hasta: ?string}
     */
    private function detectar(array $textos, string $archivo = 'extracto.pdf'): array
    {
        $lineas = array_map(
            static fn (string|array $t): array => is_array($t)
                ? ['pagina' => $t[0], 'texto' => $t[1]]
                : ['pagina' => 1, 'texto' => $t],
            $textos,
        );
        return ExtractoDetector::detectar($lineas, $archivo);
    }

    public function testBancoNombradoReciénEnLaUltimaPagina(): void
    {
        // La primera hoja solo trae el logo (imagen): el nombre aparece en el texto legal
        $r = $this->detectar([
            'EMPRESA SA CUIL/CUIT/CDI 30-50000000-7',
            'DT 1009 CUENTA NÚMERO 1234567/2',
            'CAPITAL FEDERAL TIPO DE CUENTA CTA. CORRIENTE PESOS 32',
            'FECHA CONCEPTO DÉBITO CRÉDITO SALDO',
            '08-SET-2026 TRANSFERENCIA 203.743,40 1203.511,39 BANCO GALICIA',
            [3, 'Accedé a Home Banking para operar con Banco Ciudad'],
            [3, 'www.bancociudad.com.ar'],
        ]);

        self::assertSame('Banco Ciudad', $r['banco']);
        self::assertSame('Cta. Cte. pesos ...5672', $r['cuenta']);
        self::assertNull($r['periodo_desde'], 'sin período declarado: lo deduce el llamador de las fechas');
    }

    public function testLosMovimientosNoDefinenElBanco(): void
    {
        // Muchas transferencias desde otro banco no tienen que ganarle al propio
        $r = $this->detectar([
            'Extracto de Cuenta Informativo',
            '123456/1234567/3 CUENTA CORRIENTE EN PESOS',
            '01/09/2026 CR.TRAN. SANTANDER CLIENTE SA 100000.00 01-09 129413.73',
            '02/09/2026 CR.TRAN. SANTANDER OTRO SRL 50000.00 02-09 179413.73',
            '03/09/2026 CR.TRAN. SANTANDER OTRO SRL 50000.00 03-09 229413.73',
            [2, 'Más información en www.bancoprovincia.com.ar'],
        ]);

        self::assertSame('Banco Provincia', $r['banco']);
        self::assertSame('Cta. Cte. pesos ...5673', $r['cuenta']);
    }

    public function testPeriodoDeclaradoConMesEnLetras(): void
    {
        $r = $this->detectar([
            'RESUMEN DE CUENTA EN PESOS',
            'CVU: 0000003100012345678901 CUIT/ CUIL: 30500000007',
            'Periodo: Del 1 al 30 de septiembre de 2026',
            '02-09-2026 Pago con QR COMERCIO SA 123456789012 $ -18.108,00 $ 254.098,26',
            [5, 'Mercado Libre S.R.L. CUIT 30-00000000-4. Consultas en www.mercadopago.com.ar'],
        ]);

        self::assertSame('Mercado Pago', $r['banco']);
        self::assertSame('Cuenta en pesos, CVU ...8901', $r['cuenta']);
        self::assertSame('2026-09-01', $r['periodo_desde']);
        self::assertSame('2026-09-30', $r['periodo_hasta']);
    }

    public function testPeriodoDeclaradoConFechas(): void
    {
        $r = $this->detectar(['Banco Macro S.A.', 'Período 01/09/2026 al 30/09/2026']);

        self::assertSame('Banco Macro', $r['banco']);
        self::assertSame(['2026-09-01', '2026-09-30'], [$r['periodo_desde'], $r['periodo_hasta']]);
    }

    public function testUnPeriodoQueNoEsElDelExtractoSeIgnora(): void
    {
        $r = $this->detectar([
            'Banco BBVA Argentina S.A.',
            // un solo día: es el período de un impuesto, no el del resumen
            'PERIODO 01/09/2026 AL 01/09/2026 TOTAL DEL IMPORTE DEBITADO. 176.433,78',
            // renglón de movimiento que menciona un período
            '29/09/2026 COMISION MANTENIM. PERIODO DESDE 27-08-2026 HASTA 28-09-2026 -69000.00',
            // fuera de la primera página
            [3, 'Período 01/01/2026 al 31/12/2026'],
        ]);

        self::assertSame('BBVA Francés', $r['banco']);
        self::assertNull($r['periodo_desde']);
        self::assertNull($r['periodo_hasta']);
    }

    public function testVariasCuentasEnElMismoExtractoNoEligeNinguna(): void
    {
        $r = $this->detectar([
            'Banco BBVA Argentina S.A.',
            'CC $ 357-123456/3 (Cta.Cte.Bancaria)',
            'CC $ 357-123457/0 (Cta.Cte.Bancaria)',
            'CC U$S 357-123458/7 (Cta.Cte.Bancaria)',
        ]);
        self::assertNull($r['cuenta']);

        $r = $this->detectar(['Banco BBVA Argentina S.A.', 'CC U$S 357-123458/7 (Cta.Cte.Bancaria)', 'CC U$S 357-123458/7 Saldo']);
        self::assertSame('Cta. Cte. dólares ...4587', $r['cuenta']);
    }

    public function testSinTextoConcluyenteUsaElNombreDelArchivo(): void
    {
        self::assertSame('Galicia', $this->detectar(['RESUMEN DE CUENTA'], 'extracto_galicia_sep.pdf')['banco']);
        self::assertSame('Banco Ciudad', $this->detectar(['RESUMEN DE CUENTA'], 'Ciudad-2026-09.pdf')['banco']);
        self::assertSame('BBVA Francés', $this->detectar(['RESUMEN'], 'frances.pdf')['banco']);
        self::assertNull($this->detectar(['RESUMEN DE CUENTA'], 'extracto.pdf')['banco']);
        self::assertNull($this->detectar([])['banco']);
    }

    public function testEmpateEntreBancosNoAdivina(): void
    {
        $r = $this->detectar(['Convenio Santander', 'Convenio Galicia']);
        self::assertNull($r['banco']);

        // ...salvo que el archivo desempate
        $r = $this->detectar(['Convenio Santander', 'Convenio Galicia'], 'santander.pdf');
        self::assertSame('Santander', $r['banco']);
    }
}
