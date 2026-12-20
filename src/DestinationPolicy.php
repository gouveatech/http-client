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
            $host = strtolower($host);
            if (!self::isValidDnsName($host) && filter_var($host, FILTER_VALIDATE_IP) === false) {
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
        $host = strtolower($uri->getHost());
        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);

        if (!in_array($scheme, $this->allowedSchemes, true)
            || $host === ''
            || $uri->getUserInfo() !== ''
            || $uri->getFragment() !== ''
            || $port < 1
            || $port > 65535
            || ($this->allowedPorts !== [] && !in_array($port, $this->allowedPorts, true))
            || ($this->allowedHosts !== [] && !in_array($host, $this->allowedHosts, true))
            || (!self::isValidDnsName($host) && filter_var($host, FILTER_VALIDATE_IP) === false)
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

    private static function isValidDnsName(string $host): bool
    {
        if (strlen($host) > 253 || str_contains($host, '%') || str_contains($host, '..')) {
            return false;
        }

        return preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\z/D', $host) === 1
            && preg_match('/\A(?:[0-9.]+|0x[0-9a-f.]+)\z/iD', $host) !== 1;
    }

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
            $blocked = [
                ['\x64\x40', 2], // 100.64.0.0/10 shared address space
                ['\xc0\x00\x00', 3], // 192.0.0.0/24 protocol assignments
                ['\xc0\x00\x02', 3], // documentation
                ['\xc0\x58\x63', 3], // deprecated relay anycast
                ['\xc6\x12', 2], // benchmark
                ['\xc6\x33\x64', 3], // documentation
                ['\xcb\x00\x71', 3], // documentation
            ];
            foreach ($blocked as [$prefix, $length]) {
                if (substr($packed, 0, $length) === $prefix) {
                    return false;
                }
            }
            return true;
        }

        // Only globally routable unicast IPv6 (2000::/3), excluding documentation.
        if ((ord($packed[0]) & 0xe0) !== 0x20) {
            return false;
        }

        return substr($packed, 0, 4) !== "\x20\x01\x0d\xb8";
    }
}
