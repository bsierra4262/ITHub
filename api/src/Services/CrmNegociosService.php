<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Helpers\CuitValidator;
use ITHub\Api\Models\Cliente;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\User;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Negocios ganados en el CRM que todavía no se cargaron acá.
 *
 * No se guarda ninguna copia: "pendiente" es lo que el CRM informa como ganado
 * menos lo que ya tiene un servicio con ese crm_negocio_id. El cliente se
 * reconoce por CUIT.
 */
final class CrmNegociosService
{
    public function __construct(
        private readonly CrmClient $crm,
        private readonly ClienteService $clientes
    ) {
    }

    public function habilitado(): bool
    {
        return $this->crm->habilitado();
    }

    /** @return list<array<string,mixed>> */
    public function pendientes(): array
    {
        $cargados = Servicio::query()->whereNotNull('crm_negocio_id')->pluck('crm_negocio_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        $faltan = array_values(array_filter(
            $this->crm->negociosGanados(),
            static fn (array $n): bool => !isset($cargados[(int) $n['id']])
        ));

        $cuits = array_values(array_unique(array_filter(array_map(self::cuit(...), $faltan))));
        $clientes = Cliente::query()->whereIn('cuit', $cuits)->get(['id', 'razon_social', 'cuit', 'activo'])->keyBy('cuit');

        return array_map(function (array $n) use ($clientes): array {
            $n['cliente'] = $clientes->get((string) self::cuit($n));
            $n['crm_url'] = $this->crm->urlNegocio((int) $n['id']);
            return $n;
        }, $faltan);
    }

    /**
     * Deja listo el cliente de un negocio para cargarlo: el que ya existe con
     * ese CUIT o uno nuevo con los datos del CRM.
     */
    public function prepararCliente(int $negocioId, User $user, ServerRequestInterface $request): Cliente
    {
        $n = $this->crm->negocioGanado($negocioId);
        if ($n === null) {
            throw new NotFoundException('Ese negocio ya no está ganado en el CRM');
        }
        $cuit = self::cuit($n);
        if ($cuit === null) {
            throw new ValidationException(
                'La empresa de este negocio no tiene CUIT en el CRM. Cargalo allá y volvé a intentar.',
                ['cuit' => 'falta en el CRM']
            );
        }

        $cliente = Cliente::withTrashed()->where('cuit', $cuit)->first();
        if ($cliente !== null) {
            if ($cliente->trashed()) {
                throw new ValidationException(
                    "El cliente {$cliente->razon_social} está archivado. Un administrador puede restaurarlo desde Archivados.",
                    ['cliente_id' => 'archivado']
                );
            }
            return $cliente;
        }

        // Lo que no entra en un campo se recorta: se corrige después en la ficha.
        $contacto = (array) ($n['contacto'] ?? []);
        $mail = (string) ($contacto['email'] ?? '');
        return $this->clientes->create([
            'razon_social' => mb_substr((string) $n['empresa']['nombre'], 0, 200),
            'cuit' => $cuit,
            'direccion' => self::corto($n['empresa']['direccion'] ?? null, 255),
            'contacto_envio_factura' => self::corto($contacto['nombre'] ?? null, 150),
            'mail_envio_factura' => filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : null,
            'telefono_contacto_proveedores' => self::corto($contacto['telefono'] ?? null, 50),
        ], $user, $request);
    }

    /** CUIT de la empresa en el formato de `clientes` (XX-XXXXXXXX-X), o null. */
    private static function cuit(array $negocio): ?string
    {
        $cuit = (string) ($negocio['empresa']['cuit'] ?? '');
        return CuitValidator::isValid($cuit) ? CuitValidator::normalize($cuit) : null;
    }

    private static function corto(mixed $v, int $max): ?string
    {
        $v = trim((string) $v);
        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
