<?php

namespace OrderFlow\Messaging;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

final class OutboxRelayRunner
{
    private bool $shouldStop = false;

    /**
     * Poll outbox_messages WHERE published_at IS NULL and publish with Publisher Confirms.
     */
    public function run(
        string $producerName,
        RabbitMQPublisher $publisher,
        Closure $logger,
        bool $once = false,
        int $pollIntervalSeconds = 1,
    ): void {
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->shouldStop = true);
            pcntl_signal(SIGINT, fn () => $this->shouldStop = true);
        }

        $logger('info', "[*] Outbox Relay [{$producerName}] started.");

        while (!$this->shouldStop) {
            try {
                $rows = DB::table('outbox_messages')
                    ->whereNull('published_at')
                    ->orderBy('id')
                    ->limit(50)
                    ->get();

                foreach ($rows as $row) {
                    $envelope = EventEnvelope::create(
                        eventType: $row->event_type,
                        payload: json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR),
                        producer: $producerName,
                        eventId: $row->event_id,
                        correlationId: $row->correlation_id,
                    );

                    $publisher->publish($envelope);

                    DB::table('outbox_messages')
                        ->where('id', $row->id)
                        ->update(['published_at' => now()]);

                    $logger('info', "[→] Relayed {$row->event_type} event_id={$row->event_id} corr={$row->correlation_id}");
                }
            } catch (Throwable $e) {
                $logger('warn', "[!] Outbox relay retryable error: {$e->getMessage()}");
            }

            if ($once) {
                break;
            }

            sleep($pollIntervalSeconds);
        }

        $logger('info', "Outbox Relay [{$producerName}] shut down gracefully.");
    }
}
