# Security policy

## Supported versions

Only the current supported package line receives security fixes. Runtime requirements are PHP `>=8.1 <8.6` and `ext-curl`.

## Reporting a vulnerability

Use GitHub's private vulnerability reporting for `gouveatech/http-client`. Do not include real credentials, customer URLs, personal data, or production response bodies in a report. Provide a minimal synthetic reproduction and the affected package version.

## Security defaults

- TLS verification is always enabled; there is no option to silently disable it.
- The cURL client disables environment-selected proxies and automatic redirects.
- Requests and response headers/bodies have configurable size caps and total/connect timeouts.
- The optional destination policy rejects private/special addresses by default and pins a validated DNS address to the cURL connection.
- Redirect targets are checked again, and cross-origin credentials/custom headers are removed.
- Retries are opt-in and do not repeat non-idempotent methods by default.
- Exception messages and observer events omit credentials, full URLs, request bodies, and raw transport diagnostics. The PSR-18 `getRequest()` method still exposes the request object required by the standard; consumers must not log it verbatim.

The default resolver is synchronous. A system DNS lookup already in progress cannot be interrupted by the cURL timeout. Use an injected bounded resolver where a hard DNS deadline is required.
