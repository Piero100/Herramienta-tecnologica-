<?php
declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

/**
 * Un "trabajo" es una carpeta salida/trabajos/<id>/ con todo lo de una corrida sobre archivos reales:
 *   entrada/      archivos subidos (se borran cuando su copia comprimida queda verificada)
 *   comprimidos/  resultado de la compresión
 *   texto/        texto extraído (para comparar documentos)
 *   estado.json   avance en vivo   ·   resultado.json  resultado final   ·   paquete_optimizado.zip
 */
final class Trabajo
{
    public static function base(): string
    {
        return gys_config()['real']['carpeta'];
    }

    public static function idValido(string $id): bool
    {
        return (bool) preg_match('/^[a-f0-9]{16}$/', $id);
    }

    public static function dir(string $id): string
    {
        return self::base() . '/' . $id;
    }

    public static function crear(): string
    {
        $id = bin2hex(random_bytes(8));
        foreach (['', '/entrada', '/comprimidos', '/texto'] as $sub) {
            $ruta = self::dir($id) . $sub;
            if (!is_dir($ruta) && !@mkdir($ruta, 0775, true) && !is_dir($ruta)) {
                throw new RuntimeException('No se pudo crear la carpeta de trabajo: ' . $ruta);
            }
        }
        return $id;
    }

    // ---------- JSON atómico (el navegador lo lee mientras el proceso lo escribe) ----------

    public static function guardarJson(string $ruta, array $datos): void
    {
        $tmp = $ruta . '.tmp' . getmypid();
        file_put_contents($tmp, json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        if (!@rename($tmp, $ruta)) {      // Windows: falla si otro proceso tiene el archivo abierto
            @copy($tmp, $ruta);
            @unlink($tmp);
        }
    }

    public static function leerJson(string $ruta): ?array
    {
        if (!is_file($ruta)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($ruta), true);
        return is_array($d) ? $d : null;
    }

    public static function estado(string $id): ?array
    {
        return self::leerJson(self::dir($id) . '/estado.json');
    }

    public static function guardarEstado(string $id, array $estado): void
    {
        self::guardarJson(self::dir($id) . '/estado.json', $estado);
    }

    // ---------- Mantenimiento ----------

    public static function eliminar(string $id): void
    {
        if (!self::idValido($id) || !is_dir(self::dir($id))) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::dir($id), FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir(self::dir($id));
    }

    /** Borra los trabajos con más de $horas de antigüedad. */
    public static function limpiar(int $horas): void
    {
        $base = self::base();
        if (!is_dir($base)) {
            return;
        }
        foreach (scandir($base) ?: [] as $nombre) {
            if (!self::idValido($nombre)) {
                continue;
            }
            $marca = is_file("$base/$nombre/estado.json") ? "$base/$nombre/estado.json" : "$base/$nombre";
            if ((int) @filemtime($marca) < time() - $horas * 3600) {
                self::eliminar($nombre);
            }
        }
    }

    // ---------- Lanzar el procesamiento en segundo plano ----------

    /** Ruta del ejecutable PHP de consola (en XAMPP/Apache PHP_BINARY apunta a httpd, no a php). */
    public static function phpCli(): ?string
    {
        $cfg = gys_config()['real']['php_cli'];
        if ($cfg !== '' && is_file($cfg)) {
            return $cfg;
        }
        $win = PHP_OS_FAMILY === 'Windows';
        $candidatos = [];
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server') {
            $candidatos[] = PHP_BINARY;
        }
        $candidatos[] = PHP_BINDIR . DIRECTORY_SEPARATOR . ($win ? 'php.exe' : 'php');
        foreach ($candidatos as $c) {
            if ($c !== '' && is_file($c)) {
                return $c;
            }
        }
        return $win ? null : 'php';
    }

    /** Lanza procesar_trabajo.php sin esperar a que termine. @return bool false si el servidor no lo permite */
    public static function lanzar(string $id): bool
    {
        if (!function_exists('exec') || !function_exists('popen')) {
            return false;
        }
        $php = self::phpCli();
        if ($php === null) {
            return false;
        }
        $script = dirname(__DIR__) . '/procesar_trabajo.php';
        $log = self::dir($id) . '/worker.log';
        $base = escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($id)
              . ' > ' . escapeshellarg($log) . ' 2>&1';
        if (PHP_OS_FAMILY === 'Windows') {
            $h = @popen('start /B "" ' . $base, 'r');
            if ($h === false) {
                return false;
            }
            pclose($h);
            return true;
        }
        @exec($base . ' < /dev/null &');
        return true;
    }
}
