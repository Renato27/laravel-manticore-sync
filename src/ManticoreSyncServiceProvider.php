<?php

namespace ManticoreSync;

use Illuminate\Support\ServiceProvider;
use ManticoreSync\Console\ImportCommand;
use ManticoreSync\Contracts\DocumentWriter;
use ManticoreSync\Eloquent\BuilderMacros;
use ManticoreSync\Index\IndexInspector;
use ManticoreSync\Writer\ManticoreDocumentWriter;

class ManticoreSyncServiceProvider extends ServiceProvider
{
    /**
     * Merge the package config.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/manticore-sync.php', 'manticore-sync');

        $this->app->singleton(IndexInspector::class);
        $this->app->bind(DocumentWriter::class, ManticoreDocumentWriter::class);
    }

    /**
     * Publish the config, register the import command and the builder macros.
     *
     * @return void
     */
    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/manticore-sync.php' => config_path('manticore-sync.php'),
        ], 'config');

        BuilderMacros::register();

        if ($this->app->runningInConsole()) {
            $this->commands([ImportCommand::class]);
        }
    }
}
