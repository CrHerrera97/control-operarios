<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$zonaHoraria = new DateTimeZone('America/Bogota');

if ($argc > 2) {
    fwrite(STDERR, "Uso: php reporte_semanal.php [lunes-de-la-semana YYYY-MM-DD]\n");
    exit(1);
}

if ($argc === 2) {
    $inicioSemana = DateTimeImmutable::createFromFormat('!Y-m-d', $argv[1], $zonaHoraria);
    $erroresFecha = DateTimeImmutable::getLastErrors();

    if (
        $inicioSemana === false
        || ($erroresFecha !== false && ($erroresFecha['warning_count'] > 0 || $erroresFecha['error_count'] > 0))
        || $inicioSemana->format('Y-m-d') !== $argv[1]
        || $inicioSemana->format('N') !== '1'
    ) {
        fwrite(STDERR, "La fecha debe ser un lunes válido en formato YYYY-MM-DD.\n");
        exit(1);
    }
} else {
    $inicioSemana = (new DateTimeImmutable('today', $zonaHoraria))
        ->modify('monday this week')
        ->modify('-1 week');
}

$ultimoDiaReporte = $inicioSemana->modify('+5 days');
$finConsulta = $inicioSemana->modify('+6 days');

require_once __DIR__ . '/../config/database.php';

$pdo->exec("SET time_zone = '-05:00'");

$consulta = $pdo->prepare(
    'SELECT u.id AS usuario_id, u.nombre_completo, m.movimiento, m.fecha_hora, m.notas
     FROM usuarios u
     LEFT JOIN movimientos m
       ON m.usuario_id = u.id
      AND m.fecha_hora >= :desde
      AND m.fecha_hora < :hasta
     WHERE u.rol IN (\'OPERARIO\', \'ADMINISTRATIVO\')
       AND u.activo = 1
     ORDER BY u.nombre_completo, m.fecha_hora, m.id'
);
$consulta->execute([
    ':desde' => $inicioSemana->format('Y-m-d 00:00:00'),
    ':hasta' => $finConsulta->format('Y-m-d 00:00:00'),
]);

$personal = [];
$movimientosPorDia = [];

foreach ($consulta->fetchAll(PDO::FETCH_ASSOC) as $fila) {
    $usuarioId = (int) $fila['usuario_id'];
    $personal[$usuarioId] = (string) $fila['nombre_completo'];

    if ($fila['movimiento'] === null) {
        continue;
    }

    $dia = substr((string) $fila['fecha_hora'], 0, 10);
    $movimientosPorDia[$dia][$usuarioId][] = [
        'movimiento' => (string) $fila['movimiento'],
        'fecha_hora' => (string) $fila['fecha_hora'],
        'notas' => (string) ($fila['notas'] ?? ''),
    ];
}

$dias = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
$meses = [
    1 => 'enero',
    2 => 'febrero',
    3 => 'marzo',
    4 => 'abril',
    5 => 'mayo',
    6 => 'junio',
    7 => 'julio',
    8 => 'agosto',
    9 => 'septiembre',
    10 => 'octubre',
    11 => 'noviembre',
    12 => 'diciembre',
];

$mismoMes = $inicioSemana->format('Y-m') === $ultimoDiaReporte->format('Y-m');
$rangoSemana = $mismoMes
    ? 'Semana ' . $inicioSemana->format('j') . '-' . $ultimoDiaReporte->format('j')
        . ' de ' . $meses[(int) $inicioSemana->format('n')]
        . ' de ' . $inicioSemana->format('Y')
    : 'Semana ' . $inicioSemana->format('j') . ' de '
        . $meses[(int) $inicioSemana->format('n')] . ' de ' . $inicioSemana->format('Y')
        . ' a ' . $ultimoDiaReporte->format('j') . ' de '
        . $meses[(int) $ultimoDiaReporte->format('n')] . ' de ' . $ultimoDiaReporte->format('Y');

$lineas = [
    'Reporte semanal de asistencia',
    $rangoSemana,
];

foreach ($dias as $desplazamiento => $nombreDia) {
    $fecha = $inicioSemana->modify('+' . $desplazamiento . ' days');
    $fechaClave = $fecha->format('Y-m-d');
    $lineas[] = '';
    $lineas[] = ucfirst($nombreDia) . ' ' . $fecha->format('j') . ' de '
        . $meses[(int) $fecha->format('n')];

    if ($personal === []) {
        $lineas[] = '  No hay usuarios activos con rol OPERARIO o ADMINISTRATIVO.';
        continue;
    }

    foreach ($personal as $usuarioId => $nombre) {
        $lineas[] = '  ' . $nombre . ':';
        $movimientos = $movimientosPorDia[$fechaClave][$usuarioId] ?? [];

        if ($movimientos === []) {
            $lineas[] = '    Sin registros';
            continue;
        }

        $turnos = [];
        $indiceTurnoAbierto = null;
        $salidasSinEntrada = [];

        foreach ($movimientos as $movimiento) {
            $hora = substr($movimiento['fecha_hora'], 11, 5);

            if ($movimiento['movimiento'] === 'ENTRADA') {
                $indiceTurnoAbierto = null;
                $turnos[] = ['entrada' => $hora, 'salida' => null];
                $indiceTurnoAbierto = count($turnos) - 1;
                continue;
            }

            $esCierreAutomatico = trim($movimiento['notas']) === 'NO REALIZÓ SALIDA';
            if ($esCierreAutomatico) {
                $indiceTurnoAbierto = null;
                continue;
            }

            if ($indiceTurnoAbierto === null) {
                $salidasSinEntrada[] = $hora;
                continue;
            }

            $turnos[$indiceTurnoAbierto]['salida'] = $hora;
            $indiceTurnoAbierto = null;
        }

        foreach ($turnos as $turno) {
            $lineas[] = '    Entró a las ' . $turno['entrada'];
            $lineas[] = $turno['salida'] === null
                ? '    No registró salida'
                : '    Salió a las ' . $turno['salida'];
        }

        foreach ($salidasSinEntrada as $hora) {
            $lineas[] = '    Salida registrada a las ' . $hora . ' (sin entrada asociada)';
        }
    }
}

fwrite(STDOUT, implode(PHP_EOL, $lineas) . PHP_EOL);
