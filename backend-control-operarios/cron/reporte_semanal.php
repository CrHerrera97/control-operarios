<?php

declare(strict_types=1);

$esEjecucionCli = PHP_SAPI === 'cli';
$descargaWebAutorizada = defined('REPORTE_SEMANAL_DESCARGA_WEB')
    && REPORTE_SEMANAL_DESCARGA_WEB === true;

if (!$esEjecucionCli && !$descargaWebAutorizada) {
    http_response_code(404);
    exit;
}

$zonaHoraria = new DateTimeZone('America/Bogota');

if ($esEjecucionCli && $argc > 2) {
    fwrite(STDERR, "Uso: php reporte_semanal.php [lunes-de-la-semana YYYY-MM-DD]\n");
    exit(1);
}

if ($esEjecucionCli && $argc === 2) {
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
     WHERE u.rol = \'OPERARIO\'
       AND u.activo = 1
     ORDER BY u.nombre_completo, m.fecha_hora, m.id'
);
$consulta->execute([
    ':desde' => $inicioSemana->format('Y-m-d 00:00:00'),
    ':hasta' => $finConsulta->format('Y-m-d 00:00:00'),
]);

$operarios = [];
$movimientosPorDia = [];

foreach ($consulta->fetchAll(PDO::FETCH_ASSOC) as $fila) {
    $usuarioId = (int) $fila['usuario_id'];
    $operarios[$usuarioId] = (string) $fila['nombre_completo'];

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
$abreviaturasDias = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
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
$abreviaturasMeses = [
    1 => 'Ene',
    2 => 'Feb',
    3 => 'Mar',
    4 => 'Abr',
    5 => 'May',
    6 => 'Jun',
    7 => 'Jul',
    8 => 'Ago',
    9 => 'Sep',
    10 => 'Oct',
    11 => 'Nov',
    12 => 'Dic',
];

$hoy = new DateTimeImmutable('today', $zonaHoraria);
$mismoMes = $inicioSemana->format('Y-m') === $ultimoDiaReporte->format('Y-m');
$rangoSemana = $mismoMes
    ? 'Semana del ' . $inicioSemana->format('j') . ' al ' . $ultimoDiaReporte->format('j')
        . ' de ' . $meses[(int) $ultimoDiaReporte->format('n')]
        . ' de ' . $inicioSemana->format('Y')
    : 'Semana del ' . $inicioSemana->format('j') . ' de '
        . $meses[(int) $inicioSemana->format('n')] . ' de ' . $inicioSemana->format('Y')
        . ' al ' . $ultimoDiaReporte->format('j') . ' de '
        . $meses[(int) $ultimoDiaReporte->format('n')] . ' de ' . $ultimoDiaReporte->format('Y');

$escaparHtml = static function (string $valor): string {
    return htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$cabecerasDias = '';
foreach ($dias as $desplazamiento => $nombreDia) {
    $fecha = $inicioSemana->modify('+' . $desplazamiento . ' days');
    $cabecerasDias .= '<th scope="col">' . $abreviaturasDias[$desplazamiento]
        . '<br>' . $fecha->format('j')
        . '<br>' . $abreviaturasMeses[(int) $fecha->format('n')] . '</th>';
}

$conteos = [
    'jornadas_completas' => 0,
    'entradas_sin_salida' => 0,
    'dias_sin_registros' => 0,
];
$filasHtml = '';

$estadoHtml = static function (string $clase, string $icono, string $contenido): string {
    return '<td><div class="estado ' . $clase . '"><span class="indicador">'
        . $icono . '</span><div class="detalle">' . $contenido . '</div></div></td>';
};

foreach ($operarios as $usuarioId => $nombre) {
    $celdasHtml = '';

    foreach ($dias as $desplazamiento => $nombreDia) {
        $fecha = $inicioSemana->modify('+' . $desplazamiento . ' days');
        $fechaClave = $fecha->format('Y-m-d');

        if ($fecha > $hoy) {
            $celdasHtml .= $estadoHtml('pendiente', '·', 'Pendiente');
            continue;
        }

        $movimientos = $movimientosPorDia[$fechaClave][$usuarioId] ?? [];

        if ($movimientos === []) {
            $conteos['dias_sin_registros']++;
            $celdasHtml .= $estadoHtml('sin-registros', '−', 'Sin reg.');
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

        $contenidoHtml = '';
        $jornadaCompleta = $turnos !== [] && $salidasSinEntrada === [];

        foreach ($turnos as $turno) {
            $contenidoHtml .= '<div class="turno"><span>Entrada: '
                . $escaparHtml($turno['entrada']) . '</span>';

            if ($turno['salida'] === null) {
                $contenidoHtml .= '<span class="sin-salida">Sin salida</span></div>';
                $conteos['entradas_sin_salida']++;
                $jornadaCompleta = false;
            } else {
                $contenidoHtml .= '<span>Salida: '
                    . $escaparHtml($turno['salida']) . '</span></div>';
            }
        }

        foreach ($salidasSinEntrada as $hora) {
            $contenidoHtml .= '<div class="turno sin-entrada"><span>Salida: '
                . $escaparHtml($hora) . '</span><span>Sin entrada</span></div>';
            $jornadaCompleta = false;
        }

        if ($contenidoHtml === '') {
            $contenidoHtml = '<span>Sin turno asociado</span>';
            $jornadaCompleta = false;
        }

        if ($jornadaCompleta) {
            $conteos['jornadas_completas']++;
        }

        $celdasHtml .= $estadoHtml(
            $jornadaCompleta ? 'completo' : 'incompleto',
            $jornadaCompleta ? '✓' : '!',
            $contenidoHtml
        );
    }

    $filasHtml .= '<tr><th scope="row" class="nombre-operario">'
        . $escaparHtml($nombre) . '</th>' . $celdasHtml . '</tr>';
}

if ($operarios === []) {
    $filasHtml = '<tr><td colspan="7" class="sin-operarios">No hay operarios activos.</td></tr>';
}

$observaciones = $conteos['entradas_sin_salida'] > 0
    ? 'Se encontraron entradas sin salida registrada.'
    : 'No hay entradas pendientes de salida.';

$estilos = <<<'CSS'
:root {
    color-scheme: light;
    font-family: Arial, Helvetica, sans-serif;
    color: #101a35;
    background: #eef2f8;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 22px;
    background: #eef2f8;
}

.reporte {
    max-width: 1420px;
    margin: 0 auto;
    padding: 20px;
    background: #fff;
    border: 1px solid #d5deec;
    border-radius: 14px;
    box-shadow: 0 8px 26px rgba(20, 45, 80, .12);
}

.encabezado {
    display: flex;
    align-items: center;
    gap: 24px;
    margin-bottom: 20px;
}

.marca {
    min-width: 170px;
    color: #07508f;
    text-align: center;
    line-height: 1;
}

.marca strong {
    display: block;
    font-size: 42px;
    font-style: italic;
    letter-spacing: -4px;
}

.marca span {
    font-size: 13px;
    font-weight: 800;
    letter-spacing: 1px;
}

.separador {
    width: 2px;
    height: 66px;
    background: #1762a1;
}

h1 {
    margin: 0 0 6px;
    color: #101a35;
    font-size: clamp(24px, 3vw, 36px);
}

.rango-semana {
    margin: 0;
    font-size: 19px;
}

.tabla-contenedor {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 980px;
    table-layout: fixed;
    border-spacing: 4px;
}

thead th {
    padding: 10px 5px;
    border-radius: 9px;
    background: #084b89;
    color: #fff;
    font-size: 15px;
    text-align: center;
}

thead th:first-child {
    width: 205px;
}

tbody th,
tbody td {
    height: 72px;
    padding: 5px;
    border-radius: 9px;
}

.nombre-operario {
    padding: 10px 12px;
    background: #e2e9f5;
    font-size: 15px;
    text-align: left;
    text-transform: capitalize;
}

.estado {
    display: flex;
    min-height: 62px;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 6px 4px;
    border: 1px solid transparent;
    border-radius: 9px;
    font-size: 12px;
    line-height: 1.35;
    text-align: center;
}

.indicador {
    display: inline-flex;
    width: 20px;
    height: 20px;
    flex: 0 0 20px;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: rgba(25, 35, 60, .68);
    color: #fff;
    font-size: 14px;
    font-weight: 800;
}

.detalle {
    overflow-wrap: anywhere;
}

.completo {
    border-color: #9de5b5;
    background: #d7f8e2;
}

.completo .indicador {
    background: #0ca54b;
}

.incompleto {
    border-color: #f5d875;
    background: #fff0bd;
}

.incompleto .indicador {
    background: #f29600;
}

.sin-registros {
    background: #ececf1;
}

.pendiente {
    background: #f4f6fa;
    color: #69758b;
}

.sin-salida {
    font-weight: 700;
}

.turno > span {
    display: block;
}

.sin-entrada {
    color: #8c4d00;
}

.turno + .turno {
    margin-top: 4px;
    padding-top: 4px;
    border-top: 1px solid rgba(30, 45, 70, .18);
}

.sin-operarios {
    padding: 24px;
    background: #ececf1;
    text-align: center;
}

.resumen {
    display: grid;
    grid-template-columns: 1.1fr repeat(4, 1fr);
    gap: 8px;
    margin-top: 12px;
}

.resumen-titulo,
.resumen-item {
    display: flex;
    min-height: 76px;
    align-items: center;
    gap: 10px;
    padding: 12px;
    border: 1px solid #cbd6e5;
    border-radius: 9px;
    background: #fff;
}

.resumen-titulo {
    background: #084b89;
    color: #fff;
    font-size: 17px;
    font-weight: 700;
}

.resumen-item {
    justify-content: center;
    text-align: center;
}

.resumen-icono {
    display: inline-flex;
    width: 29px;
    height: 29px;
    flex: 0 0 29px;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    color: #fff;
    font-size: 17px;
    font-weight: 800;
}

.resumen-icono.verde {
    background: #0ca54b;
}

.resumen-icono.amarillo {
    background: #f29600;
}

.resumen-icono.gris {
    background: #70788b;
}

.resumen-icono.azul {
    background: #084b89;
}

.resumen-texto {
    font-size: 12px;
}

.resumen-texto strong {
    display: block;
    margin-top: 3px;
    font-size: 19px;
}

.pie {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px 20px;
    margin-top: 14px;
    font-size: 12px;
}

.leyenda {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

.punto {
    width: 14px;
    height: 14px;
    border-radius: 50%;
}

.punto.verde {
    background: #0ca54b;
}

.punto.amarillo {
    background: #ffce4d;
}

.punto.gris {
    background: #858b9b;
}

.observaciones {
    padding-left: 14px;
    border-left: 1px solid #084b89;
    color: #164e8b;
}

.nota {
    width: 100%;
    margin: 0;
    color: #626d80;
}

@media (max-width: 850px) {
    body {
        padding: 8px;
    }

    .reporte {
        padding: 12px;
    }

    .encabezado {
        gap: 12px;
    }

    .marca {
        min-width: 100px;
    }

    .marca strong {
        font-size: 32px;
    }

    .marca span {
        font-size: 10px;
    }

    .separador {
        height: 54px;
    }

    .rango-semana {
        font-size: 15px;
    }

    .resumen {
        grid-template-columns: repeat(2, 1fr);
    }
}

@page {
    size: landscape;
    margin: 9mm;
}

@media print {
    :root,
    body {
        background: #fff;
    }

    body {
        padding: 0;
    }

    .reporte {
        max-width: none;
        padding: 0;
        border: 0;
        box-shadow: none;
    }

    table {
        min-width: 0;
    }

    .estado,
    .nombre-operario,
    thead th,
    .resumen-titulo {
        print-color-adjust: exact;
        -webkit-print-color-adjust: exact;
    }
}
CSS;

$html = '<!doctype html><html lang="es"><head><meta charset="UTF-8">'
    . '<meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>Reporte semanal de asistencia</title><style>' . $estilos . '</style></head><body>'
    . '<main class="reporte"><header class="encabezado">'
    . '<div class="marca"><strong>RH</strong><span>ELECTRONICS</span></div>'
    . '<div class="separador" aria-hidden="true"></div>'
    . '<div><h1>Reporte semanal de asistencia</h1><p class="rango-semana">'
    . $escaparHtml($rangoSemana) . '</p></div></header>'
    . '<div class="tabla-contenedor"><table><thead><tr>'
    . '<th scope="col">Trabajador</th>' . $cabecerasDias
    . '</tr></thead><tbody>' . $filasHtml . '</tbody></table></div>'
    . '<section class="resumen" aria-label="Resumen semanal">'
    . '<div class="resumen-titulo">Resumen de<br>la semana</div>'
    . '<div class="resumen-item"><span class="resumen-icono verde">✓</span>'
    . '<div class="resumen-texto">Jornadas completas<strong>'
    . $conteos['jornadas_completas'] . '</strong></div></div>'
    . '<div class="resumen-item"><span class="resumen-icono amarillo">!</span>'
    . '<div class="resumen-texto">Entradas sin salida<strong>'
    . $conteos['entradas_sin_salida'] . '</strong></div></div>'
    . '<div class="resumen-item"><span class="resumen-icono gris">−</span>'
    . '<div class="resumen-texto">Días-persona sin registros<strong>'
    . $conteos['dias_sin_registros'] . '</strong></div></div>'
    . '<div class="resumen-item"><span class="resumen-icono azul">#</span>'
    . '<div class="resumen-texto">Total de operarios<strong>'
    . count($operarios) . '</strong></div></div></section>'
    . '<footer class="pie">'
    . '<span class="leyenda"><span class="punto verde"></span>Registro completo</span>'
    . '<span class="leyenda"><span class="punto amarillo"></span>Entrada sin salida</span>'
    . '<span class="leyenda"><span class="punto gris"></span>Sin registros</span>'
    . '<span class="observaciones"><strong>Observaciones:</strong> '
    . $escaparHtml($observaciones) . '</span>'
    . '<p class="nota">Los días futuros aparecen como pendientes y no se cuentan en el resumen.</p>'
    . '</footer></main></body></html>';

if ($esEjecucionCli) {
    fwrite(STDOUT, $html . PHP_EOL);
} else {
    echo $html . PHP_EOL;
}
