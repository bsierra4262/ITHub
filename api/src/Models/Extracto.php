<?php

declare(strict_types=1);

namespace ITHub\Api\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Extracto bancario (PDF) subido para la gestión de cobranza.
 *
 * @property int $id
 * @property string $banco
 * @property string|null $cuenta
 * @property \Carbon\Carbon|null $periodo_desde
 * @property \Carbon\Carbon|null $periodo_hasta
 * @property string $nombre_archivo
 * @property string $mime_type
 * @property int $tamanio_bytes
 * @property string $sha256
 * @property int $paginas
 * @property string $almacen          drive | local
 * @property string|null $drive_file_id
 * @property string|null $ruta_local
 * @property string|null $observaciones
 * @property int $uploaded_by
 */
final class Extracto extends Model
{
    use SoftDeletes;

    public const ALMACEN_DRIVE = 'drive';
    public const ALMACEN_LOCAL = 'local';

    protected $table = 'extractos';

    protected $fillable = [
        'banco',
        'cuenta',
        'periodo_desde',
        'periodo_hasta',
        'nombre_archivo',
        'mime_type',
        'tamanio_bytes',
        'sha256',
        'paginas',
        'almacen',
        'drive_file_id',
        'ruta_local',
        'observaciones',
        'uploaded_by',
    ];

    /** Dónde está guardado el archivo no le sirve al frontend ni a Claude. */
    protected $hidden = ['drive_file_id', 'ruta_local', 'sha256'];

    protected $casts = [
        'periodo_desde' => 'date:Y-m-d',
        'periodo_hasta' => 'date:Y-m-d',
        'tamanio_bytes' => 'integer',
        'paginas' => 'integer',
        'uploaded_by' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function lineas(): HasMany
    {
        return $this->hasMany(ExtractoLinea::class, 'extracto_id')->orderBy('orden');
    }

    public function subidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
