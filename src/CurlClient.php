<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

use CurlHandle;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Throwable;

/** A synchronous PSR-18 client backed by one short-lived cURL handle per hop. */
final class CurlClient implements ClientInterface
{
    private readonly RetryDelayStrategyInterface $delayStrategy;
    private readonly SleeperInterface $sleeper;
    private readonly ?int $largeUploadSizeOption;

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly UriFactoryInterface $uriFactory,
        private readonly ClientOptions $options = new ClientOptions(),
        private readonly ?DestinationPolicy $destinationPolicy = null,
        private readonly RedirectPolicy $redirectPolicy = new RedirectPolicy(),
        private readonly RetryPolicy $retryPolicy = new RetryPolicy(),
        private readonly ?TransferObserverInterface $observer = null,
    ) {
        $this->delayStrategy = $retryPolicy->delayStrategy ?? new ExponentialBackoff();
        $this->sleeper = $retryPolicy->sleeper ?? new SystemSleeper();
        $curlConstants = get_defined_constants(true)['curl'] ?? [];
        $largeUploadSizeOption = $curlConstants['CURLOPT_INFILESIZE_LARGE'] ?? null;
        $this->largeUploadSizeOption = is_int($largeUploadSizeOption) ? $largeUploadSizeOption : null;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $originalBody = $request->getBody();
        $bodyStart = null;
        if ($originalBody->isSeekable()) {
            try {
                $bodyStart = $originalBody->tell();
            } catch (Throwable) {
                throw new RequestException('The request body stream position is unavailable.', $request);
            }
        }

        $deadline = hrtime(true) + ($this->options->timeoutMs * 1_000_000);
        $attempt = 1;
        while (true) {
            if ($this->remainingMilliseconds($deadline) < 1) {
                throw new NetworkException($request);
            }
            if ($attempt > 1 && $bodyStart === null && $this->requestMayHaveBody($request)) {
                throw new RequestException('The request body cannot be replayed for a retry.', $request);
            }
            if ($bodyStart !== null) {
                try {
                    $originalBody->seek($bodyStart);
                } catch (Throwable) {
                    throw new RequestException('The request body cannot be replayed for a retry.', $request);
                }
            }

            try {
                $response = $this->sendWithRedirects($request, $originalBody, $bodyStart, $attempt, $deadline);
            } catch (NetworkException $exception) {
                if (hrtime(true) >= $deadline
                    || !$this->canRetry($request, $attempt, $bodyStart)
                    || !$this->retryPolicy->permits($request->getMethod())
                ) {
                    throw $exception;
                }
                $delay = $this->delayStrategy->delayMilliseconds($attempt, null);
                if ($delay >= $this->remainingMilliseconds($deadline)) {
                    throw $exception;
                }
                $this->sleeper->sleepMilliseconds($delay);
                ++$attempt;
                continue;
            }

            if (!$this->isRetryableStatus($response->getStatusCode())
                || !$this->canRetry($request, $attempt, $bodyStart)
                || !$this->retryPolicy->permits($request->getMethod())
                || hrtime(true) >= $deadline
            ) {
                return $response;
            }

            $delay = $this->delayStrategy->delayMilliseconds($attempt, $response);
            if ($delay >= $this->remainingMilliseconds($deadline)) {
                // The server asked for more time than the total timeout leaves: hand back the
                // response already received instead of sleeping until the deadline and failing.
                return $response;
            }
            $response->getBody()->close();
            $this->sleeper->sleepMilliseconds($delay);
            ++$attempt;
        }
    }

    private function sendWithRedirects(
        RequestInterface $originalRequest,
        StreamInterface $originalBody,
        ?int $bodyStart,
        int $attempt,
        int $deadline,
    ): ResponseInterface {
        $request = $originalRequest;
        $destination = null;
        for ($redirectCount = 0; ; ++$redirectCount) {
            if ($this->destinationPolicy !== null && $destination === null) {
                try {
                    $destination = $this->destinationPolicy->authorize($request->getUri());
                } catch (\RuntimeException) {
                    throw new NetworkException($originalRequest);
                } catch (Throwable) {
                    throw new RequestException('The request destination was rejected by policy.', $originalRequest);
                }
            }
            $response = $this->sendOnce($request, $originalRequest, $originalBody, $bodyStart, $attempt, $destination, $deadline);
            $destination = null;
            $status = $response->getStatusCode();
            if (!in_array($status, [301, 302, 303, 307, 308], true)
                || $redirectCount >= $this->redirectPolicy->maxRedirects
                || !$response->hasHeader('Location')
            ) {
                return $response;
            }

            try {
                $target = $this->resolveRedirect($request->getUri(), $response->getHeaderLine('Location'));
            } catch (Throwable) {
                return $response;
            }

            $redirectedRequest = $request;
            $method = $request->getMethod();
            $changesToGet = $status === 303 ? $method !== 'HEAD' : in_array($status, [301, 302], true) && $method === 'POST';
            $crossOrigin = !$this->sameOrigin($request->getUri(), $target);

            if ($crossOrigin && !$changesToGet && $this->requestMayHaveBody($request)) {
                return $response;
            }
            if (!$changesToGet && $this->requestMayHaveBody($request)
                && $request->getBody() === $originalBody && $bodyStart === null
            ) {
                return $response;
            }
            if ($changesToGet) {
                $redirectedRequest = $redirectedRequest->withMethod('GET')
                    ->withBody($this->streamFactory->createStream())
                    ->withoutHeader('Content-Length')
                    ->withoutHeader('Transfer-Encoding')
                    ->withoutHeader('Content-Type')
                    ->withoutHeader('Content-Encoding');
            }
            if ($crossOrigin) {
                $safeHeaders = ['accept', 'accept-encoding', 'accept-language', 'user-agent'];
                foreach ($redirectedRequest->getHeaders() as $name => $_values) {
                    if (!in_array(strtolower($name), $safeHeaders, true)) {
                        $redirectedRequest = $redirectedRequest->withoutHeader($name);
                    }
                }
            }

            try {
                $nextRequest = $redirectedRequest->withUri($target, false)->withRequestTarget($this->originFormTarget($target));
                $this->validateRequest($nextRequest);
                if ($this->destinationPolicy !== null) {
                    $destination = $this->destinationPolicy->authorize($target);
                }
            } catch (Throwable) {
                return $response;
            }

            $response->getBody()->close();
            $request = $nextRequest;
        }
    }

    private function sendOnce(
        RequestInterface $request,
        RequestInterface $originalRequest,
        StreamInterface $originalBody,
        ?int $bodyStart,
        int $attempt,
        ?ResolvedDestination $destination,
        int $deadline,
    ): ResponseInterface {
        $uri = $request->getUri();
        $host = strtolower($uri->getHost());
        $startTime = hrtime(true);
        $status = null;
        $responseBytes = 0;
        $outcome = 'network_error';

        try {
            $handle = curl_init();
            if (!$handle instanceof CurlHandle) {
                throw new NetworkException($originalRequest);
            }

            $responseBody = $this->streamFactory->createStream();
            $remainingMilliseconds = $this->remainingMilliseconds($deadline);
            if ($remainingMilliseconds < 1) {
                unset($handle);
                throw new NetworkException($originalRequest);
            }
            /** @var array<string, array{0:string,1:list<string>}> $headers */
            $headers = [];
            $headerBytes = 0;
            $headerLines = 0;
            $reasonPhrase = '';
            $callbackFailure = null;
            $body = $request->getBody();
            if ($body === $originalBody && $bodyStart !== null) {
                try {
                    $body->seek($bodyStart);
                } catch (Throwable) {
                    unset($handle);
                    throw new RequestException('The request body cannot be replayed.', $originalRequest);
                }
            }
            $requestBytes = 0;
            $method = strtoupper($request->getMethod());
            $bodySize = $this->remainingBodySize($request, $body, $body === $originalBody ? $bodyStart : null);
            if ($bodySize !== null && $bodySize > $this->options->maxRequestBytes) {
                unset($handle);
                throw new RequestException('The request body exceeds the configured size limit.', $originalRequest);
            }
            if ($request->hasHeader('Content-Length')) {
                $contentLength = trim($request->getHeaderLine('Content-Length'));
                if (preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $contentLength) !== 1
                    || (strlen($contentLength) > 18)
                    || ($bodySize !== null && (int) $contentLength !== $bodySize)
                    || (int) $contentLength > $this->options->maxRequestBytes
                ) {
                    unset($handle);
                    throw new RequestException('The request Content-Length is invalid.', $originalRequest);
                }
            }

            $statusCode = null;
            $headerCallback = function (CurlHandle $curl, string $line) use (&$headers, &$headerBytes, &$headerLines, &$statusCode, &$reasonPhrase, &$callbackFailure): int {
                $length = strlen($line);
                $headerBytes += $length;
                ++$headerLines;
                if ($headerBytes > $this->options->maxHeaderBytes || $headerLines > $this->options->maxHeaderLines || $length > 8192) {
                    $callbackFailure = 'headers_too_large';
                    return 0;
                }

                $trimmed = rtrim($line, "\r\n");
                if (preg_match('/\AHTTP\/\d(?:\.\d)?\s+([0-9]{3})(?:[ \t]+([^\r\n]*))?\z/D', $trimmed, $match) === 1) {
                    if (isset($match[2]) && preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $match[2]) === 1) {
                        $callbackFailure = 'malformed_status';
                        return 0;
                    }
                    $statusCode = (int) $match[1];
                    $reasonPhrase = isset($match[2]) ? trim($match[2]) : '';
                    $headers = [];
                    return $length;
                }
                if ($trimmed === '') {
                    return $length;
                }
                if ($statusCode === null || $trimmed[0] === ' ' || $trimmed[0] === "\t" || !str_contains($trimmed, ':')) {
                    $callbackFailure = 'malformed_headers';
                    return 0;
                }

                [$name, $value] = explode(':', $trimmed, 2);
                if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/D', $name) !== 1
                    || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1
                ) {
                    $callbackFailure = 'malformed_headers';
                    return 0;
                }

                $key = strtolower($name);
                if (!isset($headers[$key])) {
                    $headers[$key] = [$name, []];
                }
                $headers[$key][1][] = trim($value, " \t");
                return $length;
            };
            $writeCallback = function (CurlHandle $curl, string $chunk) use ($responseBody, &$responseBytes, &$callbackFailure): int {
                $length = strlen($chunk);
                if ($responseBytes + $length > $this->options->maxResponseBytes) {
                    $callbackFailure = 'response_too_large';
                    return 0;
                }
                try {
                    $written = $responseBody->write($chunk);
                } catch (Throwable) {
                    $callbackFailure = 'response_stream_failure';
                    return 0;
                }
                if ($written !== $length) {
                    $callbackFailure = 'response_stream_failure';
                    return 0;
                }
                $responseBytes += $length;
                return $length;
            };

            $options = [
                CURLOPT_URL => $this->originUrl($uri, $originalRequest),
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_REQUEST_TARGET => $request->getRequestTarget(),
                CURLOPT_HTTPHEADER => $this->headerLines($request, $bodySize, $body),
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT_MS => min($this->options->connectTimeoutMs, $remainingMilliseconds),
                CURLOPT_TIMEOUT_MS => $remainingMilliseconds,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROXY => '',
                CURLOPT_NOPROXY => '*',
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_HEADERFUNCTION => $headerCallback,
                CURLOPT_WRITEFUNCTION => $writeCallback,
                CURLOPT_NOSIGNAL => true,
            ];
            if ($destination !== null && filter_var($destination->host, FILTER_VALIDATE_IP) === false) {
                $options[CURLOPT_RESOLVE] = [$destination->curlResolveEntry()];
            }
            if ($this->options->caFile !== null) {
                $options[CURLOPT_CAINFO] = $this->options->caFile;
            }
            if ($this->options->caDirectory !== null) {
                $options[CURLOPT_CAPATH] = $this->options->caDirectory;
            }
            if ($method === 'HEAD') {
                $options[CURLOPT_NOBODY] = true;
            }

            $hasBody = $this->requestMayHaveBody($request);
            if ($hasBody) {
                $options[CURLOPT_UPLOAD] = true;
                if ($bodySize !== null) {
                    if ($this->largeUploadSizeOption !== null) {
                        $options[$this->largeUploadSizeOption] = $bodySize;
                    } elseif ($bodySize <= 2_147_483_647) {
                        // PHP exposed the 64-bit cURL option only in PHP 8.5.
                        // Older builds use a C long here, which is 32-bit on Windows.
                        $options[CURLOPT_INFILESIZE] = $bodySize;
                    }
                }
                $options[CURLOPT_READFUNCTION] = function (CurlHandle $curl, mixed $stream, int $maximum) use ($body, &$requestBytes, &$callbackFailure): string {
                    if ($requestBytes >= $this->options->maxRequestBytes) {
                        if ($body->eof()) {
                            return '';
                        }
                        $callbackFailure = 'request_too_large';
                        return '';
                    }
                    try {
                        $chunk = $body->read(min($maximum, max(1, $this->options->maxRequestBytes - $requestBytes)));
                    } catch (Throwable) {
                        $callbackFailure = 'request_stream_failure';
                        return '';
                    }
                    if ($chunk === '' && !$body->eof()) {
                        $callbackFailure = 'request_stream_failure';
                        return '';
                    }
                    $requestBytes += strlen($chunk);
                    if ($requestBytes > $this->options->maxRequestBytes) {
                        $callbackFailure = 'request_too_large';
                        return '';
                    }
                    return $chunk;
                };
            }

            try {
                $configured = curl_setopt_array($handle, $options);
            } catch (Throwable) {
                $configured = false;
            }
            if (!$configured) {
                unset($handle);
                throw new NetworkException($originalRequest);
            }

            $success = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            unset($handle);

            if ($callbackFailure === 'request_too_large') {
                throw new RequestException('The request body exceeds the configured size limit.', $originalRequest);
            }
            if ($callbackFailure === 'request_stream_failure') {
                throw new RequestException('The request body stream could not be read.', $originalRequest);
            }
            if ($success === false || $callbackFailure !== null || $status < 200 || $status > 599) {
                $responseBody->close();
                throw new NetworkException($originalRequest);
            }

            try {
                if ($responseBody->isSeekable()) {
                    $responseBody->rewind();
                }
                $response = $this->responseFactory->createResponse($status, $reasonPhrase)->withBody($responseBody);
                foreach ($headers as [$name, $values]) {
                    $response = $response->withHeader($name, $values);
                }
            } catch (Throwable) {
                $responseBody->close();
                throw new NetworkException($originalRequest);
            }
            $outcome = 'response';
            return $response;
        } finally {
            if ($this->observer !== null) {
                $duration = (int) floor((hrtime(true) - $startTime) / 1_000_000);
                try {
                    $this->observer->completed(new TransferResult(
                        strtoupper($request->getMethod()),
                        $host,
                        $attempt,
                        $status,
                        $duration,
                        $responseBytes,
                        $outcome,
                    ));
                } catch (Throwable) {
                    // Instrumentation failures do not change HTTP request results.
                }
            }
        }
    }

    private function validateRequest(RequestInterface $request): void
    {
        $method = $request->getMethod();
        $uri = $request->getUri();
        $requestTarget = $request->getRequestTarget();
        if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/D', $method) !== 1
            || strlen((string) $uri) > 8192
            || $requestTarget === ''
            || strlen($requestTarget) > 8192
            || preg_match('/[\x00-\x20\x7f#]/', $requestTarget) === 1
            || ($requestTarget !== '*' && !str_starts_with($requestTarget, '/'))
            || ($requestTarget === '*' && strtoupper($method) !== 'OPTIONS')
            || !in_array(strtolower($uri->getScheme()), ['http', 'https'], true)
            || $uri->getHost() === ''
            || !$this->isValidHost($uri->getHost())
            || $uri->getUserInfo() !== ''
            || $uri->getFragment() !== ''
            || ($uri->getPort() !== null && ($uri->getPort() < 1 || $uri->getPort() > 65535))
        ) {
            throw new RequestException('The HTTP request target or method is invalid.', $request);
        }

        $body = $request->getBody();
        if (!$body->isReadable() && $this->requestMayHaveBody($request)) {
            throw new RequestException('The request body stream is not readable.', $request);
        }
        $size = $body->getSize();
        if ($size !== null && $size > $this->options->maxRequestBytes) {
            throw new RequestException('The request body exceeds the configured size limit.', $request);
        }
    }

    /**
     * Builds the cURL header list. Message framing stays under cURL's control: a caller-supplied
     * Transfer-Encoding, or a Content-Length that cannot be enforced against the stream, is refused
     * so one request can never carry two conflicting body lengths.
     *
     * @return list<string>
     */
    private function headerLines(RequestInterface $request, ?int $bodySize, StreamInterface $body): array
    {
        $lines = [];
        $hasExpect = false;
        foreach ($request->getHeaders() as $name => $values) {
            $name = (string) $name;
            if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/D', $name) !== 1) {
                throw new RequestException('The request contains an invalid header name.', $request);
            }
            $lower = strtolower($name);
            if ($lower === 'transfer-encoding') {
                throw new RequestException('Transfer-Encoding is managed by the transport.', $request);
            }
            $hasExpect = $hasExpect || $lower === 'expect';
            foreach ($values as $value) {
                $value = (string) $value;
                if (preg_match('/[\r\n\x00]/', $value) === 1) {
                    throw new RequestException('The request contains an invalid header value.', $request);
                }
                // "Name:" would delete the header inside cURL; "Name;" sends it empty.
                $lines[] = $value === '' ? $name . ';' : $name . ': ' . $value;
            }
        }

        $mayHaveBody = $this->requestMayHaveBody($request);
        if ($mayHaveBody && $bodySize === null && $request->hasHeader('Content-Length')) {
            throw new RequestException('Content-Length cannot be enforced for a body of unknown size.', $request);
        }
        if (!$mayHaveBody && !$request->hasHeader('Content-Length')
            && in_array(strtoupper($request->getMethod()), ['POST', 'PUT', 'PATCH'], true)
        ) {
            $lines[] = 'Content-Length: 0';
        }
        if ($mayHaveBody && !$hasExpect) {
            // Avoid the implicit 100-continue wait that cURL adds for large or chunked uploads.
            $lines[] = 'Expect:';
        }

        return $lines;
    }

    /** The cURL URL is rebuilt from validated components; the path travels as the request target. */
    private function originUrl(UriInterface $uri, RequestInterface $request): string
    {
        $host = DestinationPolicy::canonicalHost($uri->getHost());
        if ($host === null) {
            throw new RequestException('The request host is invalid.', $request);
        }
        if (str_contains($host, ':')) {
            $host = '[' . $host . ']';
        }
        $port = $uri->getPort();

        return strtolower($uri->getScheme()) . '://' . $host . ($port === null ? '' : ':' . $port) . '/';
    }

    private function resolveRedirect(UriInterface $base, string $location): UriInterface
    {
        if ($location === '' || strlen($location) > 8192 || preg_match('/[\x00-\x20\x7f]/', $location) === 1) {
            throw new \InvalidArgumentException('Invalid redirect URI.');
        }
        $parts = parse_url($location);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('Invalid redirect URI.');
        }

        $basePort = $base->getPort();
        $baseOrigin = strtolower($base->getScheme()) . '://' . strtolower($base->getHost())
            . (($basePort === null || $basePort === 80 && strtolower($base->getScheme()) === 'http'
                || $basePort === 443 && strtolower($base->getScheme()) === 'https') ? '' : ':' . $basePort);

        if (isset($parts['scheme'])) {
            $absolute = $location;
        } elseif (str_starts_with($location, '//')) {
            $absolute = $base->getScheme() . ':' . $location;
        } else {
            $relative = parse_url($location);
            if (!is_array($relative)) {
                throw new \InvalidArgumentException('Invalid redirect URI.');
            }
            $path = $relative['path'] ?? '';
            if ($path === '') {
                $path = $base->getPath();
                $query = isset($relative['query']) ? '?' . $relative['query']
                    : ($base->getQuery() !== '' ? '?' . $base->getQuery() : '');
            } else {
                if (!str_starts_with($path, '/')) {
                    $basePath = $base->getPath();
                    $lastSlash = strrpos($basePath, '/');
                    $directory = $lastSlash === false ? '/' : substr($basePath, 0, $lastSlash + 1);
                    $path = $directory . $path;
                }
                $query = isset($relative['query']) ? '?' . $relative['query'] : '';
            }
            $path = $this->removeDotSegments($path);
            $absolute = $baseOrigin . ($path === '' ? '/' : $path) . $query;
        }

        $uri = $this->uriFactory->createUri($absolute)->withFragment('');
        if (strtolower($uri->getScheme()) !== 'http' && strtolower($uri->getScheme()) !== 'https') {
            throw new \InvalidArgumentException('Redirect scheme is not supported.');
        }
        return $uri;
    }

    private function removeDotSegments(string $path): string
    {
        $input = $path;
        $output = '';
        while ($input !== '') {
            if (str_starts_with($input, '../')) {
                $input = substr($input, 3);
            } elseif (str_starts_with($input, './')) {
                $input = substr($input, 2);
            } elseif (str_starts_with($input, '/./')) {
                $input = substr($input, 2);
            } elseif ($input === '/.') {
                $input = '/';
            } elseif (str_starts_with($input, '/../')) {
                $input = substr($input, 3);
                $output = preg_replace('~/[^/]*$~', '', $output) ?? '';
            } elseif ($input === '/..') {
                $input = '/';
                $output = preg_replace('~/[^/]*$~', '', $output) ?? '';
            } elseif ($input === '.' || $input === '..') {
                $input = '';
            } else {
                $slash = str_starts_with($input, '/') ? strpos($input, '/', 1) : strpos($input, '/');
                if ($slash === false) {
                    $output .= $input;
                    $input = '';
                } else {
                    $output .= substr($input, 0, $slash);
                    $input = substr($input, $slash);
                }
            }
        }
        return $output;
    }

    private function sameOrigin(UriInterface $left, UriInterface $right): bool
    {
        $leftScheme = strtolower($left->getScheme());
        $rightScheme = strtolower($right->getScheme());
        $leftPort = $left->getPort() ?? ($leftScheme === 'https' ? 443 : 80);
        $rightPort = $right->getPort() ?? ($rightScheme === 'https' ? 443 : 80);
        return $leftScheme === $rightScheme && strtolower($left->getHost()) === strtolower($right->getHost()) && $leftPort === $rightPort;
    }

    private function originFormTarget(UriInterface $uri): string
    {
        $path = $uri->getPath();
        $target = $path === '' ? '/' : $path;
        if ($uri->getQuery() !== '') {
            $target .= '?' . $uri->getQuery();
        }
        return $target;
    }

    private function requestMayHaveBody(RequestInterface $request): bool
    {
        $size = $request->getBody()->getSize();
        return $size === null || $size > 0;
    }

    private function remainingBodySize(RequestInterface $request, StreamInterface $body, ?int $bodyStart): ?int
    {
        $size = $body->getSize();
        if ($size === null) {
            return null;
        }
        if ($request->getBody() === $body && $bodyStart !== null) {
            return max(0, $size - $bodyStart);
        }
        return $size;
    }

    private function canRetry(RequestInterface $request, int $attempt, ?int $bodyStart): bool
    {
        if ($attempt >= $this->retryPolicy->maxAttempts) {
            return false;
        }
        return !$this->requestMayHaveBody($request) || $bodyStart !== null;
    }

    private function isRetryableStatus(int $status): bool
    {
        return in_array($status, [408, 429, 500, 502, 503, 504], true);
    }

    private function remainingMilliseconds(int $deadline): int
    {
        return (int) floor(max(0, $deadline - hrtime(true)) / 1_000_000);
    }

    private function isValidHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return DestinationPolicy::canonicalHost($host) !== null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        if (strlen($host) > 253 || str_contains($host, '%') || str_contains($host, '..')) {
            return false;
        }
        return preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\z/Di', $host) === 1
            && preg_match('/\A(?:[0-9.]+|0x[0-9a-f.]+)\z/iD', $host) !== 1;
    }
}
