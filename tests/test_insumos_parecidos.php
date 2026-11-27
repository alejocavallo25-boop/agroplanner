<?php
/**
 * "¿Cuánto gasté de glifosato?" con "Glifo" y "Glifosato" cargados: antes ganaba
 * uno en silencio (o salía el total del rubro). Ahora se pregunta cuál.
 */

require_once __DIR__ . '/../includes/motor.php';

$cat = [
    ['id' => 1, 'nombre' => 'Glifo',             'unidad_medida' => 'lt'],
    ['id' => 2, 'nombre' => 'Glifosato',         'unidad_medida' => 'lt'],
    ['id' => 3, 'nombre' => 'Urea',              'unidad_medida' => 'kg'],
    ['id' => 4, 'nombre' => 'Semilla Soja DM46', 'unidad_medida' => 'kg'],
    ['id' => 5, 'nombre' => 'Cosechadora alquilada', 'unidad_medida' => ''],
];
$nombres = fn(array $r) => implode('|', array_map(fn($i) => $i['nombre'], $r['insumos']));

grupo('Insumos parecidos — cuáles se ofrecen');

es('"glifosato" trae los dos', 'Glifo|Glifosato', $nombres(motor_insumos_parecidos($cat, '¿cuánto gasté de glifosato?')));
es('"glifo" trae los dos', 'Glifo|Glifosato', $nombres(motor_insumos_parecidos($cat, 'cuánto usé de glifo')));
es('"urea" trae uno solo', 'Urea', $nombres(motor_insumos_parecidos($cat, 'cuántos kg de urea usé')));
es('"semillas" es el rubro, no un insumo', '', $nombres(motor_insumos_parecidos($cat, 'cuánto gasté en semillas')));
es('"soja" es el cultivo, no la semilla', '', $nombres(motor_insumos_parecidos($cat, 'cuánto gasté en soja')));
es('el lote no cuenta', '', $nombres(motor_insumos_parecidos($cat, 'cuánto gasté en Glifolandia', ['glifolandia'])));
es('una pregunta sin insumo no trae nada', '', $nombres(motor_insumos_parecidos($cat, 'cuál es mi margen')));

grupo('Insumos parecidos — el elegido entre «»');

$r = motor_insumos_parecidos($cat, '¿Cuánto gasté de «Glifo»?');
esVerdad('«Glifo» queda elegido', $r['elegido']);
es('y es ése solo', 'Glifo', $nombres($r));
es('«Glifo» y «Glifosato» son los dos', 'Glifo|Glifosato',
   $nombres(motor_insumos_parecidos($cat, '¿Cuánto gasté de «Glifo» y «Glifosato»?')));

grupo('Insumos parecidos — los botones');

$chips = motor_chips_elegir_insumo('¿Cuánto gasté de glifosato en la 25/26?', array_slice($cat, 0, 2),
                                   '¿cuánto gasté de glifosato en la 25/26?');
es('uno por insumo y uno con todos', 3, count($chips));
es('conserva el resto de la pregunta', '¿Cuánto gasté de «Glifo» en la 25/26?', $chips[0]);
es('el de todos juntos', '¿Cuánto gasté de «Glifo» y «Glifosato» en la 25/26?', $chips[2]);
esVerdad('tocar un botón ya no vuelve a preguntar',
   motor_insumos_parecidos($cat, $chips[0])['elegido']);

$junto = motor_insumo_de_lista(array_slice($cat, 0, 2));
es('los dos juntos se nombran juntos', 'Glifo y Glifosato', $junto['nombre']);
es('y van con los dos ids', '1,2', implode(',', $junto['id']));
