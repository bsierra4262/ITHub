// Gestión de cobranza asistida: extractos bancarios y propuestas de cobro.

export type Disposicion = 'pago_verificado' | 'sigue_impago' | 'con_error';
export type EstadoPropuesta = 'pendiente' | 'confirmada' | 'descartada' | 'reemplazada';
export type OrigenPropuesta = 'claude' | 'manual';
export type TipoMovimiento = 'credito' | 'debito' | 'desconocido';

/** Renglón de un extracto. La posición va como fracción 0..1 del ancho / alto de la página. */
export interface LineaExtracto {
  id: number;
  extracto_id: number;
  banco: string | null;
  cuenta: string | null;
  pagina: number;
  orden: number;
  texto: string;
  fecha: string | null;
  importe: number | null;
  tipo: TipoMovimiento | null;
  x0: number;
  y0: number;
  x1: number;
  y1: number;
}

export interface MovimientoExtracto extends LineaExtracto {
  imputado: {
    confirmado: number;
    propuesto: number;
    facturas: Array<{ factura_id: number; numero_factura: string | null; importe: number; estado: EstadoPropuesta }>;
  };
  /** Parte del movimiento todavía no imputada a ninguna factura */
  disponible: number;
}

export interface MovimientoPropuesta {
  fecha: string | null;
  importe: number | null;
  texto: string | null;
  banco: string | null;
  /** Renglón del extracto cargado. null = transcripto por Claude desde el chat (o extracto borrado) */
  linea: LineaExtracto | null;
}

export interface Propuesta {
  id: number;
  factura_id: number;
  disposicion: Disposicion;
  estado: EstadoPropuesta;
  origen: OrigenPropuesta;
  criterio: string | null;
  nota_revision: string | null;
  importe_imputado: number | null;
  retenciones: number | null;
  movimiento: MovimientoPropuesta | null;
  creado_por: string | null;
  created_at: string | null;
  revisado_por: string | null;
  revisado_at: string | null;
  aplicado: Record<string, unknown> | null;
}

export interface FacturaCobranza {
  id: number;
  numero_factura: string;
  tipo: string;
  cliente: { id: number; razon_social: string; cuit: string } | null;
  moneda: 'ARS' | 'USD';
  importe_con_iva: number;
  tdc: number | null;
  importe_total_pesos: number;
  total_cobrado: number;
  retenciones: number;
  saldo: number;
  fecha_factura: string | null;
  fecha_envio: string | null;
  vencimiento: string | null;
  /** Positivo = días de atraso; negativo = días que faltan para el vencimiento */
  dias_vencida: number | null;
  mes_cubierto: string | null;
  detalle_factura: string | null;
  estado: string;
  check_cobranza: boolean;
  propuestas: Propuesta[];
  ultima_revision?: { disposicion: Disposicion; fecha: string | null; por: string | null; nota: string | null } | null;
}

export interface FacturaCobranzaDetalle extends FacturaCobranza {
  contacto_cobranza: { mail: string | null; contacto: string | null; telefono: string | null };
  observaciones: string | null;
  banco: string | null;
  fecha_pago: string | null;
}

export interface Extracto {
  id: number;
  banco: string;
  cuenta: string | null;
  periodo_desde: string | null;
  periodo_hasta: string | null;
  nombre_archivo: string;
  tamanio_bytes: number;
  paginas: number;
  almacen: 'drive' | 'local';
  observaciones: string | null;
  created_at: string;
  movimientos?: number;
  creditos?: number;
  subido_por?: { id: number; nombre: string; apellido: string } | null;
}

/** Renglón leído del PDF en el navegador, listo para mandar al subir el extracto. */
export interface RenglonPdf {
  pagina: number;
  texto: string;
  x0: number;
  y0: number;
  x1: number;
  y1: number;
}

/** Lo que el servidor reconoce de un PDF antes de cargarlo. Lo no reconocido viene en null. */
export interface AnalisisExtracto {
  banco: string | null;
  cuenta: string | null;
  periodo_desde: string | null;
  periodo_hasta: string | null;
  /** true = el extracto dice su período; false = se dedujo de las fechas de los movimientos */
  periodo_declarado: boolean;
  paginas: number;
  renglones: number;
  movimientos: number;
  creditos: number;
  debitos: number;
  sin_tipo: number;
  duplicado: { id: number; banco: string } | null;
}

/** Cuerpo de confirmar / proponer. */
export interface DatosPropuesta {
  disposicion: Disposicion;
  extracto_linea_id?: number | null;
  movimiento?: { fecha?: string; importe?: number; texto?: string; banco?: string };
  importe_imputado?: number;
  retenciones?: number;
  cierra?: boolean | null;
  nota_revision?: string;
  criterio?: string;
}

export const DISPOSICIONES: Array<{ id: Disposicion; label: string; ayuda: string }> = [
  { id: 'pago_verificado', label: 'Pago verificado', ayuda: 'El pago está en el extracto' },
  { id: 'sigue_impago', label: 'Sigue impaga', ayuda: 'No hay ningún movimiento que la pague' },
  { id: 'con_error', label: 'Con error', ayuda: 'Hay algo que no cierra y hay que revisarlo' },
];

export function labelDisposicion(d: Disposicion): string {
  return DISPOSICIONES.find((x) => x.id === d)?.label ?? d;
}
