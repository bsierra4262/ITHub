'use client';

import { useEffect, useMemo, useRef, useState } from 'react';
import Link from 'next/link';
import { CheckCircle2, Receipt, X } from 'lucide-react';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { EstadoBadge } from '@/components/facturas/EstadoBadge';
import {
  FacturarCuotaDatos,
  FacturarCuotaDetalle,
  FacturarCuotaVariables,
  useFacturarCuotaForm,
  type FacturaCreada,
} from '@/components/facturas/FacturarCuotaForm';
import { useServicio } from '@/hooks/useServicios';
import { useCliente } from '@/hooks/useClientes';
import { api } from '@/lib/api';
import { money, date } from '@/lib/format';
import { formatoCantidad } from '@/lib/componentes';
import { cn } from '@/lib/utils';
import type { ApiSuccess } from '@/types/api';
import type { Factura } from '@/types/factura';
import type { CuotaProxima, Servicio, ServicioCuota } from '@/types/servicio';

/** Cuántas facturas anteriores del negocio se muestran como referencia. */
const ULTIMAS_FACTURAS = 3;

/** Se factura a mano: facturación manual efectiva o componentes variables que hay que cargar. */
function esManual(c: CuotaProxima): boolean {
  return !c.facturacion.automatica || c.servicio.tiene_variables;
}

function etiquetaCuota(c: { etiqueta: string | null; numero_cuota: number }): string {
  return c.etiqueta ?? `Cuota ${c.numero_cuota}`;
}

interface Aviso {
  facturaId: number | null;
  numero: string;
  cliente: string | null;
  cuota: string;
}

export interface FacturacionAsistidaProps {
  /** Todas las cuotas de "Próximas a facturar": acá se filtran las que van a mano. */
  cuotas: CuotaProxima[];
  loading: boolean;
  error: string | null;
  onRecargar: () => void;
}

/**
 * Facturación asistida: maestro-detalle de las cuotas que se facturan a mano.
 * A la izquierda la lista (primero las de fecha cumplida); a la derecha todo lo
 * necesario para emitir la factura de la cuota elegida sin salir de la pantalla.
 */
