<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

/** Sanitized metrics only: never contains URLs, headers, bodies, or exceptions. */
final class TransferResult
{
    public function __construct(
        public readonly string $method,
        public readonly string $host,
        public readonly int $attempt,
        public readonly ?int $statusCode,
        public readonly int $durationMilliseconds,
        public readonly int $responseBytes,
        public readonly string $outcome,
    ) {
    }
}
