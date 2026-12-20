<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient\Tests\Fixture;

use GouveaTech\HttpClient\TransferObserverInterface;
use GouveaTech\HttpClient\TransferResult;

final class RecordingObserver implements TransferObserverInterface
{
    /** @var list<TransferResult> */
    public array $results = [];

    public function completed(TransferResult $result): void
    {
        $this->results[] = $result;
    }
}
