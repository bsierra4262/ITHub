/**
 * Componentes de un servicio: helpers de cálculo y de formulario.
 *
 * `construirLineas` es el espejo de api/src/Services/ComponentesFactura.php y se
 * usa solo para la vista previa: el importe definitivo lo calcula el backend.
 */
import type { ServicioComponente, TipoComponente } from '@/types/servicio';

export const TIPOS_COMPONENTE: Array<{ value: TipoComponente; label: string; ayuda: string }> = [
  { value: 'fijo', label: 'Fijo', ayuda: 'Importe mensual fijo' },
  {
    value: 'variable_cantidad',
    label: 'Variable por cantidad',
    ayuda: 'Cantidad × precio unitario (ej. horas extra por tarifa)',
  },
  {
    value: 'variable_importe',
    label: 'Variable importe libre',
    ayuda: 'Importe que se carga cada mes al facturar',
  },
];

export function labelTipoComponente(tipo: TipoComponente): string {
  return TIPOS_COMPONENTE.find((t) => t.value === tipo)?.label ?? tipo;
}

// ------------------------------------------------------------
// Formulario (alta / edición)
// ------------------------------------------------------------

/** Fila del editor: todo string para atar directo a los inputs. */
export interface ComponenteDraft {
  id?: number;
  nombre: string;
  tipo: TipoComponente;
  importe: string;
  unidad: string;
  detalle: string;
}

export interface ComponentePayload {
  id?: number;
  nombre: string;
  tipo: TipoComponente;
  importe: number;
  unidad: string | null;
  detalle: string | null;
}

export function componentesToDrafts(componentes: ServicioComponente[] | undefined): ComponenteDraft[] {
  return (componentes ?? [])
    .filter((c) => c.activo)
    .sort((a, b) => a.orden - b.orden || a.id - b.id)
    .map((c) => ({
      id: c.id,
      nombre: c.nombre,
      tipo: c.tipo,
      importe: c.tipo === 'variable_importe' ? '' : String(Number(c.importe)),
      unidad: c.unidad ?? '',
      detalle: c.detalle ?? '',
    }));
}

export function draftsToPayload(drafts: ComponenteDraft[]): ComponentePayload[] {
  return drafts.map((d) => ({
    ...(d.id ? { id: d.id } : {}),
    nombre: d.nombre.trim(),
    tipo: d.tipo,
    importe: d.tipo === 'variable_importe' ? 0 : Number(d.importe) || 0,
    unidad: d.tipo === 'variable_cantidad' && d.unidad.trim() !== '' ? d.unidad.trim() : null,
    detalle: d.detalle.trim() !== '' ? d.detalle.trim() : null,
  }));
}

export function sumaFijosDrafts(drafts: ComponenteDraft[]): number {
  const suma = drafts
    .filter((d) => d.tipo === 'fijo')
    .reduce((s, d) => s + (Number(d.importe) || 0), 0);
  return Math.round(suma * 100) / 100;
}

/**
 * Devuelve el primer error del desglose, o null si está bien. Lista vacía = sin desglose.
 * `exigirFijo: false` se usa cuando la lista se suma a componentes ya existentes (ajustes).
 */
export function validarDrafts(
  drafts: ComponenteDraft[],
  { exigirFijo = true }: { exigirFijo?: boolean } = {},
): string | null {
  if (drafts.length === 0) return null;
  if (exigirFijo && !drafts.some((d) => d.tipo === 'fijo')) {
    return 'Tiene que haber al menos un componente fijo';
  }
  for (const [i, d] of drafts.entries()) {
    const n = i + 1;
    if (d.nombre.trim() === '') return `Componente ${n}: falta el nombre`;
    if (d.nombre.trim().length > 150) return `Componente ${n}: el nombre supera los 150 caracteres`;
    if (d.tipo !== 'variable_importe' && !(Number(d.importe) > 0)) {
      return d.tipo === 'fijo'
        ? `Componente ${n}: el importe tiene que ser mayor a 0`
        : `Componente ${n}: el precio unitario tiene que ser mayor a 0`;
    }
    if (d.detalle.length > 2000) return `Componente ${n}: el renglón de factura supera los 2000 caracteres`;
  }
  return null;
}

// ------------------------------------------------------------
// Facturación (vista previa)
// ------------------------------------------------------------

export interface InputComponente {
  cantidad?: string;
  importe?: string;
  nota?: string;
}

export interface LineaFactura {
  componenteId: number;
  nombre: string;
  tipo: TipoComponente;
  cantidad: number | null;
  precioUnitario: number | null;
  importe: number;
  detalle: string | null;
}

const round2 = (n: number): number => Math.round((n + Number.EPSILON) * 100) / 100;

