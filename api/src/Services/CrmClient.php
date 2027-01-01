<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use ITHub\Api\Exceptions\AppException;

/**
 * Consulta los negocios ganados del CRM (intellihelp.tech/crm), de servidor a
 * servidor. El negocio nace y se gana en el CRM; acá se le ponen las cuotas y
 * se factura. Solo lee: nada de Facturación viaja al CRM.
 *
 * Cada pedido va firmado con HMAC-SHA256 (X-ITH-Key / -Timestamp / -Signature)
 * con una clave que en el CRM solo sirve para esto. El secreto vive en
 * api/.env (CRM_API_KEY, CRM_API_SECRET). Sin ellos la integración queda
 * apagada y Facturación funciona igual que siempre.
 *
 * Contrato: md/INTEGRACION-FACTURACION.md del repo crm-intellihelp.
 *
 * No es final para poder reemplazar en tests el pedido HTTP (pedir()).
 */
class CrmClient
{
    private const RUTA = '/api/v1/negocios-ganados';

    /** @param array{url?:string, api_key?:string, api_secret?:string} $cfg */
    public function __construct(private readonly array $cfg)
    {
    }

    public function habilitado(): bool
    {
        return (string) ($this->cfg['api_key'] ?? '') !== '' && (string) ($this->cfg['api_secret'] ?? '') !== '';
    }

    /** Ficha del negocio en el CRM, para abrirla desde la web. */
    public function urlNegocio(int $id): string
    {
        return $this->base() . '/negocio-ver?id=' . $id;
    }

    /**
     * Todos los negocios ganados (el CRM manda hasta 500, del más nuevo al más viejo).
     *
     * @return list<array<string,mixed>>
     */
    public function negociosGanados(): array
    {
        [$status, $r] = $this->consultar('');
        return $this->lista($status, $r);
    }

    /**
     * Un negocio ganado, o null si en el CRM no existe o ya no está ganado.
     *
     * @return array<string,mixed>|null
     */
    public function negocioGanado(int $id): ?array
    {
        [$status, $r] = $this->consultar('?id=' . $id);
        if ($status === 404 && ($r['error'] ?? '') === 'no_encontrado') {
            return null;
        }
        return $this->lista($status, $r)[0] ?? null;
    }

    private function base(): string
    {
        return rtrim((string) ($this->cfg['url'] ?? ''), '/');
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function consultar(string $query): array
    {
        if (!$this->habilitado()) {
            throw new AppException('La conexión con el CRM no está configurada', 503, 'CRM_NO_CONFIGURADO');
        }
        $url = $this->base() . self::RUTA . $query;
        $ts = (string) time();
        // Lo que se firma: hora, método, ruta con su consulta, y vacíos la
        // idempotencia, el hash de IP y el cuerpo (es un GET).
        $ruta = (string) parse_url($url, PHP_URL_PATH) . $query;
        $firma = hash_hmac('sha256', "{$ts}\nGET\n{$ruta}\n\n\n", (string) $this->cfg['api_secret']);

        return $this->pedir($url, [
            'Accept: application/json',
            'X-ITH-Key: ' . $this->cfg['api_key'],
            'X-ITH-Timestamp: ' . $ts,
            'X-ITH-Signature: ' . $firma,
        ]);
    }

    /**
     * @param array<string,mixed> $r
     * @return list<array<string,mixed>>
     */
    private function lista(int $status, array $r): array
    {
        // El módulo Negocios se prende y apaga desde los ajustes del CRM: apagado
        // no es una falla, es que no hay negocios para mostrar.
        if ($status === 503 && ($r['error'] ?? '') === 'modulo_apagado') {
            return [];
        }
        if ($status !== 200 || ($r['ok'] ?? false) !== true || !is_array($r['negocios'] ?? null)) {
            throw new AppException(
                'No se pudo consultar el CRM. Probá de nuevo en unos minutos.',
                502,
                'CRM_NO_DISPONIBLE',
                ['crm_status' => $status, 'crm_error' => is_string($r['error'] ?? null) ? $r['error'] : null]
            );
        }
        return array_values($r['negocios']);
    }

    /**
     * @param list<string> $cabeceras
     * @return array{0:int, 1:array<string,mixed>} [status (0 = sin respuesta), json]
     */
    protected function pedir(string $url, array $cabeceras): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => $cabeceras,
        ]);
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $json = is_string($res) ? json_decode($res, true) : null;
        return [$status, is_array($json) ? $json : []];
    }
}
