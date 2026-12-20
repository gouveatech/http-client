<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient\Tests\Fixture;

use GouveaTech\HttpClient\RetryDelayStrategyInterface;
use Psr\Http\Message\ResponseInterface;

final class FixedDelay implements RetryDelayStrategyInterface
{
    /** @var list<int> */
    public array $retryNumbers = [];

    public function __construct(private readonly int $milliseconds = 0)
    {
    }

    public function delayMilliseconds(int $retryNumber, ?ResponseInterface $response): int
    {
        $this->retryNumbers[] = $retryNumber;
        return $this->milliseconds;
    }
}
