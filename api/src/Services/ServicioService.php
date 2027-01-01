<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\Auditoria;
use ITHub\Api\Models\Cliente;
use ITHub\Api\Models\Servicio;
use ITHub\Api\Models\ServicioComponente;
use ITHub\Api\Models\ServicioCuota;
use ITHub\Api\Models\User;
use ITHub\Api\Repositories\ServicioRepository;
use ITHub\Api\Validators\ServicioValidator;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Lógica de negocio de servicios.
 *
 * Reglas clave aplicadas:
 *  - Creación: valida + genera cronograma + persiste todo en TRANSACCIÓN
 *  - Edición: solo permite cambiar campos "no críticos" salvo que no existan
 *    cuotas facturadas; si se cambia algo que afecta cronograma, se REGENERAN
 *    las cuotas pendientes (las facturadas/canceladas/omitidas quedan intactas)
 *  - Borrado: soft delete; bloqueado si hay cuotas facturadas
 *  - Audita TODO con before/after
 */
final class ServicioService
{
    /** Campos que, al cambiar, requieren regenerar el cronograma pendiente */
    private const CAMPOS_QUE_AFECTAN_CRONOGRAMA = [
        'importe_base', 'fecha_inicio', 'fecha_fin',
        'modo_facturacion', 'dia_facturacion', 'intervalo_dias',
    ];

    public function __construct(
        private readonly ServicioRepository $repo,
        private readonly AuditoriaService $audit,
        private readonly CrmClient $crm
    ) {
    }

    /**
     * Crea el servicio y su cronograma de cuotas en una transacción.
     *
     * @param array<string,mixed> $data
     */
    public function create(array $data, User $user, ServerRequestInterface $request): Servicio
    {
        $payload = ServicioValidator::validateCreate($data);
        $servicioData = $payload['servicio'];
        $proyectoCuotas = $payload['cuotas']; // empty para mantenimiento
        $componentes = $payload['componentes'] ?? []; // desglose opcional (importe_base = suma de fijos)

        // Cliente debe existir y estar activo
        $cliente = Cliente::find($servicioData['cliente_id']);
        if ($cliente === null) {
            throw new ValidationException('Cliente no encontrado', ['cliente_id' => 'no existe']);
        }
        if (!$cliente->activo) {
            throw new ValidationException('Cliente inactivo', ['cliente_id' => 'inactivo']);
        }

        $servicioData['crm_negocio_id'] = $this->validarNegocioCrm($data['crm_negocio_id'] ?? null);
        $servicioData['created_by'] = $user->id;
        $servicioData['updated_by'] = $user->id;
        $servicioData['estado'] = Servicio::ESTADO_ACTIVO;

        return Capsule::connection()->transaction(function () use ($servicioData, $proyectoCuotas, $componentes, $user, $request) {
            if ($servicioData['crm_negocio_id'] !== null) {
                // Un servicio archivado de ese negocio lo suelta: el vínculo es del nuevo.
                Servicio::onlyTrashed()->where('crm_negocio_id', $servicioData['crm_negocio_id'])
                    ->update(['crm_negocio_id' => null]);
            }
            $servicio = Servicio::create($servicioData);

            foreach ($componentes as $c) {
                unset($c['id']);
                ServicioComponente::create(array_merge($c, ['servicio_id' => $servicio->id, 'activo' => true]));
            }

            // Generar cronograma usando el helper puro
            $cuotas = CronogramaGenerator::generar($servicio, $proyectoCuotas);

            if (empty($cuotas)) {
                throw new ValidationException(
                    'No se pudo generar el cronograma con los datos provistos',
                    ['cuotas' => 'el cronograma resultó vacío']
                );
            }

            foreach ($cuotas as $c) {
                ServicioCuota::create(array_merge($c, ['servicio_id' => $servicio->id]));
            }

            $this->audit->log(
                $user->id,
                'servicio',
                $servicio->id,
                Auditoria::ACCION_CREAR,
                [
                    'tipo' => $servicio->tipo,
                    'nombre' => $servicio->nombre,
                    'cliente_id' => $servicio->cliente_id,
                    'crm_negocio_id' => $servicio->crm_negocio_id,
                    'cuotas_generadas' => count($cuotas),
                    'componentes' => count($componentes),
                ],
                $request
            );

            return $servicio->fresh(['cliente', 'cuotas', 'componentes']);
        });
    }

