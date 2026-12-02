<?php
declare(strict_types=1);
/** Proceso en segundo plano. Lo lanza public/subir.php:  php procesar_trabajo.php <id> */
if (PHP_SAPI !== 'cli') {
    exit('Ejecute este script desde la consola.');
}
require __DIR__ . '/src/autoload.php';

$id = $argv[1] ?? '';
if (!Trabajo::idValido($id) || !is_dir(Trabajo::dir($id))) {
    fwrite(STDERR, "ID de trabajo inválido\n");
    exit(1);
}
ProcesadorReal::ejecutar($id);
