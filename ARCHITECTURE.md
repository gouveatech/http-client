# Architecture

## Runtime boundary

`CurlClient` implements `Psr\Http\Client\ClientInterface`. It accepts PSR-7 request objects and injected PSR-17 response, stream and URI factories. The package does not choose or bundle a PSR-7 implementation. Its only runtime transport dependency is `ext-curl`; Core, Logging and other GouveaTech packages are not required.

## Request lifecycle

1. Validate HTTP method, URI, origin-form/asterisk request target, body readability and configured size limits.
2. If a destination policy is present, resolve and validate the destination, then pin the selected address to a fresh cURL handle.
3. Stream request bytes through cURL's read callback and response bytes directly into the injected PSR-7 stream.
4. Enforce total/connect timeouts and aggregate header/request/response limits.
5. Return the HTTP response unchanged in status semantics, including 4xx/5xx.
6. If explicitly enabled, follow a bounded redirect chain manually or retry an eligible transient outcome.

Each transfer and redirect hop gets a short-lived cURL handle. No request, tenant, credential, response, retry or Fiber state is stored on the client. Injected factories, policies, observers and resolver objects are application-owned collaborators; callers should scope mutable collaborators to their own work unit.

## Security boundaries

The restricted destination policy rejects any DNS set containing an unsafe answer and pins the selected address using `CURLOPT_RESOLVE`. cURL still receives the original host in the URL, preserving HTTP Host and TLS name verification. Proxies and automatic redirects are disabled so they cannot bypass this decision. Every redirected request goes through destination validation before the next connection.

The trust-mode client (no destination policy) is only suitable for application-configured integration URLs. It is not a safe default for a user-provided URL. System DNS resolution is synchronous and outside cURL's cancellable transfer timeout; an injected resolver can provide a stricter deadline.

## Retry and observer boundaries

Retry behavior is opt-in, bounded, and uses an injectable delay strategy and sleeper. Request replay requires a seekable body. Observer data is an immutable scalar-only summary without paths, query strings, headers, content or exception objects. PSR-18 error objects expose the request through `getRequest()`; only their messages are sanitized, and consumers should not log that request object wholesale.