export function FacturacionAsistida({ cuotas, loading, error, onRecargar }: FacturacionAsistidaProps) {
  const [seleccion, setSeleccion] = useState<number | null>(null);
  // Recién facturadas: se sacan de la lista sin esperar a que vuelva el listado
  const [facturadas, setFacturadas] = useState<number[]>([]);
  const [aviso, setAviso] = useState<Aviso | null>(null);
  const [ocupado, setOcupado] = useState(false);
  const avisoRef = useRef<HTMLDivElement>(null);
  const detalleRef = useRef<HTMLElement>(null);
  const tituloRef = useRef<HTMLHeadingElement>(null);

  // Cuando llega el listado actualizado ya no hace falta ocultarlas a mano
  useEffect(() => {
    setFacturadas((prev) => (prev.length > 0 ? [] : prev));
  }, [cuotas]);

  // Después de facturar el botón desaparece: el foco pasa al aviso (que tiene el link)
  useEffect(() => {
    if (aviso) avisoRef.current?.focus();
  }, [aviso]);

  const manuales = useMemo(() => {
    const visibles = cuotas.filter((c) => esManual(c) && !facturadas.includes(c.id));
    // Primero las de fecha cumplida; dentro de cada grupo, el orden por fecha del listado
    return [...visibles.filter((c) => c.fecha_cumplida), ...visibles.filter((c) => !c.fecha_cumplida)];
  }, [cuotas, facturadas]);
  const listas = manuales.filter((c) => c.fecha_cumplida);
  const proximas = manuales.filter((c) => !c.fecha_cumplida);
  const actual = manuales.find((c) => c.id === seleccion) ?? null;

  function elegir(c: CuotaProxima) {
    setSeleccion(c.id);
    // Lleva el detalle a la vista (apilado queda debajo de la lista) y le pasa el foco
    requestAnimationFrame(() => {
      const sinAnimacion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      detalleRef.current?.scrollIntoView({ behavior: sinAnimacion ? 'auto' : 'smooth', block: 'start' });
      tituloRef.current?.focus({ preventScroll: true });
    });
  }

  function alFacturar(c: CuotaProxima, creada: FacturaCreada) {
    const i = manuales.findIndex((x) => x.id === c.id);
    // La siguiente de la lista; si era la última, la primera que quede
    const siguiente = manuales[i + 1] ?? manuales.find((x) => x.id !== c.id) ?? null;
    setFacturadas((prev) => [...prev, c.id]);
    setSeleccion(siguiente?.id ?? null);
    setAviso({
      facturaId: creada.id,
      numero: creada.numero,
      cliente: c.cliente?.razon_social ?? null,
      cuota: etiquetaCuota(c),
    });
    onRecargar();
  }

  if (loading && cuotas.length === 0) {
    return <Card className="p-8 text-center text-neutral-500">Cargando…</Card>;
  }
  if (error && cuotas.length === 0) {
    return <Card className="border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">{error}</Card>;
  }

  return (
    <div>
      {error && (
        <Card className="mb-4 border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">{error}</Card>
      )}

      {aviso && (
        <div
          ref={avisoRef}
          tabIndex={-1}
          role="status"
          className="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-accent-200 bg-accent-50 px-4 py-3 text-sm text-accent-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        >
          <CheckCircle2 className="h-4 w-4 shrink-0" aria-hidden />
          <span>
            Factura <strong>{aviso.numero}</strong> creada
            {aviso.cliente ? ` para ${aviso.cliente}` : ''} ({aviso.cuota}).
          </span>
          {aviso.facturaId !== null && (
            <Link
              href={`/facturas/ver?id=${aviso.facturaId}`}
              className="font-medium text-primary-700 underline hover:text-primary"
            >
              Ver la factura
            </Link>
          )}
          <button
            type="button"
            onClick={() => setAviso(null)}
            aria-label="Cerrar aviso"
            className="ml-auto rounded p-1 text-accent-700 hover:bg-accent-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          >
            <X className="h-4 w-4" />
          </button>
        </div>
      )}

      {manuales.length === 0 ? (
        <Card className="p-8 text-center text-sm text-neutral-600">
          <p className="font-medium text-neutral-900">
            No hay cuotas para facturar a mano dentro de la ventana elegida.
          </p>
          <p className="mx-auto mt-2 max-w-xl text-neutral-500">
            Acá aparecen las cuotas con facturación manual y las de negocios con componentes
            variables. Para pasar una cuota a manual, andá a la vista{' '}
            <Link href="/facturas/proximas" className="text-primary-700 hover:underline">
              Todas
            </Link>{' '}
            y elegí "Manual" en la columna Facturación de esa cuota.
          </p>
        </Card>
      ) : (
        <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-[20rem_minmax(0,1fr)]">
          <section aria-labelledby="asistida-lista-titulo" className="min-w-0 xl:sticky xl:top-20">
            <div className="mb-2 flex items-baseline justify-between gap-2">
              <h2
                id="asistida-lista-titulo"
                className="text-sm font-semibold uppercase tracking-wide text-neutral-500"
              >
                A facturar a mano{' '}
                <span className="font-normal text-neutral-400">({manuales.length})</span>
              </h2>
              {loading && <span className="text-xs text-neutral-500">Actualizando…</span>}
            </div>
            <Card className="max-h-80 overflow-y-auto xl:max-h-[calc(100vh-9rem)]">
              <GrupoCuotas
                titulo="Listas para facturar"
                cuotas={listas}
                seleccion={actual?.id ?? null}
                deshabilitado={ocupado}
                onElegir={elegir}
              />
              <GrupoCuotas
                titulo="Próximas"
                cuotas={proximas}
                seleccion={actual?.id ?? null}
                deshabilitado={ocupado}
                onElegir={elegir}
              />
            </Card>
          </section>

          <section
            ref={detalleRef}
            aria-labelledby="asistida-detalle-titulo"
            className="min-w-0 scroll-mt-20"
          >
            <h2
              id="asistida-detalle-titulo"
              ref={tituloRef}
              tabIndex={-1}
              className="mb-2 rounded text-sm font-semibold uppercase tracking-wide text-neutral-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
            >
              {actual
                ? `${actual.cliente?.razon_social ?? 'Cliente'} — ${etiquetaCuota(actual)}`
                : 'Detalle de la cuota'}
            </h2>
            {actual ? (
              <DetalleCuota
                key={actual.id}
                proxima={actual}
                onFacturada={(creada) => alFacturar(actual, creada)}
                onRecargar={onRecargar}
                onOcupado={setOcupado}
              />
            ) : (
              <Card className="p-8 text-center text-sm text-neutral-500">
                Elegí una cuota de la lista para ver todos sus datos y emitir la factura desde acá.
              </Card>
            )}
          </section>
        </div>
      )}
    </div>
  );
}

