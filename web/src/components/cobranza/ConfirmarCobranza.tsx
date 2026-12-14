'use client';

import { useMemo, useState } from 'react';
import Link from 'next/link';
import { ExternalLink } from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { ExtractoViewer } from '@/components/cobranza/ExtractoViewer';
import { SelectorMovimiento } from '@/components/cobranza/SelectorMovimiento';
import { useCobranzaAcciones, useFacturaCobranza } from '@/hooks/useCobranza';
import { apiErrorMessage } from '@/lib/api';
import { date, money } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
  DISPOSICIONES,
  labelDisposicion,
  type DatosPropuesta,
  type Disposicion,
  type FacturaCobranza,
  type FacturaCobranzaDetalle,
  type LineaExtracto,
  type Propuesta,
} from '@/types/cobranza';

const TOLERANCIA = 0.01;

export function varianteDisposicion(d: Disposicion): 'success' | 'warning' | 'danger' {
  return d === 'pago_verificado' ? 'success' : d === 'sigue_impago' ? 'warning' : 'danger';
}

function numero(v: string): number | null {
  if (v.trim() === '') return null;
  const n = Number(v.replace(',', '.'));
  return Number.isFinite(n) ? n : null;
}

function redondear(n: number): number {
  return Math.round(n * 100) / 100;
}

/**
 * Modo confirmación de una factura: todo lo necesario para decidir en una sola
 * pantalla. Muestra la factura, lo que propuso Claude con su criterio, el
 * extracto en la posición del pago y los controles para confirmar o corregir.
 */
