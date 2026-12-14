'use client';

import type * as PdfJs from 'pdfjs-dist';
import type { RenglonPdf } from '@/types/cobranza';

/**
 * pdf.js para los extractos bancarios de la pantalla de Cobranza.
 *
 * Se carga recién cuando hace falta, desde archivos estáticos del mismo origen
 * (`public/pdfjs`, copiados por `scripts/copy-pdfjs.mjs`), sin pasar por el
 * bundle: por eso el import lleva `webpackIgnore`.
 */
/**
 * Versión de pdfjs-dist instalada. Va en la URL porque el hosting sirve los .js
 * con caché larga: al actualizar el paquete, cambiarla para que el navegador
 * no se quede con el archivo viejo.
 */
const VERSION = '4.10.38';

let cargando: Promise<typeof PdfJs> | null = null;

export function cargarPdfJs(): Promise<typeof PdfJs> {
  if (!cargando) {
    const url = `/pdfjs/pdf.min.js?v=${VERSION}`;
    cargando = (import(/* webpackIgnore: true */ url) as Promise<typeof PdfJs>)
      .then((lib) => {
        lib.GlobalWorkerOptions.workerSrc = `/pdfjs/pdf.worker.min.js?v=${VERSION}`;
        return lib;
      })
      .catch((e) => {
        cargando = null;
        throw e;
      });
  }
  return cargando;
}

/** Opciones comunes al abrir un PDF. `isEvalSupported: false` por seguridad (CVE-2024-4367). */
export function opcionesDocumento(data: Uint8Array) {
  return {
    data,
    isEvalSupported: false,
    standardFontDataUrl: '/pdfjs/standard_fonts/',
  };
}

interface Trozo {
  str: string;
  x: number;
  y: number;
  w: number;
  h: number;
}

/**
 * Lee todos los renglones de texto de un PDF con su posición en la página.
 *
 * Los trozos de texto se agrupan por línea base; entre columnas separadas se
 * dejan dos espacios (el servidor interpreta fecha e importes a partir de este
 * texto). Las posiciones van como fracción 0..1 del ancho / alto de la página,
 * con el origen arriba a la izquierda.
 */
export async function leerRenglones(archivo: File): Promise<{ paginas: number; renglones: RenglonPdf[] }> {
  const pdfjs = await cargarPdfJs();
  const data = new Uint8Array(await archivo.arrayBuffer());
  const tarea = pdfjs.getDocument(opcionesDocumento(data));
  const doc = await tarea.promise;

  try {
    const renglones: RenglonPdf[] = [];

    for (let p = 1; p <= doc.numPages; p++) {
      const page = await doc.getPage(p);
      const vp = page.getViewport({ scale: 1 });
      const contenido = await page.getTextContent();

      const trozos: Trozo[] = [];
      for (const it of contenido.items) {
        if (!('str' in it) || it.str.trim() === '') continue;
        const [a, b, , , e, f] = it.transform as number[];
        trozos.push({
          str: it.str,
          x: e,
          y: vp.height - f,
          w: it.width,
          h: it.height || Math.hypot(a, b),
        });
      }
      trozos.sort((i, j) => i.y - j.y || i.x - j.x);

      // Agrupar por renglón: misma línea base, con tolerancia
      const lineas: Array<{ y: number; items: Trozo[] }> = [];
      for (const t of trozos) {
        const ultima = lineas[lineas.length - 1];
        const tolerancia = Math.max(2, t.h * 0.45);
        if (ultima && Math.abs(ultima.y - t.y) <= tolerancia) {
          ultima.items.push(t);
          ultima.y = (ultima.y * (ultima.items.length - 1) + t.y) / ultima.items.length;
        } else {
          lineas.push({ y: t.y, items: [t] });
        }
      }

      for (const l of lineas) {
        l.items.sort((i, j) => i.x - j.x);
        let texto = '';
        let previo: Trozo | null = null;
        for (const t of l.items) {
          if (previo) {
            const hueco = t.x - (previo.x + previo.w);
            texto += hueco > 1.5 ? (hueco > 12 ? '  ' : ' ') : '';
          }
          texto += t.str;
          previo = t;
        }
        texto = texto.trimEnd();
        if (texto === '') continue;

        const alto = Math.max(...l.items.map((t) => t.h));
        const x0 = Math.min(...l.items.map((t) => t.x));
        const x1 = Math.max(...l.items.map((t) => t.x + t.w));
        const acotar = (n: number) => Math.round(Math.max(0, Math.min(1, n)) * 100000) / 100000;
        renglones.push({
          pagina: p,
          texto: texto.slice(0, 600),
          x0: acotar(x0 / vp.width),
          y0: acotar((l.y - alto) / vp.height),
          x1: acotar(x1 / vp.width),
          y1: acotar((l.y + alto * 0.3) / vp.height),
        });
      }
      page.cleanup();
    }

    return { paginas: doc.numPages, renglones };
  } finally {
    await tarea.destroy();
  }
}
