<?php

namespace App\Support\Providers;

use RuntimeException;

final class KomerceFailure extends RuntimeException
{
    public function __construct(
        public readonly ?int $upstreamStatus,
        public readonly ?int $retryAfter,
        string $message,
    ) {
        parent::__construct($message);
    }
}