export function ConfirmarCobranza({
  resumen,
  onResuelto,
}: {
  resumen: FacturaCobranza;
  /** Se llama después de confirmar o descartar. `cerrada` = la factura salió de pendientes */
  onResuelto: (cerrada: boolean) => void;
}) {
  const [recarga, setRecarga] = useState(0);
  const { data: detalle, loading } = useFacturaCobranza(resumen.id, recarga);
  const [elegida, setElegida] = useState<number | null>(null);

  const factura: FacturaCobranza | FacturaCobranzaDetalle = detalle?.id === resumen.id ? detalle : resumen;
  const pendientes = useMemo(() => factura.propuestas.filter((p) => p.estado === 'pendiente'), [factura.propuestas]);
  const historial = useMemo(() => factura.propuestas.filter((p) => p.estado !== 'pendiente'), [factura.propuestas]);
  const propuesta = pendientes.find((p) => p.id === elegida) ?? pendientes[0] ?? null;
  const contacto = detalle?.id === resumen.id ? detalle.contacto_cobranza : null;

  return (
    <div className="space-y-4">
      {/* Factura */}
      <section className="rounded-md border border-neutral-200 p-4">
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div className="min-w-0">
            <h2 className="truncate text-lg font-semibold">{factura.cliente?.razon_social ?? 'Sin cliente'}</h2>
            <p className="text-sm text-neutral-600">
              Factura {factura.tipo} {factura.numero_factura}
              {factura.cliente?.cuit ? ` · CUIT ${factura.cliente.cuit}` : ''}
              {factura.mes_cubierto ? ` · ${factura.mes_cubierto}` : ''}
            </p>
          </div>
          <Link
            href={`/facturas/ver?id=${factura.id}`}
            className="inline-flex items-center gap-1 text-sm text-primary hover:underline"
          >
            Ver factura <ExternalLink className="h-3.5 w-3.5" />
          </Link>
        </div>

        <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-sm sm:grid-cols-4">
          <Dato label="Total">
            {money(factura.importe_total_pesos)}
            {factura.moneda === 'USD' && (
              <span className="block text-xs text-neutral-500">
                {money(factura.importe_con_iva, 'USD')}
                {factura.tdc ? ` a ${factura.tdc}` : ''}
              </span>
            )}
          </Dato>
          <Dato label="Ya cobrado">
            {money(factura.total_cobrado)}
            {factura.retenciones > 0 && (
              <span className="block text-xs text-neutral-500">+ {money(factura.retenciones)} de retenciones</span>
            )}
          </Dato>
          <Dato label="Saldo">
            <span className="font-semibold">{money(factura.saldo)}</span>
          </Dato>
          <Dato label="Vencimiento">
            {date(factura.vencimiento)}
            {factura.dias_vencida !== null && (
              <span className={cn('block text-xs', factura.dias_vencida > 0 ? 'text-rose-700' : 'text-neutral-500')}>
                {factura.dias_vencida > 0
                  ? `${factura.dias_vencida} días de atraso`
                  : factura.dias_vencida === 0
                    ? 'vence hoy'
                    : `faltan ${-factura.dias_vencida} días`}
              </span>
            )}
          </Dato>
        </dl>

        {factura.detalle_factura && <p className="mt-3 text-sm text-neutral-600">{factura.detalle_factura}</p>}

        {contacto && (contacto.mail || contacto.contacto || contacto.telefono) && (
          <p className="mt-3 break-words border-t border-neutral-100 pt-3 text-xs text-neutral-600">
            <span className="font-medium text-foreground">Contacto de cobranza: </span>
            {[contacto.contacto, contacto.telefono, contacto.mail].filter(Boolean).join(' · ')}
          </p>
        )}
      </section>

      {/* Qué propuesta se revisa */}
      {pendientes.length > 1 && (
        <div className="flex flex-wrap items-center gap-2" role="tablist" aria-label="Propuestas a revisar">
          <span className="text-sm text-neutral-600">Hay {pendientes.length} propuestas para esta factura:</span>
          {pendientes.map((p, i) => (
            <button
              key={p.id}
              type="button"
              role="tab"
              aria-selected={propuesta?.id === p.id}
              onClick={() => setElegida(p.id)}
              className={cn(
                'rounded-full border px-3 py-1 text-xs font-medium',
                propuesta?.id === p.id
                  ? 'border-primary bg-primary text-white'
                  : 'border-neutral-300 text-neutral-700 hover:bg-neutral-100',
              )}
            >
              {i + 1}. {labelDisposicion(p.disposicion)}
              {p.importe_imputado !== null ? ` ${money(p.importe_imputado)}` : ''}
            </button>
          ))}
        </div>
      )}

      <FormularioRevision
        key={`${factura.id}-${propuesta?.id ?? 'manual'}`}
        factura={factura}
        propuesta={propuesta}
        cargando={loading && detalle === null}
        onHecho={(cerrada) => {
          setElegida(null);
          setRecarga((k) => k + 1);
          onResuelto(cerrada);
        }}
      />

      {historial.length > 0 && (
        <details className="rounded-md border border-neutral-200 p-4 text-sm">
          <summary className="cursor-pointer font-medium">Revisiones anteriores ({historial.length})</summary>
          <ul className="mt-3 space-y-3">
            {historial.map((p) => (
              <li key={p.id} className="border-l-2 border-neutral-200 pl-3">
                <p>
                  <Badge variant={varianteDisposicion(p.disposicion)}>{labelDisposicion(p.disposicion)}</Badge>{' '}
                  <span className="text-xs text-neutral-500">
                    {p.estado === 'confirmada' ? 'confirmada' : p.estado === 'descartada' ? 'descartada' : 'reemplazada'}
                    {p.revisado_por ? ` por ${p.revisado_por}` : ''}
                    {p.revisado_at ? ` el ${p.revisado_at}` : ''}
                  </span>
                </p>
                {p.importe_imputado !== null && p.estado === 'confirmada' && (
                  <p className="text-xs text-neutral-600">
                    Imputado {money(p.importe_imputado)}
                    {p.retenciones ? ` + ${money(p.retenciones)} de retenciones` : ''}
                    {p.movimiento?.fecha ? ` · pago del ${date(p.movimiento.fecha)}` : ''}
                  </p>
                )}
                {p.criterio && <p className="text-xs text-neutral-600">Criterio: {p.criterio}</p>}
                {p.nota_revision && <p className="text-xs text-neutral-600">Revisión: {p.nota_revision}</p>}
              </li>
            ))}
          </ul>
        </details>
      )}
    </div>
  );
}

