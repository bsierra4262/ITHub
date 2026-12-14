<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\Auditoria;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioAjuste;
use ITHub\Api\Models\ServicioComponente;
use ITHub\Api\Models\ServicioCuota;
use ITHub\Api\Models\User;
use ITHub\Api\Validators\ServicioAjusteValidator;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Gestiona el ciclo de vida de los ajustes de tarifa de un servicio.
 *
 * Workflow:
 *  1) create(): valida + calcula importes (modo monto ↔ porcentaje) +
 *     resuelve cuota_desde_id (si no viene, usa la primera cuota pendiente
 *     con fecha_prevista >= fecha_aplicacion) + persiste en aplicado=false.
 *     Si tipo='espontaneo' y fecha_aplicacion <= hoy → aplica automáticamente.
 *  2) aplicar(): efectiviza el ajuste — actualiza importe_base del servicio
 *     + actualiza importes de cuotas pendientes >= cuota_desde_id +
 *     marca como aplicado=true.
 *
 * Solo se aplica a mantenimientos.
 * Las cuotas facturadas / omitidas / canceladas NUNCA se tocan.
 */
final class ServicioAjusteService
{
    public function __construct(
        private readonly AuditoriaService $audit
    ) {
    }

    /**
     * @param array<string,mixed> $data
     */
    public function create(
        int $servicioId,
        array $data,
        User $user,
        ServerRequestInterface $request
    ): ServicioAjuste {
        $servicio = Servicio::find($servicioId);
        if ($servicio === null) {
            throw new NotFoundException('Servicio no encontrado');
        }
        if (!$servicio->esMantenimiento()) {
            throw new ValidationException(
                'Solo los servicios de mantenimiento aceptan ajustes',
                ['tipo' => 'solo mantenimiento']
            );
        }
        if ($servicio->estado !== Servicio::ESTADO_ACTIVO) {
            throw new ValidationException(
                'El servicio no está activo',
                ['estado' => $servicio->estado]
            );
        }

        $clean = ServicioAjusteValidator::validateCreate($data);

        $importeAnterior = (float) $servicio->importe_base;

        // Servicios con componentes: el ajuste se resuelve componente por componente
        // (un % general que se puede corregir a mano) y el total es la suma de los fijos.
        $componentesServicio = $servicio->componentesActivos()->get();
        $snapshot = null;
        if ($componentesServicio->isEmpty() && !empty($clean['componentes'])) {
            throw new ValidationException(
                'El servicio no tiene componentes: cargá el ajuste por monto o por porcentaje',
                ['componentes' => 'no aplica']
            );
        }

        // Calcular importe_nuevo y porcentaje_variacion
        if ($componentesServicio->isNotEmpty()) {
            [$snapshot, $importeNuevo] = $this->resolverComponentes($componentesServicio->all(), $clean, $importeAnterior);
            $porcVar = $importeAnterior > 0
                ? round(($importeNuevo - $importeAnterior) / $importeAnterior * 100, 4)
                : 0.0;
        } elseif ($clean['modo'] === 'monto') {
            $importeNuevo = $clean['valor'];
            $porcVar = $importeAnterior > 0
                ? round(($importeNuevo - $importeAnterior) / $importeAnterior * 100, 4)
                : 0.0;
        } else {
            $porcVar = $clean['valor'];
            $importeNuevo = round($importeAnterior * (1 + $porcVar / 100), 2);
            if ($importeNuevo <= 0) {
                throw new ValidationException(
                    'El porcentaje aplicado deja el importe en 0 o negativo',
                    ['valor' => 'porcentaje muy negativo']
                );
            }
        }

        // Resolver cuota_desde_id
        $cuotaDesdeId = $clean['cuota_desde_id'];
        if ($cuotaDesdeId === null) {
            // Buscamos la primera cuota pendiente con fecha_prevista >= fecha_aplicacion
            $primera = ServicioCuota::where('servicio_id', $servicio->id)
                ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
                ->where('fecha_prevista', '>=', $clean['fecha_aplicacion'])
                ->orderBy('numero_cuota')
                ->first();
            if ($primera === null) {
                throw new ValidationException(
                    'No hay cuotas pendientes a partir de la fecha de aplicación',
                    ['fecha_aplicacion' => 'sin cuotas pendientes']
                );
            }
            $cuotaDesdeId = $primera->id;
        } else {
            $cuota = ServicioCuota::find($cuotaDesdeId);
            if ($cuota === null || $cuota->servicio_id !== $servicio->id) {
                throw new ValidationException(
                    'La cuota no pertenece a este servicio',
                    ['cuota_desde_id' => 'no encontrada o no pertenece']
                );
            }
            if ($cuota->estado !== ServicioCuota::ESTADO_PENDIENTE) {
                throw new ValidationException(
                    'La cuota desde la cual aplicar el ajuste debe estar pendiente',
                    ['cuota_desde_id' => 'no está pendiente']
                );
            }
        }

        $ajuste = ServicioAjuste::create([
            'servicio_id' => $servicio->id,
            'tipo' => $clean['tipo'],
            'fecha_aplicacion' => $clean['fecha_aplicacion'],
            'cuota_desde_id' => $cuotaDesdeId,
            'importe_anterior' => $importeAnterior,
            'importe_nuevo' => $importeNuevo,
            'porcentaje_variacion' => $porcVar,
            'componentes' => $snapshot,
            'aplicado' => false,
            'observaciones' => $clean['observaciones'],
            'created_by' => $user->id,
        ]);

        $this->audit->log(
            $user->id,
            'servicio_ajuste',
            $ajuste->id,
            Auditoria::ACCION_CREAR,
            [
                'tipo' => $ajuste->tipo,
                'importe_anterior' => $importeAnterior,
                'importe_nuevo' => $importeNuevo,
                'porcentaje_variacion' => $porcVar,
                'cuota_desde_id' => $cuotaDesdeId,
            ],
            $request
        );

        // Si es espontáneo y la fecha_aplicacion ya pasó → aplicar inmediatamente
        if ($clean['tipo'] === ServicioAjuste::TIPO_ESPONTANEO
            && strtotime($clean['fecha_aplicacion']) <= time()) {
            $ajuste = $this->aplicar($servicioId, $ajuste->id, $user, $request);
        }

        return $ajuste->fresh();
    }