    /**
     * Negocio del CRM del que sale el servicio (opcional). Tiene que seguir
     * ganado allá y no estar ya cargado: se factura una sola vez.
     */
    private function validarNegocioCrm(mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (!is_numeric($id) || (int) $id <= 0) {
            throw new ValidationException('Negocio del CRM inválido', ['crm_negocio_id' => 'inválido']);
        }
        $id = (int) $id;
        $existente = Servicio::where('crm_negocio_id', $id)->first();
        if ($existente !== null) {
            throw new ValidationException(
                "Ese negocio del CRM ya está cargado: {$existente->nombre}",
                ['crm_negocio_id' => 'ya cargado']
            );
        }
        if ($this->crm->negocioGanado($id) === null) {
            throw new ValidationException('Ese negocio ya no está ganado en el CRM', ['crm_negocio_id' => 'no está ganado']);
        }
        return $id;
    }

    /**
     * Edita un servicio.
     *
     * @param array<string,mixed> $data
     */
    public function update(int $id, array $data, User $user, ServerRequestInterface $request): Servicio
    {
        $servicio = $this->repo->findById($id);
        if ($servicio === null) {
            throw new NotFoundException('Servicio no encontrado');
        }

        $clean = ServicioValidator::validateUpdate($data);
        $this->validarFechasContraPersistido($servicio, $clean);

        // Componentes: la suma de los fijos ES el importe_base. Si cambia, cae en
        // la misma regla que cualquier cambio de importe (regenera el cronograma
        // pendiente, y se rechaza si ya hay cuotas facturadas: para eso están los ajustes).
        $componentes = null;
        if (array_key_exists('componentes', $clean)) {
            $componentes = $clean['componentes'];
            unset($clean['componentes']);
            if ($componentes !== []) {
                if (!$servicio->esMantenimiento()) {
                    throw new ValidationException(
                        'Solo los servicios de mantenimiento admiten componentes',
                        ['componentes' => 'solo mantenimiento']
                    );
                }
                $clean['importe_base'] = ServicioValidator::sumaFijos($componentes);
            }
        }

        // ¿Algún campo afecta el cronograma?
        $afectanCronograma = array_intersect_key($clean, array_flip(self::CAMPOS_QUE_AFECTAN_CRONOGRAMA));
        $regenerar = false;
        foreach ($afectanCronograma as $f => $valor) {
            if ($valor != $servicio->{$f}) {
                $regenerar = true;
                break;
            }
        }

        if ($regenerar && $this->repo->tieneCuotasFacturadas($id)) {
            throw new ValidationException(
                'No se pueden cambiar campos que afectan el cronograma porque ya hay cuotas facturadas. ' .
                'Usá un ajuste de precio o creá un servicio nuevo.',
                ['cronograma' => 'cuotas ya facturadas']
            );
        }

        return Capsule::connection()->transaction(function () use ($servicio, $clean, $user, $request, $regenerar, $componentes) {
            $before = $servicio->only(array_keys($clean));

            $servicio->fill($clean);
            $servicio->updated_by = $user->id;
            $servicio->save();

            if ($componentes !== null) {
                $this->sincronizarComponentes($servicio, $componentes);
            }

            if ($regenerar) {
                // Borramos las cuotas PENDIENTES y regeneramos.
                ServicioCuota::where('servicio_id', $servicio->id)
                    ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
                    ->delete();

                // El generador necesita las cuotas YA fijadas (proyectos con porcentajes)
                // Para mantenimientos las regeneramos desde cero.
                // Para proyectos no permitimos regenerar via update — el admin debe usar endpoint específico.
                if ($servicio->esMantenimiento()) {
                    $nuevas = CronogramaGenerator::generar($servicio);
                    // Numerar desde donde quedó la última facturada/cancelada
                    $maxNumero = (int) (ServicioCuota::where('servicio_id', $servicio->id)->max('numero_cuota') ?? 0);
                    foreach ($nuevas as $i => $c) {
                        $c['numero_cuota'] = $maxNumero + $i + 1;
                        $c['servicio_id'] = $servicio->id;
                        ServicioCuota::create($c);
                    }
                }
            }

            $this->audit->log(
                $user->id,
                'servicio',
                $servicio->id,
                Auditoria::ACCION_EDITAR,
                [
                    'before' => $before,
                    'after' => $servicio->only(array_keys($clean)),
                    'cronograma_regenerado' => $regenerar,
                    'componentes' => $componentes,
                ],
                $request
            );

            return $servicio->fresh(['cliente', 'cuotas', 'componentes']);
        });
    }

