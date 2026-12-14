<?php

namespace App\Console\Commands;

use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OrderFlow\Messaging\EventEnvelope;
use OrderFlow\Messaging\IdempotencyGuard;
use OrderFlow\Messaging\RabbitMQConsumer;

class ConsumeOrderSagaCommand extends Command
{
    protected $signature = 'saga:consume';
    protected $description = 'Consume payment.* and inventory.failed events to complete or cancel orders';

    public function handle(RabbitMQConsumer $consumer): int
    {
        $consumer->consume(
            queue: 'order.saga.q',
            routingKeys: ['payment.succeeded', 'payment.failed', 'inventory.failed'],
            handler: function (EventEnvelope $event) {
                $executed = IdempotencyGuard::runOnce($event, function () use ($event) {
                    $order = Order::findOrFail($event->payload['order_id']);

                    if ($event->eventType === 'payment.succeeded') {
                        $order->update(['status' => 'COMPLETED', 'failure_reason' => null]);
                        $nextEvent = 'order.completed';
                    } else {
                        $reason = $event->payload['reason'] ?? $event->eventType;
                        $order->update(['status' => 'CANCELLED', 'failure_reason' => $reason]);
                        $nextEvent = 'order.cancelled';
                    }

                    // Emit final lifecycle event via Outbox so Notification Service stays decoupled
                    DB::table('outbox_messages')->insert([
                        'event_id'       => (string) Str::uuid(),
                        'event_type'     => $nextEvent,
                        'correlation_id' => $event->correlationId,
                        'payload'        => json_encode([
                            'order_id'       => $order->id,
                            'order_number'   => $order->order_number,
                            'customer_email' => $order->customer_email,
                            'status'         => $order->status,
                            'failure_reason' => $order->failure_reason,
                            'total_cents'    => $order->total_cents,
                        ]),
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ]);
                });

                if ($executed) {
                    $this->info("[✓] Saga updated order #{$event->payload['order_id']} on {$event->eventType}");
                } else {
                    $this->warn("[=] Duplicate skipped: {$event->eventId}");
                }
            },
            logger: fn (string $level, string $msg) => $this->{$level}($msg),
        );

        return 0;
    }
}
