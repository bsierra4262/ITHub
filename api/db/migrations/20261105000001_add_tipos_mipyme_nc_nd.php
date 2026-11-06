<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Agrega los comprobantes MiPyME de credito y debito (codigos AFIP 202, 203,
 * 207 y 208) al enum compartido de tipos de factura:
 *   NC_MIPYME_A, NC_MIPYME_B, ND_MIPYME_A, ND_MIPYME_B
 *
 * El enum vive en tres columnas: facturas_venta.tipo, clientes.tipo_default
 * y servicios.tipo_factura_default. Se amplia en las tres.
 */
final class AddTiposMipymeNcNd extends AbstractMigration
{
    private const TIPOS_ANTERIORES = [
        'A', 'B', 'E',
        'CREDITO_MIPYME_A', 'CREDITO_MIPYME_B',
        'NC_A', 'NC_B', 'NC_E',
        'ND_A', 'ND_B', 'ND_E',
    ];

    private const TIPOS_NUEVOS = [
        'A', 'B', 'E',
        'CREDITO_MIPYME_A', 'CREDITO_MIPYME_B',
        'NC_A', 'NC_B', 'NC_E',
        'ND_A', 'ND_B', 'ND_E',
        'NC_MIPYME_A', 'NC_MIPYME_B',
        'ND_MIPYME_A', 'ND_MIPYME_B',
    ];

    public function up(): void
    {
        $this->aplicar(self::TIPOS_NUEVOS);
    }

    public function down(): void
    {
        $this->aplicar(self::TIPOS_ANTERIORES);
    }

    /** @param string[] $valores */
    private function aplicar(array $valores): void
    {
        $this->table('facturas_venta')
            ->changeColumn('tipo', 'enum', ['values' => $valores])
            ->update();

        $this->table('clientes')
            ->changeColumn('tipo_default', 'enum', ['values' => $valores, 'null' => true])
            ->update();

        $this->table('servicios')
            ->changeColumn('tipo_factura_default', 'enum', [
                'values' => $valores,
                'default' => 'A',
                'comment' => 'Tipo de factura que asigna el cron al generar facturas automaticas',
            ])
            ->update();
    }
}
