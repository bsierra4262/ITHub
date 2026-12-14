<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Gestión de cobranza asistida.
 *
 *  - extractos: PDF de extractos bancarios subidos a la app (el archivo vive en
 *    Google Drive; acá quedan los metadatos).
 *  - extracto_lineas: cada renglón de texto del PDF con su posición en la página
 *    (fracciones 0..1 del ancho / alto), para poder mostrar el extracto "en la
 *    posición del pago". Los renglones que parecen un movimiento llevan además
 *    fecha, importe y tipo (crédito / débito) interpretados.
 *  - cobranza_propuestas: disposición propuesta para una factura pendiente
 *    (pago verificado / sigue impago / con error), con el movimiento del extracto
 *    que la respalda y el criterio usado. Las crea Claude por el conector MCP o
 *    una persona desde la web, y SIEMPRE las confirma una persona: recién al
 *    confirmar se toca la factura.
 *
 * Una propuesta = un par (factura, movimiento). Un pago que cubre varias facturas
 * son varias propuestas sobre el mismo renglón; una factura cobrada en varios
 * pagos son varias propuestas sobre la misma factura.
 */
final class CreateCobranzaExtractos extends AbstractMigration
{
    public function change(): void
    {
        $this->table('extractos', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('banco', 'string', ['limit' => 80])
            ->addColumn('cuenta', 'string', ['limit' => 80, 'null' => true])
            ->addColumn('periodo_desde', 'date', ['null' => true])
            ->addColumn('periodo_hasta', 'date', ['null' => true])
            ->addColumn('nombre_archivo', 'string', ['limit' => 255])
            ->addColumn('mime_type', 'string', ['limit' => 100, 'default' => 'application/pdf'])
            ->addColumn('tamanio_bytes', 'biginteger', ['signed' => false, 'default' => 0])
            ->addColumn('sha256', 'char', ['limit' => 64, 'comment' => 'Para no subir dos veces el mismo archivo'])
            ->addColumn('paginas', 'integer', ['signed' => false, 'default' => 0])
            ->addColumn('almacen', 'enum', ['values' => ['drive', 'local'], 'default' => 'drive'])
            ->addColumn('drive_file_id', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('ruta_local', 'string', [
                'limit' => 255, 'null' => true,
                'comment' => 'Solo desarrollo sin Drive: nombre del archivo en storage/extractos',
            ])
            ->addColumn('observaciones', 'text', ['null' => true, 'limit' => MysqlAdapter::TEXT_LONG])
            ->addColumn('uploaded_by', 'biginteger', ['signed' => false])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addColumn('deleted_at', 'datetime', ['null' => true])
            ->addIndex(['sha256'], ['name' => 'idx_ext_sha'])
            ->addIndex(['deleted_at'], ['name' => 'idx_ext_deleted'])
            ->addForeignKey('uploaded_by', 'users', 'id', [
                'delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_ext_user',
            ])
            ->create();

        $this->table('extracto_lineas', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('extracto_id', 'biginteger', ['signed' => false])
            ->addColumn('pagina', 'integer', ['signed' => false])
            ->addColumn('orden', 'integer', ['signed' => false, 'comment' => 'Orden de lectura dentro del extracto'])
            ->addColumn('texto', 'string', ['limit' => 600])
            ->addColumn('x0', 'decimal', ['precision' => 7, 'scale' => 5, 'default' => 0])
            ->addColumn('y0', 'decimal', ['precision' => 7, 'scale' => 5, 'default' => 0])
            ->addColumn('x1', 'decimal', ['precision' => 7, 'scale' => 5, 'default' => 0])
            ->addColumn('y1', 'decimal', ['precision' => 7, 'scale' => 5, 'default' => 0])
            ->addColumn('es_movimiento', 'boolean', ['default' => false])
            ->addColumn('fecha', 'date', ['null' => true])
            ->addColumn('importe', 'decimal', [
                'precision' => 15, 'scale' => 2, 'null' => true,
                'comment' => 'Valor absoluto del movimiento',
            ])
            ->addColumn('tipo', 'enum', [
                'values' => ['credito', 'debito', 'desconocido'], 'null' => true,
            ])
            ->addColumn('saldo', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => true])
            ->addIndex(['extracto_id', 'orden'], ['name' => 'idx_extlin_orden'])
            ->addIndex(['extracto_id', 'es_movimiento', 'tipo'], ['name' => 'idx_extlin_mov'])
            ->addIndex(['importe'], ['name' => 'idx_extlin_importe'])
            ->addForeignKey('extracto_id', 'extractos', 'id', [
                'delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_extlin_extracto',
            ])
            ->create();

        $this->table('cobranza_propuestas', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('factura_id', 'biginteger', ['signed' => false])
            ->addColumn('disposicion', 'enum', ['values' => ['pago_verificado', 'sigue_impago', 'con_error']])
            ->addColumn('estado', 'enum', [
                'values' => ['pendiente', 'confirmada', 'descartada', 'reemplazada'], 'default' => 'pendiente',
            ])
            ->addColumn('origen', 'enum', ['values' => ['claude', 'manual'], 'default' => 'manual'])
            ->addColumn('extracto_linea_id', 'biginteger', ['signed' => false, 'null' => true])
            // Datos del movimiento: copia del renglón del extracto, o transcripción
            // hecha desde el chat cuando el extracto no está cargado en la app.
            ->addColumn('mov_fecha', 'date', ['null' => true])
            ->addColumn('mov_importe', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => true])
            ->addColumn('mov_texto', 'string', ['limit' => 600, 'null' => true])
            ->addColumn('mov_banco', 'string', ['limit' => 80, 'null' => true])
            ->addColumn('importe_imputado', 'decimal', [
                'precision' => 15, 'scale' => 2, 'null' => true,
                'comment' => 'Parte del movimiento que se aplica a esta factura',
            ])
            ->addColumn('retenciones', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => true])
            ->addColumn('criterio', 'text', [
                'null' => true, 'limit' => MysqlAdapter::TEXT_LONG,
                'comment' => 'Por qué se propone esta disposición',
            ])
            ->addColumn('nota_revision', 'text', [
                'null' => true, 'limit' => MysqlAdapter::TEXT_LONG,
                'comment' => 'Corrección o criterio nuevo que dejó quien revisó',
            ])
            ->addColumn('aplicado', 'text', [
                'null' => true, 'limit' => MysqlAdapter::TEXT_LONG,
                'comment' => 'JSON: qué se cambió en la factura al confirmar',
            ])
            ->addColumn('created_by', 'biginteger', ['signed' => false])
            ->addColumn('revisado_por', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('revisado_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['factura_id', 'estado'], ['name' => 'idx_cprop_factura_estado'])
            ->addIndex(['estado'], ['name' => 'idx_cprop_estado'])
            ->addIndex(['extracto_linea_id'], ['name' => 'idx_cprop_linea'])
            ->addForeignKey('factura_id', 'facturas_venta', 'id', [
                'delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_cprop_factura',
            ])
            ->addForeignKey('extracto_linea_id', 'extracto_lineas', 'id', [
                'delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_cprop_linea',
            ])
            ->addForeignKey('created_by', 'users', 'id', [
                'delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_cprop_creador',
            ])
            ->addForeignKey('revisado_por', 'users', 'id', [
                'delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_cprop_revisor',
            ])
            ->create();
    }
}
