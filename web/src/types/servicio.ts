import type { ClienteResumen, Moneda } from './factura';

export type TipoServicio = 'proyecto' | 'mantenimiento';
export type EstadoServicio = 'activo' | 'pausado' | 'completado' | 'cancelado';
export type ModoFacturacion = 'mes_calendario' | 'intervalo_dias';
export type EstadoCuota = 'pendiente' | 'facturada' | 'omitida' | 'cancelada';
export type TipoAjuste = 'programado' | 'espontaneo';
/**
 * fijo: importe mensual (la suma de los fijos es el importe base del servicio).
 * variable_cantidad: cantidad x precio unitario, la cantidad se carga al facturar.
 * variable_importe: importe libre que se carga al facturar.
 */
export type TipoComponente = 'fijo' | 'variable_cantidad' | 'variable_importe';

export interface ServicioComponente {
  id: number;
  servicio_id: number;
  orden: number;
  nombre: string;
  tipo: TipoComponente;
  /** fijo: importe mensual; variable_cantidad: precio unitario */
  importe: string;
  unidad: string | null;
  /** Renglón del detalle de factura (admite placeholders) */
  detalle: string | null;
  activo: boolean;
}

/** Importe anterior y nuevo de un componente dentro de un ajuste */
export interface AjusteComponente {
  componente_id: number | null;
  nombre: string;
  tipo: TipoComponente;
  unidad: string | null;
  detalle: string | null;
  importe_anterior: number;
  importe_nuevo: number;
  eliminar: boolean;
}

export interface Servicio {
  id: number;
  cliente_id: number;
  cliente?: ClienteResumen;
  /** Negocio ganado del CRM del que salió; null = cargado a mano */
  crm_negocio_id?: number | null;
  /** Ficha en el CRM (solo en el detalle) */
  crm_url?: string;
  tipo: TipoServicio;
  nombre: string;
  descripcion: string | null;
  moneda: Moneda;
  importe_base: string;
  /** Alícuota de IVA: 0, 10.5 o 21 */
  iva_porcentaje: string | number;
  /** Template del detalle que se aplica al facturar cada cuota. Soporta placeholders. */
  template_factura: string | null;
  /** Tipo de factura que asigna el cron al generar facturas automaticas */
  tipo_factura_default: string;
  fecha_inicio: string;
  fecha_fin: string | null;
  modo_facturacion: ModoFacturacion | null;
  dia_facturacion: number | null;
  intervalo_dias: number | null;
  frecuencia_ajuste_meses: number | null;
  aviso_dias_previos: number | null;
  /** Override del servicio: null = hereda de la configuración global */
  facturacion_automatica?: boolean | null;
  recordatorios_clientes?: boolean | null;
  estado: EstadoServicio;
  pausado_at: string | null;
  observaciones: string | null;
  created_by: number;
  updated_by: number;
  created_at: string;
  updated_at: string;
  cuotas?: ServicioCuota[];
  ajustes?: ServicioAjuste[];
  /** Desglose del servicio (activos e inactivos). Vacío = un solo importe base. */
  componentes?: ServicioComponente[];
}

export interface ServicioCuota {
  id: number;
  servicio_id: number;
  numero_cuota: number;
  total_cuotas: number | null;
  porcentaje: string | null;
  importe: string;
  fecha_prevista: string;
  factura_id: number | null;
  estado: EstadoCuota;
  etiqueta: string | null;
  es_proporcional: boolean;
  dias_cubiertos: number | null;
  /** Override de la cuota: null = hereda del servicio y, si no, de la global */
  facturacion_automatica?: boolean | null;
  recordatorios_clientes?: boolean | null;
  observaciones: string | null;
  created_at: string;
  updated_at: string;
}

/** Preferencias globales de facturación y avisos (config_app) */
export interface PreferenciasGlobales {
  facturacion_automatica: boolean;
  recordatorios_clientes: boolean;
}

/** De qué nivel sale una preferencia efectiva */
export type OrigenPreferencia = 'cuota' | 'servicio' | 'global' | 'componentes';

/** Cuota pendiente con su modo de facturación y avisos efectivos (GET /cuotas-proximas) */
export interface CuotaProxima {
  id: number;
  servicio_id: number;
  numero_cuota: number;
  total_cuotas: number | null;
  etiqueta: string | null;
  fecha_prevista: string;
  importe: number;
  importe_con_iva: number;
  es_proporcional: boolean;
  servicio: {
    id: number;
    nombre: string;
    moneda: Moneda;
    iva_porcentaje: number;
    tiene_variables: boolean;
    facturacion_automatica: boolean | null;
    recordatorios_clientes: boolean | null;
  };
  cliente: { id: number; razon_social: string } | null;
  facturacion_automatica: boolean | null;
  recordatorios_clientes: boolean | null;
  facturacion: { automatica: boolean; origen: OrigenPreferencia };
  recordatorios: { activos: boolean; origen: OrigenPreferencia };
  /** La fecha ya llegó y está en manual: espera que alguien la facture */
  lista_para_facturar: boolean;
  fecha_cumplida: boolean;
}

export interface ServicioAjuste {
  id: number;
  servicio_id: number;
  tipo: TipoAjuste;
  fecha_aplicacion: string;
  cuota_desde_id: number | null;
  importe_anterior: string;
  importe_nuevo: string;
  porcentaje_variacion: string | null;
  componentes?: AjusteComponente[] | null;
  aplicado: boolean;
  aplicado_at: string | null;
  aplicado_por: number | null;
  observaciones: string | null;
  created_by: number;
  created_at: string;
  updated_at: string;
}
