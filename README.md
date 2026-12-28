# GouveaTech HTTP Client

[![License: source-available](https://img.shields.io/badge/license-source--available-orange.svg)](LICENSE)

A synchronous PSR-18 client using PHP's cURL extension and injected PSR-17 factories. The package accepts PSR-7 requests and returns PSR-7 responses; it does not ship a concrete PSR-7 implementation.

## Requirements and installation

- PHP `>=8.1 <8.6`
- `ext-curl`
- `psr/http-client`, `psr/http-factory`, and PSR-7 `psr/http-message` 1.1 or 2.x

Install the source-available 0.2 series with Composer. Select a PSR-7/PSR-17 implementation such as Nyholm PSR-7 or another implementation supported by your application.

Install the client and a concrete PSR-7/PSR-17 implementation with:

```sh
composer require gouveatech/http-client:^0.2.0 nyholm/psr7
```

Nyholm is used by the examples and development suite; it is not a required runtime dependency of this package.

## Basic use

```php
use GouveaTech\HttpClient\CurlClient;
use GouveaTech\HttpClient\ClientOptions;
use GouveaTech\HttpClient\DestinationPolicy;
use Nyholm\Psr7\Factory\Psr17Factory;

$factory = new Psr17Factory();
$destinations = new DestinationPolicy(
    allowedSchemes: ['https'],
    allowedHosts: ['api.example.test'],
    allowedPorts: [443],
);
$client = new CurlClient(
    responseFactory: $factory,
    streamFactory: $factory,
    uriFactory: $factory,
    options: new ClientOptions(connectTimeoutMs: 1000, timeoutMs: 5000),
    destinationPolicy: $destinations,
);

$request = $factory->createRequest('GET', 'https://api.example.test/v1/status');
$response = $client->sendRequest($request);
```

`sendRequest()` follows PSR-18: HTTP 3xx, 4xx and 5xx responses are returned as responses. Invalid requests raise `RequestExceptionInterface`; connection, timeout, TLS and malformed-transfer failures raise `NetworkExceptionInterface`. Exception messages do not include URLs, headers, bodies, credentials, or raw cURL error text. PSR-18 exceptions expose `getRequest()`; that required request object may contain application credentials, so do not log the exception's request object verbatim.

The returned response body stream is rewound, so `getContents()` and `__toString()` both yield the whole body. Request framing stays under the transport's control: a caller-supplied `Transfer-Encoding` header, or a `Content-Length` on a body whose size cannot be enforced, is a request error; an empty `POST`, `PUT` or `PATCH` is sent with `Content-Length: 0`; an empty header value is sent as an empty header; the implicit `Expect: 100-continue` wait is disabled unless the request sets `Expect`. The cURL URL is rebuilt from the validated scheme, host and port, and the path is sent as the request target, so a URI parser difference cannot change the connected host.

The client sends PSR-7 origin-form request targets and the `OPTIONS *` asterisk form. Proxy absolute-form and CONNECT authority-form targets are refused because this transport does not implement proxy tunneling.

## Destination modes

`CurlClient` without a `DestinationPolicy` is for URLs configured by the application as trusted integration endpoints. It still restricts schemes to HTTP or HTTPS, rejects user information and fragments, verifies TLS, disables inherited proxies, and does not follow redirects unless configured. Trusted mode performs no address classification at any hop: if redirects are enabled there, a redirect may reach any host (cross-origin credentials are still stripped). Never combine trusted mode with a user-controlled URL or redirects.

For user-controlled or otherwise untrusted URLs, pass a `DestinationPolicy`. It can restrict schemes, exact host names, and ports. Private, loopback, link-local, reserved, multicast and documentation networks are blocked by default. Every DNS answer is checked; a mixed safe/unsafe answer set is rejected. The selected validated address is pinned with cURL for the connection. IP literals, including bracketed IPv6 literals, are checked directly. The blocked ranges follow the IANA special-purpose registries: all non-public IPv4 space (including 100.64.0.0/10, 198.18.0.0/15, documentation and multicast) and, for IPv6, everything outside 2000::/3 plus the 2001::/23, 2002::/16 (6to4), 3fff::/20 and documentation blocks. IPv4-mapped and NAT64 (`64:ff9b::/96`) addresses are rejected rather than translated, so a NAT64-only network needs an explicit host allowlist with `blockPrivateNetworks: false`. Private networks can be enabled only with an exact host allowlist.

Setting `blockPrivateNetworks: false` disables private/special IP classification for the allowlisted destination. It permits matching hosts to resolve to or name loopback, link-local, private, metadata and other special networks. The exact host allowlist is still required, but it does not make those addresses public or safe. Use this only when the integration intentionally needs such destinations (for example, a controlled NAT64 route), and keep the allowlist as narrow as possible.

The system resolver uses PHP's synchronous DNS functions. A cURL timeout cannot interrupt a platform DNS lookup already in progress. Applications that require a hard DNS deadline should inject a `DnsResolverInterface` implementation with its own bounded resolver. The pinned connection still prevents a second DNS resolution from changing the address after policy approval.

The default destination policy allows HTTPS. Enable HTTP only for a controlled environment that needs it. Exact host entries do not accept wildcards. For integrations, prefer an exact host and port allowlist even when public-address blocking is also enabled.

## Redirects and credentials

Redirects are disabled by default. `RedirectPolicy(maxRedirects: 3)` opts into a maximum of three manual redirects. Each next URL is syntax-checked and passed through the destination policy immediately before its connection. Relative locations are resolved against the current URI. Redirects to non-HTTP schemes are refused.

For a cross-origin redirect, only `Accept`, `Accept-Encoding`, `Accept-Language`, and `User-Agent` are retained. Other headers, including authorization, cookies and application-specific API keys, are removed. A cross-origin redirect that would replay a request body (307/308, for example) is not followed; its 3xx response is returned. The same response behavior applies to a redirect rejected by the destination policy or a non-seekable body that would need replay. 301/302 POST and 303 non-HEAD redirects become GET and drop the body, following common browser semantics.

## Limits, TLS and retries

TLS peer and host verification are always enabled. `ClientOptions` permits a CA file or CA directory, connect and total timeouts, request/response byte caps, and aggregate response-header limits. Limits abort a transfer; oversized requests are request errors and failed/oversized responses are network errors. The total timeout covers cURL transfers, redirects, retry delays and subsequent attempts; synchronous system DNS resolution is the limitation described above.

Retries are disabled by default (`maxAttempts: 1`). An explicit `RetryPolicy` may retry network failures and status 408, 429, 500, 502, 503 or 504 for GET, HEAD, OPTIONS, PUT and DELETE. Other methods require `allowNonIdempotent: true`. Retried request bodies must be seekable. `Retry-After` delta-seconds and HTTP dates are honored up to the configured backoff cap; when the wait would not fit in the remaining total timeout, the response already received is returned instead of sleeping. Every attempt starts a new resolve-validate-pin cycle, so the destination policy applies to all attempts. Inject `RetryDelayStrategyInterface` and `SleeperInterface` for deterministic tests.

`TransferObserverInterface` receives only method, host, attempt, status, duration, response byte count and outcome. It never receives paths, query strings, headers, body content or exceptions. Use it to connect a logger or metrics backend without copying credentials into telemetry.

## Testing and benchmark

Run `composer check`. Unit and integration tests use synthetic values and a PHP server bound to loopback. `composer benchmark -- 100` reports deterministic policy-resolution cost separately from local-loopback transfer time. It does not estimate Internet or production latency and does not claim performance over another client.

### Running the distributed example

After installing the package, install a concrete PSR-7/PSR-17 implementation if the application does not already have one, then run the example from the consumer root:

```sh
composer require nyholm/psr7
php vendor/gouveatech/http-client/examples/basic.php
```

The example starts PHP's built-in server on loopback and needs `proc_open` and `stream_socket_server` enabled. It does not contact an external endpoint. From a source checkout, run `php examples/basic.php` after `composer install`.

See [integration guidance](docs/INTEGRATION.md), [architecture](ARCHITECTURE.md), and the [threat model](THREAT-MODEL.md).

## License

Version `0.2.0` is source-available under the MIT License, Commons Clause 1.0 and GouveaTech Commercial Integration and Attribution Addendum 1.0. It permits free use, study, modification, redistribution and integration into commercial software and paid SaaS products with substantial independent functionality, including where HTTP Client contributes substantially to product value. Selling or hosting HTTP Client itself, or a substantially equivalent renamed or mechanically modified package, remains restricted. Preserve original notices and identify authorship accurately. The published `v0.1.0` release remains under its original MIT terms. This is not an OSI-approved Open Source license. See [LICENSE](LICENSE).
