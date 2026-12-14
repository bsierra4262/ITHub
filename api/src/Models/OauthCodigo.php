<?php

declare(strict_types=1);

namespace ITHub\Api\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Código de autorización OAuth de un solo uso (se guarda su hash).
 *
 * @property int $id
 * @property string $codigo_hash
 * @property int $oauth_cliente_id
 * @property int $user_id
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property \Carbon\Carbon $expires_at
 * @property \Carbon\Carbon|null $usado_at
 * @property int|null $oauth_conexion_id
 */
final class OauthCodigo extends Model
{
    protected $table = 'oauth_codigos';

    public const UPDATED_AT = null;

    protected $fillable = [
        'codigo_hash',
        'oauth_cliente_id',
        'user_id',
        'redirect_uri',
        'code_challenge',
        'expires_at',
        'usado_at',
        'oauth_conexion_id',
    ];

    protected $hidden = ['codigo_hash', 'code_challenge'];

    protected $casts = [
        'oauth_cliente_id' => 'integer',
        'user_id' => 'integer',
        'oauth_conexion_id' => 'integer',
        'expires_at' => 'datetime',
        'usado_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
