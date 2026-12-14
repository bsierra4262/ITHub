'use client';

import { Plus, Trash2, ArrowUp, ArrowDown } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { money } from '@/lib/format';
import {
  TIPOS_COMPONENTE,
  sumaFijosDrafts,
  type ComponenteDraft,
} from '@/lib/componentes';
import type { Moneda } from '@/types/factura';
import type { TipoComponente } from '@/types/servicio';

export interface ComponentesEditorProps {
  value: ComponenteDraft[];
  onChange: (next: ComponenteDraft[]) => void;
  moneda: Moneda;
  /**
   * Importe base que no se puede cambiar desde acá (servicio con cuotas
   * facturadas): si la suma de fijos difiere se avisa que hay que usar un ajuste.
   */
  sumaBloqueada?: number;
  error?: string | null;
  /** Sin texto de ayuda ni resumen: para agregar componentes dentro de otro diálogo (ajustes) */
  compacto?: boolean;
}

/**
 * Editor del desglose de un servicio de mantenimiento en componentes.
 * Sin filas = el servicio tiene un único importe base (comportamiento clásico).
 */
export function ComponentesEditor({
  value,
  onChange,
  moneda,
  sumaBloqueada,
  error,
  compacto = false,
}: ComponentesEditorProps) {
  const suma = sumaFijosDrafts(value);
  const sumaCambio =
    sumaBloqueada !== undefined && value.length > 0 && Math.abs(suma - sumaBloqueada) > 0.005;

  function set(i: number, patch: Partial<ComponenteDraft>) {
    onChange(value.map((d, idx) => (idx === i ? { ...d, ...patch } : d)));
  }

  function agregar(tipo: TipoComponente) {
    onChange([
      ...value,
      { nombre: '', tipo, importe: '', unidad: tipo === 'variable_cantidad' ? 'hora' : '', detalle: '' },
    ]);
  }

  function quitar(i: number) {
    onChange(value.filter((_, idx) => idx !== i));
  }

  function mover(i: number, delta: -1 | 1) {
    const j = i + delta;
    if (j < 0 || j >= value.length) return;
    const next = [...value];
    [next[i], next[j]] = [next[j], next[i]];
    onChange(next);
  }

  return (
    <div>
      {value.length === 0 && !compacto && (
        <p className="mb-3 text-sm text-neutral-500">
          Sin desglose: el servicio factura un único importe por cuota. Agregá componentes si la
          factura tiene varios renglones o una parte variable (horas extra, guardias).
        </p>
      )}

      <div className="space-y-3">
        {value.map((d, i) => (
          <div key={d.id ?? `nuevo-${i}`} className="rounded-lg border border-neutral-200 p-3">
            <div className="grid grid-cols-1 gap-3 md:grid-cols-12">
              <div className="md:col-span-5">
                <Label className="mb-1 block text-xs">Nombre</Label>
                <Input
                  value={d.nombre}
                  maxLength={150}
                  onChange={(e) => set(i, { nombre: e.target.value })}
                  placeholder="Ej: Mesa de ayuda"
                />
              </div>

              <div className="md:col-span-3">
                <Label className="mb-1 block text-xs">Tipo</Label>
                <select
                  className="input-base"
                  value={d.tipo}
                  onChange={(e) => {
                    const tipo = e.target.value as TipoComponente;
                    set(i, {
                      tipo,
                      importe: tipo === 'variable_importe' ? '' : d.importe,
                      unidad: tipo === 'variable_cantidad' ? d.unidad || 'hora' : '',
                    });
                  }}
                >
                  {TIPOS_COMPONENTE.map((t) => (
                    <option key={t.value} value={t.value}>
                      {t.label}
                    </option>
                  ))}
                </select>
              </div>

              {d.tipo !== 'variable_importe' && (
                <div className="md:col-span-2">
                  <Label className="mb-1 block text-xs">
                    {d.tipo === 'fijo' ? `Importe (${moneda})` : `Precio unit. (${moneda})`}
                  </Label>
                  <Input
                    type="number"
                    step="0.01"
                    min={0}
                    value={d.importe}
                    onChange={(e) => set(i, { importe: e.target.value })}
                    placeholder="0.00"
                  />
                </div>
              )}

              {d.tipo === 'variable_cantidad' && (
                <div className="md:col-span-2">
                  <Label className="mb-1 block text-xs">Unidad</Label>
                  <Input
                    value={d.unidad}
                    maxLength={30}
                    onChange={(e) => set(i, { unidad: e.target.value })}
                    placeholder="hora"
                  />
                </div>
              )}

              {d.tipo === 'variable_importe' && (
                <p className="self-end pb-2 text-xs text-neutral-500 md:col-span-4">
                  El importe se carga cada mes al facturar la cuota.
                </p>
              )}

              <div className="md:col-span-12">
                <Label className="mb-1 block text-xs">Renglón en el detalle de la factura (opcional)</Label>
                <Textarea
                  rows={2}
                  value={d.detalle}
                  onChange={(e) => set(i, { detalle: e.target.value })}
                  placeholder={
                    d.tipo === 'variable_cantidad'
                      ? '2. Soporte on Site. {CANTIDAD} {UNIDAD} extra.'
                      : d.tipo === 'variable_importe'
                        ? '3.-Guardias pasivas HHEE {NOTA}'
                        : '1.-Servicio de Mesa de Ayuda - Mes de {MES_ANTERIOR} {ANIO_MES_ANTERIOR} - Mes {POS_EN_CICLO} de {TOTAL_CICLO}'
                  }
                />
              </div>
            </div>

            <div className="mt-2 flex items-center justify-end gap-1">
              <Button type="button" variant="ghost" size="sm" onClick={() => mover(i, -1)} disabled={i === 0} title="Subir">
                <ArrowUp className="h-4 w-4" />
              </Button>
              <Button
                type="button"
                variant="ghost"
                size="sm"
                onClick={() => mover(i, 1)}
                disabled={i === value.length - 1}
                title="Bajar"
              >
                <ArrowDown className="h-4 w-4" />
              </Button>
              <Button type="button" variant="ghost" size="sm" onClick={() => quitar(i)} title="Quitar componente">
                <Trash2 className="h-4 w-4 text-rose-600" />
              </Button>
            </div>
          </div>
        ))}
      </div>

      <div className="mt-3 flex flex-wrap items-center gap-2">
        <Button type="button" variant="secondary" size="sm" onClick={() => agregar('fijo')}>
          <Plus className="h-4 w-4" />
          Componente fijo
        </Button>
        <Button type="button" variant="secondary" size="sm" onClick={() => agregar('variable_cantidad')}>
          <Plus className="h-4 w-4" />
          Variable por cantidad
        </Button>
        <Button type="button" variant="secondary" size="sm" onClick={() => agregar('variable_importe')}>
          <Plus className="h-4 w-4" />
          Variable importe libre
        </Button>
      </div>

      {value.length > 0 && !compacto && (
        <div className="mt-4 rounded-lg bg-neutral-50 p-3 text-sm">
          <div className="flex items-center justify-between">
            <span className="text-neutral-500">Importe base por cuota (suma de fijos, sin IVA)</span>
            <strong>{money(suma, moneda)}</strong>
          </div>
          <p className="mt-1 text-xs text-neutral-500">
            Los renglones admiten los mismos placeholders que el template, más {'{CANTIDAD}'},{' '}
            {'{UNIDAD}'}, {'{TARIFA}'}, {'{IMPORTE}'} y {'{NOTA}'}. Si algún componente define su renglón, el
            detalle de la factura se arma con los renglones y no con el template general. Los
            servicios con componentes variables no se facturan solos: la cuota espera la carga del mes.
          </p>
        </div>
      )}

      {sumaCambio && (
        <p className="mt-2 text-xs text-amber-700">
          El servicio ya tiene cuotas facturadas: la suma de los fijos tiene que seguir siendo{' '}
          {money(sumaBloqueada, moneda)}. Para cambiar importes cargá un ajuste de precio.
        </p>
      )}
      {error && <p className="mt-2 text-xs text-rose-600">{error}</p>}
    </div>
  );
}
