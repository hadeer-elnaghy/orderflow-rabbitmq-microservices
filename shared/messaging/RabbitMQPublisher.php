<?php

namespace OrderFlow\Messaging;

use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use RuntimeException;

final class RabbitMQPublisher
{
    public function publish(EventEnvelope $envelope, ?string $exchange = null): void
    {
        $exchange ??= RabbitMQConfig::exchange();

        $connection = new AMQPStreamConnection(
            RabbitMQConfig::host(),
            RabbitMQConfig::port(),
            RabbitMQConfig::user(),
            RabbitMQConfig::password(),
            RabbitMQConfig::vhost()
        );

        $channel = $connection->channel();

        try {
            $channel->confirm_select();

            $nacked = false;
            $channel->set_nack_handler(function () use (&$nacked) {
                $nacked = true;
            });

            $channel->exchange_declare($exchange, 'topic', false, true, false);

            $message = new AMQPMessage($envelope->toJson(), [
                'content_type'        => 'application/json',
                'delivery_mode'       => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'message_id'          => $envelope->eventId,
                'correlation_id'      => $envelope->correlationId,
                'application_headers' => new AMQPTable([
                    'x-event-type'    => $envelope->eventType,
                    'x-event-version' => $envelope->eventVersion,
                    'x-producer'      => $envelope->producer,
                ]),
            ]);

            $channel->basic_publish($message, $exchange, $envelope->eventType);
            $channel->wait_for_pending_acks(5.0);

            if ($nacked) {
                throw new RuntimeException("Broker NACKed event {$envelope->eventId}");
            }
        } finally {
            $channel->close();
            $connection->close();
        }
    }
}
