<?php

namespace App\Console\Commands;

use App\Actions\Generations\ReconcileGenerations as ReconcileGenerationsAction;
use Illuminate\Console\Command;

class ReconcileGenerations extends Command
{
    protected $signature = 'generations:reconcile';

    protected $description = 'Poll Pixelforge for stale generations and resubmit lost ones';

    public function handle(ReconcileGenerationsAction $reconcile): int
    {
        $result = $reconcile->execute();

        $this->info("Polled {$result['polled']}, resubmitted {$result['resubmitted']}.");

        return self::SUCCESS;
    }
}
