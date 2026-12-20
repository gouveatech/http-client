<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

use Psr\Http\Message\ResponseInterface;

interface RetryDelayStrategyInterface
{
    public function delayMilliseconds(int $retryNumber, ?ResponseInterface $response): int;
}
