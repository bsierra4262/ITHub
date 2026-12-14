<?php

declare(strict_types=1);

namespace ITHub\Api\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Renglón de texto de un extracto, con su posición en la página
 * (x0,y0)-(x1,y1) como fracción 0..1 del ancho / alto.
 *
 * @property int $id
 * @property int $extracto_id
 * @property int $pagina
 * @property int $orden
 * @property string $texto
 * @property string $x0
 * @property string $y0
 * @property string $x1
 * @property string $y1
 * @property bool $es_movimiento
 * @property \Carbon\Carbon|null $fecha
 * @property string|null $importe   valor absoluto
 * @property string|null $tipo      credito | debito | desconocido
 * @property string|null $saldo
 */
final class ExtractoLinea extends Model
{
    public const TIPO_CREDITO = 'credito';
    public const TIPO_DEBITO = 'debito';
    public const TIPO_DESCONOCIDO = 'desconocido';

    protected $table = 'extracto_lineas';

    public $timestamps = false;

    protected $fillable = [
        'extracto_id',
        'pagina',
        'orden',
        'texto',
        'x0',
        'y0',
        'x1',
        'y1',
        'es_movimiento',
        'fecha',
        'importe',
        'tipo',
        'saldo',
    ];

    protected $casts = [
        'extracto_id' => 'integer',
        'pagina' => 'integer',
        'orden' => 'integer',
        'x0' => 'float',
        'y0' => 'float',
        'x1' => 'float',
        'y1' => 'float',
        'es_movimiento' => 'boolean',
        'fecha' => 'date:Y-m-d',
        'importe' => 'decimal:2',
        'saldo' => 'decimal:2',
    ];

    public function extracto(): BelongsTo
    {
        return $this->belongsTo(Extracto::class, 'extracto_id');
    }

    public function propuestas(): HasMany
    {
        return $this->hasMany(CobranzaPropuesta::class, 'extracto_linea_id');
    }
}
