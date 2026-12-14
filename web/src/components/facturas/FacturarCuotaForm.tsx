'use client';

import { useEffect, useId, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { apiErrorMessage } from '@/lib/api';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useServicioMutations } from '@/hooks/useServicios';
import { useAuthStore } from '@/stores/auth';
import { money, date } from '@/lib/format';
import { cn } from '@/lib/utils';
import { TIPOS_FACTURA } from '@/lib/cliente-schema';
import {
  calcularPosicionEnCiclo,
  extractManualPlaceholders,
  renderTemplate,
} from '@/lib/template-renderer';
import {
  componentesActivos,
  construirLineas,
  formatoCantidad,
  inputsToPayload,
  type InputComponente,
} from '@/lib/componentes';
import type { Servicio, ServicioCuota } from '@/types/servicio';

/**
 * Formulario para facturar una cuota de un servicio.
 *
 * El estado, las validaciones y el envío viven en `useFacturarCuotaForm`; los
 * bloques visuales se exportan por separado para que el diálogo
 * (`FacturarCuotaModal`) y la facturación asistida los acomoden cada uno a su
 * manera sin duplicar la lógica.
 */

/** Lo que se necesita de la factura recién creada para avisar y linkearla. */
export interface FacturaCreada {
  id: number | null;
  numero: string;
}

/**
 * @param activo mientras está en true el formulario se considera abierto: al
 *   pasar a true se reinician los valores de los variables, del template y el
 *   detalle manual (lo que hacía el diálogo al abrirse).
 */
