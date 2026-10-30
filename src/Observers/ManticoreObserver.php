<?php

namespace ManticoreSync\Observers;

use Closure;
use WeakMap;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use ManticoreSync\Jobs\RemoveDocuments;
use ManticoreSync\Jobs\SyncDocuments;

/**
 * Deliberately does not implement ShouldHandleEventsAfterCommit: deferred handlers run after
 * Eloquent's syncOriginal(), when getRawOriginal() no longer holds the old values. Everything is
 * computed inside the event and only the dispatch is deferred to the commit.
 */
class ManticoreObserver
{
    /**
     * Models between restoring and restored, whose internal save() must not dispatch a partial sync.
     *
     * @var \WeakMap<\Illuminate\Database\Eloquent\Model, true>|null
     */
    protected static ?WeakMap $restoring = null;

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function created(Model $model): void
    {
        if ($this->active($model)) {
            $model->shouldSyncToManticore() ? $this->sync($model) : $this->remove($model);
        }
    }

    /**
     * Fires only when something was dirty; getRawOriginal() still holds the old values until finishSave().
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function updated(Model $model): void
    {
        if (isset(static::restoringModels()[$model]) || ! $this->active($model)) {
            return;
        }

        if (! $model->shouldSyncToManticore()) {
            $this->remove($model);

            return;
        }

        $changed = $this->changedDocumentFields($model);

        if ($changed !== []) {
            $this->sync($model, [$model->manticoreKey() => $changed]);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function deleted(Model $model): void
    {
        if ($this->isForceDeleting($model)) {
            return;
        }

        if ($this->active($model)) {
            $this->remove($model);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function forceDeleted(Model $model): void
    {
        if ($this->active($model)) {
            $this->remove($model);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function restoring(Model $model): void
    {
        static::restoringModels()[$model] = true;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function restored(Model $model): void
    {
        unset(static::restoringModels()[$model]);

        if ($this->active($model)) {
            $model->shouldSyncToManticore() ? $this->sync($model) : $this->remove($model);
        }
    }

    /**
     * @return \WeakMap<\Illuminate\Database\Eloquent\Model, true>
     */
    protected static function restoringModels(): WeakMap
    {
        return static::$restoring ??= new WeakMap;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return bool
     */
    protected function active(Model $model): bool
    {
        return config('manticore-sync.enabled') && $model::isSyncingToManticore();
    }

    /**
     * Force deleting fires both deleted and forceDeleted; only the latter removes.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return bool
     */
    protected function isForceDeleting(Model $model): bool
    {
        return method_exists($model, 'isForceDeleting') && $model->isForceDeleting();
    }

    /**
     * Document fields whose value differs between the original and the current document.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return list<string>
     */
    protected function changedDocumentFields(Model $model): array
    {
        $old = (clone $model)->setRawAttributes($model->getRawOriginal(), true)->toManticoreDocument();
        $new = $model->toManticoreDocument();
        $changed = [];

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $field) {
            if (json_encode($old[$field] ?? null) !== json_encode($new[$field] ?? null)
                || array_key_exists($field, $old) !== array_key_exists($field, $new)) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  array<int|string, list<string>>  $changedFields
     * @return void
     */
    protected function sync(Model $model, array $changedFields = []): void
    {
        $models = new Collection([$model]);

        $this->dispatch($model, fn () => SyncDocuments::send($models, $changedFields));
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    protected function remove(Model $model): void
    {
        $index = $model->searchableAs();
        $ids = [$model->manticoreKey()];

        $this->dispatch($model, fn () => RemoveDocuments::send($index, $ids));
    }

    /**
     * Run now, or once the surrounding transaction commits (dropped on rollback).
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  \Closure  $dispatch
     * @return void
     */
    protected function dispatch(Model $model, Closure $dispatch): void
    {
        if (config('manticore-sync.after_commit')) {
            $model->getConnection()->afterCommit($dispatch);

            return;
        }

        $dispatch();
    }
}
