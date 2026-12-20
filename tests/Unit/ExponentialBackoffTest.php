<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient\Tests\Unit;

use GouveaTech\HttpClient\ExponentialBackoff;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ExponentialBackoffTest extends TestCase
{
    public function testExponentialDelayUsesInjectedJitter(): void
    {
        $strategy = new ExponentialBackoff(100, 1000, 0.5, static fn (int $maximum): int => $maximum);
        self::assertSame(150, $strategy->delayMilliseconds(1, null));
        self::assertSame(300, $strategy->delayMilliseconds(2, null));
        self::assertSame(1000, $strategy->delayMilliseconds(5, null));
    }

    public function testRetryAfterSecondsAndHttpDateAreCappedAndClockInjectable(): void
    {
        $strategy = new ExponentialBackoff(10, 3000, 0, null, static fn (): int => 1000);
        self::assertSame(3000, $strategy->delayMilliseconds(1, new Response(503, ['Retry-After' => '9'])));
        self::assertSame(1000, $strategy->delayMilliseconds(1, new Response(503, ['Retry-After' => gmdate('D, d M Y H:i:s', 1001) . ' GMT'])));
    }

    public function testRandomAndClockFailuresFallBackToBoundedExponentialDelay(): void
    {
        $randomFailure = new ExponentialBackoff(100, 1000, 0.5, static function (int $maximum): int {
            throw new \RuntimeException('synthetic random source failure');
        });
        self::assertSame(100, $randomFailure->delayMilliseconds(1, null));

        $clockFailure = new ExponentialBackoff(100, 1000, 0, null, static function (): int {
            throw new \RuntimeException('synthetic clock failure');
        });
        $date = new Response(503, ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 30) . ' GMT']);
        self::assertSame(100, $clockFailure->delayMilliseconds(1, $date));
    }
}