// ------------------------------------------------------------
// Maestro: lista de cuotas
// ------------------------------------------------------------

function GrupoCuotas({
  titulo,
  cuotas,
  seleccion,
  deshabilitado,
  onElegir,
}: {
  titulo: string;
  cuotas: CuotaProxima[];
  seleccion: number | null;
  deshabilitado: boolean;
  onElegir: (c: CuotaProxima) => void;
}) {
  if (cuotas.length === 0) return null;
  return (
    <div>
      <h3 className="sticky top-0 z-10 border-b border-neutral-200 bg-neutral-50 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-neutral-500">
        {titulo} <span className="font-normal text-neutral-400">({cuotas.length})</span>
      </h3>
      <ul className="divide-y divide-neutral-100">
        {cuotas.map((c) => {
          const elegida = c.id === seleccion;
          return (
            <li key={c.id}>
              <button
                type="button"
                onClick={() => onElegir(c)}
                disabled={deshabilitado}
                aria-current={elegida ? 'true' : undefined}
                className={cn(
                  'flex w-full flex-col gap-1 border-l-4 px-4 py-3 text-left text-sm transition-colors',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary',
                  'disabled:cursor-not-allowed disabled:opacity-60',
                  elegida ? 'border-primary bg-primary-50' : 'border-transparent hover:bg-neutral-50',
                )}
              >
                <span className="flex items-start justify-between gap-2">
                  <span className="font-medium text-neutral-900">{c.cliente?.razon_social ?? '—'}</span>
                  <Badge variant={c.fecha_cumplida ? 'warning' : 'neutral'} className="shrink-0">
                    {c.fecha_cumplida ? 'Lista' : 'Próxima'}
                  </Badge>
                </span>
                <span className="text-xs text-neutral-600">{c.servicio.nombre}</span>
                <span className="text-xs text-neutral-500">
                  {etiquetaCuota(c)}
                  {c.es_proporcional && ' (proporcional)'}
                </span>
                <span className="flex items-baseline justify-between gap-2">
                  <span className="text-xs text-neutral-500">Fecha prevista {date(c.fecha_prevista)}</span>
                  <span className="text-right tabular-nums text-neutral-900">
                    {money(c.importe, c.servicio.moneda)}
                    {c.servicio.tiene_variables && (
                      <span className="block text-xs text-amber-700">+ variables del mes</span>
                    )}
                  </span>
                </span>
              </button>
            </li>
          );
        })}
      </ul>
    </div>
  );
}

// ------------------------------------------------------------
// Detalle: todo lo necesario para emitir la factura
// ------------------------------------------------------------

interface DetalleProps {
  proxima: CuotaProxima;
  onFacturada: (creada: FacturaCreada) => void;
  onRecargar: () => void;
  onOcupado: (ocupado: boolean) => void;
}

/** Trae el servicio completo (cuotas, ajustes y componentes): lo necesita el formulario. */
function DetalleCuota({ proxima, onFacturada, onRecargar, onOcupado }: DetalleProps) {
  const { data: servicio, loading, error } = useServicio(proxima.servicio_id);

  if (loading) return <Card className="p-8 text-center text-neutral-500">Cargando…</Card>;
  if (error) {
    return <Card className="border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">{error}</Card>;
  }
  if (!servicio) return null;

  const cuota = servicio.cuotas?.find((q) => q.id === proxima.id);
  if (!cuota || cuota.estado !== 'pendiente') {
    return (
      <Card className="flex flex-wrap items-center justify-between gap-3 border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
        <span>La cuota ya no está pendiente: puede que alguien la haya facturado recién.</span>
        <Button size="sm" variant="secondary" onClick={onRecargar}>
          Actualizar la lista
        </Button>
      </Card>
    );
  }

  return (
    <FormularioAsistido
      servicio={servicio}
      cuota={cuota}
      fechaCumplida={proxima.fecha_cumplida}
      onFacturada={onFacturada}
      onOcupado={onOcupado}
    />
  );
}

