'use client';

import { useCallback, useEffect, useState } from 'react';
import { Copy, Unplug } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { api, apiErrorMessage } from '@/lib/api';
import { dateTime } from '@/lib/format';
import type { ApiSuccess } from '@/types/api';

interface Conexion {
  id: number;
  aplicacion: string;
  usuario: string | null;
  usuario_email: string | null;
  propia: boolean;
  creada: string | null;
  ultimo_uso: string | null;
  vence: string;
}

interface Respuesta {
  conexiones: Conexion[];
  url_conector: string;
  puede_conectar: boolean;
}

/**
 * Conector de Claude: la dirección que hay que cargar en claude.ai y las
 * conexiones activas, con la opción de cortarlas.
 */
export function ConexionesClaude() {
  const [data, setData] = useState<Respuesta | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [cortando, setCortando] = useState<number | null>(null);

  const cargar = useCallback(() => {
    setError(null);
    api
      .get<ApiSuccess<Respuesta>>('/oauth/conexiones')
      .then((res) => setData(res.data.data))
      .catch((e) => setError(apiErrorMessage(e, 'No se pudieron cargar las conexiones')));
  }, []);

  useEffect(cargar, [cargar]);

  async function copiar() {
    if (!data) return;
    try {
      await navigator.clipboard.writeText(data.url_conector);
      toast.success('Dirección copiada');
    } catch {
      toast.error('No se pudo copiar. Seleccionala a mano.');
    }
  }

  async function cortar(c: Conexion) {
    if (!window.confirm(`¿Cortar la conexión de ${c.aplicacion}${c.usuario ? ` (${c.usuario})` : ''}? Va a tener que volver a autorizarse.`)) {
      return;
    }
    setCortando(c.id);
    try {
      await api.delete(`/oauth/conexiones/${c.id}`);
      toast.success('Conexión cortada');
      cargar();
    } catch (e) {
      toast.error(apiErrorMessage(e, 'No se pudo cortar la conexión'));
    } finally {
      setCortando(null);
    }
  }

  return (
    <Card className="p-5">
      <h3 className="mb-2 text-sm font-semibold uppercase tracking-wide text-neutral-500">Conexiones de Claude</h3>
      <p className="mb-4 text-xs text-neutral-500">
        Permite consultar ITHub desde un chat de Claude (web y celular): clientes, negocios, facturas, próximas a
        facturar, estadísticas y extractos. Claude puede dejar propuestas de cobranza, pero no marca facturas como
        cobradas ni crea facturas: eso siempre lo confirma una persona en la solapa Cobranza.
      </p>

      {error && <p className="mb-3 text-sm text-rose-700">{error}</p>}

      {data && (
        <>
          <div className="mb-4">
            <p className="mb-1 text-sm font-medium">Dirección del conector</p>
            <div className="flex flex-wrap items-center gap-2">
              <code className="min-w-0 flex-1 break-all rounded-md border border-neutral-200 bg-neutral-50 px-3 py-2 text-xs">
                {data.url_conector}
              </code>
              <Button type="button" variant="secondary" size="sm" onClick={copiar}>
                <Copy className="mr-2 h-4 w-4" />
                Copiar
              </Button>
            </div>
            <p className="mt-2 text-xs text-neutral-500">
              En claude.ai: Configuración, Conectores, Agregar conector personalizado, y pegar esta dirección. Al
              conectar te va a pedir iniciar sesión en ITHub y autorizar. En el celular aparece solo después de
              agregarlo en la web.
            </p>
          </div>

          <p className="mb-2 text-sm font-medium">Conexiones activas</p>
          {data.conexiones.length === 0 ? (
            <p className="text-sm text-neutral-500">No hay ninguna conexión activa.</p>
          ) : (
            <ul className="divide-y divide-neutral-100 rounded-md border border-neutral-200">
              {data.conexiones.map((c) => (
                <li key={c.id} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                  <div className="min-w-0">
                    <p className="truncate font-medium">
                      {c.aplicacion}
                      {c.usuario ? ` · ${c.usuario}` : ''}
                      {c.propia ? ' (vos)' : ''}
                    </p>
                    <p className="truncate text-xs text-neutral-500">
                      Conectada {dateTime(c.creada)} ·{' '}
                      {c.ultimo_uso ? `último uso ${dateTime(c.ultimo_uso)}` : 'todavía sin uso'}
                    </p>
                  </div>
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    loading={cortando === c.id}
                    onClick={() => cortar(c)}
                  >
                    <Unplug className="mr-2 h-4 w-4 text-rose-600" />
                    Cortar
                  </Button>
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </Card>
  );
}
