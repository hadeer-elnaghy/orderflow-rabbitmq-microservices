<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class InventoryController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'items'        => DB::table('inventory_items')->orderBy('sku')->get(),
            'reservations' => DB::table('stock_reservations')->orderByDesc('id')->limit(20)->get(),
        ]);
    }
}
