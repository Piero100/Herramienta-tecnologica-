<?php
declare(strict_types=1);
require __DIR__ . '/_http.php';

$id = trabajoDeConsulta();
$d = Trabajo::dir($id);
$res = Trabajo::leerJson($d . '/resultado.json');
if ($res === null) {
    responder(404, ['error' => 'El trabajo aún no tiene resultado.']);
}
$rutas = [];
foreach ($res['archivos'] as $a) {
    $rutas[(int) $a['n']] = $a['ruta'];
}
$salida = [];
foreach (['a', 'b'] as $k) {
    $n = (int) ($_GET[$k] ?? 0);
    if (!isset($rutas[$n])) {
        responder(400, ['error' => 'Documento no válido.']);
    }
    $texto = (string) @file_get_contents($d . '/texto/' . $n . '.txt', false, null, 0, 120000);
    $salida[$k] = ['n' => $n, 'ruta' => $rutas[$n], 'texto' => mb_substr($texto, 0, 40000)];
}
responder(200, $salida);
