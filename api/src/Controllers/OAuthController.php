<?php

declare(strict_types=1);

namespace ITHub\Api\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\OAuthException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\User;
use ITHub\Api\Services\OAuthService;
use ITHub\Api\Support\ResponseFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Login OAuth del conector MCP (Claude).
 *
 * Rutas públicas (las llama Claude): metadatos, registro, authorize, token, revoke.
 * Rutas con sesión de la web: ver la solicitud, aprobarla / cancelarla, listar y
 * revocar conexiones.
 */
final class OAuthController
{
    private readonly OAuthService $oauth;

    public function __construct(private readonly ContainerInterface $container)
    {
        $this->container->get(Capsule::class);
        $this->oauth = $this->container->get(OAuthService::class);
    }

    // ------------------------------------------------------------
    // Públicas
    // ------------------------------------------------------------

    public function resourceMetadata(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return self::plano($response, $this->oauth->resourceMetadata(), 200, true);
    }

    public function serverMetadata(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return self::plano($response, $this->oauth->serverMetadata(), 200, true);
    }

    public function register(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $r = $this->oauth->registrarCliente((array) $request->getParsedBody(), self::ip($request));
            return self::plano($response, $r, 201);
        } catch (OAuthException $e) {
            return self::error($response, $e);
        }
    }

    /**
     * Inicio del flujo: valida la solicitud y manda al navegador a la pantalla de
     * consentimiento de la web (que pide el login de ITHub si hace falta).
     */
    public function authorize(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $url = $this->oauth->urlConsentimiento($request->getQueryParams());
        } catch (OAuthException $e) {
            // Cliente o redirect inválidos: no se redirige a ningún lado
            $html = '<!doctype html><html lang="es"><meta charset="utf-8"><title>ITHub</title>'
                . '<body style="font-family:sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem">'
                . '<h1 style="font-size:1.25rem">No se pudo iniciar la conexión</h1><p>'
                . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</p></body></html>';
            $response->getBody()->write($html);
            return $response->withStatus(400)
                ->withHeader('Content-Type', 'text/html; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store');
        }

        return $response->withStatus(302)
            ->withHeader('Location', $url)
            ->withHeader('Cache-Control', 'no-store');
    }

    public function token(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $r = $this->oauth->token((array) $request->getParsedBody(), self::ip($request));
            return self::plano($response, $r);
        } catch (OAuthException $e) {
            return self::error($response, $e);
        }
    }

    public function revoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $this->oauth->revocarPorToken(is_string($body['token'] ?? null) ? $body['token'] : '');
        return self::plano($response, new \stdClass());
    }

    // ------------------------------------------------------------
    // Con sesión de la web (JWT)
    // ------------------------------------------------------------

    /** Datos de la solicitud para la pantalla de consentimiento. */
    public function solicitud(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $s = $this->validar($request->getQueryParams());

        return ResponseFactory::json($response, [
            'aplicacion' => $s['cliente']->nombre,
            'destino' => (string) parse_url($s['redirect_uri'], PHP_URL_HOST),
            'puede_conectar' => $this->oauth->puedeConectar($user),
            'usuario' => trim($user->nombre . ' ' . $user->apellido),
            'permisos' => [
                'Consultar clientes, negocios, facturas, próximas a facturar y estadísticas',
                'Leer los movimientos de los extractos bancarios cargados',
                'Dejar propuestas de cobranza para que las revise una persona',
            ],
            'no_puede' => [
                'Marcar facturas como cobradas',
                'Crear, editar o anular facturas, clientes o negocios',
            ],
        ]);
    }

    /** El usuario aprueba o cancela. Devuelve la URL a la que hay que volver. */
    public function consentir(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $params = is_array($body['solicitud'] ?? null) ? $body['solicitud'] : [];
        $decision = $body['decision'] ?? null;

        if (!in_array($decision, ['permitir', 'cancelar'], true)) {
            throw new ValidationException('Decisión inválida', ['decision' => 'permitir o cancelar']);
        }
        $this->validar($params);

        $url = $decision === 'permitir'
            ? $this->oauth->aprobar($params, $user, $request)
            : $this->oauth->rechazar($params);

        return ResponseFactory::json($response, ['redirect_to' => $url]);
    }

    public function conexiones(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        return ResponseFactory::json($response, [
            'conexiones' => $this->oauth->conexiones($user),
            'url_conector' => $this->oauth->mcpUrl(),
            'puede_conectar' => $this->oauth->puedeConectar($user),
        ]);
    }

    public function revocarConexion(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $this->oauth->revocarDesdeWeb((int) $args['id'], $user, $request);
        return ResponseFactory::noContent($response);
    }

    // ------------------------------------------------------------

    /**
     * @param array<string,mixed> $params
     * @return array{cliente: \ITHub\Api\Models\OauthCliente, redirect_uri: string, state: ?string, code_challenge: string}
     */
    private function validar(array $params): array
    {
        try {
            return $this->oauth->validarSolicitud($params);
        } catch (OAuthException $e) {
            throw new ValidationException($e->getMessage(), ['oauth' => $e->error]);
        }
    }

    private static function error(ResponseInterface $response, OAuthException $e): ResponseInterface
    {
        return self::plano($response, [
            'error' => $e->error,
            'error_description' => $e->getMessage(),
        ], $e->status);
    }

    /** JSON sin el envoltorio `{data: ...}` de la API: lo exigen las RFC de OAuth. */
    private static function plano(ResponseInterface $response, mixed $data, int $status = 200, bool $cacheable = false): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $response->withStatus($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', $cacheable ? 'public, max-age=300' : 'no-store')
            ->withHeader('Pragma', 'no-cache');
    }

    private static function ip(ServerRequestInterface $request): string
    {
        return (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '0.0.0.0');
    }
}
