<?php

declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Método no permitido.');
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

$autenticacion = new Autenticacion($pdo);

try {
    $autenticacion->exigirAdministrador();
} catch (RuntimeException $e) {
    if (http_response_code() < 400) {
        http_response_code(401);
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'exito' => false,
        'mensaje' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Content-Disposition: attachment; filename="reporte_semanal.html"');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

define('REPORTE_SEMANAL_DESCARGA_WEB', true);
require_once __DIR__ . '/../cron/reporte_semanal.php';
