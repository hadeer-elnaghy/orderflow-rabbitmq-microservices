<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PaymentController
{
    public function index(): JsonResponse
    {
        return response()->json(DB::table('payments')->orderByDesc('id')->get());
    }
}
