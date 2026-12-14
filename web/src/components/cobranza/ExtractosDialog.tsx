'use client';

import { useRef, useState } from 'react';
import { FileUp, Trash2, X } from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogFooter } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { analizarExtracto, useCobranzaAcciones, useExtractos } from '@/hooks/useCobranza';
import { apiErrorMessage } from '@/lib/api';
import { leerRenglones } from '@/lib/pdfjs';
import { date } from '@/lib/format';
import type { AnalisisExtracto, RenglonPdf } from '@/types/cobranza';

const BANCOS = [
  'Banco Ciudad',
  'BBVA Francés',
  'Banco Provincia',
  'Mercado Pago',
  'Santander',
  'Galicia',
  'Banco Nación',
  'Banco Macro',
];
const MAX_MB = 25;
const MAX_ARCHIVOS = 12;

type Estado = 'leyendo' | 'listo' | 'error' | 'subiendo' | 'cargado';

interface Fila {
  clave: string;
  archivo: File;
  estado: Estado;
  /** Por qué no se pudo leer o cargar */
  mensaje: string | null;
  paginas: number;
  renglones: RenglonPdf[];
  analisis: AnalisisExtracto | null;
  banco: string;
  cuenta: string;
  desde: string;
  hasta: string;
  incluir: boolean;
}

async function sha256(archivo: File): Promise<string | null> {
  // crypto.subtle solo existe en contextos seguros (https o localhost)
  if (typeof window === 'undefined' || !window.crypto?.subtle) return null;
  const hash = await window.crypto.subtle.digest('SHA-256', await archivo.arrayBuffer());
  return Array.from(new Uint8Array(hash), (b) => b.toString(16).padStart(2, '0')).join('');
}

/**
 * Extractos bancarios cargados y carga de nuevos, de a varios.
 *
 * Cada PDF se lee en el navegador (texto + posición de cada renglón) y el
 * servidor propone banco, cuenta y período. Quien carga revisa lo reconocido,
 * corrige lo que haga falta y sube todos juntos. Con el extracto cargado,
 * Claude puede leer los movimientos por el conector y quien revisa ve el
 * renglón resaltado.
 */
