<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\AuthException;
use ITHub\Api\Exceptions\ForbiddenException;
use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Exceptions\OAuthException;
use ITHub\Api\Models\Auditoria;
use ITHub\Api\Models\OauthCliente;
use ITHub\Api\Models\OauthCodigo;
use ITHub\Api\Models\OauthConexion;
use ITHub\Api\Models\User;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Servidor de autorización OAuth 2.1 mínimo para el conector MCP de Claude.
 *
 * Flujo: authorization code + PKCE (S256), clientes públicos registrados por
 * Dynamic Client Registration (RFC 7591), refresh tokens rotativos con detección
 * de reuso.
 *
 * Decisiones de seguridad:
 *  - Solo se aceptan redirect URIs de una lista cerrada (las de Claude). Un
 *    cliente registrado con otra URI se rechaza, así que el registro abierto no
 *    sirve para robar códigos.
 *  - PKCE S256 obligatorio. No hay client_secret (clientes públicos).
 *  - Códigos de un solo uso, vida corta; si un código se presenta dos veces se
 *    revoca la conexión que se había emitido con él.
 *  - De los tokens se guarda solo el hash sha256. Son opacos (no JWT): no
 *    comparten nada con el login de la web.
 *  - En cada uso se revalida que el usuario siga activo y con un rol permitido.
 */
final class OAuthService
{
    public const SCOPE = 'ithub';
    private const MAX_CLIENTES = 300;

    /** @var string[] */
    private readonly array $redirectUris;
    /** @var string[] */
    private readonly array $roles;
    private readonly int $accessTtl;
    private readonly int $refreshTtl;
    private readonly int $codeTtl;
    private readonly bool $permitirLocalhost;
    private readonly string $apiUrl;
    private readonly string $frontendUrl;

    /**
     * @param array<string,mixed> $settings settings completos de la app
     */
    public function __construct(array $settings, private readonly AuditoriaService $audit)
    {
        $mcp = $settings['mcp'] ?? [];
        $this->redirectUris = array_values(array_filter((array) ($mcp['redirect_uris'] ?? [])));
        $this->roles = (array) ($mcp['roles'] ?? [User::ROL_ADMIN]);
        $this->accessTtl = (int) ($mcp['access_ttl'] ?? 3600);
        $this->refreshTtl = (int) ($mcp['refresh_ttl'] ?? 30 * 86400);
        $this->codeTtl = (int) ($mcp['code_ttl'] ?? 120);
        $this->permitirLocalhost = !($settings['app']['is_production'] ?? true);
        $this->apiUrl = rtrim((string) $settings['app']['url'], '/') . '/api/v1';
        $this->frontendUrl = rtrim((string) $settings['app']['frontend_url'], '/');
    }

    // ------------------------------------------------------------
    // Metadatos (descubrimiento)
    // ------------------------------------------------------------

    public function mcpUrl(): string
    {
        return $this->apiUrl . '/mcp';
    }

    public function issuer(): string
    {
        return $this->apiUrl;
    }

    /** URL de los metadatos del recurso protegido (va en WWW-Authenticate). */
    public function resourceMetadataUrl(): string
    {
        return $this->apiUrl . '/.well-known/oauth-protected-resource';
    }

    /** RFC 9728 */
    public function resourceMetadata(): array
    {
        return [
            'resource' => $this->mcpUrl(),
            'authorization_servers' => [$this->issuer()],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'ITHub',
        ];
    }

    /** RFC 8414 */
    public function serverMetadata(): array
    {
        return [
            'issuer' => $this->issuer(),
            'authorization_endpoint' => $this->apiUrl . '/oauth/authorize',
            'token_endpoint' => $this->apiUrl . '/oauth/token',
            'registration_endpoint' => $this->apiUrl . '/oauth/register',
            'revocation_endpoint' => $this->apiUrl . '/oauth/revoke',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [self::SCOPE],
        ];
    }

