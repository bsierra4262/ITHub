<?php

declare(strict_types=1);

namespace ITHub\Api\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Aplicación registrada para conectarse por OAuth (conector MCP de Claude).
 *
 * @property int $id
 * @property string $client_id
 * @property string $nombre
 * @property array $redirect_uris
 * @property string|null $created_ip
 */
final class OauthCliente extends Model
{
    protected $table = 'oauth_clientes';

    protected $fillable = ['client_id', 'nombre', 'redirect_uris', 'created_ip'];

    protected $casts = [
        'redirect_uris' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function conexiones(): HasMany
    {
        return $this->hasMany(OauthConexion::class, 'oauth_cliente_id');
    }
}
