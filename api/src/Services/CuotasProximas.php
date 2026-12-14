<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioCuota;

/**
 * Próximas a facturar: cuotas pendientes de servicios activos cuya fecha prevista
 * ya llegó o cae dentro de los próximos N días, con su modo de facturación y sus
 * avisos efectivos. Lo usan la pantalla "Próximas a facturar" y el conector MCP.
 */
final class CuotasProximas
{
    /**
     * @return array{items: array<int, array<string,mixed>>, hasta: string, globales: array<string,bool>}
     */
    public static function listar(int $dias, ?int $clienteId = null): array
    {
        $hoy = date('Y-m-d');
        $hasta = date('Y-m-d', strtotime("+{$dias} days"));

        $cuotas = ServicioCuota::query()
            ->with(['servicio.cliente:id,razon_social,cuit', 'servicio.componentes'])
            ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
            ->whereDate('fecha_prevista', '<=', $hasta)
            ->whereHas('servicio', function ($s) use ($clienteId): void {
                $s->where('estado', Servicio::ESTADO_ACTIVO)->whereNull('deleted_at');
                if ($clienteId !== null) {
                    $s->where('cliente_id', $clienteId);
                }
            })
            ->orderBy('fecha_prevista', 'asc')
            ->orderBy('id', 'asc')
            ->limit(500)
            ->get();

        $globales = PreferenciasFacturacion::globales();
        $items = [];
        foreach ($cuotas as $c) {
            $s = $c->servicio;
            if ($s === null) {
                continue;
            }
            $fecha = $c->fecha_prevista?->format('Y-m-d');
            $importe = (float) $c->importe;
            $iva = (float) $s->iva_porcentaje;
            $facturacion = PreferenciasFacturacion::facturacionAutomatica($c, $s, $globales);
            $recordatorios = PreferenciasFacturacion::recordatoriosClientes($c, $s, $globales);
            $vencida = $fecha !== null && $fecha <= $hoy;

            $items[] = [
                'id' => $c->id,
                'servicio_id' => $s->id,
                'numero_cuota' => $c->numero_cuota,
                'total_cuotas' => $c->total_cuotas,
                'etiqueta' => $c->etiqueta,
                'fecha_prevista' => $fecha,
                'importe' => round($importe, 2),
                'importe_con_iva' => round($importe * (1 + $iva / 100), 2),
                'es_proporcional' => (bool) $c->es_proporcional,
                'servicio' => [
                    'id' => $s->id,
                    'nombre' => $s->nombre,
                    'moneda' => $s->moneda,
                    'iva_porcentaje' => $iva,
                    'tiene_variables' => ComponentesFactura::tieneVariables($s->componentes),
                    'facturacion_automatica' => $s->facturacion_automatica,
                    'recordatorios_clientes' => $s->recordatorios_clientes,
                ],
                'cliente' => $s->cliente ? [
                    'id' => $s->cliente->id,
                    'razon_social' => $s->cliente->razon_social,
                ] : null,
                // Overrides propios de la cuota (null = hereda)
                'facturacion_automatica' => $c->facturacion_automatica,
                'recordatorios_clientes' => $c->recordatorios_clientes,
                // Valores efectivos y de dónde salen
                'facturacion' => ['automatica' => $facturacion['valor'], 'origen' => $facturacion['origen']],
                'recordatorios' => ['activos' => $recordatorios['valor'], 'origen' => $recordatorios['origen']],
                // La fecha ya llegó: si es manual espera que alguien la facture;
                // si es automática la toma el cron en su próxima corrida.
                'lista_para_facturar' => $vencida && !$facturacion['valor'],
                'fecha_cumplida' => $vencida,
            ];
        }

        return ['items' => $items, 'hasta' => $hasta, 'globales' => $globales];
    }
}
