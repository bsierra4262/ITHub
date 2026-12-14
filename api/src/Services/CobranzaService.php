<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Builder;
use ITHub\Api\Exceptions\ConflictException;
use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\Auditoria;
use ITHub\Api\Models\CobranzaPropuesta;
use ITHub\Api\Models\ExtractoLinea;
use ITHub\Api\Models\FacturaVenta;
use ITHub\Api\Models\User;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Gestión de cobranza asistida.
 *
 * Claude (por el conector MCP) o una persona dejan PROPUESTAS sobre las facturas
 * pendientes: "pago verificado" con el movimiento del extracto que lo respalda,
 * "sigue impago" o "con error". Una propuesta no toca la factura. Recién cuando
 * una persona la CONFIRMA desde la web se imputa el pago.
 *
 * Convención de importes de la factura:
 *  - total_cobrado: lo que efectivamente entró al banco (suma de pagos imputados)
 *  - retenciones:   lo que el cliente retuvo (no entra al banco)
 *  - saldo = importe_total_pesos - total_cobrado - retenciones
 *
 * Casos que se resuelven con varias propuestas:
 *  - un pago que cubre varias facturas: una propuesta por factura sobre el mismo
 *    renglón, cada una con su `importe_imputado`;
 *  - una factura cobrada en varios pagos: una propuesta por pago;
 *  - pago parcial: se confirma y la factura queda con saldo (no se marca cobrada).
 */
final class CobranzaService
{
    private const TOLERANCIA = 0.01;
    private const LARGO_TEXTO = 4000;

    public function __construct(private readonly AuditoriaService $audit)
    {
    }

    // ------------------------------------------------------------
    // Lectura
    // ------------------------------------------------------------

