<?php
declare(strict_types=1);
require __DIR__ . '/_http.php';

$id = trabajoDeConsulta();
$r = Trabajo::leerJson(Trabajo::dir($id) . '/resultado.json');
if ($r === null) {
    responder(404, ['error' => 'El trabajo aún no tiene resultado.']);
}
$r['archivos'] = array_map(fn($a) => array_diff_key($a, ['archivo_interno' => 1]), $r['archivos']);
responder(200, $r);
