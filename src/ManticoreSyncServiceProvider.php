<?php

namespace ManticoreSync;

use Illuminate\Support\ServiceProvider;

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
    }

    /**
     * Publish the config.
     *
     * @return void
     */
    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/manticore-sync.php' => config_path('manticore-sync.php'),
        ], 'config');
    }
}
