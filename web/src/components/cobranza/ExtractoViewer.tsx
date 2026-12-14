'use client';

import { useEffect, useRef, useState } from 'react';
import type { PDFDocumentProxy, RenderTask } from 'pdfjs-dist';
import { ChevronLeft, ChevronRight, ZoomIn, ZoomOut } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { api, apiErrorMessage } from '@/lib/api';
import { cargarPdfJs, opcionesDocumento } from '@/lib/pdfjs';

/** Un PDF abierto por extracto: cambiar de factura no vuelve a descargarlo. */
const abiertos = new Map<number, Promise<PDFDocumentProxy>>();

function abrirExtracto(extractoId: number): Promise<PDFDocumentProxy> {
  let doc = abiertos.get(extractoId);
  if (!doc) {
    doc = (async () => {
      const pdfjs = await cargarPdfJs();
      const res = await api.get<ArrayBuffer>(`/cobranza/extractos/${extractoId}/archivo`, {
        responseType: 'arraybuffer',
        timeout: 90_000,
        headers: { Accept: 'application/pdf' },
      });
      return pdfjs.getDocument(opcionesDocumento(new Uint8Array(res.data))).promise;
    })();
    doc.catch(() => abiertos.delete(extractoId));
    abiertos.set(extractoId, doc);
  }
  return doc;
}

export interface Resaltado {
  x0: number;
  y0: number;
  x1: number;
  y1: number;
}

/**
 * Muestra una página del extracto con el renglón del pago resaltado, "en la
 * posición del pago". El PDF se pide a la API (no hay links de Drive en el
 * navegador) y se dibuja con pdf.js.
 */
