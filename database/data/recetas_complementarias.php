<?php

/*
 * Recetas que no existían en el sistema anterior (v1). `pizzeria:importar-v1` las aplica
 * solo donde la v1 no tiene receta; si algún día se capturan en la v1, se usa la de la v1.
 *
 * Cantidades en la unidad base del insumo (g, ml o pza) y nombres exactos de la v1.
 *  - 'sabores': lo que AGREGA cada sabor a la base del tamaño (la base sale de los demás sabores).
 *  - 'tamaños': receta completa de un tamaño sin sabores.
 *
 * Aprobadas por el negocio el 2026-12-17.
 */

$tamanos = ['Mediana 35 cm', 'Grande 40 cm', 'Familiar 45 cm', 'Cuadrada 35x25 cm', 'Napolitana 35 cm'];
$porTamano = fn (array $insumos) => array_combine($tamanos, array_map(
    fn (int $i) => array_map(fn (array $cantidades) => $cantidades[$i], $insumos),
    array_keys($tamanos),
));

return [
    'sabores' => [
        'Pizza' => [
            // Cantidades por tamaño: Mediana, Grande, Familiar, Cuadrada, Napolitana.
            'Salchicha' => $porTamano(['Salchicha' => [75, 100, 115, 90, 65]]),
            'Piñeso' => $porTamano([
                'Piña' => [90, 130, 160, 90, 90],
                'Queso mozzarella/análogo' => [10, 15, 20, 10, 5],
            ]),
            'Champiñones' => $porTamano(['Champiñones' => [60, 90, 110, 60, 50]]),
            'Quesos' => $porTamano([
                'Queso manchego' => [50, 70, 80, 50, 40],
                'Queso cheddar' => [50, 70, 80, 50, 40],
            ]),
            'Chorizo con piña' => $porTamano([
                'Chorizo' => [45, 90, 90, 35, 35],
                'Piña' => [90, 130, 160, 90, 90],
            ]),
        ],
    ],
    'tamaños' => [
        'Nuggets' => [
            'Orden de 8 piezas' => [
                'Nuggets de pollo' => 8,
                'Aceite para freír' => 40,
                'Hamburguesero' => 1,
                'Sobres Catsup' => 2,
            ],
        ],
    ],
];
