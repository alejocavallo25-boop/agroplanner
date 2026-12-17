<?php
require_once 'config/auth.php';
require_agricultura();
require_once 'config/database.php';
require_once 'includes/cultivos.php';
// Cómo se guarda, se edita y se borra un gasto: una sola versión, en includes/carga_lotes.php.
require_once 'includes/carga_lotes.php';
require_once 'includes/exportar.php';
// Muestra los importes en pesos o en dólares; no cambia nada de lo guardado.
require_once 'includes/moneda.php';
$usuario_id = $_SESSION['usuario_id'];
$page_title = 'Registro de Costos y Labores';

validate_csrf();

/* A dónde volver después de guardar o borrar: a la misma lista, con los mismos
   filtros y la misma página. Antes volvía a operaciones.php pelado y el
   productor que venía cargando gastos de un lote tenía que volver a filtrar
   después de cada uno. Sólo se aceptan los parámetros de la lista. */
function ops_volver(): string
{
    parse_str((string)($_POST['volver'] ?? ''), $q);
    $q = array_intersect_key($q, array_flip(['grupo', 'lote_id', 'campania', 'q', 'page']));
    $q = array_filter(array_map(fn($v) => is_scalar($v) ? (string)$v : '', $q), fn($v) => $v !== '');
    return 'operaciones.php' . ($q ? '?' . http_build_query($q) : '');
}
$con_observaciones = operaciones_tiene_columna($pdo, 'observaciones');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    /* Un mismo formulario no se guarda dos veces. Con señal lenta, el productor
       apretaba Guardar de nuevo y quedaba el gasto duplicado. Cada apertura del
       formulario lleva un envio_id; se anota al guardar bien. Los pedidos de una
       misma sesión se atienden de a uno (la sesión queda trabada mientras corre
       el primero), así que el segundo ya encuentra el número anotado. */
    $envio_id = preg_replace('/[^a-z0-9]/i', '', (string)($_POST['envio_id'] ?? ''));
    if ($_POST['action'] === 'add' && $envio_id !== ''
        && in_array($envio_id, $_SESSION['ops_envios'] ?? [], true)) {
        set_flash('success', 'Gasto guardado.');   // ya lo guardó el primer envío
        header('Location: ' . ops_volver()); exit;
    }

    // ─── Shared logic: parse cultivo info (solo para add/edit) ───────────────
    $lote_id     = $_POST['lote_id'] ?? null;
    $cultivo_info = !empty($_POST['form_cultivo']) ? $_POST['form_cultivo'] : null;
    $grupo      = $_POST['grupo_gasto'] ?? 'otros';
    $grupo_desc = null;
    $tipo_comp  = $_POST['tipo_componente'] ?? 'labor';
    $fecha      = $_POST['fecha'] ?? date('Y-m-d');
    $proveedor = null;
    $precio_u = 0;
    $cargas = null;
    $tipo_comp_db = ($tipo_comp === 'insumo') ? 'multi_insumo' : $tipo_comp;
    // La moneda en que se pagó. No se convierte al guardar: se convierte al mirar.
    $moneda = (($_POST['moneda'] ?? 'USD') === 'ARS') ? 'ARS' : 'USD';
    // Observaciones libres del gasto (texto del productor). Sólo si la base ya tiene la columna.
    $observaciones = $con_observaciones ? (mb_substr(trim((string)($_POST['observaciones'] ?? '')), 0, 1000) ?: null) : null;
    $con_labor   = ($tipo_comp === 'labor' || $tipo_comp === 'receta_labor');
    $con_insumos = ($tipo_comp === 'insumo' || $tipo_comp === 'receta_labor');

    /* Un gasto puede ir a varios lotes a la vez ("multilote"). Se guarda UNA
       operación por lote, todas en la misma transacción: así cada fila sigue
       teniendo un solo lote_id y el panel, los reportes, el chat y la
       rentabilidad por lote no se enteran de nada. El reparto es por hectáreas:
       el precio/ha y la dosis/ha son los mismos en todos los lotes. */
    $destinos  = [];  // lote_id, sup, ha, cant_ha, cultivo_info → luego campania, cultivo, cultivo_id, costo_total
    $filas_ins = [];  // insumos ya pasados a cant/ha: real_ins_id, real_nom, c, p

    if ($_POST['action'] === 'add' || $_POST['action'] === 'edit') {
        $grupo_desc = ($grupo === 'otros' && !empty($_POST['grupo_descripcion'])) ? trim($_POST['grupo_descripcion']) : null;
        $modo_calculo = $_POST['modo_calculo'] ?? 'ha';

        // Superficie del lote. Filtra por usuario: un lote_id ajeno da 0 y se descarta.
        $stmtSup = $pdo->prepare("SELECT superficie FROM lotes WHERE id = ? AND usuario_id = ?");
        $superficie = function ($id) use ($stmtSup, $usuario_id) {
            $stmtSup->execute([(int)$id, $usuario_id]);
            return (float)($stmtSup->fetchColumn() ?: 0);
        };

        // Los campos del multilote van con el id del lote como clave (multi_ha[12]):
        // un checkbox sin tildar no se envía, y con índices sueltos las ha y los
        // cultivos quedarían corridos respecto de los lotes.
        if ($_POST['action'] === 'add' && !empty($_POST['multi_lote']) && is_array($_POST['multi_lote'])) {
            foreach (array_keys($_POST['multi_lote']) as $mid) {
                $mid = (int)$mid;
                $sup = $superficie($mid);
                if ($mid <= 0 || $sup <= 0 || isset($destinos[$mid])) continue;
                $ha = (float)($_POST['multi_ha'][$mid] ?? 0);
                if ($ha <= 0) $ha = $sup;
                $destinos[$mid] = [
                    'lote_id' => $mid, 'sup' => $sup, 'ha' => $ha,
                    // La labor se cobra por las ha de este lote, también en una receta.
                    'cant_ha' => operacion_ha_labor($tipo_comp, $sup, $ha),
                    'cultivo_info' => $_POST['multi_cultivo'][$mid] ?? '',
                ];
            }
            // Las cargas son de una aplicación en un lote: repartidas no significan nada.
            $_POST['cargas'] = '';
        } else {
            $sup = $superficie($lote_id);
            if ($sup > 0) {
                // Hectáreas declaradas en este gasto para los insumos (default = superficie del lote).
                $ha = (isset($_POST['hectareas_insumo']) && $_POST['hectareas_insumo'] !== '') ? (float)$_POST['hectareas_insumo'] : $sup;
                if ($ha <= 0) $ha = $sup;
                $destinos[] = [
                    'lote_id' => (int)$lote_id, 'sup' => $sup, 'ha' => $ha,
                    'cant_ha' => (float)($_POST['cantidad_ha'] ?? 0),
                    'cultivo_info' => $cultivo_info,
                ];
            }
        }
        if (!$destinos) {
            set_flash('error', 'No se guardó nada: elegí al menos un lote con superficie cargada.');
            header('Location: ' . ops_volver()); exit;
        }

        // En modo "Cant. Total" la cantidad ingresada es el total del gasto (no por ha):
        // se divide por las hectáreas para pasarla a cantidad/ha, igual que el preview JS.
        // Debe usar las MISMAS hectáreas con las que luego se multiplica, para que se cancelen:
        // con varios lotes, la suma de las ha de todos.
        /* "Otros" con monto total: la labor viene como monto total y cada insumo
           con cantidad total y monto total. Se pasa a cant/ha y precio unitario. */
        $otros_total = ($grupo === 'otros' && ($_POST['modo_precio_labor'] ?? 'ha') === 'total');
        if ($otros_total) $modo_calculo = 'total';
        $ha_total = array_sum(array_column($destinos, 'ha'));
        $factor_division = ($modo_calculo === 'total' && $ha_total > 0) ? $ha_total : 1;

        if ($con_labor) {
            $precio_u  = (float)($_POST['precio_unitario'] ?? 0);
            $proveedor = $_POST['proveedor_servicio'] ?? '';
            /* Sólo en "Otros": el productor puede poner el monto total (la luz,
               un flete) y lo dividimos por las ha de la labor de todos los
               lotes. Se guarda como precio/ha, igual que cualquier labor. */
            if ($otros_total) {
                $ha_labor = array_sum(array_column($destinos, 'cant_ha'));
                if ($ha_labor <= 0) {
                    set_flash('error', 'No se guardó: para repartir el monto total hacen falta las hectáreas.');
                    header('Location: ' . ops_volver()); exit;
                }
                $precio_u = $precio_u / $ha_labor;
            }
            if ($tipo_comp === 'receta_labor') {
                $cargas = !empty($_POST['cargas']) ? (int)$_POST['cargas'] : null;
            }
        }

        if ($con_insumos && isset($_POST['insumo_id']) && is_array($_POST['insumo_id'])) {
            for ($i = 0; $i < count($_POST['insumo_id']); $i++) {
                $ins_id = $_POST['insumo_id'][$i];
                $nom_lib= $_POST['nombre_libre_ins'][$i] ?? '';
                if (!$ins_id && trim($nom_lib) === '') continue; // Fila vacía

                $cant = (float)$_POST['cantidad_ha_ins'][$i];
                $p    = (float)$_POST['precio_unitario_ins'][$i];
                if ($otros_total) {
                    // Lo cargado es el monto total del insumo: precio unitario = monto / cantidad.
                    if ($cant <= 0) {
                        set_flash('error', 'No se guardó: con monto total, cada insumo necesita su cantidad total.');
                        header('Location: ' . ops_volver()); exit;
                    }
                    $p = $p / $cant;
                }
                $filas_ins[] = [
                    'real_ins_id' => ($ins_id && $ins_id !== 'manual') ? $ins_id : null,
                    'real_nom'    => ($ins_id === 'manual') ? trim($nom_lib) : null,
                    'c' => $cant / $factor_division, // modo "total" → pasa a cant/ha
                    'p' => $p,
                ];
            }
        }

        foreach ($destinos as &$d) {
            $d['campania'] = $d['cultivo'] = null;
            if ($d['cultivo_info']) {
                $partes = explode(' | ', $d['cultivo_info']);
                if (count($partes) === 2) { $d['campania'] = trim($partes[0]); $d['cultivo'] = trim($partes[1]); }
                else                      { $d['cultivo'] = trim($d['cultivo_info']); }
            }
        }
        unset($d);

        /* Todo gasto va imputado a un lote Y a una campaña: un gasto sin campaña
           no entra en el margen de ninguna y el productor no lo encuentra al
           filtrar. El formulario ya lo pide; esto es por si llega igual. */
        $sin_campania = array_filter($destinos, fn($d) => (string)$d['campania'] === '');
        if ($sin_campania) {
            $nombres = $pdo->prepare("SELECT nombre FROM lotes WHERE id = ? AND usuario_id = ?");
            $lista = array_map(function ($d) use ($nombres, $usuario_id) {
                $nombres->execute([$d['lote_id'], $usuario_id]);
                return $nombres->fetchColumn() ?: ('lote ' . $d['lote_id']);
            }, $sin_campania);
            set_flash('error', 'No se guardó: elegí la campaña de ' . implode(', ', $lista)
                . '. Si el lote no tiene ninguna, asignásela primero en Lotes.');
            header('Location: ' . ops_volver()); exit;
        }

        foreach ($destinos as &$d) {
            // Cultivo canónico (find-or-create). El texto se sigue guardando como snapshot.
            $d['cultivo_id'] = cultivo_resolve($pdo, $usuario_id, $d['lote_id'], $d['cultivo'], $d['campania']);
            if (!$con_labor) $d['cant_ha'] = 0;
            $d['hectareas_db'] = $con_insumos ? $d['ha'] : null;

            // La misma cuenta que usa operacion_insertar(): una sola versión (ver includes/carga_lotes.php).
            $d['costo_total'] = operacion_costo($tipo_comp, $precio_u, $d['cant_ha'], $filas_ins, $d['ha']);
        }
        unset($d);
    }

    // Insumos en el formato de includes/carga_lotes.php.
    $insumos_op = array_map(fn($f) => ['id' => $f['real_ins_id'], 'nombre' => $f['real_nom'], 'c' => $f['c'], 'p' => $f['p']], $filas_ins);

    $pdo->beginTransaction();
    try {
        if ($_POST['action'] === 'add') {
            $op = [
                'grupo' => $grupo, 'grupo_desc' => $grupo_desc, 'tipo' => $tipo_comp,
                'proveedor' => $proveedor, 'precio' => $precio_u, 'moneda' => $moneda, 'cargas' => $cargas,
                // Repartido en varios lotes: los gastos quedan agrupados para editarlos juntos.
                'carga_id' => count($destinos) > 1 ? carga_nuevo_id() : null,
                'observaciones' => $observaciones,
            ];
            foreach ($destinos as $d) {
                operacion_insertar($pdo, $usuario_id, $op, [
                    'lote_id' => $d['lote_id'], 'cultivo_id' => $d['cultivo_id'],
                    'campania' => $d['campania'], 'cultivo' => $d['cultivo'], 'fecha' => $fecha,
                    'ha_labor' => $d['cant_ha'], 'ha' => $d['ha'], 'insumos' => $insumos_op,
                ]);
            }
            $n = count($destinos);
            set_flash('success', $n > 1 ? "Gasto guardado en $n lotes." : 'Gasto guardado.');

        } elseif ($_POST['action'] === 'edit') {
            $id = (int)$_POST['id'];
            $d  = reset($destinos); // la edición es siempre de un solo lote

            // Sin esto, un id ajeno borraba y reemplazaba los insumos de otra cuenta.
            if (!operacion_devolver_stock($pdo, $usuario_id, $id)) {
                throw new Exception("Operación $id inexistente o de otro usuario.");
            }

            // Borrar hijos
            $pdo->prepare("DELETE FROM operacion_insumos WHERE operacion_id = ?")->execute([$id]);

            // Actualizar padre
            $stmt = $pdo->prepare("UPDATE operaciones SET lote_id=?, cultivo_id=?, grupo_gasto=?, grupo_descripcion=?, tipo_componente=?, insumo_id=NULL, proveedor_servicio=?, cantidad_ha=?, precio_unitario=?, costo_total=?, moneda=?, fecha=?, campania_operacion=?, cultivo_operacion=?, cargas=?, hectareas=? WHERE id=? AND usuario_id=?");
            $stmt->execute([$d['lote_id'], $d['cultivo_id'], $grupo, $grupo_desc, $tipo_comp_db, $proveedor, $d['cant_ha'], $precio_u, $d['costo_total'], $moneda, $fecha, $d['campania'], $d['cultivo'], $cargas, $d['hectareas_db'], $id, $usuario_id]);
            if ($con_observaciones) {
                $pdo->prepare("UPDATE operaciones SET observaciones = ? WHERE id = ? AND usuario_id = ?")
                    ->execute([$observaciones, $id, $usuario_id]);
            }

            // Insertar hijos nuevos
            if ($con_insumos) operacion_guardar_insumos($pdo, $usuario_id, $id, $insumos_op, $d['ha']);
            set_flash('success', 'Cambios guardados.');

        } elseif ($_POST['action'] === 'delete') {
            if (operacion_borrar($pdo, $usuario_id, (int)$_POST['id'])) set_flash('success', 'Gasto eliminado.');

        } elseif ($_POST['action'] === 'delete_carga') {
            // Todos los gastos de una carga en varios lotes, devolviendo el stock de cada uno.
            $carga = (string)($_POST['carga_id'] ?? '');
            $ids = [];
            if (carga_id_valido($carga) && carga_columna_existe($pdo)) {
                $st = $pdo->prepare("SELECT id FROM operaciones WHERE usuario_id = ? AND carga_id = ?");
                $st->execute([$usuario_id, $carga]);
                $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            }
            foreach ($ids as $id) operacion_borrar($pdo, $usuario_id, (int)$id);
            set_flash('success', 'Se borró la carga: ' . count($ids) . ' gastos, con su stock devuelto.');
        }
        $pdo->commit();
        if ($_POST['action'] === 'add' && $envio_id !== '') {
            $_SESSION['ops_envios'] = array_slice(array_merge($_SESSION['ops_envios'] ?? [], [$envio_id]), -30);
        }
        header('Location: ' . ops_volver()); exit;
    } catch (Exception $e) {
        $pdo->rollBack();

        /* Antes acá había un die() con el mensaje crudo de la excepción: pantalla
           en blanco, un error de SQL que el productor no puede interpretar, y el
           formulario perdido.

           Es especialmente malo en el borrado, que restaura stock de insumos: al
           ver un error sin explicación uno no sabe si el stock volvió o no. Por
           eso el mensaje dice explícitamente que no quedó nada a medias — que es
           verdad, porque el rollBack() de arriba deshace la transacción entera.

           El detalle técnico va al log, donde sirve; a la pantalla va lo que el
           productor necesita saber para decidir qué hacer. */
        error_log('[operaciones] ' . $_POST['action'] . ' falló: ' . $e->getMessage());

        $accion = $_POST['action'] ?? '';
        $que = $accion === 'delete' ? 'eliminar la operación'
             : ($accion === 'delete_carga' ? 'borrar la carga'
             : ($accion === 'edit' ? 'guardar los cambios' : 'registrar el gasto'));

        set_flash('error', 'No se pudo ' . $que . '. No quedó nada a medias: '
                         . 'la operación se deshizo completa y el stock quedó como estaba. '
                         . 'Probá de nuevo; si vuelve a pasar, avisanos.');
        header('Location: ' . ops_volver()); exit;
    }
}

