<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OrderFlow\Messaging\OutboxRelayRunner;
use OrderFlow\Messaging\RabbitMQPublisher;

class RelayOutboxCommand extends Command
{
    protected $signature = 'outbox:relay {--once : Process pending batch once}';
    protected $description = 'Relay pending outbox_messages from inventory-service to RabbitMQ';

    public function handle(OutboxRelayRunner $runner, RabbitMQPublisher $publisher): int
    {
        $runner->run(
            producerName: 'inventory-service',
            publisher: $publisher,
            logger: fn (string $level, string $msg) => $this->{$level}($msg),
            once: (bool) $this->option('once'),
        );

        return 0;
    }
}
