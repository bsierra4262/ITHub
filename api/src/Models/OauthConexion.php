<?php

declare(strict_types=1);

namespace ITHub\Api\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conexión autorizada de una aplicación (Claude) en nombre de un usuario.
 * Solo se guardan hashes de los tokens.
 *
 * @property int $id
 * @property int $oauth_cliente_id
 * @property int $user_id
 * @property string $access_hash
 * @property \Carbon\Carbon $access_expires_at
 * @property string $refresh_hash
 * @property \Carbon\Carbon $refresh_expires_at
 * @property string|null $refresh_anterior_hash
 * @property \Carbon\Carbon|null $revocada_at
 * @property string|null $motivo_revocacion
 * @property \Carbon\Carbon|null $ultimo_uso_at
 * @property string|null $ultimo_uso_ip
 */
final class OauthConexion extends Model
{
    protected $table = 'oauth_conexiones';

    protected $fillable = [
        'oauth_cliente_id',
        'user_id',
        'access_hash',
        'access_expires_at',
        'refresh_hash',
        'refresh_expires_at',
        'refresh_anterior_hash',
        'revocada_at',
        'motivo_revocacion',
        'ultimo_uso_at',
        'ultimo_uso_ip',
    ];

    protected $hidden = ['access_hash', 'refresh_hash', 'refresh_anterior_hash'];

    protected $casts = [
        'oauth_cliente_id' => 'integer',
        'user_id' => 'integer',
        'access_expires_at' => 'datetime',
        'refresh_expires_at' => 'datetime',
        'revocada_at' => 'datetime',
        'ultimo_uso_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(OauthCliente::class, 'oauth_cliente_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
