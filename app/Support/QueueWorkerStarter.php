<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class QueueWorkerStarter
{
    /**
     * Ensure a short-lived worker processes ONLY the given document queue.
     *
     * Important: never include the `default` queue here. Doing so can execute
     * unrelated pending jobs (e.g. Leave SMS) during a sales/purchase save and
     * crash the request terminate cycle.
     *
     * On production with Supervisor/systemd, set QUEUE_WORKER_MANAGED=true so
     * this no-ops and the dedicated worker handles jobs.
     */
    public static function kick(string $queue = 'sales-proforma'): void
    {
        if (config('queue.default') === 'sync') {
            return;
        }

        if (filter_var(env('QUEUE_WORKER_MANAGED', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $queue = trim($queue);
        if ($queue === '' || $queue === 'default') {
            return;
        }

        dispatch(function () use ($queue) {
            try {
                Artisan::call('queue:work', [
                    'connection' => config('queue.default'),
                    '--queue' => $queue,
                    '--stop-when-empty' => true,
                    '--max-time' => 120,
                    '--max-jobs' => 10,
                    '--tries' => 1,
                    '--timeout' => 600,
                ]);
            } catch (\Throwable $e) {
                Log::warning('QueueWorkerStarter: failed to process queue', [
                    'queue' => $queue,
                    'error' => $e->getMessage(),
                ]);
            }
        })->afterResponse();
    }
}
