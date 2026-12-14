<?php

declare(strict_types=1);

namespace ITHub\Api\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Collection;
use ITHub\Api\Exceptions\ConflictException;
use ITHub\Api\Exceptions\NotFoundException;
use ITHub\Api\Exceptions\ValidationException;
use ITHub\Api\Models\Auditoria;
use ITHub\Api\Models\CobranzaPropuesta;
use ITHub\Api\Models\Extracto;
use ITHub\Api\Models\ExtractoLinea;
use ITHub\Api\Models\User;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Extractos bancarios para la gestión de cobranza.
 *
 * El navegador lee el PDF con pdf.js y manda, junto con el archivo, cada renglón
 * de texto con su posición. Acá se valida el archivo, se guarda (Google Drive) y
 * se interpretan los renglones (fecha / importe / crédito o débito).
 *
 * Almacenamiento: Google Drive, carpeta `Extractos/<banco>/<año>/`. Solo fuera de
 * producción, y si Drive no está configurado, se guarda en `storage/extractos`
 * para poder probar en una máquina de desarrollo.
 */
final class ExtractoService
{
    public const MAX_LINEAS = 20000;
    public const MAX_PAGINAS = 300;
    private const LARGO_TEXTO = 600;

    public function __construct(
        private readonly GoogleDriveService $drive,
        private readonly AuditoriaService $audit,
        private readonly string $dirLocal,
        private readonly bool $permitirLocal,
        private readonly int $maxBytes,
    ) {
    }

