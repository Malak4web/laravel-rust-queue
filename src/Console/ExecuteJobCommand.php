<?php

namespace Malak\LaravelRustQueue\Console;

use Illuminate\Console\Command;
use Malak\LaravelRustQueue\Jobs\RustManagedJob;
use Illuminate\Queue\WorkerOptions;

class ExecuteJobCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'rust-worker:execute
                            {--queue=default : The queue name}
                            {--connection=redis : The connection name}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Execute a Laravel queue job from a JSON payload provided via stdin';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // Read JSON payload from stdin
        $payload = file_get_contents('php://stdin');
        
        if (empty($payload)) {
            $this->error('Error: Empty job payload received via stdin.');
            return 1;
        }

        // Register failed job listener (replicates Laravel's WorkCommand logging)
        app('events')->listen(\Illuminate\Queue\Events\JobFailed::class, function ($event) {
            if (app()->bound('queue.failer')) {
                app('queue.failer')->log(
                    $event->connectionName,
                    $event->job->getQueue(),
                    $event->job->getRawBody(),
                    $event->exception
                );
            }
        });

        $connection = $this->option('connection');
        $queue = $this->option('queue');

        try {
            // Resolve standard Laravel queue worker
            $worker = app('queue.worker');
            
            // Build our RustManagedJob
            $job = new RustManagedJob(app(), $payload, $connection, $queue);

            // Configure execution options
            $options = new WorkerOptions();
            
            $decoded = json_decode($payload, true);
            // Disable native PHP retry check since Rust controls attempts
            $options->maxTries = 0; 
            if (isset($decoded['timeout'])) {
                $options->timeout = (int) $decoded['timeout'];
            }

            // Run the job through Laravel's standard processing engine.
            // This triggers standard events (JobProcessing, JobProcessed) and logging.
            $worker->process($connection, $job, $options);
            
            return 0;
        } catch (\Throwable $e) {
            $this->error("Job execution failed: " . $e->getMessage());
            
            // If this is the final attempt, write to the failed_jobs database table
            $decoded = json_decode($payload, true) ?: [];
            if (isset($decoded['final']) && $decoded['final'] === true && isset($job)) {
                try {
                    $job->fail($e);
                } catch (\Throwable $failError) {
                    $this->error("Failed to mark job as failed in DB: " . $failError->getMessage());
                }
            }

            // Return exit code 1 to indicate failure to the Rust supervisor daemon
            return 1;
        }
    }
}