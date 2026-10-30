<?php

namespace ManticoreSync\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use ManticoreSync\Contracts\DocumentWriter;
use ManticoreSync\Jobs\Concerns\DispatchesConfigured;

class SyncDocuments implements ShouldQueue
{
    use Dispatchable;
    use DispatchesConfigured;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>  $models
     * @param  array<int|string, list<string>>  $changedFields  document fields that changed, keyed by model key
     */
    public function __construct(public Collection $models, public array $changedFields = [])
    {
    }

    /**
     * @param  \ManticoreSync\Contracts\DocumentWriter  $writer
     * @return void
     */
    public function handle(DocumentWriter $writer): void
    {
        $writer->sync($this->models, $this->changedFields);
    }
}
