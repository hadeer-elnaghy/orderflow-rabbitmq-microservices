<?php

namespace OrderFlow\Messaging;

use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;

final class DlqReplayer
{
    /**
     * Replay up to $limit messages from "{queue}.dlq" back into "{queue}".
     */
    public function replay(string $queue, int $limit = 100): array
    {
        $dlqQueue = "{$queue}.dlq";

        $connection = new AMQPStreamConnection(
            RabbitMQConfig::host(),
            RabbitMQConfig::port(),
            RabbitMQConfig::user(),
            RabbitMQConfig::password(),
            RabbitMQConfig::vhost()
        );
        $channel = $connection->channel();

        $replayed = [];

        try {
            $channel->queue_declare($dlqQueue, false, true, false, false);

            for ($i = 0; $i < $limit; $i++) {
                $msg = $channel->basic_get($dlqQueue, false);
                if (!$msg) {
                    break;
                }

                $envelope = EventEnvelope::fromJson($msg->getBody());

                // Republish cleanly back to the service's main queue via default exchange ("")
                $freshMsg = new AMQPMessage($msg->getBody(), [
                    'content_type'   => 'application/json',
                    'delivery_mode'  => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    'message_id'     => $envelope->eventId,
                    'correlation_id' => $envelope->correlationId,
                ]);

                $channel->basic_publish($freshMsg, '', $queue);
                $msg->ack();

                $replayed[] = [
                    'event_id'       => $envelope->eventId,
                    'event_type'     => $envelope->eventType,
                    'correlation_id' => $envelope->correlationId,
                ];
            }
        } finally {
            $channel->close();
            $connection->close();
        }

        return $replayed;
    }
}