    /**
     * Facturas pendientes de cobro, con las propuestas que esperan revisión.
     *
     * @param array<string,mixed> $filtros cliente_id, search, con_propuesta (bool), vencidas (bool)
     * @return array<int, array<string,mixed>>
     */
    public function pendientes(array $filtros = []): array
    {
        $q = FacturaVenta::query()
            ->with('cliente:id,razon_social,cuit')
            ->where('check_cobranza', false)
            ->whereIn('estado', [FacturaVenta::ESTADO_EMITIDA, FacturaVenta::ESTADO_VENCIDA]);

        if (!empty($filtros['cliente_id'])) {
            $q->where('cliente_id', (int) $filtros['cliente_id']);
        }
        $search = trim((string) ($filtros['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes(mb_substr($search, 0, 100), '%_\\') . '%';
            $q->where(function (Builder $w) use ($like): void {
                $w->where('numero_factura', 'like', $like)
                    ->orWhere('detalle_factura', 'like', $like)
                    ->orWhere('cuit', 'like', $like)
                    ->orWhereHas('cliente', fn (Builder $c) => $c->where('razon_social', 'like', $like));
            });
        }
        if (filter_var($filtros['vencidas'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $q->whereNotNull('vencimiento')->where('vencimiento', '<', date('Y-m-d'));
        }
        if (array_key_exists('con_propuesta', $filtros) && $filtros['con_propuesta'] !== null && $filtros['con_propuesta'] !== '') {
            $pendientes = CobranzaPropuesta::query()->select('factura_id')
                ->where('estado', CobranzaPropuesta::ESTADO_PENDIENTE);
            filter_var($filtros['con_propuesta'], FILTER_VALIDATE_BOOLEAN)
                ? $q->whereIn('id', $pendientes)
                : $q->whereNotIn('id', $pendientes);
        }

        $facturas = $q->orderByRaw('vencimiento IS NULL')->orderBy('vencimiento')->orderBy('id')->limit(1000)->get();
        $ids = $facturas->pluck('id')->all();

        $propuestas = $ids === [] ? collect() : CobranzaPropuesta::query()
            ->with(['linea.extracto', 'creador:id,nombre,apellido'])
            ->whereIn('factura_id', $ids)
            ->where('estado', CobranzaPropuesta::ESTADO_PENDIENTE)
            ->orderBy('id')
            ->get()
            ->groupBy('factura_id');

        // Última revisión sin pago ("sigue impago" / "con error" ya vistos por una persona)
        $revisiones = $ids === [] ? collect() : CobranzaPropuesta::query()
            ->with('revisor:id,nombre,apellido')
            ->whereIn('factura_id', $ids)
            ->where('estado', CobranzaPropuesta::ESTADO_CONFIRMADA)
            ->where('disposicion', '!=', CobranzaPropuesta::DISP_PAGO_VERIFICADO)
            ->orderByDesc('revisado_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('factura_id');

        $out = [];
        foreach ($facturas as $f) {
            $fila = $this->presentarFactura($f);
            $fila['propuestas'] = array_map(
                fn (CobranzaPropuesta $p): array => $this->presentarPropuesta($p),
                ($propuestas[$f->id] ?? collect())->all(),
            );
            $ultima = ($revisiones[$f->id] ?? collect())->first();
            $fila['ultima_revision'] = $ultima === null ? null : [
                'disposicion' => $ultima->disposicion,
                'fecha' => $ultima->revisado_at?->format('Y-m-d'),
                'por' => $ultima->revisor ? trim($ultima->revisor->nombre . ' ' . $ultima->revisor->apellido) : null,
                'nota' => $ultima->nota_revision ?? $ultima->criterio,
            ];
            $out[] = $fila;
        }
        return $out;
    }

    /**
     * Una factura con todo su historial de propuestas (revisadas o no).
     *
     * @return array<string,mixed>
     */
    public function detalleFactura(int $facturaId): array
    {
        $factura = FacturaVenta::query()->with('cliente')->find($facturaId);
        if ($factura === null) {
            throw new NotFoundException('Factura no encontrada');
        }

        $fila = $this->presentarFactura($factura);
        $cliente = $factura->cliente;
        $fila['contacto_cobranza'] = [
            'mail' => $factura->mail_gestion_cobranza ?: $cliente?->mail_gestion_cobranza,
            'contacto' => $factura->contacto_gestion_cobranza ?: $cliente?->contacto_gestion_cobranza,
            'telefono' => $factura->telefono_contacto_cobranza ?: $cliente?->telefono_contacto_cobranza,
        ];
        $fila['observaciones'] = $factura->observaciones;
        $fila['banco'] = $factura->banco;
        $fila['fecha_pago'] = $factura->fecha_pago?->format('Y-m-d');
        $fila['propuestas'] = CobranzaPropuesta::query()
            ->with(['linea.extracto', 'creador:id,nombre,apellido', 'revisor:id,nombre,apellido'])
            ->where('factura_id', $facturaId)
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (CobranzaPropuesta $p): array => $this->presentarPropuesta($p))
            ->all();

        return $fila;
    }

    /**
     * Busca movimientos entre los extractos cargados.
     *
     * @param array<string,mixed> $filtros extracto_id, tipo (credito|debito|desconocido|todos),
     *        texto, importe_min, importe_max, fecha_desde, fecha_hasta, sin_imputar (bool), page, per_page
     * @return array{items: array<int, array<string,mixed>>, total:int, page:int, per_page:int}
     */
    public function movimientos(array $filtros = []): array
    {
        $q = ExtractoLinea::query()
            ->with('extracto:id,banco,cuenta,periodo_desde,periodo_hasta')
            ->where('es_movimiento', true)
            ->whereHas('extracto');

        if (!empty($filtros['extracto_id'])) {
            $q->where('extracto_id', (int) $filtros['extracto_id']);
        }
        $tipo = (string) ($filtros['tipo'] ?? 'credito');
        if (in_array($tipo, ['credito', 'debito', 'desconocido'], true)) {
            $q->where('tipo', $tipo);
        } elseif ($tipo === 'no_debito') {
            $q->where('tipo', '!=', 'debito');
        }
        $texto = trim((string) ($filtros['texto'] ?? ''));
        if ($texto !== '') {
            $q->where('texto', 'like', '%' . addcslashes(mb_substr($texto, 0, 100), '%_\\') . '%');
        }
        foreach (['importe_min' => '>=', 'importe_max' => '<='] as $k => $op) {
            if (isset($filtros[$k]) && is_numeric($filtros[$k])) {
                $q->where('importe', $op, round((float) $filtros[$k], 2));
            }
        }
        foreach (['fecha_desde' => '>=', 'fecha_hasta' => '<='] as $k => $op) {
            if (!empty($filtros[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filtros[$k]) === 1) {
                $q->where('fecha', $op, (string) $filtros[$k]);
            }
        }
        if (filter_var($filtros['sin_imputar'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $q->whereNotIn('id', CobranzaPropuesta::query()->select('extracto_linea_id')
                ->whereNotNull('extracto_linea_id')
                ->whereIn('estado', [CobranzaPropuesta::ESTADO_PENDIENTE, CobranzaPropuesta::ESTADO_CONFIRMADA])
                ->where('disposicion', CobranzaPropuesta::DISP_PAGO_VERIFICADO));
        }

        $page = max(1, (int) ($filtros['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($filtros['per_page'] ?? 100)));
        $total = (clone $q)->count();
        $lineas = $q->orderBy('fecha')->orderBy('extracto_id')->orderBy('orden')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();

        $imputado = $this->imputadoPorLinea($lineas->pluck('id')->all());

        $items = [];
        foreach ($lineas as $l) {
            $fila = $this->presentarLinea($l);
            $fila['imputado'] = $imputado[$l->id] ?? ['confirmado' => 0.0, 'propuesto' => 0.0, 'facturas' => []];
            $fila['disponible'] = round(max(0.0, (float) $l->importe
                - $fila['imputado']['confirmado'] - $fila['imputado']['propuesto']), 2);
            $items[] = $fila;
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    // ------------------------------------------------------------
    // Propuestas
    // ------------------------------------------------------------

    /**
     * Crea una propuesta. NO modifica la factura.
     *
     * @param array<string,mixed> $data factura_id, disposicion, criterio, extracto_linea_id,
     *        movimiento{fecha,importe,texto,banco}, importe_imputado, retenciones
     */
    public function proponer(array $data, User $user, string $origen, ?ServerRequestInterface $request = null): CobranzaPropuesta
    {
        $errores = [];

        $factura = FacturaVenta::query()->find((int) ($data['factura_id'] ?? 0));
        if ($factura === null) {
            throw new NotFoundException('Factura no encontrada');
        }
        if (in_array($factura->estado, [FacturaVenta::ESTADO_ANULADA, FacturaVenta::ESTADO_BORRADOR], true)) {
            throw new ConflictException('La factura está anulada o en borrador: no se gestiona su cobranza', 'FACTURA_NO_GESTIONABLE');
        }
        if ($factura->check_cobranza) {
            throw new ConflictException('La factura ya está marcada como cobrada', 'FACTURA_YA_COBRADA');
        }

        $disposicion = (string) ($data['disposicion'] ?? '');
        if (!in_array($disposicion, CobranzaPropuesta::DISPOSICIONES, true)) {
            $errores['disposicion'] = 'debe ser pago_verificado, sigue_impago o con_error';
        }

        $criterio = self::texto($data['criterio'] ?? null);
        if ($criterio === null && ($origen === CobranzaPropuesta::ORIGEN_CLAUDE || $disposicion === CobranzaPropuesta::DISP_CON_ERROR)) {
            $errores['criterio'] = 'requerido: explicá por qué proponés esta disposición';
        }

        $mov = $this->resolverMovimiento($data, $errores);

        $importeImputado = null;
        $retenciones = null;
        if ($disposicion === CobranzaPropuesta::DISP_PAGO_VERIFICADO) {
            if ($mov['importe'] === null || $mov['fecha'] === null) {
                $errores['movimiento'] = 'un pago verificado necesita el movimiento del extracto '
                    . '(extracto_linea_id, o fecha, importe y texto transcriptos)';
            }
            $importeImputado = self::importe($data['importe_imputado'] ?? $mov['importe'], 'importe_imputado', $errores, false);
            if ($importeImputado !== null && $mov['importe'] !== null && $importeImputado > $mov['importe'] + self::TOLERANCIA) {
                $errores['importe_imputado'] = 'no puede superar el importe del movimiento';
            }
            $retenciones = self::importe($data['retenciones'] ?? 0, 'retenciones', $errores, true);
        }

        if ($errores !== []) {
            throw new ValidationException('Propuesta inválida', $errores);
        }

        $propuesta = Capsule::connection()->transaction(function () use (
            $factura, $disposicion, $origen, $mov, $importeImputado, $retenciones, $criterio, $user
        ): CobranzaPropuesta {
            // Lo último que dijo el mismo origen reemplaza lo anterior sin revisar:
            // una disposición sin pago pisa todo; un pago pisa los "sin pago" y el
            // mismo movimiento propuesto antes.
            $previas = CobranzaPropuesta::query()
                ->where('factura_id', $factura->id)
                ->where('estado', CobranzaPropuesta::ESTADO_PENDIENTE)
                ->where('origen', $origen)
                ->get();
            foreach ($previas as $previa) {
                $mismoMovimiento = $previa->disposicion === CobranzaPropuesta::DISP_PAGO_VERIFICADO
                    && (
                        ($mov['linea_id'] !== null && $previa->extracto_linea_id === $mov['linea_id'])
                        || ($mov['linea_id'] === null && $previa->extracto_linea_id === null
                            && $previa->mov_fecha?->format('Y-m-d') === $mov['fecha']
                            && abs((float) $previa->mov_importe - (float) $mov['importe']) <= self::TOLERANCIA)
                    );
                if ($disposicion !== CobranzaPropuesta::DISP_PAGO_VERIFICADO
                    || $previa->disposicion !== CobranzaPropuesta::DISP_PAGO_VERIFICADO
                    || $mismoMovimiento) {
                    $previa->estado = CobranzaPropuesta::ESTADO_REEMPLAZADA;
                    $previa->save();
                }
            }

            return CobranzaPropuesta::create([
                'factura_id' => $factura->id,
                'disposicion' => $disposicion,
                'estado' => CobranzaPropuesta::ESTADO_PENDIENTE,
                'origen' => $origen,
                'extracto_linea_id' => $mov['linea_id'],
                'mov_fecha' => $mov['fecha'],
                'mov_importe' => $mov['importe'],
                'mov_texto' => $mov['texto'],
                'mov_banco' => $mov['banco'],
                'importe_imputado' => $importeImputado,
                'retenciones' => $retenciones,
                'criterio' => $criterio,
                'created_by' => $user->id,
            ]);
        });

        $this->audit->log($user->id, 'cobranza_propuesta', $propuesta->id, Auditoria::ACCION_CREAR, [
            'factura_id' => $factura->id,
            'numero_factura' => $factura->numero_factura,
            'disposicion' => $disposicion,
            'origen' => $origen,
            'importe_imputado' => $importeImputado,
            'extracto_linea_id' => $mov['linea_id'],
        ], $request);

        return $propuesta->fresh(['linea.extracto', 'creador:id,nombre,apellido']);
    }

    /**
     * Una persona confirma la propuesta (tal cual o corregida). Si es un pago,
     * se imputa a la factura.
     *
     * @param array<string,mixed> $data correcciones opcionales: disposicion, extracto_linea_id,
     *        movimiento{...}, importe_imputado, retenciones, nota_revision, cierra (bool|null)
     * @return array{propuesta: array<string,mixed>, factura: array<string,mixed>}
     */
    public function confirmar(int $id, array $data, User $user, ServerRequestInterface $request): array
    {
        $resultado = Capsule::connection()->transaction(function () use ($id, $data, $user): array {
            $propuesta = CobranzaPropuesta::query()->lockForUpdate()->find($id);
            if ($propuesta === null) {
                throw new NotFoundException('Propuesta no encontrada');
            }
            if ($propuesta->estado !== CobranzaPropuesta::ESTADO_PENDIENTE) {
                throw new ConflictException('La propuesta ya fue revisada', 'PROPUESTA_YA_REVISADA');
            }
            $factura = FacturaVenta::query()->lockForUpdate()->find($propuesta->factura_id);
            if ($factura === null) {
                throw new NotFoundException('Factura no encontrada');
            }

            $errores = [];
            $corregido = [];

            // --- Disposición final ---
            $disposicion = (string) ($data['disposicion'] ?? $propuesta->disposicion);
            if (!in_array($disposicion, CobranzaPropuesta::DISPOSICIONES, true)) {
                $errores['disposicion'] = 'debe ser pago_verificado, sigue_impago o con_error';
            }
            $nota = self::texto($data['nota_revision'] ?? null);
            if ($disposicion !== $propuesta->disposicion) {
                $corregido['disposicion'] = [$propuesta->disposicion, $disposicion];
                if ($nota === null) {
                    $errores['nota_revision'] = 'al cambiar la disposición, dejá escrito el criterio';
                }
            }

            $aplicado = null;
            if ($disposicion === CobranzaPropuesta::DISP_PAGO_VERIFICADO) {
                if ($factura->check_cobranza) {
                    throw new ConflictException('La factura ya está marcada como cobrada', 'FACTURA_YA_COBRADA');
                }
                if (in_array($factura->estado, [FacturaVenta::ESTADO_ANULADA, FacturaVenta::ESTADO_BORRADOR], true)) {
                    throw new ConflictException('La factura está anulada o en borrador', 'FACTURA_NO_GESTIONABLE');
                }

                // --- Movimiento: el propuesto, o el que eligió quien revisa ---
                $cambiaMovimiento = array_key_exists('extracto_linea_id', $data) || isset($data['movimiento']);
                if ($cambiaMovimiento) {
                    $mov = $this->resolverMovimiento($data, $errores);
                    if ($mov['linea_id'] !== $propuesta->extracto_linea_id
                        || $mov['fecha'] !== $propuesta->mov_fecha?->format('Y-m-d')
                        || abs((float) $mov['importe'] - (float) $propuesta->mov_importe) > self::TOLERANCIA) {
                        $corregido['movimiento'] = true;
                    }
                } else {
                    $mov = [
                        'linea_id' => $propuesta->extracto_linea_id,
                        'fecha' => $propuesta->mov_fecha?->format('Y-m-d'),
                        'importe' => $propuesta->mov_importe !== null ? (float) $propuesta->mov_importe : null,
                        'texto' => $propuesta->mov_texto,
                        'banco' => $propuesta->mov_banco,
                    ];
                }
                if ($mov['importe'] === null || $mov['fecha'] === null) {
                    $errores['movimiento'] = 'para confirmar un pago hace falta la fecha y el importe del movimiento';
                }

                $importe = self::importe(
                    $data['importe_imputado'] ?? $propuesta->importe_imputado ?? $mov['importe'],
                    'importe_imputado',
                    $errores,
                    false,
                );
                if ($importe !== null && $mov['importe'] !== null && $importe > $mov['importe'] + self::TOLERANCIA) {
                    $errores['importe_imputado'] = 'no puede superar el importe del movimiento';
                }
                $retenciones = self::importe($data['retenciones'] ?? $propuesta->retenciones ?? 0, 'retenciones', $errores, true);

                if ($errores !== []) {
                    throw new ValidationException('No se pudo confirmar', $errores);
                }

                if ($propuesta->importe_imputado !== null && abs((float) $propuesta->importe_imputado - $importe) > self::TOLERANCIA) {
                    $corregido['importe_imputado'] = [(float) $propuesta->importe_imputado, $importe];
                }
                if (abs((float) ($propuesta->retenciones ?? 0) - $retenciones) > self::TOLERANCIA) {
                    $corregido['retenciones'] = [(float) ($propuesta->retenciones ?? 0), $retenciones];
                }

                // --- Imputar a la factura ---
                $antes = [
                    'total_cobrado' => (float) $factura->total_cobrado,
                    'retenciones' => (float) $factura->retenciones,
                    'fecha_pago' => $factura->fecha_pago?->format('Y-m-d'),
                    'check_cobranza' => (bool) $factura->check_cobranza,
                ];
                $cobrado = round($antes['total_cobrado'] + $importe, 2);
                $retenido = round($antes['retenciones'] + $retenciones, 2);
                $saldo = round((float) $factura->importe_total_pesos - $cobrado - $retenido, 2);

                // ¿Queda cobrada? Lo decide quien revisa; si no dice nada, cuando no queda saldo.
                $cierra = array_key_exists('cierra', $data) && $data['cierra'] !== null
                    ? filter_var($data['cierra'], FILTER_VALIDATE_BOOLEAN)
                    : $saldo <= self::TOLERANCIA;

                $factura->total_cobrado = $cobrado;
                $factura->retenciones = $retenido;
                $fechaPagoPrevia = $antes['fecha_pago'];
                $factura->fecha_pago = $fechaPagoPrevia !== null && $fechaPagoPrevia > $mov['fecha'] ? $fechaPagoPrevia : $mov['fecha'];
                if ($mov['banco'] !== null && $mov['banco'] !== '') {
                    $factura->banco = mb_substr($mov['banco'], 0, 100);
                }
                if ($cierra) {
                    $factura->check_cobranza = true;
                    $factura->check_cobranza_user_id = $user->id;
                    $factura->check_cobranza_fecha = date('Y-m-d H:i:s');
                    $factura->estado = FacturaVenta::ESTADO_COBRADA;
                }
                $factura->updated_by = $user->id;
                $factura->save();

                $aplicado = [
                    'total_cobrado' => [$antes['total_cobrado'], $cobrado],
                    'retenciones' => [$antes['retenciones'], $retenido],
                    'fecha_pago' => [$antes['fecha_pago'], $factura->fecha_pago?->format('Y-m-d')],
                    'check_cobranza' => [$antes['check_cobranza'], $cierra],
                    'saldo' => $saldo,
                ];

                $propuesta->extracto_linea_id = $mov['linea_id'];
                $propuesta->mov_fecha = $mov['fecha'];
                $propuesta->mov_importe = $mov['importe'];
                $propuesta->mov_texto = $mov['texto'];
                $propuesta->mov_banco = $mov['banco'];
                $propuesta->importe_imputado = $importe;
                $propuesta->retenciones = $retenciones;

                // Las otras propuestas de esta factura dejan de tener sentido si quedó cobrada
                if ($cierra) {
                    CobranzaPropuesta::query()
                        ->where('factura_id', $factura->id)
                        ->where('estado', CobranzaPropuesta::ESTADO_PENDIENTE)
                        ->where('id', '!=', $propuesta->id)
                        ->update(['estado' => CobranzaPropuesta::ESTADO_REEMPLAZADA, 'updated_at' => date('Y-m-d H:i:s')]);
                }
            } else {
                if ($errores !== []) {
                    throw new ValidationException('No se pudo confirmar', $errores);
                }
                // Sin pago: no se toca la factura; queda registrado quién lo revisó.
                $propuesta->importe_imputado = null;
                $propuesta->retenciones = null;
            }

            if ($corregido !== []) {
                $aplicado = ($aplicado ?? []) + ['corregido' => $corregido];
            }

            $propuesta->disposicion = $disposicion;
            $propuesta->estado = CobranzaPropuesta::ESTADO_CONFIRMADA;
            $propuesta->nota_revision = $nota;
            $propuesta->aplicado = $aplicado;
            $propuesta->revisado_por = $user->id;
            $propuesta->revisado_at = date('Y-m-d H:i:s');
            $propuesta->save();

            return [$propuesta, $factura, $aplicado];
        });

        /** @var CobranzaPropuesta $propuesta */
        /** @var FacturaVenta $factura */
        [$propuesta, $factura, $aplicado] = $resultado;

        $this->audit->log($user->id, 'cobranza_propuesta', $propuesta->id, Auditoria::ACCION_EDITAR, [
            'accion' => 'confirmar',
            'factura_id' => $factura->id,
            'disposicion' => $propuesta->disposicion,
            'origen' => $propuesta->origen,
            'aplicado' => $aplicado,
        ], $request);

        if ($propuesta->disposicion === CobranzaPropuesta::DISP_PAGO_VERIFICADO) {
            $cerro = (bool) ($aplicado['check_cobranza'][1] ?? false);
            $this->audit->log(
                $user->id,
                'factura',
                $factura->id,
                $cerro ? Auditoria::ACCION_MARCAR_COBRADA : Auditoria::ACCION_EDITAR,
                [
                    'via' => 'cobranza_propuesta',
                    'propuesta_id' => $propuesta->id,
                    'value' => $cerro,
                    'total_cobrado' => $aplicado['total_cobrado'] ?? null,
                    'retenciones' => $aplicado['retenciones'] ?? null,
                    'fecha_pago' => $aplicado['fecha_pago'] ?? null,
                ],
                $request,
            );
        }

        return [
            'propuesta' => $this->presentarPropuesta($propuesta->fresh(['linea.extracto', 'creador:id,nombre,apellido', 'revisor:id,nombre,apellido'])),
            'factura' => $this->presentarFactura($factura->fresh(['cliente:id,razon_social,cuit'])),
        ];
    }

    /**
     * Descarta una propuesta sin revisar. Con `$soloPropias`, solo las creadas por
     * el mismo usuario y origen (lo usa el conector: Claude retira lo que propuso).
     */
    public function descartar(
        int $id,
        ?string $nota,
        User $user,
        ?ServerRequestInterface $request = null,
        ?string $soloOrigen = null,
    ): CobranzaPropuesta {
        $propuesta = CobranzaPropuesta::query()->find($id);
        if ($propuesta === null) {
            throw new NotFoundException('Propuesta no encontrada');
        }
        if ($propuesta->estado !== CobranzaPropuesta::ESTADO_PENDIENTE) {
            throw new ConflictException('La propuesta ya fue revisada', 'PROPUESTA_YA_REVISADA');
        }
        if ($soloOrigen !== null && ($propuesta->origen !== $soloOrigen || $propuesta->created_by !== $user->id)) {
            throw new ConflictException('Solo se pueden retirar las propuestas propias', 'PROPUESTA_AJENA');
        }

        $propuesta->estado = CobranzaPropuesta::ESTADO_DESCARTADA;
        $propuesta->nota_revision = self::texto($nota);
        $propuesta->revisado_por = $user->id;
        $propuesta->revisado_at = date('Y-m-d H:i:s');
        $propuesta->save();

        $this->audit->log($user->id, 'cobranza_propuesta', $propuesta->id, Auditoria::ACCION_EDITAR, [
            'accion' => $soloOrigen !== null ? 'retirar' : 'descartar',
            'factura_id' => $propuesta->factura_id,
            'disposicion' => $propuesta->disposicion,
            'origen' => $propuesta->origen,
        ], $request);

        return $propuesta;
    }

    // ------------------------------------------------------------
    // Presentación
    // ------------------------------------------------------------

    /** @return array<string,mixed> */
    public function presentarFactura(FacturaVenta $f): array
    {
        $total = (float) $f->importe_total_pesos;
        $cobrado = (float) $f->total_cobrado;
        $retenciones = (float) $f->retenciones;
        $hoy = new \DateTimeImmutable('today');
        $diasVencida = null;
        if ($f->vencimiento !== null) {
            $venc = new \DateTimeImmutable($f->vencimiento->format('Y-m-d'));
            $diasVencida = (int) $venc->diff($hoy)->format('%r%a');
        }

        return [
            'id' => $f->id,
            'numero_factura' => $f->numero_factura,
            'tipo' => $f->tipo,
            'cliente' => $f->cliente ? [
                'id' => $f->cliente->id,
                'razon_social' => $f->cliente->razon_social,
                'cuit' => $f->cliente->cuit,
            ] : null,
            'moneda' => $f->moneda,
            'importe_con_iva' => (float) $f->importe_con_iva,
            'tdc' => $f->tdc !== null ? (float) $f->tdc : null,
            'importe_total_pesos' => $total,
            'total_cobrado' => $cobrado,
            'retenciones' => $retenciones,
            'saldo' => round(max(0.0, $total - $cobrado - $retenciones), 2),
            'fecha_factura' => $f->fecha_factura?->format('Y-m-d'),
            'fecha_envio' => $f->fecha_envio?->format('Y-m-d'),
            'vencimiento' => $f->vencimiento?->format('Y-m-d'),
            'dias_vencida' => $diasVencida,
            'mes_cubierto' => $f->mes_cubierto,
            'detalle_factura' => $f->detalle_factura !== null ? mb_substr((string) $f->detalle_factura, 0, 400) : null,
            'estado' => $f->estado,
            'check_cobranza' => (bool) $f->check_cobranza,
        ];
    }

    /** @return array<string,mixed> */
    public function presentarPropuesta(CobranzaPropuesta $p): array
    {
        $linea = $p->relationLoaded('linea') ? $p->linea : null;
        $extracto = $linea?->extracto;

        return [
            'id' => $p->id,
            'factura_id' => $p->factura_id,
            'disposicion' => $p->disposicion,
            'estado' => $p->estado,
            'origen' => $p->origen,
            'criterio' => $p->criterio,
            'nota_revision' => $p->nota_revision,
            'importe_imputado' => $p->importe_imputado !== null ? (float) $p->importe_imputado : null,
            'retenciones' => $p->retenciones !== null ? (float) $p->retenciones : null,
            'movimiento' => $p->mov_importe === null && $p->extracto_linea_id === null ? null : [
                'fecha' => $p->mov_fecha?->format('Y-m-d'),
                'importe' => $p->mov_importe !== null ? (float) $p->mov_importe : null,
                'texto' => $p->mov_texto,
                'banco' => $p->mov_banco,
                // Renglón del extracto cargado (null = transcripto desde el chat)
                'linea' => $linea !== null && $extracto !== null ? $this->presentarLinea($linea) : null,
            ],
            'creado_por' => $p->relationLoaded('creador') && $p->creador
                ? trim($p->creador->nombre . ' ' . $p->creador->apellido) : null,
            'created_at' => $p->created_at?->format('Y-m-d H:i'),
            'revisado_por' => $p->relationLoaded('revisor') && $p->revisor
                ? trim($p->revisor->nombre . ' ' . $p->revisor->apellido) : null,
            'revisado_at' => $p->revisado_at?->format('Y-m-d H:i'),
            'aplicado' => $p->aplicado,
        ];
    }

    /** @return array<string,mixed> */
    public function presentarLinea(ExtractoLinea $l): array
    {
        $e = $l->relationLoaded('extracto') ? $l->extracto : null;
        return [
            'id' => $l->id,
            'extracto_id' => $l->extracto_id,
            'banco' => $e?->banco,
            'cuenta' => $e?->cuenta,
            'pagina' => $l->pagina,
            'orden' => $l->orden,
            'texto' => $l->texto,
            'fecha' => $l->fecha?->format('Y-m-d'),
            'importe' => $l->importe !== null ? (float) $l->importe : null,
            'tipo' => $l->tipo,
            'x0' => (float) $l->x0,
            'y0' => (float) $l->y0,
            'x1' => (float) $l->x1,
            'y1' => (float) $l->y1,
        ];
    }

    // ------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------

    /**
     * Movimiento que respalda la propuesta: un renglón de un extracto cargado
     * (con la posibilidad de corregir la interpretación automática) o los datos
     * transcriptos a mano.
     *
     * @param array<string,mixed> $data
     * @param array<string,string> $errores
     * @return array{linea_id:?int, fecha:?string, importe:?float, texto:?string, banco:?string}
     */
    private function resolverMovimiento(array $data, array &$errores): array
    {
        $m = is_array($data['movimiento'] ?? null) ? $data['movimiento'] : [];
        $out = ['linea_id' => null, 'fecha' => null, 'importe' => null, 'texto' => null, 'banco' => null];

        $lineaId = (int) ($data['extracto_linea_id'] ?? 0);
        if ($lineaId > 0) {
            $linea = ExtractoLinea::query()->with('extracto:id,banco,cuenta')->find($lineaId);
            if ($linea === null || $linea->extracto === null) {
                $errores['extracto_linea_id'] = 'no existe ese renglón de extracto';
                return $out;
            }
            $out['linea_id'] = $linea->id;
            $out['fecha'] = $linea->fecha?->format('Y-m-d');
            $out['importe'] = $linea->importe !== null ? (float) $linea->importe : null;
            $out['texto'] = $linea->texto;
            $out['banco'] = $linea->extracto->banco;
        }

        // Datos transcriptos (o corrección de lo que se interpretó del renglón)
        if (isset($m['fecha']) && $m['fecha'] !== '') {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $m['fecha']);
            if ($d === false || $d->format('Y-m-d') !== (string) $m['fecha']) {
                $errores['movimiento.fecha'] = 'fecha inválida (AAAA-MM-DD)';
            } else {
                $out['fecha'] = $d->format('Y-m-d');
            }
        }
        if (isset($m['importe']) && $m['importe'] !== '') {
            $imp = self::importe($m['importe'], 'movimiento.importe', $errores, false);
            if ($imp !== null) {
                $out['importe'] = $imp;
            }
        }
        if ($out['linea_id'] === null) {
            $out['texto'] = self::texto($m['texto'] ?? null, 600);
            $out['banco'] = self::texto($m['banco'] ?? null, 80);
        } elseif (isset($m['banco']) && self::texto($m['banco'], 80) !== null) {
            $out['banco'] = self::texto($m['banco'], 80);
        }

        return $out;
    }

    /**
     * Cuánto de cada renglón ya está imputado (confirmado) o propuesto.
     *
     * @param int[] $lineaIds
     * @return array<int, array{confirmado:float, propuesto:float, facturas: array<int, array<string,mixed>>}>
     */
    private function imputadoPorLinea(array $lineaIds): array
    {
        if ($lineaIds === []) {
            return [];
        }
        $rows = CobranzaPropuesta::query()
            ->with('factura:id,numero_factura')
            ->whereIn('extracto_linea_id', $lineaIds)
            ->where('disposicion', CobranzaPropuesta::DISP_PAGO_VERIFICADO)
            ->whereIn('estado', [CobranzaPropuesta::ESTADO_PENDIENTE, CobranzaPropuesta::ESTADO_CONFIRMADA])
            ->get();

        $out = [];
        foreach ($rows as $p) {
            $k = (int) $p->extracto_linea_id;
            $out[$k] ??= ['confirmado' => 0.0, 'propuesto' => 0.0, 'facturas' => []];
            $importe = (float) ($p->importe_imputado ?? 0);
            $clave = $p->estado === CobranzaPropuesta::ESTADO_CONFIRMADA ? 'confirmado' : 'propuesto';
            $out[$k][$clave] = round($out[$k][$clave] + $importe, 2);
            $out[$k]['facturas'][] = [
                'factura_id' => $p->factura_id,
                'numero_factura' => $p->factura?->numero_factura,
                'importe' => $importe,
                'estado' => $p->estado,
            ];
        }
        return $out;
    }

    /** @param array<string,string> $errores */
    private static function importe(mixed $v, string $campo, array &$errores, bool $permiteCero): ?float
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if ($v === null || $v === '' || !is_numeric($v)) {
            $errores[$campo] = 'importe inválido';
            return null;
        }
        $n = round((float) $v, 2);
        if ($n < 0 || (!$permiteCero && $n <= 0) || $n > 999999999999.99) {
            $errores[$campo] = $permiteCero ? 'no puede ser negativo' : 'debe ser mayor a cero';
            return null;
        }
        return $n;
    }

    private static function texto(mixed $v, int $max = self::LARGO_TEXTO): ?string
    {
        if (!is_string($v) && !is_numeric($v)) {
            return null;
        }
        $s = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v));
        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}