// ─── Data para formulario ─────────────────────────────────────────────────
$stmt = $pdo->prepare("SELECT id, nombre, superficie, campania, cultivo_actual FROM lotes WHERE usuario_id = ? ORDER BY nombre");
$stmt->execute([$usuario_id]);
$lotes = $stmt->fetchAll();
$lotes_json = json_encode($lotes);

$stmt = $pdo->prepare("SELECT lote_id, ciclo as campania, nombre as cultivo FROM cultivos WHERE usuario_id = ? ORDER BY ciclo DESC");
$stmt->execute([$usuario_id]);
$cultivos_adicionales = $stmt->fetchAll(PDO::FETCH_ASSOC);
$cultivos_json = json_encode($cultivos_adicionales);


$stmt = $pdo->prepare("SELECT id, nombre, tipo_insumo, unidad_medida, stock_actual, precio_estimado_usd FROM insumos WHERE usuario_id = ? AND estado = 'activo' ORDER BY nombre");
$stmt->execute([$usuario_id]);
$insumos = $stmt->fetchAll();
$insumos_json = json_encode($insumos);

// ─── Listado de operaciones con Paginación ────────────────────────────────
$limit = 30;
$page  = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
$offset = ($page - 1) * $limit;

// 2. Obtener campañas únicas registradas en operaciones para el filtro
$stmtCamp = $pdo->prepare("SELECT DISTINCT campania_operacion FROM operaciones WHERE usuario_id = ? AND campania_operacion IS NOT NULL AND campania_operacion != '' ORDER BY campania_operacion DESC");
$stmtCamp->execute([$usuario_id]);
$campanias_disponibles = $stmtCamp->fetchAll(PDO::FETCH_COLUMN);

// Filtros desde GET
$f_grupo = $_GET['grupo'] ?? 'todos';
/* Lotes: uno o varios, separados por coma (?lote_id=3,7,12). "todos" o vacío = sin filtro.
   Un solo número sigue andando igual que antes, así los enlaces viejos no se rompen. */
$f_lotes = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['lote_id'] ?? ''))))));
$f_lote  = $f_lotes ? implode(',', $f_lotes) : 'todos';
$f_camp  = $_GET['campania'] ?? 'todos';
$q       = trim($_GET['q'] ?? '');

$where = "WHERE o.usuario_id = ?";
$params = [$usuario_id];

if ($f_grupo !== 'todos') {
    $where .= " AND o.grupo_gasto = ?";
    $params[] = $f_grupo;
}
if ($f_lotes) {
    $where .= " AND o.lote_id IN (" . implode(',', array_fill(0, count($f_lotes), '?')) . ")";
    $params = array_merge($params, $f_lotes);
}
if ($f_camp !== 'todos') {
    $where .= " AND o.campania_operacion = ?";
    $params[] = $f_camp;
}
// Búsqueda universal: matchea cualquier campo de texto/numérico de la operación
// y de las tablas relacionadas (lote, cultivo, insumos) vía subconsultas EXISTS,
// para que funcione también en los COUNT/stats que no tienen JOINs.
if ($q !== '') {
    $like = '%' . $q . '%';
    $where .= " AND (
        o.proveedor_servicio LIKE ?
        OR o.grupo_descripcion LIKE ?
        OR o.grupo_gasto LIKE ?
        OR o.cultivo_operacion LIKE ?
        OR o.campania_operacion LIKE ?
        OR CAST(o.costo_total AS CHAR) LIKE ?
        OR CAST(o.cantidad_ha AS CHAR) LIKE ?
        OR CAST(o.precio_unitario AS CHAR) LIKE ?
        OR DATE_FORMAT(o.fecha, '%d/%m/%Y') LIKE ?
        OR EXISTS (SELECT 1 FROM lotes l2 WHERE l2.id = o.lote_id AND l2.nombre LIKE ?)
        OR EXISTS (SELECT 1 FROM cultivos c2 WHERE c2.id = o.cultivo_id AND c2.nombre LIKE ?)
        OR EXISTS (SELECT 1 FROM insumos i2 WHERE i2.id = o.insumo_id AND i2.nombre LIKE ?)
        OR EXISTS (SELECT 1 FROM operacion_insumos oi2 LEFT JOIN insumos i3 ON oi2.insumo_id = i3.id
                   WHERE oi2.operacion_id = o.id AND (i3.nombre LIKE ? OR oi2.nombre_libre LIKE ?))"
        . ($con_observaciones ? "\n        OR o.observaciones LIKE ?" : '') . "
    )";
    for ($k = 0; $k < ($con_observaciones ? 15 : 14); $k++) $params[] = $like;
}
// Los filtros de la lista, para la paginación y para volver a ellos después de guardar.
$qs_filtros = http_build_query(array_filter([
    'grupo' => $f_grupo !== 'todos' ? $f_grupo : null,
    'lote_id' => $f_lotes ? $f_lote : null,
    'campania' => $f_camp !== 'todos' ? $f_camp : null,
    'q' => $q !== '' ? $q : null,
]));
$qs_volver = $qs_filtros . ($page > 1 ? ($qs_filtros ? '&' : '') . 'page=' . $page : '');

// 1. Contar total para paginación
$stmtCount = $pdo->prepare("SELECT COUNT(*) FROM operaciones o $where");
$stmtCount->execute($params);
$total_rows = (int)$stmtCount->fetchColumn();
$total_pages = ceil($total_rows / $limit);

// 2. Obtener registros paginados
$stmt = $pdo->prepare("
    SELECT o.*, l.nombre as lote_nombre,
           COALESCE(c.nombre, o.cultivo_operacion) as cultivo_nombre,
           o.campania_operacion, o.grupo_descripcion,
           i.nombre as insumo_nombre, i.unidad_medida
    FROM operaciones o
    JOIN lotes l ON o.lote_id = l.id
    LEFT JOIN cultivos c ON o.cultivo_id = c.id
    LEFT JOIN insumos i ON o.insumo_id = i.id
    $where
    ORDER BY o.fecha DESC
    LIMIT $limit OFFSET $offset
");
$stmt->execute($params);
$operaciones = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* 3. Totales por grupo (KPIs) — respetando filtros pero sin paginación.
   Se agrupa también por mes porque cada mes tiene su propia cotización: sumar
   primero y convertir después aplanaría gastos de meses distintos con un solo
   tipo de cambio, que es justo lo que el botón de moneda viene a evitar. */
$stmtStats = $pdo->prepare("
    SELECT o.grupo_gasto, o.moneda, DATE_FORMAT(o.fecha, '%Y-%m-01') AS mes,
           SUM(o.costo_total) as total
    FROM operaciones o
    $where
    GROUP BY o.grupo_gasto, o.moneda, DATE_FORMAT(o.fecha, '%Y-%m-01')
");
$stmtStats->execute($params);
$stats_raw = $stmtStats->fetchAll(PDO::FETCH_ASSOC);

$totales_grupo = ['siembra'=>0,'cosecha'=>0,'pulverizacion'=>0,'fertilizacion'=>0,'otros'=>0,'total'=>0];
foreach ($stats_raw as $s) {
    $g = $s['grupo_gasto'];
    $c = moneda_convertir($pdo, $usuario_id, $s['total'], $s['moneda'], $s['mes']);
    if (isset($totales_grupo[$g])) $totales_grupo[$g] += $c;
    else $totales_grupo['otros'] += $c;
    $totales_grupo['total'] += $c;
}

$op_ids = array_column($operaciones, 'id');
$hijos_por_op = [];
if (!empty($op_ids)) {
    $in = str_repeat('?,', count($op_ids) - 1) . '?';
    $stmtHijos = $pdo->prepare("
        SELECT oi.*, i.nombre, i.unidad_medida 
        FROM operacion_insumos oi
        LEFT JOIN insumos i ON oi.insumo_id = i.id
        WHERE oi.operacion_id IN ($in)
    ");
    $stmtHijos->execute($op_ids);
    foreach ($stmtHijos->fetchAll(PDO::FETCH_ASSOC) as $h) {
        $hijos_por_op[$h['operacion_id']][] = $h;
    }
}
foreach ($operaciones as &$op) {
    $op['hijos_insumos'] = $hijos_por_op[$op['id']] ?? [];
}
unset($op);

// Cuántos lotes tiene cada carga de las que se ven, para ofrecer editarla entera.
$lotes_por_carga = [];
$cargas_vistas = array_values(array_unique(array_filter(array_column($operaciones, 'carga_id'))));
if ($cargas_vistas) {
    $in = implode(',', array_fill(0, count($cargas_vistas), '?'));
    $st = $pdo->prepare("SELECT carga_id, COUNT(*) FROM operaciones WHERE usuario_id = ? AND carga_id IN ($in) GROUP BY carga_id");
    $st->execute(array_merge([$usuario_id], $cargas_vistas));
    $lotes_por_carga = $st->fetchAll(PDO::FETCH_KEY_PAIR);
}

// (Totales ya calculados vía SQL)
require_once 'includes/header.php';

// Helper: label del grupo
function labelGrupo($op) {
    if ($op['grupo_gasto'] === 'otros' && !empty($op['grupo_descripcion']))
        return htmlspecialchars($op['grupo_descripcion']);
    return ucfirst(str_replace('_', ' ', $op['grupo_gasto']));
}
// Helper: color del grupo
function colorGrupo($g) {
    return match($g) {
        'siembra'        => 'rgba(80,200,120,0.15);color:var(--accent);border:1px solid rgba(80,200,120,0.3)',
        'cosecha'        => 'oklch(0.470 0.120 70 / 0.10);color:var(--se-warning);border:1px solid oklch(0.470 0.120 70 / 0.10)',
        'pulverizacion'  => 'oklch(0.480 0.100 240 / 0.10);color: var(--accent);border:1px solid var(--border)',
        'fertilizacion'  => 'rgba(168,85,247,0.15);color:#c084fc;border:1px solid rgba(168,85,247,0.3)',
        default          => 'var(--border);color:var(--text-muted)',
    };
}
?>
<style>
.filter-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
.grupo-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
.grupo-tab {
    padding: 7px 16px; border-radius: 20px; font-size: 0.82rem; font-weight: 600;
    cursor: pointer; border: 1px solid var(--border); background: var(--n-25);
    color: var(--text-muted); transition: all 0.2s; white-space: nowrap;
}
.grupo-tab:hover { border-color: var(--accent); color: var(--text-primary); }
.grupo-tab.active { background: var(--accent); color: var(--on-accent); border-color: var(--accent); box-shadow: 0 0 10px var(--accent-glow); }

    .currency-toggle-container {
        display: inline-flex;
        background: var(--n-100);
        padding: 4px;
        border-radius: 10px;
        border: 1px solid var(--border);
    }
    .btn-currency {
        border: none;
        background: transparent;
        color: var(--text-muted);
        padding: 6px 14px;
        border-radius: 7px;
        font-size: 0.8rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.2s ease;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .btn-currency:hover {
        color: var(--text-primary);
        background: var(--n-100);
    }
    .btn-currency.active {
        background: var(--accent);
        color: var(--on-accent) !important;
        box-shadow: 0 2px 8px var(--accent-soft);
    }
.filter-select { padding: 8px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--n-100); color: var(--text-primary); font-size: 0.85rem; cursor: pointer; min-width: 160px; }
.filter-select:focus { outline: none; border-color: var(--accent); }
/* Filtro de varios lotes */
.aviso-sin-campania { color: var(--danger); font-size: .8rem; line-height: 1.4; }
.aviso-sin-campania a { color: inherit; font-weight: 600; text-decoration: underline; }
.op-obs { margin-top: 4px; font-size: .78rem; color: var(--text-muted); line-height: 1.35; max-width: 340px; white-space: normal; }
.op-obs i { opacity: .7; margin-right: 2px; }
.flt-lotes { position: relative; }
.flt-lotes > summary { list-style: none; display: inline-flex; align-items: center; gap: 8px; user-select: none; }
.flt-lotes > summary::-webkit-details-marker { display: none; }
.flt-lotes .flt-chev { margin-left: auto; font-size: .75em; color: var(--text-muted); }
.flt-lotes .flt-activo { border-color: var(--accent); color: var(--accent); font-weight: 600; }
.flt-panel { position: absolute; right: 0; top: calc(100% + 6px); z-index: 50; width: 280px; max-width: 90vw; background: var(--n-0);
             border: 1px solid var(--border); border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,.12); padding: 10px; display: flex; flex-direction: column; gap: 8px; }
.flt-buscar { padding: 8px 10px; border: 1px solid var(--border); border-radius: 8px; font: inherit; font-size: .85rem; }
.flt-lista { max-height: 260px; overflow-y: auto; display: flex; flex-direction: column; }
.flt-op { display: flex; align-items: center; gap: 8px; padding: 7px 6px; border-radius: 6px; cursor: pointer; font-size: .88rem; }
.flt-op:hover { background: var(--n-25); }
.flt-op input { width: 16px; height: 16px; accent-color: var(--accent); flex: none; }
.flt-acc { display: flex; justify-content: space-between; align-items: center; gap: 8px; border-top: 1px solid var(--border); padding-top: 8px; }
.flt-limpiar { background: none; border: none; color: var(--accent); font-weight: 600; cursor: pointer; font-size: .85rem; }
.flt-aplicar { padding: 6px 14px; font-size: .85rem; }
@media (max-width: 600px) { .flt-panel { right: auto; left: 0; } }

/* KPI Resumen Gastos */
.gastos-kpi-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(140px,1fr)); gap: 10px; margin-bottom: 20px; }
.gasto-kpi {
    background: var(--n-25); border: 1px solid var(--border);
    border-radius: 12px; padding: 12px 14px;
    transition: transform 0.2s;
}
.gasto-kpi:hover { transform: translateY(-2px); }
.gasto-kpi .gk-label { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; margin-bottom: 4px; }
.gasto-kpi .gk-val   { font-size: 1.15rem; font-weight: 700; color: var(--text-primary); }
.gasto-kpi.total-kpi { background: var(--accent-soft); border-color: var(--accent-soft); }
.gasto-kpi.total-kpi .gk-val { color: var(--accent); }

