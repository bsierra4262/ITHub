'use client';

import { Suspense, useMemo, useState } from 'react';
import { useSearchParams } from 'next/navigation';
import Link from 'next/link';
import { Receipt, RefreshCw, Settings } from 'lucide-react';
import { toast } from 'sonner';
import { AppShell } from '@/components/layout/AppShell';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { FacturasTabs } from '@/components/facturas/FacturasTabs';
import { FacturacionAsistida } from '@/components/facturas/FacturacionAsistida';
import { FacturarCuotaModal } from '@/components/servicios/CuotaActions';
import { PreferenciaSelect } from '@/components/servicios/PreferenciaSelect';
import { useCuotasProximas, useServicioMutations } from '@/hooks/useServicios';
import { useAuthStore } from '@/stores/auth';
import { api, apiErrorMessage } from '@/lib/api';
import { money, date } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { ApiSuccess } from '@/types/api';
import type { CuotaProxima, Servicio, ServicioCuota } from '@/types/servicio';

const VENTANAS = [
  { dias: 15, label: '15 días' },
  { dias: 45, label: '45 días' },
  { dias: 90, label: '90 días' },
  { dias: 180, label: '6 meses' },
];

/** Vistas de la pantalla. La asistida se elige con `?modo=asistida`. */
type Modo = 'todas' | 'asistida';

const MODOS: Array<{ id: Modo; label: string; href: string }> = [
  { id: 'todas', label: 'Todas', href: '/facturas/proximas' },
  { id: 'asistida', label: 'Facturación asistida', href: '/facturas/proximas?modo=asistida' },
];

/**
 * Próximas a facturar: cuotas pendientes de los servicios activos, con la
 * posibilidad de decidir por cada una si se factura sola o a mano y si el
 * cliente recibe recordatorios (override de lo que diga el servicio / la
 * configuración general).
 *
 * Tiene dos vistas: "Todas" (el listado completo) y "Facturación asistida"
 * (maestro-detalle de las que se facturan a mano, solo para quien puede facturar).
 */
export default function ProximasAFacturarPage() {
  return (
    <Suspense
      fallback={
        <AppShell title="Facturas">
          <Card className="p-8 text-center text-neutral-500">Cargando…</Card>
        </AppShell>
      }
    >
      <ProximasAFacturarInner />
    </Suspense>
  );
}

