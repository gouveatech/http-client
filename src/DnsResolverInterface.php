<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

interface DnsResolverInterface
{
    /** @return list<string> All IPv4 and IPv6 answers, each as a literal address. */
    public function resolve(string $host): array;
}
