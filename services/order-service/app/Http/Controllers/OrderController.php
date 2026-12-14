<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderController
{
    public function index(): JsonResponse
    {
        return response()->json(Order::orderByDesc('id')->get());
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(Order::findOrFail($id));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_email'   => 'required|email',
            'sku'              => 'required|string|max:64',
            'quantity'         => 'required|integer|min:1|max:100',
            'total_cents'      => 'required|integer|min:100',
            'simulate_failure' => 'sometimes|boolean',
        ]);

        $correlationId = $request->header('X-Correlation-Id') ?: (string) Str::uuid();
        $eventId       = (string) Str::uuid();

        // Transactional Outbox: Order + Outbox event commit atomically in ONE MySQL transaction
        $order = DB::transaction(function () use ($validated, $correlationId, $eventId) {
            $order = Order::create([
                'order_number'   => (string) Str::uuid(),
                'customer_email' => $validated['customer_email'],
                'sku'            => $validated['sku'],
                'quantity'       => $validated['quantity'],
                'total_cents'    => $validated['total_cents'],
                'status'         => 'PENDING',
                'correlation_id' => $correlationId,
            ]);

            DB::table('outbox_messages')->insert([
                'event_id'       => $eventId,
                'event_type'     => 'order.created',
                'correlation_id' => $correlationId,
                'payload'        => json_encode([
                    'order_id'         => $order->id,
                    'order_number'     => $order->order_number,
                    'customer_email'   => $order->customer_email,
                    'sku'              => $order->sku,
                    'quantity'         => $order->quantity,
                    'total_cents'      => $order->total_cents,
                    'simulate_failure' => (bool) ($validated['simulate_failure'] ?? false),
                ]),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            return $order;
        });

        return response()->json([
            'order'          => $order,
            'event_id'       => $eventId,
            'correlation_id' => $correlationId,
        ], 201)->header('X-Correlation-Id', $correlationId);
    }
}
