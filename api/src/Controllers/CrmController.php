<?php

declare(strict_types=1);

namespace ITHub\Api\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Models\User;
use ITHub\Api\Services\CrmNegociosService;
use ITHub\Api\Support\ResponseFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Negocios ganados en el CRM, pendientes de cargar (admin + ventas). */
final class CrmController
{
    private readonly CrmNegociosService $service;

    public function __construct(private readonly ContainerInterface $container)
    {
        $this->container->get(Capsule::class);
        $this->service = $this->container->get(CrmNegociosService::class);
    }

    public function pendientes(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $habilitado = $this->service->habilitado();
        return ResponseFactory::json($response, $habilitado ? $this->service->pendientes() : [], 200, [
            'habilitado' => $habilitado,
        ]);
    }

    public function prepararCliente(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var User $user */
        $user = $request->getAttribute('user');
        return ResponseFactory::json($response, $this->service->prepararCliente((int) $args['id'], $user, $request));
    }
}
