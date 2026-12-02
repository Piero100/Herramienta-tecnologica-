<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/autoload.php';

function responder(int $codigo, array $cuerpo): never
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Valida ?id= y devuelve el identificador de un trabajo existente. */
function trabajoDeConsulta(): string
{
    $id = (string) ($_GET['id'] ?? '');
    if (!Trabajo::idValido($id) || !is_dir(Trabajo::dir($id))) {
        responder(404, ['error' => 'Trabajo no encontrado (puede haber expirado).']);
    }
    return $id;
}
