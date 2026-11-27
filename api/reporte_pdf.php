<?php
/* Los errores se anotan, no se muestran.
 *
 * Estaba con display_errors en 1, que era cómodo para desarrollar y en
 * producción le mostraba al productor la ruta absoluta del servidor, el nombre
 * de las tablas y la consulta que falló, en el medio de su reporte. Todo eso va
 * al log del servidor, que es donde se lee cuando hace falta. */
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/rentabilidad.php';
$usuario_id = $_SESSION['usuario_id'];

$tipo = $_GET['tipo'] ?? 'operaciones';
$campania = !empty($_GET['campania']) ? trim($_GET['campania']) : null;
$grupo    = !empty($_GET['grupo'])    ? trim($_GET['grupo'])    : null;
$lote_id  = !empty($_GET['lote_id'])  ? (int)$_GET['lote_id']   : null;
$cultivo  = !empty($_GET['cultivo'])  ? trim($_GET['cultivo'])  : null;
$dep_id   = !empty($_GET['dep_id'])   ? (int)$_GET['dep_id']    : null;
$t_insumo = !empty($_GET['t_insumo']) ? trim($_GET['t_insumo']) : null;
$alerta   = $_GET['alerta'] ?? '';   // 'bajo' o 'vencido': los avisos de la pantalla de stock

// ─── Datos según tipo de reporte ─────────────────────────────────────────────
$titulo = '';
$rows = [];