/* Multilote. El estilo general de .modal-panel pone todo input a width:100%,
   tildes incluidos: por eso los checkbox llevan tamaño propio. */
.ml-toggle { display: flex; align-items: flex-start; gap: 10px; cursor: pointer; padding: 10px 12px; border: 1px solid var(--border); border-radius: 8px; background: var(--n-25); }
.modal-panel .ml-toggle input { margin-top: 1px; }
.ml-toggle-txt b { display: block; font-size: 0.9rem; font-weight: 600; }
.ml-toggle-txt small { color: var(--text-muted); font-size: 0.78rem; }
.modal-panel .ml-toggle input, .modal-panel .ml-check { width: 18px; height: 18px; padding: 0; margin: 0; flex: none; accent-color: var(--accent); cursor: pointer; }
.ml-box { display: none; flex-direction: column; gap: 8px; }
.ml-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; font-size: 0.8rem; color: var(--text-muted); }
.ml-head b { color: var(--text-primary); }
.ml-head button { background: none; border: none; color: var(--accent); font-weight: 600; font-size: 0.8rem; cursor: pointer; padding: 2px 4px; }
.ml-lista { display: flex; flex-direction: column; gap: 6px; max-height: 320px; overflow-y: auto; }
.ml-fila { display: flex; flex-direction: column; gap: 8px; padding: 8px 10px; border: 1px solid var(--border); border-radius: 8px; background: var(--n-0); transition: border-color 0.15s, background 0.15s; }
.ml-fila.on { border-color: var(--accent); background: var(--accent-soft); }
.ml-linea { display: flex; align-items: center; gap: 10px; }
.ml-nombre { flex: 1; min-width: 0; display: flex; align-items: center; gap: 10px; cursor: pointer; }
.ml-nombre-txt { min-width: 0; }
.ml-nombre-txt b { display: block; font-size: 0.9rem; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ml-nombre-txt small { color: var(--text-muted); font-size: 0.75rem; }
.ml-ha { display: flex; align-items: center; gap: 4px; flex: none; }
.modal-panel .ml-ha input { width: 84px; padding: 6px 8px; text-align: right; }
.ml-ha span { font-size: 0.8rem; color: var(--text-muted); }
.modal-panel .ml-fila select { padding: 6px 8px; font-size: 0.85rem; }
.ml-fila:not(.on) .ml-ha, .ml-fila:not(.on) select { display: none; }
.ml-nota { color: var(--text-muted); font-size: 0.78rem; }
.ml-grupos { display: flex; flex-wrap: wrap; gap: 6px; }
.ml-grupos:empty { display: none; }
.ml-grupo { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; min-height: 34px; border-radius: 20px;
            border: 1px solid var(--border); background: var(--n-0); color: var(--text-primary); font: inherit; font-size: 0.82rem; cursor: pointer; }
.ml-grupo small { color: var(--text-muted); }
.ml-grupo:hover { border-color: var(--accent); }
.ml-grupo.on { background: var(--accent); border-color: var(--accent); color: var(--on-accent); }
.ml-grupo.on small { color: var(--on-accent); opacity: .85; }
.ml-grupo.parcial { border-color: var(--accent); background: var(--accent-soft); }
.modal-panel .ml-buscar { padding: 8px 12px; font-size: 0.88rem; }
.ml-solo { display: flex; align-items: center; gap: 8px; font-size: 0.82rem; color: var(--text-muted); cursor: pointer; }
.modal-panel .ml-solo input { width: 16px; height: 16px; padding: 0; margin: 0; accent-color: var(--accent); }
</style>

<div class="glass-panel" style="margin-bottom: 24px;">
    <div class="panel-header">
        <h2 style="font-size: 1.2rem; font-weight: 500;">
            <i class="fas fa-tractor" style="color: var(--accent); margin-right: 8px;"></i>
            Matriz de Costos y Labores
        </h2>
        <div style="display:flex; gap:8px; flex-wrap: wrap;">
            <?php
            boton_exportar([
                ['etiqueta' => 'Excel', 'href' => 'api/reporte_excel.php?tipo=operaciones',
                 'icono' => 'fa-file-excel', 'color' => '#10b981', 'detalle' => 'Planilla editable'],
                ['etiqueta' => 'PDF',   'href' => 'api/reporte_pdf.php?tipo=operaciones',
                 'icono' => 'fa-file-pdf',   'color' => '#ff7b72', 'detalle' => 'Listo para imprimir',
                 'nueva_pestana' => true],
            ]);
            ?>
            <button class="btn btn-primary" onclick="openAddModal()">
                <i class="fas fa-plus"></i> Registrar Gasto
            </button>
        </div>
    </div>

    <div style="display:flex; justify-content: flex-end; gap:8px; margin-bottom: 12px;">
        <?php moneda_toggle(); ?>
        <?php /* El título decía "Ver en Dinero (USD)" y mostraba pesos. Ahora la
                 moneda la elige el botón de al lado, así que este dice sólo lo que
                 hace: importe o porcentaje. */ ?>
        <div class="currency-toggle-container">
            <button type="button" class="btn-currency active" id="btnModeMoney" onclick="setKpiMode('money')" title="Ver el importe">
                <i class="fas fa-dollar-sign"></i>
            </button>
            <button type="button" class="btn-currency" id="btnModePercent" onclick="setKpiMode('percent')" title="Ver en porcentaje del total">
                <i class="fas fa-percent"></i>
            </button>
        </div>
    </div>

    <!-- ===== KPIs DE RESUMEN ===== -->
    <div class="gastos-kpi-grid" id="gastosKpiGrid" data-ap-vivo>
        <div class="gasto-kpi" data-grupo="siembra">
            <div class="gk-label"><i class="fas fa-seedling" style="margin-right:4px;"></i> Siembra</div>
            <div class="gk-val" id="kpiSiembra" data-val="<?= $totales_grupo['siembra'] ?>"><?= ap_plata($totales_grupo['siembra'], 0) ?></div>
        </div>
        <div class="gasto-kpi" data-grupo="cosecha">
            <div class="gk-label"><i class="fas fa-wheat-awn" style="margin-right:4px;"></i> Cosecha</div>
            <div class="gk-val" id="kpiCosecha" data-val="<?= $totales_grupo['cosecha'] ?>"><?= ap_plata($totales_grupo['cosecha'], 0) ?></div>
        </div>
        <div class="gasto-kpi" data-grupo="pulverizacion">
            <div class="gk-label"><i class="fas fa-spray-can" style="margin-right:4px;"></i> Pulverización</div>
            <div class="gk-val" id="kpiPulv" data-val="<?= $totales_grupo['pulverizacion'] ?>"><?= ap_plata($totales_grupo['pulverizacion'], 0) ?></div>
        </div>
        <div class="gasto-kpi" data-grupo="fertilizacion">
            <div class="gk-label"><i class="fas fa-fill-drip" style="margin-right:4px;"></i> Fertilización</div>
            <div class="gk-val" id="kpiFert" data-val="<?= $totales_grupo['fertilizacion'] ?>"><?= ap_plata($totales_grupo['fertilizacion'], 0) ?></div>
        </div>
        <div class="gasto-kpi" data-grupo="otros">
            <div class="gk-label"><i class="fas fa-ellipsis-h" style="margin-right:4px;"></i> Otros</div>
            <div class="gk-val" id="kpiOtros" data-val="<?= $totales_grupo['otros'] ?>"><?= ap_plata($totales_grupo['otros'], 0) ?></div>
        </div>
        <div class="gasto-kpi total-kpi">
            <div class="gk-label">Total General</div>
            <div class="gk-val" id="kpiTotal" data-val="<?= $totales_grupo['total'] ?>"><?= ap_plata($totales_grupo['total'], 0) ?></div>
        </div>
    </div>

    <!-- ===== TOOLBAR DE FILTROS ===== -->
    <div style="background:var(--n-25); border-top:1px solid var(--border); border-bottom:1px solid var(--border); padding:16px 20px; margin: 0 -20px 20px -20px;" class="filter-toolbar">
        <div class="grupo-tabs">
            <button class="grupo-tab <?= $f_grupo === 'todos' ? 'active' : '' ?>" onclick="setFiltroGrupo('todos')"><i class="fas fa-layer-group"></i> Todos</button>
            <button class="grupo-tab <?= $f_grupo === 'siembra' ? 'active' : '' ?>" onclick="setFiltroGrupo('siembra')"><i class="fas fa-seedling"></i> Siembra</button>
            <button class="grupo-tab <?= $f_grupo === 'cosecha' ? 'active' : '' ?>" onclick="setFiltroGrupo('cosecha')"><i class="fas fa-wheat-awn"></i> Cosecha</button>
            <button class="grupo-tab <?= $f_grupo === 'pulverizacion' ? 'active' : '' ?>" onclick="setFiltroGrupo('pulverizacion')"><i class="fas fa-spray-can"></i> Pulv.</button>
            <button class="grupo-tab <?= $f_grupo === 'fertilizacion' ? 'active' : '' ?>" onclick="setFiltroGrupo('fertilizacion')"><i class="fas fa-fill-drip"></i> Fert.</button>
            <button class="grupo-tab <?= $f_grupo === 'otros' ? 'active' : '' ?>" onclick="setFiltroGrupo('otros')"><i class="fas fa-ellipsis-h"></i> Otros</button>
        </div>

        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
            <?php $buscador_placeholder = 'Buscar costo, labor, insumo, lote, fecha...'; include 'includes/buscador.php'; ?>
            <!-- Filtro por Campaña -->
            <?php if (!empty($campanias_disponibles)): ?>
            <select class="filter-select" id="campaniaFilter" onchange="aplicarFiltros()">
                <option value="todos">-- Todas las Campañas --</option>
                <?php foreach ($campanias_disponibles as $camp): ?>
                    <option value="<?= htmlspecialchars($camp) ?>" <?= $f_camp === $camp ? 'selected' : '' ?>><?= htmlspecialchars($camp) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <!-- Filtro por Lote: uno o varios -->
            <?php
            $nombres_lote = array_column($lotes, 'nombre', 'id');
            $txt_lotes = !$f_lotes ? 'Todos los lotes'
                       : (count($f_lotes) === 1 ? ($nombres_lote[$f_lotes[0]] ?? '1 lote') : count($f_lotes) . ' lotes');
            ?>
            <details class="flt-lotes" id="fltLotes">
                <summary class="filter-select <?= $f_lotes ? 'flt-activo' : '' ?>" aria-label="Filtrar por lote">
                    <i class="fas fa-map-marked-alt"></i> <?= htmlspecialchars($txt_lotes) ?> <i class="fas fa-chevron-down flt-chev"></i>
                </summary>
                <div class="flt-panel">
                    <?php if (count($lotes) > 6): ?>
                    <input type="search" class="flt-buscar" placeholder="Buscar lote…" aria-label="Buscar lote" oninput="fltLotesBuscar(this.value)">
                    <?php endif; ?>
                    <div class="flt-lista">
                        <?php foreach ($lotes as $l): ?>
                        <label class="flt-op" data-nombre="<?= htmlspecialchars(mb_strtolower($l['nombre'])) ?>">
                            <input type="checkbox" value="<?= (int)$l['id'] ?>" <?= in_array((int)$l['id'], $f_lotes, true) ? 'checked' : '' ?>>
                            <?= htmlspecialchars($l['nombre']) ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="flt-acc">
                        <button type="button" class="flt-limpiar" onclick="fltLotesAplicar(true)">Todos</button>
                        <button type="button" class="btn btn-primary flt-aplicar" onclick="fltLotesAplicar(false)">Aplicar</button>
                    </div>
                </div>
            </details>
        </div>
    </div>

    <div class="table-container" id="opsTabla" data-ap-vivo>
        <table>
            <thead>
                <tr>
                    <th>Operación</th>
                    <th>Detalle (Labor/Insumo)</th>
                    <th>Lote / Cultivo</th>
                    <th>Costo Total (<?= moneda_actual() ?>)</th>
                    <th>Acciones</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($operaciones as $op): ?>
                <tr class="op-row" 
                    data-grupo="<?= $op['grupo_gasto'] ?>" 
                    data-lote="<?= $op['lote_id'] ?>"
                    data-campania="<?= htmlspecialchars($op['campania_operacion'] ?? '') ?>"
                    data-costo="<?= (float)$op['costo_total'] ?>">
                    <td data-label="Operación">
                        <div style="font-weight:600; font-size:0.95rem; margin-bottom:6px;"><?= date('d/m/Y', strtotime($op['fecha'])) ?></div>
                        <span class="badge" style="background:<?= colorGrupo($op['grupo_gasto']) ?>;">
                            <?= labelGrupo($op) ?>
                        </span>
                        <?php if (!empty($op['carga_id']) && ($lotes_por_carga[$op['carga_id']] ?? 0) > 1): ?>
                            <div style="margin-top:6px;"><small style="color:var(--text-muted);"><i class="fas fa-layer-group"></i> Carga de <?= (int)$lotes_por_carga[$op['carga_id']] ?> lotes</small></div>
                        <?php endif; ?>
                    </td>
                    <?php /* El desglose describe la factura original, así que va en
                             LA MONEDA DE ESA FILA y no en la que se está mirando: si
                             se convirtiera, "100 ha × $X" dejaría de multiplicar al
                             monto que dice el papel. Se escribe el símbolo propio
                             para que no se confunda con el del total de al lado. */
                          $op_sim = ($op['moneda'] ?? 'ARS') === 'USD' ? 'US$' : '$'; ?>
                    <td data-label="Detalle" style="position:relative;">
                        <?php if($op['tipo_componente'] === 'labor'): ?>
                            <i class="fas fa-user-cog" title="Labor" style="color:var(--accent);"></i>
                            <b><?= htmlspecialchars($op['proveedor_servicio']) ?></b><br>
                            <small style="color:var(--text-muted);">
                                <?= number_format($op['cantidad_ha'], 1, ',', '.') ?> ha × <?= $op_sim ?><?= number_format($op['precio_unitario'], 2, ',', '.') ?>
                            </small>
                        <?php elseif($op['tipo_componente'] === 'insumo' && !empty($op['insumo_nombre'])): ?>
                            <i class="fas fa-box-open" title="Insumo" style="color: var(--accent);"></i>
                            <b><?= htmlspecialchars($op['insumo_nombre']) ?></b><br>
                            <small style="color:var(--text-muted);">
                                <?= $op['cantidad_ha'] ?> <?= $op['unidad_medida'] ?>/ha × <?= $op_sim ?><?= number_format($op['precio_unitario'], 2, ',', '.') ?>
                            </small>
                        <?php elseif($op['tipo_componente'] === 'receta_labor'): ?>
                            <i class="fas fa-file-invoice" title="Receta de Aplicación" style="color:var(--se-warning);"></i>
                            <b>Receta (Labor + Insumos)</b>
                            <div style="margin-top: 5px;">
                                <?php boton_exportar([
                                    ['etiqueta' => 'Excel', 'href' => 'api/excel_receta.php?id=' . (int)$op['id'],
                                     'icono' => 'fa-file-excel', 'color' => '#10b981', 'detalle' => 'Planilla editable'],
                                    ['etiqueta' => 'PDF',   'href' => 'api/pdf_receta.php?id=' . (int)$op['id'],
                                     'icono' => 'fa-file-pdf',   'color' => '#ff7b72', 'detalle' => 'Listo para imprimir',
                                     'nueva_pestana' => true],
                                ], 'Receta', 'exp-btn-sm'); ?>
                                <div style="display:inline-block; position:relative; margin-left:4px;">
                                    <button type="button" onclick="toggleInsumosList(<?= $op['id'] ?>)" class="btn" style="background:transparent; border:1px solid var(--border); padding:3px 8px; font-size:0.75rem; color:var(--text-primary); border-radius:6px;"><i class="fas fa-ellipsis-h"></i> Detalles</button>
                                    <div id="insumos-list-<?= $op['id'] ?>" style="display:none; position:absolute; z-index:99; background:var(--bg-card); border:1px solid var(--border); padding:10px; border-radius:8px; width:max-content; top:100%; left:0; box-shadow:0 4px 15px rgba(0,0,0,0.5); margin-top:5px;">
                                        <div style="font-size:0.8rem; border-bottom:1px solid var(--border); margin-bottom:5px; padding-bottom:5px;">
                                            <strong>Labor:</strong> <?= htmlspecialchars($op['proveedor_servicio']) ?> (<?= $op_sim ?><?= number_format($op['precio_unitario'], 2, ',', '.') ?>/ha)
                                        </div>
                                        <ul style="list-style:none; margin:0; padding:0; font-size:0.8rem; text-align:left;">
                                            <?php foreach($op['hijos_insumos'] as $h): ?>
                                            <li style="margin-bottom:4px; border-bottom:1px solid var(--border); padding-bottom:4px; color:var(--text-primary);">
                                                <strong><?= htmlspecialchars($h['nombre'] ?: $h['nombre_libre']) ?></strong>: <?= number_format($h['cantidad_ha'], 3, ',', '.') ?> <?= htmlspecialchars($h['unidad_medida'] ?: 'un/lts') ?>/ha (<?= $op_sim ?><?= number_format($h['precio_unitario'], 2, ',', '.') ?>)
                                            </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        <?php elseif($op['tipo_componente'] === 'multi_insumo' || !empty($op['hijos_insumos'])): ?>
                            <i class="fas fa-box-open" title="Múltiples Insumos" style="color: var(--accent);"></i>
                            <b>Múltiples Insumos (<?= count($op['hijos_insumos']) ?>)</b>
                            <div style="display:inline-block; position:relative; margin-left:8px;">
                                <button type="button" onclick="toggleInsumosList(<?= $op['id'] ?>)" class="btn" style="background:transparent; border:1px solid var(--border); padding:2px 6px; font-size:0.75rem; color:var(--text-primary);"><i class="fas fa-ellipsis-h"></i></button>
                                <div id="insumos-list-<?= $op['id'] ?>" style="display:none; position:absolute; z-index:99; background:var(--bg-card); border:1px solid var(--border); padding:10px; border-radius:8px; width:max-content; top:100%; left:0; box-shadow:0 4px 15px rgba(0,0,0,0.5); margin-top:5px;">
                                    <ul style="list-style:none; margin:0; padding:0; font-size:0.8rem; text-align:left;">
                                        <?php foreach($op['hijos_insumos'] as $h): ?>
                                        <li style="margin-bottom:4px; border-bottom:1px solid var(--border); padding-bottom:4px; color:var(--text-primary);">
                                            <strong><?= htmlspecialchars($h['nombre'] ?: $h['nombre_libre']) ?></strong>: <?= number_format($h['cantidad_ha'], 3, ',', '.') ?> <?= htmlspecialchars($h['unidad_medida'] ?: 'un/lts') ?>/ha (<?= $op_sim ?><?= number_format($h['precio_unitario'], 2, ',', '.') ?>)
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($op['observaciones'])): ?>
                            <div class="op-obs" title="Observaciones"><i class="fas fa-note-sticky"></i> <?= nl2br(htmlspecialchars($op['observaciones'])) ?></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Lote / Cultivo">
                        <?= htmlspecialchars($op['lote_nombre']) ?>
                        <?php if(!empty($op['campania_operacion']) || !empty($op['cultivo_nombre'])): ?>
                            <br><small style="color: var(--text-muted);">
                                <?= htmlspecialchars($op['campania_operacion'] ?: '') ?>
                                <?= (!empty($op['campania_operacion']) && !empty($op['cultivo_nombre'])) ? ' - ' : '' ?>
                                <?= htmlspecialchars($op['cultivo_nombre'] ?: '') ?>
                            </small>
                        <?php endif; ?>
                    </td>
                    <?php /* Cada fila se convierte con la cotización del mes de SU
                             fecha. Y cuando se está mirando en la otra moneda se
                             muestra abajo lo que realmente se pagó: el convertido
                             sirve para comparar, el original es el que figura en la
                             factura. */
                          $op_conv = moneda_convertir($pdo, $usuario_id, $op['costo_total'], $op['moneda'] ?? 'ARS', $op['fecha']); ?>
                    <td data-label="Costo Total" style="font-weight: 600; color: var(--danger);">
                        <?= ap_egreso($op_conv) ?>
                        <?php if (($op['moneda'] ?? 'ARS') !== moneda_actual()): ?>
                            <br><small style="color:var(--text-muted); font-weight:400;">
                                pagado <?= ($op['moneda'] ?? 'ARS') === 'USD' ? 'US$' : '$' ?><?= number_format($op['costo_total'], 2, ',', '.') ?>
                            </small>
                        <?php endif; ?>
                    </td>
                    <td data-label="Acciones">
                        <!-- Editar -->
                        <button type="button" class="btn" style="color: var(--accent); background: transparent; padding: 4px 8px;"
                            title="Editar" aria-label="Editar"
                            onclick='editOp(<?= json_encode($op, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                            <i class="fas fa-edit"></i>
                        </button>
                        <!-- Replicar: abre el formulario con este gasto ya cargado, para guardarlo como uno nuevo -->
                        <button type="button" class="btn" style="color: var(--text-muted); background: transparent; padding: 4px 8px;"
                            title="Replicar: cargar otro gasto igual (podés cambiar lote, fecha o lo que haga falta)" aria-label="Replicar"
                            onclick='replicarOp(<?= json_encode($op, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                            <i class="fas fa-copy"></i>
                        </button>
                        <!-- Eliminar -->
                        <form method="POST" style="display: inline;" onsubmit="return confirm('¿Eliminar registro?');">
                            <?php csrf_field(); ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="volver" value="<?= htmlspecialchars($qs_volver) ?>">
                            <input type="hidden" name="id" value="<?= $op['id'] ?>">
                            <button type="submit" class="btn" style="color: var(--danger); background: transparent; padding: 4px 8px;">
                                <i class="fas fa-trash"></i>
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (count($operaciones) === 0): ?>
                <tr><td colspan="5" style="text-align: center; color: var(--text-muted); padding: 40px;">
                    <i class="fas fa-clipboard-list" style="font-size:2rem;opacity:0.3;display:block;margin-bottom:10px;"></i>
                    No hay gastos registrados
                </td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Paginación (el contenedor está siempre: el buscador lo reemplaza en vivo) -->
    <div id="opsPaginas" data-ap-vivo>
    <?php if ($total_pages > 1): ?>
    <div style="display:flex; justify-content: center; gap:10px; margin-top:20px; padding-bottom:10px;">
        <?php if ($page > 1): ?>
            <a href="?<?= htmlspecialchars(($qs_filtros ? $qs_filtros . '&' : '') . 'page=' . ($page - 1)) ?>" class="btn" style="background:var(--n-100); color:var(--text-primary); padding:8px 16px;"><i class="fas fa-chevron-left"></i> Anterior</a>
        <?php endif; ?>
        
        <span style="color:var(--text-muted); align-self:center; font-size:0.9rem;">Página <?= $page ?> de <?= $total_pages ?></span>

        <?php if ($page < $total_pages): ?>
            <a href="?<?= htmlspecialchars(($qs_filtros ? $qs_filtros . '&' : '') . 'page=' . ($page + 1)) ?>" class="btn" style="background:var(--n-100); color:var(--text-primary); padding:8px 16px;">Siguiente <i class="fas fa-chevron-right"></i></a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    </div>
