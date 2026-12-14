<?php

declare(strict_types=1);

namespace ITHub\Api\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Renglón del desglose de una factura generada desde un servicio con componentes.
 * Es un snapshot: guarda nombre, cantidad, precio e importe al momento de facturar.
 *
 * @property int $id
 * @property int $factura_id
 * @property int|null $servicio_componente_id
 * @property int $orden
 * @property string $nombre
 * @property string $tipo
 * @property string|null $cantidad
 * @property string|null $precio_unitario
 * @property string $importe          sin IVA, en la moneda de la factura
 * @property string|null $detalle
 */
final class FacturaComponente extends Model
{
    protected $table = 'factura_componentes';

    protected $fillable = [
        'factura_id',
        'servicio_componente_id',
        'orden',
        'nombre',
        'tipo',
        'cantidad',
        'precio_unitario',
        'importe',
        'detalle',
    ];

    protected $casts = [
        'factura_id' => 'integer',
        'servicio_componente_id' => 'integer',
        'orden' => 'integer',
        'cantidad' => 'decimal:2',
        'precio_unitario' => 'decimal:2',
        'importe' => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function factura(): BelongsTo
    {
        return $this->belongsTo(FacturaVenta::class, 'factura_id');
    }

    public function servicioComponente(): BelongsTo
    {
        return $this->belongsTo(ServicioComponente::class, 'servicio_componente_id');
    }
}