    /**
     * Deja los componentes del servicio como indica la lista: actualiza los que
     * traen id, crea los nuevos y desactiva los que no vienen (no se borran para
     * conservar el vínculo con el desglose de facturas ya emitidas).
     *
     * @param array<int, array{id: ?int, orden: int, nombre: string, tipo: string, importe: float, unidad: ?string, detalle: ?string}> $componentes
     */
    private function sincronizarComponentes(Servicio $servicio, array $componentes): void
    {
        $existentes = ServicioComponente::where('servicio_id', $servicio->id)->get()->keyBy('id');
        $vistos = [];

        foreach ($componentes as $c) {
            $id = $c['id'];
            unset($c['id']);
            if ($id !== null) {
                $actual = $existentes->get($id);
                if ($actual === null) {
                    throw new ValidationException(
                        'Un componente no pertenece a este servicio',
                        ["componentes.{$id}" => 'no pertenece al servicio']
                    );
                }
                $actual->fill(array_merge($c, ['activo' => true]));
                $actual->save();
                $vistos[] = $id;
            } else {
                ServicioComponente::create(array_merge($c, ['servicio_id' => $servicio->id, 'activo' => true]));
            }
        }

        foreach ($existentes as $id => $actual) {
            if ($actual->activo && !in_array($id, $vistos, true)) {
                $actual->activo = false;
                $actual->save();
            }
        }
    }

    /**
     * El validador solo compara fecha_inicio/fecha_fin entre sí cuando vienen
     * las dos en el mismo update. Acá se completa con lo persistido, así un
     * update parcial no deja el servicio con fecha_fin <= fecha_inicio ni un
     * proyecto sin fecha_fin.
     *
     * @param array<string,mixed> $clean
     */
    private function validarFechasContraPersistido(Servicio $servicio, array $clean): void
    {
        $inicio = array_key_exists('fecha_inicio', $clean)
            ? $clean['fecha_inicio']
            : $servicio->fecha_inicio?->format('Y-m-d');
        $fin = array_key_exists('fecha_fin', $clean)
            ? $clean['fecha_fin']
            : $servicio->fecha_fin?->format('Y-m-d');

        if ($servicio->esProyecto() && $fin === null) {
            throw new ValidationException(
                'Los proyectos siempre tienen fecha de fin',
                ['fecha_fin' => 'Requerida para proyectos']
            );
        }

        if ($inicio !== null && $fin !== null && strtotime((string) $fin) <= strtotime((string) $inicio)) {
            throw new ValidationException(
                'La fecha de fin debe ser posterior a la de inicio',
                ['fecha_fin' => 'Debe ser posterior a fecha_inicio (' . $inicio . ')']
            );
        }
    }

    // ============================================================
    // ACCIONES DE ESTADO
    // ============================================================

    public function pausar(int $id, User $user, ServerRequestInterface $request): Servicio
    {
        $servicio = $this->repo->findById($id);
        if ($servicio === null) {
            throw new NotFoundException('Servicio no encontrado');
        }
        if ($servicio->estado !== Servicio::ESTADO_ACTIVO) {
            throw new ValidationException(
                'Solo se pueden pausar servicios activos',
                ['estado_actual' => $servicio->estado]
            );
        }
        $servicio->estado = Servicio::ESTADO_PAUSADO;
        $servicio->pausado_at = date('Y-m-d H:i:s');
        $servicio->updated_by = $user->id;
        $servicio->save();

        $this->audit->log($user->id, 'servicio', $servicio->id, Auditoria::ACCION_EDITAR,
            ['accion' => 'pausado'], $request);

        return $servicio->fresh();
    }