function ProximasAFacturarInner() {
  const params = useSearchParams();
  const user = useAuthStore((s) => s.user);
  const puedeAccionar = user?.rol === 'admin' || user?.rol === 'ventas';
  // La vista asistida es para facturar: quien no puede facturar se queda en "Todas"
  const modo: Modo = puedeAccionar && params?.get('modo') === 'asistida' ? 'asistida' : 'todas';
  const [dias, setDias] = useState(45);
  const { data, globales, loading, error, reload } = useCuotasProximas(dias);
  const { preferenciasCuota } = useServicioMutations();
  const [guardando, setGuardando] = useState<number | null>(null);
  const [facturando, setFacturando] = useState<{ servicio: Servicio; cuota: ServicioCuota } | null>(null);
  const [abriendo, setAbriendo] = useState<number | null>(null);

  const listas = useMemo(() => data.filter((c) => c.fecha_cumplida), [data]);
  const futuras = useMemo(() => data.filter((c) => !c.fecha_cumplida), [data]);
  const esperan = listas.filter((c) => c.lista_para_facturar).length;

  async function cambiar(
    c: CuotaProxima,
    patch: { facturacion_automatica?: boolean | null; recordatorios_clientes?: boolean | null },
  ) {
    setGuardando(c.id);
    try {
      await preferenciasCuota(c.servicio_id, c.id, patch);
      reload();
    } catch (e) {
      toast.error(apiErrorMessage(e, 'No se pudo guardar'));
    } finally {
      setGuardando(null);
    }
  }

  /** El diálogo de facturar necesita el servicio completo (cuotas, ajustes y componentes). */
  async function abrirFacturar(c: CuotaProxima) {
    setAbriendo(c.id);
    try {
      const res = await api.get<ApiSuccess<Servicio>>(`/servicios/${c.servicio_id}`);
      const servicio = res.data.data;
      const cuota = servicio.cuotas?.find((q) => q.id === c.id);
      if (!cuota || cuota.estado !== 'pendiente') {
        toast.error('La cuota ya no está pendiente');
        reload();
        return;
      }
      setFacturando({ servicio, cuota });
    } catch (e) {
      toast.error(apiErrorMessage(e, 'No se pudo abrir la cuota'));
    } finally {
      setAbriendo(null);
    }
  }

  return (
    <AppShell title="Facturas">
      <FacturasTabs activa="proximas" contador={esperan} />

      {puedeAccionar && (
        <nav
          aria-label="Vistas de Próximas a facturar"
          className="mb-4 inline-flex max-w-full flex-wrap gap-1 rounded-lg border border-neutral-200 bg-white p-1"
        >
          {MODOS.map((m) => (
            <Link
              key={m.id}
              href={m.href}
              aria-current={modo === m.id ? 'page' : undefined}
              className={cn(
                'flex items-center gap-2 rounded-md px-3 py-1.5 text-sm font-medium transition-colors',
                'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40',
                modo === m.id
                  ? 'bg-primary text-white'
                  : 'text-neutral-600 hover:bg-neutral-100 hover:text-foreground',
              )}
            >
              {m.label}
              {m.id === 'asistida' && esperan > 0 && (
                <span
                  className="rounded-full bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-700"
                  title="Cuotas listas para facturar a mano"
                >
                  {esperan}
                </span>
              )}
            </Link>
          ))}
        </nav>
      )}

      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-2 text-sm">
          <span className="text-neutral-500">Mostrar hasta dentro de</span>
          <select
            className="input-base w-auto"
            aria-label="Ventana de tiempo"
            value={dias}
            onChange={(e) => setDias(Number(e.target.value))}
          >
            {VENTANAS.map((v) => (
              <option key={v.dias} value={v.dias}>
                {v.label}
              </option>
            ))}
          </select>
        </div>
        <div className="flex items-center gap-2">
          <Button variant="ghost" size="sm" onClick={reload} disabled={loading}>
            <RefreshCw className="h-3.5 w-3.5" />
            Actualizar
          </Button>
          {user?.rol === 'admin' && (
            <Link href="/configuracion">
              <Button variant="ghost" size="sm">
                <Settings className="h-3.5 w-3.5" />
                Configuración general
              </Button>
            </Link>
          )}
        </div>
      </div>

      {modo === 'asistida' && (
        <>
          <p className="mb-4 text-sm text-neutral-600">
            Cuotas que se facturan a mano. Elegí una para ver todos sus datos y emitir la factura sin
            salir de esta pantalla.
          </p>
          <FacturacionAsistida cuotas={data} loading={loading} error={error} onRecargar={reload} />
        </>
      )}

      {modo === 'todas' && globales && (
        <Card className="mb-4 p-4 text-sm text-neutral-600">
          Configuración general: facturación{' '}
          <strong>{globales.facturacion_automatica ? 'automática' : 'manual'}</strong> y recordatorios de
          pago a clientes <strong>{globales.recordatorios_clientes ? 'activados' : 'desactivados'}</strong>. Cada
          servicio puede definir lo suyo y acá podés cambiarlo para una cuota puntual.
        </Card>
      )}

      {modo === 'todas' && loading && <Card className="p-8 text-center text-neutral-500">Cargando…</Card>}
      {modo === 'todas' && error && (
        <Card className="border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">{error}</Card>
      )}

      {modo === 'todas' && !loading && !error && (
        <>
          <Seccion
            titulo="Con fecha cumplida"
            ayuda="Las manuales esperan que las factures. Las automáticas las toma el proceso diario de las 9:00."
            vacio="No hay cuotas con la fecha cumplida."
            cuotas={listas}
            globales={globales}
            puedeAccionar={puedeAccionar}
            guardando={guardando}
            abriendo={abriendo}
            onCambiar={cambiar}
            onFacturar={abrirFacturar}
          />
          <Seccion
            titulo="Próximas"
            ayuda="Se pueden facturar antes de la fecha si hace falta."
            vacio="No hay cuotas dentro de la ventana elegida."
            cuotas={futuras}
            globales={globales}
            puedeAccionar={puedeAccionar}
            guardando={guardando}
            abriendo={abriendo}
            onCambiar={cambiar}
            onFacturar={abrirFacturar}
          />
        </>
      )}

      {facturando && (
        <FacturarCuotaModal
          open
          servicio={facturando.servicio}
          cuota={facturando.cuota}
          onClose={() => setFacturando(null)}
          onDone={() => {
            setFacturando(null);
            reload();
          }}
        />
      )}
    </AppShell>
  );
}

interface SeccionProps {
  titulo: string;
  ayuda: string;
  vacio: string;
  cuotas: CuotaProxima[];
  globales: { facturacion_automatica: boolean; recordatorios_clientes: boolean } | null;
  puedeAccionar: boolean;
  guardando: number | null;
  abriendo: number | null;
  onCambiar: (
    c: CuotaProxima,
    patch: { facturacion_automatica?: boolean | null; recordatorios_clientes?: boolean | null },
  ) => void;
  onFacturar: (c: CuotaProxima) => void;
}

