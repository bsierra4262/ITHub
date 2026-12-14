'use client';

import { useEffect, useMemo, useState } from 'react';
import { FileText, RefreshCw } from 'lucide-react';
import { AppShell } from '@/components/layout/AppShell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { FacturasTabs } from '@/components/facturas/FacturasTabs';
import { ConfirmarCobranza, varianteDisposicion } from '@/components/cobranza/ConfirmarCobranza';
import { ExtractosDialog } from '@/components/cobranza/ExtractosDialog';
import { useCobranzaPendientes } from '@/hooks/useCobranza';
import { useAuthStore } from '@/stores/auth';
import { date, money } from '@/lib/format';
import { cn } from '@/lib/utils';
import { labelDisposicion, type Disposicion, type FacturaCobranza } from '@/types/cobranza';

type Filtro = 'por_revisar' | 'todas' | 'sin_propuesta' | Disposicion;

const FILTROS: Array<{ id: Filtro; label: string }> = [
  { id: 'por_revisar', label: 'Por revisar' },
  { id: 'pago_verificado', label: 'Pago verificado' },
  { id: 'sigue_impago', label: 'Sigue impaga' },
  { id: 'con_error', label: 'Con error' },
  { id: 'sin_propuesta', label: 'Sin propuesta' },
  { id: 'todas', label: 'Todas' },
];

function coincide(f: FacturaCobranza, filtro: Filtro): boolean {
  if (filtro === 'todas') return true;
  if (filtro === 'por_revisar') return f.propuestas.length > 0;
  if (filtro === 'sin_propuesta') return f.propuestas.length === 0;
  return f.propuestas.some((p) => p.disposicion === filtro);
}

/**
 * Cobranza: todas las facturas pendientes de cobro en una pantalla. Al elegir
 * una se entra en modo confirmación: la propuesta que dejó Claude (o una
 * persona), su criterio y el extracto en la posición del pago, para confirmar
 * o cambiar la disposición. Nada se cobra sin que alguien lo confirme acá.
 */
export default function CobranzaPage() {
  const user = useAuthStore((s) => s.user);
  const permitido = user?.rol === 'admin' || user?.rol === 'cobranzas';

  return (
    <AppShell title="Facturas">
      <FacturasTabs activa="cobranza" />
      {user && !permitido ? (
        <Card className="p-6 text-sm text-neutral-600">
          La gestión de cobranza está disponible para los roles administrador y cobranzas.
        </Card>
      ) : (
        user && <Cobranza esAdmin={user.rol === 'admin'} />
      )}
    </AppShell>
  );
}

