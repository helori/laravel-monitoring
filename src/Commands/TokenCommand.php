<?php

namespace Helori\LaravelMonitoring\Commands;

use Illuminate\Console\Command;

class TokenCommand extends Command
{
    protected $signature = 'monitoring:token';

    protected $description = 'Generates a token for the monitoring API, to put in MONITORING_TOKEN';

    public function handle(): int
    {
        $this->line('MONITORING_TOKEN='.bin2hex(random_bytes(32)));
        $this->line('Add it to .env, and to the control tower for this app.', 'comment');

        return self::SUCCESS;
    }
}