    // ------------------------------------------------------------
    // Registro dinámico de clientes (RFC 7591)
    // ------------------------------------------------------------

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function registrarCliente(array $body, string $ip): array
    {
        $uris = $body['redirect_uris'] ?? null;
        if (!is_array($uris) || $uris === [] || count($uris) > 5) {
            throw new OAuthException('invalid_redirect_uri', 'redirect_uris es obligatorio (hasta 5)');
        }
        $limpias = [];
        foreach ($uris as $u) {
            if (!is_string($u) || !$this->redirectPermitida($u)) {
                throw new OAuthException('invalid_redirect_uri', 'Este servidor solo acepta las redirect URIs de Claude');
            }
            $limpias[] = $u;
        }

        $metodo = $body['token_endpoint_auth_method'] ?? 'none';
        if (!is_string($metodo)) {
            throw new OAuthException('invalid_client_metadata', 'token_endpoint_auth_method inválido');
        }

        $nombre = is_string($body['client_name'] ?? null) ? $body['client_name'] : 'Cliente MCP';
        $nombre = trim((string) preg_replace('/[\x00-\x1F\x7F<>]/u', '', $nombre));
        $nombre = $nombre === '' ? 'Cliente MCP' : mb_substr($nombre, 0, 120);

        $this->limpiar();
        if (OauthCliente::query()->count() >= self::MAX_CLIENTES) {
            throw new OAuthException('temporarily_unavailable', 'Demasiados clientes registrados', 503);
        }

        $cliente = OauthCliente::create([
            'client_id' => 'mcp_' . bin2hex(random_bytes(16)),
            'nombre' => $nombre,
            'redirect_uris' => array_values(array_unique($limpias)),
            'created_ip' => $ip,
        ]);

        return [
            'client_id' => $cliente->client_id,
            'client_id_issued_at' => time(),
            'client_name' => $cliente->nombre,
            'redirect_uris' => $cliente->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => self::SCOPE,
        ];
    }

    // ------------------------------------------------------------
    // Autorización
    // ------------------------------------------------------------

    /**
     * Valida los parámetros de /authorize. Si el cliente o la redirect URI no son
     * válidos NO se redirige a ningún lado (se muestra el error).
     *
     * @param array<string,mixed> $q
     * @return array{cliente: OauthCliente, redirect_uri: string, state: ?string, code_challenge: string}
     */
    public function validarSolicitud(array $q): array
    {
        $clientId = is_string($q['client_id'] ?? null) ? $q['client_id'] : '';
        $cliente = $clientId !== '' ? OauthCliente::query()->where('client_id', $clientId)->first() : null;
        if ($cliente === null) {
            throw new OAuthException('invalid_client', 'Aplicación desconocida. Volvé a agregar el conector en Claude.', 400);
        }

        $redirect = is_string($q['redirect_uri'] ?? null) ? $q['redirect_uri'] : '';
        if ($redirect === '' || !in_array($redirect, (array) $cliente->redirect_uris, true) || !$this->redirectPermitida($redirect)) {
            throw new OAuthException('invalid_request', 'redirect_uri no coincide con la registrada', 400);
        }

        if (($q['response_type'] ?? null) !== 'code') {
            throw new OAuthException('unsupported_response_type', 'Solo se admite response_type=code');
        }
        $challenge = is_string($q['code_challenge'] ?? null) ? $q['code_challenge'] : '';
        if (($q['code_challenge_method'] ?? null) !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge) !== 1) {
            throw new OAuthException('invalid_request', 'PKCE obligatorio: code_challenge con método S256');
        }
        $state = $q['state'] ?? null;
        if ($state !== null && (!is_string($state) || strlen($state) > 1024)) {
            throw new OAuthException('invalid_request', 'state inválido');
        }
        // RFC 8707: si el cliente indica el recurso, tiene que ser este servidor
        $resource = $q['resource'] ?? null;
        if ($resource !== null && $resource !== '') {
            if (!is_string($resource) || !str_starts_with(rtrim($resource, '/') . '/', rtrim($this->apiUrl, '/') . '/')
                && rtrim($resource, '/') !== rtrim((string) preg_replace('#/api/v1$#', '', $this->apiUrl), '/')) {
                throw new OAuthException('invalid_target', 'resource no corresponde a este servidor');
            }
        }

