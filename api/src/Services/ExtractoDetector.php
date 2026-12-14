<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

/**
 * Reconoce de qué banco es un extracto, de qué cuenta y qué período cubre, a
 * partir de los renglones de texto del PDF.
 *
 * Es una propuesta para precargar el formulario de carga: quien sube el
 * extracto la ve y la puede corregir. Lo que no se reconoce queda en null.
 *
 * Los renglones de movimientos (los que empiezan con una fecha) no se miran
 * para el banco ni la cuenta: una transferencia recibida puede nombrar a
 * cualquier otro banco.
 */
final class ExtractoDetector
{
    /**
     * Firmas por banco. La clave es el nombre con el que queda guardado.
     *
     * @var array<string, string>
     */
    private const BANCOS = [
        'Banco Ciudad' => '/banco\s+(de\s+la\s+)?ciudad|bancociudad/iu',
        'BBVA Francés' => '/\bbbva\b|banco\s+franc[eé]s/iu',
        'Banco Provincia' => '/banco\s+(de\s+la\s+)?provincia|bancoprovincia|\bbapro\b/iu',
        'Mercado Pago' => '/mercado\s?pago|mercado\s+libre/iu',
        'Santander' => '/santander/iu',
        'Galicia' => '/\bgalicia\b|bancogalicia/iu',
        'Banco Nación' => '/banco\s+(de\s+la\s+)?naci[oó]n|\bbna\.com\.ar/iu',
        'Banco Macro' => '/banco\s+macro|\bmacro\.com\.ar/iu',
        'ICBC' => '/\bicbc\b/iu',
        'HSBC' => '/\bhsbc\b/iu',
        'Credicoop' => '/credicoop/iu',
        'Supervielle' => '/supervielle/iu',
        'Banco Patagonia' => '/banco\s+patagonia|bancopatagonia/iu',
        'Comafi' => '/\bcomafi\b/iu',
        'Banco Hipotecario' => '/banco\s+hipotecario|\bhipotecario\.com\.ar/iu',
        'Itaú' => '/\bita[uú]\b/iu',
        'Brubank' => '/brubank/iu',
    ];

    private const MESES = [
        'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
        'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10,
        'noviembre' => 11, 'diciembre' => 12,
    ];

    /** Un renglón que empieza con una fecha es un movimiento (o un saldo) */
    private const RE_EMPIEZA_CON_FECHA = '/^\s*\d{1,2}[\/\-.](\d{1,2}|[A-Za-z]{3})([\/\-.]|\s)/';

    /**
     * @param array<int, array<string, mixed>> $lineas cada una con `pagina` y `texto`
     * @return array{banco: ?string, cuenta: ?string, periodo_desde: ?string, periodo_hasta: ?string}
     */
    public static function detectar(array $lineas, string $nombreArchivo = ''): array
    {
        $cabeceras = [];
        foreach ($lineas as $l) {
            $texto = (string) ($l['texto'] ?? '');
            if ($texto === '' || preg_match(self::RE_EMPIEZA_CON_FECHA, $texto) === 1) {
                continue;
            }
            $cabeceras[] = ['pagina' => (int) ($l['pagina'] ?? 1), 'texto' => $texto];
        }

        [$desde, $hasta] = self::periodo($cabeceras);

        return [
            'banco' => self::banco($cabeceras, $nombreArchivo),
            'cuenta' => self::cuenta($cabeceras),
            'periodo_desde' => $desde,
            'periodo_hasta' => $hasta,
        ];
    }

