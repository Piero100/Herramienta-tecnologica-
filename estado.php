<?php
declare(strict_types=1);
require __DIR__ . '/_http.php';

$id = trabajoDeConsulta();
$e = Trabajo::estado($id);
if ($e === null) {
    responder(404, ['error' => 'Aún no hay estado para este trabajo.']);
}
$activo = !in_array($e['fase'] ?? '', ['terminado', 'error'], true);
if ($activo && time() - (int) ($e['actualizado'] ?? time()) > 300) {
    $e['fase'] = 'error';
    $e['error'] = 'El proceso en segundo plano dejó de responder. Revise worker.log en la carpeta del trabajo.';
}
responder(200, $e);