</div>

<!-- ===== MODAL: Registrar / Editar Gasto ===== -->
<div id="addOpModal" class="modal-wrapper">
    <div class="glass-panel modal-panel" style="max-width: 520px;">
        <h2 id="opModalTitle" style="margin-bottom: 20px;">Registrar Gasto / Labor</h2>
        <form method="POST" id="opForm" onsubmit="return enviarGasto(this)" style="display: flex; flex-direction: column; gap: 14px;">
            <input type="hidden" name="envio_id" id="opEnvioId" value="">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" id="opAction" value="add">
            <input type="hidden" name="id"     id="opId"     value="">
            <?php /* Después de guardar se vuelve a la lista con los mismos filtros. */ ?>
            <input type="hidden" name="volver" id="opVolver" data-ap-vivo value="<?= htmlspecialchars($qs_volver) ?>">

            <!-- Grupo de Gasto -->
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label for="grupoGastoSelect">Grupo de Gasto</label>
                <select name="grupo_gasto" id="grupoGastoSelect" required
                    onchange="toggleGrupoDesc();"
                    style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-color); color: var(--text-primary);">
                    <option value="siembra">🌱 Siembra</option>
                    <option value="cosecha">🚜 Cosecha</option>
                    <option value="pulverizacion">🧪 Pulverización</option>
                    <option value="fertilizacion">💧 Fertilización</option>
                    <option value="otros">✏️ Otros Gastos</option>
                </select>
            </div>

            <!-- Campo libre para "Otros" -->
            <div id="grupoDescContainer" style="display: none; flex-direction: column; gap: 5px;">
                <label for="grupoDescInput">Descripción del Gasto <span style="color:var(--text-muted);font-size:0.85em;">(especificá cuál)</span></label>
                <input type="text" name="grupo_descripcion" id="grupoDescInput"
                    placeholder="Ej: Fletes, Análisis de suelo, Asesoramiento..."
                    style="padding: 10px; border-radius: 6px; border: 1px solid var(--accent); background: var(--accent-soft); color: var(--text-primary);">
            </div>

            <!-- Tipo Componente + Lote (side by side) -->
            <div class="form-grid-2">
                <div style="display: flex; flex-direction: column; gap: 5px;">
                    <label for="tipoCompSelect">Tipo Componente</label>
                    <select name="tipo_componente" id="tipoCompSelect" required onchange="toggleFormMode()"
                        style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-color); color: var(--text-primary);">
                        <option value="labor">👷 Mano de Obra (Labor)</option>
                        <option value="insumo">📦 Insumo</option>
                        <option value="receta_labor">🚜 Aplicación / Receta (Labor + Insumos)</option>
                    </select>
                </div>
                <div id="loteSimpleWrap" style="display: flex; flex-direction: column; gap: 5px;">
                    <label for="loteSelect">Lote Afectado</label>
                    <select name="lote_id" id="loteSelect" required onchange="updateCultivos(); prefillHectareasFromLote();"
                        style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-color); color: var(--text-primary);">
                        <option value="">-- Seleccionar Lote --</option>
                        <?php foreach($lotes as $l): ?>
                            <option value="<?= $l['id'] ?>"><?= htmlspecialchars($l['nombre']) ?> (<?= $l['superficie'] ?> ha)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <?php /* Multilote: el mismo gasto en varios lotes. Se guarda una operación
                     por lote (ver el POST), repartida por hectáreas. Sólo al
                     registrar: al editar, cada lote es su propia operación. */ ?>
            <?php if (count($lotes) > 1): ?>
            <div id="multiLoteToggleWrap" style="display:flex; flex-direction:column; gap:8px;">
                <label class="ml-toggle">
                    <input type="checkbox" id="multiLoteCheck" onchange="toggleFormMode()">
                    <span class="ml-toggle-txt">
                        <b>Repartir en varios lotes</b>
                        <small>Se guarda un gasto por lote, según sus hectáreas.</small>
                    </span>
                </label>
                <div id="multiLoteContainer" class="ml-box">
                    <?php /* Con muchos lotes, buscarlos de a uno en la lista no es práctico:
                             se elige por cultivo de un toque ("todo el maíz"), se busca
                             por nombre, y se puede mirar sólo lo elegido para revisar. */ ?>
                    <div id="multiLoteGrupos" class="ml-grupos" aria-label="Elegir los lotes de un cultivo"></div>
                    <?php if (count($lotes) > 6): ?>
                    <input type="search" id="multiLoteBuscar" class="ml-buscar" placeholder="Buscar lote…" aria-label="Buscar lote" oninput="filtrarMultiLotes()">
                    <?php endif; ?>
                    <div class="ml-head">
                        <span id="multiLoteResumen">Ningún lote elegido</span>
                        <span>
                            <button type="button" onclick="marcarMultiLotes(true)" title="Tildar los que se ven">Todos</button>
                            <button type="button" onclick="marcarMultiLotes(false)" title="Destildar los que se ven">Ninguno</button>
                        </span>
                    </div>
                    <div id="multiLoteLista" class="ml-lista"></div>
                    <label class="ml-solo">
                        <input type="checkbox" id="multiLoteSolo" onchange="filtrarMultiLotes()"> Ver sólo los elegidos
                    </label>
                    <small class="ml-nota">
                        <i class="fas fa-info-circle"></i>
                        El precio y la dosis por ha son los mismos en todos; cada lote paga sus hectáreas.
                    </small>
                </div>
            </div>
            <?php endif; ?>

            <!-- Campaña / Cultivo -->
            <div id="cultivoWrap" style="display: flex; flex-direction: column; gap: 5px;">
                <label for="cultivoSelect">Campaña / Cultivo <span style="color:var(--danger);">*</span></label>
                <?php /* Obligatoria: un gasto sin campaña no entra en el margen de ninguna. */ ?>
                <select name="form_cultivo" id="cultivoSelect" required
                    style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-color); color: var(--text-primary);">
                    <option value="">-- Seleccionar primero un lote --</option>
                </select>
                <small id="cultivoSinCampania" class="aviso-sin-campania" hidden>
                    <i class="fas fa-exclamation-triangle"></i> Este lote no tiene ninguna campaña.
                    Asignásela en <a href="lotes.php">Lotes</a> antes de cargarle un gasto.
                </small>
            </div>

            <?php /* Moneda del gasto. Se guarda la que se pagó y la conversión se
                     hace al mirar: el panel tiene un botón ARS/USD que pasa todo a
                     la misma moneda usando la cotización del mes de cada
                     movimiento. Por eso no hace falta convertir de cabeza acá, y
                     por eso conviene no hacerlo: el contratista factura en pesos y
                     el fertilizante se compra en dólares, y guardar lo que
                     realmente se pagó es lo único que después se puede reconstruir. */ ?>
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label for="monedaSelect">Moneda del gasto</label>
                <select name="moneda" id="monedaSelect"
                    style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-color); color: var(--text-primary);">
                    <?php /* Dólares por defecto: es la moneda en que se compran casi todos los insumos y labores. */ ?>
                    <option value="USD" selected>US$ — Dólares</option>
                    <option value="ARS">$ — Pesos</option>
                </select>
                <small style="color:var(--text-muted);">
                    <i class="fas fa-info-circle"></i>
                    Guardá lo que pagaste. El panel lo convierte con el dólar del mes.
                </small>
            </div>

            <?php /* Sólo para "Otros Gastos" (luz, fletes, análisis): se paga un
                     total y el productor no tiene por qué dividirlo. Vale para la
                     labor (monto total) y para los insumos (cantidad total y monto
                     total de cada uno). El servidor lo pasa a por ha / precio
                     unitario. Los demás grupos siguen como siempre. */ ?>
            <div id="divModoPrecioLabor" style="display:none; flex-direction:column; gap:5px;">
                <label for="modoPrecioLabor">¿Cómo cargás el monto?</label>
                <select name="modo_precio_labor" id="modoPrecioLabor" onchange="aplicarModoPrecioLabor()"
                    style="padding: 10px; border-radius: 6px; border: 1px dashed var(--accent); background: rgba(96,165,250,0.05); color: var(--text-primary);">
                    <option value="ha">Por hectárea</option>
                    <option value="total">Monto total (se divide solo por las hectáreas)</option>
                </select>
            </div>

            <!-- Modo de Ingreso (Insumos) -->
            <div id="modoCalculoContainer" style="display: none; flex-direction: column; gap: 5px; margin-top: 5px;">
                <label for="modoCalculoSelect">Modo de Ingreso para Insumos</label>
                <select name="modo_calculo" id="modoCalculoSelect" onchange="toggleFormMode(); updateCostoPreview();"
                    style="padding: 10px; border-radius: 6px; border: 1px dashed var(--accent); background: rgba(96,165,250,0.05); color: var(--text-primary);">
                    <option value="ha">Por Hectárea (Cant/Ha)</option>
                    <option value="total">Total (Se dividirá automáticamente por las hectáreas)</option>
                </select>
            </div>

            <!-- SECCIÓN LABOR -->
            <div id="sectionLabor" style="display: flex; flex-direction: column; gap: 14px; background:var(--n-25); padding:10px; border-radius:8px; border:1px solid var(--border);">
                <div style="font-size:0.9rem; font-weight:600; color:var(--text-muted); border-bottom:1px solid var(--border); padding-bottom:5px;">Datos de la Labor</div>
                <div style="display: flex; flex-direction: column; gap: 5px;">
                    <label for="proveedorInput">Proveedor del Servicio</label>
                    <input type="text" name="proveedor_servicio" id="proveedorInput"
                        placeholder="Ej: Contratista Juan"
                        style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--n-0); color: var(--text-primary);">
                </div>
                <div class="form-grid-2">
                    <div style="display:none; flex-direction: column; gap: 5px;" id="divCargas">
                        <label for="cargasInput">Cantidad de Cargas <small>(Opcional)</small></label>
                        <input type="number" step="1" name="cargas" id="cargasInput" placeholder="Ej: 3"
                            style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--n-0); color: var(--text-primary);">
                    </div>
                    <div id="divCantHaLabor" style="display: flex; flex-direction: column; gap: 5px;">
                        <label for="cantHaLabor" id="lblCantHaLabor">Cantidad de Has.</label>
                        <input type="number" step="0.1" name="cantidad_ha" id="cantHaLabor" placeholder="Ej: 120"
                            style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--n-0); color: var(--text-primary);">
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 5px;">
                        <?php /* Este decía pesos y el de los insumos decía dólares, en
                                 el mismo formulario. Ahora los dos siguen al selector
                                 de moneda de más arriba. */ ?>
                        <label for="priceHaLabor" id="lblPrecioLabor" class="lbl-moneda-precio" data-base="Precio / Ha.">Precio / Ha.</label>
                        <input type="number" step="0.0001" name="precio_unitario" id="priceHaLabor" placeholder="Ej: 4500"
                            style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--n-0); color: var(--text-primary);">
                        <small id="hintPrecioHa" style="color:var(--text-muted);" hidden></small>
                    </div>
                </div>
            </div>

            <!-- SECCIÓN INSUMO (MULTI-INSUMO) -->
            <div id="sectionInsumo" style="display: none; flex-direction: column; gap: 14px; background:var(--n-25); padding:10px; border-radius:8px; border:1px solid var(--border);">
                <div style="font-size:0.9rem; font-weight:600; color:var(--text-muted); border-bottom:1px solid var(--border); padding-bottom:5px;">Insumos y Productos Utilizados</div>
                <div id="divHectareasInsumo" style="display:flex; flex-direction:column; gap:5px;">
                    <label for="hectareasInsumo">Hectáreas a aplicar <small style="color:var(--text-muted);">(se completa con las del lote, podés cambiarlo)</small></label>
                    <input type="number" step="0.01" name="hectareas_insumo" id="hectareasInsumo" placeholder="Ej: 50"
                        oninput="updateCostoPreview()"
                        style="padding: 10px; border-radius: 6px; border: 1px dashed var(--accent); background: rgba(96,165,250,0.05); color: var(--text-primary);">
                </div>
                <div id="insumosContainer" style="display:flex; flex-direction:column; gap:10px;">
                    <!-- Filas dinámicas irán aquí -->
                </div>
                <button type="button" class="btn" style="background:var(--n-100); border:1px dashed var(--border); align-self:flex-start;" onclick="addInsumoRow()">
                    <i class="fas fa-plus"></i> Añadir Insumo
                </button>
            </div>

            <!-- Fecha -->
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label for="fechaInput">Fecha</label>
                <input type="date" name="fecha" id="fechaInput" value="<?= date('Y-m-d') ?>" required
                    style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--n-100); color: var(--text-primary);">
            </div>

            <?php if ($con_observaciones): ?>
            <!-- Observaciones: lo que el productor quiera dejar anotado del gasto -->
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label for="obsInput">Observaciones <small style="color:var(--text-muted);">(opcional)</small></label>
                <textarea name="observaciones" id="obsInput" rows="2" maxlength="1000"
                    placeholder="Ej: se aplicó con viento leve; quedó una franja sin pasar"
                    style="padding: 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--n-0); color: var(--text-primary); font: inherit; resize: vertical;"></textarea>
            </div>
            <?php endif; ?>

            <!-- Preview costo calculado -->
            <div id="costoPreview" style="display:none; background: var(--accent-soft); border: 1px solid var(--accent-soft); border-radius: 8px; padding: 12px; text-align: center;">
                <span style="font-size:0.85rem; color:var(--text-muted);">Costo Total Estimado</span><br>
                <span id="costoPreviewVal" style="font-size:1.5rem; font-weight:800; color:var(--accent);">$0.00</span>
            </div>

            <!-- Vista previa del Excel de la receta (en vivo, solo modo receta) -->
            <div id="recetaPreviewWrap" style="display:none; flex-direction:column; gap:6px;">
                <span style="font-size:0.8rem; color:var(--text-muted); display:flex; align-items:center; gap:6px;">
                    <i class="fas fa-file-excel" style="color:var(--accent);"></i> Vista previa del Excel (se actualiza al escribir)
                </span>
                <div id="recetaPreview" style="overflow-x:auto; background:#ffffff; border-radius:8px; padding:10px;"></div>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 4px;">
                <button type="button" class="btn" onclick="closeOpModal()" style="background: rgba(255,255,255,0.1); color: var(--text-primary);">Cancelar</button>
                <button type="submit" class="btn btn-primary" id="opGuardarBtn"><i class="fas fa-save"></i> Guardar</button>
            </div>
        </form>
    </div>
