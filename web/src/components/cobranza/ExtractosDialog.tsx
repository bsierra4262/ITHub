'use client';

import { useRef, useState } from 'react';
import { FileUp, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogFooter } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useCobranzaAcciones, useExtractos } from '@/hooks/useCobranza';
import { apiErrorMessage } from '@/lib/api';
import { leerRenglones } from '@/lib/pdfjs';
import { date } from '@/lib/format';
import type { RenglonPdf } from '@/types/cobranza';

const BANCOS = ['Banco Ciudad', 'BBVA Francés', 'Banco Provincia', 'Mercado Pago', 'Santander', 'Galicia', 'Banco Nación'];
const MAX_MB = 25;

interface Leido {
  archivo: File;
  paginas: number;
  renglones: RenglonPdf[];
}

/**
 * Extractos bancarios cargados y carga de uno nuevo.
 *
 * El PDF se lee en el navegador (texto + posición de cada renglón) y se sube
 * junto con el archivo; el servidor interpreta los movimientos. Con el extracto
 * cargado, Claude puede leer los movimientos por el conector y quien revisa ve
 * el renglón resaltado.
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

  const [leido, setLeido] = useState<Leido | null>(null);
  const [leyendo, setLeyendo] = useState(false);
  const [errorArchivo, setErrorArchivo] = useState<string | null>(null);
  const [banco, setBanco] = useState('');
  const [cuenta, setCuenta] = useState('');
  const [desde, setDesde] = useState('');
  const [hasta, setHasta] = useState('');
  const [subiendo, setSubiendo] = useState(false);
  const [borrando, setBorrando] = useState<number | null>(null);

  function limpiar() {
    setLeido(null);
    setErrorArchivo(null);
    setBanco('');
    setCuenta('');
    setDesde('');
    setHasta('');
    if (inputArchivo.current) inputArchivo.current.value = '';
  }

  async function elegir(archivo: File | undefined) {
    setLeido(null);
    setErrorArchivo(null);
    if (!archivo) return;
    if (archivo.type !== 'application/pdf' && !archivo.name.toLowerCase().endsWith('.pdf')) {
      setErrorArchivo('Tiene que ser un archivo PDF.');
      return;
    }
    if (archivo.size > MAX_MB * 1024 * 1024) {
      setErrorArchivo(`El archivo supera los ${MAX_MB} MB.`);
      return;
    }
    setLeyendo(true);
    try {
      const r = await leerRenglones(archivo);
      if (r.renglones.length === 0) {
        setErrorArchivo(
          'No se pudo leer texto del PDF. Si es un extracto escaneado (una imagen), descargalo del home banking en PDF.',
        );
        return;
      }
      setLeido({ archivo, paginas: r.paginas, renglones: r.renglones });
    } catch {
      setErrorArchivo('No se pudo leer el PDF. Verificá que no esté dañado ni protegido con contraseña.');
    } finally {
      setLeyendo(false);
    }
  }

  async function subir() {
    if (!leido) return;
    if (banco.trim() === '') {
      setErrorArchivo('Indicá de qué banco es el extracto.');
      return;
    }
    setSubiendo(true);
    setErrorArchivo(null);
    try {
      const e = await subirExtracto({
        archivo: leido.archivo,
        banco: banco.trim(),
        cuenta: cuenta.trim(),
        periodo_desde: desde,
        periodo_hasta: hasta,
        paginas: leido.paginas,
        renglones: leido.renglones,
      });
      toast.success(`Extracto de ${e.banco} cargado`);
      limpiar();
      reload();
      onCambio();
    } catch (e) {
      setErrorArchivo(apiErrorMessage(e, 'No se pudo cargar el extracto'));
    } finally {
      setSubiendo(false);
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

  return (
    <Dialog open={open} onClose={onClose} title="Extractos bancarios" size="xl">
      <div className="space-y-5">
        <section className="rounded-md border border-neutral-200 p-4">
          <h3 className="text-sm font-semibold">Cargar un extracto</h3>
          <p className="mt-1 text-xs text-neutral-500">
            PDF descargado del home banking (con texto seleccionable). Se guarda en la carpeta Extractos de Google Drive.
          </p>

          <div className="mt-3 grid gap-3 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Label htmlFor="ext-archivo">Archivo PDF</Label>
              <Input
                id="ext-archivo"
                ref={inputArchivo}
                type="file"
                accept="application/pdf,.pdf"
                disabled={leyendo || subiendo}
                onChange={(e) => elegir(e.target.files?.[0])}
              />
              {leyendo && <p className="mt-1 text-xs text-neutral-500">Leyendo el PDF…</p>}
              {leido && (
                <p className="mt-1 text-xs text-neutral-600">
                  {leido.paginas} {leido.paginas === 1 ? 'página' : 'páginas'}, {leido.renglones.length} renglones de texto.
                </p>
              )}
            </div>
            <div>
              <Label htmlFor="ext-banco">Banco</Label>
              <Input
                id="ext-banco"
                list="ext-bancos"
                value={banco}
                maxLength={80}
                onChange={(e) => setBanco(e.target.value)}
                placeholder="Banco Ciudad"
              />
              <datalist id="ext-bancos">
                {BANCOS.map((b) => (
                  <option key={b} value={b} />
                ))}
              </datalist>
            </div>
            <div>
              <Label htmlFor="ext-cuenta">Cuenta (opcional)</Label>
              <Input
                id="ext-cuenta"
                value={cuenta}
                maxLength={80}
                onChange={(e) => setCuenta(e.target.value)}
                placeholder="Cta. Cte. en pesos"
              />
            </div>
            <div>
              <Label htmlFor="ext-desde">Período desde (opcional)</Label>
              <Input id="ext-desde" type="date" value={desde} onChange={(e) => setDesde(e.target.value)} />
            </div>
            <div>
              <Label htmlFor="ext-hasta">Período hasta</Label>
              <Input id="ext-hasta" type="date" value={hasta} onChange={(e) => setHasta(e.target.value)} />
              <p className="mt-1 text-xs text-neutral-500">
                Importante si el extracto muestra las fechas sin año (por ejemplo 04/09).
              </p>
            </div>
          </div>

          {errorArchivo && (
            <p className="mt-3 text-sm text-rose-700" role="alert">
              {errorArchivo}
            </p>
          )}

          <div className="mt-3 flex justify-end">
            <Button type="button" onClick={subir} disabled={!leido || leyendo} loading={subiendo}>
              <FileUp className="mr-2 h-4 w-4" />
              Cargar extracto
            </Button>
          </div>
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
