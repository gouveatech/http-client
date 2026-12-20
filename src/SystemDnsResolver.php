<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

final class SystemDnsResolver implements DnsResolverInterface
{
    public function resolve(string $host): array
    {
        try {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        } catch (\Throwable) {
            return [];
        }

        if (!is_array($records)) {
            return [];
        }

        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }
}
