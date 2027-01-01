<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Integration;

use ITHub\Api\Exceptions\AppException;
use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\Cliente;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\User;
use ITHub\Api\Services\ClienteService;
use ITHub\Api\Services\CrmClient;
use ITHub\Api\Services\CrmNegociosService;
use ITHub\Api\Services\ServicioService;
use ITHub\Api\Tests\Support\DatabaseTestCase;

/** CRM de mentira: contesta lo que se le cargue y guarda el último pedido. */
final class CrmDePrueba extends CrmClient
{
    /** @var array<int,array<string,mixed>> */
    public array $ganados = [];
    public int $status = 200;
    public string $error = 'firma_invalida';
    /** @var array{0:string,1:list<string>}|null */
    public ?array $ultimo = null;

    protected function pedir(string $url, array $cabeceras): array
    {
        $this->ultimo = [$url, $cabeceras];
        if ($this->status !== 200) {
            return [$this->status, ['ok' => false, 'error' => $this->error]];
        }
        if (preg_match('/\?id=(\d+)$/', $url, $m)) {
            return isset($this->ganados[(int) $m[1]])
                ? [200, ['ok' => true, 'negocios' => [$this->ganados[(int) $m[1]]]]]
                : [404, ['ok' => false, 'error' => 'no_encontrado']];
        }
        return [200, ['ok' => true, 'negocios' => array_values($this->ganados)]];
    }
}

