<?php

declare(strict_types=1);

namespace ITHub\Api\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\CobranzaPropuesta;
use ITHub\Api\Models\User;
use ITHub\Api\Services\CobranzaService;
use ITHub\Api\Services\ExtractoService;
use ITHub\Api\Support\ResponseFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Gestión de cobranza asistida: extractos bancarios y propuestas de cobro.
 * Todas las rutas son para admin + cobranzas (ver Routes).
 */
final class CobranzaController
{
    private readonly CobranzaService $cobranza;
    private readonly ExtractoService $extractos;

    public function __construct(private readonly ContainerInterface $container)
    {
        $this->container->get(Capsule::class);
        $this->cobranza = $this->container->get(CobranzaService::class);
        $this->extractos = $this->container->get(ExtractoService::class);
    }

    // ------------------------------------------------------------
    // Facturas pendientes y propuestas
    // ------------------------------------------------------------

    public function pendientes(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return ResponseFactory::json($response, $this->cobranza->pendientes($request->getQueryParams()));
    }

    public function factura(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return ResponseFactory::json($response, $this->cobranza->detalleFactura((int) $args['id']));
    }

    public function movimientos(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $r = $this->cobranza->movimientos($request->getQueryParams());
        return ResponseFactory::json($response, $r['items'], 200, [
            'page' => $r['page'],
            'per_page' => $r['per_page'],
            'total' => $r['total'],
        ]);
    }

    public function proponer(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $propuesta = $this->cobranza->proponer(
            (array) $request->getParsedBody(),
            $user,
            CobranzaPropuesta::ORIGEN_MANUAL,
            $request,
        );
        return ResponseFactory::json($response, $this->cobranza->presentarPropuesta($propuesta), 201);
    }

    public function confirmar(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $r = $this->cobranza->confirmar((int) $args['id'], (array) $request->getParsedBody(), $user, $request);
        return ResponseFactory::json($response, $r);
    }

    public function descartar(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $propuesta = $this->cobranza->descartar(
            (int) $args['id'],
            isset($body['nota_revision']) ? (string) $body['nota_revision'] : null,
            $user,
            $request,
        );
        return ResponseFactory::json($response, $this->cobranza->presentarPropuesta($propuesta));
    }

    // ------------------------------------------------------------
    // Extractos
    // ------------------------------------------------------------

    public function extractos(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return ResponseFactory::json($response, $this->extractos->listar());
    }

    public function extracto(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return ResponseFactory::json($response, $this->extractos->buscar((int) $args['id']));
    }

    public function extractoLineas(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $lineas = $this->extractos->lineas((int) $args['id'], $request->getQueryParams());
        return ResponseFactory::json($response, $lineas);
    }

    /** PDF del extracto, para el visor de la pantalla de cobranza. */
    public function extractoArchivo(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $extracto = $this->extractos->buscar((int) $args['id']);
        $response->getBody()->write($this->extractos->contenido($extracto));

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="extracto-' . $extracto->id . '.pdf"')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * Sube un extracto. Multipart:
     *  - archivo: el PDF
     *  - banco, cuenta, periodo_desde, periodo_hasta, paginas, observaciones
     *  - lineas: JSON con los renglones leídos por el navegador
     */
    public function subirExtracto(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');

        $files = $request->getUploadedFiles();
        $upload = $files['archivo'] ?? null;
        if (!$upload instanceof UploadedFileInterface) {
            throw new ValidationException('Campo `archivo` requerido (multipart)', ['archivo' => 'requerido']);
        }
        if ($upload->getError() !== UPLOAD_ERR_OK) {
            throw new ValidationException('Error al subir el archivo', ['archivo' => 'upload_error_' . $upload->getError()]);
        }

        $body = (array) $request->getParsedBody();
        try {
            $lineas = json_decode((string) ($body['lineas'] ?? ''), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $lineas = null;
        }
        if (!is_array($lineas)) {
            throw new ValidationException('Campo `lineas` inválido', ['lineas' => 'debe ser un JSON con los renglones del PDF']);
        }

        $extracto = $this->extractos->subir(
            $body,
            $upload->getStream()->getContents(),
            $upload->getClientFilename() ?? 'extracto.pdf',
            $lineas,
            $user,
            $request,
        );

        return ResponseFactory::json($response, $extracto, 201);
    }

    /** Propone banco, cuenta y período de un PDF antes de cargarlo. No guarda nada. */
    public function analizarExtracto(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        if (!is_array($body['lineas'] ?? null)) {
            throw new ValidationException('Campo `lineas` inválido', ['lineas' => 'debe ser la lista de renglones del PDF']);
        }

        return ResponseFactory::json($response, $this->extractos->analizar(
            $body['lineas'],
            (string) ($body['nombre_archivo'] ?? ''),
            isset($body['sha256']) ? strtolower((string) $body['sha256']) : null,
        ));
    }

    public function eliminarExtracto(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $this->extractos->eliminar((int) $args['id'], $user, $request);
        return ResponseFactory::noContent($response);
    }
}
