<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class NotificationController
{
    public function index(): JsonResponse
    {
        return response()->json(DB::table('notifications')->orderByDesc('id')->get());
    }
}