    public function aplicar(int $servicioId, int $ajusteId, User $user, ServerRequestInterface $request): ServicioAjuste
    {
        $ajuste = $this->resolveAjuste($servicioId, $ajusteId);
        if ($ajuste->aplicado) {
            throw new ValidationException(
                'El ajuste ya fue aplicado',
                ['aplicado_at' => $ajuste->aplicado_at?->format('c')]
            );
        }

        $servicio = Servicio::find($ajuste->servicio_id);
        if ($servicio === null) {
            throw new NotFoundException('Servicio no encontrado');
        }
        if ($servicio->estado !== Servicio::ESTADO_ACTIVO) {
            throw new ValidationException(
                'El servicio no está activo',
                ['estado' => $servicio->estado]
            );
        }

        Capsule::connection()->transaction(function () use ($ajuste, $servicio, $user, $request) {
            // Componentes primero: el importe_base del servicio es la suma de los fijos.
            $importeNuevo = $this->aplicarAComponentes($servicio, $ajuste);

            // Actualizar importe_base del servicio
            $servicio->importe_base = $importeNuevo;
            $servicio->updated_by = $user->id;
            $servicio->save();

            // Actualizar cuotas pendientes >= cuota_desde_id
            // (las facturadas/omitidas/canceladas no se tocan — confirmado)
            $cuotaDesde = ServicioCuota::find($ajuste->cuota_desde_id);
            $query = ServicioCuota::where('servicio_id', $servicio->id)
                ->where('estado', ServicioCuota::ESTADO_PENDIENTE);

            if ($cuotaDesde !== null) {
                $query->where('numero_cuota', '>=', $cuotaDesde->numero_cuota);
            }

            $cuotasAfectadas = $query->get();
            foreach ($cuotasAfectadas as $c) {
                // Cuotas proporcionales escalan también: importe = nuevo_base * dias_cubiertos / intervalo
                // Para mes_calendario no tenemos dias_cubiertos en cuotas normales (solo en la última proporcional)
                if ($c->es_proporcional && $c->dias_cubiertos !== null) {
                    // Asumimos que el intervalo "normal" es 30 días para mes_calendario, o intervalo_dias para el otro modo
                    $intervaloRef = $servicio->modo_facturacion === Servicio::MODO_INTERVALO_DIAS
                        ? (int) $servicio->intervalo_dias
                        : 30;
                    $c->importe = round($importeNuevo * $c->dias_cubiertos / max(1, $intervaloRef), 2);
                } else {
                    $c->importe = $importeNuevo;
                }
                $c->save();
            }

            $ajuste->aplicado = true;
            $ajuste->aplicado_at = date('Y-m-d H:i:s');
            $ajuste->aplicado_por = $user->id;
            $ajuste->save();

            $this->audit->log(
                $user->id,
                'servicio_ajuste',
                $ajuste->id,
                Auditoria::ACCION_EDITAR,
                [
                    'accion' => 'aplicado',
                    'cuotas_afectadas' => count($cuotasAfectadas),
                    'importe_nuevo' => $importeNuevo,
                    'componentes' => $ajuste->componentes,
                ],
                $request
            );
        });

        return $ajuste->fresh();
    }

