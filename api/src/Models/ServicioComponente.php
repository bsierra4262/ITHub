<?php

declare(strict_types=1);

namespace ITHub\Api\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Componente de un servicio de mantenimiento.
 *
 * @property int $id
 * @property int $servicio_id
 * @property int $orden
 * @property string $nombre
 * @property string $tipo            fijo | variable_cantidad | variable_importe
 * @property string $importe         fijo: importe mensual; variable_cantidad: precio unitario
 * @property string|null $unidad     solo variable_cantidad (hora, visita...)
 * @property string|null $detalle    renglón del detalle de factura (admite placeholders)
 * @property bool $activo
 */
final class ServicioComponente extends Model
{
    public const TIPO_FIJO = 'fijo';
    public const TIPO_VARIABLE_CANTIDAD = 'variable_cantidad';
    public const TIPO_VARIABLE_IMPORTE = 'variable_importe';
    public const TIPOS = [
        self::TIPO_FIJO,
        self::TIPO_VARIABLE_CANTIDAD,
        self::TIPO_VARIABLE_IMPORTE,
    ];

    public const TIPOS_VARIABLES = [
        self::TIPO_VARIABLE_CANTIDAD,
        self::TIPO_VARIABLE_IMPORTE,
    ];

    protected $table = 'servicio_componentes';

    protected $fillable = [
        'servicio_id',
        'orden',
        'nombre',
        'tipo',
        'importe',
        'unidad',
        'detalle',
        'activo',
    ];

    protected $casts = [
        'servicio_id' => 'integer',
        'orden' => 'integer',
        'importe' => 'decimal:2',
        'activo' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class, 'servicio_id');
    }

    public function esFijo(): bool
    {
        return $this->tipo === self::TIPO_FIJO;
    }

    public function esVariable(): bool
    {
        return in_array($this->tipo, self::TIPOS_VARIABLES, true);
    }
}
