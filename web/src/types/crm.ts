import type { Moneda } from './factura';

/** Negocio ganado en el CRM que todavía no se cargó en Facturación. */
export interface NegocioCrm {
  id: number;
  nombre: string;
  descripcion: string | null;
  importe: string;
  moneda: Moneda;
  /** Fecha y hora "YYYY-MM-DD HH:MM:SS" */
  ganado_en: string | null;
  propietario: string | null;
  empresa: { id: number; nombre: string; cuit: string | null; direccion: string | null } | null;
  contacto: { nombre: string; email: string | null; telefono: string | null } | null;
  /** Cliente de Facturación con el mismo CUIT; null si todavía no existe */
  cliente: { id: number; razon_social: string; cuit: string; activo: boolean } | null;
  crm_url: string;
}