    /**
     * Reanuda un servicio pausado.
     * Modos:
     *  - 'cancelar_pasadas' (default): cuotas con fecha_prevista < hoy → canceladas
     *  - 'correr_cronograma': suma días pausados a cuotas pendientes y a fecha_fin
     */
    public function reanudar(int $id, string $modo, User $user, ServerRequestInterface $request): Servicio
    {
        $servicio = $this->repo->findById($id);
        if ($servicio === null) {
            throw new NotFoundException('Servicio no encontrado');
        }
        if ($servicio->estado !== Servicio::ESTADO_PAUSADO) {
            throw new ValidationException('Solo se pueden reanudar servicios pausados',
                ['estado_actual' => $servicio->estado]);
        }
        if (!in_array($modo, ['cancelar_pasadas', 'correr_cronograma'], true)) {
            throw new ValidationException('Modo de reanudación inválido',
                ['modo' => 'cancelar_pasadas | correr_cronograma']);
        }

        $pausadoAt = $servicio->pausado_at;
        $diasPausados = $pausadoAt
            ? max(0, (int) round((time() - $pausadoAt->getTimestamp()) / 86400))
            : 0;

        Capsule::connection()->transaction(function () use ($servicio, $modo, $diasPausados, $user, $request) {
            $hoy = date('Y-m-d');

            if ($modo === 'cancelar_pasadas') {
                ServicioCuota::where('servicio_id', $servicio->id)
                    ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
                    ->where('fecha_prevista', '<', $hoy)
                    ->update(['estado' => ServicioCuota::ESTADO_CANCELADA]);
            } else {
                if ($diasPausados > 0) {
                    $cuotasPendientes = ServicioCuota::where('servicio_id', $servicio->id)
                        ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
                        ->get();
                    foreach ($cuotasPendientes as $c) {
                        $c->fecha_prevista = date('Y-m-d',
                            strtotime($c->fecha_prevista->format('Y-m-d') . " + {$diasPausados} days"));
                        $c->save();
                    }
                    if ($servicio->fecha_fin !== null) {
                        $servicio->fecha_fin = date('Y-m-d',
                            strtotime($servicio->fecha_fin->format('Y-m-d') . " + {$diasPausados} days"));
                    }
                }
            }

            $servicio->estado = Servicio::ESTADO_ACTIVO;
            $servicio->pausado_at = null;
            $servicio->updated_by = $user->id;
            $servicio->save();

            $this->audit->log($user->id, 'servicio', $servicio->id, Auditoria::ACCION_EDITAR,
                ['accion' => 'reanudado', 'modo' => $modo, 'dias_pausados' => $diasPausados],
                $request);
        });

        return $servicio->fresh();
    }

    public function cancelar(int $id, User $user, ServerRequestInterface $request): Servicio
    {
        $servicio = $this->repo->findById($id);
        if ($servicio === null) {
            throw new NotFoundException('Servicio no encontrado');
        }
        if (in_array($servicio->estado, [Servicio::ESTADO_CANCELADO, Servicio::ESTADO_COMPLETADO], true)) {
            throw new ValidationException('El servicio ya está finalizado',
                ['estado_actual' => $servicio->estado]);
        }

        Capsule::connection()->transaction(function () use ($servicio, $user, $request) {
            ServicioCuota::where('servicio_id', $servicio->id)
                ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
                ->update(['estado' => ServicioCuota::ESTADO_CANCELADA]);

            $servicio->estado = Servicio::ESTADO_CANCELADO;
            $servicio->updated_by = $user->id;
            $servicio->save();

            $this->audit->log($user->id, 'servicio', $servicio->id, Auditoria::ACCION_EDITAR,
                ['accion' => 'cancelado'], $request);
        });

        return $servicio->fresh();
    }

