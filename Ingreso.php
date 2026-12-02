<?php
declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

/**
 * Recibe los archivos subidos (sueltos o dentro de .zip), los valida y los guarda en entrada/ con nombre
 * aleatorio-seguro (NNNN.ext). La ruta original solo se conserva como dato para mostrar.
 * Protecciones: lista blanca de extensiones, comprobación de firma, límites de cantidad/tamaño,
 * rutas saneadas (sin ../), y límite al volumen descomprimido de los .zip (bombas de compresión).
 */
final class Ingreso
{
    private array $cfg;
    private array $indice = [];
    private array $omitidos = [];
    private int $n = 0;
    private int $bytesTotal = 0;

    public function __construct(private string $id)
    {
        $this->cfg = gys_config()['real'];
    }

    /**
     * @param array<int,array{name:string,tmp_name:string,error:int}> $archivos lista de entradas de $_FILES
     * @param string[] $rutas ruta relativa de cada archivo (carpetas), en el mismo orden
     */
    public function subida(array $archivos, array $rutas): void
    {
        foreach ($archivos as $k => $f) {
            $ruta = self::limpiarRuta(is_string($rutas[$k] ?? null) && $rutas[$k] !== '' ? $rutas[$k] : (string) $f['name']);
            if ((int) $f['error'] !== UPLOAD_ERR_OK) {
                $this->omitir($ruta, 'error de subida (código ' . (int) $f['error'] . ')');
                continue;
            }
            $ext = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
            if ($ext === 'zip') {
                $this->zip((string) $f['tmp_name'], $ruta);
                continue;
            }
            $this->agregar((string) $f['tmp_name'], $ruta, $ext, 'subida');
        }
        $this->cerrar();
    }

    /** Agrega un archivo del disco local (copiándolo). Útil para pruebas y para cargas desde la consola. */
    public function archivoLocal(string $origen, string $rutaVisible): void
    {
        $ruta = self::limpiarRuta($rutaVisible);
        $this->agregar($origen, $ruta, strtolower(pathinfo($ruta, PATHINFO_EXTENSION)), 'copiar');
    }

    /** Guarda indice.json. Se llama sola desde subida(); manualmente solo con archivoLocal(). */
    public function cerrar(): void
    {
        Trabajo::guardarJson(Trabajo::dir($this->id) . '/indice.json', ['archivos' => $this->indice, 'omitidos' => $this->omitidos]);
    }

    public function aceptados(): int
    {
        return count($this->indice);
    }

    public function omitidos(): array
    {
        return $this->omitidos;
    }

    public static function limpiarRuta(string $r): string
    {
        $partes = [];
        foreach (explode('/', str_replace('\\', '/', $r)) as $p) {
            $p = trim($p);
            if ($p !== '' && $p !== '.' && $p !== '..') {
                $partes[] = $p;
            }
        }
        $res = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', implode('/', $partes));
        return mb_substr($res !== '' ? $res : 'sin_nombre', 0, 200);
    }

    private function omitir(string $ruta, string $motivo): void
    {
        $this->omitidos[] = ['ruta' => $ruta, 'motivo' => $motivo];
    }

