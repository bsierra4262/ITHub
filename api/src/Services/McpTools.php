<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use ITHub\Api\Exceptions\AppException;
use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\Cliente;
use ITHub\Api\Models\CobranzaPropuesta;
use ITHub\Api\Models\FacturaVenta;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioCuota;
use ITHub\Api\Models\User;
use ITHub\Api\Repositories\ClienteRepository;
use ITHub\Api\Repositories\FacturaRepository;
use ITHub\Api\Repositories\ServicioRepository;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Herramientas que expone el conector MCP a Claude.
 *
 * Regla de oro: Claude CONSULTA todo y PROPONE cobranzas. Ninguna herramienta
 * marca una factura como cobrada, ni crea, edita o anula facturas, clientes o
 * negocios. Lo único que se escribe son propuestas de cobranza, que una persona
 * confirma después desde la web.
 */
final class McpTools
{
    private const POR_PAGINA = 50;

    public function __construct(
        private readonly ClienteRepository $clientes,
        private readonly FacturaRepository $facturas,
        private readonly ServicioRepository $servicios,
        private readonly DashboardService $dashboard,
        private readonly ServiciosMetricsService $metricas,
        private readonly CobranzaService $cobranza,
        private readonly ExtractoService $extractos,
    ) {
    }

    public static function instrucciones(): string
    {
        return <<<'TXT'
        ITHub es el sistema de facturación y cobranza de IntelliHelp. Con este conector podés consultar clientes, negocios (servicios: proyectos y mantenimientos), facturas, próximas a facturar, estadísticas y los extractos bancarios cargados.

        Qué NO podés hacer: marcar facturas como cobradas, ni crear o modificar facturas, clientes o negocios. Eso lo hace una persona en la web.

        Gestión de cobranza: tu trabajo es dejar PROPUESTAS para que una persona las confirme en la web (Facturas > Cobranza).
        1. `cobranza_pendientes` lista las facturas sin cobrar con su saldo.
        2. `listar_extractos` y `movimientos_extracto` muestran los créditos de los extractos cargados. Cada movimiento tiene un `id` de renglón.
        3. Con `proponer_cobranza` dejás una disposición por factura:
           - `pago_verificado`: encontraste el pago. Indicá `extracto_linea_id` (o, si el extracto no está cargado en ITHub y lo tenés en el chat, transcribí el movimiento en `movimiento`: fecha, importe, texto, banco).
           - `sigue_impago`: no hay ningún movimiento que la pague.
           - `con_error`: hay algo que no cierra (importe distinto sin explicación, pago duplicado, pagador dudoso).
           Siempre escribí en `criterio` por qué: qué movimiento, qué coincide (importe, CUIT o nombre del pagador, fecha) y qué supusiste.
        Casos: un pago que cubre varias facturas = una propuesta por factura sobre el mismo renglón, cada una con su `importe_imputado`. Pago con retenciones = `importe_imputado` es lo que entró al banco y `retenciones` la diferencia retenida. Pago parcial = `importe_imputado` menor al saldo. Varios pagos para una factura = una propuesta por pago.
        No inventes movimientos: si no lo ves en un extracto, es `sigue_impago` o `con_error`.

        Importes en pesos argentinos salvo que se indique la moneda. Fechas en formato AAAA-MM-DD.
        TXT;
    }