    /** @return Collection<int, Extracto> */
    public function listar(): Collection
    {
        return Extracto::query()
            ->with('subidoPor:id,nombre,apellido')
            ->withCount([
                'lineas as movimientos' => fn ($q) => $q->where('es_movimiento', true),
                'lineas as creditos' => fn ($q) => $q->where('es_movimiento', true)
                    ->where('tipo', ExtractoLinea::TIPO_CREDITO),
            ])
            ->orderByDesc('periodo_hasta')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Analiza los renglones de un PDF todavía sin cargar: propone banco, cuenta
     * y período, cuenta los movimientos que se reconocen y avisa si el archivo
     * ya está cargado. No guarda nada.
     *
     * @param array<int, mixed> $lineas renglones leídos en el navegador
     * @return array<string, mixed>
     */
    public function analizar(array $lineas, string $nombreArchivo, ?string $sha256): array
    {
        $errores = [];
        $paginas = 1;
        foreach ($lineas as $l) {
            if (is_array($l)) {
                $paginas = max($paginas, (int) ($l['pagina'] ?? 1));
            }
        }
        if ($paginas > self::MAX_PAGINAS) {
            $errores['paginas'] = 'entre 1 y ' . self::MAX_PAGINAS;
        }
        $limpias = $this->normalizarLineas($lineas, min($paginas, self::MAX_PAGINAS), $errores);
        if ($errores !== []) {
            throw new ValidationException('No se pudo analizar el extracto', $errores);
        }

        $detectado = ExtractoDetector::detectar($limpias, self::nombreSeguro($nombreArchivo));
        $referencia = new \DateTimeImmutable($detectado['periodo_hasta'] ?? 'today');
        $interpretadas = ExtractoParser::interpretar($limpias, $referencia);

        $conteo = ['movimientos' => 0, 'creditos' => 0, 'debitos' => 0, 'sin_tipo' => 0];
        $fechas = [];
        foreach ($interpretadas as $l) {
            if (empty($l['es_movimiento'])) {
                continue;
            }
            $conteo['movimientos']++;
            match ($l['tipo']) {
                ExtractoLinea::TIPO_CREDITO => $conteo['creditos']++,
                ExtractoLinea::TIPO_DEBITO => $conteo['debitos']++,
                default => $conteo['sin_tipo']++,
            };
            if ($l['fecha'] !== null) {
                $fechas[] = $l['fecha'];
            }
        }

        $duplicado = null;
        if ($sha256 !== null && preg_match('/^[a-f0-9]{64}$/', $sha256) === 1) {
            $previo = Extracto::query()->where('sha256', $sha256)->first();
            if ($previo !== null) {
                $duplicado = ['id' => $previo->id, 'banco' => $previo->banco];
            }
        }

        return [
            'banco' => $detectado['banco'],
            'cuenta' => $detectado['cuenta'],
            'periodo_desde' => $detectado['periodo_desde'] ?? ($fechas !== [] ? min($fechas) : null),
            'periodo_hasta' => $detectado['periodo_hasta'] ?? ($fechas !== [] ? max($fechas) : null),
            'periodo_declarado' => $detectado['periodo_desde'] !== null,
            'paginas' => $paginas,
            'renglones' => count($limpias),
        ] + $conteo + ['duplicado' => $duplicado];
    }

    public function buscar(int $id): Extracto
    {
        $extracto = Extracto::query()->with('subidoPor:id,nombre,apellido')->find($id);
        if ($extracto === null) {
            throw new NotFoundException('Extracto no encontrado');
        }
        return $extracto;
    }

    /**
     * @param array<string,mixed> $meta    banco, cuenta, periodo_desde, periodo_hasta, paginas, observaciones
     * @param array<int,mixed> $lineas     renglones leídos por el navegador: pagina, texto, x0, y0, x1, y1
     */
    public function subir(
        array $meta,
        string $contenido,
        string $nombreArchivo,
        array $lineas,
        User $user,
        ServerRequestInterface $request,
    ): Extracto {
        $errores = [];

        $banco = trim((string) ($meta['banco'] ?? ''));
        if ($banco === '' || mb_strlen($banco) > 80) {
            $errores['banco'] = 'requerido (hasta 80 caracteres)';
        }
        $cuenta = trim((string) ($meta['cuenta'] ?? ''));
        if (mb_strlen($cuenta) > 80) {
            $errores['cuenta'] = 'hasta 80 caracteres';
        }
        $desde = self::fecha($meta['periodo_desde'] ?? null, 'periodo_desde', $errores);
        $hasta = self::fecha($meta['periodo_hasta'] ?? null, 'periodo_hasta', $errores);
        if ($desde !== null && $hasta !== null && $desde > $hasta) {
            $errores['periodo_hasta'] = 'no puede ser anterior al inicio del período';
        }
        $paginas = (int) ($meta['paginas'] ?? 0);
        if ($paginas < 1 || $paginas > self::MAX_PAGINAS) {
            $errores['paginas'] = 'entre 1 y ' . self::MAX_PAGINAS;
        }

        // --- Archivo: tiene que ser un PDF de verdad ---
        $tamanio = strlen($contenido);
        if ($tamanio === 0) {
            $errores['archivo'] = 'vacío';
        } elseif ($tamanio > $this->maxBytes) {
            $errores['archivo'] = sprintf('supera el máximo de %d MB', (int) ($this->maxBytes / 1048576));
        } else {
            $mime = (string) ((new \finfo(FILEINFO_MIME_TYPE))->buffer($contenido) ?: '');
            if (!str_starts_with($contenido, '%PDF-') || $mime !== 'application/pdf') {
                $errores['archivo'] = 'tiene que ser un PDF';
            }
        }
        $nombreArchivo = self::nombreSeguro($nombreArchivo);

        $limpias = $this->normalizarLineas($lineas, max(1, $paginas), $errores);

        if ($errores !== []) {
            throw new ValidationException('No se pudo cargar el extracto', $errores);
        }

        $sha = hash('sha256', $contenido);
        $duplicado = Extracto::query()->where('sha256', $sha)->first();
        if ($duplicado !== null) {
            throw new ConflictException(
                sprintf('Ese archivo ya está cargado (extracto #%d, %s)', $duplicado->id, $duplicado->banco),
                'EXTRACTO_DUPLICADO',
            );
        }

        // --- Interpretar renglones ---
        $referencia = new \DateTimeImmutable($hasta ?? 'today');
        $interpretadas = ExtractoParser::interpretar($limpias, $referencia);

        if ($desde === null || $hasta === null) {
            $fechas = array_values(array_filter(array_column($interpretadas, 'fecha')));
            if ($fechas !== []) {
                $desde ??= min($fechas);
                $hasta ??= max($fechas);
            }
        }

        // --- Guardar el archivo ---
        [$almacen, $driveId, $rutaLocal] = $this->guardarArchivo($banco, $referencia, $nombreArchivo, $contenido, $sha);

        try {
            $extracto = Capsule::connection()->transaction(function () use (
                $banco, $cuenta, $desde, $hasta, $nombreArchivo, $tamanio, $sha, $paginas,
                $almacen, $driveId, $rutaLocal, $meta, $user, $interpretadas
            ): Extracto {
                $extracto = Extracto::create([
                    'banco' => $banco,
                    'cuenta' => $cuenta !== '' ? $cuenta : null,
                    'periodo_desde' => $desde,
                    'periodo_hasta' => $hasta,
                    'nombre_archivo' => $nombreArchivo,
                    'mime_type' => 'application/pdf',
                    'tamanio_bytes' => $tamanio,
                    'sha256' => $sha,
                    'paginas' => $paginas,
                    'almacen' => $almacen,
                    'drive_file_id' => $driveId,
                    'ruta_local' => $rutaLocal,
                    'observaciones' => self::textoONull($meta['observaciones'] ?? null),
                    'uploaded_by' => $user->id,
                ]);

                $filas = [];
                foreach ($interpretadas as $orden => $l) {
                    $filas[] = [
                        'extracto_id' => $extracto->id,
                        'pagina' => $l['pagina'],
                        'orden' => $orden + 1,
                        'texto' => $l['texto'],
                        'x0' => $l['x0'],
                        'y0' => $l['y0'],
                        'x1' => $l['x1'],
                        'y1' => $l['y1'],
                        'es_movimiento' => $l['es_movimiento'] ? 1 : 0,
                        'fecha' => $l['fecha'],
                        'importe' => $l['importe'],
                        'tipo' => $l['tipo'],
                        'saldo' => $l['saldo'],
                    ];
                }
                foreach (array_chunk($filas, 400) as $chunk) {
                    Capsule::table('extracto_lineas')->insert($chunk);
                }

                return $extracto;
            });
        } catch (\Throwable $e) {
            // No dejar el archivo huérfano si la base falló
            $this->borrarArchivo($almacen, $driveId, $rutaLocal);
            throw $e;
        }

        $movimientos = count(array_filter($interpretadas, static fn (array $l): bool => $l['es_movimiento']));
        $this->audit->log($user->id, 'extracto', $extracto->id, Auditoria::ACCION_ARCHIVO_SUBIDO, [
            'banco' => $banco,
            'nombre' => $nombreArchivo,
            'size' => $tamanio,
            'renglones' => count($interpretadas),
            'movimientos' => $movimientos,
            'almacen' => $almacen,
        ], $request);

        return $this->buscar($extracto->id);
    }

    /**
     * Renglones de un extracto.
     *
     * @param array<string,mixed> $filtros solo_movimientos (bool), tipo, pagina
     * @return Collection<int, ExtractoLinea>
     */
    public function lineas(int $extractoId, array $filtros = []): Collection
    {
        $this->buscar($extractoId);
        $q = ExtractoLinea::query()->where('extracto_id', $extractoId)->orderBy('orden');
        if (filter_var($filtros['solo_movimientos'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $q->where('es_movimiento', true);
        }
        if (in_array($filtros['tipo'] ?? null, ['credito', 'debito', 'desconocido'], true)) {
            $q->where('tipo', $filtros['tipo']);
        }
        if (isset($filtros['pagina']) && (int) $filtros['pagina'] > 0) {
            $q->where('pagina', (int) $filtros['pagina']);
        }
        return $q->get();
    }

    /** Bytes del PDF, para mostrarlo dentro de la app. */
    public function contenido(Extracto $extracto): string
    {
        if ($extracto->almacen === Extracto::ALMACEN_DRIVE) {
            if ($extracto->drive_file_id === null) {
                throw new NotFoundException('El archivo del extracto no está disponible');
            }
            return $this->drive->downloadFile($extracto->drive_file_id);
        }

        $ruta = $this->rutaLocal((string) $extracto->ruta_local);
        if ($ruta === null || !is_file($ruta)) {
            throw new NotFoundException('El archivo del extracto no está disponible');
        }
        return (string) file_get_contents($ruta);
    }

    public function eliminar(int $id, User $user, ServerRequestInterface $request): void
    {
        $extracto = $this->buscar($id);

        $pendientes = CobranzaPropuesta::query()
            ->where('estado', CobranzaPropuesta::ESTADO_PENDIENTE)
            ->whereIn('extracto_linea_id', ExtractoLinea::query()->select('id')->where('extracto_id', $id))
            ->count();
        if ($pendientes > 0) {
            throw new ConflictException(
                sprintf('Hay %d propuesta(s) de cobranza sin revisar sobre este extracto. Revisalas antes de borrarlo.', $pendientes),
                'EXTRACTO_CON_PROPUESTAS',
            );
        }

        $almacen = $extracto->almacen;
        $driveId = $extracto->drive_file_id;
        $rutaLocal = $extracto->ruta_local;

        // Los renglones se conservan (las propuestas ya revisadas guardan su copia
        // del movimiento, pero así no se pierde el vínculo); el archivo se borra.
        $extracto->delete();
        $this->borrarArchivo($almacen, $driveId, $rutaLocal);

        $this->audit->log($user->id, 'extracto', $id, Auditoria::ACCION_ARCHIVO_ELIMINADO, [
            'banco' => $extracto->banco,
            'nombre' => $extracto->nombre_archivo,
        ], $request);
    }

    // ------------------------------------------------------------

    /**
     * @param array<int,mixed> $lineas
     * @param array<string,string> $errores
     * @return array<int, array{pagina:int, texto:string, x0:float, y0:float, x1:float, y1:float}>
     */
    private function normalizarLineas(array $lineas, int $paginas, array &$errores): array
    {
        if (count($lineas) > self::MAX_LINEAS) {
            $errores['lineas'] = 'demasiados renglones (máximo ' . self::MAX_LINEAS . ')';
            return [];
        }

        $out = [];
        foreach ($lineas as $l) {
            if (!is_array($l)) {
                $errores['lineas'] = 'formato inválido';
                return [];
            }
            $texto = trim((string) preg_replace('/\s+/u', ' ', self::sinControl((string) ($l['texto'] ?? ''))));
            if ($texto === '') {
                continue;
            }
            $pagina = (int) ($l['pagina'] ?? 0);
            if ($pagina < 1 || $pagina > $paginas) {
                $errores['lineas'] = 'renglón con número de página inválido';
                return [];
            }
            $x0 = self::fraccion($l['x0'] ?? 0);
            $y0 = self::fraccion($l['y0'] ?? 0);
            $x1 = self::fraccion($l['x1'] ?? 0);
            $y1 = self::fraccion($l['y1'] ?? 0);
            $out[] = [
                'pagina' => $pagina,
                'texto' => mb_substr($texto, 0, self::LARGO_TEXTO),
                'x0' => min($x0, $x1),
                'y0' => min($y0, $y1),
                'x1' => max($x0, $x1),
                'y1' => max($y0, $y1),
            ];
        }

        if ($out === []) {
            $errores['lineas'] = 'no se pudo leer texto del PDF. Si es un extracto escaneado (imagen), '
                . 'no se puede cargar: descargalo del home banking en PDF.';
        }
        return $out;
    }

    /**
     * @return array{0:string, 1:?string, 2:?string} [almacen, drive_file_id, ruta_local]
     */
    private function guardarArchivo(string $banco, \DateTimeInterface $fecha, string $nombre, string $contenido, string $sha): array
    {
        if ($this->drive->isAvailable()) {
            $r = $this->drive->uploadExtracto($banco, $fecha, $nombre, $contenido);
            return [Extracto::ALMACEN_DRIVE, $r['drive_file_id'], null];
        }

        if (!$this->permitirLocal) {
            throw new ValidationException(
                'Google Drive no está configurado. Configurá drive_root_folder_id en /configuracion y el service account JSON en el servidor.',
                ['drive' => 'no disponible']
            );
        }

        if (!is_dir($this->dirLocal) && !@mkdir($this->dirLocal, 0750, true) && !is_dir($this->dirLocal)) {
            throw new \RuntimeException('No se pudo crear el directorio de extractos');
        }
        $archivo = $sha . '.pdf';
        if (file_put_contents($this->dirLocal . '/' . $archivo, $contenido, LOCK_EX) === false) {
            throw new \RuntimeException('No se pudo guardar el extracto');
        }
        return [Extracto::ALMACEN_LOCAL, null, $archivo];
    }

    private function borrarArchivo(string $almacen, ?string $driveId, ?string $rutaLocal): void
    {
        try {
            if ($almacen === Extracto::ALMACEN_DRIVE && $driveId !== null) {
                $this->drive->deleteFile($driveId);
            } elseif ($almacen === Extracto::ALMACEN_LOCAL && $rutaLocal !== null) {
                $ruta = $this->rutaLocal($rutaLocal);
                if ($ruta !== null && is_file($ruta)) {
                    @unlink($ruta);
                }
            }
        } catch (\Throwable) {
            // El registro manda; un archivo que no se pudo borrar no frena la operación
        }
    }

    /** Solo nombres `<sha256>.pdf` dentro del directorio de extractos. */
    private function rutaLocal(string $archivo): ?string
    {
        if (preg_match('/^[a-f0-9]{64}\.pdf$/', $archivo) !== 1) {
            return null;
        }
        return $this->dirLocal . '/' . $archivo;
    }

    private static function fraccion(mixed $v): float
    {
        $n = is_numeric($v) ? (float) $v : 0.0;
        return round(max(0.0, min(1.0, $n)), 5);
    }

    private static function sinControl(string $s): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    }

    private static function nombreSeguro(string $nombre): string
    {
        $nombre = basename(str_replace('\\', '/', self::sinControl($nombre)));
        $nombre = trim(str_replace('..', '_', $nombre));
        if ($nombre === '') {
            $nombre = 'extracto.pdf';
        }
        return mb_substr($nombre, 0, 200);
    }

    private static function textoONull(mixed $v): ?string
    {
        $s = trim(self::sinControl((string) ($v ?? '')));
        return $s === '' ? null : mb_substr($s, 0, 2000);
    }

    /** @param array<string,string> $errores */
    private static function fecha(mixed $v, string $campo, array &$errores): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $v);
        if ($d === false || $d->format('Y-m-d') !== (string) $v) {
            $errores[$campo] = 'fecha inválida (AAAA-MM-DD)';
            return null;
        }
        return $d->format('Y-m-d');
    }
}
