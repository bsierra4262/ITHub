'use client';

import { useCallback, useEffect, useState } from 'react';
import { api, apiErrorMessage } from '@/lib/api';
import type { ApiSuccess } from '@/types/api';
import type { NegocioCrm } from '@/types/crm';

/** Negocios ganados en el CRM pendientes de cargar. `activo` evita el pedido si el rol no los ve. */
export function useCrmNegocios(activo: boolean) {
  const [data, setData] = useState<NegocioCrm[]>([]);
  const [habilitado, setHabilitado] = useState(false);
  const [loading, setLoading] = useState(activo);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);

  useEffect(() => {
    if (!activo) return;
    let canceled = false;
    setLoading(true);
    setError(null);
    api
      .get<ApiSuccess<NegocioCrm[]> & { meta?: { habilitado?: boolean } }>('/crm/negocios-pendientes')
      .then((res) => {
        if (canceled) return;
        setData(res.data.data);
        setHabilitado(res.data.meta?.habilitado ?? false);
      })
      .catch((e) => !canceled && setError(apiErrorMessage(e, 'No se pudo consultar el CRM')))
      .finally(() => !canceled && setLoading(false));
    return () => {
      canceled = true;
    };
  }, [activo, reloadKey]);

  const reload = useCallback(() => setReloadKey((k) => k + 1), []);

  /** Busca el cliente por CUIT o lo crea con los datos del CRM. */
  const prepararCliente = useCallback(async (negocioId: number): Promise<void> => {
    await api.post(`/crm/negocios/${negocioId}/cliente`);
  }, []);

  return { data, habilitado, loading, error, reload, prepararCliente };
}
