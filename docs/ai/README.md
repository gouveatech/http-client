# AI maintenance notes

Keep PSR-18 response semantics, per-connection DNS pinning, no implicit cross-origin credential forwarding, byte/time bounds, and opt-in retry behavior aligned between code, tests, examples and user documentation. Never test against production or a third-party service. Use only the loopback fixture and synthetic values.
