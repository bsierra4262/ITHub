<?php

declare(strict_types=1);

namespace ITHub\Api\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Models\Auditoria;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioCuota;
use ITHub\Api\Models\User;
use ITHub\Api\Repositories\FacturaRepository;
use ITHub\Api\Services\CuotasProximas;
use ITHub\Api\Services\FacturaService;
use ITHub\Api\Services\PreferenciasFacturacion;
use ITHub\Api\Support\ResponseFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class FacturasController
{
    private readonly FacturaRepository $repo;
    private readonly FacturaService $service;

    public function __construct(private readonly ContainerInterface $container)
    {
        $this->container->get(Capsule::class);
        $this->repo = $this->container->get(FacturaRepository::class);
        $this->service = $this->container->get(FacturaService::class);
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $params = $request->getQueryParams();
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($params['per_page'] ?? 25)));

        $paginator = $this->repo->paginate($params, $page, $perPage);

        return ResponseFactory::json($response, $paginator->items(), 200, [
            'page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'total_pages' => $paginator->lastPage(),
        ]);
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $factura = $this->repo->findById((int) $args['id']);
        if ($factura === null) {
            throw new NotFoundException('Factura no encontrada');
        }
        // Desglose por componente (vacío si la factura no salió de un servicio con componentes)
        $factura->load('componentes');
        return ResponseFactory::json($response, $factura);
    }

    public function historial(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];
        if ($this->repo->findById($id) === null) {
            throw new NotFoundException('Factura no encontrada');
        }
        $events = Auditoria::where('entidad', 'factura')
            ->where('entidad_id', $id)
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        return ResponseFactory::json($response, $events);
    }

    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $factura = $this->service->create($body, $user, $request);
        return ResponseFactory::json($response, $factura, 201);
    }

    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $factura = $this->service->update((int) $args['id'], $body, $user, $request);
        return ResponseFactory::json($response, $factura);
    }

    public function checkCobranza(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $factura = $this->service->toggleCheckCobranza((int) $args['id'], $user, $request);
        return ResponseFactory::json($response, $factura);
    }

    public function marcarEnviada(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $files = $request->getUploadedFiles();
        $pdf = $files['archivo'] ?? null;
        $factura = $this->service->marcarEnviada((int) $args['id'], $body, $pdf, $user, $request);
        return ResponseFactory::json($response, $factura);
    }

    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        $this->service->delete((int) $args['id'], $user, $request);
        return ResponseFactory::noContent($response);
    }

    /**
     * GET /cuotas-facturables?cliente_id=N
     *
     * Devuelve cuotas pendientes de servicios activos, filtradas opcionalmente
     * por cliente. Usado por /facturas/nueva para que el usuario elija cuota
     * cuando hace alta manual.
     */
    public function cuotasFacturables(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $params = $request->getQueryParams();
        $clienteId = isset($params['cliente_id']) && $params['cliente_id'] !== ''
            ? (int) $params['cliente_id']
            : null;

        $q = ServicioCuota::query()
            ->with(['servicio:id,nombre,cliente_id,tipo,moneda,iva_porcentaje,template_factura', 'servicio.cliente:id,razon_social,cuit', 'servicio.componentes'])
            ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
            ->whereHas('servicio', function ($s) use ($clienteId): void {
                $s->where('estado', Servicio::ESTADO_ACTIVO)
                  ->whereNull('deleted_at');
                if ($clienteId !== null) {
                    $s->where('cliente_id', $clienteId);
                }
            })
            ->orderBy('fecha_prevista', 'asc')
            ->limit(500)
            ->get();

        return ResponseFactory::json($response, $q);
    }

    /**
     * Próximas a facturar: cuotas pendientes de servicios activos cuya fecha
     * prevista ya llegó o cae dentro de los próximos `dias` (default 45, máx 365).
     * Cada cuota trae su modo de facturación y sus avisos efectivos, con el
     * nivel del que salen (cuota / servicio / global / componentes).
     */
    public function cuotasProximas(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $params = $request->getQueryParams();
        $dias = isset($params['dias']) && is_numeric($params['dias']) ? max(0, min(365, (int) $params['dias'])) : 45;
        $clienteId = isset($params['cliente_id']) && $params['cliente_id'] !== '' ? (int) $params['cliente_id'] : null;
        $r = CuotasProximas::listar($dias, $clienteId);
        $items = $r['items'];
        $hasta = $r['hasta'];
        $globales = $r['globales'];

        return ResponseFactory::json($response, $items, 200, [
            'dias' => $dias,
            'hasta' => $hasta,
            'globales' => $globales,
        ]);
    }

    /** Preferencias globales de facturación y avisos (para mostrar qué hereda cada servicio). */
    public function preferenciasFacturacion(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return ResponseFactory::json($response, PreferenciasFacturacion::globales());
    }
}
