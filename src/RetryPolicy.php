<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

use InvalidArgumentException;

final class RetryPolicy
{
    /** @var list<string> */
    public readonly array $retryMethods;

    /** @param list<string> $retryMethods */
    public function __construct(
        public readonly int $maxAttempts = 1,
        public readonly bool $allowNonIdempotent = false,
        array $retryMethods = ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'],
        public readonly ?RetryDelayStrategyInterface $delayStrategy = null,
        public readonly ?SleeperInterface $sleeper = null,
    ) {
        if ($maxAttempts < 1 || $maxAttempts > 10) {
            throw new InvalidArgumentException('Retry attempts must be between one and ten.');
        }
        foreach ($retryMethods as $method) {
            if (preg_match('/\A[A-Z][A-Z0-9!#$%&\'*+.^_`|~-]*\z/D', $method) !== 1) {
                throw new InvalidArgumentException('A retry method is invalid.');
            }
        }
        $this->retryMethods = array_values(array_unique($retryMethods));
    }

    public function permits(string $method): bool
    {
        return $this->allowNonIdempotent || in_array(strtoupper($method), $this->retryMethods, true);
    }
}
