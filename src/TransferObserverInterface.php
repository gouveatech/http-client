<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

interface TransferObserverInterface
{
    public function completed(TransferResult $result): void;
}