    /**
     * Extiende un mantenimiento (`meses` o `nueva_fecha_fin`) y genera las cuotas adicionales.
     * Si era indefinido, ahora pasa a tener fecha_fin = hoy + meses.
     * `nuevo_importe_base` opcional (renegociación de tarifa al extender).
     */
    public function extender(int $id, array $data, User $user, ServerRequestInterface $request): Servicio
    {
        $servicio = $this->repo->findById($id);
        if ($servicio === null) {
            throw new NotFoundException('Servicio no encontrado');
        }
        if (!$servicio->esMantenimiento()) {
            throw new ValidationException('Solo se pueden extender servicios de mantenimiento',
                ['tipo' => 'solo mantenimiento']);
        }
        if ($servicio->estado !== Servicio::ESTADO_ACTIVO) {
            throw new ValidationException('Solo se pueden extender servicios activos',
                ['estado_actual' => $servicio->estado]);
        }

        $meses = isset($data['meses']) ? (int) $data['meses'] : 0;
        $nuevaFin = !empty($data['nueva_fecha_fin']) ? (string) $data['nueva_fecha_fin'] : null;
        if ($meses <= 0 && $nuevaFin === null) {
            throw new ValidationException(
                'Pasá `meses` (entero positivo) o `nueva_fecha_fin` (YYYY-MM-DD)',
                ['meses' => 'requerido']
            );
        }

        if ($nuevaFin !== null) {
            $servicio->fecha_fin = $nuevaFin;
        } else {
            $base = $servicio->fecha_fin?->format('Y-m-d') ?? date('Y-m-d');
            $servicio->fecha_fin = date('Y-m-d', strtotime("{$base} + {$meses} months"));
        }

        if (isset($data['nuevo_importe_base']) && is_numeric($data['nuevo_importe_base'])) {
            if (abs((float) $data['nuevo_importe_base'] - (float) $servicio->importe_base) > 0.005
                && $servicio->componentesActivos()->exists()) {
                throw new ValidationException(
                    'El servicio tiene componentes: para cambiar el importe cargá un ajuste de precio',
                    ['nuevo_importe_base' => 'usar ajuste de precio']
                );
            }
            $servicio->importe_base = (float) $data['nuevo_importe_base'];
        }

        Capsule::connection()->transaction(function () use ($servicio, $user, $request) {
            $servicio->updated_by = $user->id;
            $servicio->save();

            $maxNumero = (int) (ServicioCuota::where('servicio_id', $servicio->id)->max('numero_cuota') ?? 0);
            $ultimaResuelta = ServicioCuota::where('servicio_id', $servicio->id)
                ->whereIn('estado', ServicioCuota::ESTADOS_RESUELTOS)
                ->max('fecha_prevista');

            ServicioCuota::where('servicio_id', $servicio->id)
                ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
                ->delete();

            $virtual = clone $servicio;
            if ($ultimaResuelta) {
                $virtual->fecha_inicio = date('Y-m-d', strtotime($ultimaResuelta . ' + 1 day'));
            }

            $nuevas = CronogramaGenerator::generar($virtual);
            foreach ($nuevas as $i => $c) {
                $c['numero_cuota'] = $maxNumero + $i + 1;
                $c['servicio_id'] = $servicio->id;
                ServicioCuota::create($c);
            }

            $this->audit->log($user->id, 'servicio', $servicio->id, Auditoria::ACCION_EDITAR,
                [
                    'accion' => 'extendido',
                    'nueva_fecha_fin' => $servicio->fecha_fin?->format('Y-m-d'),
                    'cuotas_nuevas' => count($nuevas),
                ],
                $request);
        });

        return $servicio->fresh(['cuotas']);
    }

    public function delete(int $id, User $user, ServerRequestInterface $request): void
    {
        $servicio = $this->repo->findById($id);
        if ($servicio === null) {
            throw new NotFoundException('Servicio no encontrado');
        }

        if ($this->repo->tieneCuotasFacturadas($id)) {
            throw new ValidationException(
                'No se puede eliminar: el servicio tiene cuotas facturadas. Cancelalo en su lugar.',
                ['servicio_id' => 'tiene cuotas facturadas']
            );
        }

        Capsule::connection()->transaction(function () use ($servicio, $user, $request) {
            // Cancelar todas las cuotas pendientes
            ServicioCuota::where('servicio_id', $servicio->id)
                ->where('estado', ServicioCuota::ESTADO_PENDIENTE)
                ->update(['estado' => ServicioCuota::ESTADO_CANCELADA]);

            $servicio->delete(); // soft delete

            $this->audit->log(
                $user->id,
                'servicio',
                $servicio->id,
                Auditoria::ACCION_ELIMINAR,
                ['soft_delete' => true, 'nombre' => $servicio->nombre],
                $request
            );
        });
    }
}
