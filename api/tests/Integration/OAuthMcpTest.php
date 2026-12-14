<?php

declare(strict_types=1);

namespace ITHub\Api\Tests\Integration;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Controllers\McpController;
use ITHub\Api\Exceptions\AuthException;
use ITHub\Api\Exceptions\ForbiddenException;
use ITHub\Api\Exceptions\OAuthException;
use ITHub\Api\Models\OauthConexion;
use ITHub\Api\Models\User;
use ITHub\Api\Services\McpTools;
use ITHub\Api\Services\OAuthService;
use ITHub\Api\Tests\Support\DatabaseTestCase;
use Slim\Psr7\Response;

/**
 * Login OAuth del conector MCP (registro, PKCE, códigos de un solo uso, refresh
 * rotativo con detección de reuso, permisos por rol) y el servidor MCP.
 */
final class OAuthMcpTest extends DatabaseTestCase
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private OAuthService $oauth;
    private User $admin;
    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        // Como en producción: sin la excepción de localhost para redirect URIs
        $settings = $this->container->get('settings');
        $settings['app']['is_production'] = true;
        $this->oauth = new OAuthService($settings, $this->container->get(\ITHub\Api\Services\AuditoriaService::class));
        $this->admin = User::find($this->crearUsuario());
        $this->verifier = str_repeat('v', 50);
    }

    private function challenge(): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
    }

    private function registrar(): string
    {
        return $this->oauth->registrarCliente(['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]], '1.2.3.4')['client_id'];
    }

    /** @return array<string,string> */
    private function solicitud(string $clientId): array
    {
        return [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_challenge' => $this->challenge(),
            'code_challenge_method' => 'S256',
            'state' => 'abc',
        ];
    }

    private function codigo(string $clientId, ?User $user = null): string
    {
        $url = $this->oauth->aprobar($this->solicitud($clientId), $user ?? $this->admin, $this->makeRequest());
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        self::assertSame('abc', $q['state']);
        self::assertStringStartsWith(self::REDIRECT . '?', $url);
        return (string) $q['code'];
    }

    /** @return array<string,mixed> */
    private function conectar(string $clientId): array
    {
        return $this->oauth->token([
            'grant_type' => 'authorization_code',
            'code' => $this->codigo($clientId),
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => $this->verifier,
        ], '1.2.3.4');
    }

    private function esperarOAuth(string $error, callable $fn): void
    {
        try {
            $fn();
            self::fail("debía fallar con {$error}");
        } catch (OAuthException $e) {
            self::assertSame($error, $e->error);
        }
    }

    // ------------------------------------------------------------

    public function testElRegistroSoloAceptaLasRedirectDeClaude(): void
    {
        foreach ([
            'https://evil.example/cb',
            'https://claude.ai/api/mcp/auth_callback/../x',
            'https://claude.ai.evil.example/api/mcp/auth_callback',
            'http://localhost:9999/cb',
            'javascript:alert(1)',
        ] as $uri) {
            $this->esperarOAuth('invalid_redirect_uri', fn () => $this->oauth->registrarCliente(['redirect_uris' => [$uri]], '1.1.1.1'));
        }
        $this->esperarOAuth('invalid_redirect_uri', fn () => $this->oauth->registrarCliente([], '1.1.1.1'));

        $r = $this->oauth->registrarCliente(['client_name' => "Cla<b>ude\n", 'redirect_uris' => [self::REDIRECT, 'https://claude.com/api/mcp/auth_callback']], '1.1.1.1');
        self::assertSame('none', $r['token_endpoint_auth_method']);
        self::assertSame('Clabude', $r['client_name']);
        self::assertArrayNotHasKey('client_secret', $r);
    }

    public function testAuthorizeExigePkceS256YLaRedirectRegistrada(): void
    {
        $id = $this->registrar();
        $ok = $this->solicitud($id);

        $this->esperarOAuth('invalid_client', fn () => $this->oauth->validarSolicitud(['client_id' => 'nadie'] + $ok));
        $this->esperarOAuth('invalid_request', fn () => $this->oauth->validarSolicitud(['redirect_uri' => 'https://claude.com/api/mcp/auth_callback'] + $ok));
        $this->esperarOAuth('invalid_request', fn () => $this->oauth->validarSolicitud(['code_challenge_method' => 'plain'] + $ok));
        $this->esperarOAuth('invalid_request', fn () => $this->oauth->validarSolicitud(array_diff_key($ok, ['code_challenge' => 1])));
        $this->esperarOAuth('unsupported_response_type', fn () => $this->oauth->validarSolicitud(['response_type' => 'token'] + $ok));
        $this->esperarOAuth('invalid_target', fn () => $this->oauth->validarSolicitud($ok + ['resource' => 'https://otro.example/mcp']));

        self::assertSame($id, $this->oauth->validarSolicitud($ok + ['resource' => $this->oauth->mcpUrl()])['cliente']->client_id);
        self::assertStringContainsString('/conectar/?', $this->oauth->urlConsentimiento($ok));
        self::assertStringContainsString('error=access_denied', $this->oauth->rechazar($ok));
    }

    public function testSoloLosRolesPermitidosPuedenConectar(): void
    {
        $id = $this->registrar();
        foreach (['cobranzas', 'ventas', 'visualizador'] as $rol) {
            $u = User::find($this->crearUsuario(['rol' => $rol]));
            try {
                $this->oauth->aprobar($this->solicitud($id), $u, $this->makeRequest());
                self::fail("el rol {$rol} no debía poder conectar");
            } catch (ForbiddenException) {
            }
        }
        self::assertSame(0, Capsule::table('oauth_codigos')->count());
    }

    public function testCanjeConPkceYTokensGuardadosComoHash(): void
    {
        $id = $this->registrar();
        $code = $this->codigo($id);
        $base = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $id, 'redirect_uri' => self::REDIRECT];

        $this->esperarOAuth('invalid_grant', fn () => $this->oauth->token($base + ['code_verifier' => str_repeat('x', 50)], '1.1.1.1'));
        $this->esperarOAuth('invalid_grant', fn () => $this->oauth->token(['client_id' => $this->registrar()] + $base + ['code_verifier' => $this->verifier], '1.1.1.1'));
        $this->esperarOAuth('invalid_grant', fn () => $this->oauth->token(['code' => 'inventado'] + $base + ['code_verifier' => $this->verifier], '1.1.1.1'));
        $this->esperarOAuth('unsupported_grant_type', fn () => $this->oauth->token(['grant_type' => 'password'], '1.1.1.1'));

        $t = $this->oauth->token($base + ['code_verifier' => $this->verifier], '1.1.1.1');
        self::assertSame('Bearer', $t['token_type']);
        self::assertSame(3600, $t['expires_in']);

        $fila = (array) Capsule::table('oauth_conexiones')->first();
        self::assertSame(hash('sha256', $t['access_token']), $fila['access_hash']);
        self::assertSame(hash('sha256', $t['refresh_token']), $fila['refresh_hash']);
        self::assertStringNotContainsString($t['access_token'], json_encode($fila));
        self::assertSame(hash('sha256', $code), Capsule::table('oauth_codigos')->value('codigo_hash'));

        [$user, $conexion] = $this->oauth->autenticar($t['access_token'], '9.9.9.9');
        self::assertSame($this->admin->id, $user->id);
        self::assertSame((int) $fila['id'], $conexion->id);
    }

    public function testUnCodigoUsadoDosVecesRevocaLaConexion(): void
    {
        $id = $this->registrar();
        $code = $this->codigo($id);
        $form = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $id, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $this->verifier];

        $t = $this->oauth->token($form, '1.1.1.1');
        $this->esperarOAuth('invalid_grant', fn () => $this->oauth->token($form, '6.6.6.6'));

        $this->expectException(AuthException::class);
        $this->oauth->autenticar($t['access_token'], '1.1.1.1');
    }

    public function testCodigoVencido(): void
    {
        $id = $this->registrar();
        $code = $this->codigo($id);
        Capsule::table('oauth_codigos')->update(['expires_at' => date('Y-m-d H:i:s', time() - 5)]);

        $this->esperarOAuth('invalid_grant', fn () => $this->oauth->token([
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $id,
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $this->verifier,
        ], '1.1.1.1'));
    }

    public function testRefreshRotativoYReuso(): void
    {
        $id = $this->registrar();
        $t1 = $this->conectar($id);

        $t2 = $this->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $t1['refresh_token'], 'client_id' => $id], '1.1.1.1');
        self::assertNotSame($t1['access_token'], $t2['access_token']);
        self::assertNotSame($t1['refresh_token'], $t2['refresh_token']);
        self::assertSame(1, Capsule::table('oauth_conexiones')->count(), 'se rota en la misma conexión');

        try {
            $this->oauth->autenticar($t1['access_token'], '1.1.1.1');
            self::fail('el access anterior no debía servir');
        } catch (AuthException) {
        }
        $this->oauth->autenticar($t2['access_token'], '1.1.1.1');

        // Reuso del refresh ya rotado: se corta toda la conexión
        $this->esperarOAuth('invalid_grant', fn () => $this->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $t1['refresh_token'], 'client_id' => $id], '6.6.6.6'));
        self::assertSame('reuso_refresh', OauthConexion::first()->motivo_revocacion);
        $this->esperarOAuth('invalid_grant', fn () => $this->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $t2['refresh_token'], 'client_id' => $id], '1.1.1.1'));

        $this->expectException(AuthException::class);
        $this->oauth->autenticar($t2['access_token'], '1.1.1.1');
    }

    public function testElTokenDejaDeServirSiElUsuarioPierdeElPermisoOVence(): void
    {
        $id = $this->registrar();
        $t = $this->conectar($id);

        Capsule::table('users')->where('id', $this->admin->id)->update(['rol' => 'ventas']);
        try {
            $this->oauth->autenticar($t['access_token'], '1.1.1.1');
            self::fail('sin rol admin no debía autenticar');
        } catch (AuthException) {
        }
        $this->esperarOAuth('invalid_grant', fn () => $this->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => $id], '1.1.1.1'));

        Capsule::table('users')->where('id', $this->admin->id)->update(['rol' => 'admin']);
        $t = $this->conectar($id);
        Capsule::table('oauth_conexiones')->update(['access_expires_at' => date('Y-m-d H:i:s', time() - 1)]);
        try {
            $this->oauth->autenticar($t['access_token'], '1.1.1.1');
            self::fail('vencido');
        } catch (AuthException $e) {
            self::assertSame('TOKEN_EXPIRED', $e->getErrorCode());
        }

        // Un JWT de la web (o cualquier otra cosa) no es un token del conector
        $this->expectException(AuthException::class);
        $this->oauth->autenticar('eyJhbGciOiJIUzI1NiJ9.e30.x', '1.1.1.1');
    }

    public function testRevocarDesdeLaWebYPorToken(): void
    {
        $id = $this->registrar();
        $t = $this->conectar($id);

        $lista = $this->oauth->conexiones($this->admin);
        self::assertCount(1, $lista);
        self::assertSame('Claude', $lista[0]['aplicacion']);
        self::assertTrue($lista[0]['propia']);

        $otro = User::find($this->crearUsuario(['rol' => 'ventas']));
        self::assertSame([], $this->oauth->conexiones($otro), 'un usuario no admin solo ve las suyas');

        $this->oauth->revocarDesdeWeb($lista[0]['id'], $this->admin, $this->makeRequest());
        self::assertSame([], $this->oauth->conexiones($this->admin));

        $t2 = $this->conectar($id);
        $this->oauth->revocarPorToken($t2['refresh_token']);
        $this->expectException(AuthException::class);
        $this->oauth->autenticar($t2['access_token'], '1.1.1.1');
    }

    // ------------------------------------------------------------
    // Servidor MCP
    // ------------------------------------------------------------

    /** @return array<string,mixed>|null */
    private function rpc(array $mensaje): ?array
    {
        $request = $this->makeRequest('POST', '/api/v1/mcp')
            ->withParsedBody($mensaje)
            ->withAttribute('user', $this->admin);
        $response = (new McpController($this->container))->handle($request, new Response());
        $body = (string) $response->getBody();
        return $body === '' ? null : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testProtocoloMcp(): void
    {
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']]);
        self::assertSame('2025-03-26', $r['result']['protocolVersion']);
        self::assertSame('ithub', $r['result']['serverInfo']['name']);
        self::assertArrayHasKey('tools', $r['result']['capabilities']);

        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']]);
        self::assertSame('2025-06-18', $r['result']['protocolVersion']);

        self::assertNull($this->rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertSame([], $this->rpc(['jsonrpc' => '2.0', 'id' => 'p', 'method' => 'ping'])['result']);
        self::assertSame(-32601, $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'sampling/createMessage'])['error']['code']);
        self::assertSame(-32600, $this->rpc(['id' => 4, 'method' => 'ping'])['error']['code']);
        self::assertSame(-32602, $this->rpc(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'borrar_todo']])['error']['code']);
    }

    public function testLasHerramientasSoloLeenOProponen(): void
    {
        $tools = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'];
        $nombres = array_column($tools, 'name');
        self::assertSame($nombres, array_unique($nombres));

        $escriben = [];
        foreach ($tools as $t) {
            self::assertSame('object', $t['inputSchema']['type'], $t['name']);
            self::assertNotSame('', $t['description']);
            if (($t['annotations']['readOnlyHint'] ?? false) !== true) {
                $escriben[] = $t['name'];
            }
        }
        self::assertSame(['proponer_cobranza', 'retirar_propuesta'], $escriben);

        // Todas las herramientas declaradas están implementadas (ninguna cae en "desconocida")
        $impl = $this->container->get(McpTools::class);
        foreach ($nombres as $n) {
            try {
                $impl->llamar($n, [], $this->admin, $this->makeRequest());
            } catch (\ITHub\Api\Exceptions\NotFoundException $e) {
                self::assertStringNotContainsString('Herramienta desconocida', $e->getMessage(), $n);
            } catch (\ITHub\Api\Exceptions\AppException) {
                // faltan argumentos: está implementada
            } catch (\Illuminate\Database\QueryException) {
                // los indicadores del dashboard usan funciones de MySQL (DATEDIFF): no corren en SQLite
            }
        }
    }

    public function testProponerPorElConectorNoCobraLaFactura(): void
    {
        $clienteId = $this->crearCliente();
        $fid = (int) Capsule::table('facturas_venta')->insertGetId([
            'numero_factura' => 'A-0004-00009001', 'cliente_id' => $clienteId, 'tipo' => 'A', 'cuit' => '30500000007',
            'moneda' => 'ARS', 'importe_sin_iva' => 100, 'importe_con_iva' => 121, 'importe_total_pesos' => 121,
            'fecha_factura' => $this->fecha(-30), 'vencimiento' => $this->fecha(-1), 'estado' => 'vencida',
            'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);

        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'proponer_cobranza',
            'arguments' => ['propuestas' => [
                ['factura_id' => $fid, 'disposicion' => 'pago_verificado', 'criterio' => 'Transferencia por el total.',
                    'movimiento' => ['fecha' => '2026-12-01', 'importe' => 121, 'texto' => 'TRANSF CLIENTE', 'banco' => 'Galicia']],
                ['factura_id' => 999999, 'disposicion' => 'sigue_impago', 'criterio' => 'x'],
            ]],
        ]]);
        self::assertFalse($r['result']['isError']);
        $datos = json_decode($r['result']['content'][0]['text'], true);
        self::assertSame(1, $datos['creadas']);
        self::assertSame(1, $datos['rechazadas']);

        $f = (array) Capsule::table('facturas_venta')->find($fid);
        self::assertSame(0, (int) $f['check_cobranza']);
        self::assertEquals(0, $f['total_cobrado']);
        self::assertSame('claude', Capsule::table('cobranza_propuestas')->value('origen'));

        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'cobranza_pendientes', 'arguments' => []]]);
        $datos = json_decode($r['result']['content'][0]['text'], true);
        self::assertSame(1, $datos['cantidad']);
        self::assertSame('pago_verificado', $datos['facturas'][0]['propuestas'][0]['disposicion']);

        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'ver_factura', 'arguments' => ['numero_factura' => 'A-0004-00009001']]]);
        self::assertFalse($r['result']['isError']);
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'ver_factura', 'arguments' => []]]);
        self::assertTrue($r['result']['isError']);
    }
}