function FormularioAsistido({
  servicio,
  cuota,
  fechaCumplida,
  onFacturada,
  onOcupado,
}: {
  servicio: Servicio;
  cuota: ServicioCuota;
  fechaCumplida: boolean;
  onFacturada: (creada: FacturaCreada) => void;
  onOcupado: (ocupado: boolean) => void;
}) {
  const form = useFacturarCuotaForm(servicio, cuota);
  const { data: cliente, loading: cargandoCliente, error: errorCliente } = useCliente(servicio.cliente_id);
  const idsFacturas = useMemo(() => idsUltimasFacturas(servicio.cuotas), [servicio.cuotas]);
  const ultimas = useFacturasPorId(idsFacturas);

  // Mientras se está creando la factura no se puede cambiar de cuota
  useEffect(() => {
    onOcupado(form.loading);
    return () => onOcupado(false);
  }, [form.loading, onOcupado]);

  const moneda = servicio.moneda;
  const razonSocial = cliente?.razon_social ?? servicio.cliente?.razon_social ?? '—';
  const cuit = cliente?.cuit ?? servicio.cliente?.cuit ?? '—';
  const mails = (cliente?.mail_envio_factura ?? '')
    .split(/[;,]+/)
    .map((m) => m.trim())
    .filter(Boolean);
  const plazo = cliente?.plazo_pago_default ?? null;
  const lineasFijas = form.desglose?.lineas.filter((l) => l.tipo === 'fijo') ?? [];
  const lineasVariables = form.desglose?.lineas.filter((l) => l.tipo !== 'fijo') ?? [];
  const importeIva = Math.round((form.importeConIva - form.importeSinIva) * 100) / 100;

  async function confirmar() {
    const creada = await form.submit();
    if (creada) onFacturada(creada);
  }

  /** Dato del cliente que llega en un pedido aparte (mails y plazo). */
  function datoCliente(valor: React.ReactNode): React.ReactNode {
    if (cargandoCliente) return <span className="text-neutral-400">Cargando…</span>;
    if (errorCliente) return <span className="text-rose-700">No se pudo cargar</span>;
    return valor;
  }

  return (
    <div className="space-y-4">
      <Paso n={1} titulo="Cliente y negocio">
        <dl className="grid grid-cols-1 gap-x-8 gap-y-2 text-sm md:grid-cols-2">
          <Dato label="Razón social">
            <Link href={`/clientes/ver?id=${servicio.cliente_id}`} className="text-primary-700 hover:underline">
              {razonSocial}
            </Link>
          </Dato>
          <Dato label="CUIT">{cuit}</Dato>
          <Dato label="Mails de envío de factura">
            {datoCliente(
              mails.length > 0 ? (
                <span className="block space-y-0.5">
                  {mails.map((m) => (
                    <span key={m} className="block break-all">
                      {m}
                    </span>
                  ))}
                </span>
              ) : (
                <span className="text-amber-700">Sin mail cargado</span>
              ),
            )}
          </Dato>
          <Dato label="Plazo de pago">
            {datoCliente(
              plazo !== null ? `${plazo} días` : <span className="text-neutral-500">Sin plazo cargado</span>,
            )}
          </Dato>
          <Dato label="Negocio">
            <Link href={`/servicios/ver?id=${servicio.id}`} className="text-primary-700 hover:underline">
              {servicio.nombre}
            </Link>
          </Dato>
          <Dato label="Tipo de negocio">{servicio.tipo === 'proyecto' ? 'Proyecto' : 'Mantenimiento'}</Dato>
          <Dato label="Moneda">{moneda}</Dato>
          <Dato label="IVA del negocio">{form.ivaPct}%</Dato>
        </dl>
      </Paso>

      <Paso n={2} titulo="Cuota">
        <dl className="grid grid-cols-1 gap-x-8 gap-y-2 text-sm md:grid-cols-2">
          <Dato label="Cuota">
            {cuota.etiqueta ?? `Cuota Nº ${cuota.numero_cuota}`}
            {cuota.es_proporcional &&
              ` (proporcional${cuota.dias_cubiertos !== null ? `, ${cuota.dias_cubiertos} días` : ''})`}
          </Dato>
          <Dato label="Número">
            {cuota.total_cuotas !== null
              ? `${cuota.numero_cuota} de ${cuota.total_cuotas}`
              : cuota.numero_cuota}
          </Dato>
          <Dato label="Fecha prevista">
            <span className="inline-flex flex-wrap items-center justify-end gap-2">
              {date(cuota.fecha_prevista)}
              <Badge variant={fechaCumplida ? 'warning' : 'neutral'}>
                {fechaCumplida ? 'Lista para facturar' : 'Próxima'}
              </Badge>
            </span>
          </Dato>
          <Dato label="Importe base (sin IVA)">
            <span className="tabular-nums">{money(cuota.importe, moneda)}</span>
          </Dato>
        </dl>
      </Paso>

      <Paso n={3} titulo="Componentes">
        {form.componentes.length === 0 ? (
          <p className="text-sm text-neutral-500">
            Este negocio no tiene desglose en componentes: se factura el importe base de la cuota.
          </p>
        ) : (
          <div className="space-y-3">
            {lineasFijas.length > 0 && (
              <div>
                <h4 className="mb-1 text-xs font-medium uppercase tracking-wide text-neutral-500">
                  Fijos (no se editan acá)
                </h4>
                <ul className="divide-y divide-neutral-100 rounded-lg bg-neutral-50 px-3 text-sm">
                  {lineasFijas.map((l) => (
                    <li key={l.componenteId} className="flex items-center justify-between gap-4 py-1.5">
                      <span className="text-neutral-700">{l.nombre}</span>
                      <span className="tabular-nums text-neutral-900">{money(l.importe, moneda)}</span>
                    </li>
                  ))}
                </ul>
              </div>
            )}
            {form.variables.length > 0 ? (
              <FacturarCuotaVariables form={form} />
            ) : (
              <p className="text-sm text-neutral-500">No tiene componentes variables para cargar.</p>
            )}
          </div>
        )}
      </Paso>

      <Paso n={4} titulo="Totales">
        <dl className="space-y-1 text-sm" aria-live="polite">
          {lineasVariables.map((l) => (
            <div key={l.componenteId} className="flex items-center justify-between gap-4">
              <dt className="text-neutral-500">
                {l.nombre}
                {l.cantidad !== null && l.precioUnitario !== null && (
                  <span className="ml-1 text-xs text-neutral-400">
                    ({formatoCantidad(l.cantidad)} × {money(l.precioUnitario, moneda)})
                  </span>
                )}
              </dt>
              <dd className="tabular-nums text-neutral-900">{money(l.importe, moneda)}</dd>
            </div>
          ))}
          <div className="flex items-center justify-between gap-4">
            <dt className="text-neutral-500">Subtotal sin IVA</dt>
            <dd className="tabular-nums text-neutral-900">{money(form.importeSinIva, moneda)}</dd>
          </div>
          <div className="flex items-center justify-between gap-4">
            <dt className="text-neutral-500">IVA ({form.ivaPct}%)</dt>
            <dd className="tabular-nums text-neutral-900">{money(importeIva, moneda)}</dd>
          </div>
          <div className="flex items-center justify-between gap-4 border-t border-neutral-200 pt-2 text-base">
            <dt className="font-semibold text-neutral-900">Total con IVA</dt>
            <dd className="font-semibold tabular-nums text-neutral-900">
              {money(form.importeConIva, moneda)}
            </dd>
          </div>
          {form.esUsd && (
            <div className="flex items-center justify-between gap-4">
              <dt className="text-neutral-500">Total en pesos</dt>
              <dd className="tabular-nums text-neutral-900">
                {form.totalPesos !== null ? (
                  money(form.totalPesos, 'ARS')
                ) : (
                  <span className="text-neutral-500">Cargá el TDC en el paso 5</span>
                )}
              </dd>
            </div>
          )}
        </dl>
        <p className="mt-2 text-xs text-neutral-500">
          Es una vista previa: el importe definitivo lo calcula el sistema al crear la factura.
        </p>
      </Paso>

      <Paso n={5} titulo="Datos de la factura">
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
          <FacturarCuotaDatos
            form={form}
            ayudaVencimiento={
              plazo
                ? `Si lo dejás vacío se calcula con el plazo del cliente (${plazo} días desde la fecha de factura).`
                : undefined
            }
          />
          <FacturarCuotaDetalle form={form} />
        </div>
      </Paso>

      <Paso n={6} titulo="Últimas facturas del negocio">
        <UltimasFacturas
          facturas={ultimas.data}
          loading={ultimas.loading}
          fallo={ultimas.fallo}
          hayFacturadas={idsFacturas.length > 0}
        />
      </Paso>

      <Paso n={7} titulo="Confirmar">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <p className="text-sm text-neutral-700">
            Se va a crear la factura{' '}
            <strong>
              {form.tipo.replace(/_/g, ' ')} {form.numero.trim() || '(falta el número)'}
            </strong>{' '}
            para <strong>{razonSocial}</strong> por{' '}
            <strong className="tabular-nums">{money(form.importeConIva, moneda)}</strong> con IVA.
          </p>
          <Button onClick={confirmar} loading={form.loading}>
            <Receipt className="h-4 w-4" />
            Confirmar y crear factura
          </Button>
        </div>
      </Paso>
    </div>
  );
}

