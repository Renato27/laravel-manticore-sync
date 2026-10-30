<?php

namespace ManticoreSync\Eloquent;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use ManticoreSync\Concerns\SyncsToManticore;
use ManticoreSync\Jobs\RemoveDocuments;
use ManticoreSync\Jobs\SyncDocuments;

class BuilderMacros
{
    /**
     * Add syncToManticore() and removeFromManticore() to the Eloquent builder.
     *
     * @return void
     */
    public static function register(): void
    {
        Builder::macro('syncToManticore', function (?int $chunk = null) {
            /** @var \Illuminate\Database\Eloquent\Builder $this */
            BuilderMacros::ensureSearchable($this->getModel());

            $this->chunkById(BuilderMacros::chunkSize($chunk), function (Collection $models) {
                $models = $models->filter(fn ($model) => $model->shouldSyncToManticore());

                if ($models->isNotEmpty()) {
                    SyncDocuments::send($models->values());
                }
            });
        });

        Builder::macro('removeFromManticore', function (?int $chunk = null) {
            /** @var \Illuminate\Database\Eloquent\Builder $this */
            BuilderMacros::ensureSearchable($model = $this->getModel());

            $this->chunkById(BuilderMacros::chunkSize($chunk), function (Collection $models) use ($model) {
                RemoveDocuments::send($model->searchableAs(), $models->map->manticoreKey()->values()->all());
            });
        });
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public static function ensureSearchable($model): void
    {
        if (! in_array(SyncsToManticore::class, class_uses_recursive($model), true)) {
            throw new InvalidArgumentException(
                get_class($model) . ' must use the ' . SyncsToManticore::class . ' trait.'
            );
        }
    }

    /**
     * @param  int|null  $chunk
     * @return int
     */
    public static function chunkSize(?int $chunk): int
    {
        return max($chunk ?? (int) config('manticore-sync.chunk', 500), 1);
    }
}
