<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient\Tests\Fixture;

use GouveaTech\HttpClient\SleeperInterface;

final class RecordingSleeper implements SleeperInterface
{
    /** @var list<int> */
    public array $delays = [];

    public function sleepMilliseconds(int $milliseconds): void
    {
        $this->delays[] = $milliseconds;
    }
}
