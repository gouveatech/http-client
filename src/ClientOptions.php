<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

use InvalidArgumentException;

final class ClientOptions
{
    public function __construct(
        public readonly int $connectTimeoutMs = 2000,
        public readonly int $timeoutMs = 10000,
        public readonly int $maxRequestBytes = 8388608,
        public readonly int $maxResponseBytes = 16777216,
        public readonly int $maxHeaderBytes = 65536,
        public readonly int $maxHeaderLines = 256,
        public readonly ?string $caFile = null,
        public readonly ?string $caDirectory = null,
    ) {
        if ($connectTimeoutMs < 1 || $timeoutMs < $connectTimeoutMs || $timeoutMs > 300000
            || $maxRequestBytes < 0 || $maxResponseBytes < 0
            || $maxHeaderBytes < 1024 || $maxHeaderLines < 1
        ) {
            throw new InvalidArgumentException('HTTP client limits or timeouts are invalid.');
        }
        if ($caFile !== null && (!is_file($caFile) || !is_readable($caFile))) {
            throw new InvalidArgumentException('The configured CA file is not readable.');
        }
        if ($caDirectory !== null && (!is_dir($caDirectory) || !is_readable($caDirectory))) {
            throw new InvalidArgumentException('The configured CA directory is not readable.');
        }
    }
}