if ($tipo === 'operaciones') {
    $titulo = 'Reporte de Costos y Labores' . ($campania ? " — Campaña $campania" : '');
    
    $query = "SELECT o.fecha, o.grupo_gasto, o.grupo_descripcion, o.tipo_componente,
                     l.nombre as lote, o.campania_operacion, o.cultivo_operacion,
                     i.nombre as insumo, o.proveedor_servicio,
                     o.cantidad_ha, o.precio_unitario, o.costo_total
              FROM operaciones o
              JOIN lotes l ON o.lote_id = l.id
              LEFT JOIN insumos i ON o.insumo_id = i.id
              LEFT JOIN cultivos c ON o.cultivo_id = c.id
              WHERE o.usuario_id = ?";
    $params = [$usuario_id];

    if ($campania) { $query .= " AND o.campania_operacion = ?"; $params[] = $campania; }
    if ($grupo && $grupo !== 'todos') { $query .= " AND o.grupo_gasto = ?"; $params[] = $grupo; }
    if ($lote_id)  { $query .= " AND o.lote_id = ?"; $params[] = $lote_id; }
    /* Calcado de getGlobalStats(): el recorte tiene que ser idéntico al del
       panel o el reporte trae filas que el tablero no cuenta. */
    if ($cultivo) {
        $query .= " AND COALESCE(NULLIF(c.nombre, ''), NULLIF(o.cultivo_operacion, ''), 'Sin Especificar')"
                . " COLLATE utf8mb4_unicode_ci = ?";
        $params[] = $cultivo;
    }

    $query .= " ORDER BY o.fecha DESC";
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

} elseif ($tipo === 'alquileres') {
    $titulo = 'Reporte de Alquileres Pagados' . ($campania ? " — Campaña $campania" : '');
    if ($campania) {
        $stmt = $pdo->prepare("
            SELECT a.fecha_pago, a.nivel_imputacion, a.campania,
                   l.nombre as lote_nombre, c.nombre as cultivo_nombre,
                   a.monto_pagado, a.moneda, a.notas
            FROM alquileres a
            LEFT JOIN lotes l    ON a.lote_id    = l.id
            LEFT JOIN cultivos c ON a.cultivo_id = c.id
            WHERE a.usuario_id = ? AND a.campania = ?
            ORDER BY a.fecha_pago DESC
        ");
        $stmt->execute([$usuario_id, $campania]);
    } else {
        $stmt = $pdo->prepare("
            SELECT a.fecha_pago, a.nivel_imputacion, a.campania,
                   l.nombre as lote_nombre, c.nombre as cultivo_nombre,
                   a.monto_pagado, a.moneda, a.notas
            FROM alquileres a
            LEFT JOIN lotes l    ON a.lote_id    = l.id
            LEFT JOIN cultivos c ON a.cultivo_id = c.id
            WHERE a.usuario_id = ?
            ORDER BY a.fecha_pago DESC
        ");
        $stmt->execute([$usuario_id]);
    }
    $rows = $stmt->fetchAll();

} elseif ($tipo === 'insumos') {
    $titulo = 'Inventario Actual de Insumos';
    $query = "SELECT i.nombre, i.tipo_insumo, i.unidad_medida, i.stock_actual,
                     i.unidad_stock, i.precio_estimado_usd, i.fecha_vencimiento,
                     d.nombre as deposito
              FROM insumos i
              LEFT JOIN depositos d ON i.deposito_id = d.id
              WHERE i.usuario_id = ? AND i.estado = 'activo'";
    $params = [$usuario_id];

    if ($t_insumo && $t_insumo !== 'todos') { $query .= " AND i.tipo_insumo = ?"; $params[] = $t_insumo; }
    /* elseif, y no dos if sueltos: con dep_id = -1 ("Sin depósito") se cumplían los
       dos —-1 es truthy— y el WHERE terminaba en "deposito_id = -1 AND deposito_id
       IS NULL", que ninguna fila puede cumplir. El PDF de "Sin depósito" salía
       siempre vacío. El Excel ya lo tenía en este orden. */
    if ($dep_id === -1) { $query .= " AND i.deposito_id IS NULL"; }
    elseif ($dep_id)    { $query .= " AND i.deposito_id = ?"; $params[] = $dep_id; }

    // Los mismos avisos que filtran la pantalla, o el PDF deja de ser lo que se ve.
    if ($alerta === 'bajo') {
        $query .= " AND i.stock_minimo IS NOT NULL AND COALESCE(i.stock_actual, 0) <= i.stock_minimo";
    } elseif ($alerta === 'vencido') {
        $query .= " AND i.fecha_vencimiento IS NOT NULL AND i.fecha_vencimiento < ?";
        $params[] = date('Y-m-d');
    }

    $query .= " ORDER BY i.tipo_insumo, i.nombre";
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

} elseif ($tipo === 'tambo_egresos') {
    $titulo = 'Reporte de Egresos del Tambo';
    $query = "SELECT fecha, categoria, subcategoria, concepto, cantidad, unidad, precio_unitario, monto, moneda, notas FROM tambo_egresos WHERE usuario_id = ?";
    $params = [$usuario_id];
    if ($grupo && $grupo !== 'todos') { $query .= " AND categoria = ?"; $params[] = $grupo; }
    $query .= " ORDER BY fecha DESC";
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

} elseif ($tipo === 'dashboard') {
    // Reporte del Panel General Agrícola: reusa la misma data y filtros del dashboard.
    require_agricultura();
    require_once __DIR__ . '/../controllers/DashboardController.php';

    $ciclo_sel   = !empty($_GET['ciclo'])   ? trim($_GET['ciclo'])   : null;
    $lote_sel    = !empty($_GET['lote'])    ? (int)$_GET['lote']     : null;
    $cultivo_sel = !empty($_GET['cultivo']) ? trim($_GET['cultivo']) : null;

    $controller = new DashboardController($pdo, $usuario_id);

    /* En qué moneda sale el reporte. Antes salía siempre en pesos, aunque se
       hubiera pedido desde un panel puesto en dólares o desde el chat hablando en
       dólares: el productor terminaba con dos números para lo mismo y ninguna
       pista de cuál era cuál. La conversión la hace el controlador, movimiento
       por movimiento con el dólar de su mes, igual que el panel. */
    $moneda_sel = (($_GET['moneda'] ?? 'ARS') === 'USD') ? 'USD' : 'ARS';
    $controller->setMoneda($moneda_sel);
    $sim = $moneda_sel === 'USD' ? 'US$' : '$';
    /** Plata en la moneda del reporte. */
    $plata = fn($v, int $dec = 2): string => $sim . number_format((float)$v, $dec, ',', '.');

    // Si no se pasó campaña, usar la más reciente (igual que el dashboard).
    if (!$ciclo_sel) {
        $ciclos_disp = $controller->getCiclos();
        $ciclo_sel = $ciclos_disp[0] ?? null;
    }

    $dash_stats    = $controller->getGlobalStats($ciclo_sel, $lote_sel, $cultivo_sel);
    $dash_cultivos = $controller->getCultivosData($ciclo_sel, $lote_sel, $cultivo_sel);

    // Desglose de costos directos (labores vs insumos) sumando todos los lotes.
    $dash_labores = 0; $dash_insumos = 0; $dash_total_lotes = 0;
    foreach ($dash_cultivos as $d) {
        foreach ($d['lotes'] as $l) {
            $dash_labores += (float)$l['labores'];
            $dash_insumos += (float)$l['insumos'];
            $dash_total_lotes++;
        }
    }
    $reg_count = $dash_total_lotes;

    /* Los mismos datos con los que el panel dibuja sus dos gráficos, calculados
       igual y sobre la misma fuente. Un reporte que muestre otros números que la
       pantalla de la que salió no sirve para nada. */
    $dash_barras = [];   // un renglón por lote: ingreso, costo y margen
    $dash_pe     = [];   // rinde de indiferencia de cada lote
    foreach ($dash_cultivos as $d) {
        foreach ($d['lotes'] as $l) {
            $n = $l['nombre'];
            if (isset($dash_barras[$n])) continue;
            $costo = (float)$l['costo_dir'] + (float)$l['alquiler'];
            $dash_barras[$n] = [
                'ingreso' => (float)$l['ingreso'],
                'costo'   => $costo,
                'margen'  => (float)$l['ingreso'] - $costo,
                'sup'     => (float)$l['sup'],
                'labores' => (float)$l['labores'],
                'insumos' => (float)$l['insumos'],
                'alquiler'=> (float)$l['alquiler'],
                'kgs'     => (float)$l['kgs'],
            ];
            $precio = $l['kgs'] > 0 ? $l['ingreso'] / $l['kgs'] : 0;
            if ($precio > 0 && $l['sup'] > 0) {
                $dash_pe[$n] = ($costo / $precio) / $l['sup'];
            }
        }
    }

    $titulo = 'Reporte General Agrícola' . ($ciclo_sel ? " — Campaña $ciclo_sel" : '');
}

/* ─── Gráficos ────────────────────────────────────────────────────────────────
   Se dibujan como SVG escrito acá, sin librería. Este archivo se abre en el
   navegador para imprimirlo, y una biblioteca de gráficos traería dos problemas
   que en pantalla no importan pero al imprimir sí: depende de que un script de
   afuera cargue, y dibuja con animación, así que quien aprieta Imprimir enseguida
   se lleva un gráfico a medio hacer. El SVG ya está listo cuando llega la página.

   Los colores son los mismos que usa el panel. */
const AP_SERIES = ['#348f4f', '#3284d0', '#b13b92'];
const AP_MUTED  = '#535a55';
const AP_GRID   = '#d9deda';

/** Anillo de proporciones. $datos = ['etiqueta' => valor]. */
function svg_dona(array $datos, int $tam = 190): string {
    $total = array_sum($datos);
    if ($total <= 0) return '';
    $r = $tam * 0.36; $c = $tam / 2; $circ = 2 * M_PI * $r;
    $grosor = $tam * 0.17;

    $out = '<svg width="' . $tam . '" height="' . $tam . '" viewBox="0 0 ' . $tam . ' ' . $tam . '">';
    $acum = 0.0; $i = 0;
    foreach ($datos as $val) {
        $val = (float)$val;
        if ($val <= 0) { $i++; continue; }
        $largo = $circ * ($val / $total);
        /* El gajo se dibuja como un trazo punteado de un solo tramo: más corto
           y más seguro que componer arcos a mano. El giro de -90 arranca arriba. */
        $out .= '<circle cx="' . $c . '" cy="' . $c . '" r="' . $r . '" fill="none"'
              . ' stroke="' . AP_SERIES[$i % 3] . '" stroke-width="' . $grosor . '"'
              . ' stroke-dasharray="' . round($largo, 2) . ' ' . round($circ - $largo, 2) . '"'
              . ' stroke-dashoffset="' . round(-$acum, 2) . '"'
              . ' transform="rotate(-90 ' . $c . ' ' . $c . ')" />';
        $acum += $largo;
        $i++;
    }
    return $out . '</svg>';
}

/**
 * Margen por ha de cada lote, en barras horizontales de mejor a peor: el mismo
 * gráfico del panel (index.php). Verde gana, rojo pierde, línea del cero y una
 * punteada con el promedio del campo. $filas: [['lote','ha','margen'], …].
 */
function svg_margen_ha(array $filas, ?float $promedio, string $sim, int $ancho = 520): string {
    if (!$filas) return '';
    $alto = count($filas) * 26 + 46;
    $mIzq = 120; $mDer = 70; $mArriba = 22; $mAbajo = 18;
    $vals = array_map(fn($f) => (float)$f['margen'], $filas);
    if ($promedio !== null) $vals[] = $promedio;
    $piso = min(0, min($vals)); $tope = max(0, max($vals));
    $rango = ($tope - $piso) ?: 1;
    $areaW = $ancho - $mIzq - $mDer;
    $px = fn(float $v) => $mIzq + ($v - $piso) / $rango * $areaW;
    $plata = fn(float $v) => ($v < 0 ? '-' : '') . $sim . number_format(abs($v), 0, ',', '.');

    $out = '<svg width="' . $ancho . '" height="' . $alto . '" viewBox="0 0 ' . $ancho . ' ' . $alto . '">';
    $x0 = round($px(0), 1);
    $out .= '<line x1="' . $x0 . '" y1="' . ($mArriba - 4) . '" x2="' . $x0 . '" y2="' . ($alto - $mAbajo) . '" stroke="' . AP_MUTED . '" stroke-width="1" />';
    foreach (array_values($filas) as $k => $f) {
        $v = (float)$f['margen'];
        $y = $mArriba + $k * 26;
        $xa = $px(min(0, $v)); $xb = $px(max(0, $v));
        $color = $v >= 0 ? '#2f7d4f' : '#b4372b';
        $et = mb_strlen($f['lote']) > 18 ? mb_substr($f['lote'], 0, 17) . '…' : $f['lote'];
        $out .= '<text x="' . ($mIzq - 6) . '" y="' . ($y + 13) . '" text-anchor="end" font-size="10" fill="#1b211c">'
              . htmlspecialchars($et) . ' <tspan fill="' . AP_MUTED . '">(' . number_format((float)$f['ha'], 0, ',', '.') . ' ha)</tspan></text>';
        $out .= '<rect x="' . round($xa, 1) . '" y="' . $y . '" width="' . round(max($xb - $xa, 1), 1) . '" height="17" rx="2" fill="' . $color . '" />';
        // El valor, siempre a la derecha (de la barra, o del cero si pierde): a la
        // izquierda se encimaba con el nombre del lote.
        $out .= '<text x="' . round($xb + 4, 1) . '" y="' . ($y + 13) . '" text-anchor="start"'
              . ' font-size="10" font-weight="700" fill="' . $color . '">' . $plata($v) . '</text>';
    }
    if ($promedio !== null) {
        $xp = round($px($promedio), 1);
        $out .= '<line x1="' . $xp . '" y1="' . ($mArriba - 4) . '" x2="' . $xp . '" y2="' . ($alto - $mAbajo) . '" stroke="#1b211c" stroke-width="1.2" stroke-dasharray="4 3" />';
        $out .= '<text x="' . $xp . '" y="' . ($mArriba - 8) . '" text-anchor="middle" font-size="9.5" font-weight="600" fill="#1b211c">Promedio '
              . $plata($promedio) . '/ha</text>';
    }
    return $out . '</svg>';
}

// ─── Nombre del usuario ───────────────────────────────────────────────────────
$stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
$stmt->execute([$usuario_id]);
$user = $stmt->fetch();
$userName = $user['username'] ?? 'Usuario';
$fechaGen = date('d/m/Y H:i');

// Si lo saca un asesor, va con su firma. Ver includes/asesor.php.
require_once __DIR__ . '/../includes/asesor.php';
$firma = firma_informe($pdo);
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($titulo) ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            font-size: 13px;
            color: #1a1a2e;
            background: #fff;
        }

        .header-pdf {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: white;
            padding: 28px 36px 22px;
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            border-bottom: 4px solid #10b981;
        }

        .header-pdf h1 {
            font-size: 20px;
            font-weight: 700;
            margin-bottom: 4px;
        }

        .header-pdf .meta {
            font-size: 11px;
            opacity: 0.65;
        }

        .logo-text {
            font-size: 13px;
            font-weight: 800;
            color: #10b981;
            letter-spacing: 1px;
            text-align: right;
        }

        .cafra-tag {
            display: block;
            margin-top: 4px;
            font-size: 9px;
            font-weight: 600;
            letter-spacing: 0.3px;
            color: #cbd5e1;
            text-decoration: none;
            opacity: 0.85;
        }

        .content {
            padding: 24px 36px;
        }

        .summary-row {
            display: flex;
            gap: 16px;
            margin-bottom: 24px;
            flex-wrap: wrap;
        }

        .summary-box {
            flex: 1;
            min-width: 140px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 16px;
            background: #f8fafc;
        }

        .summary-box .label {
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b;
        }

        .summary-box .value {
            font-size: 20px;
            font-weight: 800;
            color: #0f172a;
            margin-top: 2px;
        }

        .summary-box .value.danger {
            color: #dc2626;
        }

        .summary-box .value.success {
            color: #10b981;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 4px;
            font-size: 12px;
        }

        thead th {
            background: #0f172a;
            color: white;
            padding: 9px 10px;
            text-align: left;
            font-weight: 600;
            font-size: 11px;
            letter-spacing: 0.3px;
        }

        tbody tr:nth-child(even) {
            background: #f8fafc;
        }

        tbody td {
            padding: 8px 10px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: top;
        }

        .badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 600;
        }

        .badge-green {
            background: #d1fae5;
            color: #065f46;
        }

        .badge-blue {
            background: #dbeafe;
            color: #1e40af;
        }

        .badge-yellow {
            background: #fef3c7;
            color: #92400e;
        }

        .badge-purple {
            background: #ede9fe;
            color: #5b21b6;
        }

        .footer-pdf {
            margin-top: 30px;
            padding: 14px 36px;
            border-top: 1px solid #e2e8f0;
            font-size: 10px;
            color: #94a3b8;
            display: flex;
            justify-content: space-between;
        }

        .cafra-bar {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            border-top: 3px solid #10b981;
            padding: 14px 36px;
            text-align: center;
        }

        .cafra-bar a {
            display: block;
            color: #10b981;
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 0.3px;
        }

        .cafra-bar a strong {
            color: #ffffff;
        }

        .cafra-bar span {
            display: block;
            margin-top: 3px;
            font-size: 10px;
            color: #94a3b8;
        }

        .print-bar {
            background: #10b981;
            padding: 10px 36px;
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .print-bar button {
            background: white;
            color: #10b981;
            border: none;
            padding: 8px 20px;
            border-radius: 6px;
            font-weight: 700;
            cursor: pointer;
            font-size: 13px;
        }

        .print-bar span {
            color: white;
            font-size: 12px;
            opacity: 0.9;
        }

        /* ── Gráficos y fichas por lote ──────────────────────────────────
           El reporte del panel se ve como el panel: las mismas tarjetas, los
           mismos dos gráficos y una ficha por lote. */
        .graficos {
            display: flex;
            gap: 16px;
            margin: 18px 0;
            align-items: flex-start;
        }

        .grafico {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 14px 16px;
            background: #fff;
            text-align: center;
        }

        .grafico-ancho { flex: 1; }

        .grafico-titulo {
            font-size: 11px;
            font-weight: 700;
            color: #0f172a;
            text-align: left;
            margin-bottom: 10px;
        }

        .leyenda {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            justify-content: center;
            margin-top: 10px;
            font-size: 10px;
            color: #535a55;
        }

        .leyenda span { display: inline-flex; align-items: center; gap: 5px; }

        .leyenda i {
            width: 9px;
            height: 9px;
            border-radius: 2px;
            display: inline-block;
        }

        .lotes-pdf {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
        }

        .lote-pdf {
            flex: 1 1 210px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 14px;
            background: #f8fafc;
        }

        .lote-pdf-cab {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            font-size: 12px;
            margin-bottom: 6px;
        }

        .lote-pdf-cab span { color: #64748b; font-size: 10px; }

        .lote-pdf-margen {
            font-size: 17px;
            font-weight: 800;
            margin-bottom: 8px;
        }

        .lote-pdf-margen span { font-size: 10px; font-weight: 500; color: #64748b; }

        .lote-pdf-det { width: 100%; font-size: 10px; border-collapse: collapse; }
        .lote-pdf-det td { padding: 2px 0; color: #475569; }
        .lote-pdf-det td:last-child { text-align: right; font-weight: 600; color: #0f172a; }

        @media print {
            body {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .print-bar {
                display: none !important;
            }

            /* Un gráfico o una ficha partidos por el salto de página no se leen.
               Se mantienen enteros y se deja que el hueco caiga antes. */
            .grafico,
            .lote-pdf,
            .summary-box { break-inside: avoid; page-break-inside: avoid; }

            .graficos { break-inside: avoid; page-break-inside: avoid; }
        }
    </style>
</head>

<body>

    <div class="print-bar">
        <button onclick="window.print()">🖨️ Imprimir / Guardar PDF</button>
        <span>Usá "Guardar como PDF" en el diálogo de impresión del navegador</span>
    </div>

    <div class="header-pdf">
        <div>
            <h1><?= htmlspecialchars($titulo) ?></h1>
            <div class="meta">Generado el <?= $fechaGen ?> &bull; Usuario: <?= htmlspecialchars($userName) ?><?php if ($firma): ?> &bull; Elaborado por: <?= htmlspecialchars($firma['nombre']) ?><?php endif; ?></div>
        </div>
        <div class="logo-text">
            AGROPLANNER
            <a href="https://cafra.site" target="_blank" class="cafra-tag">Reporte generado por Cafra</a>
        </div>
    </div>

    <div class="content">

        <?php if ($tipo === 'operaciones'): ?>
            <?php
            $total_costo = array_sum(array_column($rows, 'costo_total'));
            // Mano de obra = labor pura + la porción de labor de las recetas (precio_unitario * cantidad_ha).
            // El resto (insumo, multi_insumo y la porción de insumos de las recetas) es insumos.
            $total_labor = array_sum(array_map(function ($r) {
                if ($r['tipo_componente'] === 'labor')        return (float) $r['costo_total'];
                if ($r['tipo_componente'] === 'receta_labor') return (float) $r['precio_unitario'] * (float) $r['cantidad_ha'];
                return 0;
            }, $rows));
            $total_ins = $total_costo - $total_labor;
            ?>
            <div class="summary-row">
                <div class="summary-box">
                    <div class="label">Total Registros</div>
                    <div class="value"><?= count($rows) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Costo Total</div>
                    <div class="value danger">$<?= number_format($total_costo, 2) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Labores</div>
                    <div class="value">$<?= number_format($total_labor, 2) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Insumos</div>
                    <div class="value">$<?= number_format($total_ins, 2) ?></div>
                </div>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Grupo</th>
                        <th>Tipo</th>
                        <th>Detalle</th>
                        <th>Lote</th>
                        <th>Campaña</th>
                        <th>Cant/Ha</th>
                        <th>Precio Unit.</th>
                        <th>Costo Total</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><?= date('d/m/Y', strtotime($r['fecha'])) ?></td>
                            <td><span
                                    class="badge badge-blue"><?= htmlspecialchars($r['grupo_descripcion'] ?: $r['grupo_gasto']) ?></span>
                            </td>
                            <td><?= $r['tipo_componente'] === 'labor' ? '👷 Labor' : '📦 Insumo' ?></td>
                            <td><?= htmlspecialchars($r['tipo_componente'] === 'labor' ? ($r['proveedor_servicio'] ?? '—') : ($r['insumo'] ?? '—')) ?>
                            </td>
                            <td><?= htmlspecialchars($r['lote']) ?></td>
                            <td><?= htmlspecialchars($r['campania_operacion'] ?? '—') ?></td>
                            <td><?= number_format((float) $r['cantidad_ha'], 4) ?></td>
                            <td>$<?= number_format((float) $r['precio_unitario'], 2) ?></td>
                            <td style="font-weight:700;color:#dc2626;">-$<?= number_format((float) $r['costo_total'], 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="9" style="text-align:center;padding:20px;color:#94a3b8;">Sin registros</td>
                        </tr><?php endif; ?>
                </tbody>
            </table>

        <?php elseif ($tipo === 'alquileres'): ?>
            <?php
            $total_usd = array_sum(array_map(fn($r) => $r['moneda'] === 'USD' ? (float) $r['monto_pagado'] : 0, $rows));
            $total_ars = array_sum(array_map(fn($r) => $r['moneda'] === 'ARS' ? (float) $r['monto_pagado'] : 0, $rows));
            ?>
            <div class="summary-row">
                <div class="summary-box">
                    <div class="label">Total Pagos</div>
                    <div class="value"><?= count($rows) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Total USD</div>
                    <div class="value danger">$<?= number_format($total_usd, 2) ?></div>
                </div>
                <?php if ($total_ars > 0): ?>
                    <div class="summary-box">
                        <div class="label">Total ARS</div>
                        <div class="value danger">$<?= number_format($total_ars, 0, ',', '.') ?></div>
                    </div>
                <?php endif; ?>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Nivel</th>
                        <th>Imputación</th>
                        <th>Campaña</th>
                        <th>Monto</th>
                        <th>Moneda</th>
                        <th>Notas</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r):
                        $niv = $r['nivel_imputacion'] ?? 'lote';
                        $cls = $niv === 'cultivo' ? 'badge-green' : ($niv === 'campania' ? 'badge-yellow' : 'badge-blue');
                        ?>
                        <tr>
                            <td><?= date('d/m/Y', strtotime($r['fecha_pago'])) ?></td>
                            <td><span class="badge <?= $cls ?>"><?= ucfirst($niv) ?></span></td>
                            <td><?= htmlspecialchars($r['lote_nombre'] ?? ($r['cultivo_nombre'] ?? 'Global')) ?><?= !empty($r['cultivo_nombre']) ? ' › ' . htmlspecialchars($r['cultivo_nombre']) : '' ?>
                            </td>
                            <td><?= htmlspecialchars($r['campania'] ?? '—') ?></td>
                            <td style="font-weight:700;color:#dc2626;">-$<?= number_format((float) $r['monto_pagado'], 2) ?></td>
                            <td><?= htmlspecialchars($r['moneda']) ?></td>
                            <td style="color:#64748b;font-size:11px;"><?= htmlspecialchars($r['notas'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="7" style="text-align:center;padding:20px;color:#94a3b8;">Sin registros</td>
                        </tr><?php endif; ?>
                </tbody>
            </table>

        <?php elseif ($tipo === 'insumos'): ?>
            <?php
            $valor_total = array_sum(array_map(fn($r) => (float) ($r['stock_actual'] ?? 0) * (float) $r['precio_estimado_usd'], $rows));
            $vencidos = count(array_filter($rows, fn($r) => !empty($r['fecha_vencimiento']) && $r['fecha_vencimiento'] < date('Y-m-d')));
            ?>
            <div class="summary-row">
                <div class="summary-box">
                    <div class="label">Total Productos</div>
                    <div class="value"><?= count($rows) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Valor Total Est.</div>
                    <div class="value success">$<?= number_format($valor_total, 2) ?> USD</div>
                </div>
                <?php if ($vencidos > 0): ?>
                    <div class="summary-box">
                        <div class="label">Vencidos</div>
                        <div class="value danger"><?= $vencidos ?></div>
                    </div>
                <?php endif; ?>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th>Tipo</th>
                        <th>Depósito</th>
                        <th>Stock</th>
                        <th>Precio Unit. (USD)</th>
                        <th>Valor Total</th>
                        <th>Vencimiento</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r):
                        $valor = (float) ($r['stock_actual'] ?? 0) * (float) $r['precio_estimado_usd'];
                        $fv = $r['fecha_vencimiento'] ?? null;
                        $vStyle = ($fv && $fv < date('Y-m-d')) ? 'color:#dc2626;font-weight:700;' : '';
                        ?>
                        <tr>
                            <td style="font-weight:600;"><?= htmlspecialchars($r['nombre']) ?></td>
                            <td><span class="badge badge-purple"><?= ucfirst($r['tipo_insumo']) ?></span></td>
                            <td><?= htmlspecialchars($r['deposito'] ?? '—') ?></td>
                            <td><?= number_format((float) ($r['stock_actual'] ?? 0), 2) ?>
                                <?= htmlspecialchars($r['unidad_stock'] ?? $r['unidad_medida']) ?></td>
                            <td>$<?= number_format((float) $r['precio_estimado_usd'], 2) ?></td>
                            <td style="font-weight:600;color:#10b981;">$<?= number_format($valor, 2) ?></td>
                            <td style="<?= $vStyle ?>"><?= $fv ? date('d/m/Y', strtotime($fv)) : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="7" style="text-align:center;padding:20px;color:#94a3b8;">Sin registros</td>
                        </tr><?php endif; ?>
                </tbody>
            </table>

        <?php elseif ($tipo === 'tambo_egresos'): ?>
            <?php
            $totalARS = array_sum(array_map(fn($r) => $r['moneda'] === 'ARS' ? (float) $r['monto'] : 0, $rows));
            $totalUSD = array_sum(array_map(fn($r) => $r['moneda'] === 'USD' ? (float) $r['monto'] : 0, $rows));
            ?>
            <div class="summary-row">
                <div class="summary-box">
                    <div class="label">Total Registros</div>
                    <div class="value"><?= count($rows) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Total ARS</div>
                    <div class="value danger">$<?= number_format($totalARS, 0, ',', '.') ?></div>
                </div>
                <?php if ($totalUSD > 0): ?>
                <div class="summary-box">
                    <div class="label">Total USD</div>
                    <div class="value danger">U$S <?= number_format($totalUSD, 2) ?></div>
                </div>
                <?php endif; ?>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Categoría</th>
                        <th>Detalle (Sub/Concepto)</th>
                        <th>Cantidad</th>
                        <th>Precio Unit.</th>
                        <th>Monto</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><?= date('d/m/Y', strtotime($r['fecha'])) ?></td>
                            <td><span class="badge badge-blue"><?= htmlspecialchars($r['categoria']) ?></span></td>
                            <td>
                                <b><?= htmlspecialchars($r['subcategoria'] ?? '—') ?></b><br>
                                <small style="color:#64748b;"><?= htmlspecialchars($r['concepto'] ?? '—') ?></small>
                            </td>
                            <td><?= $r['cantidad'] ? number_format((float) $r['cantidad'], 2) . ' ' . $r['unidad'] : '—' ?></td>
                            <td><?= $r['precio_unitario'] ? ($r['moneda']==='USD'?'U$S ':'$').number_format((float) $r['precio_unitario'], 2) : '—' ?></td>
                            <td style="font-weight:700;color:<?= $r['moneda']==='USD' ? '#92400e' : '#dc2626' ?>;">
                                -<?= $r['moneda']==='USD' ? 'U$S ' : '$' ?><?= number_format((float) $r['monto'], 2) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="6" style="text-align:center;padding:20px;color:#94a3b8;">Sin registros</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>

        <?php elseif ($tipo === 'dashboard'): ?>
            <?php /* Igual que el panel (index.php): arriba los totales, abajo los
                     mismos por ha, y el rinde de indiferencia promedio aparte. Si el
                     panel cambia, esto tiene que cambiar con él. */
            $margen_pos  = ($dash_stats['margen_neto'] ?? 0) >= 0;
            $costo_total = (float)$dash_stats['costos_directos'] + (float)$dash_stats['costos_alquiler'];
            $ha          = (float)$dash_stats['hectareas'];
            $por_ha      = fn($v): string => $ha > 0 ? $plata($v / $ha, 0) . ' <span style="font-size:11px;">/ha</span>' : '—';
            $ha_txt      = number_format($ha, 1, ',', '.');
            $pe_prom     = (float)$dash_stats['punto_equilibrio_kg_ha'];
            $pe_min      = $dash_pe ? min($dash_pe) : 0;
            $pe_max      = $dash_pe ? max($dash_pe) : 0; ?>
            <div class="summary-row">
                <div class="summary-box">
                    <div class="label">Ingresos Brutos</div>
                    <div class="value"><?= $plata($dash_stats['ingresos'], 2) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Costo Total</div>
                    <div class="value"><?= $plata($costo_total, 2) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Margen Neto</div>
                    <div class="value <?= $margen_pos ? 'success' : 'danger' ?>"><?= $plata($dash_stats['margen_neto'], 2) ?></div>
                </div>
            </div>
            <div class="summary-row">
                <div class="summary-box">
                    <div class="label">Ingresos Brutos / ha</div>
                    <div class="value"><?= $por_ha($dash_stats['ingresos']) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Costo Total / ha</div>
                    <div class="value"><?= $por_ha($costo_total) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Margen Neto / ha</div>
                    <div class="value <?= $margen_pos ? 'success' : 'danger' ?>"><?= $por_ha($dash_stats['margen_neto']) ?></div>
                </div>
            </div>
            <div style="margin:-10px 0 24px; font-size:11px; color:#64748b;">
                Sobre <?= $ha_txt ?> ha.
                <span style="display:inline-block; margin-left:8px; padding:4px 10px; border-radius:999px; background:#2f7d4f; color:#fff; font-weight:700;">
                    Rinde de indiferencia:
                    <?= $pe_prom > 0 ? number_format($pe_prom, 0, ',', '.') . ' kg/ha' : '— (requiere ventas)' ?>
                </span>
                <?php if ($dash_pe && round($pe_min) !== round($pe_max)): ?>
                    <span style="margin-left:6px;">
                        Según el lote, de <?= number_format($pe_min, 0, ',', '.') ?> (<?= htmlspecialchars(array_search($pe_min, $dash_pe)) ?>)
                        a <?= number_format($pe_max, 0, ',', '.') ?> kg/ha (<?= htmlspecialchars(array_search($pe_max, $dash_pe)) ?>).
                    </span>
                <?php endif; ?>
            </div>

            <?php /* Los dos gráficos del panel. Sólo se dibujan si hay algo que
                     mostrar: un anillo vacío o un eje sin barras ocupan lugar y no
                     dicen nada, y en papel eso se nota más que en pantalla. */
            $dona = svg_dona([
                'Labores'   => $dash_labores,
                'Insumos'   => $dash_insumos,
                'Alquiler'  => (float)$dash_stats['costos_alquiler'],
            ]);
            /* Margen por ha por lote, igual que el panel: un lote con dos cultivos
               suma los dos y cuenta sus ha una vez; sin ha, no entra. */
            $mh = []; $mh_sin = [];
            foreach ($dash_cultivos as $d) {
                foreach ($d['lotes'] as $l) {
                    $k = $l['nombre'];
                    $mh[$k] ??= ['lote' => $k, 'ing' => 0, 'cos' => 0, 'ha' => 0];
                    $mh[$k]['ing'] += (float)$l['ingreso'];
                    $mh[$k]['cos'] += (float)$l['costo_dir'] + (float)$l['alquiler'];
                    $mh[$k]['ha']   = max($mh[$k]['ha'], (float)$l['sup']);
                }
            }
            $mh_filas = [];
            foreach ($mh as $f) {
                if ($f['ha'] <= 0) { $mh_sin[] = $f['lote']; continue; }
                $mh_filas[] = ['lote' => $f['lote'], 'ha' => $f['ha'], 'margen' => ($f['ing'] - $f['cos']) / $f['ha'],
                               'mueve' => $f['ing'] != 0 || $f['cos'] != 0];
            }
            usort($mh_filas, fn($a, $b) => $b['margen'] <=> $a['margen']);
            $barras = array_filter(array_column($mh_filas, 'mueve'))
                ? svg_margen_ha($mh_filas, $ha > 0 ? (float)$dash_stats['margen_neto'] / $ha : null, $sim)
                : '';
            ?>
            <?php if ($dona || $barras): ?>
            <div class="graficos">
                <?php if ($dona): ?>
                <div class="grafico">
                    <div class="grafico-titulo">Composición del costo</div>
                    <?= $dona ?>
                    <div class="leyenda">
                        <span><i style="background:#348f4f"></i>Labores <?= $plata($dash_labores, 0) ?></span>
                        <span><i style="background:#3284d0"></i>Insumos <?= $plata($dash_insumos, 0) ?></span>
                        <span><i style="background:#b13b92"></i>Alquiler <?= $plata($dash_stats['costos_alquiler'], 0) ?></span>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($barras): ?>
                <div class="grafico grafico-ancho">
                    <div class="grafico-titulo">Margen por hectárea, lote por lote</div>
                    <?= $barras ?>
                    <div class="leyenda">
                        Ingresos menos costos (con alquiler), dividido las ha de cada lote.
                        <?php if ($mh_sin): ?> Sin superficie cargada, no entran: <?= htmlspecialchars(implode(', ', $mh_sin)) ?>.<?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <h2 style="font-size:14px; color:#0f172a; margin:18px 0 8px;">Desglose de Costos</h2>
            <div class="summary-row">
                <div class="summary-box">
                    <div class="label">Labores (Mano de Obra)</div>
                    <div class="value danger"><?= $plata($dash_labores, 2) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Insumos</div>
                    <div class="value danger"><?= $plata($dash_insumos, 2) ?></div>
                </div>
                <div class="summary-box">
                    <div class="label">Alquileres</div>
                    <div class="value danger"><?= $plata($dash_stats['costos_alquiler'], 2) ?></div>
                </div>
            </div>

            <?php if ($dash_barras): ?>
            <h2 style="font-size:14px; color:#0f172a; margin:18px 0 8px;">Lote por lote</h2>
            <div class="lotes-pdf">
                <?php foreach ($dash_barras as $nombre => $f):
                    $sup = $f['sup'] > 0 ? $f['sup'] : 0;
                    $mha = $sup > 0 ? $f['margen'] / $sup : 0;
                    $roi = $f['costo'] > 0 ? $f['margen'] / $f['costo'] * 100 : 0;
                ?>
                <div class="lote-pdf">
                    <div class="lote-pdf-cab">
                        <strong><?= htmlspecialchars($nombre) ?></strong>
                        <span><?= number_format($sup, 1, ',', '.') ?> ha</span>
                    </div>
                    <div class="lote-pdf-margen <?= $f['margen'] >= 0 ? 'success' : 'danger' ?>">
                        <?= $plata($mha, 0) ?> <span>/ha de margen</span>
                    </div>
                    <table class="lote-pdf-det">
                        <tr><td>Ingresos</td><td><?= $plata($sup > 0 ? $f['ingreso'] / $sup : 0, 0) ?> /ha</td></tr>
                        <tr><td>Labores</td><td><?= $plata($sup > 0 ? $f['labores'] / $sup : 0, 0) ?> /ha</td></tr>
                        <tr><td>Insumos</td><td><?= $plata($sup > 0 ? $f['insumos'] / $sup : 0, 0) ?> /ha</td></tr>
                        <tr><td>Alquiler</td><td><?= $plata($sup > 0 ? $f['alquiler'] / $sup : 0, 0) ?> /ha</td></tr>
                        <tr><td>Retorno</td><td><?= number_format($roi, 1, ',', '.') ?>%</td></tr>
                        <?php if (isset($dash_pe[$nombre])): ?>
                        <tr><td>Indiferencia</td><td><?= number_format($dash_pe[$nombre], 0, ',', '.') ?> kg/ha</td></tr>
                        <?php endif; ?>
                    </table>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <h2 style="font-size:14px; color:#0f172a; margin:18px 0 8px;">Detalle por Cultivo y Lote</h2>
            <table>
                <thead>
                    <tr>
                        <th>Cultivo</th>
                        <th>Lote</th>
                        <th>Sup. (ha)</th>
                        <th>Ingreso/ha</th>
                        <th>Costo Dir./ha</th>
                        <th>Alquiler/ha</th>
                        <th>Margen/ha</th>
                        <th>Rinde Indif.</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $hay_filas = false; foreach ($dash_cultivos as $especie => $d): ?>
                        <?php foreach ($d['lotes'] as $l):
                            $hay_filas = true;
                            // Las cuentas viven en includes/rentabilidad.php: las comparte
                            // con el reporte Excel para que los dos den siempre lo mismo.
                            $calc = rentabilidad_lote($l);
                            $sup         = $calc['sup'];
                            $ingreso_ha  = $calc['ingreso_ha'];
                            $costo_ha    = $calc['costo_ha'];
                            $alquiler_ha = $calc['alquiler_ha'];
                            $margen_ha   = $calc['margen_ha'];
                            $pe_kg_ha    = $calc['rinde_indiferencia_ha'];
                        ?>
                        <tr>
                            <td><span class="badge badge-green"><?= htmlspecialchars($especie) ?></span></td>
                            <td style="font-weight:600;"><?= htmlspecialchars($l['nombre']) ?></td>
                            <td><?= number_format($sup, 1, ',', '.') ?></td>
                            <td style="color:#10b981; font-weight:600;"><?= $plata($ingreso_ha, 0) ?></td>
                            <td style="color:#dc2626;">-<?= $plata($costo_ha, 0) ?></td>
                            <td style="color:#dc2626;">-<?= $plata($alquiler_ha, 0) ?></td>
                            <td style="font-weight:700; color:<?= $margen_ha >= 0 ? '#10b981' : '#dc2626' ?>;"><?= $plata($margen_ha, 0) ?></td>
                            <td style="color:#d97706;"><?= number_format($pe_kg_ha, 0, ',', '.') ?> kg/ha</td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <?php if (!$hay_filas): ?>
                        <tr>
                            <td colspan="8" style="text-align:center;padding:20px;color:#94a3b8;">Sin datos para esta campaña</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>

        <?php else: ?>
            <p style="color:#dc2626; padding:20px;">Tipo de reporte no reconocido.</p>
        <?php endif; ?>

    </div>

    <?= $firma ? firma_html($firma) : '' ?>

    <div class="footer-pdf">
        <span>AgroPlanner &bull; Generado automáticamente el <?= $fechaGen ?></span>
        <span><?= $tipo === 'dashboard' ? 'Lotes incluidos' : 'Total de registros' ?>: <?= $reg_count ?? count($rows) ?></span>
    </div>

    <div class="cafra-bar">
        <a href="https://cafra.site" target="_blank">
            Reporte generado por <strong>Cafra</strong> &bull; cafra.site
        </a>
        <span>Visitá cafra.site para más información</span>
    </div>

</body>

</html>
