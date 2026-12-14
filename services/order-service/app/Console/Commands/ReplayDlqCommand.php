<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OrderFlow\Messaging\DlqReplayer;

class ReplayDlqCommand extends Command
{
    protected $signature = 'dlq:replay {queue : Base queue name (e.g. order.saga.q, inventory.q, payment.q, notification.q)} {--limit=100}';
    protected $description = 'Replay dead-lettered messages from {queue}.dlq back into {queue}';

    public function handle(DlqReplayer $replayer): int
    {
        $queue    = (string) $this->argument('queue');
        $limit    = (int) $this->option('limit');
        $replayed = $replayer->replay($queue, $limit);

        if (empty($replayed)) {
            $this->info("No messages found in [{$queue}.dlq].");
            return 0;
        }

        $this->info('Replayed ' . count($replayed) . " message(s) from [{$queue}.dlq] -> [{$queue}]:");
        foreach ($replayed as $item) {
            $this->line("  - event_id={$item['event_id']} type={$item['event_type']} corr={$item['correlation_id']}");
        }

        return 0;
    }
}