export function formatoCantidad(n: number): string {
  return new Intl.NumberFormat('es-AR', { maximumFractionDigits: 2 }).format(n);
}

export function formatoImporte(n: number): string {
  return new Intl.NumberFormat('es-AR', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(n);
}

export function componentesActivos(componentes: ServicioComponente[] | undefined): ServicioComponente[] {
  return (componentes ?? [])
    .filter((c) => c.activo)
    .sort((a, b) => a.orden - b.orden || a.id - b.id);
}

export function tieneVariables(componentes: ServicioComponente[] | undefined): boolean {
  return componentesActivos(componentes).some((c) => c.tipo !== 'fijo');
}

/**
 * Arma los renglones de la factura.
 *
 * @param renderLinea resuelve los placeholders fijos de un renglón (mes, ciclo, cuota)
 */
export function construirLineas(
  componentes: ServicioComponente[] | undefined,
  importeCuota: number,
  inputs: Record<number, InputComponente>,
  renderLinea: (template: string) => string = (t) => t,
): { lineas: LineaFactura[]; importeSinIva: number; detalle: string | null } {
  const activos = componentesActivos(componentes);
  const fijos = activos.filter((c) => c.tipo === 'fijo');
  const sumaFijos = round2(fijos.reduce((s, c) => s + Number(c.importe), 0));
  const factor = sumaFijos > 0 ? importeCuota / sumaFijos : 0;

  const lineas: LineaFactura[] = [];
  let acumuladoFijo = 0;
  let hayTemplate = false;

  for (const c of activos) {
    let cantidad: number | null = null;
    let precio: number | null = null;
    let importe: number;
    const nota = (inputs[c.id]?.nota ?? '').trim();

    if (c.tipo === 'fijo') {
      const esUltimo = fijos[fijos.length - 1]?.id === c.id;
      importe = esUltimo ? round2(importeCuota - acumuladoFijo) : round2(Number(c.importe) * factor);
      acumuladoFijo += importe;
    } else if (c.tipo === 'variable_cantidad') {
      const q = Number(inputs[c.id]?.cantidad);
      if (!Number.isFinite(q) || q <= 0) continue;
      cantidad = round2(q);
      precio = Number(c.importe);
      importe = round2(cantidad * precio);
    } else {
      const v = Number(inputs[c.id]?.importe);
      if (!Number.isFinite(v) || v <= 0) continue;
      importe = round2(v);
    }

    let detalle: string | null = null;
    if (c.detalle && c.detalle.trim() !== '') {
      hayTemplate = true;
      let linea = renderLinea(c.detalle)
        .replaceAll('{CANTIDAD}', cantidad !== null ? formatoCantidad(cantidad) : '')
        .replaceAll('{UNIDAD}', c.unidad ?? '')
        .replaceAll('{TARIFA}', precio !== null ? formatoImporte(precio) : '')
        .replaceAll('{IMPORTE}', formatoImporte(importe))
        .replaceAll('{NOTA}', nota);
      if (nota !== '' && !c.detalle.includes('{NOTA}')) {
        linea = `${linea.trimEnd()} ${nota}`;
      }
      detalle = linea.trim();
    }

    lineas.push({
      componenteId: c.id,
      nombre: c.nombre,
      tipo: c.tipo,
      cantidad,
      precioUnitario: precio,
      importe,
      detalle,
    });
  }

  let total = lineas.reduce((s, l) => s + l.importe, 0);
  if (fijos.length === 0 && importeCuota > 0) total += importeCuota;

  return {
    lineas,
    importeSinIva: round2(total),
    detalle: hayTemplate ? lineas.map((l) => l.detalle ?? l.nombre).join('\n') : null,
  };
}

/** Payload `componentes` para POST /servicios/{id}/cuotas/{cid}/facturar */
export function inputsToPayload(
  componentes: ServicioComponente[] | undefined,
  inputs: Record<number, InputComponente>,
): Array<{ id: number; cantidad?: number; importe?: number; nota?: string }> {
  const out: Array<{ id: number; cantidad?: number; importe?: number; nota?: string }> = [];
  for (const c of componentesActivos(componentes)) {
    if (c.tipo === 'fijo') continue;
    const i = inputs[c.id] ?? {};
    const nota = (i.nota ?? '').trim();
    if (c.tipo === 'variable_cantidad') {
      const q = Number(i.cantidad);
      if (Number.isFinite(q) && q > 0) out.push({ id: c.id, cantidad: q, ...(nota ? { nota } : {}) });
    } else {
      const v = Number(i.importe);
      if (Number.isFinite(v) && v > 0) out.push({ id: c.id, importe: v, ...(nota ? { nota } : {}) });
    }
  }
  return out;
}
