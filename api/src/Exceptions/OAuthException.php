<?php

declare(strict_types=1);

namespace ITHub\Api\Exceptions;

/**
 * Error del servidor de autorización OAuth. Se responde con el formato de la
 * RFC 6749 §5.2: `{"error": "...", "error_description": "..."}`.
 */
final class OAuthException extends \RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $descripcion = '',
        public readonly int $status = 400,
    ) {
        parent::__construct($descripcion !== '' ? $descripcion : $error, $status);
    }
}
