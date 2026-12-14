<?php

declare(strict_types=1);

namespace ITHub\Api\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Disposición propuesta para una factura pendiente de cobro. La crea Claude
 * (conector MCP) o una persona, y siempre la confirma una persona.
 *
 * @property int $id
 * @property int $factura_id
 * @property string $disposicion      pago_verificado | sigue_impago | con_error
 * @property string $estado           pendiente | confirmada | descartada | reemplazada
 * @property string $origen           claude | manual
 * @property int|null $extracto_linea_id
 * @property \Carbon\Carbon|null $mov_fecha
 * @property string|null $mov_importe
 * @property string|null $mov_texto
 * @property string|null $mov_banco
 * @property string|null $importe_imputado
 * @property string|null $retenciones
 * @property string|null $criterio
 * @property string|null $nota_revision
 * @property array|null $aplicado
 * @property int $created_by
 * @property int|null $revisado_por
 * @property \Carbon\Carbon|null $revisado_at
 */
final class CobranzaPropuesta extends Model
{
    public const DISP_PAGO_VERIFICADO = 'pago_verificado';
    public const DISP_SIGUE_IMPAGO = 'sigue_impago';
    public const DISP_CON_ERROR = 'con_error';
    public const DISPOSICIONES = [
        self::DISP_PAGO_VERIFICADO,
        self::DISP_SIGUE_IMPAGO,
        self::DISP_CON_ERROR,
    ];

    public const ESTADO_PENDIENTE = 'pendiente';
    public const ESTADO_CONFIRMADA = 'confirmada';
    public const ESTADO_DESCARTADA = 'descartada';
    public const ESTADO_REEMPLAZADA = 'reemplazada';

    public const ORIGEN_CLAUDE = 'claude';
    public const ORIGEN_MANUAL = 'manual';

    protected $table = 'cobranza_propuestas';

    protected $fillable = [
        'factura_id',
        'disposicion',
        'estado',
        'origen',
        'extracto_linea_id',
        'mov_fecha',
        'mov_importe',
        'mov_texto',
        'mov_banco',
        'importe_imputado',
        'retenciones',
        'criterio',
        'nota_revision',
        'aplicado',
        'created_by',
        'revisado_por',
        'revisado_at',
    ];

    protected $casts = [
        'factura_id' => 'integer',
        'extracto_linea_id' => 'integer',
        'mov_fecha' => 'date:Y-m-d',
        'mov_importe' => 'decimal:2',
        'importe_imputado' => 'decimal:2',
        'retenciones' => 'decimal:2',
        'aplicado' => 'array',
        'created_by' => 'integer',
        'revisado_por' => 'integer',
        'revisado_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function factura(): BelongsTo
    {
        return $this->belongsTo(FacturaVenta::class, 'factura_id');
    }

    public function linea(): BelongsTo
    {
        return $this->belongsTo(ExtractoLinea::class, 'extracto_linea_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisado_por');
    }
}
