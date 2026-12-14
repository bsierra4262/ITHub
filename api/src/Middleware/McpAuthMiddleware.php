<?php

declare(strict_types=1);

namespace ITHub\Api\Middleware;

use ITHub\Api\Exceptions\AuthException;
use ITHub\Api\Services\OAuthService;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Autenticación del endpoint /mcp: access token OAuth del conector (opaco).
 *
 * No acepta el JWT de la web, y el JWT middleware no acepta estos tokens: son
 * dos credenciales separadas. Sin token válido responde 401 con el header
 * WWW-Authenticate que indica dónde están los metadatos OAuth (RFC 9728), que es
 * lo que le dice a Claude cómo iniciar el login.
 */
final class McpAuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Eloquent tiene que estar levantado antes de buscar el token
        $this->container->get(\Illuminate\Database\Capsule\Manager::class);
        /** @var OAuthService $oauth */
        $oauth = $this->container->get(OAuthService::class);

        $auth = $request->getHeaderLine('Authorization');
        if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) !== 1) {
            return $this->noAutorizado($oauth, null);
        }

        try {
            [$user, $conexion] = $oauth->autenticar(
                $m[1],
                (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '0.0.0.0'),
            );
        } catch (AuthException $e) {
            return $this->noAutorizado($oauth, $e->getMessage());
        }

        return $handler->handle(
            $request
                ->withAttribute('user', $user)
                ->withAttribute('user_id', $user->id)
                ->withAttribute('user_rol', $user->rol)
                ->withAttribute('oauth_conexion', $conexion),
        );
    }

    private function noAutorizado(OAuthService $oauth, ?string $motivo): ResponseInterface
    {
        $header = sprintf('Bearer realm="ITHub", resource_metadata="%s"', $oauth->resourceMetadataUrl());
        if ($motivo !== null) {
            $header .= ', error="invalid_token", error_description="' . addcslashes($motivo, '"\\') . '"';
        }

        $response = $this->responseFactory->createResponse(401);
        $response->getBody()->write(json_encode([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32001, 'message' => $motivo ?? 'Autenticación requerida'],
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withHeader('WWW-Authenticate', $header)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }
}
