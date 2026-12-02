<?php
declare(strict_types=1);
require __DIR__ . '/_http.php';

$id = trabajoDeConsulta();
$d = Trabajo::dir($id);
$tipo = (string) ($_GET['tipo'] ?? '');

$archivos = [   // lista blanca: nunca se arma una ruta con datos del cliente
    'paquete'        => ['paquete_optimizado.zip', 'application/zip', "gysformal_paquete_$id.zip"],
    'manifiesto_csv' => ['manifiesto.csv', 'text/csv; charset=utf-8', "gysformal_manifiesto_$id.csv"],
    'manifiesto_json' => ['manifiesto.json', 'application/json; charset=utf-8', "gysformal_manifiesto_$id.json"],
];

$temporal = false;
if ($tipo === 'restaurado') {
    try {
        $ruta = ProcesadorReal::restaurar($id);
    } catch (Throwable $e) {
        error_log('[GYS FORMAL] ' . $e->getMessage());
        responder(500, ['error' => 'No se pudo restaurar: ' . $e->getMessage()]);
    }
    $mime = 'application/zip';
    $nombre = "gysformal_restaurado_$id.zip";
    $temporal = true;
} elseif (isset($archivos[$tipo])) {
    [$archivo, $mime, $nombre] = $archivos[$tipo];
    $ruta = "$d/$archivo";
    if (!is_file($ruta)) {
        responder(404, ['error' => 'El archivo aún no está disponible.']);
    }
} else {
    responder(400, ['error' => 'Tipo de descarga no válido.']);
}

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $nombre . '"');
header('Content-Length: ' . filesize($ruta));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
readfile($ruta);
if ($temporal) {
    @unlink($ruta);
}