    /**
     * Resuelve el importe nuevo de cada componente del servicio.
     *
     * Por defecto todo componente con precio (fijos y tarifas de variable_cantidad)
     * se mueve por el mismo factor general; el payload puede corregir cualquiera,
     * marcarlo para eliminar o agregar componentes nuevos.
     *
     * @param ServicioComponente[] $actuales componentes activos del servicio
     * @param array<string,mixed> $clean payload validado del ajuste
     * @return array{0: array<int, array<string,mixed>>, 1: float} [snapshot por componente, suma de fijos nuevos]
     */
    private function resolverComponentes(array $actuales, array $clean, float $importeAnterior): array
    {
        $valor = (float) ($clean['valor'] ?? 0);
        $factor = $clean['modo'] === 'monto'
            ? ($importeAnterior > 0 && $valor > 0 ? $valor / $importeAnterior : 1.0)
            : 1 + $valor / 100;

        $porId = [];
        $nuevos = [];
        foreach ($clean['componentes'] ?? [] as $e) {
            if ($e['id'] !== null) {
                $porId[$e['id']] = $e;
            } else {
                $nuevos[] = $e;
            }
        }
        $idsActuales = array_map(static fn (ServicioComponente $c): int => (int) $c->id, $actuales);
        foreach (array_keys($porId) as $id) {
            if (!in_array($id, $idsActuales, true)) {
                throw new ValidationException(
                    'Un componente del ajuste no pertenece al servicio',
                    ["componentes.{$id}" => 'no pertenece al servicio o está inactivo']
                );
            }
        }

        $snapshot = [];
        foreach ($actuales as $c) {
            $e = $porId[(int) $c->id] ?? null;
            $anterior = (float) $c->importe;
            $eliminar = (bool) ($e['eliminar'] ?? false);
            if ($eliminar || $c->tipo === ServicioComponente::TIPO_VARIABLE_IMPORTE) {
                $nuevo = 0.0;
            } elseif ($e !== null && $e['importe_nuevo'] !== null) {
                $nuevo = (float) $e['importe_nuevo'];
            } else {
                $nuevo = round($anterior * $factor, 2);
            }
            $snapshot[] = [
                'componente_id' => (int) $c->id,
                'nombre' => (string) $c->nombre,
                'tipo' => (string) $c->tipo,
                'unidad' => $c->unidad,
                'detalle' => null,
                'importe_anterior' => $anterior,
                'importe_nuevo' => $nuevo,
                'eliminar' => $eliminar,
            ];
        }
        foreach ($nuevos as $e) {
            if ($e['eliminar']) {
                continue;
            }
            $snapshot[] = [
                'componente_id' => null,
                'nombre' => $e['nombre'],
                'tipo' => $e['tipo'],
                'unidad' => $e['unidad'] ?? null,
                'detalle' => $e['detalle'] ?? null,
                'importe_anterior' => 0.0,
                'importe_nuevo' => $e['tipo'] === ServicioComponente::TIPO_VARIABLE_IMPORTE ? 0.0 : (float) $e['importe_nuevo'],
                'eliminar' => false,
            ];
        }

        // Ajuste por monto sin detalle por componente: el último fijo absorbe el
        // redondeo para que la suma dé exactamente el monto pedido.
        $indicesFijos = [];
        foreach ($snapshot as $i => $s) {
            if ($s['tipo'] === ServicioComponente::TIPO_FIJO && !$s['eliminar']) {
                $indicesFijos[] = $i;
            }
        }
        $total = 0.0;
        foreach ($indicesFijos as $i) {
            $total += $snapshot[$i]['importe_nuevo'];
        }
        if ($clean['modo'] === 'monto' && empty($clean['componentes']) && $valor > 0 && $indicesFijos !== []) {
            $ultimo = $indicesFijos[array_key_last($indicesFijos)];
            $snapshot[$ultimo]['importe_nuevo'] = round($snapshot[$ultimo]['importe_nuevo'] + ($valor - $total), 2);
            $total = $valor;
        }
        $total = round($total, 2);

        $errores = [];
        foreach ($snapshot as $s) {
            if ($s['eliminar'] || $s['tipo'] === ServicioComponente::TIPO_VARIABLE_IMPORTE) {
                continue;
            }
            if ($s['importe_nuevo'] <= 0) {
                $errores['componentes.' . ($s['componente_id'] ?? $s['nombre'])] = 'El importe nuevo debe ser mayor a 0';
            }
        }
        if ($indicesFijos === [] || $total <= 0) {
            $errores['componentes'] = 'Tiene que quedar al menos un componente fijo con importe mayor a 0';
        }
        if ($errores !== []) {
            throw new ValidationException('Datos inválidos en los componentes del ajuste', $errores);
        }

        return [$snapshot, $total];
    }

