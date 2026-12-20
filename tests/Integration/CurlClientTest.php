<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient\Tests\Integration;

use GouveaTech\HttpClient\ClientOptions;
use GouveaTech\HttpClient\CurlClient;
use GouveaTech\HttpClient\DestinationPolicy;
use GouveaTech\HttpClient\NetworkException;
use GouveaTech\HttpClient\RedirectPolicy;
use GouveaTech\HttpClient\RequestException;
use GouveaTech\HttpClient\RetryPolicy;
use GouveaTech\HttpClient\Tests\Fixture\FixedDelay;
use GouveaTech\HttpClient\Tests\Fixture\LocalResolver;
use GouveaTech\HttpClient\Tests\Fixture\RecordingObserver;
use GouveaTech\HttpClient\Tests\Fixture\RecordingSleeper;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class CurlClientTest extends TestCase
{
    private static mixed $server = null;
    private static int $port;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket, 'A loopback-only test port must be available.');
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        $separator = strrchr($address, ':');
        self::assertNotFalse($separator);
        self::$port = (int) substr($separator, 1);
        fclose($socket);

        $command = [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../Fixture/router.php'];
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptorSpec = [0 => ['file', $nullDevice, 'r'], 1 => ['file', $nullDevice, 'a'], 2 => ['file', $nullDevice, 'a']];
        self::$server = proc_open($command, $descriptorSpec, $unusedPipes, dirname(__DIR__, 2));
        self::assertIsResource(self::$server, 'The controlled HTTP fixture server must start.');

        $ready = false;
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . self::$port, $errorCode, $errorMessage, 0.05);
            if (is_resource($probe)) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(20000);
        }
        self::assertTrue($ready, 'The local test server must become ready.');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    public function testHttpErrorStatusIsReturnedAsResponse(): void
    {
        $response = $this->client()->sendRequest($this->request('/status/404'));
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not found', (string) $response->getBody());
    }

    public function testDuplicateResponseHeadersArePreserved(): void
    {
        $response = $this->client()->sendRequest($this->request('/duplicate-headers'));
        self::assertSame(['first=synthetic', 'second=synthetic'], $response->getHeader('Set-Cookie'));
    }

    public function testBinaryResponseAndRequestBodiesArePreserved(): void
    {
        $response = $this->client()->sendRequest($this->request('/binary'));
        self::assertSame("\x00\x01\xfe\xffbinary", (string) $response->getBody());

        $payload = "\x00request\xfe";
        $request = (new Request('PATCH', $this->url('/echo')))->withBody((new Psr17Factory())->createStream($payload));
        $echoed = $this->client()->sendRequest($request);
        self::assertSame($payload, (string) $echoed->getBody());
    }

    public function testAdditionalMethodAndPsrRequestTargetAreSent(): void
    {
        $request = (new Request('m-search', $this->url('/echo-method')))->withRequestTarget('/echo-method');
        $response = $this->client()->sendRequest($request);
        self::assertSame('M-SEARCH', (string) $response->getBody());
    }

    public function testProxyStyleRequestTargetsAndMismatchedLengthsAreRejected(): void
    {
        $factory = new Psr17Factory();
        $target = (new Request('GET', $this->url('/binary')))->withRequestTarget('http://other.test/target');
        try {
            $this->client()->sendRequest($target);
            self::fail('Proxy absolute-form request targets are not supported.');
        } catch (RequestException $exception) {
            self::assertSame($target, $exception->getRequest());
        }

        $mismatch = (new Request('POST', $this->url('/echo')))
            ->withHeader('Content-Length', '50')
            ->withBody($factory->createStream('short'));
        try {
            $this->client()->sendRequest($mismatch);
            self::fail('An inconsistent request Content-Length must be rejected.');
        } catch (RequestException $exception) {
            self::assertSame($mismatch, $exception->getRequest());
        }
    }

    public function testRedirectsAreDisabledByDefaultAndRelativeRedirectsCanBeEnabled(): void
    {
        $response = $this->client()->sendRequest($this->request('/redirect/relative'));
        self::assertSame(302, $response->getStatusCode());

        $response = $this->client(redirects: new RedirectPolicy(2))->sendRequest($this->request('/redirect/relative'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame("\x00\x01\xfe\xffbinary", (string) $response->getBody());
    }

    public function testCrossOriginRedirectDropsCredentialAndCustomHeaders(): void
    {
        $resolver = $this->fixtureResolver(['fixture.test', 'other.test']);
        $policy = new DestinationPolicy(['http'], ['fixture.test', 'other.test'], [self::$port], false, $resolver);
        $request = (new Request('POST', 'http://fixture.test:' . self::$port . '/redirect/cross-safe'))
            ->withHeader('Authorization', 'Bearer synthetic-secret')
            ->withHeader('Cookie', 'session=synthetic-secret')
            ->withHeader('X-Api-Key', 'synthetic-secret')
            ->withHeader('Accept', 'application/json')
            ->withBody((new Psr17Factory())->createStream('synthetic-body'));

        $response = $this->client($policy, new RedirectPolicy(2))->sendRequest($request);
        $headers = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $headers);
        $headerMap = get_object_vars($headers);
        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('Authorization', $headerMap);
        self::assertArrayNotHasKey('Cookie', $headerMap);
        self::assertArrayNotHasKey('X-Api-Key', $headerMap);
        self::assertSame('application/json', $headerMap['Accept'] ?? null);
        self::assertSame(['fixture.test', 'other.test'], $resolver->queries);
    }

    public function testRestrictedPolicyRejectsUnlistedRedirectAndCrossOriginBodyReplay(): void
    {
        $resolver = $this->fixtureResolver(['fixture.test', 'other.test']);
        $policy = new DestinationPolicy(['http'], ['fixture.test', 'other.test'], [self::$port], false, $resolver);
        $base = $this->client($policy, new RedirectPolicy(3));
        $request = (new Request('GET', 'http://fixture.test:' . self::$port . '/redirect/disallowed'));
        $response = $base->sendRequest($request);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(['fixture.test'], $resolver->queries);
    }

    public function testCrossOriginRedirectThatWouldReplayBodyIsRefused(): void
    {
        $resolver = $this->fixtureResolver(['fixture.test', 'other.test']);
        $policy = new DestinationPolicy(['http'], ['fixture.test', 'other.test'], [self::$port], false, $resolver);
        $request = (new Request('POST', 'http://fixture.test:' . self::$port . '/redirect/cross-body'))
            ->withBody((new Psr17Factory())->createStream('synthetic-body'));
        $response = $this->client($policy, new RedirectPolicy(2))->sendRequest($request);
        self::assertSame(307, $response->getStatusCode());
    }

    public function testResponseAndRequestLimitsAbortTransfers(): void
    {
        $responseFailure = null;
        try {
            $this->client(options: new ClientOptions(maxResponseBytes: 1024))->sendRequest($this->request('/large'));
            self::fail('An oversized response must be aborted.');
        } catch (NetworkException $exception) {
            $responseFailure = $exception;
        }
        self::assertInstanceOf(NetworkException::class, $responseFailure);

        $request = (new Request('POST', $this->url('/echo')))
            ->withBody((new Psr17Factory())->createStream(str_repeat('a', 2048)));
        $requestFailure = null;
        try {
            $this->client(options: new ClientOptions(maxRequestBytes: 1024))->sendRequest($request);
            self::fail('An oversized request must be rejected.');
        } catch (RequestException $exception) {
            $requestFailure = $exception;
        }
        self::assertInstanceOf(RequestException::class, $requestFailure);

        $headersFailure = null;
        try {
            $this->client(options: new ClientOptions(maxHeaderBytes: 1024))->sendRequest($this->request('/large-headers'));
            self::fail('Oversized response headers must be aborted.');
        } catch (NetworkException $exception) {
            $headersFailure = $exception;
        }
        self::assertInstanceOf(NetworkException::class, $headersFailure);

        $truncatedFailure = null;
        try {
            $this->client()->sendRequest($this->request('/truncated'));
            self::fail('A truncated response body must not be returned as complete.');
        } catch (NetworkException $exception) {
            $truncatedFailure = $exception;
        }
        self::assertInstanceOf(NetworkException::class, $truncatedFailure);
    }

    public function testTimeoutIsReportedAsNetworkException(): void
    {
        $client = $this->client(options: new ClientOptions(connectTimeoutMs: 40, timeoutMs: 50));
        $this->expectException(NetworkException::class);
        $client->sendRequest($this->request('/slow'));
    }

    public function testTransportExceptionMessageDoesNotExposeRequestUrlOrQuery(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        $separator = strrchr($address, ':');
        self::assertNotFalse($separator);
        $port = (int) substr($separator, 1);
        fclose($socket);
        $request = new Request('GET', 'http://127.0.0.1:' . $port . '/?token=synthetic-secret');
        try {
            $this->client(options: new ClientOptions(connectTimeoutMs: 100, timeoutMs: 500))->sendRequest($request);
            self::fail('The unbound local port must fail to connect.');
        } catch (NetworkException $exception) {
            self::assertStringNotContainsString('synthetic-secret', $exception->getMessage());
            self::assertStringNotContainsString((string) $request->getUri(), $exception->getMessage());
        }
    }

    public function testTlsFailureDoesNotDowngradeToPlainHttp(): void
    {
        $request = new Request('GET', 'https://127.0.0.1:' . self::$port . '/binary');
        try {
            $this->client()->sendRequest($request);
            self::fail('A non-TLS loopback server must not receive a plaintext fallback.');
        } catch (NetworkException $exception) {
            self::assertSame($request, $exception->getRequest());
        }
    }

    public function testFibersKeepConcurrentRequestDataSeparate(): void
    {
        $factory = new Psr17Factory();
        $observer = new class implements \GouveaTech\HttpClient\TransferObserverInterface {
            public function completed(\GouveaTech\HttpClient\TransferResult $result): void
            {
                \Fiber::suspend($result->method);
            }
        };
        $client = new CurlClient($factory, $factory, $factory, observer: $observer);
        $first = new \Fiber(fn (): ResponseInterface => $client->sendRequest(
            (new Request('GET', $this->url('/echo-headers')))->withHeader('X-Work-Unit', 'alpha'),
        ));
        $second = new \Fiber(fn (): ResponseInterface => $client->sendRequest(
            (new Request('GET', $this->url('/echo-headers')))->withHeader('X-Work-Unit', 'beta'),
        ));

        self::assertSame('GET', $first->start());
        self::assertSame('GET', $second->start());
        $second->resume();
        $first->resume();
        $firstResponse = $first->getReturn();
        $secondResponse = $second->getReturn();
        self::assertInstanceOf(ResponseInterface::class, $firstResponse);
        self::assertInstanceOf(ResponseInterface::class, $secondResponse);
        $firstHeaders = json_decode((string) $firstResponse->getBody(), false, 512, JSON_THROW_ON_ERROR);
        $secondHeaders = json_decode((string) $secondResponse->getBody(), false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $firstHeaders);
        self::assertInstanceOf(\stdClass::class, $secondHeaders);
        self::assertSame('alpha', get_object_vars($firstHeaders)['X-Work-Unit'] ?? null);
        self::assertSame('beta', get_object_vars($secondHeaders)['X-Work-Unit'] ?? null);
    }

    public function testPinnedDestinationValidatesEveryDnsAnswerAndUsesResolverOnce(): void
    {
        $resolver = $this->fixtureResolver(['fixture.test']);
        $policy = new DestinationPolicy(['http'], ['fixture.test'], [self::$port], false, $resolver);
        $response = $this->client($policy)->sendRequest(new Request('GET', 'http://fixture.test:' . self::$port . '/binary'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['fixture.test'], $resolver->queries);

        $literalPolicy = new DestinationPolicy(['http'], ['127.0.0.1'], [self::$port], false);
        $literal = $this->client($literalPolicy)->sendRequest($this->request('/binary'));
        self::assertSame(200, $literal->getStatusCode());

        $hostile = new LocalResolver(['mixed.test' => ['127.0.0.1', '93.184.216.34']]);
        $restricted = new DestinationPolicy(['https'], ['mixed.test'], [], true, $hostile);
        try {
            $restricted->authorize((new Psr17Factory())->createUri('https://mixed.test/'));
            self::fail('A DNS set with any blocked answer must fail closed.');
        } catch (\InvalidArgumentException) {
            self::assertSame(['mixed.test'], $hostile->queries);
        }

        $ipv6Resolver = new LocalResolver(['v6.example' => ['2001:4860:4860::8888']]);
        $ipv6Policy = new DestinationPolicy(['https'], ['v6.example'], [443], true, $ipv6Resolver);
        $ipv6 = $ipv6Policy->authorize((new Psr17Factory())->createUri('https://v6.example/'));
        self::assertSame('v6.example:443:[2001:4860:4860::8888]', $ipv6->curlResolveEntry());

        $privateV6 = new LocalResolver(['private-v6.example' => ['fd00::1']]);
        $privatePolicy = new DestinationPolicy(['https'], ['private-v6.example'], [443], true, $privateV6);
        try {
            $privatePolicy->authorize((new Psr17Factory())->createUri('https://private-v6.example/'));
            self::fail('Unique-local IPv6 addresses must be blocked.');
        } catch (\InvalidArgumentException) {
            self::assertSame(['private-v6.example'], $privateV6->queries);
        }
    }

    public function testRetryPolicyIsOptInAndDoesNotRetryPostByDefault(): void
    {
        $delay = new FixedDelay(0);
        $sleeper = new RecordingSleeper();
        $observer = new RecordingObserver();
        $client = $this->client(retries: new RetryPolicy(2, false, delayStrategy: $delay, sleeper: $sleeper), observer: $observer);
        $response = $client->sendRequest($this->request('/status/503'));
        self::assertSame(503, $response->getStatusCode());
        self::assertCount(2, $observer->results);
        self::assertSame([1], $delay->retryNumbers);
        self::assertSame([0], $sleeper->delays);

        $observer = new RecordingObserver();
        $client = $this->client(retries: new RetryPolicy(3, false, delayStrategy: new FixedDelay(), sleeper: new RecordingSleeper()), observer: $observer);
        $request = (new Request('POST', $this->url('/status/503')))->withBody((new Psr17Factory())->createStream('synthetic'));
        $client->sendRequest($request);
        self::assertCount(1, $observer->results);
    }

    public function testObserverContainsNoPathHeadersOrBody(): void
    {
        $observer = new RecordingObserver();
        $request = $this->request('/binary?secret=not-for-observer')->withHeader('Authorization', 'synthetic-secret');
        $this->client(observer: $observer)->sendRequest($request);
        self::assertCount(1, $observer->results);
        self::assertSame('GET', $observer->results[0]->method);
        self::assertSame('127.0.0.1', $observer->results[0]->host);
        self::assertSame(200, $observer->results[0]->statusCode);
    }

    public function testInvalidSchemesAndPrivateDestinationsAreRejected(): void
    {
        $ftp = new Request('GET', 'ftp://example.com/resource');
        try {
            $this->client()->sendRequest($ftp);
            self::fail('Non-HTTP schemes must be refused.');
        } catch (RequestException $exception) {
            self::assertSame($ftp, $exception->getRequest());
        }

        $policy = new DestinationPolicy(['http'], ['127.0.0.1'], [self::$port]);
        $request = new Request('GET', 'http://127.0.0.1:' . self::$port . '/binary');
        try {
            $this->client($policy)->sendRequest($request);
            self::fail('Loopback must be blocked by the restricted policy default.');
        } catch (RequestException $exception) {
            self::assertSame($request, $exception->getRequest());
        }

        foreach (['http://127.1:' . self::$port . '/', 'http://2130706433:' . self::$port . '/'] as $ambiguous) {
            $ambiguousRequest = new Request('GET', $ambiguous);
            try {
                $this->client()->sendRequest($ambiguousRequest);
                self::fail('Noncanonical numeric hosts must be rejected.');
            } catch (RequestException $exception) {
                self::assertSame($ambiguousRequest, $exception->getRequest());
            }
        }
    }

    public function testResponseBodyIsRewoundSoGetContentsReturnsTheWholeBody(): void
    {
        $body = $this->client()->sendRequest($this->request('/binary'))->getBody();
        self::assertSame(0, $body->tell());
        self::assertSame("\x00\x01\xfe\xffbinary", $body->getContents());
    }

    public function testEmptyBodyWritesSendExplicitZeroContentLengthAndEmptyHeadersSurvive(): void
    {
        $request = (new Request('POST', $this->url('/echo-headers')))->withHeader('X-Empty', '');
        $headers = json_decode((string) $this->client()->sendRequest($request)->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($headers);
        self::assertSame('0', $headers['Content-Length'] ?? null);
        self::assertArrayHasKey('X-Empty', $headers);
        self::assertSame('', $headers['X-Empty']);
    }

    public function testConflictingBodyFramingIsRejected(): void
    {
        $unknownSize = new class ('payload') extends \GouveaTech\HttpClient\Tests\Fixture\UnsizedStream {
        };
        $request = (new Request('PUT', $this->url('/echo'), ['Content-Length' => '7']))->withBody($unknownSize);
        try {
            $this->client()->sendRequest($request);
            self::fail('Content-Length with a body of unknown size would send two body lengths.');
        } catch (RequestException $exception) {
            self::assertSame($request, $exception->getRequest());
        }

        $chunked = new Request('PUT', $this->url('/echo'), ['Transfer-Encoding' => 'chunked'], 'payload');
        $this->expectException(RequestException::class);
        $this->client()->sendRequest($chunked);
    }

    public function testUnsizedBodyIsStreamedChunkedWithoutExpectWait(): void
    {
        $request = (new Request('PUT', $this->url('/echo')))->withBody(new \GouveaTech\HttpClient\Tests\Fixture\UnsizedStream('streamed'));
        $started = hrtime(true);
        $response = $this->client()->sendRequest($request);
        self::assertSame('streamed', (string) $response->getBody());
        self::assertLessThan(900, (hrtime(true) - $started) / 1_000_000, 'No implicit 100-continue wait is expected.');
    }

    public function testInvalidHeaderNamesAndThrowingBodiesAreRequestExceptions(): void
    {
        $real = new Request('GET', $this->url('/binary'));
        $hostile = $this->createStub(\Psr\Http\Message\RequestInterface::class);
        $hostile->method('getMethod')->willReturn('GET');
        $hostile->method('getUri')->willReturn($real->getUri());
        $hostile->method('getRequestTarget')->willReturn('/binary');
        $hostile->method('getBody')->willReturn($real->getBody());
        $hostile->method('hasHeader')->willReturn(false);
        $hostile->method('getHeaders')->willReturn(["Bad\r\nInjected" => ['v']]);
        try {
            $this->client()->sendRequest($hostile);
            self::fail('A hostile header name must be rejected.');
        } catch (RequestException) {
            $this->addToAssertionCount(1);
        }

        $throwing = (new Request('PUT', $this->url('/echo')))
            ->withBody(new \GouveaTech\HttpClient\Tests\Fixture\UnsizedStream('abc', throwOnRead: true));
        $this->expectException(RequestException::class);
        $this->client()->sendRequest($throwing);
    }

    public function testIpv6LiteralHostsAreAcceptedByValidationAndFailAsNetworkErrors(): void
    {
        $request = new Request('GET', 'http://[::1]:1/');
        $this->expectException(NetworkException::class);
        $this->client()->sendRequest($request);
    }

    public function testRetryAfterLongerThanTheTotalTimeoutReturnsTheReceivedResponse(): void
    {
        $sleeper = new RecordingSleeper();
        $client = $this->client(
            retries: new RetryPolicy(3, false, delayStrategy: new FixedDelay(60_000), sleeper: $sleeper),
            options: new ClientOptions(connectTimeoutMs: 500, timeoutMs: 3000),
        );
        $started = hrtime(true);
        $response = $client->sendRequest($this->request('/status/503'));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('unavailable', (string) $response->getBody());
        self::assertSame([], $sleeper->delays);
        self::assertLessThan(2500, (hrtime(true) - $started) / 1_000_000);
    }

    public function testRetriesRevalidateTheDestinationOnEveryAttempt(): void
    {
        $resolver = new class implements \GouveaTech\HttpClient\DnsResolverInterface {
            public int $calls = 0;

            public function resolve(string $host): array
            {
                ++$this->calls;

                return ['127.0.0.1'];
            }
        };
        $policy = new DestinationPolicy(['http'], ['rebind.test'], [self::$port], false, $resolver);
        $client = $this->client(
            $policy,
            retries: new RetryPolicy(2, false, delayStrategy: new FixedDelay(0), sleeper: new RecordingSleeper()),
        );
        $request = new Request('GET', 'http://rebind.test:' . self::$port . '/status/503');
        // Every attempt starts a fresh resolve-and-pin, so a changed DNS answer is always re-validated.
        $client->sendRequest($request);
        self::assertSame(2, $resolver->calls);
    }

    private function client(
        ?DestinationPolicy $destinations = null,
        ?RedirectPolicy $redirects = null,
        ?RetryPolicy $retries = null,
        ?ClientOptions $options = null,
        ?RecordingObserver $observer = null,
    ): CurlClient {
        $factory = new Psr17Factory();
        return new CurlClient($factory, $factory, $factory, $options ?? new ClientOptions(), $destinations,
            $redirects ?? new RedirectPolicy(), $retries ?? new RetryPolicy(), $observer);
    }

    private function request(string $path): Request
    {
        return new Request('GET', $this->url($path));
    }

    private function url(string $path): string
    {
        return 'http://127.0.0.1:' . self::$port . $path;
    }

    /** @param list<string> $hosts */
    private function fixtureResolver(array $hosts): LocalResolver
    {
        $answers = [];
        foreach ($hosts as $host) {
            $answers[$host] = ['127.0.0.1'];
        }
        return new LocalResolver($answers);
    }
}