export function useFacturarCuotaForm(servicio: Servicio, cuota: ServicioCuota, activo = true) {
  const { facturarCuota } = useServicioMutations();
  const hoy = new Date().toISOString().slice(0, 10);
  const user = useAuthStore((s) => s.user);
  const [numero, setNumero] = useState('');
  const [tipo, setTipo] = useState<string>(servicio.tipo_factura_default || 'A');
  const [fechaFactura, setFechaFactura] = useState(hoy);
  const [vencimiento, setVencimiento] = useState('');
  const [tdc, setTdc] = useState<string>('');
  const [detalleManual, setDetalleManual] = useState<string | null>(null);
  const [inputs, setInputs] = useState<Record<string, string>>({});
  // Valores de los componentes variables (cantidad o importe libre) por id de componente
  const [compInputs, setCompInputs] = useState<Record<number, InputComponente>>({});
  const [loading, setLoading] = useState(false);

  const esUsd = servicio.moneda === 'USD';
  const componentes = useMemo(() => componentesActivos(servicio.componentes), [servicio.componentes]);
  const variables = componentes.filter((c) => c.tipo !== 'fijo');
  // El importe libre solo lo puede cargar un admin (el backend lo valida igual)
  const puedeImporteLibre = user?.rol === 'admin';

  const template = servicio.template_factura ?? '';
  const placeholders = useMemo(
    () => (template ? extractManualPlaceholders(template) : []),
    [template],
  );

  useEffect(() => {
    if (!activo) return;
    if (placeholders.length > 0) {
      const init: Record<string, string> = {};
      for (const p of placeholders) init[p.name] = p.defaultValue;
      setInputs(init);
    }
    setCompInputs({});
    setDetalleManual(null);
  }, [activo, placeholders]);

  // Contexto de placeholders (mes, posición en el ciclo, número de cuota)
  const ctxTemplate = useMemo(() => {
    const fechaCuota = cuota.fecha_prevista ? new Date(cuota.fecha_prevista) : new Date(fechaFactura);
    // Calcular pos/total del ciclo de tarifa para esta cuota
    const { pos, total } = calcularPosicionEnCiclo(
      fechaCuota,
      servicio.frecuencia_ajuste_meses ?? null,
      (servicio.cuotas ?? []).map((c) => ({
        fecha_prevista: c.fecha_prevista,
        estado: c.estado,
      })),
      (servicio.ajustes ?? []).map((a) => ({
        fecha_aplicacion: a.fecha_aplicacion,
        aplicado: a.aplicado,
      })),
      typeof servicio.fecha_inicio === 'string' ? servicio.fecha_inicio : undefined,
    );
    return {
      fecha: fechaCuota,
      inputs,
      posEnCiclo: pos,
      totalCiclo: total,
      numeroCuota: cuota.numero_cuota,
      totalCuotas: cuota.total_cuotas ?? null,
    };
  }, [cuota.fecha_prevista, cuota.numero_cuota, cuota.total_cuotas, fechaFactura, inputs, servicio]);

  // Desglose por componente (vista previa: el importe definitivo lo calcula el backend)
  const desglose = useMemo(
    () =>
      componentes.length > 0
        ? construirLineas(componentes, Number(cuota.importe), compInputs, (t) =>
            renderTemplate(t, ctxTemplate),
          )
        : null,
    [componentes, cuota.importe, compInputs, ctxTemplate],
  );

  const detalleGenerado = useMemo(() => {
    if (desglose?.detalle) return desglose.detalle;
    if (!template) return '';
    return renderTemplate(template, ctxTemplate);
  }, [desglose, template, ctxTemplate]);

  const detalleFinal = detalleManual ?? detalleGenerado;

  // Importes: sin IVA = cuota + variables; IVA del servicio; total en pesos si es USD
  const ivaPct = Number(servicio.iva_porcentaje ?? 21);
  const importeSinIva = desglose ? desglose.importeSinIva : Number(cuota.importe);
  const importeConIva = Math.round(importeSinIva * (1 + ivaPct / 100) * 100) / 100;
  const tdcNum = Number(tdc);
  const totalPesos = esUsd && tdcNum > 0 ? Math.round(importeConIva * tdcNum * 100) / 100 : null;

  /** Carga el valor de un componente variable y vuelve al detalle generado. */
  function setCompInput(id: number, patch: InputComponente) {
    setCompInputs((prev) => ({ ...prev, [id]: { ...prev[id], ...patch } }));
    setDetalleManual(null);
  }

  function setInput(name: string, value: string) {
    setInputs((prev) => ({ ...prev, [name]: value }));
  }

  /**
   * Valida y factura la cuota (POST /servicios/{id}/cuotas/{cid}/facturar).
   * Devuelve la factura creada, o null si no pasó la validación o falló el
   * backend (en ambos casos ya se mostró el error).
   */
  async function submit(): Promise<FacturaCreada | null> {
    if (!numero.trim()) {
      toast.error('Número de factura requerido');
      return null;
    }
    if (esUsd && (!tdc || Number(tdc) <= 0)) {
      toast.error('TDC requerido para servicios en USD');
      return null;
    }

    setLoading(true);
    try {
      const factura = await facturarCuota(servicio.id, cuota.id, {
        numero_factura: numero.trim(),
        tipo,
        fecha_factura: fechaFactura,
        vencimiento: vencimiento || undefined,
        tdc: esUsd ? Number(tdc) : null,
        detalle_factura: detalleFinal || undefined,
        ...(componentes.length > 0 ? { componentes: inputsToPayload(componentes, compInputs) } : {}),
      });
      const creada = factura as { id?: number; numero_factura?: string } | null;
      return { id: creada?.id ?? null, numero: creada?.numero_factura ?? numero.trim() };
    } catch (e) {
      toast.error(apiErrorMessage(e, 'No se pudo facturar'));
      return null;
    } finally {
      setLoading(false);
    }
  }

  return {
    servicio,
    cuota,
    esUsd,
    componentes,
    variables,
    puedeImporteLibre,
    template,
    placeholders,
    desglose,
    detalleFinal,
    detalleManual,
    ivaPct,
    importeSinIva,
    importeConIva,
    totalPesos,
    numero,
    setNumero,
    tipo,
    setTipo,
    fechaFactura,
    setFechaFactura,
    vencimiento,
    setVencimiento,
    tdc,
    setTdc,
    inputs,
    setInput,
    compInputs,
    setCompInput,
    setDetalleManual,
    loading,
    submit,
  };
}

export type FacturarCuotaFormState = ReturnType<typeof useFacturarCuotaForm>;

