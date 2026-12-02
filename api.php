<?php
declare(strict_types=1);
require __DIR__ . '/../src/Pipeline.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
set_time_limit(300);

function responder(int $codigo, array $cuerpo): never
{
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responder(405, ['error' => 'Use el método POST.']);
}

try {
    $crudo = file_get_contents('php://input') ?: '{}';
    if (strlen($crudo) > 10_000) {
        responder(413, ['error' => 'Solicitud demasiado grande.']);
    }
    $in = json_decode($crudo, true);
    if (!is_array($in)) {
        responder(400, ['error' => 'El cuerpo debe ser JSON válido.']);
    }
    $op = Pipeline::opciones($in);

    // Caché: mismas opciones => mismo resultado (el dataset es determinista). Se evita reentrenar.
    $dir = gys_config()['cache'];
    $archivo = $dir . '/' . md5(json_encode($op) . '|v2') . '.json';
    if (empty($in['refrescar']) && is_file($archivo)) {
        $guardado = json_decode((string) file_get_contents($archivo), true);
        if (is_array($guardado)) {
            $guardado['desde_cache'] = true;
            responder(200, $guardado);
        }
    }

    $res = Pipeline::ejecutar(Pipeline::generarDataset($op['dificultad']), $op);
    $res['desde_cache'] = false;
    if (is_dir($dir) || @mkdir($dir, 0775, true)) {
        @file_put_contents($archivo, json_encode($res, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
    responder(200, $res);
} catch (Throwable $e) {
    error_log('[GYS FORMAL] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    responder(500, ['error' => 'No se pudo completar el procesamiento. Revise el registro de errores del servidor.']);
}
