'use client';

import { useCallback, useEffect, useState } from 'react';
import { api, apiErrorMessage } from '@/lib/api';
import type { ApiSuccess } from '@/types/api';
import type {
  AnalisisExtracto,
  DatosPropuesta,
  Extracto,
  FacturaCobranza,
  FacturaCobranzaDetalle,
  MovimientoExtracto,
  Propuesta,
  RenglonPdf,
} from '@/types/cobranza';

/** Facturas pendientes de cobro con las propuestas que esperan revisión. */
export function useCobranzaPendientes() {
  const [data, setData] = useState<FacturaCobranza[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);

  useEffect(() => {
    let canceled = false;
    setLoading(true);
    setError(null);
    api
      .get<ApiSuccess<FacturaCobranza[]>>('/cobranza/pendientes')
      .then((res) => !canceled && setData(res.data.data))
      .catch((e) => !canceled && setError(apiErrorMessage(e, 'Error cargando la cobranza pendiente')))
      .finally(() => !canceled && setLoading(false));
    return () => {
      canceled = true;
    };
  }, [reloadKey]);

  const reload = useCallback(() => setReloadKey((k) => k + 1), []);
  return { data, loading, error, reload };
}

/** Detalle de una factura: contacto de cobranza e historial completo de propuestas. */
export function useFacturaCobranza(facturaId: number | null, reloadKey = 0) {
  const [data, setData] = useState<FacturaCobranzaDetalle | null>(null);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (facturaId === null) {
      setData(null);
      return;
    }
    let canceled = false;
    setLoading(true);
    api
      .get<ApiSuccess<FacturaCobranzaDetalle>>(`/cobranza/facturas/${facturaId}`)
      .then((res) => !canceled && setData(res.data.data))
      .catch(() => !canceled && setData(null))
      .finally(() => !canceled && setLoading(false));
    return () => {
      canceled = true;
    };
  }, [facturaId, reloadKey]);

  return { data, loading };
}

export function useExtractos() {
  const [data, setData] = useState<Extracto[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);

  useEffect(() => {
    let canceled = false;
    setLoading(true);
    setError(null);
    api
      .get<ApiSuccess<Extracto[]>>('/cobranza/extractos')
      .then((res) => !canceled && setData(res.data.data))
      .catch((e) => !canceled && setError(apiErrorMessage(e, 'Error cargando los extractos')))
      .finally(() => !canceled && setLoading(false));
    return () => {
      canceled = true;
    };
  }, [reloadKey]);

  const reload = useCallback(() => setReloadKey((k) => k + 1), []);
  return { data, loading, error, reload };
}

export interface FiltrosMovimientos {
  extracto_id?: number | null;
  tipo?: 'credito' | 'no_debito' | 'todos';
  texto?: string;
  importe_min?: number | null;
  importe_max?: number | null;
  sin_imputar?: boolean;
}

export async function buscarMovimientos(filtros: FiltrosMovimientos): Promise<{ items: MovimientoExtracto[]; total: number }> {
  const qs = new URLSearchParams({ per_page: '100' });
  if (filtros.extracto_id) qs.set('extracto_id', String(filtros.extracto_id));
  if (filtros.tipo) qs.set('tipo', filtros.tipo);
  if (filtros.texto?.trim()) qs.set('texto', filtros.texto.trim());
  if (filtros.importe_min != null) qs.set('importe_min', String(filtros.importe_min));
  if (filtros.importe_max != null) qs.set('importe_max', String(filtros.importe_max));
  if (filtros.sin_imputar) qs.set('sin_imputar', '1');
  const res = await api.get<ApiSuccess<MovimientoExtracto[]>>(`/cobranza/movimientos?${qs.toString()}`);
  return { items: res.data.data, total: res.data.meta?.total ?? res.data.data.length };
}

/** Reconoce banco, cuenta y período de un PDF ya leído en el navegador. No guarda nada. */
export async function analizarExtracto(
  renglones: RenglonPdf[],
  nombreArchivo: string,
  sha256: string | null,
): Promise<AnalisisExtracto> {
  const res = await api.post<ApiSuccess<AnalisisExtracto>>(
    '/cobranza/extractos/analizar',
    { lineas: renglones, nombre_archivo: nombreArchivo, sha256 },
    { timeout: 60_000 },
  );
  return res.data.data;
}

export interface DatosSubida {
  archivo: File;
  banco: string;
  cuenta: string;
  periodo_desde: string;
  periodo_hasta: string;
  paginas: number;
  renglones: RenglonPdf[];
}

/** Acciones de cobranza. Todas las que modifican una factura pasan por `confirmar`. */
export function useCobranzaAcciones() {
  const proponer = useCallback(async (facturaId: number, datos: DatosPropuesta): Promise<Propuesta> => {
    const res = await api.post<ApiSuccess<Propuesta>>('/cobranza/propuestas', { factura_id: facturaId, ...datos });
    return res.data.data;
  }, []);

  const confirmar = useCallback(
    async (propuestaId: number, datos: Partial<DatosPropuesta>): Promise<{ propuesta: Propuesta; factura: FacturaCobranza }> => {
      const res = await api.post<ApiSuccess<{ propuesta: Propuesta; factura: FacturaCobranza }>>(
        `/cobranza/propuestas/${propuestaId}/confirmar`,
        datos,
      );
      return res.data.data;
    },
    [],
  );

  const descartar = useCallback(async (propuestaId: number, nota?: string): Promise<void> => {
    await api.post(`/cobranza/propuestas/${propuestaId}/descartar`, { nota_revision: nota ?? '' });
  }, []);

  const subirExtracto = useCallback(async (d: DatosSubida): Promise<Extracto> => {
    const form = new FormData();
    form.append('archivo', d.archivo);
    form.append('banco', d.banco);
    form.append('cuenta', d.cuenta);
    form.append('periodo_desde', d.periodo_desde);
    form.append('periodo_hasta', d.periodo_hasta);
    form.append('paginas', String(d.paginas));
    form.append('lineas', JSON.stringify(d.renglones));
    const res = await api.post<ApiSuccess<Extracto>>('/cobranza/extractos', form, {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: 120_000,
    });
    return res.data.data;
  }, []);

  const eliminarExtracto = useCallback(async (id: number): Promise<void> => {
    await api.delete(`/cobranza/extractos/${id}`);
  }, []);

  return { proponer, confirmar, descartar, subirExtracto, eliminarExtracto };
}
