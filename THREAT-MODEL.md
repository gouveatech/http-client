# Threat model

## Assets

- Internal services and metadata endpoints reachable from an application host.
- Request credentials, cookies, API keys, bodies and response data.
- Availability and memory of the PHP process.
- TLS peer identity and the integrity of returned HTTP responses.

## Trust assumptions

- Application-created PSR-7 requests and injected PSR-17 factories are trusted collaborators, but URL and body data can originate from an untrusted caller.
- The operating system DNS resolver is trusted to return records; every returned address is validated and the selected address is pinned for the cURL connection.
- The application controls whether it uses trusted mode or a restricted `DestinationPolicy`.
- A custom `DnsResolverInterface`, observer, delay strategy and sleeper are application code and must be reviewed as such.

## Controls

- HTTP/HTTPS only, no URI user information or fragment, TLS verification always enabled.
- Optional exact hostname/port allowlists; private and special addresses blocked by default in restricted mode.
- DNS pinning per short-lived cURL handle, proxy environment disabled, and redirects handled manually with revalidation.
- Cross-origin redirect strips all but four negotiation/user-agent headers and refuses preserved-body replay.
- Connect/total timeouts and request, response and header byte/count limits.
- Retries disabled by default, bounded, restricted to configured idempotent methods unless the caller explicitly opts in.
- Sanitized exception text and observer events.

## Residual limits

- Trusted mode (no `DestinationPolicy`) performs no destination classification, including on redirects. It is not a mitigation for user-controlled URLs.
- In restricted mode, setting `blockPrivateNetworks: false` disables classification of private and special IP ranges for the exact allowlisted host. That host may then resolve to loopback, link-local, private, metadata or other special destinations. The allowlist still limits host names; it does not make the resolved addresses public or safe. Use this only for an intentional, controlled private-network or NAT64 integration.
- NAT64 (`64:ff9b::/96`) and IPv4-mapped IPv6 answers are blocked fail-closed; embedded-IPv4 ranges (6to4, Teredo) are blocked because the embedded address cannot be vetted.
- The system DNS resolver is synchronous; cURL's timeout cannot cancel a DNS function call that is already blocking. Inject a resolver with its own deadline when required.
- An allowed public destination can itself act as an application-layer proxy or expose data; IP classification cannot inspect the remote service's behavior. Prefer exact destination allowlists for high-risk integrations.
- Response data is accumulated into a PSR-7 stream before the synchronous call returns. The configured response cap bounds storage, but this is not an API for consuming response chunks while the connection is active.
- Network-layer policy, routing, egress firewalls and cloud metadata controls remain responsibilities of deployment environments.
