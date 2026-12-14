<?php

declare(strict_types=1);

namespace ITHub\Api\Helpers;

/**
 * Campos de email que admiten varios destinatarios separados por `;` o `,`
 * (mail de envío de factura, mail de gestión de cobranza).
 */
final class EmailList
{
    /** Largo máximo del campo completo (columna varchar(500)). */
    public const MAX_LENGTH = 500;

    /**
     * Separa la lista en direcciones (sin validar), sin vacíos ni repetidos.
     *
     * @return string[]
     */
    public static function parse(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $partes = preg_split('/[;,]+/', $raw) ?: [];
        $out = [];
        foreach ($partes as $p) {
            $p = trim($p);
            if ($p !== '' && !in_array(strtolower($p), array_map('strtolower', $out), true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** true si hay al menos una dirección y todas son emails válidos. */
    public static function isValid(?string $raw): bool
    {
        $partes = self::parse($raw);
        if ($partes === []) {
            return false;
        }
        foreach ($partes as $p) {
            if (filter_var($p, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }
        }
        return true;
    }

    /** Forma canónica para guardar: "a@x.com; b@y.com". */
    public static function normalize(?string $raw): ?string
    {
        $partes = self::parse($raw);
        return $partes === [] ? null : implode('; ', $partes);
    }

    /**
     * Solo las direcciones válidas de una o varias listas (para armar destinatarios).
     *
     * @param array<int, string|null> $listas
     * @return string[]
     */
    public static function validos(array $listas): array
    {
        $out = [];
        foreach ($listas as $raw) {
            foreach (self::parse($raw) as $p) {
                if (filter_var($p, FILTER_VALIDATE_EMAIL) !== false
                    && !in_array(strtolower($p), array_map('strtolower', $out), true)) {
                    $out[] = $p;
                }
            }
        }
        return $out;
    }
}
