<?php

namespace App\Jobs;

use Illuminate\Foundation\Queue\Queueable;

abstract class SocialJob extends QueueJob
{
    use Queueable;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public array $backoff = [];

    public function __construct()
    {
        $this->onConnection(config('social.connection'));
        $this->onQueue(config('social.queue', 'default'));
    }

    // Market-data deferrals and retry deadlines must never replay a social submission.
    public function middleware(): array
    {
        return [];
    }

    public function retryUntil(): ?\DateTimeInterface
    {
        return null;
    }
}