/** Negocios ganados en el CRM: qué falta cargar, el cliente por CUIT y el vínculo. */
final class CrmNegociosTest extends DatabaseTestCase
{
    private CrmDePrueba $crm;
    private CrmNegociosService $negocios;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crm = new CrmDePrueba(['url' => 'https://crm.test/crm', 'api_key' => 'k', 'api_secret' => 's']);
        $this->container->set(CrmClient::class, $this->crm);
        $this->negocios = new CrmNegociosService($this->crm, $this->container->get(ClienteService::class));
        $this->user = User::find($this->crearUsuario());
        $this->crm->ganados = [7 => $this->negocio(7, '20170310897'), 8 => $this->negocio(8, null)];
    }

    /** @return array<string,mixed> */
    private function negocio(int $id, ?string $cuit): array
    {
        return [
            'id' => $id, 'nombre' => "Negocio {$id}", 'descripcion' => null, 'importe' => '1500.00', 'moneda' => 'ARS',
            'ganado_en' => '2026-12-30 10:00:00', 'propietario' => 'Brian',
            'empresa' => ['id' => 3, 'nombre' => 'ACME SA', 'cuit' => $cuit, 'direccion' => 'Mitre 10'],
            'contacto' => ['nombre' => 'Ana', 'email' => 'ana@acme.com', 'telefono' => null],
        ];
    }

    /** @return array<string,mixed> */
    private function alta(int $clienteId, mixed $crmId): array
    {
        return [
            'tipo' => 'mantenimiento', 'cliente_id' => $clienteId, 'nombre' => 'Soporte', 'moneda' => 'ARS',
            'importe_base' => 1500, 'iva_porcentaje' => 21, 'tipo_factura_default' => 'A',
            'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2027-03-01', 'modo_facturacion' => 'mes_calendario',
            'dia_facturacion' => 1, 'crm_negocio_id' => $crmId,
        ];
    }

    private function crear(array $data): Servicio
    {
        return $this->container->get(ServicioService::class)->create($data, $this->user, $this->makeRequest());
    }

    public function testFirmaComoLaVerificaElCrm(): void
    {
        $this->crm->negocioGanado(7);
        [$url, $cab] = $this->crm->ultimo;
        $h = [];
        foreach ($cab as $c) {
            [$k, $v] = explode(': ', $c, 2);
            $h[$k] = $v;
        }
        self::assertSame('https://crm.test/crm/api/v1/negocios-ganados?id=7', $url);
        // Misma fórmula que api_firma_canonica() del CRM, con idempotencia, IP y cuerpo vacíos
        $texto = $h['X-ITH-Timestamp'] . "\n" . 'GET' . "\n" . '/crm/api/v1/negocios-ganados?id=7' . "\n" . '' . "\n" . '' . "\n" . '';
        self::assertSame(hash_hmac('sha256', $texto, 's'), $h['X-ITH-Signature']);
    }

    public function testPreparaElClienteUnaSolaVezYLoReconocePorCuit(): void
    {
        $a = $this->negocios->prepararCliente(7, $this->user, $this->makeRequest());
        self::assertSame('20-17031089-7', $a->cuit);
        self::assertSame('ACME SA', $a->razon_social);
        self::assertSame('ana@acme.com', $a->mail_envio_factura);

        $b = $this->negocios->prepararCliente(7, $this->user, $this->makeRequest());
        self::assertSame($a->id, $b->id);
        self::assertSame(1, Cliente::count());
        self::assertSame($a->id, $this->negocios->pendientes()[0]['cliente']->id);
    }

    public function testSinCuitOSinGanarNoSePuedePreparar(): void
    {
        try {
            $this->negocios->prepararCliente(8, $this->user, $this->makeRequest());
            self::fail('Se esperaba ValidationException');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('cuit', $e->getDetails());
        }
        $this->expectException(NotFoundException::class);
        $this->negocios->prepararCliente(99, $this->user, $this->makeRequest());
    }

    public function testUnClienteArchivadoNoSeDuplica(): void
    {
        Cliente::find($this->crearCliente(['cuit' => '20-17031089-7']))->delete();
        $this->expectException(ValidationException::class);
        $this->negocios->prepararCliente(7, $this->user, $this->makeRequest());
    }

    public function testAlCargarloDejaDeEstarPendienteYNoSeCargaDosVeces(): void
    {
        $cliente = $this->negocios->prepararCliente(7, $this->user, $this->makeRequest());
        self::assertSame([7, 8], array_column($this->negocios->pendientes(), 'id'));

        $s = $this->crear($this->alta($cliente->id, 7));
        self::assertSame(7, $s->crm_negocio_id);
        self::assertSame([8], array_column($this->negocios->pendientes(), 'id'));

        $this->expectException(ValidationException::class);
        $this->crear($this->alta($cliente->id, 7));
    }

    public function testSiSeEliminaVuelveAEstarPendienteYSePuedeCargarDeNuevo(): void
    {
        $cliente = $this->negocios->prepararCliente(7, $this->user, $this->makeRequest());
        $s = $this->crear($this->alta($cliente->id, 7));
        $this->container->get(ServicioService::class)->delete($s->id, $this->user, $this->makeRequest());
        self::assertSame([7, 8], array_column($this->negocios->pendientes(), 'id'));

        $otro = $this->crear($this->alta($cliente->id, 7));
        self::assertSame(7, $otro->crm_negocio_id);
        self::assertNull(Servicio::onlyTrashed()->find($s->id)->crm_negocio_id);
    }

    public function testNoSeVinculaUnNegocioQueNoEstaGanado(): void
    {
        $this->expectException(ValidationException::class);
        $this->crear($this->alta($this->crearCliente(), 99));
    }

    public function testUnServicioAManoNoConsultaElCrm(): void
    {
        $s = $this->crear($this->alta($this->crearCliente(), null));
        self::assertNull($s->crm_negocio_id);
        self::assertNull($this->crm->ultimo);
    }

    public function testSiElCrmNoRespondeSeAvisaYNoSeInventaUnaListaVacia(): void
    {
        $this->crm->status = 401;
        try {
            $this->negocios->pendientes();
            self::fail('Se esperaba AppException');
        } catch (AppException $e) {
            self::assertSame(502, $e->getStatusCode());
            self::assertSame('CRM_NO_DISPONIBLE', $e->getErrorCode());
        }
    }

    public function testConElModuloNegociosApagadoNoHayPendientes(): void
    {
        $this->crm->status = 503;
        $this->crm->error = 'modulo_apagado';
        self::assertSame([], $this->negocios->pendientes());
        self::assertNull($this->crm->negocioGanado(7));
    }

    public function testSinClaveQuedaApagado(): void
    {
        self::assertFalse((new CrmClient(['url' => 'https://crm.test/crm']))->habilitado());
    }
}