</div>

<script>
const lotesRaw   = <?= $lotes_json ?>;
const cultivosRaw = <?= $cultivos_json ?>;
const insumosRaw = <?= $insumos_json ?>;
// El símbolo de la moneda que se está mirando, para que los KPI que redibuja el
// JavaScript no digan otra cosa que los que pintó el PHP.
const AP_SIMBOLO = <?= json_encode(ap_simbolo()) ?>;
let kpiMode = 'money';

function setKpiMode(mode) {
    kpiMode = mode;
    document.getElementById('btnModeMoney').classList.toggle('active', mode === 'money');
    document.getElementById('btnModePercent').classList.toggle('active', mode === 'percent');
    renderKpis();
}

function renderKpis() {
    const ids = ['kpiSiembra', 'kpiCosecha', 'kpiPulv', 'kpiFert', 'kpiOtros'];
    const total = parseFloat(document.getElementById('kpiTotal').dataset.val);
    
    if (kpiMode === 'money') {
        // El mismo símbolo que el PHP: los data-val ya vienen convertidos.
        ids.forEach(id => {
            const el = document.getElementById(id);
            if (el) el.textContent = AP_SIMBOLO + Math.round(parseFloat(el.dataset.val)).toLocaleString('es-AR');
        });
        document.getElementById('kpiTotal').textContent = AP_SIMBOLO + Math.round(total).toLocaleString('es-AR');
    } else {
        ids.forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                const val = parseFloat(el.dataset.val);
                const p = total > 0 ? ((val / total) * 100).toFixed(1) : '0.0';
                el.textContent = p + '%';
            }
        });
        document.getElementById('kpiTotal').textContent = '100%';
    }
}

// El buscador reemplaza los KPI en vivo: se vuelven a pintar en el modo elegido.
window.apTrasBuscar = function () { if (kpiMode !== 'money') renderKpis(); };

/* ── FILTRADO POR SERVIDOR ── */
function setFiltroGrupo(grupo) {
    const url = new URL(window.location);
    url.searchParams.set('grupo', grupo);
    url.searchParams.set('page', 1);
    window.location.href = url.href;
}

function aplicarFiltros() {
    const url = new URL(window.location);
    const campania = document.getElementById('campaniaFilter') ? document.getElementById('campaniaFilter').value : 'todos';
    url.searchParams.set('campania', campania);
    url.searchParams.set('page', 1);
    window.location.href = url.href;
}

/* Filtro de varios lotes: se tildan y se aplica de una vez (no recarga con cada tilde). */
function fltLotesAplicar(todos) {
    const url = new URL(window.location);
    const ids = todos ? [] : [...document.querySelectorAll('#fltLotes .flt-op input:checked')].map(c => c.value);
    if (ids.length) url.searchParams.set('lote_id', ids.join(',')); else url.searchParams.delete('lote_id');
    url.searchParams.set('page', 1);
    window.location.href = url.href;
}
function fltLotesBuscar(q) {
    q = q.trim().toLowerCase();
    document.querySelectorAll('#fltLotes .flt-op').forEach(o => o.style.display = !q || o.dataset.nombre.includes(q) ? '' : 'none');
}
// El panel se cierra al tocar afuera, como cualquier menú.
document.addEventListener('click', e => {
    const d = document.getElementById('fltLotes');
    if (d && d.open && !d.contains(e.target)) d.open = false;
});

function toggleInsumosList(id) {
    const list = document.getElementById('insumos-list-' + id);
    if(list.style.display === 'none') {
        document.querySelectorAll('[id^="insumos-list-"]').forEach(el => el.style.display = 'none');
        list.style.display = 'block';
    } else {
        list.style.display = 'none';
    }
}
window.addEventListener('click', e => {
    if (!e.target.closest('[id^="insumos-list-"]') && !e.target.closest('button[onclick^="toggleInsumosList"]')) {
        document.querySelectorAll('[id^="insumos-list-"]').forEach(el => el.style.display = 'none');
    }
});

function addInsumoRow(ins_id = '', cant = '', price = '', nom_libre = '') {
    const container = document.getElementById('insumosContainer');
    const rowId = Date.now() + Math.random().toString(36).substr(2, 5);
    // Solo poner 'required' si la sección de insumos está visible
    const secInsumo = document.getElementById('sectionInsumo');
    const req = (secInsumo && secInsumo.style.display !== 'none') ? 'required' : '';
    
    let optionsHtml = '<option value="">-- Seleccionar --</option>';
    optionsHtml += '<option value="manual" style="color:var(--accent); font-weight:bold;" ' + (!ins_id && nom_libre ? 'selected' : '') + '>➕ Ingresar Texto Manual (Sin Descontar Stock)</option>';
    
    insumosRaw.forEach(i => {
        const stockLabel = (i.stock_actual !== null) ? ' — Stock: '+parseFloat(i.stock_actual).toFixed(2)+' '+i.unidad_medida : '';
        const selected = (i.id == ins_id) ? 'selected' : '';
        optionsHtml += `<option value="${i.id}" data-precio="${parseFloat(i.precio_estimado_usd)||0}" data-stock="${parseFloat(i.stock_actual)||0}" data-unidad="${i.unidad_medida}" ${selected}>${i.nombre}${stockLabel}</option>`;
    });

    const html = `
    <div class="insumo-row" id="row-${rowId}" style="background:rgba(0,0,0,0.1); border:1px solid var(--border); padding:10px; border-radius:8px; display:flex; flex-direction:column; gap:8px; position:relative;">
        <button type="button" onclick="document.getElementById('row-${rowId}').remove(); updateCostoPreview();" style="position:absolute; top:8px; right:8px; background:transparent; border:none; color:var(--danger); cursor:pointer;"><i class="fas fa-times"></i></button>
        <div style="display:flex; flex-direction:column; gap:4px; padding-right:20px;">
            <label style="font-size:0.8rem;">Insumo</label>
            <select name="insumo_id[]" onchange="onInsumoChangeRow(this)" style="padding:8px; border-radius:6px; border:1px solid var(--border); background:var(--bg-color); color:var(--text-primary);" ${req}>
                ${optionsHtml}
            </select>
            <input type="text" name="nombre_libre_ins[]" class="libre-input" value="${nom_libre}" oninput="updateCostoPreview()" placeholder="Escribe el nombre del insumo o labor..." style="display:${(!ins_id && nom_libre) ? 'block' : 'none'}; padding:8px; border-radius:6px; border:1px dashed var(--accent); background:var(--n-0); color:var(--text-primary); margin-top:5px;">
            <div class="stockIndicadorRow" style="display:none; font-size:0.8rem; margin-top:2px;"></div>
        </div>
        <div style="display:flex; gap:10px;">
            <div style="flex:1; display:flex; flex-direction:column; gap:4px;">
                <label style="font-size:0.8rem;" class="lbl-cant-ins">Cant/Ha</label>
                <input type="number" step="0.0001" name="cantidad_ha_ins[]" class="cant-ins-input" value="${cant}" oninput="updateCostoPreview()" placeholder="Ej: 0.15" style="padding:8px; border-radius:6px; border:1px solid var(--border); background:var(--n-0); color:var(--text-primary);" ${req}>
            </div>
            <div style="flex:1; display:flex; flex-direction:column; gap:4px;">
                <label style="font-size:0.8rem;" class="lbl-moneda-precio" data-base="Precio unit.">Precio unit.</label>
                <input type="number" step="0.0001" name="precio_unitario_ins[]" class="price-ins-input" value="${price}" oninput="updateCostoPreview()" placeholder="Ej: 6.50" style="padding:8px; border-radius:6px; border:1px solid var(--border); background:var(--n-0); color:var(--text-primary);" ${req}>
            </div>
        </div>
    </div>`;
    container.insertAdjacentHTML('beforeend', html);
    if (ins_id) {
        const selectElement = container.lastElementChild.querySelector('select');
        onInsumoChangeRow(selectElement, true);
    }
    toggleFormMode();
    sincronizarLabelsMoneda();
}