function Paso({ n, titulo, children }: { n: number; titulo: string; children: React.ReactNode }) {
  return (
    <Card className="p-5">
      <h3 className="mb-3 flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-neutral-500">
        <span
          className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-primary-100 text-xs text-primary-700"
          aria-hidden
        >
          {n}
        </span>
        <span>
          <span className="sr-only">Paso {n}: </span>
          {titulo}
        </span>
      </h3>
      {children}
    </Card>
  );
}

function Dato({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="shrink-0 text-neutral-500">{label}</dt>
      <dd className="min-w-0 text-right text-neutral-900">{children}</dd>
    </div>
  );
}

// ------------------------------------------------------------
// Referencia: últimas facturas del mismo negocio
// ------------------------------------------------------------

/** Ids de las facturas de las últimas cuotas facturadas del servicio (la más reciente primero). */
function idsUltimasFacturas(cuotas: ServicioCuota[] | undefined): number[] {
  return (cuotas ?? [])
    .filter((q) => q.estado === 'facturada' && q.factura_id !== null)
    .sort(
      (a, b) =>
        String(b.fecha_prevista).localeCompare(String(a.fecha_prevista)) || b.numero_cuota - a.numero_cuota,
    )
    .slice(0, ULTIMAS_FACTURAS)
    .flatMap((q) => (q.factura_id !== null ? [q.factura_id] : []));
}

