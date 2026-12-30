<?php

namespace App\Jobs\Middleware;

use Closure;
use RuntimeException;
use Throwable;

/** The worker reports and persists the thrown exception, including any chained provider or SQL error. */
final class ProtectRegistrationFailure
{
    public function handle(object $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (Throwable) {
            throw new RuntimeException('Registration job failed. Job ID: '.($job->job?->getJobId() ?? 'unassigned'));
        }
    }
}
