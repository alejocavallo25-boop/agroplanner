<?php
/**
 * Un insumo del catálogo cargado "sin descontar stock" desde el chat.
 *
 * Antes, aunque el productor eligiera escribirlo a mano, si el nombre era el de
 * uno cargado se vinculaba igual: descontaba stock y le ponía el precio del
 * catálogo. Ahora queda a mano y el precio se pregunta.
 */

require_once __DIR__ . '/../includes/motor.php';

grupo('Sin descontar stock — reconoce el pedido');

$dice = fn(string $f) => motor_dice_sin_stock($f) ? 'si' : 'no';
es('"sin descontar stock"', 'si', $dice('apliqué 2 lt de glifosato sin descontar stock'));
es('"que no descuente"', 'si', $dice('glifosato, que no descuente'));
es('"sin stock"', 'si', $dice('urea sin stock'));
es('"no descontar del stock"', 'si', $dice('no descontar del stock'));
es('el chip', 'si', $dice(MOTOR_INSUMO_LIBRE));
es('una carga común no lo pide', 'no', $dice('apliqué 2 lt de glifosato en el lote 3'));
es('preguntar por el stock no lo pide', 'no', $dice('cuánto stock tengo de urea'));

$alta = fn(string $f) => motor_pide_alta(motor_normalizar($f)) ? 'si' : 'no';
es('"que no descuente" no la vuelve pregunta', 'si', $alta('apliqué 2 lt de glifosato, que no descuente stock'));
es('"sin descontar stock" sigue siendo carga', 'si', $alta('fertilicé con 120 kg de urea sin descontar stock'));
es('"cuánto gasté" sigue siendo consulta', 'no', $alta('cuánto gasté en glifosato'));

grupo('Sin descontar stock — limpia el nombre');

es('saca la frase del final', 'Glifosato', motor_sin_frase_stock('Glifosato sin descontar stock'));
es('con coma y "que no descuente"', 'Urea', motor_sin_frase_stock('Urea, que no descuente'));
es('"sin stock"', 'Atrazina 90', motor_sin_frase_stock('Atrazina 90 sin stock'));
es('un nombre común queda igual', 'Glifosato 62', motor_sin_frase_stock('Glifosato 62'));

$cat = [['id' => 7, 'nombre' => 'Glifosato', 'unidad_medida' => 'lt', 'precio_usd' => 5]];
$d = motor_detectar_dosis('apliqué 2 lt de glifosato, que no descuente stock', $cat);
es('la coma corta el nombre del insumo', 'Glifosato', $d['insumo']['nombre'] ?? '');

grupo('Sin descontar stock — el precio se pregunta');

$pend = fn(array $s) => (string)motor_alta_paso_pendiente($s + ['que' => 'gasto']);
$s = ['grupo_gasto' => 'pulverizacion', 'lotes' => [3], 'tipo_componente' => 'insumo', 'moneda' => 'USD',
      'insumo_libre' => 1, 'insumo_id' => 0, 'insumo_nombre' => 'Glifosato', 'insumo_unidad' => 'lt',
      'insumo_dosis' => 2];
es('a mano, sin precio del catálogo: pregunta a cuánto', 'insumo_precio', $pend($s));
