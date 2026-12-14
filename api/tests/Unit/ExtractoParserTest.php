<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Unit;

use ITHub\Api\Services\ExtractoParser;
use PHPUnit\Framework\TestCase;

/**
 * Interpretación de renglones de extractos. Los textos imitan los formatos
 * de distintos bancos (datos inventados).
 */
final class ExtractoParserTest extends TestCase
{
    /** @param string[] $textos */
    private function interpretar(array $textos, string $referencia = '2026-09-30'): array
    {
        $lineas = array_map(static fn (string $t): array => ['texto' => $t], $textos);
        return ExtractoParser::interpretar($lineas, new \DateTimeImmutable($referencia));
    }

    public function testColumnasSinSignoSeResuelvenPorElSaldo(): void
    {
        // Estilo "FECHA CONCEPTO DÉBITO CRÉDITO SALDO": mes en letras y miles irregulares
        $r = $this->interpretar([
            'RESUMEN DE CUENTA  SALDO ANTERIOR  1000.000,00',
            'FECHA  CONCEPTO  DÉBITO  CRÉDITO  SALDO',
            '01-SET-2026 N/D INTERES SALDO  232,01  999.767,99',
            '08-SET-2026 TRANSFERENCIA  203.743,40  1203.511,39  30500000001-TESORE',
            'I.M.P.S. S/Nro.',
        ]);

        self::assertFalse($r[0]['es_movimiento']);
        self::assertFalse($r[1]['es_movimiento']);

        self::assertTrue($r[2]['es_movimiento']);
        self::assertSame('2026-09-01', $r[2]['fecha']);
        self::assertSame(232.01, $r[2]['importe']);
        self::assertSame('debito', $r[2]['tipo']);
        self::assertSame(999767.99, $r[2]['saldo']);

        self::assertSame('2026-09-08', $r[3]['fecha']);
        self::assertSame(203743.40, $r[3]['importe']);
        self::assertSame('credito', $r[3]['tipo']);

        self::assertFalse($r[4]['es_movimiento']);
    }

    public function testFechaSinAnioYDebitosConSigno(): void
    {
        $r = $this->interpretar([
            'SALDO ANTERIOR  7.592.977,41',
            '31/08  LEY NRO 25.413 SOBRE CREDIT  -4.471,28  7.588.506,13',
            '01/09 D 500  TRANSFERENCIA 30711111117  -200.000,00  7.388.506,13',
            '04/09  TRANSF RECIBIDA CLIENTE SA  1.500.000,00  8.888.506,13',
            '05/09 D  REG REC SIRCREB F:05/09/26  -18.630,33  8.869.875,80',
        ]);

        self::assertSame('2026-08-31', $r[1]['fecha']);
        self::assertSame(4471.28, $r[1]['importe']);
        self::assertSame('debito', $r[1]['tipo']);

        self::assertSame('debito', $r[2]['tipo']);
        self::assertSame(200000.0, $r[2]['importe']);

        self::assertSame('2026-09-04', $r[3]['fecha']);
        self::assertSame('credito', $r[3]['tipo']);
        self::assertSame(1500000.0, $r[3]['importe']);

        // La fecha dentro del concepto no confunde: manda la del principio
        self::assertSame('2026-09-05', $r[4]['fecha']);
        self::assertSame(18630.33, $r[4]['importe']);
    }

    public function testFechaSinAnioDeDiciembreEnUnExtractoDeEnero(): void
    {
        $r = $this->interpretar(['31/12  COMISION  -100,00  900,00', '02/01  COMISION  -50,00  850,00'], '2027-01-31');
        self::assertSame('2026-12-31', $r[0]['fecha']);
        self::assertSame('2027-01-02', $r[1]['fecha']);
    }

    public function testImportesConSignoPesosYNumeroDeOperacion(): void
    {
        $r = $this->interpretar([
            '02-09-2026 Pago con QR COMERCIO SA  175944772479  $ -18.108,00  $ 254.098,26',
            '10-09-2026 Transferencia recibida  177000000001  $ 800.000,00  $ 1.054.098,26',
        ]);
        self::assertSame('2026-09-02', $r[0]['fecha']);
        self::assertSame(18108.0, $r[0]['importe']);
        self::assertSame('debito', $r[0]['tipo']);
        self::assertSame(254098.26, $r[0]['saldo']);

        self::assertSame('credito', $r[1]['tipo']);
        self::assertSame(800000.0, $r[1]['importe']);
    }

