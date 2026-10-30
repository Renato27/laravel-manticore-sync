<?php

namespace ManticoreSync\Jobs\Concerns;

use Illuminate\Support\Facades\Bus;

trait DispatchesConfigured
{
    /**
     * Dispatch the job synchronously, or onto the connection and queue named in the config.
     *
     * @param  mixed  ...$arguments
     * @return void
     */
    public static function send(mixed ...$arguments): void
    {
        $job = new static(...$arguments);
        $queue = config('manticore-sync.queue');

        if ($queue === false || $queue === null) {
            Bus::dispatchSync($job);

            return;
        }

        $job->onConnection($queue);

        if (($name = config('manticore-sync.queue_name')) !== null) {
            $job->onQueue($name);
        }

        Bus::dispatch($job);
    }
}