/** Resumen de la cuota: etiqueta, fecha, desglose por componente e importes. */
export function FacturarCuotaResumen({ form }: { form: FacturarCuotaFormState }) {
  const { servicio, cuota, desglose, ivaPct, importeSinIva, importeConIva, totalPesos } = form;
  return (
    <div className="mb-4 rounded-lg bg-neutral-50 p-3 text-sm">
      <div className="flex items-center justify-between">
        <span className="text-neutral-500">Cuota</span>
        <strong>{cuota.etiqueta ?? `Cuota Nº ${cuota.numero_cuota}`}</strong>
      </div>
      <div className="flex items-center justify-between">
        <span className="text-neutral-500">Fecha prevista</span>
        <span>{date(cuota.fecha_prevista)}</span>
      </div>

      {desglose && (
        <div className="mt-2 border-t border-neutral-200 pt-2">
          {desglose.lineas.map((l) => (
            <div key={l.componenteId} className="flex items-center justify-between">
              <span className="text-neutral-600">
                {l.nombre}
                {l.cantidad !== null && l.precioUnitario !== null && (
                  <span className="ml-1 text-xs text-neutral-400">
                    ({formatoCantidad(l.cantidad)} × {money(l.precioUnitario, servicio.moneda)})
                  </span>
                )}
              </span>
              <span className="tabular-nums">{money(l.importe, servicio.moneda)}</span>
            </div>
          ))}
        </div>
      )}

      <div className="mt-2 border-t border-neutral-200 pt-2">
        <div className="flex items-center justify-between">
          <span className="text-neutral-500">Importe sin IVA</span>
          <strong className="tabular-nums">{money(importeSinIva, servicio.moneda)}</strong>
        </div>
        <div className="flex items-center justify-between">
          <span className="text-neutral-500">Con IVA ({ivaPct}%)</span>
          <strong className="tabular-nums">{money(importeConIva, servicio.moneda)}</strong>
        </div>
        {totalPesos !== null && (
          <div className="flex items-center justify-between">
            <span className="text-neutral-500">Total en pesos</span>
            <strong className="tabular-nums">{money(totalPesos, 'ARS')}</strong>
          </div>
        )}
      </div>
    </div>
  );
}

/**
 * Datos de la factura: número, tipo, fechas y TDC (solo USD). Devuelve las
 * celdas sueltas: van adentro de una grilla de dos columnas.
 */
export function FacturarCuotaDatos({
  form,
  autoFocus = false,
  ayudaVencimiento,
}: {
  form: FacturarCuotaFormState;
  autoFocus?: boolean;
  /** Texto de ayuda debajo del vencimiento (opcional) */
  ayudaVencimiento?: string;
}) {
  const uid = useId();
  return (
    <>
      <div className="md:col-span-1">
        <Label htmlFor={`${uid}-numero`} className="mb-1 block">
          Número de factura *
        </Label>
        <Input
          id={`${uid}-numero`}
          value={form.numero}
          onChange={(e) => form.setNumero(e.target.value)}
          placeholder="0001-00000123"
          autoFocus={autoFocus}
        />
      </div>
      <div>
        <Label htmlFor={`${uid}-tipo`} className="mb-1 block">
          Tipo *
        </Label>
        <select
          id={`${uid}-tipo`}
          className="input-base"
          value={form.tipo}
          onChange={(e) => form.setTipo(e.target.value)}
        >
          {TIPOS_FACTURA.map((t) => (
            <option key={t} value={t}>
              {t.replace(/_/g, ' ')}
            </option>
          ))}
        </select>
      </div>
      <div>
        <Label htmlFor={`${uid}-fecha`} className="mb-1 block">
          Fecha factura *
        </Label>
        <Input
          id={`${uid}-fecha`}
          type="date"
          value={form.fechaFactura}
          onChange={(e) => form.setFechaFactura(e.target.value)}
        />
      </div>
      <div>
        <Label htmlFor={`${uid}-vencimiento`} className="mb-1 block">
          Vencimiento
        </Label>
        <Input
          id={`${uid}-vencimiento`}
          type="date"
          value={form.vencimiento}
          onChange={(e) => form.setVencimiento(e.target.value)}
          placeholder="Auto: fecha + plazo del cliente"
          aria-describedby={ayudaVencimiento ? `${uid}-vencimiento-ayuda` : undefined}
        />
        {ayudaVencimiento && (
          <p id={`${uid}-vencimiento-ayuda`} className="mt-1 text-xs text-neutral-500">
            {ayudaVencimiento}
          </p>
        )}
      </div>
      {form.esUsd && (
        <div>
          <Label htmlFor={`${uid}-tdc`} className="mb-1 block">
            TDC * (USD → ARS)
          </Label>
          <Input
            id={`${uid}-tdc`}
            type="number"
            step="0.0001"
            min={0}
            value={form.tdc}
            onChange={(e) => form.setTdc(e.target.value)}
            placeholder="Ej: 1050.5"
          />
        </div>
      )}
    </>
  );
}

