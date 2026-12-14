<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Preferencias de facturación y de avisos en tres niveles:
 *
 *   global (config_app)  →  servicio  →  cuota
 *
 * Cada nivel puede dejar el valor en NULL para heredar del anterior.
 *
 *  - facturacion_automatica: si el cron genera sola la factura provisoria
 *    cuando llega la fecha de la cuota (1) o la cuota espera que alguien la
 *    facture a mano (0). Los servicios con componentes variables son siempre
 *    manuales, sin importar esta preferencia.
 *  - recordatorios_clientes: si el cron manda al cliente los recordatorios de
 *    pago (vencimiento próximo / factura vencida) de las facturas de esa cuota.
 *
 * Defaults globales: facturación automática encendida (comportamiento previo)
 * y recordatorios a clientes APAGADOS hasta que un admin los active.
 */
final class PreferenciasFacturacionYAvisos extends AbstractMigration
{
    public function up(): void
    {
        foreach (['servicios' => 'tipo_factura_default', 'servicio_cuotas' => 'dias_cubiertos'] as $tabla => $despuesDe) {
            $this->table($tabla)
                ->addColumn('facturacion_automatica', 'boolean', [
                    'null' => true, 'default' => null, 'after' => $despuesDe,
                    'comment' => 'NULL = hereda (cuota → servicio → global)',
                ])
                ->addColumn('recordatorios_clientes', 'boolean', [
                    'null' => true, 'default' => null, 'after' => 'facturacion_automatica',
                    'comment' => 'NULL = hereda (cuota → servicio → global)',
                ])
                ->update();
        }

        $ahora = date('Y-m-d H:i:s');
        $claves = [
            [
                'clave' => 'facturacion_automatica',
                'valor' => '1',
                'tipo' => 'bool',
                'descripcion' => 'Generar sola la factura provisoria cuando llega la fecha de la cuota. Se puede cambiar por servicio y por cuota.',
            ],
            [
                'clave' => 'recordatorios_clientes',
                'valor' => '0',
                'tipo' => 'bool',
                'descripcion' => 'Enviar por mail a los clientes los recordatorios de pago (vencimiento próximo y factura vencida). Se puede cambiar por servicio y por cuota.',
            ],
        ];
        foreach ($claves as $c) {
            $existe = $this->fetchRow(sprintf("SELECT clave FROM config_app WHERE clave = '%s'", $c['clave']));
            if ($existe === false || $existe === null || $existe === []) {
                $this->table('config_app')->insert($c + ['updated_at' => $ahora])->saveData();
            }
        }
    }

    public function down(): void
    {
        $this->execute("DELETE FROM config_app WHERE clave IN ('facturacion_automatica', 'recordatorios_clientes')");
        foreach (['servicios', 'servicio_cuotas'] as $tabla) {
            $this->table($tabla)
                ->removeColumn('facturacion_automatica')
                ->removeColumn('recordatorios_clientes')
                ->update();
        }
    }
}