    public function testImportesConPuntoDecimalYSinMiles(): void
    {
        $r = $this->interpretar([
            '01/09/2026  IMPUESTO DEBITO - LEY 25413  -996.48  01-09  62337.25',
            '15/09/2026  TRANSFERENCIA RECIBIDA  150000.00  15-09  212337.25',
            '29/09/2026  COMISION MANTENIM. PERIODO DESDE 27-08-2026 HASTA 28-  -69000.00  29-09  143337.25',
        ]);
        self::assertSame(996.48, $r[0]['importe']);
        self::assertSame('debito', $r[0]['tipo']);
        self::assertSame(62337.25, $r[0]['saldo']);

        self::assertSame(150000.0, $r[1]['importe']);
        self::assertSame('credito', $r[1]['tipo']);

        self::assertSame('2026-09-29', $r[2]['fecha']);
        self::assertSame(69000.0, $r[2]['importe']);
    }

    public function testFechaPegadaATextoAnterior(): void
    {
        $r = $this->interpretar([
            'SALDO ANTERIOR  1.000,00',
            'IVA RESPONSABLE INSCRIPTO16-SET-2026 AFIP R4816  100,00  900,00',
        ]);
        self::assertTrue($r[1]['es_movimiento']);
        self::assertSame('2026-09-16', $r[1]['fecha']);
        self::assertSame('debito', $r[1]['tipo']);
    }

    public function testSinSignosNiSaldoElTipoQuedaDesconocido(): void
    {
        $r = $this->interpretar(['05/09/2026 TRANSFERENCIA VARIOS  1.234,56']);
        self::assertTrue($r[0]['es_movimiento']);
        self::assertSame('desconocido', $r[0]['tipo']);
        self::assertNull($r[0]['saldo']);
    }

    public function testRenglonesQueNoSonMovimientos(): void
    {
        $r = $this->interpretar([
            'Emitido el  01/10/2026  Frecuencia MENSUAL',
            'Saldo inicial: $ 272.206,26  Saldo final: $ 138.088,63',
            'LIMITES:  COMPRA  $ 20.000.000,00',
            'LEY NRO 25.413 Y TC1570,000',
            'Fecha inválida 45/13/2026  100,00',
        ]);
        foreach ($r as $l) {
            self::assertFalse($l['es_movimiento'], $l['texto']);
            self::assertNull($l['importe']);
        }
    }

    public function testSaldoArrastradoYRenglonesSinSaldoDeOtraSeccion(): void
    {
        $r = $this->interpretar([
            '28/08/2026  SALDO ANTERIOR  1.000,00',
            '01/09/2026  TRANSF RECIBIDA  500,00  1.500,00',
            '02/09/2026  COMISION  -100,00  1.400,00',
            '02-SET-2026 TRANSPORTE  1.400,00',
            '03/09/2026  PAGO  -400,00  1.000,00',
            // Detalle de transferencias al final del resumen: repite el crédito, sin saldo
            '01/09 072  CLIENTE SA  VARIOS  $ 500,00',
        ]);

        self::assertFalse($r[0]['es_movimiento']);
        self::assertSame('credito', $r[1]['tipo']);
        self::assertFalse($r[3]['es_movimiento']);
        self::assertSame('debito', $r[4]['tipo']);

        self::assertTrue($r[5]['es_movimiento']);
        self::assertSame(500.0, $r[5]['importe']);
        self::assertSame('desconocido', $r[5]['tipo']);
    }

    public function testConservaLasClavesOriginales(): void
    {
        $r = ExtractoParser::interpretar(
            [['texto' => '01/09/2026 X  -1,00  9,00', 'pagina' => 2, 'x0' => 0.1]],
            new \DateTimeImmutable('2026-09-30'),
        );
        self::assertSame(2, $r[0]['pagina']);
        self::assertSame(0.1, $r[0]['x0']);
    }
}
