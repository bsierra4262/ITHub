<?php

declare(strict_types=1);

namespace ITHub\Api\Validators;

use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\ServicioAjuste;

/**
 * Valida el payload de creación de un ajuste de tarifa.
 *
 * El usuario aporta UNO de:
 *  - modo='monto'      + valor: nuevo importe absoluto (en la moneda del servicio)
 *  - modo='porcentaje' + valor: variación %, puede ser negativa (ej: -5 = baja 5%)
 *
 * El sistema calcula el otro a partir del importe_base actual del servicio.
 */
final class ServicioAjusteValidator
{
    /**
     * @param array<string,mixed> $data
     * @return array{tipo: string, modo: string, valor: float, fecha_aplicacion: string, cuota_desde_id: ?int, observaciones: ?string}
     * @throws ValidationException
     */
    public static function validateCreate(array $data): array
    {
        $errors = [];

        $tipo = (string) ($data['tipo'] ?? '');
        if (!in_array($tipo, ServicioAjuste::TIPOS, true)) {
            $errors['tipo'] = 'Tipo inválido. Valores: ' . implode(', ', ServicioAjuste::TIPOS);
        }

        // Ajuste por componente: si viene `componentes`, el total sale de ahí y
        // modo/valor pasan a ser opcionales (solo informativos).
        $componentes = self::validateComponentes($data['componentes'] ?? null, $errors);
        $porComponente = $componentes !== null && $componentes !== [];

        $modo = (string) ($data['modo'] ?? ($porComponente ? 'porcentaje' : ''));
        if (!in_array($modo, ['monto', 'porcentaje'], true)) {
            $errors['modo'] = "Debe ser 'monto' o 'porcentaje'";
        }

        if (!isset($data['valor']) || !is_numeric($data['valor'])) {
            if (!$porComponente) {
                $errors['valor'] = 'Requerido y numérico';
            }
        } elseif ($modo === 'monto' && (float) $data['valor'] <= 0) {
            $errors['valor'] = 'Para modo=monto debe ser > 0';
        }
        // Para modo=porcentaje, aceptamos negativos (baja) y positivos (aumento)

        if (empty($data['fecha_aplicacion']) || !self::isDate((string) $data['fecha_aplicacion'])) {
            $errors['fecha_aplicacion'] = 'Requerida (formato YYYY-MM-DD)';
        }

        if (isset($data['cuota_desde_id']) && $data['cuota_desde_id'] !== '' && $data['cuota_desde_id'] !== null) {
            if (!is_numeric($data['cuota_desde_id']) || (int) $data['cuota_desde_id'] <= 0) {
                $errors['cuota_desde_id'] = 'Debe ser entero positivo o null';
            }
        }

        if (isset($data['observaciones']) && is_string($data['observaciones'])
            && preg_match('/<\s*(script|iframe|object|embed)\b/i', $data['observaciones'])) {
            $errors['observaciones'] = 'Contenido no permitido';
        }

        if (!empty($errors)) {
            throw new ValidationException('Datos inválidos', $errors);
        }

        return [
            'tipo' => $tipo,
            'modo' => $modo,
            'valor' => isset($data['valor']) && is_numeric($data['valor']) ? (float) $data['valor'] : 0.0,
            'componentes' => $componentes,
            'fecha_aplicacion' => (string) $data['fecha_aplicacion'],
            'cuota_desde_id' => isset($data['cuota_desde_id']) && $data['cuota_desde_id'] !== '' && $data['cuota_desde_id'] !== null
                ? (int) $data['cuota_desde_id'] : null,
            'observaciones' => isset($data['observaciones']) && trim((string) $data['observaciones']) !== ''
                ? trim((string) $data['observaciones']) : null,
        ];
    }

    /**
     * Valida el detalle por componente de un ajuste.
     *
     * Cada item: {id?, importe_nuevo, eliminar?} para un componente existente, o
     * {nombre, tipo, importe_nuevo, unidad?, detalle?} para agregar uno nuevo.
     *
     * @param array<string,string> $errors
     * @return array<int, array<string,mixed>>|null null si no vino la clave
     */
    private static function validateComponentes(mixed $raw, array &$errors): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_array($raw)) {
            $errors['componentes'] = 'Debe ser una lista';
            return null;
        }
        if (count($raw) > 30) {
            $errors['componentes'] = 'Máximo 30 componentes';
            return null;
        }

        $out = [];
        foreach (array_values($raw) as $i => $item) {
            if (!is_array($item)) {
                $errors["componentes.{$i}"] = 'Formato inválido';
                continue;
            }
            $id = isset($item['id']) && is_numeric($item['id']) && (int) $item['id'] > 0 ? (int) $item['id'] : null;
            $eliminar = !empty($item['eliminar']);

            $entry = ['id' => $id, 'eliminar' => $eliminar, 'importe_nuevo' => null];

            if ($id === null) {
                $nombre = trim((string) ($item['nombre'] ?? ''));
                $tipo = (string) ($item['tipo'] ?? '');
                if ($nombre === '' || mb_strlen($nombre) > 150) {
                    $errors["componentes.{$i}.nombre"] = 'Requerido, hasta 150 caracteres';
                }
                if (!in_array($tipo, \ITHub\Api\Models\ServicioComponente::TIPOS, true)) {
                    $errors["componentes.{$i}.tipo"] = 'Tipo inválido';
                }
                $detalle = isset($item['detalle']) && trim((string) $item['detalle']) !== '' ? trim((string) $item['detalle']) : null;
                if ($detalle !== null && (mb_strlen($detalle) > 2000 || preg_match('/<\s*(script|iframe|object|embed)\b/i', $detalle))) {
                    $errors["componentes.{$i}.detalle"] = 'Contenido no permitido o demasiado largo';
                }
                $unidad = isset($item['unidad']) && trim((string) $item['unidad']) !== '' ? mb_substr(trim((string) $item['unidad']), 0, 30) : null;
                $entry += ['nombre' => $nombre, 'tipo' => $tipo, 'detalle' => $detalle, 'unidad' => $unidad];
            }

            if (!$eliminar && array_key_exists('importe_nuevo', $item) && $item['importe_nuevo'] !== null && $item['importe_nuevo'] !== '') {
                if (!is_numeric($item['importe_nuevo']) || (float) $item['importe_nuevo'] < 0) {
                    $errors["componentes.{$i}.importe_nuevo"] = 'Debe ser un número mayor o igual a 0';
                } else {
                    $entry['importe_nuevo'] = round((float) $item['importe_nuevo'], 2);
                }
            } elseif ($id === null && !$eliminar) {
                $errors["componentes.{$i}.importe_nuevo"] = 'Requerido para un componente nuevo';
            }

            $out[] = $entry;
        }
        return $out;
    }

    private static function isDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        // createFromFormat "desborda" fechas inexistentes (2026-02-30 -> 2026-03-02)
        // en vez de fallar: se acepta solo si la fecha se reconstruye idéntica.
        if ($d === false || $d->format('Y-m-d') !== $value) {
            return false;
        }
        $year = (int) $d->format('Y');
        return $year >= 1900 && $year <= 2100;
    }
}
