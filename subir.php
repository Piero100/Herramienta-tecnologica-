<?php
declare(strict_types=1);
require __DIR__ . '/_http.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responder(405, ['error' => 'Use el método POST.']);
}

/** Convierte $_FILES['archivos'] (formato "columnas") en una lista de archivos. */
function normalizarArchivos(array $f): array
{
    if (!isset($f['name'])) {
        return [];
    }
    if (!is_array($f['name'])) {
        return [$f];
    }
    $lista = [];
    foreach (array_keys($f['name']) as $k) {
        $lista[] = ['name' => $f['name'][$k], 'tmp_name' => $f['tmp_name'][$k], 'error' => $f['error'][$k], 'size' => $f['size'][$k]];
    }
    return $lista;
}

try {
    if (empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        responder(413, ['error' => 'La subida supera el límite del servidor (post_max_size = ' . ini_get('post_max_size')
            . ', upload_max_filesize = ' . ini_get('upload_max_filesize') . '). Aumente esos valores en php.ini o suba menos archivos.']);
    }
    $archivos = normalizarArchivos($_FILES['archivos'] ?? []);
    if (!$archivos) {
        responder(400, ['error' => 'No se recibió ningún archivo.']);
    }
    $rutas = isset($_POST['rutas']) && is_array($_POST['rutas']) ? array_values($_POST['rutas']) : [];

    $cfg = gys_config()['real'];
    Trabajo::limpiar((int) $cfg['horas_retencion']);

    $comp = (string) ($_POST['compresion'] ?? 'adaptativa');
    $op = [
        'compresion'      => in_array($comp, ['adaptativa', 'gzip', 'lzma'], true) ? $comp : 'adaptativa',
        'volumen_real_gb' => max(1.0, min(1000000.0, (float) ($_POST['volumen_real_gb'] ?? 500))),
        'costo_gb'        => max(0.001, min(10.0, (float) ($_POST['costo_gb'] ?? 0.023))),
    ];

    $id = Trabajo::crear();
    $ingreso = new Ingreso($id);
    $ingreso->subida($archivos, $rutas);
    if ($ingreso->aceptados() === 0) {
        $omitidos = $ingreso->omitidos();
        Trabajo::eliminar($id);
        responder(422, ['error' => 'Ningún archivo es válido. Formatos admitidos: ' . implode(', ', $cfg['extensiones']) . ' (o un .zip con ellos).',
                        'omitidos' => array_slice($omitidos, 0, 50)]);
    }

    Trabajo::guardarJson(Trabajo::dir($id) . '/opciones.json', $op);
    Trabajo::guardarEstado($id, [
        'id' => $id, 'fase' => 'en_cola', 'pct' => 0, 'mensaje' => 'En cola…', 'total' => $ingreso->aceptados(),
        'inicio' => time(), 'actualizado' => time(), 'advertencias' => [], 'eventos' => [],
    ]);

    $cuerpo = ['id' => $id, 'aceptados' => $ingreso->aceptados(), 'omitidos' => array_slice($ingreso->omitidos(), 0, 50)];

    if (Trabajo::lanzar($id)) {
        responder(200, $cuerpo);
    }

    // Sin posibilidad de lanzar un proceso aparte (funciones deshabilitadas): se responde ya y se sigue procesando aquí.
    $json = (string) json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    ignore_user_abort(true);
    set_time_limit(0);
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Connection: close');
    header('Content-Length: ' . strlen($json));
    echo $json;
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    ProcesadorReal::ejecutar($id);
} catch (Throwable $e) {
    error_log('[GYS FORMAL] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    responder(500, ['error' => 'No se pudo recibir la subida. Revise el registro de errores del servidor.']);
}
