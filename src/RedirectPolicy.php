<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

use InvalidArgumentException;

final class RedirectPolicy
{
    public function __construct(public readonly int $maxRedirects = 0)
    {
        if ($maxRedirects < 0 || $maxRedirects > 10) {
            throw new InvalidArgumentException('Redirect limit must be between zero and ten.');
        }
    }
}
