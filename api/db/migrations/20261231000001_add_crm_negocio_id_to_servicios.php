<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Vínculo de un servicio con el negocio ganado del CRM del que salió.
 *
 * NULL = cargado a mano (o histórico). Único: un negocio del CRM se carga una
 * sola vez. Es el id que va a usar también lo que se asocie al negocio desde
 * otras aplicaciones (pólizas, facturas de compra).
 */
final class AddCrmNegocioIdToServicios extends AbstractMigration
{
    public function change(): void
    {
        $this->table('servicios')
            ->addColumn('crm_negocio_id', 'biginteger', [
                'signed' => false, 'null' => true, 'after' => 'cliente_id',
                'comment' => 'id del negocio en el CRM; NULL = cargado a mano',
            ])
            ->addIndex(['crm_negocio_id'], ['name' => 'uq_servicios_crm_negocio', 'unique' => true])
            ->update();
    }
}
