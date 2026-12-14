<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OrderFlow\Messaging\EventEnvelope;
use OrderFlow\Messaging\IdempotencyGuard;
use OrderFlow\Messaging\RabbitMQConsumer;

class ConsumeInventoryEventsCommand extends Command
{
    protected $signature = 'inventory:consume';
    protected $description = 'Reserve stock on order.created and compensate (release stock) on payment.failed';

    public function handle(RabbitMQConsumer $consumer): int
    {
        $consumer->consume(
            queue: 'inventory.q',
            routingKeys: ['order.created', 'payment.failed'],
            handler: function (EventEnvelope $event) {
                $executed = IdempotencyGuard::runOnce($event, function () use ($event) {
                    if ($event->eventType === 'order.created') {
                        $this->reserveStock($event);
                    } elseif ($event->eventType === 'payment.failed') {
                        $this->releaseStock($event);
                    }
                });

                if (!$executed) {
                    $this->warn("[=] Duplicate skipped: {$event->eventId}");
                }
            },
            logger: fn (string $level, string $msg) => $this->{$level}($msg),
        );

        return 0;
    }

    private function reserveStock(EventEnvelope $event): void
    {
        $p    = $event->payload;
        $item = DB::table('inventory_items')->where('sku', $p['sku'])->lockForUpdate()->first();

        if (!$item || $item->stock_available < $p['quantity']) {
            $reason = !$item
                ? "Unknown SKU: {$p['sku']}"
                : "Insufficient stock for {$p['sku']} (requested {$p['quantity']}, available {$item->stock_available})";

            DB::table('outbox_messages')->insert([
                'event_id'       => (string) Str::uuid(),
                'event_type'     => 'inventory.failed',
                'correlation_id' => $event->correlationId,
                'payload'        => json_encode([
                    'order_id' => $p['order_id'],
                    'sku'      => $p['sku'],
                    'reason'   => $reason,
                ]),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            $this->warn("[✗] Stock reservation failed for order #{$p['order_id']}: {$reason}");
            return;
        }

        DB::table('inventory_items')->where('id', $item->id)->update([
            'stock_available' => $item->stock_available - $p['quantity'],
            'stock_reserved'  => $item->stock_reserved + $p['quantity'],
            'updated_at'      => now(),
        ]);

        DB::table('stock_reservations')->insert([
            'order_id'   => $p['order_id'],
            'sku'        => $p['sku'],
            'quantity'   => $p['quantity'],
            'status'     => 'RESERVED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('outbox_messages')->insert([
            'event_id'       => (string) Str::uuid(),
            'event_type'     => 'inventory.reserved',
            'correlation_id' => $event->correlationId,
            'payload'        => json_encode($p),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $this->info("[✓] Reserved {$p['quantity']}x {$p['sku']} for order #{$p['order_id']}");
    }

    private function releaseStock(EventEnvelope $event): void
    {
        $orderId     = $event->payload['order_id'];
        $reservation = DB::table('stock_reservations')
            ->where('order_id', $orderId)
            ->where('status', 'RESERVED')
            ->lockForUpdate()
            ->first();

        if (!$reservation) {
            return;
        }

        DB::table('inventory_items')->where('sku', $reservation->sku)->update([
            'stock_available' => DB::raw("stock_available + {$reservation->quantity}"),
            'stock_reserved'  => DB::raw("stock_reserved - {$reservation->quantity}"),
            'updated_at'      => now(),
        ]);

        DB::table('stock_reservations')->where('id', $reservation->id)->update([
            'status'     => 'RELEASED',
            'updated_at' => now(),
        ]);

        $this->warn("[↩] SAGA COMPENSATED: Released {$reservation->quantity}x {$reservation->sku} for failed order #{$orderId}");
    }
}
