<?php

declare(strict_types=1);

namespace ITHub\Api\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\AppException;
use ITHub\Api\Models\User;
use ITHub\Api\Services\McpTools;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Servidor MCP (Model Context Protocol) sobre "Streamable HTTP", sin estado:
 * cada POST trae un mensaje JSON-RPC y se responde con JSON. No hay sesiones ni
 * streams (GET devuelve 405), que es lo que permite correrlo en hosting PHP
 * compartido.
 *
 * Implementa: initialize, ping, tools/list, tools/call y las notificaciones.
 */
final class McpController
{
    private const VERSIONES = ['2025-06-18', '2025-03-26', '2024-11-05'];
    private const VERSION_SERVIDOR = '1.0.0';

    private readonly McpTools $tools;
    private readonly LoggerInterface $logger;

    public function __construct(private readonly ContainerInterface $container)
    {
        $this->container->get(Capsule::class);
        $this->tools = $this->container->get(McpTools::class);
        $this->logger = $this->container->get(LoggerInterface::class);
    }

    public function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || $body === []) {
            return self::json($response, self::error(null, -32700, 'JSON inválido'), 400);
        }

        // Lote (solo en versiones viejas del protocolo)
        if (array_is_list($body)) {
            if (count($body) > 20) {
                return self::json($response, self::error(null, -32600, 'Lote demasiado grande'), 400);
            }
            $respuestas = [];
            foreach ($body as $mensaje) {
                $r = is_array($mensaje) ? $this->procesar($mensaje, $request) : self::error(null, -32600, 'Mensaje inválido');
                if ($r !== null) {
                    $respuestas[] = $r;
                }
            }
            return $respuestas === [] ? $response->withStatus(202) : self::json($response, $respuestas);
        }

        $r = $this->procesar($body, $request);
        // Notificaciones y respuestas del cliente: 202 sin cuerpo
        return $r === null ? $response->withStatus(202) : self::json($response, $r);
    }

    /** GET / DELETE: este servidor no ofrece stream ni sesiones. */
    public function metodoNoPermitido(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return self::json($response, self::error(null, -32000, 'Método no permitido: usar POST'), 405)
            ->withHeader('Allow', 'POST');
    }

    /**
     * @param array<string,mixed> $m
     * @return array<string,mixed>|null null = no hay nada que responder
     */
    private function procesar(array $m, ServerRequestInterface $request): ?array
    {
        $tieneId = array_key_exists('id', $m) && (is_string($m['id']) || is_int($m['id']));
        $id = $tieneId ? $m['id'] : null;
        $metodo = $m['method'] ?? null;

        if (($m['jsonrpc'] ?? null) !== '2.0') {
            return self::error($id, -32600, 'Se esperaba jsonrpc 2.0');
        }
        if (!is_string($metodo)) {
            // Respuesta del cliente a algo que este servidor nunca pide: se ignora
            return null;
        }
        if (!$tieneId) {
            // Notificación (notifications/initialized, cancelled, ...): nada que responder
            return null;
        }

        $params = is_array($m['params'] ?? null) ? $m['params'] : [];

        try {
            $resultado = match ($metodo) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => McpTools::definiciones()],
                'tools/call' => $this->llamarHerramienta($params, $request),
                // Capacidades que no se ofrecen: listas vacías en vez de error, por compatibilidad
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'prompts/list' => ['prompts' => []],
                default => null,
            };
        } catch (\InvalidArgumentException $e) {
            return self::error($id, -32602, $e->getMessage());
        }

        if ($resultado === null) {
            return self::error($id, -32601, 'Método no soportado: ' . mb_substr($metodo, 0, 60));
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $resultado];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function initialize(array $params): array
    {
        $pedida = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
        return [
            'protocolVersion' => in_array($pedida, self::VERSIONES, true) ? $pedida : self::VERSIONES[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'ithub', 'title' => 'ITHub', 'version' => self::VERSION_SERVIDOR],
            'instructions' => McpTools::instrucciones(),
        ];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function llamarHerramienta(array $params, ServerRequestInterface $request): array
    {
        $nombre = $params['name'] ?? null;
        if (!is_string($nombre) || !in_array($nombre, array_column(McpTools::definiciones(), 'name'), true)) {
            throw new \InvalidArgumentException('Herramienta desconocida');
        }
        $args = $params['arguments'] ?? [];
        if (!is_array($args)) {
            throw new \InvalidArgumentException('`arguments` debe ser un objeto');
        }

        /** @var User $user */
        $user = $request->getAttribute('user');
        $inicio = microtime(true);

        try {
            $datos = $this->tools->llamar($nombre, $args, $user, $request);
            $error = false;
        } catch (AppException $e) {
            // Errores de negocio: se le devuelven a Claude como resultado con isError,
            // para que pueda corregir y reintentar
            $datos = ['error' => $e->getMessage()] + ($e->getDetails() !== [] ? ['detalle' => $e->getDetails()] : []);
            $error = true;
        } catch (\Throwable $e) {
            $this->logger->error('mcp.tool.error', ['tool' => $nombre, 'error' => $e->getMessage(), 'user_id' => $user->id]);
            $datos = ['error' => 'Error interno al ejecutar la herramienta'];
            $error = true;
        }

        $this->logger->info('mcp.tool', [
            'tool' => $nombre,
            'user_id' => $user->id,
            'ok' => !$error,
            'ms' => (int) round((microtime(true) - $inicio) * 1000),
        ]);

        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ]],
            'isError' => $error,
        ];
    }

    /** @return array<string,mixed> */
    private static function error(string|int|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private static function json(ResponseInterface $response, mixed $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $response->withStatus($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }
}
