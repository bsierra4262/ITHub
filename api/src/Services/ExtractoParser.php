<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

/**
 * Interpreta los renglones de texto de un extracto bancario.
 *
 * Cada banco escribe distinto ("01-SET-2026", "31/08", "$ -18.108,00",
 * "62337.25", columnas de débito y crédito sin signo...), así que la
 * interpretación es deliberadamente genérica y de "mejor esfuerzo":
 *
 *  - un renglón es un MOVIMIENTO si tiene una fecha y al menos un importe;
 *  - el importe es el primer importe del renglón y el saldo, el último;
 *  - el tipo sale del signo si lo hay, o de comparar el saldo con el del
 *    movimiento anterior (sube = crédito, baja = débito). Si no alcanza,
 *    queda `desconocido`.
 *
 * Los renglones se guardan TODOS, interpretados o no: quien revisa (o Claude)
 * siempre puede leer el texto original.
 */
final class ExtractoParser
{
    private const MESES = [
        'ENE' => 1, 'FEB' => 2, 'MAR' => 3, 'ABR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AGO' => 8, 'SET' => 9, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DIC' => 12,
    ];

    /** Importe "argentino": 1.234.567,89 (con o sin puntos de miles, signo adelante o atrás). */
    private const RE_IMPORTE_AR = '/(?<![\d.,A-Za-z])(-?)(\d[\d.]*,\d{2})(-?)(?!\d)/';

    /** Importe con punto decimal y sin miles: 62337.25 */
    private const RE_IMPORTE_PUNTO = '/(?<![\d.,A-Za-z\/\-])(-?)(\d+\.\d{2})(-?)(?![\d.,\/\-])/';

    /** Renglón que informa un saldo arrastrado (no es un movimiento). */
    private const RE_RENGLON_SALDO = '/\bSALDO\s+(ANTERIOR|INICIAL|FINAL|AL|DEL|ACTUAL)\b|\bTRANSPORTE\b/iu';

    /**
     * @param array<int, array<string, mixed>> $lineas cada una con `texto`
     * @param \DateTimeInterface|null $referencia fecha de referencia para completar el año
     *                                            de las fechas "dd/mm" (fin del período o hoy)
     * @return array<int, array<string, mixed>> las mismas líneas con es_movimiento, fecha, importe, tipo y saldo
     */
    public static function interpretar(array $lineas, ?\DateTimeInterface $referencia = null): array
    {
        $referencia ??= new \DateTimeImmutable('today');

        // Primera pasada: fecha + importes de cada renglón
        $parsed = [];
        $usaSignos = false;
        $conSaldo = 0;
        $candidatos = 0;
        foreach ($lineas as $i => $l) {
            $texto = (string) ($l['texto'] ?? '');
            [$fecha, $resto] = self::extraerFecha($texto, $referencia);
            $importes = self::extraerImportes($resto);
            // "SALDO ANTERIOR 1.234,56", "TRANSPORTE 1.234,56": un solo importe que es
            // el saldo arrastrado, no un movimiento
            $esSaldo = count($importes) === 1 && preg_match(self::RE_RENGLON_SALDO, $texto) === 1;
            $parsed[$i] = ['fecha' => $fecha, 'importes' => $importes, 'texto' => $texto, 'es_saldo' => $esSaldo];
            if ($fecha !== null && $importes !== [] && !$esSaldo) {
                $candidatos++;
                if (count($importes) >= 2) {
                    $conSaldo++;
                }
                if ($importes[0] < 0) {
                    $usaSignos = true;
                }
            }
        }
        // Si casi todos los movimientos traen saldo, un renglón con fecha e importe
        // pero SIN saldo suele ser de otra sección (detalle de transferencias,
        // totales): se guarda como movimiento pero sin adivinarle el tipo.
        $extractoConSaldo = $candidatos > 0 && $conSaldo / $candidatos >= 0.6;

        // Segunda pasada: tipo por signo o por variación del saldo
        $saldoAnterior = null;
        foreach ($lineas as $i => $l) {
            $p = $parsed[$i];
            $out = ['es_movimiento' => false, 'fecha' => null, 'importe' => null, 'tipo' => null, 'saldo' => null];

            if ($p['fecha'] === null || $p['importes'] === [] || $p['es_saldo']) {
                // Los renglones de saldo fijan el punto de partida del siguiente movimiento
                if ($p['importes'] !== [] && preg_match('/\bSALDO\b|\bTRANSPORTE\b/iu', $p['texto'])) {
                    $saldoAnterior = end($p['importes']);
                }
                $lineas[$i] = array_merge($l, $out);
                continue;
            }

            $primero = $p['importes'][0];
            $importe = abs($primero);
            $saldo = count($p['importes']) >= 2 ? end($p['importes']) : null;

            $tipo = 'desconocido';
            if ($primero < 0) {
                $tipo = 'debito';
            } elseif ($saldo !== null && $saldoAnterior !== null && self::igual($saldo - $saldoAnterior, $importe)) {
                $tipo = 'credito';
            } elseif ($saldo !== null && $saldoAnterior !== null && self::igual($saldoAnterior - $saldo, $importe)) {
                $tipo = 'debito';
            } elseif ($usaSignos && ($saldo !== null || !$extractoConSaldo)) {
                // El extracto marca los débitos con signo: lo que no lo tiene es crédito
                $tipo = 'credito';
            }

            if ($saldo !== null) {
                $saldoAnterior = $saldo;
            }

            $lineas[$i] = array_merge($l, [
                'es_movimiento' => true,
                'fecha' => $p['fecha'],
                'importe' => round($importe, 2),
                'tipo' => $tipo,
                'saldo' => $saldo !== null ? round($saldo, 2) : null,
            ]);
        }

        return $lineas;
    }