/**
 * Trae facturas por id (GET /facturas/{id}). El listado de facturas no filtra por
 * servicio, así que se parte de las cuotas facturadas que devuelve GET /servicios/{id}.
 * Las que no se pueden leer (por ejemplo, eliminadas) se saltean.
 */
function useFacturasPorId(ids: number[]) {
  const clave = ids.join(',');
  const [data, setData] = useState<Factura[]>([]);
  const [loading, setLoading] = useState(clave !== '');
  const [fallo, setFallo] = useState(false);

  useEffect(() => {
    if (clave === '') {
      setData([]);
      setLoading(false);
      setFallo(false);
      return;
    }
    let canceled = false;
    setLoading(true);
    setFallo(false);

    Promise.allSettled(clave.split(',').map((id) => api.get<ApiSuccess<Factura>>(`/facturas/${id}`)))
      .then((res) => {
        if (canceled) return;
        const ok = res.flatMap((r) => (r.status === 'fulfilled' ? [r.value.data.data] : []));
        setData(ok);
        setFallo(ok.length === 0);
      })
      .finally(() => !canceled && setLoading(false));

    return () => {
      canceled = true;
    };
  }, [clave]);

  return { data, loading, fallo };
}

function UltimasFacturas({
  facturas,
  loading,
  fallo,
  hayFacturadas,
}: {
  facturas: Factura[];
  loading: boolean;
  fallo: boolean;
  hayFacturadas: boolean;
}) {
  if (!hayFacturadas) {
    return <p className="text-sm text-neutral-500">Todavía no hay facturas emitidas de este negocio.</p>;
  }
  if (loading) return <p className="text-sm text-neutral-500">Cargando…</p>;
  if (fallo) {
    return <p className="text-sm text-rose-700">No se pudieron cargar las facturas anteriores.</p>;
  }
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead>
          <tr className="border-b border-neutral-200 text-left text-xs uppercase tracking-wide text-neutral-500">
            <th className="py-2 pr-4 font-medium">Número</th>
            <th className="py-2 pr-4 font-medium">Fecha</th>
            <th className="py-2 pr-4 text-right font-medium">Importe con IVA</th>
            <th className="py-2 font-medium">Estado</th>
          </tr>
        </thead>
        <tbody>
          {facturas.map((f) => (
            <tr key={f.id} className="border-b border-neutral-100 last:border-0">
              <td className="py-2 pr-4">
                <Link href={`/facturas/ver?id=${f.id}`} className="text-primary-700 hover:underline">
                  {f.numero_factura}
                </Link>
              </td>
              <td className="whitespace-nowrap py-2 pr-4 text-neutral-700">{date(f.fecha_factura)}</td>
              <td className="whitespace-nowrap py-2 pr-4 text-right tabular-nums text-neutral-900">
                {money(f.importe_con_iva, f.moneda)}
              </td>
              <td className="py-2">
                <EstadoBadge estado={f.estado} />
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
