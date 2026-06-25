<?php

namespace Malak\LaravelRustQueue\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class StartWorkerCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'rust-worker:start
                            {--queue= : The queue to listen to}
                            {--connection= : The queue connection name}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Start the lightweight Rust queue daemon';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $connection = $this->option('connection') ?: config('rust-queue.connection', 'redis');
        $queue = $this->option('queue') ?: config('rust-queue.queue', 'default');
        
        $binDir = config('rust-queue.bin_path');
        $binary = $this->resolveBinary($binDir);

        if (!file_exists($binary)) {
            $this->error("Rust queue binary not found at: {$binary}");
            $this->info("Please ensure the binary exists or compile it manually in the 'rust' directory.");
            return 1;
        }

        // Add execute permissions on Unix-like systems
        if (DIRECTORY_SEPARATOR === '/') {
            @chmod($binary, 0755);
        }

        $this->info("Starting Rust queue daemon using binary: " . basename($binary));
        $this->info("Monitoring connection: [{$connection}], queue: [{$queue}]");

        // Prepare environment variables to securely pass config to Rust
        $env = $this->prepareEnvironment($connection, $queue);

        // Run the process in the foreground
        $process = new Process([$binary], base_path(), $env);
        $process->setTimeout(null); // Keep running indefinitely

        $process->run(function ($type, $buffer) {
            if (Process::ERR === $type) {
                $this->output->write("<fg=red>{$buffer}</>");
            } else {
                $this->output->write($buffer);
            }
        });

        return $process->getExitCode();
    }

    /**
     * Resolve the pre-compiled binary based on OS and architecture.
     */
    protected function resolveBinary(string $binDir): string
    {
        $os = strtolower(PHP_OS);
        $arch = php_uname('m');
        $extension = '';

        if (str_contains($os, 'win')) {
            $binaryName = 'rust-worker-windows.exe';
        } elseif (str_contains($os, 'darwin')) {
            $binaryName = 'rust-worker-macos';
        } else {
            // Linux
            if (str_contains($arch, 'arm') || str_contains($arch, 'aarch64')) {
                $binaryName = 'rust-worker-linux-arm64';
            } else {
                $binaryName = 'rust-worker-linux-x64';
            }
        }

        // For local development check: if we are testing locally, 
        // we might run target/debug/rust-worker or target/release/rust-worker
        $devPath = base_path('packages/laravel-rust-queue/rust/target/debug/rust-worker' . (str_contains($os, 'win') ? '.exe' : ''));
        if (file_exists($devPath)) {
            return $devPath;
        }
        
        $devReleasePath = base_path('packages/laravel-rust-queue/rust/target/release/rust-worker' . (str_contains($os, 'win') ? '.exe' : ''));
        if (file_exists($devReleasePath)) {
            return $devReleasePath;
        }

        return rtrim($binDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $binaryName;
    }

    /**
     * Prepare environment variables for the Rust process.
     */
    protected function prepareEnvironment(string $connection, string $queue): array
    {
        // Extract Redis configuration if using redis connection
        $redisConfig = config("database.redis.{$connection}") ?: config("database.redis.default");
        $redisHost = $redisConfig['host'] ?? '127.0.0.1';
        $redisPort = $redisConfig['port'] ?? 6379;
        $redisPassword = $redisConfig['password'] ?? '';
        $redisDb = $redisConfig['database'] ?? 0;
        
        // Find prefix (Laravel adds prefixes to Redis keys to avoid collision)
        $redisPrefix = config('database.redis.options.prefix', '');

        // Extract database configurations (for writing failed jobs directly from Rust)
        $dbConnection = config('database.default');
        $dbConfig = config("database.connections.{$dbConnection}");
        
        return array_merge($_ENV, $_SERVER, [
            'RUST_QUEUE_CONNECTION' => $connection,
            'RUST_QUEUE_NAME' => $queue,
            'PHP_PATH' => config('rust-queue.php_path'),
            'ARTISAN_PATH' => config('rust-queue.artisan_path'),
            
            // Redis envs
            'RUST_REDIS_HOST' => $redisHost,
            'RUST_REDIS_PORT' => (string) $redisPort,
            'RUST_REDIS_PASSWORD' => (string) $redisPassword,
            'RUST_REDIS_DB' => (string) $redisDb,
            'RUST_REDIS_PREFIX' => (string) $redisPrefix,

            // Database envs
            'RUST_DB_CONNECTION' => $dbConnection,
            'RUST_DB_DRIVER' => $dbConfig['driver'] ?? 'sqlite',
            'RUST_DB_DATABASE' => $dbConfig['database'] ?? '',
            'RUST_DB_HOST' => $dbConfig['host'] ?? '',
            'RUST_DB_PORT' => (string) ($dbConfig['port'] ?? ''),
            'RUST_DB_USERNAME' => $dbConfig['username'] ?? '',
            'RUST_DB_PASSWORD' => $dbConfig['password'] ?? '',
        ]);
    }
}