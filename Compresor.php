<?php
declare(strict_types=1);

/**
 * Compresión de contenido con GZIP (zlib, nivel 9) y LZMA (binario xz -9).
 * Si el servidor no tiene xz, LZMA cae a GZIP y se marca "GZIP*".
 *
 * Modos:
 *   tipo        regla original: xlsx/txt -> LZMA, pdf/docx -> GZIP
 *   adaptativa  prueba ambos y conserva el que deje el archivo más pequeño
 *   gzip | lzma uno solo para todo
 */
final class Compresor
{
    public const MODOS = ['inteligente', 'adaptativa', 'gzip', 'lzma'];
    private bool $xzDisponible;

    public function __construct()
    {
        $this->xzDisponible = $this->lzma('prueba') !== null;
    }

    public function xzDisponible(): bool
    {
        return $this->xzDisponible;
    }

    public function algoritmoPorTipo(string $tipo): string
    {
        return in_array($tipo, ['xlsx', 'txt'], true) ? 'LZMA' : 'GZIP';
    }

    /**
     * Mide ambos algoritmos una sola vez por documento.
     * @return array{GZIP:int, LZMA:int, lzma_real:bool}
     */
    public function medir(string $bytes): array
    {
        $gz = strlen(gzcompress($bytes, 9));
        $xz = $this->xzDisponible ? $this->lzma($bytes) : null;
        return ['GZIP' => $gz, 'LZMA' => $xz !== null ? strlen($xz) : $gz, 'lzma_real' => $xz !== null];
    }

    /**
     * Aplica un modo sobre una medición.
     * @return array{0:int,1:string} [bytes comprimidos, algoritmo usado]
     */
    public function elegir(array $medida, string $modo, string $tipo): array
    {
        $alg = match ($modo) {
            'gzip'       => 'GZIP',
            'lzma'       => 'LZMA',
            'adaptativa' => ($medida['lzma_real'] && $medida['LZMA'] < $medida['GZIP']) ? 'LZMA' : 'GZIP',
            default      => $this->algoritmoPorTipo($tipo),
        };
        if ($alg === 'LZMA' && !$medida['lzma_real']) {
            return [$medida['GZIP'], 'GZIP*'];
        }
        return [$medida[$alg], $alg];
    }

    // ------------------------------------------------------------------
    //  Compresión de ARCHIVOS REALES en disco (streaming, sin cargarlos en memoria).
    //  Se usan archivos como stdin/stdout de xz para evitar bloqueos de tuberías con archivos grandes.
    // ------------------------------------------------------------------

    /** Dispositivo nulo según el sistema operativo (para descartar stderr). */
    public static function nulo(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }

    public function gzipArchivo(string $origen, string $destino): bool
    {
        $in = @fopen($origen, 'rb');
        if ($in === false) {
            return false;
        }
        $out = @gzopen($destino, 'wb9');
        if ($out === false) {
            fclose($in);
            return false;
        }
        $ok = true;
        while (!feof($in)) {
            $buf = fread($in, 1048576);
            if ($buf === false) {
                $ok = false;
                break;
            }
            if ($buf !== '' && gzwrite($out, $buf) === false) {
                $ok = false;
                break;
            }
        }
        fclose($in);
        gzclose($out);
        return $ok && is_file($destino);
    }

    public function lzmaArchivo(string $origen, string $destino): bool
    {
        if (!$this->xzDisponible || !function_exists('proc_open')) {
            return false;
        }
        $p = @proc_open(
            ['xz', '-9', '-c'],
            [0 => ['file', $origen, 'r'], 1 => ['file', $destino, 'w'], 2 => ['file', self::nulo(), 'w']],
            $pipes
        );
        if (!is_resource($p)) {
            return false;
        }
        $codigo = proc_close($p);
        return $codigo === 0 && is_file($destino) && filesize($destino) > 0;
    }

    /** Descomprime $archivo (GZIP o LZMA) hacia $destino. Sirve para verificar integridad y restaurar. */
    public function descomprimirArchivo(string $archivo, string $alg, string $destino): bool
    {
        if ($alg === 'LZMA') {
            if (!function_exists('proc_open')) {
                return false;
            }
            $p = @proc_open(
                ['xz', '-dc', $archivo],
                [0 => ['file', self::nulo(), 'r'], 1 => ['file', $destino, 'w'], 2 => ['file', self::nulo(), 'w']],
                $pipes
            );
            return is_resource($p) && proc_close($p) === 0 && is_file($destino);
        }
        $in = @gzopen($archivo, 'rb');
        if ($in === false) {
            return false;
        }
        $out = @fopen($destino, 'wb');
        if ($out === false) {
            gzclose($in);
            return false;
        }
        $ok = true;
        while (!gzeof($in)) {
            $buf = gzread($in, 1048576);
            if ($buf === false) {
                $ok = false;
                break;
            }
            fwrite($out, $buf);
        }
        gzclose($in);
        fclose($out);
        return $ok;
    }

    private function lzma(string $bytes): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $p = @proc_open(['xz', '-9', '-c'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            return null;
        }
        fwrite($pipes[0], $bytes);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $codigo = proc_close($p);
        return ($codigo === 0 && $out !== '' && $out !== false) ? $out : null;
    }
}
