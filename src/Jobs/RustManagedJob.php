<?php

namespace Malak\LaravelRustQueue\Jobs;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\Job;

class RustManagedJob extends Job implements JobContract
{
    /**
     * The raw job payload string.
     *
     * @var string
     */
    protected $payload;

    /**
     * The decoded JSON payload.
     *
     * @var array
     */
    protected $decoded;

    /**
     * Create a new job instance.
     *
     * @param  \Illuminate\Container\Container  $container
     * @param  string  $payload
     * @param  string  $connectionName
     * @param  string  $queue
     */
    public function __construct(Container $container, string $payload, string $connectionName, string $queue)
    {
        $this->payload = $payload;
        $this->container = $container;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
        
        $this->decoded = json_decode($payload, true) ?: [];
    }

    /**
     * Get the job identifier.
     *
     * @return string
     */
    public function getJobId()
    {
        return $this->decoded['uuid'] ?? $this->decoded['id'] ?? '';
    }

    /**
     * Get the raw body string for the job.
     *
     * @return string
     */
    public function getRawBody()
    {
        return $this->payload;
    }

    /**
     * Get the number of times the job has been attempted.
     *
     * @return int
     */
    public function attempts()
    {
        return (int) ($this->decoded['attempts'] ?? 1);
    }
    
    /**
     * Get the max tries for this job.
     *
     * @return int|null
     */
    public function maxTries()
    {
        return isset($this->decoded['maxTries']) ? (int) $this->decoded['maxTries'] : null;
    }

    /**
     * Get the timeout for this job.
     *
     * @return int|null
     */
    public function timeout()
    {
        return isset($this->decoded['timeout']) ? (int) $this->decoded['timeout'] : null;
    }
}