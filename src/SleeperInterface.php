<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

interface SleeperInterface
{
    public function sleepMilliseconds(int $milliseconds): void;
}