export function ExtractosDialog({
  open,
  onClose,
  puedeBorrar,
  onCambio,
}: {
  open: boolean;
  onClose: () => void;
  puedeBorrar: boolean;
  onCambio: () => void;
}) {
  const { data, loading, error, reload } = useExtractos();
  const { subirExtracto, eliminarExtracto } = useCobranzaAcciones();
  const inputArchivo = useRef<HTMLInputElement>(null);

  const [filas, setFilas] = useState<Fila[]>([]);
  const [leyendo, setLeyendo] = useState(false);
  const [subiendo, setSubiendo] = useState(false);
  const [aviso, setAviso] = useState<string | null>(null);
  const [borrando, setBorrando] = useState<number | null>(null);

  const cambiar = (clave: string, patch: Partial<Fila>) =>
    setFilas((fs) => fs.map((f) => (f.clave === clave ? { ...f, ...patch } : f)));

  async function elegir(lista: FileList | null) {
    setAviso(null);
    if (!lista || lista.length === 0) return;

    const yaElegidos = new Set(filas.map((f) => `${f.archivo.name}:${f.archivo.size}`));
    let archivos = Array.from(lista).filter((a) => !yaElegidos.has(`${a.name}:${a.size}`));
    const lugar = MAX_ARCHIVOS - filas.length;
    if (archivos.length > lugar) {
      setAviso(`Se pueden preparar hasta ${MAX_ARCHIVOS} extractos por tanda. Cargá estos y después seguí con el resto.`);
      archivos = archivos.slice(0, Math.max(0, lugar));
    }
    if (inputArchivo.current) inputArchivo.current.value = '';
    if (archivos.length === 0) return;

    const nuevas: Fila[] = archivos.map((archivo, i) => ({
      clave: `${Date.now()}-${i}`,
      archivo,
      estado: 'leyendo',
      mensaje: null,
      paginas: 0,
      renglones: [],
      analisis: null,
      banco: '',
      cuenta: '',
      desde: '',
      hasta: '',
      incluir: false,
    }));
    setFilas((fs) => [...fs, ...nuevas]);

    setLeyendo(true);
    // De a uno: leer un PDF grande ocupa memoria y procesador
    for (const fila of nuevas) {
      const { archivo, clave } = fila;
      if (archivo.type !== 'application/pdf' && !archivo.name.toLowerCase().endsWith('.pdf')) {
        cambiar(clave, { estado: 'error', mensaje: 'No es un archivo PDF.' });
        continue;
      }
      if (archivo.size > MAX_MB * 1024 * 1024) {
        cambiar(clave, { estado: 'error', mensaje: `Supera los ${MAX_MB} MB.` });
        continue;
      }
      let leido: { paginas: number; renglones: RenglonPdf[] };
      try {
        leido = await leerRenglones(archivo);
      } catch {
        cambiar(clave, {
          estado: 'error',
          mensaje: 'No se pudo leer el PDF. Verificá que no esté dañado ni protegido con contraseña.',
        });
        continue;
      }
      if (leido.renglones.length === 0) {
        cambiar(clave, {
          estado: 'error',
          mensaje: 'No tiene texto para leer. Si es un extracto escaneado, descargalo del home banking en PDF.',
        });
        continue;
      }
      try {
        const a = await analizarExtracto(leido.renglones, archivo.name, await sha256(archivo));
        cambiar(clave, {
          estado: 'listo',
          paginas: leido.paginas,
          renglones: leido.renglones,
          analisis: a,
          banco: a.banco ?? '',
          cuenta: a.cuenta ?? '',
          desde: a.periodo_desde ?? '',
          hasta: a.periodo_hasta ?? '',
          // Lo dudoso queda sin tildar: lo decide quien carga
          incluir: a.duplicado === null && a.movimientos > 0,
        });
      } catch (e) {
        cambiar(clave, { estado: 'error', mensaje: apiErrorMessage(e, 'No se pudo analizar el extracto') });
      }
    }
    setLeyendo(false);
  }

  const paraSubir = filas.filter((f) => f.estado === 'listo' && f.incluir);
  const sinBanco = paraSubir.some((f) => f.banco.trim() === '');

  async function subirTodos() {
    setAviso(null);
    setSubiendo(true);
    let cargados = 0;
    let fallidos = 0;
    for (const f of paraSubir) {
      cambiar(f.clave, { estado: 'subiendo', mensaje: null });
      try {
        await subirExtracto({
          archivo: f.archivo,
          banco: f.banco.trim(),
          cuenta: f.cuenta.trim(),
          periodo_desde: f.desde,
          periodo_hasta: f.hasta,
          paginas: f.paginas,
          renglones: f.renglones,
        });
        cargados++;
        // Ya está guardado: se sueltan los renglones para liberar memoria
        cambiar(f.clave, { estado: 'cargado', renglones: [], incluir: false });
      } catch (e) {
        fallidos++;
        cambiar(f.clave, { estado: 'listo', mensaje: apiErrorMessage(e, 'No se pudo cargar') });
      }
    }
    setSubiendo(false);
    if (cargados > 0) {
      toast.success(cargados === 1 ? 'Extracto cargado' : `${cargados} extractos cargados`);
      reload();
      onCambio();
    }
    if (fallidos > 0) {
      setAviso(
        fallidos === 1
          ? 'Un extracto no se pudo cargar. El motivo está en su fila.'
          : `${fallidos} extractos no se pudieron cargar. El motivo está en cada fila.`,
      );
    }
  }

  async function borrar(id: number, nombre: string) {
    if (!window.confirm(`¿Borrar el extracto "${nombre}"? El archivo se elimina y no se puede recuperar.`)) return;
    setBorrando(id);
    try {
      await eliminarExtracto(id);
      toast.success('Extracto borrado');
      reload();
      onCambio();
    } catch (e) {
      toast.error(apiErrorMessage(e, 'No se pudo borrar'));
    } finally {
      setBorrando(null);
    }
  }

  const ocupado = leyendo || subiendo;

  return (
    <Dialog open={open} onClose={onClose} title="Extractos bancarios" size="xl">
      <div className="space-y-5">
        <section className="rounded-md border border-neutral-200 p-4">
          <h3 className="text-sm font-semibold">Cargar extractos</h3>
          <p className="mt-1 text-xs text-neutral-500">
            Elegí uno o varios PDF descargados del home banking (con texto seleccionable). El banco, la cuenta y el
            período se reconocen solos; revisalos antes de cargar. Se guardan en la carpeta Extractos de Google Drive.
          </p>

          <div className="mt-3">
            <Label htmlFor="ext-archivos">Archivos PDF</Label>
            <Input
              id="ext-archivos"
              ref={inputArchivo}
              type="file"
              multiple
              accept="application/pdf,.pdf"
              disabled={ocupado}
              onChange={(e) => elegir(e.target.files)}
            />
          </div>

          {filas.length > 0 && (
            <ul className="mt-4 space-y-3">
              {filas.map((f) => (
                <FilaExtracto
                  key={f.clave}
                  fila={f}
                  bloqueada={subiendo}
                  onCambio={(patch) => cambiar(f.clave, patch)}
                  onQuitar={() => setFilas((fs) => fs.filter((x) => x.clave !== f.clave))}
                />
              ))}
            </ul>
          )}

          <datalist id="ext-bancos">
            {BANCOS.map((b) => (
              <option key={b} value={b} />
            ))}
          </datalist>

          {aviso && (
            <p className="mt-3 text-sm text-amber-700" role="alert">
              {aviso}
            </p>
          )}
          {sinBanco && (
            <p className="mt-3 text-sm text-rose-700" role="alert">
              Hay extractos tildados sin banco: completalo o destildalos.
            </p>
          )}

          {filas.length > 0 && (
            <div className="mt-3 flex flex-wrap items-center justify-end gap-2">
              <Button
                type="button"
                variant="ghost"
                size="sm"
                disabled={ocupado}
                onClick={() => {
                  setFilas([]);
                  setAviso(null);
                }}
              >
                Limpiar la lista
              </Button>
              <Button
                type="button"
                onClick={subirTodos}
                disabled={paraSubir.length === 0 || sinBanco || leyendo}
                loading={subiendo}
              >
                <FileUp className="mr-2 h-4 w-4" />
                {paraSubir.length === 1 ? 'Cargar 1 extracto' : `Cargar ${paraSubir.length} extractos`}
              </Button>
            </div>
          )}
        </section>

        <section>
          <h3 className="text-sm font-semibold">Cargados</h3>
          {loading ? (
            <p className="mt-2 text-sm text-neutral-500">Cargando…</p>
          ) : error ? (
            <p className="mt-2 text-sm text-rose-700">{error}</p>
          ) : data.length === 0 ? (
            <p className="mt-2 text-sm text-neutral-500">Todavía no hay extractos cargados.</p>
          ) : (
            <ul className="mt-2 divide-y divide-neutral-100 rounded-md border border-neutral-200">
              {data.map((e) => (
                <li key={e.id} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                  <div className="min-w-0">
                    <p className="truncate font-medium">
                      {e.banco}
                      {e.cuenta ? ` · ${e.cuenta}` : ''}
                    </p>
                    <p className="truncate text-xs text-neutral-500">
                      {e.periodo_desde || e.periodo_hasta
                        ? `${date(e.periodo_desde)} al ${date(e.periodo_hasta)} · `
                        : ''}
                      {e.creditos ?? 0} créditos de {e.movimientos ?? 0} movimientos · {e.nombre_archivo}
                    </p>
                  </div>
                  {puedeBorrar && (
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      aria-label={`Borrar extracto ${e.nombre_archivo}`}
                      loading={borrando === e.id}
                      onClick={() => borrar(e.id, e.nombre_archivo)}
                    >
                      <Trash2 className="h-4 w-4 text-rose-600" />
                    </Button>
                  )}
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>

      <DialogFooter>
        <Button type="button" variant="ghost" onClick={onClose}>
          Cerrar
        </Button>
      </DialogFooter>
    </Dialog>
  );
}

/** Un PDF elegido: lo que se reconoció, editable, y si se carga o no. */
function FilaExtracto({
  fila: f,
  bloqueada,
  onCambio,
  onQuitar,
}: {
  fila: Fila;
  bloqueada: boolean;
  onCambio: (patch: Partial<Fila>) => void;
  onQuitar: () => void;
}) {
  const a = f.analisis;
  const id = `ext-${f.clave}`;
  const editable = f.estado === 'listo' && !bloqueada;

  return (
    <li className="rounded-md border border-neutral-200 p-3">
      <div className="flex items-start justify-between gap-2">
        <label className="flex min-w-0 items-start gap-2 text-sm">
          {f.estado === 'listo' && (
            <input
              type="checkbox"
              className="mt-1"
              checked={f.incluir}
              disabled={!editable || a?.duplicado != null}
              onChange={(e) => onCambio({ incluir: e.target.checked })}
              aria-label={`Cargar ${f.archivo.name}`}
            />
          )}
          <span className="min-w-0">
            <span className="block truncate font-medium">{f.archivo.name}</span>
            <span className="block text-xs text-neutral-500">
              {f.estado === 'leyendo' && 'Leyendo y reconociendo…'}
              {f.estado === 'subiendo' && 'Cargando…'}
              {a &&
                f.estado !== 'subiendo' &&
                `${a.paginas} ${a.paginas === 1 ? 'página' : 'páginas'} · ${a.movimientos} movimientos (${a.creditos} créditos)`}
            </span>
          </span>
        </label>
        <div className="flex shrink-0 items-center gap-1">
          {f.estado === 'cargado' && <Badge variant="success">Cargado</Badge>}
          {f.estado === 'error' && <Badge variant="danger">No se puede cargar</Badge>}
          {f.estado !== 'subiendo' && f.estado !== 'leyendo' && !bloqueada && (
            <Button type="button" variant="ghost" size="sm" aria-label={`Quitar ${f.archivo.name}`} onClick={onQuitar}>
              <X className="h-4 w-4" />
            </Button>
          )}
        </div>
      </div>

      {f.mensaje && (
        <p className="mt-2 whitespace-pre-line text-sm text-rose-700" role="alert">
          {f.mensaje}
        </p>
      )}

      {a && f.estado !== 'cargado' && (
        <>
          <div className="mt-2 space-y-1 text-xs text-amber-700">
            {a.duplicado && <p>Este archivo ya está cargado ({a.duplicado.banco}). No se vuelve a cargar.</p>}
            {!a.duplicado && a.movimientos === 0 && (
              <p>
                No se reconocieron movimientos: puede no ser un extracto de cuenta (por ejemplo, un resumen de
                tarjeta). Tildalo solo si igual lo querés guardar.
              </p>
            )}
            {!a.duplicado && a.banco === null && <p>No se reconoció el banco: completalo a mano.</p>}
            {!a.duplicado && a.movimientos > 0 && a.sin_tipo > 0 && (
              <p>
                {a.sin_tipo} {a.sin_tipo === 1 ? 'movimiento quedó' : 'movimientos quedaron'} sin reconocer si es
                crédito o débito.
              </p>
            )}
          </div>

          {!a.duplicado && (
            <div className="mt-3 grid gap-3 sm:grid-cols-2">
              <div>
                <Label htmlFor={`${id}-banco`}>Banco</Label>
                <Input
                  id={`${id}-banco`}
                  list="ext-bancos"
                  value={f.banco}
                  maxLength={80}
                  disabled={!editable}
                  onChange={(e) => onCambio({ banco: e.target.value })}
                />
              </div>
              <div>
                <Label htmlFor={`${id}-cuenta`}>Cuenta (opcional)</Label>
                <Input
                  id={`${id}-cuenta`}
                  value={f.cuenta}
                  maxLength={80}
                  disabled={!editable}
                  onChange={(e) => onCambio({ cuenta: e.target.value })}
                />
              </div>
              <div>
                <Label htmlFor={`${id}-desde`}>Período desde</Label>
                <Input
                  id={`${id}-desde`}
                  type="date"
                  value={f.desde}
                  disabled={!editable}
                  onChange={(e) => onCambio({ desde: e.target.value })}
                />
              </div>
              <div>
                <Label htmlFor={`${id}-hasta`}>Período hasta</Label>
                <Input
                  id={`${id}-hasta`}
                  type="date"
                  value={f.hasta}
                  disabled={!editable}
                  onChange={(e) => onCambio({ hasta: e.target.value })}
                />
              </div>
              {!a.periodo_declarado && a.periodo_desde && (
                <p className="text-xs text-neutral-500 sm:col-span-2">
                  El extracto no dice su período: se tomó del primer y el último movimiento.
                </p>
              )}
            </div>
          )}
        </>
      )}
    </li>
  );
}