    /** @return array<int, array<string,mixed>> */
    public static function definiciones(): array
    {
        $pagina = ['type' => 'integer', 'minimum' => 1, 'description' => 'Página de resultados (50 por página)'];
        $fecha = static fn (string $d): array => ['type' => 'string', 'description' => $d . ' (AAAA-MM-DD)'];
        $soloLectura = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $obj = static fn (array $props, array $req = []): array => [
            'type' => 'object',
            'properties' => $props === [] ? new \stdClass() : $props,
            'required' => $req,
            'additionalProperties' => false,
        ];

        $periodo = ['type' => 'string', 'enum' => ['mes_actual', 'mes_anterior', 'trimestre', 'anio', 'custom'],
            'description' => 'Período de facturación a analizar. Con `custom`, indicar fecha_desde y fecha_hasta.'];

        return [
            [
                'name' => 'resumen',
                'title' => 'Resumen general',
                'description' => 'Panorama del negocio: facturado, cobrado y pendiente del período, facturas vencidas por antigüedad, cobranza pendiente, negocios activos, ingreso mensual recurrente y próximas a facturar.',
                'inputSchema' => $obj([
                    'periodo' => $periodo,
                    'fecha_desde' => $fecha('Inicio del período custom'),
                    'fecha_hasta' => $fecha('Fin del período custom'),
                    'cliente_id' => ['type' => 'integer', 'description' => 'Limitar los indicadores de facturación a un cliente'],
                ]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'estadisticas',
                'title' => 'Estadísticas',
                'description' => 'Series y rankings: `tendencias` (facturado y cobrado por mes), `aging` (vencidas por antigüedad), `top_clientes`, `distribucion_tipo`, `distribucion_moneda`, `cuotas_del_mes`, `ajustes_proximos` (ajustes de precio programados) y `mrr` (ingreso mensual recurrente).',
                'inputSchema' => $obj([
                    'tipo' => ['type' => 'string', 'enum' => ['tendencias', 'aging', 'top_clientes', 'distribucion_tipo', 'distribucion_moneda', 'cuotas_del_mes', 'ajustes_proximos', 'mrr']],
                    'meses' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 36, 'description' => 'Para tendencias (default 12)'],
                    'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Para top_clientes (default 10)'],
                    'periodo' => $periodo,
                    'fecha_desde' => $fecha('Inicio del período custom'),
                    'fecha_hasta' => $fecha('Fin del período custom'),
                    'cliente_id' => ['type' => 'integer'],
                ], ['tipo']),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'buscar_clientes',
                'title' => 'Buscar clientes',
                'description' => 'Lista clientes con su CUIT, contacto de cobranza, cantidad de facturas pendientes y saldo. `texto` busca por razón social, CUIT, mails o contactos.',
                'inputSchema' => $obj([
                    'texto' => ['type' => 'string'],
                    'solo_activos' => ['type' => 'boolean'],
                    'pagina' => $pagina,
                ]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'ver_cliente',
                'title' => 'Ver cliente',
                'description' => 'Ficha completa de un cliente: datos, contactos, negocios y facturas pendientes de cobro.',
                'inputSchema' => $obj(['cliente_id' => ['type' => 'integer']], ['cliente_id']),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'buscar_facturas',
                'title' => 'Buscar facturas',
                'description' => 'Lista facturas emitidas con filtros. `texto` busca por número, detalle, mes cubierto, CUIT o razón social.',
                'inputSchema' => $obj([
                    'texto' => ['type' => 'string'],
                    'cliente_id' => ['type' => 'integer'],
                    'estado' => ['type' => 'string', 'enum' => FacturaVenta::ESTADOS],
                    'cobrada' => ['type' => 'boolean', 'description' => 'true = solo cobradas, false = solo sin cobrar'],
                    'vencidas' => ['type' => 'boolean', 'description' => 'Solo vencidas y sin cobrar'],
                    'moneda' => ['type' => 'string', 'enum' => ['ARS', 'USD']],
                    'fecha_desde' => $fecha('Fecha de factura desde'),
                    'fecha_hasta' => $fecha('Fecha de factura hasta'),
                    'importe_min' => ['type' => 'number', 'description' => 'Total en pesos, mínimo'],
                    'importe_max' => ['type' => 'number', 'description' => 'Total en pesos, máximo'],
                    'pagina' => $pagina,
                ]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'ver_factura',
                'title' => 'Ver factura',
                'description' => 'Detalle completo de una factura (por id o por número): importes, fechas, desglose por componente, archivos adjuntos y el historial de propuestas de cobranza.',
                'inputSchema' => $obj([
                    'factura_id' => ['type' => 'integer'],
                    'numero_factura' => ['type' => 'string', 'description' => 'Alternativa al id, ej. A-0004-00000301'],
                ]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'buscar_negocios',
                'title' => 'Buscar negocios',
                'description' => 'Lista negocios (servicios): proyectos de alcance cerrado y mantenimientos recurrentes, con importe, moneda y estado.',
                'inputSchema' => $obj([
                    'texto' => ['type' => 'string'],
                    'cliente_id' => ['type' => 'integer'],
                    'tipo' => ['type' => 'string', 'enum' => ['proyecto', 'mantenimiento']],
                    'estado' => ['type' => 'string', 'description' => 'activo, pausado, completado, cancelado'],
                    'pagina' => $pagina,
                ]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'ver_negocio',
                'title' => 'Ver negocio',
                'description' => 'Detalle de un negocio: condiciones, componentes (fijos y variables), cronograma de cuotas con su estado y factura, e historial de ajustes de precio.',
                'inputSchema' => $obj(['negocio_id' => ['type' => 'integer']], ['negocio_id']),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'proximas_a_facturar',
                'title' => 'Próximas a facturar',
                'description' => 'Cuotas pendientes de negocios activos cuya fecha ya llegó o cae en los próximos días, indicando si se facturan solas o esperan carga manual.',
                'inputSchema' => $obj([
                    'dias' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 365, 'description' => 'Ventana hacia adelante (default 45)'],
                    'cliente_id' => ['type' => 'integer'],
                ]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'cobranza_pendientes',
                'title' => 'Cobranza pendiente',
                'description' => 'Facturas emitidas sin cobrar, con saldo (total - cobrado - retenciones), días de atraso, las propuestas de cobranza que todavía no revisó nadie y la última revisión hecha por una persona.',
                'inputSchema' => $obj([
                    'cliente_id' => ['type' => 'integer'],
                    'texto' => ['type' => 'string'],
                    'solo_vencidas' => ['type' => 'boolean'],
                    'con_propuesta' => ['type' => 'boolean', 'description' => 'true = solo las que ya tienen propuesta sin revisar; false = solo las que no'],
                ]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'listar_extractos',
                'title' => 'Extractos cargados',
                'description' => 'Extractos bancarios (PDF) cargados en ITHub: banco, cuenta, período y cantidad de movimientos.',
                'inputSchema' => $obj([]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'movimientos_extracto',
                'title' => 'Movimientos de extractos',
                'description' => 'Movimientos interpretados de los extractos cargados. Por defecto solo créditos (ingresos). Cada uno trae el `id` del renglón (para `extracto_linea_id`), fecha, importe, texto original y cuánto de ese importe ya está imputado a facturas. Si un extracto no distingue créditos de débitos, usá tipo `todos`.',
                'inputSchema' => $obj([
                    'extracto_id' => ['type' => 'integer'],
                    'tipo' => ['type' => 'string', 'enum' => ['credito', 'debito', 'desconocido', 'no_debito', 'todos']],
                    'texto' => ['type' => 'string', 'description' => 'Busca en el texto del renglón (nombre o CUIT del pagador)'],
                    'importe_min' => ['type' => 'number'],
                    'importe_max' => ['type' => 'number'],
                    'fecha_desde' => $fecha('Desde'),
                    'fecha_hasta' => $fecha('Hasta'),
                    'solo_sin_imputar' => ['type' => 'boolean', 'description' => 'Excluir movimientos ya usados en un pago propuesto o confirmado'],
                    'pagina' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Página (100 por página)'],
                ]),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'renglones_extracto',
                'title' => 'Renglones de un extracto',
                'description' => 'Todos los renglones de texto de un extracto (o de una página), incluidos los que no se interpretaron como movimiento: encabezados, continuaciones de concepto con el nombre del pagador, totales.',
                'inputSchema' => $obj([
                    'extracto_id' => ['type' => 'integer'],
                    'pagina' => ['type' => 'integer', 'minimum' => 1],
                ], ['extracto_id']),
                'annotations' => $soloLectura,
            ],
            [
                'name' => 'proponer_cobranza',
                'title' => 'Proponer cobranza',
                'description' => 'Deja propuestas de cobranza para que una persona las revise en la web. NO marca nada como cobrado. Una propuesta nueva de Claude reemplaza la anterior sin revisar de la misma factura (o del mismo movimiento, si es un pago).',
                'inputSchema' => $obj([
                    'propuestas' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => 50,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'factura_id' => ['type' => 'integer'],
                                'disposicion' => ['type' => 'string', 'enum' => CobranzaPropuesta::DISPOSICIONES],
                                'criterio' => ['type' => 'string', 'description' => 'Por qué proponés esto: qué movimiento, qué coincide y qué supusiste'],
                                'extracto_linea_id' => ['type' => 'integer', 'description' => 'Renglón del extracto cargado que respalda el pago'],
                                'movimiento' => [
                                    'type' => 'object',
                                    'description' => 'Movimiento transcripto desde el chat cuando el extracto no está cargado, o corrección de la fecha / importe interpretados del renglón',
                                    'properties' => [
                                        'fecha' => ['type' => 'string', 'description' => 'AAAA-MM-DD'],
                                        'importe' => ['type' => 'number', 'description' => 'Importe total del movimiento'],
                                        'texto' => ['type' => 'string', 'description' => 'Renglón tal cual figura en el extracto'],
                                        'banco' => ['type' => 'string'],
                                    ],
                                    'additionalProperties' => false,
                                ],
                                'importe_imputado' => ['type' => 'number', 'description' => 'Parte del movimiento que paga esta factura (default: todo el movimiento)'],
                                'retenciones' => ['type' => 'number', 'description' => 'Importe retenido por el cliente (no entra al banco)'],
                            ],
                            'required' => ['factura_id', 'disposicion', 'criterio'],
                            'additionalProperties' => false,
                        ],
                    ],
                ], ['propuestas']),
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'retirar_propuesta',
                'title' => 'Retirar propuesta',
                'description' => 'Retira una propuesta de cobranza hecha por Claude que todavía no revisó nadie.',
                'inputSchema' => $obj([
                    'propuesta_id' => ['type' => 'integer'],
                    'motivo' => ['type' => 'string'],
                ], ['propuesta_id']),
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $a argumentos de la herramienta
     * @return array<string,mixed>|array<int,mixed>
     */
    public function llamar(string $nombre, array $a, User $user, ServerRequestInterface $request): array
    {
        return match ($nombre) {
            'resumen' => $this->resumen($a),
            'estadisticas' => $this->estadisticas($a),
            'buscar_clientes' => $this->buscarClientes($a),
            'ver_cliente' => $this->verCliente(self::entero($a, 'cliente_id')),
            'buscar_facturas' => $this->buscarFacturas($a),
            'ver_factura' => $this->verFactura($a),
            'buscar_negocios' => $this->buscarNegocios($a),
            'ver_negocio' => $this->verNegocio(self::entero($a, 'negocio_id')),
            'proximas_a_facturar' => $this->proximas($a),
            'cobranza_pendientes' => $this->cobranzaPendientes($a),
            'listar_extractos' => ['extractos' => $this->extractos->listar()->toArray()],
            'movimientos_extracto' => $this->movimientos($a),
            'renglones_extracto' => $this->renglones($a),
            'proponer_cobranza' => $this->proponer($a, $user, $request),
            'retirar_propuesta' => $this->retirar($a, $user, $request),
            default => throw new NotFoundException('Herramienta desconocida: ' . $nombre),
        };
    }

    // ------------------------------------------------------------
    // Estadísticas
    // ------------------------------------------------------------

    /** @param array<string,mixed> $a */
    private function resumen(array $a): array
    {
        $f = self::filtrosPeriodo($a);
        $pendientes = $this->cobranza->pendientes();
        $proximas = CuotasProximas::listar(15)['items'];

        return [
            'hoy' => date('Y-m-d'),
            'facturacion' => $this->dashboard->kpis($f),
            'vencidas_por_antiguedad' => $this->dashboard->aging($f),
            'cobranza' => [
                'facturas_sin_cobrar' => count($pendientes),
                'saldo_total' => round(array_sum(array_column($pendientes, 'saldo')), 2),
                'con_propuesta_sin_revisar' => count(array_filter($pendientes, static fn (array $p): bool => $p['propuestas'] !== [])),
            ],
            'negocios_activos' => $this->metricas->serviciosActivos(),
            'ingreso_mensual_recurrente' => $this->metricas->mrr(),
            'proximas_a_facturar_15_dias' => [
                'cuotas' => count($proximas),
                'listas_para_facturar_a_mano' => count(array_filter($proximas, static fn (array $c): bool => (bool) $c['lista_para_facturar'])),
                'importe_sin_iva' => round(array_sum(array_column($proximas, 'importe')), 2),
            ],
        ];
    }

    /** @param array<string,mixed> $a */
    private function estadisticas(array $a): array
    {
        $f = self::filtrosPeriodo($a);
        $tipo = (string) ($a['tipo'] ?? '');
        $datos = match ($tipo) {
            'tendencias' => $this->dashboard->tendencias(max(1, min(36, (int) ($a['meses'] ?? 12))), $f),
            'aging' => $this->dashboard->aging($f),
            'top_clientes' => $this->dashboard->topClientes(max(1, min(50, (int) ($a['limite'] ?? 10))), $f),
            'distribucion_tipo' => $this->dashboard->distribucionTipo($f),
            'distribucion_moneda' => $this->dashboard->distribucionMoneda($f),
            'cuotas_del_mes' => $this->metricas->cuotasDelMes($f),
            'ajustes_proximos' => $this->metricas->ajustesProximos($f),
            'mrr' => $this->metricas->mrr(),
            default => throw new ValidationException('Tipo de estadística desconocido', ['tipo' => 'inválido']),
        };
        return ['tipo' => $tipo, 'datos' => $datos];
    }

    // ------------------------------------------------------------
    // Clientes
    // ------------------------------------------------------------

    /** @param array<string,mixed> $a */
    private function buscarClientes(array $a): array
    {
        $filtros = ['sort_by' => 'razon_social', 'sort_dir' => 'asc'];
        if (self::texto($a, 'texto') !== null) {
            $filtros['search'] = self::texto($a, 'texto');
        }
        if (!empty($a['solo_activos'])) {
            $filtros['activo'] = '1';
        }
        $p = $this->clientes->paginate($filtros, self::pagina($a), self::POR_PAGINA);

        $ids = array_map(static fn (Cliente $c): int => $c->id, $p->items());
        $saldos = $this->saldosPorCliente($ids);

        return [
            'clientes' => array_map(static fn (Cliente $c): array => [
                'id' => $c->id,
                'razon_social' => $c->razon_social,
                'cuit' => $c->cuit,
                'activo' => (bool) $c->activo,
                'plazo_pago_dias' => $c->plazo_pago_default,
                'mail_gestion_cobranza' => $c->mail_gestion_cobranza,
                'contacto_gestion_cobranza' => $c->contacto_gestion_cobranza,
                'facturas_sin_cobrar' => $saldos[$c->id]['cantidad'] ?? 0,
                'saldo' => $saldos[$c->id]['saldo'] ?? 0.0,
            ], $p->items()),
            'paginacion' => self::paginacion($p),
        ];
    }

    private function verCliente(int $id): array
    {
        $c = $this->clientes->findById($id);
        if ($c === null) {
            throw new NotFoundException('Cliente no encontrado');
        }
        $pendientes = $this->cobranza->pendientes(['cliente_id' => $id]);

        return [
            'cliente' => $c->only([
                'id', 'razon_social', 'cuit', 'cuit_pais', 'tipo_default', 'direccion', 'banco', 'plazo_pago_default',
                'mail_envio_factura', 'contacto_envio_factura', 'telefono_contacto_proveedores',
                'mail_gestion_cobranza', 'contacto_gestion_cobranza', 'telefono_contacto_cobranza',
                'observaciones', 'activo',
            ]),
            'negocios' => Servicio::query()->where('cliente_id', $id)->orderByDesc('id')->limit(100)->get()
                ->map(fn (Servicio $s): array => self::negocioResumido($s))->all(),
            'facturas_sin_cobrar' => $pendientes,
            'saldo_total' => round(array_sum(array_column($pendientes, 'saldo')), 2),
            'facturas_totales' => FacturaVenta::query()->where('cliente_id', $id)->count(),
        ];
    }

    // ------------------------------------------------------------
    // Facturas
    // ------------------------------------------------------------

    /** @param array<string,mixed> $a */
    private function buscarFacturas(array $a): array
    {
        $filtros = [];
        if (self::texto($a, 'texto') !== null) {
            $filtros['search'] = self::texto($a, 'texto');
        }
        foreach (['cliente_id', 'estado', 'moneda', 'fecha_desde', 'fecha_hasta', 'importe_min', 'importe_max'] as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $filtros[$k] = is_bool($a[$k]) ? ($a[$k] ? '1' : '0') : (string) $a[$k];
            }
        }
        if (array_key_exists('cobrada', $a) && is_bool($a['cobrada'])) {
            $filtros['cobrado'] = $a['cobrada'] ? '1' : '0';
        }
        if (!empty($a['vencidas'])) {
            $filtros['vencidas'] = '1';
        }
        $p = $this->facturas->paginate($filtros, self::pagina($a), self::POR_PAGINA);

        return [
            'facturas' => array_map(fn (FacturaVenta $f): array => $this->cobranza->presentarFactura($f), $p->items()),
            'paginacion' => self::paginacion($p),
        ];
    }

    /** @param array<string,mixed> $a */
    private function verFactura(array $a): array
    {
        $factura = null;
        if (!empty($a['factura_id'])) {
            $factura = $this->facturas->findById((int) $a['factura_id']);
        } elseif (self::texto($a, 'numero_factura') !== null) {
            $factura = FacturaVenta::query()->where('numero_factura', self::texto($a, 'numero_factura'))->first();
        } else {
            throw new ValidationException('Indicá factura_id o numero_factura', ['factura_id' => 'requerido']);
        }
        if ($factura === null) {
            throw new NotFoundException('Factura no encontrada');
        }
        $factura->load(['componentes', 'archivos:id,factura_id,nombre_archivo,mime_type,created_at', 'servicioCuota.servicio:id,nombre,tipo']);

        $det = $this->cobranza->detalleFactura($factura->id);
        $det['importe_sin_iva'] = (float) $factura->importe_sin_iva;
        $det['detalle_factura'] = $factura->detalle_factura;
        $det['plazo_pago_dias'] = $factura->plazo_pago;
        $det['mail_envio_factura'] = $factura->mail_envio_factura;
        $det['negocio'] = $factura->servicioCuota?->servicio ? [
            'id' => $factura->servicioCuota->servicio->id,
            'nombre' => $factura->servicioCuota->servicio->nombre,
            'tipo' => $factura->servicioCuota->servicio->tipo,
            'cuota' => $factura->servicioCuota->etiqueta,
        ] : null;
        $det['componentes'] = $factura->componentes->map(static fn ($c): array => [
            'nombre' => $c->nombre,
            'tipo' => $c->tipo,
            'cantidad' => $c->cantidad !== null ? (float) $c->cantidad : null,
            'importe' => (float) $c->importe,
        ])->all();
        $det['archivos'] = $factura->archivos->map(static fn ($ar): array => [
            'nombre' => $ar->nombre_archivo,
            'tipo' => $ar->mime_type,
        ])->all();

        return $det;
    }

    // ------------------------------------------------------------
    // Negocios
    // ------------------------------------------------------------

    /** @param array<string,mixed> $a */
    private function buscarNegocios(array $a): array
    {
        $filtros = [];
        if (self::texto($a, 'texto') !== null) {
            $filtros['search'] = self::texto($a, 'texto');
        }
        foreach (['cliente_id', 'tipo', 'estado'] as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $filtros[$k] = (string) $a[$k];
            }
        }
        $p = $this->servicios->paginate($filtros, self::pagina($a), self::POR_PAGINA);

        return [
            'negocios' => array_map(static fn (Servicio $s): array => self::negocioResumido($s), $p->items()),
            'paginacion' => self::paginacion($p),
        ];
    }

    private function verNegocio(int $id): array
    {
        $s = $this->servicios->findById($id, true);
        if ($s === null) {
            throw new NotFoundException('Negocio no encontrado');
        }
        $s->load(['cliente:id,razon_social,cuit', 'componentes', 'ajustes', 'cuotas.factura:id,numero_factura,estado,check_cobranza']);
        $pref = PreferenciasFacturacion::globales();

        return self::negocioResumido($s) + [
            'descripcion' => $s->descripcion,
            'observaciones' => $s->observaciones,
            'iva_porcentaje' => (float) $s->iva_porcentaje,
            'modo_facturacion' => $s->modo_facturacion,
            'dia_facturacion' => $s->dia_facturacion,
            'frecuencia_ajuste_meses' => $s->frecuencia_ajuste_meses,
            'facturacion_automatica' => $s->facturacion_automatica ?? ('hereda (' . ($pref['facturacion_automatica'] ? 'automática' : 'manual') . ')'),
            'componentes' => $s->componentes->map(static fn ($c): array => [
                'nombre' => $c->nombre,
                'tipo' => $c->tipo,
                'importe' => (float) $c->importe,
                'unidad' => $c->unidad,
                'activo' => (bool) $c->activo,
            ])->all(),
            'cuotas' => $s->cuotas->map(static fn (ServicioCuota $c): array => [
                'id' => $c->id,
                'numero' => $c->numero_cuota,
                'etiqueta' => $c->etiqueta,
                'fecha_prevista' => $c->fecha_prevista?->format('Y-m-d'),
                'importe' => (float) $c->importe,
                'estado' => $c->estado,
                'factura' => $c->factura ? [
                    'id' => $c->factura->id,
                    'numero_factura' => $c->factura->numero_factura,
                    'estado' => $c->factura->estado,
                    'cobrada' => (bool) $c->factura->check_cobranza,
                ] : null,
            ])->all(),
            'ajustes' => $s->ajustes->map(static fn ($aj): array => $aj->toArray())->all(),
        ];
    }

    /** @return array<string,mixed> */
    private static function negocioResumido(Servicio $s): array
    {
        return [
            'id' => $s->id,
            'nombre' => $s->nombre,
            'tipo' => $s->tipo,
            'estado' => $s->estado,
            'cliente' => $s->relationLoaded('cliente') && $s->cliente
                ? ['id' => $s->cliente->id, 'razon_social' => $s->cliente->razon_social]
                : ['id' => $s->cliente_id],
            'moneda' => $s->moneda,
            'importe_base' => (float) $s->importe_base,
            'fecha_inicio' => $s->fecha_inicio?->format('Y-m-d'),
            'fecha_fin' => $s->fecha_fin?->format('Y-m-d'),
        ];
    }

    /** @param array<string,mixed> $a */
    private function proximas(array $a): array
    {
        $dias = isset($a['dias']) && is_numeric($a['dias']) ? max(0, min(365, (int) $a['dias'])) : 45;
        $r = CuotasProximas::listar($dias, !empty($a['cliente_id']) ? (int) $a['cliente_id'] : null);

        return [
            'hasta' => $r['hasta'],
            'cuotas' => array_map(static fn (array $c): array => [
                'cuota_id' => $c['id'],
                'negocio' => ['id' => $c['servicio']['id'], 'nombre' => $c['servicio']['nombre']],
                'cliente' => $c['cliente'],
                'etiqueta' => $c['etiqueta'],
                'fecha_prevista' => $c['fecha_prevista'],
                'moneda' => $c['servicio']['moneda'],
                'importe_sin_iva' => $c['importe'],
                'importe_con_iva' => $c['importe_con_iva'],
                'facturacion' => $c['facturacion']['automatica'] ? 'automática' : 'manual',
                'tiene_componentes_variables' => $c['servicio']['tiene_variables'],
                'fecha_cumplida' => $c['fecha_cumplida'],
                'lista_para_facturar_a_mano' => $c['lista_para_facturar'],
            ], $r['items']),
        ];
    }

    // ------------------------------------------------------------
    // Cobranza
    // ------------------------------------------------------------

    /** @param array<string,mixed> $a */
    private function cobranzaPendientes(array $a): array
    {
        $filtros = [];
        if (!empty($a['cliente_id'])) {
            $filtros['cliente_id'] = (int) $a['cliente_id'];
        }
        if (self::texto($a, 'texto') !== null) {
            $filtros['search'] = self::texto($a, 'texto');
        }
        if (!empty($a['solo_vencidas'])) {
            $filtros['vencidas'] = true;
        }
        if (array_key_exists('con_propuesta', $a) && is_bool($a['con_propuesta'])) {
            $filtros['con_propuesta'] = $a['con_propuesta'];
        }
        $facturas = $this->cobranza->pendientes($filtros);

        return [
            'hoy' => date('Y-m-d'),
            'cantidad' => count($facturas),
            'saldo_total' => round(array_sum(array_column($facturas, 'saldo')), 2),
            'facturas' => $facturas,
        ];
    }

    /** @param array<string,mixed> $a */
    private function movimientos(array $a): array
    {
        $filtros = ['page' => self::pagina($a), 'per_page' => 100];
        foreach (['extracto_id', 'tipo', 'texto', 'importe_min', 'importe_max', 'fecha_desde', 'fecha_hasta'] as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $filtros[$k] = $a[$k];
            }
        }
        if (!empty($a['solo_sin_imputar'])) {
            $filtros['sin_imputar'] = true;
        }
        $r = $this->cobranza->movimientos($filtros);

        return [
            'movimientos' => array_map(static fn (array $m): array => [
                'id' => $m['id'],
                'extracto_id' => $m['extracto_id'],
                'banco' => $m['banco'],
                'cuenta' => $m['cuenta'],
                'pagina' => $m['pagina'],
                'fecha' => $m['fecha'],
                'importe' => $m['importe'],
                'tipo' => $m['tipo'],
                'texto' => $m['texto'],
                'disponible' => $m['disponible'],
                'imputado_a' => $m['imputado']['facturas'],
            ], $r['items']),
            'paginacion' => [
                'pagina' => $r['page'],
                'por_pagina' => $r['per_page'],
                'total' => $r['total'],
                'paginas' => (int) ceil($r['total'] / $r['per_page']),
            ],
        ];
    }

    /** @param array<string,mixed> $a */
    private function renglones(array $a): array
    {
        $id = self::entero($a, 'extracto_id');
        $extracto = $this->extractos->buscar($id);
        $filtros = !empty($a['pagina']) ? ['pagina' => (int) $a['pagina']] : [];

        return [
            'extracto' => ['id' => $extracto->id, 'banco' => $extracto->banco, 'cuenta' => $extracto->cuenta, 'paginas' => $extracto->paginas],
            'renglones' => $this->extractos->lineas($id, $filtros)->map(static fn ($l): array => [
                'id' => $l->id,
                'pagina' => $l->pagina,
                'texto' => $l->texto,
                'movimiento' => $l->es_movimiento
                    ? ['fecha' => $l->fecha?->format('Y-m-d'), 'importe' => (float) $l->importe, 'tipo' => $l->tipo]
                    : null,
            ])->all(),
        ];
    }

    /** @param array<string,mixed> $a */
    private function proponer(array $a, User $user, ServerRequestInterface $request): array
    {
        $lista = $a['propuestas'] ?? null;
        if (!is_array($lista) || $lista === [] || !array_is_list($lista) || count($lista) > 50) {
            throw new ValidationException('`propuestas` debe ser una lista de 1 a 50 elementos', ['propuestas' => 'inválido']);
        }

        // Cada propuesta se procesa por separado: una inválida no frena al resto
        $resultados = [];
        $creadas = 0;
        foreach ($lista as $i => $item) {
            if (!is_array($item)) {
                $resultados[] = ['indice' => $i, 'ok' => false, 'error' => 'formato inválido'];
                continue;
            }
            try {
                $p = $this->cobranza->proponer($item, $user, CobranzaPropuesta::ORIGEN_CLAUDE, $request);
                $creadas++;
                $resultados[] = [
                    'indice' => $i,
                    'ok' => true,
                    'propuesta_id' => $p->id,
                    'factura_id' => $p->factura_id,
                    'disposicion' => $p->disposicion,
                    'importe_imputado' => $p->importe_imputado !== null ? (float) $p->importe_imputado : null,
                ];
            } catch (AppException $e) {
                $resultados[] = [
                    'indice' => $i,
                    'ok' => false,
                    'factura_id' => $item['factura_id'] ?? null,
                    'error' => $e->getMessage(),
                    'detalle' => $e->getDetails(),
                ];
            }
        }

        return [
            'creadas' => $creadas,
            'rechazadas' => count($lista) - $creadas,
            'resultados' => $resultados,
            'siguiente_paso' => 'Las propuestas quedaron pendientes de revisión. Una persona las confirma o corrige en ITHub, en Facturas > Cobranza.',
        ];
    }

    /** @param array<string,mixed> $a */
    private function retirar(array $a, User $user, ServerRequestInterface $request): array
    {
        $p = $this->cobranza->descartar(
            self::entero($a, 'propuesta_id'),
            self::texto($a, 'motivo'),
            $user,
            $request,
            CobranzaPropuesta::ORIGEN_CLAUDE,
        );
        return ['propuesta_id' => $p->id, 'estado' => $p->estado];
    }

    // ------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------

    /**
     * @param int[] $clienteIds
     * @return array<int, array{cantidad:int, saldo:float}>
     */
    private function saldosPorCliente(array $clienteIds): array
    {
        if ($clienteIds === []) {
            return [];
        }
        $out = [];
        $rows = FacturaVenta::query()
            ->whereIn('cliente_id', $clienteIds)
            ->where('check_cobranza', false)
            ->whereIn('estado', [FacturaVenta::ESTADO_EMITIDA, FacturaVenta::ESTADO_VENCIDA])
            ->get(['cliente_id', 'importe_total_pesos', 'total_cobrado', 'retenciones']);
        foreach ($rows as $f) {
            $out[$f->cliente_id] ??= ['cantidad' => 0, 'saldo' => 0.0];
            $out[$f->cliente_id]['cantidad']++;
            $out[$f->cliente_id]['saldo'] = round($out[$f->cliente_id]['saldo'] + max(
                0.0,
                (float) $f->importe_total_pesos - (float) $f->total_cobrado - (float) $f->retenciones,
            ), 2);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $a
     * @return array<string,mixed>
     */
    private static function filtrosPeriodo(array $a): array
    {
        $f = [];
        if (in_array($a['periodo'] ?? null, ['mes_actual', 'mes_anterior', 'trimestre', 'anio', 'custom'], true)) {
            $f['periodo'] = $a['periodo'];
        }
        foreach (['fecha_desde', 'fecha_hasta'] as $k) {
            if (isset($a[$k])) {
                if (!is_string($a[$k]) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $a[$k]) !== 1) {
                    throw new ValidationException('Fecha inválida', [$k => 'formato AAAA-MM-DD']);
                }
                $f[$k] = $a[$k];
                $f['periodo'] ??= 'custom';
            }
        }
        if (!empty($a['cliente_id'])) {
            $f['cliente_id'] = (int) $a['cliente_id'];
        }
        return $f;
    }

    /** @param array<string,mixed> $a */
    private static function entero(array $a, string $k): int
    {
        if (!isset($a[$k]) || !is_numeric($a[$k]) || (int) $a[$k] <= 0) {
            throw new ValidationException("Falta `{$k}`", [$k => 'requerido']);
        }
        return (int) $a[$k];
    }

    /** @param array<string,mixed> $a */
    private static function texto(array $a, string $k): ?string
    {
        if (!isset($a[$k]) || !is_string($a[$k])) {
            return null;
        }
        $s = trim($a[$k]);
        return $s === '' ? null : mb_substr($s, 0, 2000);
    }

    /** @param array<string,mixed> $a */
    private static function pagina(array $a): int
    {
        return isset($a['pagina']) && is_numeric($a['pagina']) ? max(1, (int) $a['pagina']) : 1;
    }

    /** @return array<string,int> */
    private static function paginacion(\Illuminate\Contracts\Pagination\LengthAwarePaginator $p): array
    {
        return [
            'pagina' => $p->currentPage(),
            'por_pagina' => $p->perPage(),
            'total' => $p->total(),
            'paginas' => $p->lastPage(),
        ];
    }
}
