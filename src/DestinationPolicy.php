<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

use Psr\Http\Message\UriInterface;
use RuntimeException;

/** Resolves, validates, and pins each destination before a cURL connection. */
final class DestinationPolicy
{
    /** @var list<string> */
    private readonly array $allowedSchemes;

    /** @var list<string> */
    private readonly array $allowedHosts;

    /** @var list<int> */
    private readonly array $allowedPorts;

    private readonly DnsResolverInterface $resolver;

    /**
     * @param list<string> $allowedSchemes
     * @param list<string> $allowedHosts Exact ASCII host names, without wildcards.
     * @param list<int> $allowedPorts Empty means any valid port.
     */
    public function __construct(
        array $allowedSchemes = ['https'],
        array $allowedHosts = [],
        array $allowedPorts = [],
        private readonly bool $blockPrivateNetworks = true,
        ?DnsResolverInterface $resolver = null,
    ) {
        $schemes = [];
        foreach ($allowedSchemes as $scheme) {
            $scheme = strtolower($scheme);
            if (!in_array($scheme, ['http', 'https'], true)) {
                throw new \InvalidArgumentException('Only HTTP and HTTPS destination schemes are supported.');
            }
            $schemes[] = $scheme;
        }
        if ($schemes === []) {
            throw new \InvalidArgumentException('At least one destination scheme is required.');
        }
        if (!$blockPrivateNetworks && $allowedHosts === []) {
            throw new \InvalidArgumentException('Allowing private networks requires an exact host allowlist.');
        }

        $hosts = [];
        foreach ($allowedHosts as $host) {
            $host = self::canonicalHost($host);
            if ($host === null) {
                throw new \InvalidArgumentException('An allowed destination host is invalid.');
            }
            $hosts[] = $host;
        }

        foreach ($allowedPorts as $port) {
            if ($port < 1 || $port > 65535) {
                throw new \InvalidArgumentException('An allowed destination port is invalid.');
            }
        }

        $this->allowedSchemes = array_values(array_unique($schemes));
        $this->allowedHosts = array_values(array_unique($hosts));
        $this->allowedPorts = array_values(array_unique($allowedPorts));
        $this->resolver = $resolver ?? new SystemDnsResolver();
    }

    public function authorize(UriInterface $uri): ResolvedDestination
    {
        $scheme = strtolower($uri->getScheme());
        $host = self::canonicalHost($uri->getHost()) ?? '';
        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);

        if (!in_array($scheme, $this->allowedSchemes, true)
            || $host === ''
            || $uri->getUserInfo() !== ''
            || $uri->getFragment() !== ''
            || $port < 1
            || $port > 65535
            || ($this->allowedPorts !== [] && !in_array($port, $this->allowedPorts, true))
            || ($this->allowedHosts !== [] && !in_array($host, $this->allowedHosts, true))
        ) {
            throw new \InvalidArgumentException('Request destination is not allowed by the destination policy.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if ($this->blockPrivateNetworks && !self::isPublicAddress($host)) {
                throw new \InvalidArgumentException('Request destination resolves to a blocked network.');
            }
            return new ResolvedDestination($host, $port, $host);
        }

        try {
            $addresses = $this->resolver->resolve($host);
        } catch (\Throwable) {
            $addresses = [];
        }
        if ($addresses === []) {
            throw new RuntimeException('Request destination could not be resolved.');
        }

        $validated = [];
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false
                || ($this->blockPrivateNetworks && !self::isPublicAddress($address))
            ) {
                throw new \InvalidArgumentException('Request destination resolves to a blocked network.');
            }
            $validated[] = $address;
        }

        // Prefer IPv4 for broader cURL/platform compatibility, but pin either family.
        usort($validated, static fn (string $left, string $right): int =>
            (int) (filter_var($left, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false)
            <=> (int) (filter_var($right, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false)
        );

        return new ResolvedDestination($host, $port, $validated[0]);
    }

    /**
     * Returns the lower-case DNS name, or the canonical bare IP literal (IPv6 without brackets),
     * or null when the host is not an exact ASCII DNS name or IP address.
     */
    public static function canonicalHost(string $host): ?string
    {
        $host = strtolower($host);
        if (strlen($host) > 2 && $host[0] === '[' && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
            if (!str_contains($host, ':') || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
            $packed = inet_pton($host);

            return is_string($packed) ? (inet_ntop($packed) ?: null) : null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $packed = inet_pton($host);

            return is_string($packed) ? (inet_ntop($packed) ?: null) : null;
        }

        return self::isValidDnsName($host) ? $host : null;
    }

    private static function isValidDnsName(string $host): bool
    {
        if (strlen($host) > 253 || str_contains($host, '%') || str_contains($host, '..')) {
            return false;
        }

        return preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\z/D', $host) === 1
            && preg_match('/\A(?:[0-9.]+|0x[0-9a-f.]+)\z/iD', $host) !== 1;
    }

    /** Special-purpose IPv4 ranges (IANA registry) that are never public unicast destinations. */
    private const IPV4_BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /**
     * Inside 2000::/3 these still embed IPv4 or are documentation/special space:
     * 2001::/23 (Teredo, benchmarking, ORCHID, protocol assignments), 2001:db8::/32,
     * 2002::/16 (6to4), 3fff::/20 (documentation) and 5f00::/16 (SRv6 SIDs).
     */
    private const IPV6_BLOCKED = [
        '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20', '5f00::/16',
    ];

    private static function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = inet_pton($address);
        if (!is_string($packed)) {
            return false;
        }

        if (strlen($packed) === 4) {
            foreach (self::IPV4_BLOCKED as $cidr) {
                if (self::inCidr($packed, $cidr)) {
                    return false;
                }
            }

            return true;
        }

        // Only globally routable unicast IPv6 (2000::/3). IPv4-mapped, NAT64, loopback,
        // link-local, unique-local and multicast space all fall outside it.
        if ((ord($packed[0]) & 0xe0) !== 0x20) {
            return false;
        }
        foreach (self::IPV6_BLOCKED as $cidr) {
            if (self::inCidr($packed, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function inCidr(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr, 2);
        $networkPacked = inet_pton($network);
        if (!is_string($networkPacked) || strlen($networkPacked) !== strlen($packed)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($networkPacked, 0, $bytes)) {
            return false;
        }
        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }
        $mask = (0xff << (8 - $remainder)) & 0xff;

        return (ord($packed[$bytes]) & $mask) === (ord($networkPacked[$bytes]) & $mask);
    }
}