/* Las etiquetas de precio llevan el símbolo de la moneda elegida arriba.
   Antes una decía pesos y la otra dólares en el mismo formulario, y ésa
   es la contradicción que dejó cargas mal etiquetadas. Las filas de
   insumos se agregan por JS, así que hay que re-sincronizar al crearlas. */
function sincronizarLabelsMoneda() {
    const sel = document.getElementById('monedaSelect');
    const esUSD = !!sel && sel.value === 'USD';
    const sim = esUSD ? 'US$' : '$';
    document.querySelectorAll('.lbl-moneda-precio').forEach(l => {
        l.textContent = `${l.dataset.base} (${sim})`;
    });
    avisarPrecioCatalogo(esUSD);
}

/* El precio que copia el catálogo está en dólares. Si la operación quedó
   en pesos, avisamos en la fila misma en vez de corregir por nuestra
   cuenta: quien carga es el único que sabe qué pagó. */
function avisarPrecioCatalogo(esUSD) {
    document.querySelectorAll('.insumo-row[data-precio-catalogo="1"]').forEach(row => {
        const campo = row.querySelector('.price-ins-input');
        if (!campo) return;
        let nota = row.querySelector('.aviso-precio-usd');
        if (!nota) {
            nota = document.createElement('div');
            nota.className = 'aviso-precio-usd';
            nota.innerHTML = '<i class="fas fa-exclamation-triangle"></i> ' +
                'El precio del catálogo está en dólares. Cambiá la moneda a US$ ' +
                'o escribí el precio en pesos.';
            campo.parentElement.appendChild(nota);
        }
        nota.style.display = esUSD ? 'none' : 'block';
    });
}
document.addEventListener('DOMContentLoaded', () => {
    const sel = document.getElementById('monedaSelect');
    if (sel) sel.addEventListener('change', sincronizarLabelsMoneda);
    sincronizarLabelsMoneda();
});

function onInsumoChangeRow(sel, skipPriceOverride = false) {
    const opt = sel.options[sel.selectedIndex];
    const row = sel.closest('.insumo-row');
    const ind = row.querySelector('.stockIndicadorRow');
    const priceField = row.querySelector('.price-ins-input');
    const libreInput = row.querySelector('.libre-input');

    if (sel.value === 'manual') {
        libreInput.style.display = 'block';
        libreInput.required = true;
        ind.style.display = 'none';
        updateCostoPreview();
        return;
    } else {
        libreInput.style.display = 'none';
        libreInput.required = false;
        libreInput.value = '';
    }

    if (!sel.value) { ind.style.display = 'none'; return; }

    const stock  = parseFloat(opt.dataset.stock  || 0);
    const precio = parseFloat(opt.dataset.precio || 0);
    const unidad = opt.dataset.unidad || '';

    // Al elegir un insumo, completar el precio con el precio cargado del insumo (editable).
    // skipPriceOverride=true solo al cargar una operación existente para respetar su precio guardado.
    // El catálogo guarda `precio_estimado_usd`: lo que se copia acá son DÓLARES. Si la
    // operación está en pesos, el número y la moneda no coinciden, que es justo como
    // quedaron mal etiquetadas las cargas viejas. No lo cambiamos solos —la regla de la
    // app es guardar lo que se pagó, no reinterpretarlo— pero sí lo avisamos.
    // Con "monto total" el campo es el total pagado, no el precio unitario: no se pisa.
    if (precio > 0 && !skipPriceOverride && !precioLaborEsTotal()) {
        priceField.value = precio;
        row.dataset.precioCatalogo = '1';
    }

    ind.style.display = 'block';
    if (stock <= 0) {
        ind.style.color = '#ff7b72';
        ind.innerHTML = `<i class="fas fa-exclamation-triangle"></i> Sin stock (${stock} ${unidad})`;
    } else {
        ind.style.color = 'var(--accent)';
        ind.innerHTML = `<i class="fas fa-check-circle"></i> Stock: ${stock} ${unidad}`;
    }
    sincronizarLabelsMoneda();
    updateCostoPreview();
}

/* ───── Cultivos dinámicos ───── */
// Campañas/cultivos de un lote: primero el actual, después los del historial.
function cultivoOpciones(loteId) {
    let options = [];
    const info = lotesRaw.find(l => l.id == loteId);
    if (info && info.campania && info.cultivo_actual) {
        options.push({ c: info.campania, cult: info.cultivo_actual });
    }
    cultivosRaw.forEach(c => {
        if (c.lote_id == loteId && c.campania && c.cultivo) {
            if (!options.some(o => o.c === c.campania && o.cult === c.cultivo)) {
                options.push({ c: c.campania, cult: c.cultivo });
            }
        }
    });
    return options;
}

function updateCultivos(preselect) {
    const loteId = document.getElementById('loteSelect').value;
    const sel    = document.getElementById('cultivoSelect');
    const aviso  = document.getElementById('cultivoSinCampania');
    // La campaña es obligatoria: ya no hay opción "sin cultivo específico".
    sel.innerHTML = '<option value="">' + (loteId ? '-- Elegí la campaña --' : '-- Seleccionar primero un lote --') + '</option>';
    if (aviso) aviso.hidden = true;
    if (loteId) {
        let options = cultivoOpciones(loteId);

        // Si hay una preselección que no está en la lista (ej: un cultivo viejo), la agregamos
        if (preselect && !options.some(o => (o.c + ' | ' + o.cult) === preselect)) {
            const parts = preselect.split(' | ');
            if (parts.length === 2) options.push({ c: parts[0], cult: parts[1] });
        }

        options.forEach(opt => {
            const val = opt.c + ' | ' + opt.cult;
            const isSel = (preselect === val) ? 'selected' : '';
            sel.innerHTML += `<option value="${val}" ${isSel}>${val}</option>`;
        });
        
        // Si editOp no pasa un preselect y es un nuevo registro, intentamos preseleccionar el primero
        if (!preselect && options.length === 1 && !window.isEditingMode) {
            sel.value = options[0].c + ' | ' + options[0].cult;
        }
        if (aviso) aviso.hidden = options.length > 0;
    }
}

/* ───── Multilote: el mismo gasto en varios lotes ─────
   Los campos llevan el id del lote como clave (multi_ha[12]) para que el
   servidor no los desparee de los lotes tildados. Con el modo apagado quedan
   todos deshabilitados: un campo deshabilitado no se envía, y el servidor
   decide "multilote" justamente por la llegada de multi_lote[]. */
function esMulti() {
    const chk = document.getElementById('multiLoteCheck');
    return !!chk && chk.checked && document.getElementById('opAction').value === 'add';
}

function escHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function renderMultiLotes() {
    const cont = document.getElementById('multiLoteLista');
    if (!cont) return;
    const fmtHa = n => n.toLocaleString('es-AR', { maximumFractionDigits: 2 });
    cont.innerHTML = lotesRaw.map(l => {
        const sup = parseFloat(l.superficie) || 0;
        const opciones = cultivoOpciones(l.id);
        const cults = opciones.map((o, i) => {
            const val = o.c + ' | ' + o.cult;
            return `<option value="${escHtml(val)}" ${i === 0 ? 'selected' : ''}>${escHtml(val)}</option>`;
        }).join('');
        const actual = opciones.length ? ` · ${escHtml(opciones[0].cult)} ${escHtml(opciones[0].c)}` : '';
        // El cultivo actual del lote: con él se arman los botones "todo el maíz".
        const grupo = opciones.length ? opciones[0].cult + ' ' + opciones[0].c : '';
        return `
        <div class="multi-lote-row ml-fila" data-sup="${sup}" data-nombre="${escHtml(l.nombre.toLowerCase())}" data-grupo="${escHtml(grupo)}">
            <div class="ml-linea">
                <label class="ml-nombre">
                    <input type="checkbox" class="ml-check" name="multi_lote[${l.id}]" value="1" onchange="toggleFormMode()">
                    <span class="ml-nombre-txt">
                        <b title="${escHtml(l.nombre)}">${escHtml(l.nombre)}</b>
                        <small>${fmtHa(sup)} ha${actual}</small>
                    </span>
                </label>
                <span class="ml-ha">
                    <input type="number" step="0.01" min="0" name="multi_ha[${l.id}]" value="${sup}" title="Hectáreas de este lote" aria-label="Hectáreas de ${escHtml(l.nombre)}" oninput="updateCostoPreview(); resumirMultiLotes();">
                    <span>ha</span>
                </span>
            </div>
            <select name="multi_cultivo[${l.id}]" class="ml-campania" aria-label="Campaña y cultivo de ${escHtml(l.nombre)}">
                <option value="">${opciones.length ? '-- Elegí la campaña --' : '-- Sin campaña: asignala en Lotes --'}</option>${cults}
            </select>
        </div>`;
    }).join('');

    // Al abrir de nuevo, la búsqueda y el filtro arrancan limpios.
    const buscar = document.getElementById('multiLoteBuscar');
    if (buscar) buscar.value = '';
    const solo = document.getElementById('multiLoteSolo');
    if (solo) solo.checked = false;
    renderGruposMultiLotes();
}

/* Un botón por cultivo actual ("Maíz 25/26 · 8 lotes"): un toque tilda todos
   esos lotes, otro los destilda. Con uno solo no hace falta: para eso está "Todos". */
function renderGruposMultiLotes() {
    const cont = document.getElementById('multiLoteGrupos');
    if (!cont) return;
    const cuenta = {};
    document.querySelectorAll('.multi-lote-row').forEach(r => { cuenta[r.dataset.grupo] = (cuenta[r.dataset.grupo] || 0) + 1; });
    const grupos = Object.keys(cuenta).sort((a, b) => (a === '') - (b === '') || a.localeCompare(b, 'es'));
    cont.innerHTML = grupos.length < 2 ? '' : grupos.map(g =>
        `<button type="button" class="ml-grupo" data-grupo="${escHtml(g)}" onclick="marcarGrupoMultiLotes(this.dataset.grupo)">
            ${escHtml(g || 'Sin cultivo')} <small>· ${cuenta[g]} ${cuenta[g] === 1 ? 'lote' : 'lotes'}</small></button>`).join('');
}

function filasDelGrupo(g) {
    return [...document.querySelectorAll('.multi-lote-row')].filter(r => r.dataset.grupo === g);
}

function marcarGrupoMultiLotes(g) {
    const filas = filasDelGrupo(g);
    const todos = filas.every(r => r.querySelector('.ml-check').checked);
    filas.forEach(r => r.querySelector('.ml-check').checked = !todos);
    toggleFormMode();
}

/* Búsqueda por nombre y "ver sólo los elegidos". Lo que se oculta sigue
   tildado: sólo se saca de la vista. */
function filtrarMultiLotes() {
    const q = (document.getElementById('multiLoteBuscar') || {}).value || '';
    const solo = (document.getElementById('multiLoteSolo') || {}).checked;
    const t = q.trim().toLowerCase();
    document.querySelectorAll('.multi-lote-row').forEach(r => {
        const coincide = !t || r.dataset.nombre.includes(t);
        const elegido = r.querySelector('.ml-check').checked;
        r.style.display = coincide && (!solo || elegido) ? '' : 'none';
    });
}

// "Todos" y "Ninguno" actúan sobre lo que se ve: buscar "norte" y tocar Todos tilda los del norte.
function marcarMultiLotes(on) {
    document.querySelectorAll('.multi-lote-row').forEach(r => {
        if (r.style.display !== 'none') r.querySelector('.ml-check').checked = on;
    });
    toggleFormMode();
}

function resumirMultiLotes() {
    const el = document.getElementById('multiLoteResumen');
    if (!el) return;
    const elegidos = multiLotesElegidos();
    const total = document.querySelectorAll('.multi-lote-row').length;
    const ha = elegidos.reduce((s, d) => s + d.ha, 0);
    el.innerHTML = elegidos.length
        ? `<b>${elegidos.length} de ${total} lotes</b> · ${ha.toLocaleString('es-AR', { maximumFractionDigits: 2 })} ha`
        : 'Ningún lote elegido';
    // Cada botón de cultivo muestra si sus lotes están todos, algunos o ninguno.
    document.querySelectorAll('.ml-grupo').forEach(b => {
        const filas = filasDelGrupo(b.dataset.grupo);
        const n = filas.filter(r => r.querySelector('.ml-check').checked).length;
        b.classList.toggle('on', n > 0 && n === filas.length);
        b.classList.toggle('parcial', n > 0 && n < filas.length);
        b.setAttribute('aria-pressed', n > 0 && n === filas.length ? 'true' : 'false');
    });
    // Con "ver sólo los elegidos", un lote que se destilda desaparece de la vista.
    if ((document.getElementById('multiLoteSolo') || {}).checked) filtrarMultiLotes();
}

// Lotes tildados con sus hectáreas (vacío o 0 = toda la superficie, igual que el servidor).
function multiLotesElegidos() {
    return [...document.querySelectorAll('.multi-lote-row')]
        .filter(row => row.querySelector('input[type=checkbox]').checked)
        .map(row => {
            const sup = parseFloat(row.dataset.sup) || 0;
            const ha  = parseFloat(row.querySelector('input[type=number]').value) || 0;
            return { sup, ha: ha > 0 ? ha : sup };
        });
}

function aplicarModoMulti() {
    const multi = esMulti();
    const cont  = document.getElementById('multiLoteContainer');
    if (cont) {
        cont.style.display = multi ? 'flex' : 'none';
        cont.querySelectorAll('.multi-lote-row').forEach(row => {
            const chk = row.querySelector('input[type=checkbox]');
            chk.disabled = !multi;
            const on = multi && chk.checked;
            row.querySelectorAll('input[type=number], select').forEach(el => el.disabled = !on);
            row.classList.toggle('on', on);
        });
        resumirMultiLotes();
    }
    // El lote, el cultivo y las hectáreas pasan a ser de cada fila de la lista.
    document.getElementById('loteSelect').required = !multi;
    document.getElementById('cultivoSelect').required = !multi;
    document.getElementById('loteSimpleWrap').style.display     = multi ? 'none' : 'flex';
    document.getElementById('cultivoWrap').style.display        = multi ? 'none' : 'flex';
    document.getElementById('divHectareasInsumo').style.display = multi ? 'none' : 'flex';
    document.getElementById('divCantHaLabor').style.display     = multi ? 'none' : 'flex';
    if (multi) {
        document.getElementById('cantHaLabor').required = false;
        // Las cargas son de una aplicación en un lote: repartidas no significan nada.
        const divCargas = document.getElementById('divCargas');
        if (divCargas) divCargas.style.display = 'none';
    }
}

