# Integration guide

## PSR-7 and PSR-17

Install a PSR-7 implementation that also implements the PSR-17 response, stream and URI factories. Pass the same factory object for all three constructor parameters when it implements each interface, or inject separate objects. `CurlClient` never constructs implementation-specific request or response classes.

## Trusted integrations

For an application-owned fixed API endpoint, configure the endpoint in application configuration, use HTTPS, and pass a destination policy with the exact host and port. Keep credentials in request headers and avoid putting secrets in URI query parameters.

## User-provided URLs

Do not pass user-supplied URLs to an unconfigured trust-mode client. Use a restricted `DestinationPolicy`, preferably with exact host and port allowlists. Keep private-network blocking enabled. If the product explicitly needs private destinations, add only the required exact host names and document the reason. Never set `blockPrivateNetworks: false` with an empty host allowlist.

## Redirects, retry and request bodies

Redirects and retries are disabled by default. Enable them only when their semantics fit the integration. A seekable body is required for replay. Cross-origin redirects discard custom headers; if one would replay a non-empty or unknown-size body, the 3xx response is returned instead of following it. Bodies of unknown size are sent with chunked framing and must not carry a `Content-Length` header. Do not opt into retries for a payment, email, webhook or other non-idempotent action unless the remote API provides an idempotency contract and the request supplies the corresponding idempotency key.

## Logging and metrics

Implement `TransferObserverInterface` to collect the sanitized `TransferResult`. Do not independently log the request URI, headers, body or exception text. The observer callback is intentionally isolated: an observer failure does not change the HTTP result.

## Long-running workers and Fibers

The client stores only constructor configuration. Request-specific callbacks, byte counters, response streams and cURL handles are local to each `sendRequest()` invocation. Reuse an immutable client across work units if injected collaborators are also safe to share; scope mutable observers, resolvers and retry collaborators appropriately.
