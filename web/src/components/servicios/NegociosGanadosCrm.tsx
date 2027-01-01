'use client';

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { ExternalLink, Trophy } from 'lucide-react';
import { toast } from 'sonner';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { useCrmNegocios } from '@/hooks/useCrmNegocios';
import { apiErrorMessage } from '@/lib/api';
import { money, date } from '@/lib/format';
import type { NegocioCrm } from '@/types/crm';

/**
 * Negocios ganados en el CRM que falta cargar. No ocupa lugar si la conexión
 * está apagada o no hay nada pendiente.
 */
export function NegociosGanadosCrm({ activo }: { activo: boolean }) {
  const router = useRouter();
  const { data, error, reload, prepararCliente } = useCrmNegocios(activo);
  const [enCurso, setEnCurso] = useState<number | null>(null);

  if (!activo) return null;
  if (error) {
    return (
      <Card className="mb-4 flex flex-wrap items-center gap-3 border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
        <span>No se pudieron traer los negocios ganados del CRM: {error}</span>
        <Button variant="ghost" size="sm" onClick={reload} className="ml-auto">
          Reintentar
        </Button>
      </Card>
    );
  }
  if (data.length === 0) return null;

  async function cargar(n: NegocioCrm) {
    setEnCurso(n.id);
    try {
      if (!n.cliente) await prepararCliente(n.id);
      router.push(`/servicios/nuevo?crm=${n.id}`);
    } catch (e) {
      toast.error(apiErrorMessage(e, 'No se pudo preparar el cliente'));
      setEnCurso(null);
    }
  }

  return (
    <Card className="mb-4 p-5">
      <h2 className="flex items-center gap-2 text-sm font-semibold">
        <Trophy className="h-4 w-4 text-primary" />
        Ganados en el CRM, sin cargar
        <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-700">{data.length}</span>
      </h2>
      <p className="mt-1 text-sm text-neutral-500">Completá las cuotas para poder facturarlos.</p>

      <ul className="mt-3 divide-y divide-neutral-100">
        {data.map((n) => {
          const sinCuit = !n.empresa?.cuit;
          const inactivo = n.cliente !== null && !n.cliente.activo;
          return (
            <li key={n.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3">
              <div className="min-w-0 flex-1 basis-64">
                <a
                  href={n.crm_url}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex max-w-full items-center gap-1.5 font-medium hover:underline"
                >
                  <span className="truncate">{n.nombre}</span>
                  <ExternalLink className="h-3.5 w-3.5 shrink-0 text-neutral-400" aria-label="Abrir en el CRM" />
                </a>
                <p className="truncate text-sm text-neutral-500">
                  {n.empresa?.nombre ?? 'Sin empresa'}
                  {n.ganado_en && ` · ganado el ${date(n.ganado_en.slice(0, 10))}`}
                  {n.propietario && ` por ${n.propietario}`}
                </p>
                {sinCuit && (
                  <p className="text-sm text-amber-700">Falta el CUIT de la empresa: cargalo en el CRM.</p>
                )}
                {inactivo && (
                  <p className="text-sm text-amber-700">El cliente está inactivo en Facturación: activalo para cargarlo.</p>
                )}
              </div>
              <span className="font-mono text-sm">
                {n.moneda === 'USD' && 'USD '}
                {money(n.importe, n.moneda)}
              </span>
              <Button size="sm" onClick={() => cargar(n)} disabled={sinCuit || inactivo || enCurso !== null}>
                {enCurso === n.id ? 'Preparando…' : n.cliente ? 'Cargar cuotas' : 'Crear cliente y cargar'}
              </Button>
            </li>
          );
        })}
      </ul>
    </Card>
  );
}
