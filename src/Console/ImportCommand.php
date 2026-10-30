<?php

namespace ManticoreSync\Console;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Collection;
use ManticoreSync\Concerns\SyncsToManticore;
use ManticoreSync\Contracts\DocumentWriter;

class ImportCommand extends Command
{
    protected $signature = 'manticore:import
        {model : Fully qualified class name of a model using SyncsToManticore}
        {--chunk= : Records read and written per batch (defaults to manticore-sync.chunk)}
        {--fresh : Truncate the index before importing}';

    protected $description = 'Import every record of a model into its Manticore index';

    /**
     * @param  \ManticoreSync\Contracts\DocumentWriter  $writer
     * @param  \Illuminate\Database\ConnectionResolverInterface  $resolver
     * @return int
     */
    public function handle(DocumentWriter $writer, ConnectionResolverInterface $resolver): int
    {
        $class = (string) $this->argument('model');

        if (! class_exists($class) || ! in_array(SyncsToManticore::class, class_uses_recursive($class), true)) {
            $this->error("[{$class}] must be a model class using " . SyncsToManticore::class . '.');

            return self::FAILURE;
        }

        $model = new $class;
        $index = $model->searchableAs();

        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $index)) {
            $this->error("Invalid Manticore index name [{$index}].");

            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            $resolver->connection((string) config('manticore-eloquent.connection', 'manticore'))
                ->statement('TRUNCATE TABLE ' . $index);
            $this->info("Truncated index [{$index}].");
        }

        $chunk = (int) ($this->option('chunk') ?: config('manticore-sync.chunk', 500));
        $imported = 0;

        $class::query()->chunkById(max($chunk, 1), function (Collection $models) use ($writer, &$imported) {
            $models = $models->filter(fn ($model) => $model->shouldSyncToManticore());

            if ($models->isEmpty()) {
                return;
            }

            $writer->sync($models->values());
            $imported += $models->count();
            $this->line("Imported {$imported} records");
        });

        if ($imported === 0) {
            $this->line('Imported 0 records');
        }

        return self::SUCCESS;
    }
}
