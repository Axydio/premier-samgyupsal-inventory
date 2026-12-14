<?php
declare(strict_types=1);

/**
 * Sample Premier Samgyupsal inventory (from the original prototype).
 * expiry offsets are days from today (null = no expiry date). usage: [days_ago, quantity] kitchen-usage records.
 */
return [
    ['name' => 'Pork Belly',      'category' => 'Meat',      'unit' => 'kg',   'quantity' => 18.5, 'min_level' => 8,  'supplier' => 'Davao Meat Hub',        'expiry' => 12,   'usage' => [[1, 1.5], [2, 3.0], [4, 2.5]]],
    ['name' => 'Beef Short Ribs', 'category' => 'Meat',      'unit' => 'kg',   'quantity' => 7,    'min_level' => 6,  'supplier' => 'Davao Meat Hub',        'expiry' => 8,    'usage' => [[1, 1.0], [3, 2.0]]],
    ['name' => 'Chicken',         'category' => 'Meat',      'unit' => 'kg',   'quantity' => 10,   'min_level' => 7,  'supplier' => 'Golden Poultry',        'expiry' => 5,    'usage' => [[2, 1.5]]],
    ['name' => 'Kimchi',          'category' => 'Side Dish', 'unit' => 'kg',   'quantity' => 12,   'min_level' => 5,  'supplier' => 'Seoul Foods Davao',     'expiry' => 18,   'usage' => [[1, 1.0], [5, 2.0]]],
    ['name' => 'Lettuce',         'category' => 'Side Dish', 'unit' => 'pcs',  'quantity' => 8,    'min_level' => 10, 'supplier' => 'Baguio Fresh Produce',  'expiry' => 2,    'usage' => [[0, 2]]],
    ['name' => 'Ssamjang',        'category' => 'Sauce',     'unit' => 'tub',  'quantity' => 14,   'min_level' => 5,  'supplier' => 'Seoul Foods Davao',     'expiry' => 90,   'usage' => []],
    ['name' => 'Rice',            'category' => 'Supplies',  'unit' => 'kg',   'quantity' => 32,   'min_level' => 12, 'supplier' => 'Davao Grain Trading',   'expiry' => 180,  'usage' => [[1, 5.0], [3, 4.0], [6, 6.0]]],
    ['name' => 'Cooking Oil',     'category' => 'Supplies',  'unit' => 'L',    'quantity' => 9,    'min_level' => 10, 'supplier' => 'City Wholesale',        'expiry' => 150,  'usage' => []],
    ['name' => 'LPG',             'category' => 'Supplies',  'unit' => 'tank', 'quantity' => 4,    'min_level' => 2,  'supplier' => 'Davao Gas Depot',       'expiry' => null, 'usage' => []],
    ['name' => 'Iced Tea',        'category' => 'Beverage',  'unit' => 'L',    'quantity' => 0,    'min_level' => 6,  'supplier' => 'Davao Beverage Co.',    'expiry' => 30,   'usage' => []],
    ['name' => 'Garlic',          'category' => 'Side Dish', 'unit' => 'kg',   'quantity' => 3,    'min_level' => 4,  'supplier' => 'Baguio Fresh Produce',  'expiry' => -2,   'usage' => []],
];
