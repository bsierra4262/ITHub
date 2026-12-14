<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Componentes de un servicio de mantenimiento.
 *
 * Un servicio puede desglosarse en componentes:
 *  - fijo:              importe mensual fijo. La suma de los fijos activos es el
 *                       importe_base del servicio (y el importe de cada cuota).
 *  - variable_cantidad: se factura cantidad x precio unitario (ej. horas extra por tarifa).
 *                       `importe` guarda el precio unitario; la cantidad se carga al facturar.
 *  - variable_importe:  se factura un importe libre cargado al facturar (ej. HHEE de guardias).
 *
 * factura_componentes guarda el desglose de cada factura como snapshot: nombre,
 * cantidad, precio e importe al momento de facturar.
 *
 * servicio_ajustes.componentes guarda (JSON) el importe anterior y nuevo de cada
 * componente del ajuste, para poder aplicarlo componente por componente.
 *
 * Los servicios sin componentes siguen funcionando como antes (un solo importe_base).
 */
final class CreateServicioComponentes extends AbstractMigration
{
    private const TIPOS = ['fijo', 'variable_cantidad', 'variable_importe'];

    public function change(): void
    {
        $this->table('servicio_componentes', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('servicio_id', 'biginteger', ['signed' => false])
            ->addColumn('orden', 'integer', ['signed' => false, 'default' => 1])
            ->addColumn('nombre', 'string', ['limit' => 150])
            ->addColumn('tipo', 'enum', ['values' => self::TIPOS, 'default' => 'fijo'])
            ->addColumn('importe', 'decimal', [
                'precision' => 15, 'scale' => 2, 'default' => 0,
                'comment' => 'fijo: importe mensual; variable_cantidad: precio unitario; variable_importe: sin uso',
            ])
            ->addColumn('unidad', 'string', [
                'limit' => 30, 'null' => true,
                'comment' => 'Solo variable_cantidad: hora, visita, etc.',
            ])
            ->addColumn('detalle', 'text', [
                'null' => true, 'limit' => MysqlAdapter::TEXT_LONG,
                'comment' => 'Renglon del detalle de factura (admite placeholders del template)',
            ])
            ->addColumn('activo', 'boolean', ['default' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['servicio_id', 'orden'], ['name' => 'idx_scomp_servicio_orden'])
            ->addForeignKey('servicio_id', 'servicios', 'id', [
                'delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_scomp_servicio',
            ])
            ->create();

        $this->table('factura_componentes', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('factura_id', 'biginteger', ['signed' => false])
            ->addColumn('servicio_componente_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('orden', 'integer', ['signed' => false, 'default' => 1])
            ->addColumn('nombre', 'string', ['limit' => 150])
            ->addColumn('tipo', 'enum', ['values' => self::TIPOS, 'default' => 'fijo'])
            ->addColumn('cantidad', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('precio_unitario', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => true])
            ->addColumn('importe', 'decimal', [
                'precision' => 15, 'scale' => 2,
                'comment' => 'Importe sin IVA del renglon, en la moneda de la factura',
            ])
            ->addColumn('detalle', 'text', ['null' => true, 'limit' => MysqlAdapter::TEXT_LONG])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['factura_id', 'orden'], ['name' => 'idx_fcomp_factura_orden'])
            ->addIndex(['servicio_componente_id'], ['name' => 'idx_fcomp_componente'])
            ->addForeignKey('factura_id', 'facturas_venta', 'id', [
                'delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_fcomp_factura',
            ])
            ->addForeignKey('servicio_componente_id', 'servicio_componentes', 'id', [
                'delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_fcomp_componente',
            ])
            ->create();

        $this->table('servicio_ajustes')
            ->addColumn('componentes', 'text', [
                'null' => true,
                'limit' => MysqlAdapter::TEXT_LONG,
                'after' => 'porcentaje_variacion',
                'comment' => 'JSON: importe anterior/nuevo por componente (null si el servicio no tiene componentes)',
            ])
            ->update();
    }
}