    /**
     * Efectiviza el ajuste sobre los componentes del servicio y devuelve el
     * importe base resultante (suma de fijos; o el importe del ajuste si el
     * servicio no tiene componentes).
     */
    private function aplicarAComponentes(Servicio $servicio, ServicioAjuste $ajuste): float
    {
        $importeAjuste = (float) $ajuste->importe_nuevo;
        $activos = ServicioComponente::where('servicio_id', $servicio->id)
            ->where('activo', true)
            ->orderBy('orden')->orderBy('id')
            ->get();

        $snapshot = $ajuste->componentes;
        if (is_array($snapshot) && $snapshot !== []) {
            $maxOrden = (int) (ServicioComponente::where('servicio_id', $servicio->id)->max('orden') ?? 0);
            foreach ($snapshot as $e) {
                if (!empty($e['componente_id'])) {
                    $c = $activos->firstWhere('id', (int) $e['componente_id']);
                    if ($c === null) {
                        continue; // desactivado entre la carga y la aplicación del ajuste
                    }
                    if (!empty($e['eliminar'])) {
                        $c->activo = false;
                    } elseif ($c->tipo !== ServicioComponente::TIPO_VARIABLE_IMPORTE) {
                        $c->importe = (float) $e['importe_nuevo'];
                    }
                    $c->save();
                } elseif (empty($e['eliminar'])) {
                    ServicioComponente::create([
                        'servicio_id' => $servicio->id,
                        'orden' => ++$maxOrden,
                        'nombre' => (string) $e['nombre'],
                        'tipo' => (string) $e['tipo'],
                        'importe' => (float) $e['importe_nuevo'],
                        'unidad' => $e['unidad'] ?? null,
                        'detalle' => $e['detalle'] ?? null,
                        'activo' => true,
                    ]);
                }
            }
        } elseif ($activos->isNotEmpty()) {
            // Ajuste sin detalle por componente (cargado antes de desglosar el
            // servicio o importado): se escala todo por el mismo factor.
            $sumaAnterior = ComponentesFactura::sumaFijos($activos);
            $factor = $sumaAnterior > 0 ? $importeAjuste / $sumaAnterior : 1.0;
            $fijos = $activos->where('tipo', ServicioComponente::TIPO_FIJO)->values();
            $acumulado = 0.0;
            foreach ($activos as $c) {
                if ($c->tipo === ServicioComponente::TIPO_VARIABLE_IMPORTE) {
                    continue;
                }
                if ($c->tipo === ServicioComponente::TIPO_FIJO) {
                    $esUltimo = $fijos->last()?->id === $c->id;
                    $nuevo = $esUltimo ? round($importeAjuste - $acumulado, 2) : round((float) $c->importe * $factor, 2);
                    $acumulado += $nuevo;
                } else {
                    $nuevo = round((float) $c->importe * $factor, 2);
                }
                $c->importe = $nuevo;
                $c->save();
            }
        } else {
            return $importeAjuste;
        }

        $suma = ComponentesFactura::sumaFijos(
            ServicioComponente::where('servicio_id', $servicio->id)->where('activo', true)->get()
        );
        return $suma > 0 ? $suma : $importeAjuste;
    }

    /**
     * El ajuste tiene que pertenecer al servicio de la ruta (mismo criterio que
     * las cuotas): evita operar un ajuste ajeno cambiando el id en la URL.
     */
    private function resolveAjuste(int $servicioId, int $ajusteId): ServicioAjuste
    {
        $ajuste = ServicioAjuste::where('id', $ajusteId)
            ->where('servicio_id', $servicioId)
            ->first();
        if ($ajuste === null) {
            throw new NotFoundException('Ajuste no encontrado para el servicio indicado');
        }
        return $ajuste;
    }

    /**
     * Devuelve los ajustes de un servicio (ordenados por fecha de aplicación desc).
     */
    public function listar(int $servicioId): array
    {
        return ServicioAjuste::where('servicio_id', $servicioId)
            ->orderByDesc('fecha_aplicacion')
            ->orderByDesc('id')
            ->get()
            ->toArray();
    }

    public function eliminar(int $servicioId, int $ajusteId, User $user, ServerRequestInterface $request): void
    {
        $ajuste = $this->resolveAjuste($servicioId, $ajusteId);
        if ($ajuste->aplicado) {
            throw new ValidationException(
                'No se puede eliminar un ajuste ya aplicado (afectaría auditoría)',
                ['aplicado_at' => $ajuste->aplicado_at?->format('c')]
            );
        }
        $ajuste->delete();

        $this->audit->log(
            $user->id,
            'servicio_ajuste',
            $ajusteId,
            Auditoria::ACCION_ELIMINAR,
            ['estado_previo' => 'no_aplicado'],
            $request
        );
    }
}
