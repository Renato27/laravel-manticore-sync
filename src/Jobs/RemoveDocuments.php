<?php

namespace ManticoreSync\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use ManticoreSync\Contracts\DocumentWriter;
use ManticoreSync\Jobs\Concerns\DispatchesConfigured;

class RemoveDocuments implements ShouldQueue
{
    use Dispatchable;
    use DispatchesConfigured;
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  string  $index
     * @param  list<int|string>  $ids
     */
    public function __construct(public string $index, public array $ids)
    {
    }

    /**
     * @param  \ManticoreSync\Contracts\DocumentWriter  $writer
     * @return void
     */
    public function handle(DocumentWriter $writer): void
    {
        $writer->remove($this->index, $this->ids);
    }
}
