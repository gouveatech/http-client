# Changelog

All notable changes to this project are recorded here.

## v0.2.0 — 2026-12-28

- Apply the approved GouveaTech source-available license terms. The published `v0.1.0` release remains under MIT.
- Update installation guidance to select the source-available series.
- No PHP API or runtime requirements changed.

## Unreleased

No unreleased changes.

## v0.1.0 — 2026-12-20

- First stable release of the synchronous PSR-18 cURL client with injected PSR-17 factories, PSR-7 1.1/2.x interoperability, bounded transfers, restricted destination policy, manual redirects and opt-in retries.
- Security and transport hardening from GT-FRAMEWORK-012-REAUDIT-001: CIDR-based IPv4/IPv6 blocking, validated-address pinning, canonical IPv6 literals, safe request framing, rewound response streams, sanitized errors and bounded retry timing.
- Includes loopback integration and adversarial destination regressions. Trusted mode is documented as performing no SSRF address classification.