        return ['cliente' => $cliente, 'redirect_uri' => $redirect, 'state' => $state, 'code_challenge' => $challenge];
    }

    /** URL de la pantalla de consentimiento de la web, con los parámetros ya validados. */
    public function urlConsentimiento(array $q): string
    {
        $this->validarSolicitud($q);
        $params = [];
        foreach (['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource'] as $k) {
            if (isset($q[$k]) && is_string($q[$k]) && $q[$k] !== '') {
                $params[$k] = $q[$k];
            }
        }
        return $this->frontendUrl . '/conectar/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function puedeConectar(User $user): bool
    {
        return (bool) $user->activo && in_array($user->rol, $this->roles, true);
    }

    /**
     * El usuario (logueado en la web) aprueba la conexión: se emite el código.
     *
     * @param array<string,mixed> $q los mismos parámetros de /authorize
     * @return string URL a la que hay que mandar al navegador
     */
    public function aprobar(array $q, User $user, ServerRequestInterface $request): string
    {
        $s = $this->validarSolicitud($q);
        if (!$this->puedeConectar($user)) {
            throw new ForbiddenException('Tu usuario no tiene permiso para conectar Claude con ITHub');
        }

        $codigo = self::tokenAleatorio();
        OauthCodigo::create([
            'codigo_hash' => self::hash($codigo),
            'oauth_cliente_id' => $s['cliente']->id,
            'user_id' => $user->id,
            'redirect_uri' => $s['redirect_uri'],
            'code_challenge' => $s['code_challenge'],
            'expires_at' => date('Y-m-d H:i:s', time() + $this->codeTtl),
        ]);

        $this->audit->log($user->id, 'oauth_conexion', null, Auditoria::ACCION_LOGIN, [
            'paso' => 'consentimiento',
            'aplicacion' => $s['cliente']->nombre,
            'client_id' => $s['cliente']->client_id,
        ], $request);

        return self::conParametros($s['redirect_uri'], array_filter([
            'code' => $codigo,
            'state' => $s['state'],
            'iss' => $this->issuer(),
        ], static fn ($v): bool => $v !== null));
    }

    /** El usuario cancela: se vuelve a la aplicación con error=access_denied. */
    public function rechazar(array $q): string
    {
        $s = $this->validarSolicitud($q);
        return self::conParametros($s['redirect_uri'], array_filter([
            'error' => 'access_denied',
            'error_description' => 'El usuario canceló la conexión',
            'state' => $s['state'],
            'iss' => $this->issuer(),
        ], static fn ($v): bool => $v !== null));
    }

    // ------------------------------------------------------------
    // Token endpoint
    // ------------------------------------------------------------

    /**
     * @param array<string,mixed> $form
     * @return array<string,mixed> respuesta RFC 6749 §5.1
     */
    public function token(array $form, string $ip): array
    {
        return match ($form['grant_type'] ?? null) {
            'authorization_code' => $this->canjearCodigo($form, $ip),
            'refresh_token' => $this->refrescar($form, $ip),
            default => throw new OAuthException('unsupported_grant_type', 'grant_type no soportado'),
        };
    }

    /** @param array<string,mixed> $form */
    private function canjearCodigo(array $form, string $ip): array
    {
        $codigo = is_string($form['code'] ?? null) ? $form['code'] : '';
        $verifier = is_string($form['code_verifier'] ?? null) ? $form['code_verifier'] : '';
        $clientId = is_string($form['client_id'] ?? null) ? $form['client_id'] : '';
        $redirect = is_string($form['redirect_uri'] ?? null) ? $form['redirect_uri'] : '';
        if ($codigo === '' || $clientId === '') {
            throw new OAuthException('invalid_request', 'Faltan code o client_id');
        }
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {
            throw new OAuthException('invalid_grant', 'code_verifier inválido');
        }

        $fila = OauthCodigo::query()->where('codigo_hash', self::hash($codigo))->first();
        if ($fila === null) {
            throw new OAuthException('invalid_grant', 'Código inválido');
        }
        if ($fila->usado_at !== null) {
            // Un código presentado dos veces: alguien más lo tiene. Se corta la conexión emitida.
            if ($fila->oauth_conexion_id !== null) {
                $this->revocarConexion($fila->oauth_conexion_id, 'codigo_reusado');
            }
            throw new OAuthException('invalid_grant', 'Código ya utilizado');
        }

        $cliente = OauthCliente::query()->find($fila->oauth_cliente_id);
        if ($cliente === null || !hash_equals($cliente->client_id, $clientId)) {
            throw new OAuthException('invalid_grant', 'El código no pertenece a este cliente');
        }
        if ($fila->expires_at->getTimestamp() < time()) {
            throw new OAuthException('invalid_grant', 'Código vencido');
        }
        if ($redirect !== '' && !hash_equals($fila->redirect_uri, $redirect)) {
            throw new OAuthException('invalid_grant', 'redirect_uri no coincide');
        }
        $esperado = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (!hash_equals($fila->code_challenge, $esperado)) {
            throw new OAuthException('invalid_grant', 'PKCE no verifica');
        }

        $user = User::query()->find($fila->user_id);
        if ($user === null || !$this->puedeConectar($user)) {
            throw new OAuthException('invalid_grant', 'El usuario ya no puede conectar aplicaciones');
        }

        return Capsule::connection()->transaction(function () use ($fila, $cliente, $user, $ip): array {
            // Marca atómica: si otra petición ganó la carrera, esta no emite nada
            $marcadas = OauthCodigo::query()->where('id', $fila->id)->whereNull('usado_at')
                ->update(['usado_at' => date('Y-m-d H:i:s')]);
            if ($marcadas !== 1) {
                throw new OAuthException('invalid_grant', 'Código ya utilizado');
            }

            [$access, $refresh] = [self::tokenAleatorio('ithub_at_'), self::tokenAleatorio('ithub_rt_')];
            $conexion = OauthConexion::create([
                'oauth_cliente_id' => $cliente->id,
                'user_id' => $user->id,
                'access_hash' => self::hash($access),
                'access_expires_at' => date('Y-m-d H:i:s', time() + $this->accessTtl),
                'refresh_hash' => self::hash($refresh),
                'refresh_expires_at' => date('Y-m-d H:i:s', time() + $this->refreshTtl),
                'ultimo_uso_ip' => $ip,
            ]);
            OauthCodigo::query()->where('id', $fila->id)->update(['oauth_conexion_id' => $conexion->id]);

            $this->audit->logSystem('oauth_conexion', $conexion->id, Auditoria::ACCION_LOGIN, [
                'paso' => 'conexion_creada',
                'user_id' => $user->id,
                'aplicacion' => $cliente->nombre,
                'ip' => $ip,
            ]);

            return $this->respuestaToken($access, $refresh);
        });
    }

    /** @param array<string,mixed> $form */
    private function refrescar(array $form, string $ip): array
    {
        $refresh = is_string($form['refresh_token'] ?? null) ? $form['refresh_token'] : '';
        $clientId = is_string($form['client_id'] ?? null) ? $form['client_id'] : '';
        if ($refresh === '') {
            throw new OAuthException('invalid_request', 'Falta refresh_token');
        }
        $hash = self::hash($refresh);

        $conexion = OauthConexion::query()->with('cliente')->where('refresh_hash', $hash)->first();
        if ($conexion === null) {
            // ¿Es un refresh ya rotado? Entonces hubo robo o un reintento: se corta todo.
            $reusada = OauthConexion::query()->where('refresh_anterior_hash', $hash)->first();
            if ($reusada !== null && $reusada->revocada_at === null) {
                $this->revocarConexion($reusada->id, 'reuso_refresh');
            }
            throw new OAuthException('invalid_grant', 'Refresh token inválido');
        }
        if ($conexion->revocada_at !== null || $conexion->refresh_expires_at->getTimestamp() < time()) {
            throw new OAuthException('invalid_grant', 'La conexión venció o fue revocada');
        }
        if ($clientId !== '' && ($conexion->cliente === null || !hash_equals($conexion->cliente->client_id, $clientId))) {
            throw new OAuthException('invalid_grant', 'El refresh token no pertenece a este cliente');
        }
        $user = User::query()->find($conexion->user_id);
        if ($user === null || !$this->puedeConectar($user)) {
            $this->revocarConexion($conexion->id, 'usuario_sin_permiso');
            throw new OAuthException('invalid_grant', 'El usuario ya no puede usar el conector');
        }

        [$access, $nuevoRefresh] = [self::tokenAleatorio('ithub_at_'), self::tokenAleatorio('ithub_rt_')];
        // Rotación atómica: solo si el refresh vigente sigue siendo el presentado
        $ok = OauthConexion::query()->where('id', $conexion->id)->where('refresh_hash', $hash)->whereNull('revocada_at')
            ->update([
                'access_hash' => self::hash($access),
                'access_expires_at' => date('Y-m-d H:i:s', time() + $this->accessTtl),
                'refresh_hash' => self::hash($nuevoRefresh),
                'refresh_expires_at' => date('Y-m-d H:i:s', time() + $this->refreshTtl),
                'refresh_anterior_hash' => $hash,
                'ultimo_uso_at' => date('Y-m-d H:i:s'),
                'ultimo_uso_ip' => $ip,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        if ($ok !== 1) {
            throw new OAuthException('invalid_grant', 'Refresh token inválido');
        }

        return $this->respuestaToken($access, $nuevoRefresh);
    }

    /** RFC 7009: revoca la conexión a la que pertenece el token. Nunca informa si existía. */
    public function revocarPorToken(string $token): void
    {
        if ($token === '') {
            return;
        }
        $hash = self::hash($token);
        $conexion = OauthConexion::query()
            ->where(fn ($w) => $w->where('access_hash', $hash)->orWhere('refresh_hash', $hash))
            ->whereNull('revocada_at')
            ->first();
        if ($conexion !== null) {
            $this->revocarConexion($conexion->id, 'revocada_por_cliente');
        }
    }

    // ------------------------------------------------------------
    // Uso del access token (lo llama el middleware de /mcp)
    // ------------------------------------------------------------

    /**
     * @return array{0: User, 1: OauthConexion}
     */
    public function autenticar(string $accessToken, string $ip): array
    {
        if (!str_starts_with($accessToken, 'ithub_at_')) {
            throw new AuthException('Token inválido', 'TOKEN_INVALID');
        }
        $conexion = OauthConexion::query()->with('cliente')->where('access_hash', self::hash($accessToken))->first();
        if ($conexion === null || $conexion->revocada_at !== null) {
            throw new AuthException('Token inválido', 'TOKEN_INVALID');
        }
        if ($conexion->access_expires_at->getTimestamp() < time()) {
            throw new AuthException('Token expirado', 'TOKEN_EXPIRED');
        }
        $user = User::query()->find($conexion->user_id);
        if ($user === null || !$this->puedeConectar($user) || (bool) $user->must_change_password) {
            throw new AuthException('Usuario inválido o sin permiso', 'USER_INACTIVE');
        }

        // No escribir en cada request: alcanza con una marca por minuto
        if ($conexion->ultimo_uso_at === null || $conexion->ultimo_uso_at->getTimestamp() < time() - 60) {
            OauthConexion::query()->where('id', $conexion->id)
                ->update(['ultimo_uso_at' => date('Y-m-d H:i:s'), 'ultimo_uso_ip' => $ip]);
        }

        return [$user, $conexion];
    }

    // ------------------------------------------------------------
    // Administración desde la web
    // ------------------------------------------------------------

    /**
     * Conexiones vigentes. Un admin ve todas; el resto, las propias.
     *
     * @return array<int, array<string,mixed>>
     */
    public function conexiones(User $user): array
    {
        $q = OauthConexion::query()
            ->with(['cliente:id,nombre', 'user:id,nombre,apellido,email'])
            ->whereNull('revocada_at')
            ->where('refresh_expires_at', '>', date('Y-m-d H:i:s'))
            ->orderByDesc('id');
        if ($user->rol !== User::ROL_ADMIN) {
            $q->where('user_id', $user->id);
        }

        return $q->get()->map(static fn (OauthConexion $c): array => [
            'id' => $c->id,
            'aplicacion' => $c->cliente?->nombre ?? 'Cliente MCP',
            'usuario' => $c->user ? trim($c->user->nombre . ' ' . $c->user->apellido) : null,
            'usuario_email' => $c->user?->email,
            'propia' => $c->user_id === $user->id,
            'creada' => $c->created_at?->format('Y-m-d H:i'),
            'ultimo_uso' => $c->ultimo_uso_at?->format('Y-m-d H:i'),
            'vence' => $c->refresh_expires_at->format('Y-m-d H:i'),
        ])->all();
    }

    public function revocarDesdeWeb(int $id, User $user, ServerRequestInterface $request): void
    {
        $conexion = OauthConexion::query()->find($id);
        if ($conexion === null || ($user->rol !== User::ROL_ADMIN && $conexion->user_id !== $user->id)) {
            throw new NotFoundException('Conexión no encontrada');
        }
        $this->revocarConexion($id, 'revocada_desde_web');
        $this->audit->log($user->id, 'oauth_conexion', $id, Auditoria::ACCION_LOGOUT, [
            'motivo' => 'revocada_desde_web',
            'user_id_conexion' => $conexion->user_id,
        ], $request);
    }

    /** Corta todas las conexiones de un usuario (cambio de password, baja). */
    public function revocarDeUsuario(int $userId, string $motivo): int
    {
        return OauthConexion::query()->where('user_id', $userId)->whereNull('revocada_at')
            ->update(['revocada_at' => date('Y-m-d H:i:s'), 'motivo_revocacion' => mb_substr($motivo, 0, 40)]);
    }

    public function revocarConexion(int $id, string $motivo): void
    {
        $n = OauthConexion::query()->where('id', $id)->whereNull('revocada_at')
            ->update(['revocada_at' => date('Y-m-d H:i:s'), 'motivo_revocacion' => mb_substr($motivo, 0, 40)]);
        if ($n === 1 && $motivo !== 'revocada_desde_web') {
            $this->audit->logSystem('oauth_conexion', $id, Auditoria::ACCION_LOGOUT, ['motivo' => $motivo]);
        }
    }

    // ------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------

    /** Solo las redirect URIs de la lista cerrada (más localhost fuera de producción). */
    public function redirectPermitida(string $uri): bool
    {
        if (strlen($uri) > 500 || str_contains($uri, '#')) {
            return false;
        }
        if (in_array($uri, $this->redirectUris, true)) {
            return true;
        }
        if ($this->permitirLocalhost) {
            $p = parse_url($uri);
            return is_array($p)
                && ($p['scheme'] ?? '') === 'http'
                && in_array($p['host'] ?? '', ['localhost', '127.0.0.1'], true)
                && !isset($p['user']) && !isset($p['pass']);
        }
        return false;
    }

    /** Borra códigos vencidos y clientes que se registraron y nunca se conectaron. */
    private function limpiar(): void
    {
        $ayer = date('Y-m-d H:i:s', time() - 86400);
        OauthCodigo::query()->where('expires_at', '<', $ayer)->delete();
        OauthCliente::query()
            ->where('created_at', '<', $ayer)
            ->whereNotIn('id', OauthConexion::query()->select('oauth_cliente_id'))
            ->whereNotIn('id', OauthCodigo::query()->select('oauth_cliente_id'))
            ->delete();
        // Conexiones muertas hace más de 90 días
        $viejo = date('Y-m-d H:i:s', time() - 90 * 86400);
        OauthConexion::query()
            ->where(fn ($w) => $w->where('revocada_at', '<', $viejo)->orWhere('refresh_expires_at', '<', $viejo))
            ->delete();
    }

    /** @return array<string,mixed> */
    private function respuestaToken(string $access, string $refresh): array
    {
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => $this->accessTtl,
            'refresh_token' => $refresh,
            'scope' => self::SCOPE,
        ];
    }

    private static function tokenAleatorio(string $prefijo = ''): string
    {
        return $prefijo . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @param array<string,string> $params */
    private static function conParametros(string $url, array $params): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