function Seccion({
  titulo,
  ayuda,
  vacio,
  cuotas,
  globales,
  puedeAccionar,
  guardando,
  abriendo,
  onCambiar,
  onFacturar,
}: SeccionProps) {
  return (
    <div className="mb-6">
      <div className="mb-2 flex flex-wrap items-baseline justify-between gap-2">
        <h2 className="text-sm font-semibold uppercase tracking-wide text-neutral-500">
          {titulo} <span className="font-normal text-neutral-400">({cuotas.length})</span>
        </h2>
        <p className="text-xs text-neutral-500">{ayuda}</p>
      </div>
      <Card className="overflow-hidden">
        {cuotas.length === 0 ? (
          <div className="p-6 text-center text-sm text-neutral-500">{vacio}</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-neutral-50 text-left text-xs uppercase tracking-wide text-neutral-500">
                <tr>
                  <th className="px-4 py-3 font-medium">Fecha</th>
                  <th className="px-4 py-3 font-medium">Cliente / servicio</th>
                  <th className="px-4 py-3 text-right font-medium">Importe</th>
                  <th className="px-4 py-3 font-medium">Facturación</th>
                  <th className="px-4 py-3 font-medium">Recordatorios al cliente</th>
                  <th className="px-4 py-3" />
                </tr>
              </thead>
              <tbody className="divide-y divide-neutral-100">
                {cuotas.map((c) => {
                  const ocupado = guardando === c.id;
                  // Lo que hereda la cuota si queda sin override: el servicio y, si no, la general
                  const heredaFact = c.servicio.facturacion_automatica ?? globales?.facturacion_automatica ?? null;
                  const heredaRec = c.servicio.recordatorios_clientes ?? globales?.recordatorios_clientes ?? null;
                  const heredaFactDe = c.servicio.facturacion_automatica !== null ? 'el servicio' : 'config. general';
                  const heredaRecDe = c.servicio.recordatorios_clientes !== null ? 'el servicio' : 'config. general';
                  return (
                    <tr key={c.id} className="align-top hover:bg-neutral-50">
                      <td className="whitespace-nowrap px-4 py-3 text-neutral-700">
                        {date(c.fecha_prevista)}
                        {c.lista_para_facturar && (
                          <div className="mt-1">
                            <span className="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                              Lista para facturar
                            </span>
                          </div>
                        )}
                      </td>
                      <td className="px-4 py-3">
                        <div className="font-medium text-neutral-900">{c.cliente?.razon_social ?? '—'}</div>
                        <Link
                          href={`/servicios/ver?id=${c.servicio_id}`}
                          className="text-xs text-primary-700 hover:underline"
                        >
                          {c.servicio.nombre}
                        </Link>
                        <div className="text-xs text-neutral-500">
                          {c.etiqueta ?? `Cuota ${c.numero_cuota}`}
                          {c.es_proporcional && ' (proporcional)'}
                        </div>
                      </td>
                      <td className="whitespace-nowrap px-4 py-3 text-right tabular-nums">
                        <div>{money(c.importe, c.servicio.moneda)}</div>
                        <div className="text-xs text-neutral-500">
                          con IVA {money(c.importe_con_iva, c.servicio.moneda)}
                        </div>
                        {c.servicio.tiene_variables && (
                          <div className="text-xs text-amber-700">+ variables del mes</div>
                        )}
                      </td>
                      <td className="px-4 py-3">
                        {c.servicio.tiene_variables ? (
                          <span className="text-xs text-neutral-600">
                            Manual: tiene componentes variables que se cargan al facturar
                          </span>
                        ) : (
                          <PreferenciaSelect
                            ariaLabel="Facturación de la cuota"
                            className="input-base h-8 py-1 text-xs"
                            value={c.facturacion_automatica}
                            onChange={(v) => onCambiar(c, { facturacion_automatica: v })}
                            labelSi="Automática"
                            labelNo="Manual"
                            heredado={heredaFact}
                            heredaDe={heredaFactDe}
                            disabled={!puedeAccionar || ocupado}
                          />
                        )}
                      </td>
                      <td className="px-4 py-3">
                        <PreferenciaSelect
                          ariaLabel="Recordatorios al cliente"
                          className="input-base h-8 py-1 text-xs"
                          value={c.recordatorios_clientes}
                          onChange={(v) => onCambiar(c, { recordatorios_clientes: v })}
                          labelSi="Enviar"
                          labelNo="No enviar"
                          heredado={heredaRec}
                          heredaDe={heredaRecDe}
                          disabled={!puedeAccionar || ocupado}
                        />
                      </td>
                      <td className="whitespace-nowrap px-4 py-3 text-right">
                        {puedeAccionar && (
                          <Button
                            size="sm"
                            variant={c.lista_para_facturar ? 'primary' : 'secondary'}
                            onClick={() => onFacturar(c)}
                            loading={abriendo === c.id}
                          >
                            <Receipt className="h-3.5 w-3.5" />
                            Facturar
                          </Button>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  );
}
