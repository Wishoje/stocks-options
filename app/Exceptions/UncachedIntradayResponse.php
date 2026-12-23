<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** Abort a cache fill, including a deferred refresh, when IV was unavailable. */
final class UncachedIntradayResponse extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly array $payload)
    {
        parent::__construct('Intraday IV unavailable. Keep the previous cached response.');
    }
}