    private function agregar(string $origen, string $ruta, string $ext, string $modo): void
    {
        if (!in_array($ext, $this->cfg['extensiones'], true)) {
            $this->omitir($ruta, 'formato no admitido (' . ($ext !== '' ? ".$ext" : 'sin extensión') . ')');
            return;
        }
        if ($this->n >= $this->cfg['max_archivos']) {
            $this->omitir($ruta, 'se superó el máximo de ' . $this->cfg['max_archivos'] . ' archivos');
            return;
        }
        $bytes = (int) @filesize($origen);
        if ($bytes <= 0) {
            $this->omitir($ruta, 'archivo vacío');
            return;
        }
        if ($bytes > $this->cfg['max_mb_archivo'] * 1048576) {
            $this->omitir($ruta, 'supera ' . $this->cfg['max_mb_archivo'] . ' MB');
            return;
        }
        if ($this->bytesTotal + $bytes > $this->cfg['max_mb_total'] * 1048576) {
            $this->omitir($ruta, 'se superó el volumen total máximo de ' . $this->cfg['max_mb_total'] . ' MB');
            return;
        }
        $problema = Extractor::validarFirma($origen, $ext);
        if ($problema !== null) {
            $this->omitir($ruta, $problema);
            return;
        }
        $nombre = sprintf('%04d.%s', $this->n + 1, $ext);
        $destino = Trabajo::dir($this->id) . '/entrada/' . $nombre;
        $ok = match ($modo) {
            'subida' => @move_uploaded_file($origen, $destino),
            'mover'  => @rename($origen, $destino),
            default  => @copy($origen, $destino),
        };
        if (!$ok) {
            $this->omitir($ruta, 'no se pudo guardar en el servidor');
            return;
        }
        $this->n++;
        $this->bytesTotal += $bytes;
        $this->indice[] = ['n' => $this->n, 'original' => $ruta, 'archivo' => 'entrada/' . $nombre, 'ext' => $ext, 'bytes' => $bytes];
    }

    private function zip(string $tmp, string $rutaZip): void
    {
        if (!Extractor::zipDisponible()) {
            $this->omitir($rutaZip, 'el servidor no tiene la extensión zip de PHP');
            return;
        }
        $z = new ZipArchive();
        if ($z->open($tmp) !== true) {
            $this->omitir($rutaZip, 'no se pudo abrir el .zip');
            return;
        }
        $maxArchivo = $this->cfg['max_mb_archivo'] * 1048576;
        $maxTotal = $this->cfg['max_mb_total'] * 1048576;
        $suma = 0;
        for ($i = 0; $i < $z->numFiles; $i++) {
            $st = $z->statIndex($i);
            if ($st === false) {
                continue;
            }
            $nombre = (string) $st['name'];
            $ruta = self::limpiarRuta($nombre);
            $base = basename($ruta);
            if (str_ends_with($nombre, '/') || str_starts_with($nombre, '__MACOSX/') || str_starts_with($base, '.')) {
                continue;
            }
            $ext = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
            if (!in_array($ext, $this->cfg['extensiones'], true)) {
                $this->omitir($ruta, 'formato no admitido (' . ($ext !== '' ? ".$ext" : 'sin extensión') . ')');
                continue;
            }
            $suma += (int) $st['size'];
            if ($suma > $maxTotal) {
                $this->omitir($rutaZip, 'el contenido del .zip supera ' . $this->cfg['max_mb_total'] . ' MB (se detuvo la lectura)');
                break;
            }
            if ((int) $st['size'] > $maxArchivo) {
                $this->omitir($ruta, 'supera ' . $this->cfg['max_mb_archivo'] . ' MB');
                continue;
            }
            $in = $z->getStream($nombre);
            $tmpArchivo = tempnam(sys_get_temp_dir(), 'gys');
            $out = $tmpArchivo !== false ? @fopen($tmpArchivo, 'wb') : false;
            if ($in === false || $out === false) {
                $this->omitir($ruta, 'no se pudo leer dentro del .zip');
                if (is_resource($in)) {
                    fclose($in);
                }
                if ($tmpArchivo !== false) {
                    @unlink($tmpArchivo);
                }
                continue;
            }
            $copiado = stream_copy_to_stream($in, $out, $maxArchivo + 1);   // no confía en el tamaño declarado
            fclose($in);
            fclose($out);
            if ($copiado === false || $copiado > $maxArchivo) {
                $this->omitir($ruta, 'supera ' . $this->cfg['max_mb_archivo'] . ' MB');
            } else {
                $this->agregar($tmpArchivo, $ruta, $ext, 'mover');
            }
            if (is_file($tmpArchivo)) {
                @unlink($tmpArchivo);
            }
        }
        $z->close();
    }
}
