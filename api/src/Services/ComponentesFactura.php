<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioAjuste;
use ITHub\Api\Models\ServicioComponente;
use ITHub\Api\Models\ServicioCuota;

/**
 * Arma el desglose de una factura a partir de los componentes de un servicio
 * y resuelve los placeholders del detalle.
 *
 * Reglas:
 *  - Los componentes fijos suman el importe de la cuota. Si la cuota no coincide
 *    con la suma de los fijos (cuota proporcional o editada), cada fijo se escala
 *    y el último absorbe el redondeo.
 *  - variable_cantidad: importe = cantidad x precio unitario del componente.
 *  - variable_importe: importe libre cargado al facturar.
 *  - Un componente variable sin cantidad/importe no genera renglón.
 *
 * `construir()` y `renderTemplate()` son puros (sin base); `placeholders()`
 * consulta ajustes y cuotas para ubicar la cuota dentro del ciclo de tarifa.
 */
final class ComponentesFactura
{
    public const MESES_ES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio',
        7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    private const MAX_CANTIDAD = 100000.0;
    private const MAX_IMPORTE = 9999999999999.99;

    /**
     * Placeholders fijos del template para una cuota.
     *
     * @return array<string,string>
     */
    public static function placeholders(Servicio $servicio, ServicioCuota $cuota): array
    {
        $fecha = $cuota->fecha_prevista ?? new \DateTimeImmutable();
        $fecha = \DateTimeImmutable::createFromInterface($fecha);
        $mes = (int) $fecha->format('n');
        $fechaAnterior = $fecha->modify('first day of this month')->modify('-1 month');

        $posEnCiclo = self::cuotasDesdeUltimaTarifa($servicio, $cuota);
        $totalCiclo = $servicio->frecuencia_ajuste_meses !== null
            ? (int) $servicio->frecuencia_ajuste_meses
            : null;

        return [
            '{MES_NOMBRE}' => self::MESES_ES[$mes] ?? '',
            '{ANIO}' => $fecha->format('Y'),
            '{NUMERO_MES}' => (string) $mes,
            '{NUMERO_MES_DESDE_TARIFA}' => (string) $posEnCiclo,
            '{POS_EN_CICLO}' => (string) $posEnCiclo,
            '{TOTAL_CICLO}' => $totalCiclo !== null ? (string) $totalCiclo : '',
            '{MES_ANTERIOR}' => self::MESES_ES[(int) $fechaAnterior->format('n')] ?? '',
            '{ANIO_MES_ANTERIOR}' => $fechaAnterior->format('Y'),
            '{NUMERO_CUOTA}' => (string) $cuota->numero_cuota,
            '{TOTAL_CUOTAS}' => $cuota->total_cuotas !== null ? (string) $cuota->total_cuotas : '',
        ];
    }

    /**
     * Reemplaza placeholders fijos y resuelve {INPUT:nombre:default} con su default.
     *
     * @param array<string,string> $placeholders
     */
    public static function renderTemplate(string $template, array $placeholders): string
    {
        $rendered = strtr($template, $placeholders);

        return preg_replace_callback(
            '/\{INPUT:([a-zA-Z0-9_]+)(?::([^}]*))?\}/',
            static fn (array $m): string => $m[2] ?? '',
            $rendered,
        ) ?? $rendered;
    }

    /**
     * @param iterable<ServicioComponente> $componentes
     */
    public static function sumaFijos(iterable $componentes): float
    {
        $suma = 0.0;
        foreach ($componentes as $c) {
            if ($c->activo && $c->tipo === ServicioComponente::TIPO_FIJO) {
                $suma += (float) $c->importe;
            }
        }
        return round($suma, 2);
    }