/** Carga de los componentes variables del mes (cantidad por tarifa o importe libre). */
export function FacturarCuotaVariables({
  form,
  className,
}: {
  form: FacturarCuotaFormState;
  className?: string;
}) {
  const uid = useId();
  const { servicio, variables, puedeImporteLibre, compInputs, setCompInput } = form;
  if (variables.length === 0) return null;

  return (
    <div className={cn('rounded-lg border border-primary-100 bg-primary-50 p-3', className)}>
      <Label className="mb-2 block text-xs uppercase tracking-wide text-primary-700">
        Componentes variables del mes
      </Label>
      <div className="space-y-3">
        {variables.map((c) => {
          const bloqueado = c.tipo === 'variable_importe' && !puedeImporteLibre;
          return (
            <div key={c.id} className="grid grid-cols-1 gap-2 md:grid-cols-3">
              <div>
                <Label htmlFor={`${uid}-valor-${c.id}`} className="mb-1 block text-xs">
                  {c.nombre}
                  {c.tipo === 'variable_cantidad'
                    ? ` — cantidad (${c.unidad ?? 'unidad'} a ${money(c.importe, servicio.moneda)})`
                    : ` — importe (${servicio.moneda}, sin IVA)`}
                </Label>
                <Input
                  id={`${uid}-valor-${c.id}`}
                  type="number"
                  step="0.01"
                  min={0}
                  disabled={bloqueado}
                  value={
                    (c.tipo === 'variable_cantidad'
                      ? compInputs[c.id]?.cantidad
                      : compInputs[c.id]?.importe) ?? ''
                  }
                  onChange={(e) => {
                    const v = e.target.value;
                    setCompInput(c.id, c.tipo === 'variable_cantidad' ? { cantidad: v } : { importe: v });
                  }}
                  placeholder="0"
                />
              </div>
              <div className="md:col-span-2">
                <Label htmlFor={`${uid}-nota-${c.id}`} className="mb-1 block text-xs">
                  Aclaración para el renglón (opcional)
                </Label>
                <Input
                  id={`${uid}-nota-${c.id}`}
                  type="text"
                  maxLength={500}
                  disabled={bloqueado}
                  value={compInputs[c.id]?.nota ?? ''}
                  onChange={(e) => setCompInput(c.id, { nota: e.target.value })}
                  placeholder="Ej: 2 hs Juan + 2 hs Ana"
                />
              </div>
              {bloqueado && (
                <p className="text-xs text-amber-700 md:col-span-3">
                  Solo un administrador puede cargar importes libres.
                </p>
              )}
            </div>
          );
        })}
      </div>
      <p className="mt-2 text-xs text-primary-700">
        Si no hubo, dejalo vacío: ese renglón no sale en la factura.
      </p>
    </div>
  );
}

/**
 * Valores manuales del template y detalle de la factura. Devuelve las celdas
 * sueltas (ocupan las dos columnas de la grilla que las contiene).
 */
export function FacturarCuotaDetalle({ form }: { form: FacturarCuotaFormState }) {
  const uid = useId();
  const { servicio, cuota, template, placeholders, desglose, inputs, detalleFinal, detalleManual } = form;
  return (
    <>
      {placeholders.length > 0 && !desglose?.detalle && (
        <div className="md:col-span-2 rounded-lg border border-primary-100 bg-primary-50 p-3">
          <Label className="mb-2 block text-xs uppercase tracking-wide text-primary-700">
            Valores del template
          </Label>
          <div className="grid grid-cols-1 gap-2 md:grid-cols-2">
            {placeholders.map((p, i) => (
              <div key={p.name}>
                <Label htmlFor={`${uid}-ph-${i}`} className="mb-1 block text-xs">
                  {p.name}
                </Label>
                <Input
                  id={`${uid}-ph-${i}`}
                  type="text"
                  value={inputs[p.name] ?? ''}
                  onChange={(e) => form.setInput(p.name, e.target.value)}
                  placeholder={p.defaultValue}
                />
              </div>
            ))}
          </div>
        </div>
      )}

      <div className="md:col-span-2">
        <Label htmlFor={`${uid}-detalle`} className="mb-1 block">
          Detalle de la factura
        </Label>
        <Textarea
          id={`${uid}-detalle`}
          rows={3}
          value={detalleFinal}
          onChange={(e) => form.setDetalleManual(e.target.value)}
          placeholder={
            template || desglose?.detalle
              ? 'Editable manualmente — se completa desde el template del servicio.'
              : `Default: "${servicio.nombre} — ${cuota.etiqueta ?? 'Cuota ' + cuota.numero_cuota}"`
          }
        />
        {(template || desglose?.detalle) && detalleManual !== null && (
          <button
            type="button"
            onClick={() => form.setDetalleManual(null)}
            className="mt-1 text-xs text-primary-700 hover:underline"
          >
            Volver a usar el template
          </button>
        )}
      </div>
    </>
  );
}