function validarMultiLote() {
    if (esMulti() && multiLotesElegidos().length === 0) {
        alert('Tildá al menos un lote para repartir el gasto.');
        return false;
    }
    // Cada lote tildado tiene que ir con su campaña.
    if (esMulti()) {
        const sinCamp = [...document.querySelectorAll('.multi-lote-row')]
            .filter(r => r.querySelector('.ml-check').checked && !r.querySelector('.ml-campania').value)
            .map(r => r.querySelector('.ml-nombre-txt b').textContent);
        if (sinCamp.length) {
            alert('Falta la campaña de: ' + sinCamp.join(', ') +
                  '.\nSi un lote no tiene ninguna, asignásela primero en Lotes.');
            return false;
        }
    }
    return true;
}

/* ───── Un solo envío por formulario ─────
   Con señal lenta se apretaba Guardar dos veces y el gasto quedaba duplicado.
   El botón se traba al primer envío, y el servidor además descarta un
   segundo envío con el mismo envio_id (ver el POST). */
function nuevoEnvioGasto() {
    document.getElementById('opEnvioId').value =
        Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
    const btn = document.getElementById('opGuardarBtn');
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-save"></i> Guardar';
}
function enviarGasto(form) {
    if (!validarMultiLote()) return false;
    if (form.dataset.enviando === '1') return false;
    form.dataset.enviando = '1';
    const btn = document.getElementById('opGuardarBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando…';
    return true;
}
// Volver con "atrás" puede mostrar la página guardada con el botón trabado.
// Se destraba, pero con el MISMO envio_id: si se reenvía, el servidor lo frena.
window.addEventListener('pageshow', () => {
    const form = document.getElementById('opForm');
    const btn  = document.getElementById('opGuardarBtn');
    if (!form || !btn) return;
    delete form.dataset.enviando;
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-save"></i> Guardar';
});

/* ───── Toggle campo libre "Otros" ───── */
function toggleGrupoDesc() {
    const g    = document.getElementById('grupoGastoSelect').value;
    const cont = document.getElementById('grupoDescContainer');
    const inp  = document.getElementById('grupoDescInput');
    if (g === 'otros') {
        cont.style.display = 'flex';
        inp.required = true;
    } else {
        cont.style.display = 'none';
        inp.required = false;
    }
    aplicarModoPrecioLabor();
}

/* ───── "Otros": precio por ha o monto total ─────
   Sólo en Otros Gastos se puede cargar el total (la luz, un flete) y el
   servidor lo divide por las ha. Los demás grupos siguen siempre por ha. */
function precioLaborEsTotal() {
    const sel = document.getElementById('modoPrecioLabor');
    return document.getElementById('grupoGastoSelect').value === 'otros'
        && !!sel && sel.value === 'total';
}
function aplicarModoPrecioLabor() {
    const esOtros = document.getElementById('grupoGastoSelect').value === 'otros';
    const sel = document.getElementById('modoPrecioLabor');
    const antes = sel.dataset.antes || 'ha';
    if (!esOtros) sel.value = 'ha';
    document.getElementById('divModoPrecioLabor').style.display = esOtros ? 'flex' : 'none';
    // Al salir de "monto total", los insumos vuelven a cargarse por ha.
    if (antes === 'total' && sel.value !== 'total') document.getElementById('modoCalculoSelect').value = 'ha';
    sel.dataset.antes = sel.value;
    toggleFormMode();
}
/* Etiquetas según "monto total": la labor pide el monto; cada insumo, su
   cantidad total y su monto total (el servidor saca el precio unitario). */
function etiquetasMontoTotal() {
    const total = precioLaborEsTotal();
    const modoCalc = document.getElementById('modoCalculoSelect');
    if (total) modoCalc.value = 'total';
    // Con monto total, las ha de la labor arrancan con las del lote (editables;
    // tocadas a mano, se respetan). En receta ya siguen a las aplicadas.
    const cantLabor = document.getElementById('cantHaLabor');
    if (total && !cantLabor.dataset.tocado) cantLabor.value = haLaborPorDefecto();
    document.getElementById('lblPrecioLabor').dataset.base = total ? 'Monto total' : 'Precio / Ha.';
    document.getElementById('priceHaLabor').placeholder = total ? 'Ej: 850000' : 'Ej: 4500';
    document.querySelectorAll('#insumosContainer .price-ins-input').forEach(inp => {
        const lbl = inp.parentElement.querySelector('.lbl-moneda-precio');
        if (lbl) lbl.dataset.base = total ? 'Monto total' : 'Precio unit.';
        inp.placeholder = total ? 'Ej: 1200' : 'Ej: 6.50';
    });
    sincronizarLabelsMoneda();
    return total;
}

/* ───── Toggle requeridos en filas de insumo ───── */
function setInsumoRowsRequired(required) {
    document.querySelectorAll('#insumosContainer select, #insumosContainer .cant-ins-input, #insumosContainer .price-ins-input').forEach(el => {
        el.required = required;
    });
}

/* ───── Toggle Labor / Insumo ───── */
function toggleFormMode() {
    const mode      = document.getElementById('tipoCompSelect').value;
    const secLabor  = document.getElementById('sectionLabor');
    const secInsumo = document.getElementById('sectionInsumo');
    const provInput = document.getElementById('proveedorInput');
    const cantLabor = document.getElementById('cantHaLabor');
    const priceLabor= document.getElementById('priceHaLabor');
    const divCargas = document.getElementById('divCargas');
    const modoCalculoContainer = document.getElementById('modoCalculoContainer');

    if (mode === 'labor') {
        secLabor.style.display  = 'flex';
        secInsumo.style.display = 'none';
        if(modoCalculoContainer) modoCalculoContainer.style.display = 'none';
        provInput.required = cantLabor.required = priceLabor.required = true;
        if(divCargas) divCargas.style.display = 'none';
        setInsumoRowsRequired(false);  // ✔ deshabilitar required en insumos ocultos
    } else if (mode === 'insumo') {
        secLabor.style.display  = 'none';
        secInsumo.style.display = 'flex';
        if(modoCalculoContainer) modoCalculoContainer.style.display = 'flex';
        provInput.required = cantLabor.required = priceLabor.required = false;
        if(divCargas) divCargas.style.display = 'none';
        setInsumoRowsRequired(true);   // ✔ reactivar required en insumos visibles
    } else if (mode === 'receta_labor') {
        secLabor.style.display  = 'flex';
        secInsumo.style.display = 'flex';
        if(modoCalculoContainer) modoCalculoContainer.style.display = 'flex';
        provInput.required = cantLabor.required = priceLabor.required = true;
        if(divCargas) divCargas.style.display = 'flex';
        setInsumoRowsRequired(true);   // ✔ reactivar required en insumos visibles
    }

    // "Otros" con monto total: los insumos van siempre en total, no hay que elegirlo.
    if (etiquetasMontoTotal() && modoCalculoContainer) modoCalculoContainer.style.display = 'none';

    const modoCalculo = document.getElementById('modoCalculoSelect') ? document.getElementById('modoCalculoSelect').value : 'ha';
    document.querySelectorAll('.lbl-cant-ins').forEach(lbl => {
        lbl.textContent = (modoCalculo === 'total') ? 'Cant. Total' : 'Cant/Ha';
    });

    /* En receta, las hectáreas de la labor siguen a las aplicadas mientras no se
       toquen a mano. Antes quedaban bloqueadas en el total del lote y no se podía
       cargar una aplicación en parte del lote. */
    const lblCantHa = document.getElementById('lblCantHaLabor');
    if (mode === 'receta_labor') {
        if (!cantLabor.dataset.tocado) cantLabor.value = haLaborPorDefecto();
        if (lblCantHa) lblCantHa.innerHTML = 'Hectáreas de la labor <small style="color:var(--text-muted);">(las aplicadas; podés cambiarlas)</small>';
    } else if (precioLaborEsTotal()) {
        if (lblCantHa) lblCantHa.innerHTML = 'Hectáreas <small style="color:var(--text-muted);">(las del lote; podés cambiarlas)</small>';
    } else {
        if (lblCantHa) lblCantHa.textContent = 'Cantidad de Has.';
    }
    cantLabor.readOnly = false;
    cantLabor.style.opacity = '';
    cantLabor.style.cursor = '';

    // Vista previa del Excel y ancho del modal (solo para recetas).
    const previewWrap = document.getElementById('recetaPreviewWrap');
    const modalPanel  = document.querySelector('#addOpModal .modal-panel');
    // Con varios lotes no hay una receta sola: cada lote baja la suya desde el listado.
    if (previewWrap) previewWrap.style.display = (mode === 'receta_labor' && !esMulti()) ? 'flex' : 'none';
    if (modalPanel)  modalPanel.style.maxWidth = (mode === 'receta_labor') ? '760px' : '520px';

    aplicarModoMulti();
    updateCostoPreview();
}

/* ───── Autocompletar hectáreas con la superficie del lote ───── */
function prefillHectareasFromLote() {
    const lote = lotesRaw.find(l => l.id == document.getElementById('loteSelect').value);
    const sup  = lote ? parseFloat(lote.superficie) : '';
    const hectField = document.getElementById('hectareasInsumo');
    if (hectField) hectField.value = sup;
    // En receta, la labor arranca con las hectáreas aplicadas (si no se tocó a mano).
    const mode = document.getElementById('tipoCompSelect').value;
    const cantLabor = document.getElementById('cantHaLabor');
    if ((mode === 'receta_labor' || precioLaborEsTotal()) && cantLabor && !cantLabor.dataset.tocado) cantLabor.value = haLaborPorDefecto();
    updateCostoPreview();
}

/* Las hectáreas de la labor en una receta, si no se tocaron a mano: las aplicadas
   (o el lote entero si todavía no hay hectáreas cargadas). */
function haLaborPorDefecto() {
    const hect = parseFloat((document.getElementById('hectareasInsumo') || {}).value);
    if (hect > 0) return hect;
    const lote = lotesRaw.find(l => l.id == document.getElementById('loteSelect').value);
    return lote ? parseFloat(lote.superficie) : '';
}
document.addEventListener('DOMContentLoaded', () => {
    const cantLabor = document.getElementById('cantHaLabor');
    const hect = document.getElementById('hectareasInsumo');
    // Tocadas a mano, dejan de seguir a las aplicadas.
    if (cantLabor) cantLabor.addEventListener('input', () => { cantLabor.dataset.tocado = '1'; });
    if (hect) hect.addEventListener('input', () => {
        if (document.getElementById('tipoCompSelect').value === 'receta_labor' && !cantLabor.dataset.tocado) {
            cantLabor.value = haLaborPorDefecto();
        }
        updateCostoPreview();
    });
});

/* ───── Preview costo calculado ───── */
function updateCostoPreview() {
    const mode   = document.getElementById('tipoCompSelect').value;
    // Los lotes a los que va el gasto, con la misma cuenta que hace el servidor:
    // ha = las de los insumos; labor = las ha trabajadas (en receta, el total del lote).
    let destinos;
    if (esMulti()) {
        destinos = multiLotesElegidos().map(d => ({ ...d, labor: mode === 'receta_labor' ? d.sup : d.ha }));
    } else {
        const lote = lotesRaw.find(l => l.id == document.getElementById('loteSelect').value);
        const sup  = lote ? parseFloat(lote.superficie) : 0;
        // Hectáreas declaradas en el gasto (default = superficie del lote).
        const hectField = document.getElementById('hectareasInsumo');
        const hect = (hectField && parseFloat(hectField.value) > 0) ? parseFloat(hectField.value) : sup;
        destinos = [{ sup, ha: hect, labor: parseFloat(document.getElementById('cantHaLabor').value) || 0 }];
    }
    let costo = 0;
    const hint = document.getElementById('hintPrecioHa');
    if (hint) hint.hidden = true;
    if (mode === 'labor' || mode === 'receta_labor') {
        const price = parseFloat(document.getElementById('priceHaLabor').value) || 0;
        if (precioLaborEsTotal()) {
            // Monto total: se reparte por las ha de la labor de todos los lotes, como el servidor.
            const haLabor = destinos.reduce((s, d) => s + d.labor, 0);
            if (haLabor > 0) {
                costo += price;
                if (hint && price > 0) {
                    const sim = document.getElementById('monedaSelect')?.value === 'ARS' ? '$' : 'US$';
                    const fmt = n => n.toLocaleString('es-AR', {minimumFractionDigits:2, maximumFractionDigits:2});
                    hint.textContent = `= ${sim} ${fmt(price / haLabor)} por ha (${fmt(haLabor)} ha)`;
                    hint.hidden = false;
                }
            }
        } else {
            destinos.forEach(d => costo += d.labor * price);
        }
    }
    if (mode === 'insumo' || mode === 'receta_labor') {
        const modoCalculo = document.getElementById('modoCalculoSelect') ? document.getElementById('modoCalculoSelect').value : 'ha';
        // En "Cant. Total" se divide por las ha de TODOS los lotes, igual que el servidor.
        const haTotal = destinos.reduce((s, d) => s + d.ha, 0);
        const factor = (modoCalculo === 'total' && haTotal > 0) ? haTotal : 1;

        const rows = document.querySelectorAll('.insumo-row');
        const montoTotal = precioLaborEsTotal();
        rows.forEach(r => {
            const cant = (parseFloat(r.querySelector('.cant-ins-input').value) || 0) / factor;
            const price = parseFloat(r.querySelector('.price-ins-input').value) || 0;
            // "Otros" con monto total: el campo de precio ya es el total del insumo.
            if (montoTotal) { if (cant > 0 && haTotal > 0) costo += price; }
            else costo += (cant * price * haTotal);
        });
    }
    const prev = document.getElementById('costoPreview');
    const val  = document.getElementById('costoPreviewVal');
    if (costo > 0) {
        prev.style.display = 'block';
        val.textContent    = '$' + costo.toLocaleString('es-AR', {minimumFractionDigits:2, maximumFractionDigits:2})
                           + (destinos.length > 1 ? ` (${destinos.length} lotes)` : '');
    } else {
        prev.style.display = 'none';
    }

    renderRecetaPreview();
}

/* ───── Vista previa del Excel de la receta (réplica en vivo) ───── */
function renderRecetaPreview() {
    const wrap = document.getElementById('recetaPreviewWrap');
    if (!wrap || document.getElementById('tipoCompSelect').value !== 'receta_labor') return;
    const cont = document.getElementById('recetaPreview');

    const fmt = (n, d = 2) => (parseFloat(n) || 0).toLocaleString('es-AR', { minimumFractionDigits: d, maximumFractionDigits: d });

    // Datos base
    const lote  = lotesRaw.find(l => l.id == document.getElementById('loteSelect').value);
    const loteNombre = lote ? lote.nombre.toUpperCase() : '—';
    const totalHa = lote ? parseFloat(lote.superficie) : 0;                 // total lote → labor
    const hectField = document.getElementById('hectareasInsumo');
    const haAplic = (hectField && parseFloat(hectField.value) > 0) ? parseFloat(hectField.value) : totalHa;  // insumos
    const cargas  = parseInt(document.getElementById('cargasInput')?.value) || 1;
    const haPorCarga = cargas > 0 ? (haAplic / cargas) : haAplic;
    const esSectorizada = haAplic < totalHa - 0.001;

    // Labor
    const gSel = document.getElementById('grupoGastoSelect');
    const gDesc = document.getElementById('grupoDescInput').value.trim();
    const titulo = (gDesc || (gSel ? gSel.options[gSel.selectedIndex].text.replace(/[^\wáéíóúñ\s/]/gi, '').trim() : 'RECETA')).toUpperCase();
    // La labor sobre las hectáreas que dice el campo (por defecto, las aplicadas).
    const laborHa     = parseFloat(document.getElementById('cantHaLabor').value) || haAplic;
    const laborCampo  = parseFloat(document.getElementById('priceHaLabor').value) || 0;
    // En "Otros" con monto total, el campo es el total: la receta muestra el precio/ha.
    const laborPrecio = (precioLaborEsTotal() && laborHa > 0) ? laborCampo / laborHa : laborCampo;
    const laborTotal  = laborPrecio * laborHa;

    // Fecha
    const fRaw = document.getElementById('fechaInput').value;
    const fecha = fRaw ? fRaw.split('-').reverse().join('/') : '';

    // Modo de cálculo de insumos (igual que en el costo estimado)
    const modoCalculo = document.getElementById('modoCalculoSelect')?.value || 'ha';
    const factor = (modoCalculo === 'total' && haAplic > 0) ? haAplic : 1;

    // Estilos de celdas (definidos ANTES del bucle: se usan dentro de él)
    const th = 'background:#0f172a;color:#fff;font-weight:bold;text-align:center;padding:5px 7px;border:1px solid #1a1a2e;';
    const td = 'text-align:center;padding:4px 7px;border:1px solid var(--text-muted);color:#0f172a;';

    // Insumos
    let filas = '';
    let totalInsumos = 0;
    document.querySelectorAll('#insumosContainer .insumo-row').forEach(r => {
        const sel = r.querySelector('select');
        const libre = r.querySelector('.libre-input');
        // Si hay texto manual cargado, ese nombre manda (insumo sin descontar stock).
        // Si no, se usa el nombre del insumo de stock seleccionado.
        let nombre = (libre && libre.value) ? libre.value.trim() : '';
        if (!nombre && sel && sel.value && sel.value !== 'manual') {
            nombre = (sel.options[sel.selectedIndex].text.split(' — ')[0] || '').trim();
        }
        const cantHa = (parseFloat(r.querySelector('.cant-ins-input').value) || 0) / factor;
        const cantCampo = parseFloat(r.querySelector('.cant-ins-input').value) || 0;
        const precioCampo = parseFloat(r.querySelector('.price-ins-input').value) || 0;
        // "Otros" con monto total: el campo es el total del insumo → precio unitario.
        const precio = precioLaborEsTotal() ? (cantCampo > 0 ? precioCampo / cantCampo : 0) : precioCampo;
        if (!nombre && cantHa === 0) return; // fila vacía
        const cantCarga = cantHa * haPorCarga;
        const cantTotal = cantHa * haAplic;
        const costo = cantTotal * precio;
        totalInsumos += costo;
        filas += `<tr>
            <td style="${td}text-align:left;">${nombre ? nombre.toUpperCase() : '—'}</td>
            <td style="${td}">${fmt(cantHa, 3)}</td>
            <td style="${td}">${fmt(cantCarga)}</td>
            <td style="${td}">${fmt(cantTotal)}</td>
            <td style="${td}">${fmt(precio)}</td>
            <td style="${td}">${fmt(costo)}</td>
        </tr>`;
    });

    const grandTotal = totalInsumos + laborTotal;
    const grandTotalHa = haAplic > 0 ? (grandTotal / haAplic) : 0;

    cont.innerHTML = `
    <div style="font-family:Arial,sans-serif;font-size:12px;color:#0f172a;min-width:560px;">
        <div style="background:#ffff00;color:#ff0000;font-weight:bold;text-align:center;padding:6px;border:1px solid #1a1a2e;font-size:15px;">${titulo}</div>
        <div style="background:#ffff00;color:#ff0000;font-weight:bold;text-align:center;padding:4px;border:1px solid #1a1a2e;border-top:none;font-size:12px;">INSUMOS UTILIZADOS Y LABOR</div>

        <table style="border-collapse:collapse;width:100%;margin-top:8px;">
            <tr>
                <td colspan="3" style="background:#e6e6e6;color:#ff0000;font-weight:bold;text-align:center;padding:5px;border:1px solid #1a1a2e;">${loteNombre}</td>
                <td colspan="2" style="font-weight:bold;text-align:right;padding:5px;border:1px solid #1a1a2e;">FECHA: ${fecha}</td>
            </tr>
            <tr>
                <td colspan="2" style="${td}text-align:left;">Sup. lote: <b>${fmt(totalHa)} ha</b></td>
                <td colspan="3" style="${td}text-align:right;">Ha aplicadas: <b>${fmt(haAplic)} ha</b>${esSectorizada ? ' <span style="color:#ff0000;">· SECTORIZADA</span>' : ''}</td>
            </tr>
        </table>

        <table style="border-collapse:collapse;width:100%;margin-top:8px;">
            <tr>
                <th style="${th}">DETALLE LABOR</th><th style="${th}">CARGAS</th>
                <th style="${th}">HA/CARGA</th><th style="${th}">HA APLIC.</th><th style="${th}">TOTAL HA LOTE</th>
            </tr>
            <tr>
                <td style="${td}font-weight:bold;">${titulo}</td>
                <td style="${td}">${cargas}</td>
                <td style="${td}">${fmt(haPorCarga)}</td>
                <td style="${td}">${fmt(haAplic)}</td>
                <td style="${td}">${fmt(totalHa)}</td>
            </tr>
        </table>

        <table style="border-collapse:collapse;width:100%;margin-top:8px;">
            <tr>
                <th style="${th}text-align:left;">PRODUCTO</th><th style="${th}">/HA</th>
                <th style="${th}">POR CARGA</th><th style="${th}">TOTALES</th>
                <th style="${th}">PRECIO USD</th><th style="${th}">COSTO TOTAL</th>
            </tr>
            ${filas || `<tr><td colspan="6" style="${td}color:#64748b;">Sin insumos cargados</td></tr>`}
            <tr>
                <td colspan="5" style="text-align:right;font-weight:bold;background:#f1f5f9;border:1px solid var(--text-muted);border-top:2px solid #000;padding:5px 7px;">TOTAL INSUMOS</td>
                <td style="${td}font-weight:bold;background:#f1f5f9;border-top:2px solid #000;">${fmt(totalInsumos)}</td>
            </tr>
        </table>

        <table style="border-collapse:collapse;width:100%;margin-top:8px;">
            <tr><th style="${th}text-align:left;">LABOR</th><th style="${th}">USD/HA</th><th style="${th}">TOTAL</th></tr>
            <tr>
                <td style="${td}text-align:left;">${titulo} (${fmt(laborHa)} ha)</td>
                <td style="${td}">${fmt(laborPrecio)}</td>
                <td style="${td}">${fmt(laborTotal)}</td>
            </tr>
        </table>

        <table style="border-collapse:collapse;width:100%;margin-top:8px;">
            <tr>
                <td style="background:#ffff00;font-weight:bold;padding:6px 7px;border:1px solid #1a1a2e;width:40%;">COSTO TOTAL (USD)</td>
                <td style="background:#ffff00;font-weight:bold;text-align:center;padding:6px 7px;border:1px solid #1a1a2e;width:30%;">${fmt(grandTotal)}</td>
                <td style="background:#ffff00;font-weight:bold;text-align:center;padding:6px 7px;border:1px solid #1a1a2e;width:15%;">USD/HA</td>
                <td style="background:#ffff00;font-weight:bold;text-align:center;padding:6px 7px;border:1px solid #1a1a2e;width:15%;">${fmt(grandTotalHa)}</td>
            </tr>
        </table>
    </div>`;
}

// Attach preview listeners
['cantHaLabor','priceHaLabor','loteSelect','cargasInput','grupoDescInput','fechaInput','proveedorInput'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('input', updateCostoPreview);
});
['grupoGastoSelect','cultivoSelect'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('change', updateCostoPreview);
});

