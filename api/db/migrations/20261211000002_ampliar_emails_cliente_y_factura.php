<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Los campos de mail de clientes y facturas pasan a admitir varios
 * destinatarios separados por `;` o `,` (ver ITHub\Api\Helpers\EmailList),
 * así que se amplían de 150 a 500 caracteres.
 */
final class AmpliarEmailsClienteYFactura extends AbstractMigration
{
    private const COLUMNAS = ['mail_envio_factura', 'mail_gestion_cobranza'];

    public function up(): void
    {
        $this->cambiarLargo(500);
    }

    public function down(): void
    {
        $this->cambiarLargo(150);
    }

    private function cambiarLargo(int $largo): void
    {
        foreach (['clientes', 'facturas_venta'] as $tabla) {
            $t = $this->table($tabla);
            foreach (self::COLUMNAS as $col) {
                $t->changeColumn($col, 'string', ['limit' => $largo, 'null' => true]);
            }
            $t->update();
        }
    }
}
