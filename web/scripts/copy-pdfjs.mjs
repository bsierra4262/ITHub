// Copia pdf.js (visor de extractos de la pantalla de Cobranza) a public/pdfjs/.
//
// pdf.js se sirve como archivos estáticos del mismo origen en vez de pasar por el
// bundle de Next: así el worker carga sin configuración extra y la CSP
// (script-src 'self') lo permite. Se copian con extensión .js porque no todos
// los hostings sirven .mjs con un tipo MIME de JavaScript.
//
// Corre solo antes de `pnpm dev` y `pnpm build` (ver package.json).
import { cpSync, existsSync, mkdirSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const raiz = join(dirname(fileURLToPath(import.meta.url)), '..');
const origen = join(raiz, 'node_modules', 'pdfjs-dist');
const destino = join(raiz, 'public', 'pdfjs');

if (!existsSync(origen)) {
  console.error('copy-pdfjs: falta node_modules/pdfjs-dist (correr `pnpm install`)');
  process.exit(1);
}

rmSync(destino, { recursive: true, force: true });
mkdirSync(destino, { recursive: true });
cpSync(join(origen, 'build', 'pdf.min.mjs'), join(destino, 'pdf.min.js'));
cpSync(join(origen, 'build', 'pdf.worker.min.mjs'), join(destino, 'pdf.worker.min.js'));
cpSync(join(origen, 'standard_fonts'), join(destino, 'standard_fonts'), { recursive: true });
cpSync(join(origen, 'LICENSE'), join(destino, 'LICENSE'));

console.log('copy-pdfjs: pdf.js copiado a public/pdfjs');
