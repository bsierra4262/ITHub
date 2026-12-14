<?php

declare(strict_types=1);

namespace ITHub\Api\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Descubrimiento OAuth del conector MCP.
 *
 * Los clientes buscan los metadatos en rutas `/.well-known/...` que quedan
 * FUERA del base path `/api/v1` (RFC 8414 y RFC 9728 insertan el well-known en
 * la raíz del host). Este middleware corre antes del routing y las reescribe a
 * las rutas internas, aceptando todas las variantes que prueban los clientes:
 *
 *   /.well-known/oauth-protected-resource[/api/v1/mcp]
 *   /.well-known/oauth-authorization-server[/api/v1]
 *   /.well-known/openid-configuration[/api/v1]
 *   /api/v1/.well-known/...                      (variante con el path adelante)
 */
final class WellKnownMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        if (str_contains($path, '/.well-known/')) {
            $destino = null;
            if (str_contains($path, '/.well-known/oauth-protected-resource')) {
                $destino = '/api/v1/oauth/resource-metadata';
            } elseif (str_contains($path, '/.well-known/oauth-authorization-server')
                || str_contains($path, '/.well-known/openid-configuration')) {
                $destino = '/api/v1/oauth/server-metadata';
            }
            if ($destino !== null && $request->getMethod() === 'GET') {
                $request = $request->withUri($request->getUri()->withPath($destino));
            }
        }

        return $handler->handle($request);
    }
}
