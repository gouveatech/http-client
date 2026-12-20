<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient\Tests\Fixture;

use GouveaTech\HttpClient\DnsResolverInterface;

final class LocalResolver implements DnsResolverInterface
{
    /** @var list<string> */
    public array $queries = [];

    /** @param array<string, list<string>> $answers */
    public function __construct(private readonly array $answers)
    {
    }

    public function resolve(string $host): array
    {
        $this->queries[] = $host;
        return $this->answers[$host] ?? [];
    }
}
