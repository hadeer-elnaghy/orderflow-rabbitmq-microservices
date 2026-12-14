<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use OrderFlow\Messaging\EventEnvelope;
use OrderFlow\Messaging\IdempotencyGuard;
use OrderFlow\Messaging\RabbitMQConsumer;

class ConsumeNotificationEventsCommand extends Command
{
    protected $signature = 'notification:consume';
    protected $description = 'Send idempotent customer notifications on order.completed and order.cancelled';

    public function handle(RabbitMQConsumer $consumer): int
    {
        $consumer->consume(
            queue: 'notification.q',
            routingKeys: ['order.completed', 'order.cancelled'],
            handler: function (EventEnvelope $event) {
                $executed = IdempotencyGuard::runOnce($event, function () use ($event) {
                    $p = $event->payload;
                    $message = $event->eventType === 'order.completed'
                        ? "Order #{$p['order_id']} confirmed! Thank you for your purchase."
                        : "Order #{$p['order_id']} was cancelled: " . ($p['failure_reason'] ?? 'Processing error');

                    DB::table('notifications')->insert([
                        'order_id'       => $p['order_id'],
                        'customer_email' => $p['customer_email'],
                        'event_type'     => $event->eventType,
                        'message'        => $message,
                        'correlation_id' => $event->correlationId,
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ]);

                    $this->info("[✉] Notified {$p['customer_email']} -> {$message}");
                });

                if (!$executed) {
                    $this->warn("[=] Duplicate notification skipped: {$event->eventId}");
                }
            },
            logger: fn (string $level, string $msg) => $this->{$level}($msg),
        );

        return 0;
    }
}
