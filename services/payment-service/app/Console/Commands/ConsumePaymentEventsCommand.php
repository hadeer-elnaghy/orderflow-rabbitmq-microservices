<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OrderFlow\Messaging\EventEnvelope;
use OrderFlow\Messaging\IdempotencyGuard;
use OrderFlow\Messaging\RabbitMQConsumer;
use RuntimeException;

class ConsumePaymentEventsCommand extends Command
{
    protected $signature = 'payment:consume';
    protected $description = 'Charge payments on inventory.reserved and emit payment.succeeded / payment.failed';

    public function handle(RabbitMQConsumer $consumer): int
    {
        $consumer->consume(
            queue: 'payment.q',
            routingKeys: ['inventory.reserved'],
            handler: function (EventEnvelope $event) {
                $p = $event->payload;

                // Optional DLQ / Retry demo trigger: emails starting with "poison@" simulate a 503 gateway crash
                if (str_starts_with((string) ($p['customer_email'] ?? ''), 'poison@')) {
                    throw new RuntimeException("Simulated payment gateway 503 timeout for order #{$p['order_id']}");
                }

                $executed = IdempotencyGuard::runOnce($event, function () use ($event, $p) {
                    $shouldDecline = (bool) ($p['simulate_failure'] ?? false) || ((int) $p['total_cents'] % 100 === 99);

                    $status    = $shouldDecline ? 'FAILED' : 'SUCCEEDED';
                    $reason    = $shouldDecline ? 'Card declined by issuer' : null;
                    $eventType = $shouldDecline ? 'payment.failed' : 'payment.succeeded';

                    DB::table('payments')->insert([
                        'order_id'       => $p['order_id'],
                        'customer_email' => $p['customer_email'],
                        'amount_cents'   => $p['total_cents'],
                        'status'         => $status,
                        'failure_reason' => $reason,
                        'correlation_id' => $event->correlationId,
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ]);

                    DB::table('outbox_messages')->insert([
                        'event_id'       => (string) Str::uuid(),
                        'event_type'     => $eventType,
                        'correlation_id' => $event->correlationId,
                        'payload'        => json_encode([
                            'order_id'     => $p['order_id'],
                            'sku'          => $p['sku'],
                            'quantity'     => $p['quantity'],
                            'amount_cents' => $p['total_cents'],
                            'status'       => $status,
                            'reason'       => $reason,
                        ]),
                        'created_at'     => now(),
                        'updated_at'     => now(),
                    ]);

                    if ($shouldDecline) {
                        $this->warn("[✗] Payment DECLINED for order #{$p['order_id']} -> triggering Saga rollback!");
                    } else {
                        $this->info("[✓] Payment SUCCEEDED for order #{$p['order_id']} (\${$p['total_cents']} cents)");
                    }
                });

                if (!$executed) {
                    $this->warn("[=] Duplicate payment event skipped: {$event->eventId}");
                }
            },
            logger: fn (string $level, string $msg) => $this->{$level}($msg),
        );

        return 0;
    }
}