/* ───── Abrir modal vacío ───── */
function openAddModal() {
    document.getElementById('opModalTitle').innerText = '➕ Registrar Gasto / Labor';
    document.getElementById('opAction').value = 'add';
    delete document.getElementById('opForm').dataset.enviando;
    nuevoEnvioGasto();
    document.getElementById('opId').value     = '';
    document.getElementById('fechaInput').value = '<?= date('Y-m-d') ?>';
    // Reset selects
    document.getElementById('grupoGastoSelect').value = 'siembra';
    document.getElementById('tipoCompSelect').value   = 'labor';
    document.getElementById('modoPrecioLabor').value  = 'ha';
    document.getElementById('loteSelect').value       = '';
    document.getElementById('grupoDescInput').value   = '';
    document.getElementById('proveedorInput').value   = '';
    document.getElementById('cantHaLabor').value      = '';
    document.getElementById('priceHaLabor').value     = '';
    document.getElementById('hectareasInsumo').value  = '';
    document.getElementById('insumosContainer').innerHTML = '';
    delete document.getElementById('cantHaLabor').dataset.tocado;
    // La moneda por defecto de una carga nueva es el dólar.
    const monSel = document.getElementById('monedaSelect');
    if (monSel) { monSel.value = 'USD'; sincronizarLabelsMoneda(); }
    const obs = document.getElementById('obsInput');
    if (obs) obs.value = '';
    const multiChk = document.getElementById('multiLoteCheck');
    if (multiChk) {
        multiChk.checked = false;
        document.getElementById('multiLoteToggleWrap').style.display = 'flex';
        renderMultiLotes();
    }
    addInsumoRow();
    updateCultivos();
    toggleGrupoDesc();
    toggleFormMode();
    document.getElementById('addOpModal').style.display = 'block';
    document.body.classList.add('modal-open');
}

/* ───── Abrir modal en modo edición ───── */
function editOp(op) {
    document.getElementById('opModalTitle').innerText = '✏️ Editar Gasto / Labor';
    document.getElementById('opAction').value = 'edit';
    delete document.getElementById('opForm').dataset.enviando;
    nuevoEnvioGasto();
    document.getElementById('opId').value     = op.id;

    document.getElementById('grupoGastoSelect').value = op.grupo_gasto;
    // Lo guardado es precio/ha: al editar se muestra así.
    document.getElementById('modoPrecioLabor').value  = 'ha';
    document.getElementById('grupoDescInput').value   = op.grupo_descripcion || '';
    document.getElementById('tipoCompSelect').value   = (op.tipo_componente === 'multi_insumo') ? 'insumo' : op.tipo_componente;
    document.getElementById('loteSelect').value       = op.lote_id;
    document.getElementById('fechaInput').value       = op.fecha;
    // La moneda guardada. Antes no se ponía y un gasto en dólares, al
    // editarlo, se volvía a guardar en la moneda que mostrara el select.
    const monSel = document.getElementById('monedaSelect');
    if (monSel) { monSel.value = (op.moneda === 'ARS') ? 'ARS' : 'USD'; sincronizarLabelsMoneda(); }
    const obs = document.getElementById('obsInput');
    if (obs) obs.value = op.observaciones || '';
    // Las hectáreas de la labor guardadas mandan: no seguir a las aplicadas.
    document.getElementById('cantHaLabor').dataset.tocado = '1';
    // Una operación es de un solo lote: al editar no se reparte.
    const multiChk = document.getElementById('multiLoteCheck');
    if (multiChk) {
        multiChk.checked = false;
        document.getElementById('multiLoteToggleWrap').style.display = 'none';
    }

    // Cultivo
    const cultStr = [op.campania_operacion, op.cultivo_operacion].filter(Boolean).join(' | ');
    updateCultivos(cultStr);

    if (op.tipo_componente === 'labor' || op.tipo_componente === 'receta_labor') {
        document.getElementById('proveedorInput').value = op.proveedor_servicio || '';
        document.getElementById('cantHaLabor').value   = op.cantidad_ha;
        document.getElementById('priceHaLabor').value  = op.precio_unitario;
        if(document.getElementById('cargasInput')) {
            document.getElementById('cargasInput').value = op.cargas || '';
        }
    }
    if (op.tipo_componente !== 'labor') {
        // Hectáreas guardadas; si la operación es vieja (NULL), usar la superficie del lote.
        const hectField = document.getElementById('hectareasInsumo');
        if (hectField) {
            const lote = lotesRaw.find(l => l.id == op.lote_id);
            hectField.value = (op.hectareas !== null && op.hectareas !== undefined && op.hectareas !== '')
                ? parseFloat(op.hectareas)
                : (lote ? parseFloat(lote.superficie) : '');
        }
        document.getElementById('insumosContainer').innerHTML = '';
        if (op.hijos_insumos && op.hijos_insumos.length > 0) {
            op.hijos_insumos.forEach(h => {
                addInsumoRow(h.insumo_id, h.cantidad_ha, h.precio_unitario, h.nombre_libre);
            });
        } else if (op.insumo_id) { // Legacy single insumo
            addInsumoRow(op.insumo_id, op.cantidad_ha, op.precio_unitario);
        } else {
            addInsumoRow();
        }
    }

    toggleGrupoDesc();
    toggleFormMode();
    document.getElementById('addOpModal').style.display = 'block';
    document.body.classList.add('modal-open');
}

/* ───── Replicar: el mismo gasto como uno nuevo ─────
   Abre el formulario lleno con los datos de otro gasto (insumos, dosis,
   precios, proveedor) para cambiar lo que haga falta —el lote, la fecha— y
   guardarlo como gasto nuevo. El original no se toca. */
function replicarOp(op) {
    editOp(op);
    document.getElementById('opModalTitle').innerText = '📋 Replicar gasto';
    document.getElementById('opAction').value = 'add';
    document.getElementById('opId').value     = '';
    document.getElementById('fechaInput').value = '<?= date('Y-m-d') ?>';
    // Un gasto nuevo sí se puede repartir en varios lotes.
    const multiChk = document.getElementById('multiLoteCheck');
    if (multiChk) {
        document.getElementById('multiLoteToggleWrap').style.display = 'flex';
        renderMultiLotes();
    }
    toggleFormMode();
    updateCostoPreview();
    const modal = document.getElementById('addOpModal');
    if (modal) modal.dataset.sucio = '1';   // viene lleno: no cerrarlo sin preguntar
}

function closeOpModal() {
    document.getElementById('addOpModal').style.display = 'none';
    document.body.classList.remove('modal-open');
}

// Tocar afuera no cierra un formulario con datos sin preguntar.
window.addEventListener('click', e => {
    const modal = document.getElementById('addOpModal');
    if (e.target === modal && window.apPuedeCerrar(modal)) closeOpModal();
});

/* ───── Init ───── */
document.addEventListener('DOMContentLoaded', () => {
    toggleGrupoDesc();
    toggleFormMode();
});
</script>

<?php /* El chat va en todas las pantallas de Agricultura: el motor contesta sobre
         la campaña, no sobre la pantalla, así que la pregunta "cuánto gasté en
         siembra" vale igual acá que en el panel. */ ?>
<?php require_once 'includes/chat_motor.php'; ?>
<?php require_once 'includes/footer.php'; ?>