function Dato({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="text-xs text-neutral-500">{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

interface Mov {
  linea: LineaExtracto | null;
  fecha: string;
  importe: string;
  texto: string;
  banco: string;
}

function movDesdePropuesta(p: Propuesta | null): Mov | null {
  const m = p?.movimiento;
  if (!m) return null;
  return {
    linea: m.linea,
    fecha: m.fecha ?? '',
    importe: m.importe !== null ? String(m.importe) : '',
    texto: m.texto ?? '',
    banco: m.banco ?? '',
  };
}

function FormularioRevision({
  factura,
  propuesta,
  cargando,
  onHecho,
}: {
  factura: FacturaCobranza;
  propuesta: Propuesta | null;
  cargando: boolean;
  onHecho: (cerrada: boolean) => void;
}) {
  const { proponer, confirmar, descartar } = useCobranzaAcciones();

  const [disposicion, setDisposicion] = useState<Disposicion>(propuesta?.disposicion ?? 'pago_verificado');
  const [mov, setMov] = useState<Mov | null>(() => movDesdePropuesta(propuesta));
  const [importe, setImporte] = useState(() =>
    propuesta?.importe_imputado != null
      ? String(propuesta.importe_imputado)
      : propuesta?.movimiento?.importe != null
        ? String(Math.min(propuesta.movimiento.importe, factura.saldo))
        : '',
  );
  const [retenciones, setRetenciones] = useState(() => String(propuesta?.retenciones ?? 0));
  const [cierraManual, setCierraManual] = useState<boolean | null>(null);
  const [nota, setNota] = useState('');
  const [selector, setSelector] = useState(false);
  const [guardando, setGuardando] = useState<'confirmar' | 'descartar' | null>(null);
  const [errores, setErrores] = useState<string | null>(null);

  const esPago = disposicion === 'pago_verificado';
  const cambioDisposicion = propuesta !== null && disposicion !== propuesta.disposicion;
  const imp = numero(importe);
  const ret = numero(retenciones) ?? 0;
  const movImporte = mov ? numero(mov.importe) : null;
  const saldoDespues = redondear(factura.saldo - (imp ?? 0) - ret);
  const cierra = cierraManual ?? saldoDespues <= TOLERANCIA;

  const avisos: string[] = [];
  if (esPago) {
    if (imp !== null && movImporte !== null && imp > movImporte + TOLERANCIA) {
      avisos.push('El importe imputado supera el importe del movimiento.');
    }
    if (saldoDespues < -TOLERANCIA) {
      avisos.push(`Lo imputado más las retenciones supera el saldo de la factura en ${money(-saldoDespues)}.`);
    }
    if (cierra && saldoDespues > TOLERANCIA) {
      avisos.push(`La factura va a quedar cobrada con ${money(saldoDespues)} sin cubrir.`);
    }
  }

  function validar(): string | null {
    if (esPago) {
      if (!mov) return 'Elegí el movimiento del extracto que paga la factura.';
      if (!mov.fecha) return 'Falta la fecha del pago.';
      if (movImporte === null || movImporte <= 0) return 'Falta el importe del movimiento.';
      if (imp === null || imp <= 0) return 'Indicá cuánto de ese pago corresponde a esta factura.';
      if (imp > movImporte + TOLERANCIA) return 'El importe imputado no puede superar el importe del movimiento.';
      if (ret < 0) return 'Las retenciones no pueden ser negativas.';
    }
    if (cambioDisposicion && nota.trim() === '') {
      return 'Cambiaste lo que proponía Claude: dejá escrito el criterio.';
    }
    if (propuesta === null && disposicion === 'con_error' && nota.trim() === '') {
      return 'Contá cuál es el error.';
    }
    return null;
  }

  function datosMovimiento(): Pick<DatosPropuesta, 'extracto_linea_id' | 'movimiento'> {
    if (!mov) return {};
    return {
      extracto_linea_id: mov.linea?.id ?? null,
      movimiento: {
        fecha: mov.fecha,
        importe: movImporte ?? undefined,
        texto: mov.texto,
        banco: mov.banco,
      },
    };
  }

  async function onConfirmar() {
    const error = validar();
    setErrores(error);
    if (error) return;

    setGuardando('confirmar');
    try {
      const pago = esPago
        ? { ...datosMovimiento(), importe_imputado: imp ?? undefined, retenciones: ret, cierra }
        : {};

      let id = propuesta?.id ?? null;
      if (id === null) {
        // Sin propuesta previa: la carga quien revisa y se confirma en el mismo paso
        const creada = await proponer(factura.id, { disposicion, criterio: nota.trim(), ...pago });
        id = creada.id;
      }
      const r = await confirmar(id, { disposicion, nota_revision: nota.trim(), ...pago });

      toast.success(
        !esPago
          ? `Factura ${factura.numero_factura}: ${labelDisposicion(disposicion).toLowerCase()}`
          : r.factura.check_cobranza
            ? `Factura ${factura.numero_factura} cobrada`
            : `Pago imputado. Saldo de la factura: ${money(r.factura.saldo)}`,
      );
      onHecho(r.factura.check_cobranza);
    } catch (e) {
      setErrores(apiErrorMessage(e, 'No se pudo confirmar'));
    } finally {
      setGuardando(null);
    }
  }

  async function onDescartar() {
    if (!propuesta) return;
    if (!window.confirm('¿Descartar esta propuesta? La factura queda como está y sigue pendiente de cobro.')) return;
    setGuardando('descartar');
    try {
      await descartar(propuesta.id, nota.trim());
      toast.success('Propuesta descartada');
      onHecho(false);
    } catch (e) {
      setErrores(apiErrorMessage(e, 'No se pudo descartar'));
    } finally {
      setGuardando(null);
    }
  }

  return (
    <div className="grid gap-4 2xl:grid-cols-2">
      <section className="space-y-4 rounded-md border border-neutral-200 p-4">
        {/* Lo que se propuso */}
        {propuesta ? (
          <div className="rounded-md bg-primary-50 p-3 text-sm">
            <p className="flex flex-wrap items-center gap-2">
              <span className="font-medium">
                {propuesta.origen === 'claude' ? 'Claude propone:' : `${propuesta.creado_por ?? 'Alguien'} propone:`}
              </span>
              <Badge variant={varianteDisposicion(propuesta.disposicion)}>
                {labelDisposicion(propuesta.disposicion)}
              </Badge>
              {propuesta.created_at && <span className="text-xs text-neutral-500">{propuesta.created_at}</span>}
            </p>
            {propuesta.criterio && (
              <p className="mt-2 whitespace-pre-line break-words">
                <span className="font-medium">Criterio: </span>
                {propuesta.criterio}
              </p>
            )}
          </div>
        ) : (
          <p className="rounded-md bg-neutral-50 p-3 text-sm text-neutral-600">
            {cargando
              ? 'Cargando…'
              : 'Esta factura no tiene propuestas para revisar. Podés resolverla a mano acá abajo.'}
          </p>
        )}

        {/* Disposición */}
        <fieldset>
          <legend className="text-sm font-medium">Disposición</legend>
          <div className="mt-2 grid gap-2 sm:grid-cols-3">
            {DISPOSICIONES.map((d) => (
              <label
                key={d.id}
                className={cn(
                  'cursor-pointer rounded-md border p-2 text-sm focus-within:ring-2 focus-within:ring-primary',
                  disposicion === d.id ? 'border-primary bg-primary-50' : 'border-neutral-200 hover:bg-neutral-50',
                )}
              >
                <input
                  type="radio"
                  name="disposicion"
                  className="sr-only"
                  checked={disposicion === d.id}
                  onChange={() => setDisposicion(d.id)}
                />
                <span className="block font-medium">{d.label}</span>
                <span className="block text-xs text-neutral-500">{d.ayuda}</span>
              </label>
            ))}
          </div>
        </fieldset>

        {/* Pago */}
        {esPago && (
          <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h3 className="text-sm font-medium">Movimiento que paga la factura</h3>
              <div className="flex gap-2">
                <Button type="button" variant="secondary" size="sm" onClick={() => setSelector(true)}>
                  {mov ? 'Elegir otro movimiento' : 'Buscar en los extractos'}
                </Button>
                {!mov && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => setMov({ linea: null, fecha: '', importe: '', texto: '', banco: '' })}
                  >
                    Cargar a mano
                  </Button>
                )}
              </div>
            </div>

            {mov && (
              <>
                {mov.linea ? (
                  <p className="break-words rounded-md border border-neutral-200 bg-neutral-50 p-2 text-sm">
                    <span className="block text-xs text-neutral-500">
                      {mov.linea.banco}
                      {mov.linea.cuenta ? ` · ${mov.linea.cuenta}` : ''} · página {mov.linea.pagina}
                    </span>
                    {mov.linea.texto}
                  </p>
                ) : (
                  <div>
                    <Label htmlFor="mov-texto-libre">Renglón del extracto (transcripto)</Label>
                    <Textarea
                      id="mov-texto-libre"
                      rows={2}
                      maxLength={600}
                      value={mov.texto}
                      onChange={(e) => setMov({ ...mov, texto: e.target.value })}
                    />
                    <p className="mt-1 text-xs text-neutral-500">
                      Este extracto no está cargado en ITHub: no hay página para mostrar. Verificalo contra el banco.
                    </p>
                  </div>
                )}
                <div className="grid gap-3 sm:grid-cols-3">
                  <div>
                    <Label htmlFor="mov-fecha">Fecha del pago</Label>
                    <Input
                      id="mov-fecha"
                      type="date"
                      value={mov.fecha}
                      onChange={(e) => setMov({ ...mov, fecha: e.target.value })}
                    />
                  </div>
                  <div>
                    <Label htmlFor="mov-importe">Importe del movimiento</Label>
                    <Input
                      id="mov-importe"
                      type="number"
                      step="0.01"
                      min="0"
                      value={mov.importe}
                      onChange={(e) => setMov({ ...mov, importe: e.target.value })}
                    />
                  </div>
                  <div>
                    <Label htmlFor="mov-banco">Banco</Label>
                    <Input
                      id="mov-banco"
                      maxLength={80}
                      value={mov.banco}
                      onChange={(e) => setMov({ ...mov, banco: e.target.value })}
                    />
                  </div>
                </div>
              </>
            )}

            <div className="grid gap-3 sm:grid-cols-2">
              <div>
                <Label htmlFor="imp-imputado">Imputado a esta factura</Label>
                <Input
                  id="imp-imputado"
                  type="number"
                  step="0.01"
                  min="0"
                  value={importe}
                  onChange={(e) => setImporte(e.target.value)}
                />
                <p className="mt-1 text-xs text-neutral-500">
                  Si el pago cubre varias facturas, acá va solo la parte de esta.
                </p>
              </div>
              <div>
                <Label htmlFor="imp-retenciones">Retenciones</Label>
                <Input
                  id="imp-retenciones"
                  type="number"
                  step="0.01"
                  min="0"
                  value={retenciones}
                  onChange={(e) => setRetenciones(e.target.value)}
                />
                <p className="mt-1 text-xs text-neutral-500">Lo que el cliente retuvo y no entró al banco.</p>
              </div>
            </div>

            <div className="rounded-md border border-neutral-200 p-3 text-sm">
              <p>
                Saldo después de imputar: <span className="font-semibold">{money(Math.max(0, saldoDespues))}</span>
              </p>
              <div className="mt-2 flex flex-wrap gap-x-5 gap-y-1">
                <label className="flex items-center gap-2">
                  <input type="radio" name="cierra" checked={cierra} onChange={() => setCierraManual(true)} />
                  Queda cobrada
                </label>
                <label className="flex items-center gap-2">
                  <input type="radio" name="cierra" checked={!cierra} onChange={() => setCierraManual(false)} />
                  Queda con saldo pendiente
                </label>
              </div>
            </div>
          </div>
        )}

        <div>
          <Label htmlFor="rev-nota">
            {cambioDisposicion
              ? 'Nuevo criterio (obligatorio al cambiar la disposición)'
              : propuesta
                ? 'Nota de la revisión (opcional)'
                : 'Criterio'}
          </Label>
          <Textarea
            id="rev-nota"
            rows={2}
            maxLength={2000}
            value={nota}
            onChange={(e) => setNota(e.target.value)}
            placeholder={
              cambioDisposicion ? 'Por qué no corresponde lo que se propuso' : 'Lo que haya que dejar asentado'
            }
          />
        </div>

        {avisos.map((a) => (
          <p key={a} className="text-sm text-amber-700">
            {a}
          </p>
        ))}
        {errores && (
          <p className="whitespace-pre-line text-sm text-rose-700" role="alert">
            {errores}
          </p>
        )}

        <div className="flex flex-wrap items-center justify-end gap-2 border-t border-neutral-100 pt-3">
          {propuesta && (
            <Button
              type="button"
              variant="ghost"
              onClick={onDescartar}
              loading={guardando === 'descartar'}
              disabled={guardando !== null}
            >
              Descartar propuesta
            </Button>
          )}
          <Button type="button" onClick={onConfirmar} loading={guardando === 'confirmar'} disabled={guardando !== null}>
            {esPago
              ? cierra
                ? 'Confirmar cobro'
                : 'Confirmar pago parcial'
              : disposicion === 'sigue_impago'
                ? 'Confirmar que sigue impaga'
                : 'Confirmar que tiene un error'}
          </Button>
        </div>
      </section>

      {/* Extracto en la posición del pago */}
      <section className="min-w-0">
        {esPago && mov?.linea ? (
          <ExtractoViewer
            extractoId={mov.linea.extracto_id}
            pagina={mov.linea.pagina}
            resaltado={{ x0: mov.linea.x0, y0: mov.linea.y0, x1: mov.linea.x1, y1: mov.linea.y1 }}
          />
        ) : (
          <p className="rounded-md border border-dashed border-neutral-300 p-4 text-sm text-neutral-500">
            {esPago
              ? mov
                ? 'El movimiento no viene de un extracto cargado, así que no hay página para mostrar.'
                : 'Elegí un movimiento para ver el extracto en esa posición.'
              : 'Sin pago asociado: no hay extracto para mostrar.'}
          </p>
        )}
      </section>

      <SelectorMovimiento
        open={selector}
        onClose={() => setSelector(false)}
        sugerirTexto={factura.cliente?.cuit}
        onElegir={(m) => {
          setMov({
            linea: m,
            fecha: m.fecha ?? '',
            importe: m.importe !== null ? String(m.importe) : '',
            texto: m.texto,
            banco: m.banco ?? '',
          });
          const libre = m.disponible > 0 ? m.disponible : (m.importe ?? 0);
          setImporte(String(redondear(Math.min(libre, Math.max(0, factura.saldo - ret)) || libre)));
          setCierraManual(null);
          setSelector(false);
        }}
      />
    </div>
  );
}
