<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient\Tests\Unit;

use GouveaTech\HttpClient\DestinationPolicy;
use GouveaTech\HttpClient\Tests\Fixture\LocalResolver;
use InvalidArgumentException;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DestinationPolicyTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function nonPublicAddresses(): array
    {
        $addresses = [
            '0.0.0.1', '10.1.2.3', '100.64.0.1', '100.100.100.200', '100.127.255.254', '127.0.0.1',
            '169.254.169.254', '172.16.0.1', '172.31.255.255', '192.0.0.1', '192.0.2.1', '192.88.99.1',
            '192.168.1.1', '198.18.0.1', '198.19.255.255', '198.51.100.1', '203.0.113.5', '224.0.0.1',
            '239.255.255.255', '240.0.0.1', '255.255.255.255',
            '::', '::1', '::ffff:127.0.0.1', '::ffff:8.8.8.8', '64:ff9b::808:808', 'fe80::1', 'fc00::1',
            'fd00:ec2::254', 'ff02::1', '2001::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2', '2001:2::1',
            '2001:10::1', '2001:db8::1', '2002:7f00:1::1', '2002:a9fe:a9fe::1', '3fff::1', '5f00::1',
        ];

        return array_combine($addresses, array_map(static fn (string $address): array => [$address], $addresses));
    }

    #[DataProvider('nonPublicAddresses')]
    public function testNonPublicAddressesAreBlockedAsLiteralsAndAsDnsAnswers(string $address): void
    {
        $policy = new DestinationPolicy(['http'], [], [], true, new LocalResolver(['named.test' => [$address]]));
        $this->expectException(InvalidArgumentException::class);
        $policy->authorize(new Uri('http://named.test/'));
    }

    #[DataProvider('nonPublicAddresses')]
    public function testNonPublicLiteralHostsAreBlocked(string $address): void
    {
        $host = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $this->expectException(InvalidArgumentException::class);
        (new DestinationPolicy(['http']))->authorize(new Uri('http://' . $host . '/'));
    }

    /** @return array<string, array{string}> */
    public static function publicAddresses(): array
    {
        $addresses = ['8.8.8.8', '1.1.1.1', '100.63.255.255', '100.128.0.1', '172.15.255.255', '172.32.0.1',
            '198.17.255.255', '198.20.0.1', '223.255.255.255', '2606:4700::1111', '2a00:1450:4001::1', '2000::1'];

        return array_combine($addresses, array_map(static fn (string $address): array => [$address], $addresses));
    }

    #[DataProvider('publicAddresses')]
    public function testPublicBoundaryAddressesAreAllowedAndPinned(string $address): void
    {
        $policy = new DestinationPolicy(['http'], [], [], true, new LocalResolver(['named.test' => [$address]]));
        self::assertSame($address, $policy->authorize(new Uri('http://named.test/'))->address);

        $host = str_contains($address, ':') ? '[' . $address . ']' : $address;
        self::assertSame($address, (new DestinationPolicy(['http']))->authorize(new Uri('http://' . $host . '/'))->address);
    }

    public function testOneBlockedAnswerAmongPublicAnswersRejectsTheWholeHost(): void
    {
        foreach ([['8.8.8.8', '100.64.0.1'], ['100.64.0.1', '8.8.8.8'], ['2606:4700::1111', '2002:7f00:1::1']] as $answers) {
            $policy = new DestinationPolicy(['http'], [], [], true, new LocalResolver(['mixed.test' => $answers]));
            try {
                $policy->authorize(new Uri('http://mixed.test/'));
                self::fail('A mixed public/non-public answer set must be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testIpv6LiteralIsCanonicalizedForAllowlistMatching(): void
    {
        $policy = new DestinationPolicy(['https'], ['[2606:4700:0:0:0:0:0:1111]']);
        self::assertSame('2606:4700::1111', $policy->authorize(new Uri('https://[2606:4700::1111]/'))->address);
        $this->expectException(InvalidArgumentException::class);
        $policy->authorize(new Uri('https://[2606:4700::1112]/'));
    }

    public function testAmbiguousHostSpellingsAreRejected(): void
    {
        $policy = new DestinationPolicy(['http'], [], [], true, new LocalResolver(['example.com' => ['8.8.8.8']]));
        foreach (['127.1', '2130706433', '0x7f.1', '0177.0.0.1', 'example.com.', 'exa mple.com', "example.com\t"] as $host) {
            try {
                $policy->authorize(new Uri('http://' . $host . '/'));
                self::fail('Ambiguous host must be rejected: ' . $host);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
