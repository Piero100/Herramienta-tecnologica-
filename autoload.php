<?php
declare(strict_types=1);

/** Carga automática: cada clase vive en src/NombreClase.php */
spl_autoload_register(static function (string $clase): void {
    $archivo = __DIR__ . '/' . $clase . '.php';
    if (is_file($archivo)) {
        require_once $archivo;
    }
});

if (!function_exists('gys_config')) {
    function gys_config(): array
    {
        static $cfg = null;
        return $cfg ??= require dirname(__DIR__) . '/config.php';
    }
}
