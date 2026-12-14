'use client';

import { Label } from '@/components/ui/label';
import { PreferenciaSelect } from '@/components/servicios/PreferenciaSelect';
import { usePreferenciasFacturacion } from '@/hooks/useServicios';

/** Preferencias del servicio. null = sigue la configuración general. */
export interface PreferenciasServicio {
  facturacion_automatica: boolean | null;
  recordatorios_clientes: boolean | null;
}

export const PREFERENCIAS_HEREDADAS: PreferenciasServicio = {
  facturacion_automatica: null,
  recordatorios_clientes: null,
};

export interface PreferenciasServicioFieldsProps {
  value: PreferenciasServicio;
  onChange: (next: PreferenciasServicio) => void;
  /** Con componentes variables la facturación es siempre manual */
  tieneVariables?: boolean;
}

/**
 * Facturación automática / manual y recordatorios al cliente para un servicio.
 * Cada una puede quedar "según configuración general" o fijarse acá; después
 * se puede cambiar puntualmente por cuota desde Facturas → Próximas a facturar.
 */
export function PreferenciasServicioFields({
  value,
  onChange,
  tieneVariables,
}: PreferenciasServicioFieldsProps) {
  const globales = usePreferenciasFacturacion();

  return (
    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
      <div>
        <Label className="mb-1 block">Facturación de las cuotas</Label>
        {tieneVariables ? (
          <p className="rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm text-neutral-600">
            Manual: el servicio tiene componentes variables que se cargan al facturar.
          </p>
        ) : (
          <PreferenciaSelect
            ariaLabel="Facturación de las cuotas"
            value={value.facturacion_automatica}
            onChange={(v) => onChange({ ...value, facturacion_automatica: v })}
            labelSi="Automática"
            labelNo="Manual"
            heredado={globales?.facturacion_automatica ?? null}
          />
        )}
        <p className="mt-1 text-xs text-neutral-500">
          Automática: al llegar la fecha de la cuota se genera sola la factura provisoria. Manual: la
          cuota queda lista para que la factures vos.
        </p>
      </div>

      <div>
        <Label className="mb-1 block">Recordatorios de pago al cliente</Label>
        <PreferenciaSelect
          ariaLabel="Recordatorios de pago al cliente"
          value={value.recordatorios_clientes}
          onChange={(v) => onChange({ ...value, recordatorios_clientes: v })}
          labelSi="Enviar"
          labelNo="No enviar"
          heredado={globales?.recordatorios_clientes ?? null}
        />
        <p className="mt-1 text-xs text-neutral-500">
          Mails al cliente por vencimiento próximo y factura vencida de este servicio.
        </p>
      </div>

      <p className="text-xs text-neutral-500 md:col-span-2">
        Las dos opciones se pueden cambiar para una cuota puntual desde Facturas → Próximas a facturar.
      </p>
    </div>
  );
}
