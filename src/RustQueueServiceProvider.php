<?php

namespace Malak\LaravelRustQueue;

use Illuminate\Support\ServiceProvider;
use Malak\LaravelRustQueue\Console\StartWorkerCommand;
use Malak\LaravelRustQueue\Console\ExecuteJobCommand;

class RustQueueServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/rust-queue.php', 'rust-queue'
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/rust-queue.php' => config_path('rust-queue.php'),
            ], 'rust-queue-config');

            $this->commands([
                StartWorkerCommand::class,
                ExecuteJobCommand::class,
            ]);
        }
    }
}