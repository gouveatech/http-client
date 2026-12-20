<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

final class SystemSleeper implements SleeperInterface
{
    public function sleepMilliseconds(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }
}
