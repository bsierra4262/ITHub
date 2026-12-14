<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Conector MCP para Claude: login OAuth 2.1 (authorization code + PKCE).
 *
 *  - oauth_clientes: aplicaciones registradas (Claude se registra solo por
 *    Dynamic Client Registration). Son clientes públicos: no hay client_secret,
 *    la seguridad la da PKCE + la lista cerrada de redirect URIs.
 *  - oauth_codigos: códigos de autorización de un solo uso (viven 2 minutos).
 *  - oauth_conexiones: una fila por conexión autorizada. Guarda SOLO los hashes
 *    (sha256) del access token y del refresh token vigentes, más el hash del
 *    refresh anterior para detectar reuso.
 *
 * Estas credenciales son independientes del login de la web (JWT + cookie): un
 * token del conector solo sirve para /mcp, y un JWT de la web no sirve ahí.
 */
final class CreateOauthMcp extends AbstractMigration
{
    public function change(): void
    {
        $this->table('oauth_clientes', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('client_id', 'string', ['limit' => 64])
            ->addColumn('nombre', 'string', ['limit' => 120])
            ->addColumn('redirect_uris', 'text', ['limit' => MysqlAdapter::TEXT_REGULAR, 'comment' => 'JSON'])
            ->addColumn('created_ip', 'string', ['limit' => 45, 'null' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['client_id'], ['unique' => true, 'name' => 'uq_oauthcli_client'])
            ->create();

        $this->table('oauth_conexiones', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('oauth_cliente_id', 'biginteger', ['signed' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false])
            ->addColumn('access_hash', 'char', ['limit' => 64])
            ->addColumn('access_expires_at', 'datetime')
            ->addColumn('refresh_hash', 'char', ['limit' => 64])
            ->addColumn('refresh_expires_at', 'datetime')
            ->addColumn('refresh_anterior_hash', 'char', ['limit' => 64, 'null' => true])
            ->addColumn('revocada_at', 'datetime', ['null' => true])
            ->addColumn('motivo_revocacion', 'string', ['limit' => 40, 'null' => true])
            ->addColumn('ultimo_uso_at', 'datetime', ['null' => true])
            ->addColumn('ultimo_uso_ip', 'string', ['limit' => 45, 'null' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['access_hash'], ['unique' => true, 'name' => 'uq_oauthcon_access'])
            ->addIndex(['refresh_hash'], ['unique' => true, 'name' => 'uq_oauthcon_refresh'])
            ->addIndex(['refresh_anterior_hash'], ['name' => 'idx_oauthcon_refresh_ant'])
            ->addIndex(['user_id', 'revocada_at'], ['name' => 'idx_oauthcon_user'])
            ->addForeignKey('oauth_cliente_id', 'oauth_clientes', 'id', [
                'delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_oauthcon_cliente',
            ])
            ->addForeignKey('user_id', 'users', 'id', [
                'delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_oauthcon_user',
            ])
            ->create();

        $this->table('oauth_codigos', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('codigo_hash', 'char', ['limit' => 64])
            ->addColumn('oauth_cliente_id', 'biginteger', ['signed' => false])
            ->addColumn('user_id', 'biginteger', ['signed' => false])
            ->addColumn('redirect_uri', 'string', ['limit' => 500])
            ->addColumn('code_challenge', 'string', ['limit' => 128])
            ->addColumn('expires_at', 'datetime')
            ->addColumn('usado_at', 'datetime', ['null' => true])
            ->addColumn('oauth_conexion_id', 'biginteger', [
                'signed' => false, 'null' => true,
                'comment' => 'Conexión emitida con este código (se revoca si el código se presenta dos veces)',
            ])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['codigo_hash'], ['unique' => true, 'name' => 'uq_oauthcod_hash'])
            ->addIndex(['expires_at'], ['name' => 'idx_oauthcod_expira'])
            ->addForeignKey('oauth_cliente_id', 'oauth_clientes', 'id', [
                'delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_oauthcod_cliente',
            ])
            ->addForeignKey('user_id', 'users', 'id', [
                'delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_oauthcod_user',
            ])
            ->addForeignKey('oauth_conexion_id', 'oauth_conexiones', 'id', [
                'delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_oauthcod_conexion',
            ])
            ->create();
    }
}
