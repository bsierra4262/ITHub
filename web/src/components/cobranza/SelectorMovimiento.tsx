'use client';

import { useEffect, useState } from 'react';
import { Search } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogFooter } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { buscarMovimientos } from '@/hooks/useCobranza';
import { apiErrorMessage } from '@/lib/api';
import { date, money } from '@/lib/format';
import type { MovimientoExtracto } from '@/types/cobranza';

/**
 * Buscador de movimientos entre los extractos cargados, para elegir otro pago
 * distinto del propuesto (o para armar una propuesta a mano).
 */
export function SelectorMovimiento({
  open,
  onClose,
  onElegir,
  sugerirTexto,
}: {
  open: boolean;
  onClose: () => void;
  onElegir: (m: MovimientoExtracto) => void;
  /** Texto inicial de búsqueda (por ejemplo el CUIT del cliente) */
  sugerirTexto?: string;
}) {
  const [texto, setTexto] = useState('');
  const [soloLibres, setSoloLibres] = useState(true);
  const [incluirDudosos, setIncluirDudosos] = useState(false);
  const [buscado, setBuscado] = useState({ texto: '', soloLibres: true, incluirDudosos: false });
  const [items, setItems] = useState<MovimientoExtracto[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!open) return;
    setTexto('');
    setBuscado((b) => ({ ...b, texto: '' }));
  }, [open]);

  useEffect(() => {
    if (!open) return;
    let cancelado = false;
    setLoading(true);
    setError(null);
    buscarMovimientos({
      texto: buscado.texto,
      sin_imputar: buscado.soloLibres,
      tipo: buscado.incluirDudosos ? 'no_debito' : 'credito',
    })
      .then((r) => {
        if (cancelado) return;
        setItems(r.items);
        setTotal(r.total);
      })
      .catch((e) => !cancelado && setError(apiErrorMessage(e, 'No se pudieron buscar los movimientos')))
      .finally(() => !cancelado && setLoading(false));
    return () => {
      cancelado = true;
    };
  }, [open, buscado]);

  function buscar(e?: React.FormEvent) {
    e?.preventDefault();
    setBuscado({ texto, soloLibres, incluirDudosos });
  }

  return (
    <Dialog open={open} onClose={onClose} title="Elegir un movimiento del extracto" size="xl">
      <form onSubmit={buscar} className="flex flex-wrap items-end gap-3">
        <div className="min-w-[14rem] flex-1">
          <Label htmlFor="mov-texto">Buscar en el texto del movimiento</Label>
          <Input
            id="mov-texto"
            value={texto}
            onChange={(e) => setTexto(e.target.value)}
            placeholder={sugerirTexto ? `Por ejemplo ${sugerirTexto}` : 'CUIT, nombre, referencia…'}
          />
        </div>
        <Button type="submit" variant="secondary" loading={loading}>
          <Search className="mr-2 h-4 w-4" />
          Buscar
        </Button>
        <div className="flex w-full flex-wrap gap-x-5 gap-y-1 text-sm">
          <label className="flex items-center gap-2">
            <input
              type="checkbox"
              checked={soloLibres}
              onChange={(e) => {
                setSoloLibres(e.target.checked);
                setBuscado({ texto, soloLibres: e.target.checked, incluirDudosos });
              }}
            />
            Solo con importe sin imputar
          </label>
          <label className="flex items-center gap-2">
            <input
              type="checkbox"
              checked={incluirDudosos}
              onChange={(e) => {
                setIncluirDudosos(e.target.checked);
                setBuscado({ texto, soloLibres, incluirDudosos: e.target.checked });
              }}
            />
            Incluir movimientos sin tipo reconocido
          </label>
        </div>
      </form>

      <div className="mt-4 max-h-[50vh] overflow-auto rounded-md border border-neutral-200">
        {error ? (
          <p className="p-3 text-sm text-rose-700" role="alert">
            {error}
          </p>
        ) : items.length === 0 ? (
          <p className="p-3 text-sm text-neutral-500">
            {loading ? 'Buscando…' : 'No hay movimientos que coincidan. Revisá que el extracto esté cargado.'}
          </p>
        ) : (
          <ul className="divide-y divide-neutral-100">
            {items.map((m) => (
              <li key={m.id}>
                <button
                  type="button"
                  onClick={() => onElegir(m)}
                  className="flex w-full items-start justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-primary-50 focus:bg-primary-50 focus:outline-none"
                >
                  <span className="min-w-0">
                    <span className="block text-xs text-neutral-500">
                      {date(m.fecha)} · {m.banco}
                      {m.cuenta ? ` · ${m.cuenta}` : ''} · pág. {m.pagina}
                      {m.tipo === 'desconocido' ? ' · tipo no reconocido' : ''}
                    </span>
                    <span className="block break-words">{m.texto}</span>
                    {m.imputado.facturas.length > 0 && (
                      <span className="block text-xs text-amber-700">
                        Ya usado en {m.imputado.facturas.map((f) => f.numero_factura ?? `#${f.factura_id}`).join(', ')}
                      </span>
                    )}
                  </span>
                  <span className="shrink-0 text-right">
                    <span className="block font-medium">{money(m.importe)}</span>
                    {m.disponible < (m.importe ?? 0) && (
                      <span className="block text-xs text-neutral-500">libre {money(m.disponible)}</span>
                    )}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </div>
      {total > items.length && (
        <p className="mt-2 text-xs text-neutral-500">
          Se muestran {items.length} de {total}. Afiná la búsqueda para ver el resto.
        </p>
      )}

      <DialogFooter>
        <Button type="button" variant="ghost" onClick={onClose}>
          Cancelar
        </Button>
      </DialogFooter>
    </Dialog>
  );
}
