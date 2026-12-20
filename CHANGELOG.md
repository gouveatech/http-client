# Changelog

All notable changes to this project are recorded here.

## Unreleased

- Initial PSR-18 candidate with the cURL transport, optional SSRF destination policy, bounded manual redirects and opt-in retries.
- Hardened before the first release (GT-FRAMEWORK-012-REAUDIT-001): the IPv4 special-range blocklist now works (100.64.0.0/10, 192.0.0.0/24, documentation, 192.88.99.0/24, 198.18.0.0/15 and multicast were previously accepted as public); IPv6 6to4, Teredo, 2001::/23 and 3fff::/20 are blocked; bracketed IPv6 literals are accepted; response bodies are rewound; conflicting body framing is rejected; empty bodies send `Content-Length: 0`; empty header values are preserved; the cURL URL is rebuilt from validated components; an over-long `Retry-After` returns the received response.
- Added loopback integration, adversarial destination and retry tests, plus a reproducible benchmark.
