# Security and compatibility upgrade — Qbix Server 2.6.0

This is a bug-fix backport from the shared HTTP server code. It does not add
SafeServer's branch isolation, SafeScript policy, Studio, or additional user roles.
Qbix remains a single-owner control panel running trusted application PHP.

## Before deploying

- Back up the existing app and private `local/panel.json`. On first panel use the
  password hash and live sessions migrate to locked, atomically written
  `local/panel-auth.json`; app/domain settings remain in `panel.json`.
  Keep the new auth file and its lock outside your document root. Packed,
  self-contained deployments use their writable `qbixserver.data/` directory.
  Do not remove the auth file to recover a session; that could reopen initial setup.
- Existing browser sessions must sign in again. Unexpired legacy native bearer
  tokens remain valid until expiry; stored session identifiers are now digests.
  New passwords must fit bcrypt's 6–72-byte limit. Change your password to revoke
  other sessions; logout revokes the current one.
- Replace old bundled/distributed mesh keys with a fresh node-generated key if
  you ever deployed a previous repository copy containing them. Removing the
  tracked key from this release does not erase it from historical Git commits.
- Restrict network access to the origin when using a reverse proxy. The default
  trusted proxies are loopback addresses; configure
  `Q.webserver.proxy.trusted` with specific proxy IPs/CIDRs for other hosts.
  The proxy must overwrite client-supplied forwarded headers and report the actual
  original scheme, host (including non-default port), and client IP. Unlike
  SafeServer's separate HTTP-origin configuration, this setting does not trust
  all remote proxies automatically. An empty list trusts none.

## Panel and diagnostics

Browser authentication requires HTTPS, except for development on local loopback.
The server returns only setup/login HTML before authentication, and sends a Secure,
HttpOnly, SameSite=Strict `__Host-Q_panel_session` cookie for HTTPS. The development
cookie is also HttpOnly and SameSite=Strict. Browser JSON mutations require an
exact same-origin Origin header; GET requests to mutable API routes return 405.
Native clients may log in via JSON POST and use the returned token through
`Authorization: Bearer ...`. Do not transmit credentials over remote plaintext
networks. Failed password attempts are bounded per effective IP and survive restart.

`/Q/health` remains public and returns `{"status":"ok"}` for liveness checks.
Detailed stats, metrics, PHP information, cluster status and the dashboard require
authentication. Monitoring clients can set `Q.dashboard.token` and send it in
the Authorization header. URL tokens are no longer accepted. Browser dashboard
WebSockets require an authenticated same-origin session; use the panel to sign in.

## HTTP and WebSockets

Request boundaries are validated uniformly regardless of HTTP method. Invalid
or ambiguous body lengths and chunk framing are rejected instead of being passed
through; the server also bounds header and pending-body buffers. Valid chunked
bodies, extensions, trailers and HTTP pipelining remain supported.

Application WebSocket origins must exactly match the effective scheme, host and
port, unless explicitly allowed in `Q.webserver.sockets.allowedOrigins`.
Native clients without an Origin remain supported. WebSocket handshake keys,
versions, masking, lengths and message rates are checked. Fragmented data frames
are rejected (message reassembly is not implemented). Defaults are 50 connections
per IP, 100 incoming frames per second, and a 300-second idle timeout. See
[configuration](configuration.md) for tuning these limits.

## Verification

Run `php tests/http-framing.php`,
`python3 tests/http-framing-http.py`, and
`python3 tests/security-backport-http.py`. The latter accepts `--server` to
test the rebuilt PHAR and `--browser` to exercise the control panel using Playwright
and an installed Chromium. For local tests set `TEST_CHROMIUM` or
`TEST_PLAYWRIGHT_MODULE` if your installation uses nonstandard paths.
