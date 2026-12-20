<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

final class ExponentialBackoff implements RetryDelayStrategyInterface
{
    /** @var Closure(int):int */
    private readonly Closure $randomInteger;

    /** @var Closure():int */
    private readonly Closure $unixTime;

    /**
     * @param null|Closure(int):int $randomInteger Inclusive random integer callback for jitter.
     * @param null|Closure():int $unixTime Current Unix timestamp callback for HTTP-date Retry-After.
     */
    public function __construct(
        private readonly int $baseDelayMs = 100,
        private readonly int $maxDelayMs = 5000,
        private readonly float $jitterRatio = 0.2,
        ?Closure $randomInteger = null,
        ?Closure $unixTime = null,
    ) {
        if ($baseDelayMs < 0 || $maxDelayMs < $baseDelayMs || $maxDelayMs > 60000
            || $jitterRatio < 0 || $jitterRatio > 1
        ) {
            throw new InvalidArgumentException('Retry delay settings are invalid.');
        }

        $this->randomInteger = $randomInteger ?? static fn (int $maximum): int => random_int(0, $maximum);
        $this->unixTime = $unixTime ?? static fn (): int => time();
    }

    public function delayMilliseconds(int $retryNumber, ?ResponseInterface $response): int
    {
        if ($retryNumber < 1) {
            throw new InvalidArgumentException('Retry number must be positive.');
        }

        if ($response !== null) {
            $retryAfter = trim($response->getHeaderLine('Retry-After'));
            if (preg_match('/\A[0-9]{1,5}\z/D', $retryAfter) === 1) {
                return min($this->maxDelayMs, (int) $retryAfter * 1000);
            }
            if ($retryAfter !== '' && ($timestamp = strtotime($retryAfter)) !== false) {
                try {
                    return min($this->maxDelayMs, max(0, $timestamp - ($this->unixTime)()) * 1000);
                } catch (\Throwable) {
                    // A failed optional clock falls back to the bounded exponential delay.
                }
            }
        }

        $exponent = min(20, $retryNumber - 1);
        $ceiling = min($this->maxDelayMs, $this->baseDelayMs * (2 ** $exponent));
        $jitter = (int) floor($ceiling * $this->jitterRatio);
        if ($jitter === 0) {
            return (int) $ceiling;
        }

        try {
            $random = ($this->randomInteger)($jitter * 2);
        } catch (\Throwable) {
            return (int) $ceiling;
        }
        if ($random < 0 || $random > $jitter * 2) {
            return (int) $ceiling;
        }

        return min($this->maxDelayMs, max(0, (int) $ceiling - $jitter + $random));
    }
}