    /**
     * El banco más nombrado fuera de los movimientos; si ninguno aparece, el
     * que figure en el nombre del archivo.
     *
     * @param array<int, array{pagina:int, texto:string}> $cabeceras
     */
    private static function banco(array $cabeceras, string $nombreArchivo): ?string
    {
        $puntos = [];
        foreach ($cabeceras as $c) {
            foreach (self::BANCOS as $banco => $re) {
                if (preg_match($re, $c['texto']) === 1) {
                    $puntos[$banco] = ($puntos[$banco] ?? 0) + 1;
                }
            }
        }
        if ($puntos !== []) {
            arsort($puntos);
            $mejor = (string) array_key_first($puntos);
            $maximo = $puntos[$mejor];
            $empatados = count(array_filter($puntos, static fn (int $n): bool => $n === $maximo));
            if ($empatados === 1) {
                return $mejor;
            }
        }

        // Sin texto concluyente: probar con el nombre del archivo
        $nombre = str_replace(['_', '-', '.'], ' ', $nombreArchivo);
        $porNombre = [];
        foreach (self::BANCOS as $banco => $re) {
            if (preg_match($re, $nombre) === 1 || self::nombreCorto($banco, $nombre)) {
                $porNombre[] = $banco;
            }
        }
        if (count($porNombre) === 1) {
            return $porNombre[0];
        }
        // Empate en el texto y el archivo no desempata: mejor no adivinar
        return null;
    }

    /** "extracto ciudad sept.pdf" → Banco Ciudad; "frances.pdf" → BBVA Francés */
    private static function nombreCorto(string $banco, string $nombre): bool
    {
        $cortos = [
            'Banco Ciudad' => 'ciudad',
            'BBVA Francés' => 'franc[eé]s',
            'Banco Provincia' => 'provincia',
            'Banco Nación' => 'naci[oó]n',
            'Banco Macro' => 'macro',
            'Banco Patagonia' => 'patagonia',
            'Banco Hipotecario' => 'hipotecario',
            'Mercado Pago' => '\bmp\b',
        ];
        return isset($cortos[$banco]) && preg_match('/' . $cortos[$banco] . '/iu', $nombre) === 1;
    }

    /**
     * Etiqueta corta de la cuenta: tipo, moneda y los últimos 4 dígitos. Si el
     * extracto trae varias cuentas distintas, no se elige ninguna.
     *
     * @param array<int, array{pagina:int, texto:string}> $cabeceras
     */
    private static function cuenta(array $cabeceras): ?string
    {
        $numeros = [];   // prioridad => [numero => etiqueta parcial]
        $tipo = null;
        $moneda = null;

        foreach ($cabeceras as $c) {
            $t = $c['texto'];

            if ($tipo === null && preg_match('/(CTA\.?\s*CORRIENTE|CUENTA\s+CORRIENTE|CTA\.?\s*CTE|CAJA\s+DE\s+AHORROS?)(.*)$/iu', $t, $m) === 1) {
                $tipo = stripos($m[1], 'AHORRO') !== false ? 'Caja de ahorro' : 'Cta. Cte.';
                $moneda ??= self::moneda($m[2]);
            }
            if ($moneda === null && preg_match('/RESUMEN\s+DE\s+CUENTA\s+EN\s+(PESOS|D[OÓ]LARES)/iu', $t, $m) === 1) {
                $moneda = self::moneda($m[1]);
            }

            // "CC $ 357-123456/3", "CA U$S 357-123456/7"
            if (preg_match_all('/\b(CC|CA)\s+(U\$S|\$)\s+(\d[\d\-]{4,}\/\d)/u', $t, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $m) {
                    $numeros[1][$m[3]] = ($m[1] === 'CC' ? 'Cta. Cte.' : 'Caja de ahorro') . ' '
                        . ($m[2] === '$' ? 'pesos' : 'dólares');
                }
            }
            // "123456/1234567/3 CUENTA CORRIENTE EN PESOS"
            if (preg_match('/^\s*(\d{3,}\/\d{3,}\/\d)\s+(CUENTA\s+CORRIENTE|CAJA\s+DE\s+AHORROS?)(?:\s+EN\s+(PESOS|D[OÓ]LARES))?/iu', $t, $m) === 1) {
                $numeros[1][$m[1]] = (stripos($m[2], 'AHORRO') !== false ? 'Caja de ahorro' : 'Cta. Cte.')
                    . (isset($m[3]) ? ' ' . self::moneda($m[3]) : '');
            }
            // "CUENTA NÚMERO 1234567/2"
            if (preg_match('/CUENTA\s+N[ÚU]MERO\s+(\d[\d\-\/]{4,})/iu', $t, $m) === 1) {
                $numeros[2][$m[1]] = '';
            }
            if (preg_match('/\bCVU:?\s*(\d{22})(?!\d)/iu', $t, $m) === 1) {
                $numeros[3][$m[1]] = 'CVU';
            }
            if (preg_match('/\bCBU:?\s*(\d{8}\s?\d{14})(?!\d)/iu', $t, $m) === 1) {
                $numeros[4][str_replace(' ', '', $m[1])] = 'CBU';
            }
        }

        if ($numeros === []) {
            return null;
        }
        ksort($numeros);
        $grupo = reset($numeros);
        if (count($grupo) !== 1) {
            return null; // varias cuentas en el mismo extracto
        }
        $numero = (string) array_key_first($grupo);
        $parcial = (string) reset($grupo);
        $digitos = preg_replace('/\D/', '', $numero) ?? '';
        $final = '...' . substr($digitos, -4);

        // "Cta. Cte. pesos", "Cuenta en pesos" o nada si el extracto no lo dice
        $descripcion = trim(implode(' ', array_filter([$tipo ?? ($moneda !== null ? 'Cuenta en' : null), $moneda])));

        if ($parcial === 'CVU' || $parcial === 'CBU') {
            return ($descripcion !== '' ? $descripcion . ', ' : '') . $parcial . ' ' . $final;
        }
        if ($parcial === '') {
            $parcial = $descripcion;
        }
        return mb_substr(trim(($parcial !== '' ? $parcial : 'Cuenta') . ' ' . $final), 0, 80);
    }