    /**
     * Busca la fecha del renglón.
     *
     * @return array{0: ?string, 1: string} [fecha Y-m-d o null, texto sin la fecha]
     */
    public static function extraerFecha(string $texto, \DateTimeInterface $referencia): array
    {
        // 1) Al principio del renglón: dd/mm/aaaa, dd-mm-aa, dd.mm.aaaa
        if (preg_match('/^\s*(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4}|\d{2})(?!\d)/', $texto, $m)) {
            $f = self::armar((int) $m[1], (int) $m[2], self::anio($m[3]));
            if ($f !== null) {
                return [$f, substr($texto, strlen($m[0]))];
            }
        }
        // 2) Al principio: dd-MMM-aaaa (01-SET-2026)
        if (preg_match('/^\s*(\d{1,2})[\/\-]([A-Za-z]{3})[\/\-](\d{4}|\d{2})(?!\d)/', $texto, $m)) {
            $mes = self::MESES[strtoupper($m[2])] ?? null;
            if ($mes !== null && ($f = self::armar((int) $m[1], $mes, self::anio($m[3]))) !== null) {
                return [$f, substr($texto, strlen($m[0]))];
            }
        }
        // 3) Al principio, sin año: dd/mm (el año sale de la fecha de referencia)
        if (preg_match('/^\s*(\d{1,2})[\/\-](\d{1,2})(?![\d\/\-.,])/', $texto, $m)) {
            $dia = (int) $m[1];
            $mes = (int) $m[2];
            $anio = (int) $referencia->format('Y');
            // Un extracto de enero puede traer movimientos del 31/12 anterior
            if ($mes > (int) $referencia->format('n') + 1) {
                $anio--;
            }
            if (($f = self::armar($dia, $mes, $anio)) !== null) {
                return [$f, substr($texto, strlen($m[0]))];
            }
        }
        // 4) En cualquier lugar, solo con mes en letras (texto pegado antes de la fecha)
        if (preg_match('/(?<!\d)(\d{1,2})-([A-Za-z]{3})-(\d{4})(?!\d)/', $texto, $m, PREG_OFFSET_CAPTURE)) {
            $mes = self::MESES[strtoupper($m[2][0])] ?? null;
            if ($mes !== null && ($f = self::armar((int) $m[1][0], $mes, (int) $m[3][0])) !== null) {
                return [$f, substr($texto, $m[0][1] + strlen($m[0][0]))];
            }
        }

        return [null, $texto];
    }

    /**
     * Importes del renglón, en orden de aparición y con signo.
     *
     * @return float[]
     */
    public static function extraerImportes(string $texto): array
    {
        $out = [];
        if (preg_match_all(self::RE_IMPORTE_AR, $texto, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $valor = (float) str_replace(',', '.', str_replace('.', '', $m[2]));
                $out[] = ($m[1] === '-' || $m[3] === '-') ? -$valor : $valor;
            }
            return $out;
        }
        if (preg_match_all(self::RE_IMPORTE_PUNTO, $texto, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $valor = (float) $m[2];
                $out[] = ($m[1] === '-' || $m[3] === '-') ? -$valor : $valor;
            }
        }
        return $out;
    }

    private static function igual(float $a, float $b): bool
    {
        return abs($a - $b) <= 0.011;
    }

    private static function anio(string $raw): int
    {
        $n = (int) $raw;
        return strlen($raw) === 2 ? 2000 + $n : $n;
    }

    private static function armar(int $dia, int $mes, int $anio): ?string
    {
        if ($anio < 2000 || $anio > 2100 || !checkdate($mes, $dia, $anio)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $anio, $mes, $dia);
    }
}
