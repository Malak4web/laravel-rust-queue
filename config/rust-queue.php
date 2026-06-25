<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Laravel Rust Queue Configuration
    |--------------------------------------------------------------------------
    |
    | Here you can configure the settings for the Rust queue process manager.
    |
    */

    // The connection name from config/queue.php to listen to
    'connection' => env('RUST_QUEUE_CONNECTION', 'redis'),

    // The queue(s) to monitor (comma separated for multiple queues if supported)
    'queue' => env('RUST_QUEUE_NAME', 'default'),

    // Path to the directory containing pre-compiled binaries
    'bin_path' => env('RUST_QUEUE_BIN_PATH', base_path('vendor/malak4web/laravel-rust-queue/bin')),

    // PHP binary used to run the artisan command
    'php_path' => env('RUST_QUEUE_PHP_PATH', PHP_BINARY),

    // Path to the Laravel artisan script
    'artisan_path' => env('RUST_QUEUE_ARTISAN_PATH', base_path('artisan')),
];