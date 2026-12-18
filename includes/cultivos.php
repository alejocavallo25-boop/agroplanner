<?php
/**
 * includes/cultivos.php
 * Helper de normalización del cultivo.
 *
 * cultivo_resolve(): devuelve el id de la fila canónica en `cultivos` que
 * corresponde a (usuario, lote, nombre, ciclo), creándola si no existe.
 * Es la ÚNICA puerta para asociar operaciones / ventas / campañas a un cultivo,
 * de modo que `cultivo_id` sea siempre la referencia real y el texto un snapshot.
 */

if (!function_exists('cultivo_resolve')) {
    /**
     * @return int|null  id del cultivo, o null si no hay cultivo identificable
     *                   (sin nombre o sin lote → se guarda cultivo_id NULL).
     */
    function cultivo_resolve(PDO $pdo, int $usuario_id, $lote_id, $nombre, $ciclo): ?int {
        $nombre  = trim((string)$nombre);
        $ciclo   = trim((string)$ciclo);
        $lote_id = (int)$lote_id;
        if ($nombre === '' || $lote_id <= 0) {
            return null;
        }

        // Insert-or-get atómico apoyado en el UNIQUE uk_cultivo (usuario,lote,nombre,ciclo).
        // Si ya existe, ON DUPLICATE KEY hace que LAST_INSERT_ID devuelva el id existente.
        $stmt = $pdo->prepare("
            INSERT INTO cultivos (usuario_id, lote_id, nombre, ciclo, estado, fecha_siembra)
            VALUES (?, ?, ?, ?, 'activo', CURDATE())
            ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)
        ");
        $stmt->execute([$usuario_id, $lote_id, $nombre, $ciclo]);
        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('cultivo_corregir')) {
    /**
     * Corrige el cultivo de un lote en UNA campaña: lo cargado con el cultivo
     * equivocado pasa al correcto, y la campaña equivocada se borra.
     *
     * Antes, corregir desde "Nueva campaña" sólo cambiaba el lote: la campaña
     * vieja quedaba activa y los gastos/entregas seguían en el cultivo viejo, que
     * así "volvía" en el formulario de gastos, el panel y los reportes. No se usa
     * para el doble cultivo (trigo y soja 2da en la misma campaña): ahí los dos
     * son reales y el formulario pregunta cuál de los dos casos es.
     * Debe correr dentro de la transacción de quien llama.
     *
     * @return array{gastos:int, entregas:int}
     */
    function cultivo_corregir(PDO $pdo, int $usuario_id, int $lote_id, string $ciclo, string $viejo, string $nuevo): array {
        $nuevo_id = cultivo_resolve($pdo, $usuario_id, $lote_id, $nuevo, $ciclo);
        $st = $pdo->prepare("SELECT id FROM cultivos WHERE usuario_id = ? AND lote_id = ? AND ciclo = ? AND nombre = ?");
        $st->execute([$usuario_id, $lote_id, $ciclo, $viejo]);
        $viejo_id = (int)($st->fetchColumn() ?: 0);
        if ($viejo_id === $nuevo_id) $viejo_id = 0;   // mismo cultivo (distinto sólo en mayúsculas): nada que mover

        // Los que apuntan a la campaña vieja, y los viejos sin id que la nombran.
        $ops = $pdo->prepare("UPDATE operaciones SET cultivo_id = ?, cultivo_operacion = ?
            WHERE usuario_id = ? AND lote_id = ? AND campania_operacion = ?
              AND (cultivo_id = ? OR (cultivo_id IS NULL AND cultivo_operacion = ?))");
        $ops->execute([$nuevo_id, $nuevo, $usuario_id, $lote_id, $ciclo, $viejo_id, $viejo]);

        $ven = $pdo->prepare("UPDATE produccion_ventas SET cultivo_id = ?, cultivo_vendido = ?
            WHERE usuario_id = ? AND lote_id = ? AND campania_vendida = ?
              AND (cultivo_id = ? OR (cultivo_id IS NULL AND cultivo_vendido = ?))");
        $ven->execute([$nuevo_id, $nuevo, $usuario_id, $lote_id, $ciclo, $viejo_id, $viejo]);

        if ($viejo_id) {
            // Alquileres imputados a ese cultivo.
            $pdo->prepare("UPDATE alquileres SET cultivo_id = ? WHERE usuario_id = ? AND cultivo_id = ?")
                ->execute([$nuevo_id, $usuario_id, $viejo_id]);
            // Ya no la usa nada: se borra, para que no siga apareciendo como activa.
            $pdo->prepare("DELETE FROM cultivos WHERE id = ? AND usuario_id = ?")->execute([$viejo_id, $usuario_id]);
        }
        return ['gastos' => $ops->rowCount(), 'entregas' => $ven->rowCount()];
    }
}
