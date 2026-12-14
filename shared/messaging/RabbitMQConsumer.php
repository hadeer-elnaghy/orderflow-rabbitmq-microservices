<?php

namespace OrderFlow\Messaging;

use Closure;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

final class RabbitMQConsumer
{
    private bool $shouldStop = false;

    /**
     * Consume messages with Prefetch, Manual ACK, Isolated 5s DLX Retry,
     * Permanent DLQ after $maxRetries, and Graceful SIGTERM/SIGINT Shutdown.
     *
     * @param string   $queue       Queue owned by this service (e.g. "inventory.q")
     * @param string[] $routingKeys Topic binding patterns (e.g. ["order.created", "payment.failed"])
     * @param Closure  $handler     fn(EventEnvelope $event): void
     * @param Closure  $logger      fn(string $level, string $message): void
     */
    public function consume(
        string $queue,
        array $routingKeys,
        Closure $handler,
        Closure $logger,
        int $prefetch = 1,
        int $maxRetries = 3,
        int $retryDelayMs = 5000,
    ): void {
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->shouldStop = true);
            pcntl_signal(SIGINT, fn () => $this->shouldStop = true);
        }

        $exchange      = RabbitMQConfig::exchange();
        $retryExchange = "{$queue}.retry.ex";
        $retryQueue    = "{$queue}.retry";
        $dlqExchange   = "{$queue}.dlq.ex";
        $dlqQueue      = "{$queue}.dlq";

        while (!$this->shouldStop) {
            try {
                $connection = new AMQPStreamConnection(
                    RabbitMQConfig::host(),
                    RabbitMQConfig::port(),
                    RabbitMQConfig::user(),
                    RabbitMQConfig::password(),
                    RabbitMQConfig::vhost()
                );
                $channel = $connection->channel();

                // 1. Declare topic exchange + service-isolated retry & DLQ topology
                $channel->exchange_declare($exchange, 'topic', false, true, false);
                $channel->exchange_declare($retryExchange, 'direct', false, true, false);
                $channel->exchange_declare($dlqExchange, 'direct', false, true, false);

                $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
                    'x-dead-letter-exchange'    => $retryExchange,
                    'x-dead-letter-routing-key' => 'retry',
                ]));

                foreach ($routingKeys as $key) {
                    $channel->queue_bind($queue, $exchange, $key);
                }

                // Retry queue dead-letters ONLY back to this service's queue via default exchange ("")
                $channel->queue_declare($retryQueue, false, true, false, false, false, new AMQPTable([
                    'x-message-ttl'             => $retryDelayMs,
                    'x-dead-letter-exchange'    => '',
                    'x-dead-letter-routing-key' => $queue,
                ]));
                $channel->queue_bind($retryQueue, $retryExchange, 'retry');

                $channel->queue_declare($dlqQueue, false, true, false, false);
                $channel->queue_bind($dlqQueue, $dlqExchange, 'dead');

                // 2. Fair dispatch
                $channel->basic_qos(null, $prefetch, null);

                $logger('info', "Listening on [{$queue}] bound to [" . implode(', ', $routingKeys) . "] (prefetch={$prefetch}, max_retries={$maxRetries})");

                $channel->basic_consume($queue, '', false, false, false, false, function (AMQPMessage $msg) use (
                    $channel,
                    $handler,
                    $logger,
                    $maxRetries,
                    $retryDelayMs,
                    $dlqExchange,
                    $dlqQueue
                ) {
                    $retryCount = $this->getRetryCount($msg);

                    try {
                        $envelope = EventEnvelope::fromJson($msg->getBody());
                        $logger('line', "[<] event={$envelope->eventType} id={$envelope->eventId} corr={$envelope->correlationId} attempt=" . ($retryCount + 1));

                        $handler($envelope);

                        $msg->ack();
                    } catch (Throwable $e) {
                        $logger('error', "[!] Handler failed (attempt " . ($retryCount + 1) . "): {$e->getMessage()}");

                        if ($retryCount < $maxRetries) {
                            $delaySec = $retryDelayMs / 1000;
                            $logger('warn', "[↻] NACKing to retry queue ({$delaySec}s delay)...");
                            $msg->nack(false); // requeue=false -> triggers DLX -> retry queue
                        } else {
                            $logger('error', "[☠] Max retries ({$maxRetries}) reached -> routing to [{$dlqQueue}]");
                            $deadMsg = new AMQPMessage($msg->getBody(), [
                                'content_type'        => 'application/json',
                                'delivery_mode'       => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                                'application_headers' => new AMQPTable([
                                    'x-failure-reason' => substr($e->getMessage(), 0, 250),
                                    'x-failed-at'      => gmdate('Y-m-d\TH:i:s\Z'),
                                ]),
                            ]);
                            $channel->basic_publish($deadMsg, $dlqExchange, 'dead');
                            $msg->ack();
                        }
                    }
                });

                while ($channel->is_consuming() && !$this->shouldStop) {
                    try {
                        $channel->wait(null, false, 2);
                    } catch (AMQPTimeoutException) {
                        // Wake every 2s to check $this->shouldStop for graceful SIGTERM exit
                    }
                }

                $channel->close();
                $connection->close();
            } catch (Throwable $e) {
                if ($this->shouldStop) {
                    break;
                }
                $logger('warn', "RabbitMQ connection lost ({$e->getMessage()}). Reconnecting in 3s...");
                sleep(3);
            }
        }

        $logger('info', "Consumer [{$queue}] shut down gracefully.");
    }

    private function getRetryCount(AMQPMessage $msg): int
    {
        if (!$msg->has('application_headers')) {
            return 0;
        }
        $headers = $msg->get('application_headers')->getNativeData();
        return (int) ($headers['x-death'][0]['count'] ?? 0);
    }
}