    private static function moneda(string $texto): ?string
    {
        if (preg_match('/D[OÓ]LARES|U\$S|USD/iu', $texto) === 1) {
            return 'dólares';
        }
        if (preg_match('/PESOS|\$/iu', $texto) === 1) {
            return 'pesos';
        }
        return null;
    }

    /**
     * Período declarado en la primera página ("Periodo: Del 1 al 30 de
     * septiembre de 2026", "Período 01/09/2026 al 30/09/2026"). Si no hay, el
     * llamador lo deduce de las fechas de los movimientos.
     *
     * @param array<int, array{pagina:int, texto:string}> $cabeceras
     * @return array{0: ?string, 1: ?string}
     */
    private static function periodo(array $cabeceras): array
    {
        foreach ($cabeceras as $c) {
            if ($c['pagina'] !== 1 || preg_match('/per[ií]odo/iu', $c['texto']) !== 1) {
                continue;
            }
            $t = $c['texto'];

            if (preg_match('/per[ií]odo:?\s*del\s+(\d{1,2})\s+al\s+(\d{1,2})\s+de\s+([a-záéíóú]+)\s+(?:de\s+)?(\d{4})/iu', $t, $m) === 1) {
                $mes = self::MESES[mb_strtolower($m[3])] ?? null;
                if ($mes !== null) {
                    $desde = self::armar((int) $m[1], $mes, (int) $m[4]);
                    $hasta = self::armar((int) $m[2], $mes, (int) $m[4]);
                    if ($desde !== null && $hasta !== null && $desde < $hasta) {
                        return [$desde, $hasta];
                    }
                }
            }

            $f = '(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4}|\d{2})';
            if (preg_match('/per[ií]odo:?\s*(?:del?\s+|desde\s+)?' . $f . '\s+(?:al?|hasta)\s+' . $f . '(?!\d)/iu', $t, $m) === 1) {
                $desde = self::armar((int) $m[1], (int) $m[2], self::anio($m[3]));
                $hasta = self::armar((int) $m[4], (int) $m[5], self::anio($m[6]));
                if ($desde !== null && $hasta !== null && $desde < $hasta) {
                    return [$desde, $hasta];
                }
            }
        }
        return [null, null];
    }

    private static function anio(string $raw): int
    {
        return strlen($raw) === 2 ? 2000 + (int) $raw : (int) $raw;
    }

    private static function armar(int $dia, int $mes, int $anio): ?string
    {
        if ($anio < 2000 || $anio > 2100 || !checkdate($mes, $dia, $anio)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $anio, $mes, $dia);
    }
}