export function ExtractoViewer({
  extractoId,
  pagina,
  resaltado,
}: {
  extractoId: number;
  pagina: number;
  resaltado?: Resaltado | null;
}) {
  const contenedor = useRef<HTMLDivElement>(null);
  const canvas = useRef<HTMLCanvasElement>(null);
  const marca = useRef<HTMLDivElement>(null);
  const [doc, setDoc] = useState<PDFDocumentProxy | null>(null);
  const [paginaActual, setPaginaActual] = useState(pagina);
  const [zoom, setZoom] = useState(1);
  const [ancho, setAncho] = useState(0);
  const [estado, setEstado] = useState<'cargando' | 'listo' | 'error'>('cargando');
  const [error, setError] = useState<string | null>(null);
  // Cuenta cada página dibujada: dispara el centrado del renglón resaltado
  const [dibujadas, setDibujadas] = useState(0);

  // Abrir el documento
  useEffect(() => {
    let cancelado = false;
    setDoc(null);
    setEstado('cargando');
    setError(null);
    abrirExtracto(extractoId)
      .then((d) => !cancelado && setDoc(d))
      .catch((e) => {
        if (cancelado) return;
        setEstado('error');
        setError(apiErrorMessage(e, 'No se pudo abrir el extracto'));
      });
    return () => {
      cancelado = true;
    };
  }, [extractoId]);

  // Al cambiar de propuesta, volver a la página del pago
  useEffect(() => {
    setPaginaActual(pagina);
  }, [pagina, extractoId, resaltado?.y0]);

  // Seguir el ancho disponible
  useEffect(() => {
    const el = contenedor.current;
    if (!el) return;
    const medir = () => setAncho(el.clientWidth);
    medir();
    const obs = new ResizeObserver(medir);
    obs.observe(el);
    return () => obs.disconnect();
  }, []);

  // Dibujar la página
  useEffect(() => {
    if (!doc || ancho === 0 || !canvas.current) return;
    let cancelado = false;
    let tarea: RenderTask | null = null;
    const numero = Math.min(Math.max(1, paginaActual), doc.numPages);

    (async () => {
      try {
        const page = await doc.getPage(numero);
        if (cancelado || !canvas.current) return;
        const base = page.getViewport({ scale: 1 });
        const escalaCss = (ancho * zoom) / base.width;
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const vp = page.getViewport({ scale: escalaCss * dpr });

        const c = canvas.current;
        c.width = Math.floor(vp.width);
        c.height = Math.floor(vp.height);
        c.style.width = `${Math.floor(base.width * escalaCss)}px`;
        c.style.height = `${Math.floor(base.height * escalaCss)}px`;
        const ctx = c.getContext('2d');
        if (!ctx) return;

        tarea = page.render({ canvasContext: ctx, viewport: vp });
        await tarea.promise;
        if (cancelado) return;
        setEstado('listo');
        setDibujadas((n) => n + 1);
      } catch (e) {
        if (cancelado || (e as { name?: string })?.name === 'RenderingCancelledException') return;
        setEstado('error');
        setError('No se pudo dibujar la página');
      }
    })();

    return () => {
      cancelado = true;
      tarea?.cancel();
    };
  }, [doc, paginaActual, ancho, zoom]);

  // Llevar el renglón resaltado al centro del visor (sin mover el resto de la pantalla)
  useEffect(() => {
    const c = contenedor.current;
    const m = marca.current;
    if (!c || !m || dibujadas === 0) return;
    c.scrollTop = Math.max(0, m.offsetTop - (c.clientHeight - m.offsetHeight) / 2);
    c.scrollLeft = Math.max(0, m.offsetLeft - 16);
  }, [dibujadas]);

  const total = doc?.numPages ?? 0;
  const enPaginaDelPago = paginaActual === pagina;

  return (
    <div className="flex flex-col rounded-md border border-neutral-200 bg-neutral-50">
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-neutral-200 px-2 py-1.5">
        <div className="flex items-center gap-1">
          <Button
            type="button"
            variant="ghost"
            size="sm"
            aria-label="Página anterior"
            disabled={paginaActual <= 1}
            onClick={() => setPaginaActual((p) => p - 1)}
          >
            <ChevronLeft className="h-4 w-4" />
          </Button>
          <span className="text-xs text-neutral-600">
            Página {paginaActual}
            {total > 0 ? ` de ${total}` : ''}
          </span>
          <Button
            type="button"
            variant="ghost"
            size="sm"
            aria-label="Página siguiente"
            disabled={total === 0 || paginaActual >= total}
            onClick={() => setPaginaActual((p) => p + 1)}
          >
            <ChevronRight className="h-4 w-4" />
          </Button>
          {resaltado && !enPaginaDelPago && (
            <Button type="button" variant="secondary" size="sm" onClick={() => setPaginaActual(pagina)}>
              Volver al pago
            </Button>
          )}
        </div>
        <div className="flex items-center gap-1">
          <Button
            type="button"
            variant="ghost"
            size="sm"
            aria-label="Alejar"
            disabled={zoom <= 1}
            onClick={() => setZoom((z) => Math.max(1, z - 0.5))}
          >
            <ZoomOut className="h-4 w-4" />
          </Button>
          <Button
            type="button"
            variant="ghost"
            size="sm"
            aria-label="Acercar"
            disabled={zoom >= 3}
            onClick={() => setZoom((z) => Math.min(3, z + 0.5))}
          >
            <ZoomIn className="h-4 w-4" />
          </Button>
        </div>
      </div>

      <div ref={contenedor} className="relative max-h-[60vh] min-h-[12rem] overflow-auto">
        {estado === 'error' ? (
          <p className="p-4 text-sm text-rose-700" role="alert">
            {error}
          </p>
        ) : (
          <div className="relative inline-block align-top">
            <canvas ref={canvas} className="block bg-white" />
            {resaltado && enPaginaDelPago && estado === 'listo' && (
              <div
                ref={marca}
                aria-hidden
                className="pointer-events-none absolute rounded-sm border-2 border-amber-500 bg-amber-300/35"
                style={{
                  left: `calc(${resaltado.x0 * 100}% - 4px)`,
                  top: `calc(${resaltado.y0 * 100}% - 2px)`,
                  width: `calc(${(resaltado.x1 - resaltado.x0) * 100}% + 8px)`,
                  height: `calc(${(resaltado.y1 - resaltado.y0) * 100}% + 4px)`,
                }}
              />
            )}
            {estado === 'cargando' && (
              <p className="absolute left-0 top-0 p-4 text-sm text-neutral-500">Abriendo el extracto…</p>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