function Cobranza({ esAdmin }: { esAdmin: boolean }) {
  const { data, loading, error, reload } = useCobranzaPendientes();
  const [filtro, setFiltro] = useState<Filtro>('por_revisar');
  const [busqueda, setBusqueda] = useState('');
  const [seleccion, setSeleccion] = useState<number | null>(null);
  const [extractos, setExtractos] = useState(false);
  const [filtroInicial, setFiltroInicial] = useState(false);

  // Si no hay nada por revisar, arrancar mostrando todas
  useEffect(() => {
    if (loading || filtroInicial) return;
    setFiltroInicial(true);
    if (data.length > 0 && !data.some((f) => f.propuestas.length > 0)) setFiltro('todas');
  }, [loading, data, filtroInicial]);

  const conteo = useMemo(() => {
    const c = {} as Record<Filtro, number>;
    for (const f of FILTROS) c[f.id] = data.filter((x) => coincide(x, f.id)).length;
    return c;
  }, [data]);

  const visibles = useMemo(() => {
    const q = busqueda.trim().toLowerCase();
    return data.filter(
      (f) =>
        coincide(f, filtro) &&
        (q === '' ||
          f.numero_factura.toLowerCase().includes(q) ||
          (f.cliente?.razon_social ?? '').toLowerCase().includes(q) ||
          (f.cliente?.cuit ?? '').includes(q)),
    );
  }, [data, filtro, busqueda]);

  const elegida = data.find((f) => f.id === seleccion) ?? null;
  const saldoTotal = useMemo(() => data.reduce((t, f) => t + f.saldo, 0), [data]);

  function resuelta(cerrada: boolean) {
    // Pasar a la siguiente de la lista que todavía tenga algo para revisar
    const i = visibles.findIndex((f) => f.id === seleccion);
    const resto = visibles.filter((f) => f.id !== seleccion);
    const siguiente = resto.slice(i).find((f) => f.propuestas.length > 0) ?? resto.find((f) => f.propuestas.length > 0);
    const actual = visibles[i];
    const quedanPropuestas = actual ? actual.propuestas.length > 1 : false;
    if (cerrada || !quedanPropuestas) setSeleccion(siguiente?.id ?? null);
    reload();
  }

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-neutral-600">
          {loading && data.length === 0
            ? 'Cargando…'
            : `${data.length} facturas sin cobrar por ${money(saldoTotal)}. ${conteo.por_revisar} con propuestas por revisar.`}
        </p>
        <div className="flex gap-2">
          <Button type="button" variant="secondary" size="sm" onClick={() => setExtractos(true)}>
            <FileText className="mr-2 h-4 w-4" />
            Extractos
          </Button>
          <Button type="button" variant="ghost" size="sm" onClick={reload} aria-label="Actualizar">
            <RefreshCw className={cn('h-4 w-4', loading && 'animate-spin')} />
          </Button>
        </div>
      </div>

      {error && (
        <Card className="mb-4 p-4 text-sm text-rose-700" role="alert">
          {error}
        </Card>
      )}

      <div className="grid gap-4 lg:grid-cols-[22rem_minmax(0,1fr)]">
        {/* Lista */}
        <Card className={cn('self-start p-0', elegida && 'hidden lg:block')}>
          <div className="space-y-2 border-b border-neutral-200 p-3">
            <Input
              value={busqueda}
              onChange={(e) => setBusqueda(e.target.value)}
              placeholder="Buscar cliente, CUIT o número"
              aria-label="Buscar factura"
            />
            <div className="flex flex-wrap gap-1">
              {FILTROS.map((f) => (
                <button
                  key={f.id}
                  type="button"
                  onClick={() => setFiltro(f.id)}
                  aria-pressed={filtro === f.id}
                  className={cn(
                    'rounded-full border px-2.5 py-1 text-xs font-medium',
                    filtro === f.id
                      ? 'border-primary bg-primary text-white'
                      : 'border-neutral-300 text-neutral-700 hover:bg-neutral-100',
                  )}
                >
                  {f.label} {conteo[f.id] ?? 0}
                </button>
              ))}
            </div>
          </div>

          {visibles.length === 0 ? (
            <p className="p-4 text-sm text-neutral-500">
              {loading
                ? 'Cargando…'
                : filtro === 'por_revisar'
                  ? 'No hay propuestas por revisar. Cuando Claude analice un extracto, aparecen acá.'
                  : 'No hay facturas que coincidan.'}
            </p>
          ) : (
            <ul className="max-h-[72vh] divide-y divide-neutral-100 overflow-auto">
              {visibles.map((f) => (
                <li key={f.id}>
                  <button
                    type="button"
                    onClick={() => setSeleccion(f.id)}
                    aria-current={seleccion === f.id}
                    className={cn(
                      'block w-full px-3 py-2.5 text-left text-sm hover:bg-neutral-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary',
                      seleccion === f.id && 'bg-primary-50 hover:bg-primary-50',
                    )}
                  >
                    <span className="flex items-start justify-between gap-2">
                      <span className="min-w-0 truncate font-medium">{f.cliente?.razon_social ?? 'Sin cliente'}</span>
                      <span className="shrink-0 font-medium">{money(f.saldo)}</span>
                    </span>
                    <span className="mt-0.5 flex items-center justify-between gap-2 text-xs text-neutral-500">
                      <span className="truncate">
                        {f.numero_factura}
                        {f.mes_cubierto ? ` · ${f.mes_cubierto}` : ''}
                      </span>
                      <span className={cn('shrink-0', (f.dias_vencida ?? 0) > 0 && 'text-rose-700')}>
                        {f.vencimiento
                          ? (f.dias_vencida ?? 0) > 0
                            ? `${f.dias_vencida} días de atraso`
                            : `vence ${date(f.vencimiento)}`
                          : 'sin vencimiento'}
                      </span>
                    </span>
                    <span className="mt-1.5 flex flex-wrap gap-1">
                      {f.propuestas.map((p) => (
                        <Badge key={p.id} variant={varianteDisposicion(p.disposicion)}>
                          {labelDisposicion(p.disposicion)}
                          {p.importe_imputado !== null ? ` ${money(p.importe_imputado)}` : ''}
                        </Badge>
                      ))}
                      {f.propuestas.length === 0 && f.ultima_revision && (
                        <Badge variant="outline">
                          Revisada {date(f.ultima_revision.fecha)}: {labelDisposicion(f.ultima_revision.disposicion).toLowerCase()}
                        </Badge>
                      )}
                      {f.total_cobrado > 0 && <Badge variant="neutral">Pago parcial</Badge>}
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </Card>

        {/* Modo confirmación */}
        <div className="min-w-0">
          {elegida ? (
            <Card className="p-4">
              <div className="mb-3 lg:hidden">
                <Button type="button" variant="ghost" size="sm" onClick={() => setSeleccion(null)}>
                  Volver a la lista
                </Button>
              </div>
              <ConfirmarCobranza key={elegida.id} resumen={elegida} onResuelto={resuelta} />
            </Card>
          ) : (
            <Card className="hidden p-8 text-center text-sm text-neutral-500 lg:block">
              Elegí una factura de la lista para revisar su cobranza.
            </Card>
          )}
        </div>
      </div>

      <ExtractosDialog open={extractos} onClose={() => setExtractos(false)} puedeBorrar={esAdmin} onCambio={reload} />
    </>
  );
}