    /**
     * @param iterable<ServicioComponente> $componentes
     */
    public static function tieneVariables(iterable $componentes): bool
    {
        foreach ($componentes as $c) {
            if ($c->activo && in_array($c->tipo, ServicioComponente::TIPOS_VARIABLES, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normaliza el payload `componentes` del request a un mapa por id de componente.
     *
     * @param mixed $raw [{id, cantidad?, importe?, nota?}, ...]
     * @return array<int, array{cantidad: mixed, importe: mixed, nota: ?string}>
     */
    public static function normalizarInputs(mixed $raw): array
    {
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        foreach ($raw as $item) {
            if (!is_array($item) || !isset($item['id']) || !is_numeric($item['id'])) {
                continue;
            }
            $out[(int) $item['id']] = [
                'cantidad' => $item['cantidad'] ?? null,
                'importe' => $item['importe'] ?? null,
                'nota' => isset($item['nota']) && is_string($item['nota']) && trim($item['nota']) !== ''
                    ? mb_substr(trim($item['nota']), 0, 500)
                    : null,
            ];
        }
        return $out;
    }

    /**
     * Construye los renglones de la factura.
     *
     * @param iterable<ServicioComponente> $componentes componentes del servicio (se ignoran los inactivos)
     * @param float $importeCuota parte fija a facturar (importe de la cuota, sin IVA)
     * @param array<int, array{cantidad?: mixed, importe?: mixed, nota?: ?string}> $inputs valores variables por id
     * @param array<string,string> $placeholders placeholders fijos para los renglones del detalle
     * @param bool $permitirImporteLibre false = se rechaza cargar variable_importe (rol sin permiso)
     *
     * @return array{lineas: array<int, array<string,mixed>>, importe_sin_iva: float, detalle: ?string}
     * @throws ValidationException
     */
    public static function construir(
        iterable $componentes,
        float $importeCuota,
        array $inputs,
        array $placeholders = [],
        bool $permitirImporteLibre = true,
    ): array {
        $activos = [];
        foreach ($componentes as $c) {
            if ($c->activo) {
                $activos[] = $c;
            }
        }
        usort($activos, static fn (ServicioComponente $a, ServicioComponente $b): int
            => [$a->orden, $a->id] <=> [$b->orden, $b->id]);

        $errores = [];
        $idsValidos = array_map(static fn (ServicioComponente $c): int => (int) $c->id, $activos);
        foreach (array_keys($inputs) as $id) {
            if (!in_array($id, $idsValidos, true)) {
                $errores["componentes.{$id}"] = 'El componente no pertenece al servicio o está inactivo';
            }
        }

        $sumaFijos = self::sumaFijos($activos);
        $fijos = array_values(array_filter($activos, static fn (ServicioComponente $c): bool => $c->esFijo()));
        $factor = $sumaFijos > 0 ? $importeCuota / $sumaFijos : 0.0;

        $lineas = [];
        $acumuladoFijo = 0.0;
        $hayTemplate = false;
        $orden = 0;

        foreach ($activos as $c) {
            $id = (int) $c->id;
            $cantidad = null;
            $precio = null;
            $nota = $inputs[$id]['nota'] ?? null;

            if ($c->esFijo()) {
                $esUltimoFijo = $fijos !== [] && $fijos[array_key_last($fijos)]->id === $c->id;
                $importe = $esUltimoFijo
                    ? round($importeCuota - $acumuladoFijo, 2)
                    : round((float) $c->importe * $factor, 2);
                $acumuladoFijo += $importe;
            } elseif ($c->tipo === ServicioComponente::TIPO_VARIABLE_CANTIDAD) {
                $raw = $inputs[$id]['cantidad'] ?? null;
                if ($raw === null || $raw === '') {
                    continue;
                }
                if (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > self::MAX_CANTIDAD) {
                    $errores["componentes.{$id}.cantidad"] = 'Debe ser un número mayor o igual a 0';
                    continue;
                }
                $cantidad = round((float) $raw, 2);
                if ($cantidad == 0.0) {
                    continue;
                }
                $precio = (float) $c->importe;
                $importe = round($cantidad * $precio, 2);
            } else { // variable_importe
                $raw = $inputs[$id]['importe'] ?? null;
                if ($raw === null || $raw === '') {
                    continue;
                }
                if (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > self::MAX_IMPORTE) {
                    $errores["componentes.{$id}.importe"] = 'Debe ser un importe mayor o igual a 0';
                    continue;
                }
                $importe = round((float) $raw, 2);
                if ($importe == 0.0) {
                    continue;
                }
                if (!$permitirImporteLibre) {
                    $errores["componentes.{$id}.importe"] = 'Tu rol no puede cargar importes libres';
                    continue;
                }
            }

            $detalle = null;
            if ($c->detalle !== null && trim((string) $c->detalle) !== '') {
                $hayTemplate = true;
                $detalle = self::renderLinea((string) $c->detalle, $placeholders, $c, $cantidad, $precio, $importe, $nota);
            }

            $lineas[] = [
                'servicio_componente_id' => $id,
                'orden' => ++$orden,
                'nombre' => (string) $c->nombre,
                'tipo' => (string) $c->tipo,
                'cantidad' => $cantidad,
                'precio_unitario' => $precio,
                'importe' => $importe,
                'detalle' => $detalle,
            ];
        }

        if ($errores !== []) {
            throw new ValidationException('Datos inválidos en los componentes', $errores);
        }

        $total = 0.0;
        foreach ($lineas as $l) {
            $total += (float) $l['importe'];
        }

        // Si el servicio no tiene fijos, la parte fija de la cuota igual se factura.
        if ($fijos === [] && $importeCuota > 0) {
            $total += $importeCuota;
        }

        $detalleFactura = null;
        if ($hayTemplate) {
            $detalleFactura = implode("\n", array_map(
                static fn (array $l): string => $l['detalle'] ?? $l['nombre'],
                $lineas,
            ));
        }

        return [
            'lineas' => $lineas,
            'importe_sin_iva' => round($total, 2),
            'detalle' => $detalleFactura,
        ];
    }

    /**
     * @param array<string,string> $placeholders
     */
    private static function renderLinea(
        string $template,
        array $placeholders,
        ServicioComponente $c,
        ?float $cantidad,
        ?float $precio,
        float $importe,
        ?string $nota,
    ): string {
        $extra = [
            '{CANTIDAD}' => $cantidad !== null ? self::formatoCantidad($cantidad) : '',
            '{UNIDAD}' => (string) ($c->unidad ?? ''),
            '{TARIFA}' => $precio !== null ? self::formatoImporte($precio) : '',
            '{IMPORTE}' => self::formatoImporte($importe),
            '{NOTA}' => $nota ?? '',
        ];
        $linea = self::renderTemplate($template, $placeholders + $extra);

        if ($nota !== null && !str_contains($template, '{NOTA}')) {
            $linea = rtrim($linea) . ' ' . $nota;
        }
        return trim($linea);
    }

    public static function formatoCantidad(float $n): string
    {
        $s = number_format($n, 2, ',', '.');
        return rtrim(rtrim($s, '0'), ',');
    }

    public static function formatoImporte(float $n): string
    {
        return number_format($n, 2, ',', '.');
    }

    /**
     * Posición de la cuota dentro del ciclo de tarifa: cuotas pendientes o
     * facturadas desde el último ajuste aplicado (o el inicio del servicio).
     */
    public static function cuotasDesdeUltimaTarifa(Servicio $servicio, ServicioCuota $cuota): int
    {
        $fechaRef = $cuota->fecha_prevista?->format('Y-m-d') ?? date('Y-m-d');

        $ultimoAjuste = ServicioAjuste::where('servicio_id', $servicio->id)
            ->where('aplicado', true)
            ->where('fecha_aplicacion', '<=', $fechaRef)
            ->orderByDesc('fecha_aplicacion')
            ->first();

        $desdeFecha = $ultimoAjuste?->fecha_aplicacion?->format('Y-m-d')
            ?? $servicio->fecha_inicio?->format('Y-m-d');

        if ($desdeFecha === null) {
            return 1;
        }

        $count = ServicioCuota::where('servicio_id', $servicio->id)
            ->whereBetween('fecha_prevista', [$desdeFecha, $fechaRef])
            ->whereIn('estado', [ServicioCuota::ESTADO_PENDIENTE, ServicioCuota::ESTADO_FACTURADA])
            ->count();

        return max(1, $count);
    }
}
