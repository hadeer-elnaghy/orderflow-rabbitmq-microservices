<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $items = [
            ['sku' => 'SKU-LAPTOP',   'name' => 'Pro Developer Laptop', 'stock_available' => 10, 'stock_reserved' => 0],
            ['sku' => 'SKU-KEYBOARD', 'name' => 'Mechanical Keyboard',  'stock_available' => 25, 'stock_reserved' => 0],
            ['sku' => 'SKU-MOUSE',    'name' => 'Ergonomic Mouse',      'stock_available' => 50, 'stock_reserved' => 0],
        ];

        foreach ($items as $item) {
            DB::table('inventory_items')->updateOrInsert(
                ['sku' => $item['sku']],
                array_merge($item, ['created_at' => now(), 'updated_at' => now()])
            );
        }
    }
}
