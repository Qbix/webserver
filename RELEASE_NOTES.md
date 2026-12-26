# Qbix Server 3.0

## Session isolation — 2026-12-26

Session data from one visitor no longer leaks to the next request in persistent-worker and `--workers=0` modes. The fix addresses three vectors:

**`$_SESSION` and session ID carry-over.** A new `Q_WebServer_State::resetSession()` method closes any active session, unsets `$_SESSION`, and clears the session ID between requests. Called in `Pool::resetBetweenRequests()` before restoring static properties, and in `WebServer.php` after `ob_get_clean()` / `header_remove()` on both the fork-failed and normal dispatch paths.

**`http_response_code()` carry-over.** A status code set by one request (e.g. `http_response_code(412)`) persisted into the next worker cycle. `http_response_code(200)` is now called during reset.

**Static properties filled during session save.** Application code in a custom `SessionHandler::write()` could fill static caches during the save. The snapshot's `restoreStatics()` now runs last in the reset sequence (after the session save), so any statics populated during the save are cleaned before the next request.

**Source-transform bypass for `--app` mode.** When running with `--app` (Qbix Platform), the compat source rewriter is now skipped. The Platform manages sessions through its own classes; rewriting its source would redirect `session_*()` calls to the compat emulation and bypass the Platform's session handlers.

A regression test (`tests/session-isolation.sh`) verifies all four modes: persistent workers, `--workers=0`, fork-per-request, and native sessions with `skipSourceCodeTransform`.

## Branch isolation and security

Branches now carry kernel-enforced isolation between the branch worker and the trunk filesystem. Each branch is assigned a dedicated Unix UID from the configured range (`Q.webserver.sandbox.uidBase`, default 60000). After fork, the worker calls `posix_setgid` then `posix_setuid` to drop to that UID before any application code runs. Because the trunk files are owned by the server's own user (typically UID 1000) and are not world-writable, a branch worker that escapes the PHP-level sandbox — via a native C extension, FFI, or a subprocess — hits a kernel permission denial rather than a silent write to the live trunk. The PHP-level sandbox (open_basedir, Compat stream wrapper) remains in place as a first line, with UID isolation as the backstop.

Running as root is not required. Grant just the two capabilities the server needs:

```
setcap cap_setuid,cap_setgid+eip /path/to/qbixserver-linux-x86_64
```

`detectCapabilities()` now reads `/proc/self/status` and checks the effective capability bitmask (CAP_SETUID bit 7, CAP_SETGID bit 6) in addition to checking for root. On macOS and BSD, where `/proc` is absent or optional, root is still needed for UID isolation; the check skips silently and the PHP-level sandbox is used alone.

If `posix_setgid` or `posix_setuid` fail at request time despite the startup detection succeeding (a race, a kernel policy, a container restriction), the worker falls back to the PHP-level sandbox, clears the `$canSetuid` flag so it does not retry, and logs a warning naming the failed syscall and errno. When a branch is created on a server without either root or the capabilities, the server logs a clear advisory explaining that only the PHP-level sandbox is active and showing the `setcap` command that would enable UID isolation.

The Domains tab shows a TLS badge on branch subdomains: green when the branch has its own certificate, yellow when it inherits the wildcard from the main domain, and red when TLS is not configured.

## File manager 3.0

The built-in file manager (`/Q/files/`) moves from a plain directory listing to a two-mode browser with rich selection, bulk actions, media preview, and a secure capability model.

A gallery mode sits alongside the original list view. Toggle between the two with the grid icon in the toolbar; the choice persists across page loads. Gallery mode renders a responsive thumbnail grid using the server's image resize endpoint (`?w=240`), which serves AVIF or WebP depending on browser support. Images not yet in the cache are served at their original size on the first load and cached from then on. Non-image files get a large file-type icon in the same grid slot so the layout stays uniform.

Clicking any image thumbnail opens a lightbox: full-viewport, dimmed background, keyboard navigation (← / → through the folder, Escape to close), swipe gestures on touch. A caption bar shows the filename and two download buttons — the original file and a converted copy at a chosen format and resolution.

Multi-select works in both modes. In gallery mode a checkbox appears on each thumbnail on hover, always visible on touch screens. In list mode a checkbox column sits at the left of every row, hidden until you hover or select. Selecting any item reveals a floating selection bar at the bottom of the page with a count and action buttons. The selection carries across both views.

The selection bar in gallery mode offers a bulk-download action: choose a target format (original, JPEG, PNG, WebP, AVIF) and a longest-edge size (original, 2048, 1024, 512), and the server packages the converted images into a ZIP the browser downloads. A mix of images and other files restricts the format and size controls to the image subset. In list mode the bar shows Move and Delete.

Uploading a ZIP archive triggers a one-time prompt: keep the archive as-is, or extract it into the current folder. The extraction happens on the server and the view refreshes. The prompt appears only on a fresh drop of an archive; a second upload of the same name never re-prompts.

Bulk Move opens a folder-picker dialog rather than a text field. The picker starts at the current directory, lists only subdirectories, and has breadcrumb navigation. The same picker is used by the right-click context menu. Bulk Delete asks for a typed confirmation and reports errors per item without stopping the rest.

The context-menu rename action called `.rsplit()`, a Python method that does not exist in JavaScript. The rename dialog now derives the parent directory with `lastIndexOf`.

**PATCH-based diff sync.** File metadata updates use a JSON Patch payload so a rename or tag change does not retransmit the file content.

**5-tier permission model.** Files are classified into five tiers by extension: styles → markup → script → config → code. Each tier has an independent allow/deny policy enforced at upload and serve time. PHP writes are blocked at every tier regardless of policy. `denyPaths` is enforced in the Manage IDE API so path traversal through the management interface is not possible.

**JWT capability tokens.** Read, write, and delete operations against `/Q/files/` require a signed capability token scoped to a path prefix. The token is issued by the server on authenticated request and validated on every mutating operation. A test suite (`tests/test_files_security.sh`) covers auth bypass, path traversal, tombstone race, and bulk operations.

## Messaging relay

Qbix Server now handles inbound and outbound email, XMPP, and generic webhook relay without any external daemon.

**Inbound SMTP.** The server can accept email directly on port 2525 (configurable via `Q.smtpserver.port`). The listener runs inside the same `Q_Evented` stream_select loop as the HTTP server — no separate process. STARTTLS is supported when a cert and key are configured under `Q.smtpserver.tls`. When a message arrives the server parses the full RFC 2822 envelope (from, to, cc, subject, plain text, HTML, attachments, messageId, inReplyTo, references, remote address) and fires `Q::event('Q/relay/email/incoming', $params)` so app code handles it. Run the SMTP listener alone with `--server=smtp`; it boots the same app as the HTTP server and uses the same config.

**Outbound SMTP.** `Q_Relay_SmtpClient::send()` delivers email through any SMTP relay (default 127.0.0.1:587, STARTTLS). Auth is optional — omit user/pass for an unauthenticated local relay. DKIM signing is built in: provide a PEM private key (RSA or Ed25519), selector, and domain under `Q.smtpserver.dkim` and every outbound message is signed before delivery. The file manager uses it for slug-hit notifications; it is also available directly to any PHP or SafeScript handler.

**XMPP component.** `Q_WebServer_Xmpp` implements XEP-0114 (the XMPP component protocol). Point it at an ejabberd, Prosody, or OpenFire server and the Qbix app handles all stanzas for a subdomain (e.g. `relay.example.com`) without running a full XMPP server. Set `Q.xmppserver.listen = true` to accept client connections directly instead. The XMPP event loop runs inside the same Q_Evented loop as HTTP.

**Webhook receiver.** `GET` or `POST /Q/relay/hook/{platform}` accepts inbound webhooks. Each platform adapter supplies a `verify()` method that authenticates the request (Stripe signature, GitHub `X-Hub-Signature-256`, etc.); the route fires the appropriate app event on success and returns the platform's expected acknowledgment. `POST /Q/relay/push` is an HMAC-authenticated internal push: the sender includes `X-Relay-Signature` (hex HMAC-SHA256 of `timestamp + "." + body`), `X-Relay-Timestamp` (must be within five minutes), and a per-sender secret. Each signature is accepted exactly once, so replay attacks are blocked at the route.

**Relay rooms.** `Q_WebServer_RelayRoom` is a WebSocket room handler for upstream relay rooms — IRC channels, Slack-style rooms, or any stream of messages from a remote service. Clients connect over WebSocket and send `{type: "message", body: "…"}` frames; the server fans them out, keeps a configurable backlog (default 50 messages), enforces a per-client rate limit, and rejects bodies over `maxBody` bytes (default 4000). Anonymous access is off by default (`allowAnonymous: false`). New joiners receive the backlog as a `relay/history` event so they catch up without a separate API call.

Source files: `src/Q/SmtpServer.php`, `src/Q/WebServer/Smtp.php`, `src/Q/WebServer/Xmpp.php`, `src/Q/Relay/SmtpClient.php`.

## First-run wizard

New installations now launch an interactive terminal wizard instead of silently dropping to a port. `Q_WebServer_FirstRun::maybeRun()` fires when no domains are configured and the process has a TTY. It detects the LAN and public IP, presents them as ready-to-use URLs, and offers three paths: open the browser now (O), claim a domain with nginx/caddy/apache (C), or skip (S). Each path is a full screen-replacement TUI driven by single-key input; Ctrl+C is preserved throughout via `stty -icanon -echo` without `-isig`.

The claim flow walks through server detection, config generation, sudo application, and cert provisioning in one pass. It writes the reverse-proxy block, symlinks it into sites-enabled, tests the config, and reloads the server — all from the terminal, with no manual editing.

## Smart startup diagnostics

The startup box now reports what the server found about its own environment:

- **Git build info.** The version line shows `v3.0  (main·443e332)` when running from a git working tree, so a crash report or screenshot identifies the exact build.
- **SSL cert expiry.** The HTTPS line appends `(cert: 87d)` in green, yellow (≤30 days), or red (≤7 days).
- **OPcache status.** The PHP line warns in yellow when `opcache.enable=0`, since running without OPcache has a measurable throughput cost.
- **Firewall check.** On Linux, if `ufw` is active and the HTTP port is not in its ALLOW rules, a red warning row names the exact `ufw allow` command.
- **Duplicate instance.** If another `qbixserver.php` PID is detected via `ps`, a yellow warning appears before the box.
- **IP detection.** LAN IP from `ip route get 8.8.8.8` (Linux) or `ipconfig getifaddr` (macOS); public IP from the cloud metadata endpoint (`169.254.169.254`, 0.5 s) before falling back to `api.ipify.org` (1.5 s), so cloud VMs get their external IP without an outbound request.
- **Port errors.** EACCES (privileged port) and EADDRINUSE (port taken) are now distinguished with colored output. On EADDRINUSE, `Q_WebServer_PortOwner::report()` names the process holding the port. On EACCES, `pcntl_exec` relaunches with a free port above 1024.

## SafeScript integration

SafeScript — a safe computational subset of JavaScript — is now bundled as a first-class runtime.

`Q_WebServer_SafeScript` dispatches server-side `.safe` file execution. The `src/vendor/safescript-php` submodule provides the PHP evaluator. Browser-side, `web/js/safescript/safescript.min.js` lets clients evaluate SafeScript locally before submitting results.

A working demo app (`demo/`) uses SafeScript for all untrusted-code execution — form logic, computed fields, and server-side rule enforcement — with neither `eval` nor a subprocess.

## Control panel

The panel gains two new tabs and AI launch buttons on every app card.

**Analytics tab.** Request counts, error rates, and top paths displayed as a time-series. Data comes from the same in-process metrics store as `/Q/health`.

**Collaborate tab.** Lists the team members with access to this server instance and their role (admin, developer, viewer).

**Open with Claude / ChatGPT.** Each app card shows AI launch buttons that deep-link to the app's MCP endpoint, pre-loaded in the AI assistant's context window.

## Domain claiming

The panel's Domains tab can now detect unclaimed domains (DNS pointing at this server's IP, no reverse-proxy config present) and provision them in one click. `apiDomainClaimDetect` probes DNS and returns the list of claimable names. `apiDomainClaimApply` generates an nginx, caddy, or apache config block, writes it, and reloads the web server via sudo. The same flow is available from the first-run wizard.

---

# Qbix Server 2.4.0

Agent discovery is now complete. The server publishes four machine-readable documents at well-known paths — generated per-request from what the server and app actually have, so they stay correct without anyone editing them. `/.well-known/ai-catalog.json` (AI Catalog spec) links to the OpenAPI description and, when an MCP endpoint is present, to the server card. `/.well-known/api-catalog` (RFC 9727 Linkset) links to the OpenAPI description, the llms.txt guide and the health endpoint. `/mcp/server-card` and `/.well-known/mcp/server-card` carry the MCP Server Card (SEP-2127) — transport URL, auth requirements, and supported protocol versions. `/llms.txt` (also at `/llm.txt` and both under `/.well-known/`) follows the llmstxt.org shape: a heading, a one-line abstract, then sections with links and notes, covering discovery, credentials, panel roles, file tiers, version control in branches, and the merge workflow. An `llms.txt` the app ships itself takes precedence.

Agents trying to reach the root of a domain that has an app but no index file now get the welcome page with HTTP 200 instead of a 404. The welcome page points at the discovery documents and, for a branch subdomain, links to the main site.

CDN detection is built in. When a request arrives with CDN-identifying headers (`CF-Ray`, `X-Served-By`, and similar), the server records that the domain is behind a CDN and suppresses auto-TLS provisioning for it — Let's Encrypt cannot certify a name whose DNS points at a CDN. The CDN state is remembered in `local/panel.json` so it survives restarts. A certificate prompt in the panel says the domain is CDN-fronted when it is. The `detectTls()` helper (available in the PHP API as `Q_WebServer_Acme::detectTls($fqdn)`) makes a HEAD request to the domain, looks for CDN headers in the response and for whether the TLS certificate is already served by the CDN; it returns a structured result so callers can distinguish no-cert, own-cert and CDN-cert without parsing headers themselves.

A new nginx integration keeps the challenge path open during certificate provisioning: when nginx is the front-end proxy, the server writes a short `conf.d` snippet that passes `/.well-known/acme-challenge/` through to itself on the internal port, reloads nginx, provisions the certificate, then removes the snippet. This replaces the old behavior of refusing to certify domains served through nginx from the panel.

The `$http_response_header` magic variable is gone. All five places in `Q_WebServer_Acme` that read PHP's locally-scoped response-header variable now call a `lastResponseHeaders()` helper instead. On PHP 8.3+ the helper uses `http_get_last_response_headers()`; on older PHP it falls back to the passed-in variable. PHP 8.4 deprecated reading `$http_response_header` outside the direct calling scope; this eliminates the warning.

Agent comment injection: when an agent writes a comment to a document in a Qbix app through the panel API, the server injects it into the thread as if a real user posted it. The panel route validates the token's scope, attaches the comment under the right stream, and returns the comment's permanent URL. This is a backport from 3.x.

---

# Qbix Server 2.3.2

Agents guess at the llms.txt name, so `/llms.txt`, `/llm.txt` and both under `/.well-known/` return the generated file, which now follows the llmstxt.org shape (links with a note each, leading to the catalogs) and says when the host is a branch, linking to the main site. An `llms.txt` the app ships itself takes precedence. At `/`, a host with an app but no index file, and (in 3.x) a domain nothing claims, now get the welcome page with status 200 instead of a 404 or a bare message. The welcome page says which case it is, links a branch to its main site, lists the next steps, and (in 3.x) puts the same situation into the Claude and ChatGPT prompts.

The server now publishes the discovery files clients check, generated per host from the server's endpoints and the app's handlers: `/.well-known/ai-catalog.json` (AI Catalog), `/.well-known/api-catalog` (RFC 9727), and a new `/llms.txt`. `/.well-known/openapi.json` and `/.well-known/mcp.json` stay. The welcome page and the 404 page point agents at them. There is no MCP endpoint in 2.x, so no server card.

Enabling an app in the control panel now ties it to the domain the panel was opened on. Before, Enable only changed the default root in memory, so the domain kept showing the welcome page and a restart forgot the choice. The app's web folder is now saved as that domain's root in `local/panel.json` and applied at once; Disable removes it again, and for a domain the panel created itself it removes the entry, so the domain returns to the welcome page.

Certificate requests no longer stop the server. Startup provisioning and the 12-hour renewal run each request in its own worker process, at most two at a time with the rest queued, so a slow or refusing Let's Encrypt cannot freeze the event loop or ignore Ctrl-C. Names Let's Encrypt can never certify (`.test`, `.local`, IP addresses, single labels, wildcards on the HTTP-01 path) are rejected at once with the reason, and a failed order reports the real error instead of PHP warnings from `file_get_contents`. Renewal keeps every name a certificate already covers. Certificates issued through the control panel are renewed by the same schedule, because renewal scans the certificate folder.

PHP 8.2 and later no longer report deprecations at startup: `Q_WebServer_Pool` declares `octane` and `maxRequests` instead of creating them dynamically, and `ReflectionProperty::setAccessible()` is called only on PHP before 8.1, where it has an effect (it is deprecated in 8.5).

On macOS the worker count is checked against the process's own open-file limit, which defaults to 256, instead of the much higher `kern.maxfilesperproc`. The server raises the limit toward what the system allows and, if that is not enough, offers a smaller number of workers instead of failing with "Too many open files" after the banner.

Command line: options that take a value now accept a space as well as an equals sign, so `--port 8080` works like `--port=8080` (before, the space form was ignored and the server tried port 80). The startup box now grows to fit its widest line and counts characters rather than bytes, so the right-hand border lines up. When the port is already taken, the error now names the process that holds it, with its PID, user, command line and the folder it was started from, and shows how to stop it or pick another port. This uses `lsof` or `ss` on macOS and Linux, and `netstat` and PowerShell on Windows; a process owned by another user may need `sudo`.

A certificate request that failed with "Server is shutting down" is fixed. The worker process that answers a request inherited the parent's running event loop and then refused to start its own, so every certificate order failed at once and left the half-started loop behind. In the same area, a timer that cancelled itself from inside its own callback (the worker reaper did) corrupted the timer table in the `stream_select` and `poll` drivers and ended in a fatal "Function name must be a string"; both drivers now tolerate it.

A domain with no app now shows `src/Q/welcome.php`, the default page, instead of a one-line placeholder. A domain that has an app or root but no `index.php` or `index.html` in it now gets a "No index file" page that names the folder, rather than being mistaken for the welcome page.

Control panel logs: the log viewer reported "Log file not found" for files that were listed with their sizes, because it looked for them under the wrong folder. It now looks in the app's own folder and in the log folder, and still refuses anything outside them.

A failed certificate request is now kept where the panel can show it. The Domains tab (and, in 3.2, a branch's TLS badge) shows "Failed [ See Error ]" instead of going back to "Provision" as if nothing had happened, and the link opens a dialog with the full error, a Copy button and Try again. The message is stored in the certificate folder, so it is still there when you come back later, and it is replaced by the next request. A domain served through nginx is now certified through certbot and nginx from the panel (it used to refuse with a note); if certbot or nginx is missing, cannot use sudo, or fails, that reason is what the dialog shows. A certificate problem never takes the server down: startup provisioning, renewal and the panel's own requests catch and record any failure, including an exception, and carry on.

Domains and apps: each domain row has a dropdown of the apps in the apps folder in place of "Configure app" and "Enable". The domain's current app is first and marked; apps that serve other domains come next with those domains named, since one app can serve several. Choosing an app saves it as that domain's root at once, and "No app (welcome page)" removes it. An app's "Domains" button lists the domains it serves, each with a dropdown set to this app that can be changed to another, a field to add a domain, and a button to the Domains tab. "Configure" now says what it does: it runs the app's own configure script, which creates its `local/` folder, and has nothing to do with serving a domain. Apps with `public/`, `public_html/` or `htdocs/` instead of `web/` are listed too.

Text areas in the panel grow to show their text, up to half the window height.

---

# Qbix Server 2.3.1

Fixes the macOS release job: `tests/stream-wrappers.sh` required a system `php` even when it was given a binary to test, and the macOS runner has none. It now asks for `php` only when running from sources.

The per-host auto-cache and the component cache are complete again. The control panel and `WebServer.php` already called `Q_WebServer_Cache::configureHost`, `Q_WebServer_Cache_Components::getPage` and the rest, but `Cache.php` and `Cache/Components.php` did not define them.

Two responses were sent with `Content-Type: Array`: the ACME challenge answer and the "setting up your domain" splash page. The headers array had been passed where `sendResponse()` expects the content-type string. A browser given that shows the page source instead of rendering it.

Requesting a certificate in the control panel with no ACME email saved now asks for the address, keeps it, and carries on, instead of telling you to edit `Q.webserver.tls.acmeEmail`. Behind nginx or Apache it says the proxy holds the certificate.

A new setting, `Q.webserver.unknownHosts`, decides what a domain name with no entry in `hosts` or `domains` gets. The default, `"root"`, keeps today's behavior: the default root answers. Set it to `"welcome"` and such a domain gets the welcome page pointing at the control panel instead, so one app's site is never shown under a domain that was not set up for it. localhost and IP addresses always get the default root, and the server's own `/Q/` routes are never hidden.

The event loop no longer sleeps past a repeating timer that a callback has just rescheduled, or past a timer that a callback added. Scheduled tasks marked `disabled` are skipped. Certificate renewal skips the `.pending` directory and loads the renewed certificate for new connections straight away.

---

# Qbix Server 2.3 — Strange New Worlds

The autohost log, the watchdog log and any file you list under `Q/webserver/logs/files` are now rotated, compressed and deleted on a schedule instead of growing for ever, with the same policy as `access.log` and `error.log`. New control panel routes `logs/managed` and `logs/rotate` show and run it. See [docs/logs.md](docs/logs.md).

---

# Qbix Server v2.0.0 — Mesh

v1.x was a PHP web server. v2.0 is a mesh-networked runtime. Phones discover each other over Bluetooth, establish encrypted sessions without any central server, synchronize data peer-to-peer, and run PHP applications on every node.

The web server is still there — every v1.x feature works unchanged. v2.0 adds a new capability surface on top.

## Mesh Protocol

Every Qbix Server instance has a cryptographic identity: an ECDSA P-256 keypair generated on first run. The peer ID is `sha256(public_key)` — 64 hex characters, same security model as Ethereum. No registration, no CA, no blockchain.

When two servers discover each other (over BLE, Wi-Fi, or TCP), they perform a 4-step handshake: certificate exchange, mutual authentication via ECDSA signatures, ECDH ephemeral key agreement, and AES-256-GCM session encryption. All subsequent traffic is encrypted end-to-end.

```php
// Any Qbix app can now talk to nearby servers
Q::handleUsingRemote('qbix-peer://' . $peerId . '/api/endpoint', $data);

// React to peers coming and going
Q_WebServer_Transport::onPeerOnline(function ($peer) {
    // $peer has: peer_id, name, transport, address
    // Sync data, exchange messages, coordinate work
});
```

### Routing

When peers are out of direct range, intermediate nodes relay traffic. The router uses distance-vector routing (the same algorithm that ran the early internet) with HELLO/BYE/HEARTBEAT messages, TTL limits, deduplication, and route dampening. A message from A to C routes through B transparently — encrypted end-to-end so B can't read it.

### Data Sync

When a peer connects, the sync protocol runs automatically:

1. Exchange Bloom filters (1KB each) to identify what's different
2. Transfer only the missing records
3. Resolve conflicts (last-writer-wins by default, pluggable per table)

For large datasets (10,000+ records), the protocol switches to prolly tree comparison: a deterministic content-addressed tree where identical subtrees are skipped entirely. With 10,000 records and 100 differences, the diff takes 1.2ms and transfers ~11KB of hashes instead of the full dataset.

## Mobile Platforms

Qbix Server runs on iOS and Android. PHP runtimes now exist for both platforms (NativePHP Mobile, php-ios, Phphone). The native TransportManager handles peer discovery and transport negotiation.

### Transport Priority

When a peer is reachable over multiple channels, the best one is used automatically:

| Priority | Transport | Bandwidth | Range |
|---|---|---|---|
| 1 | TCP (LAN/Wi-Fi) | 100+ Mbps | Same network |
| 2 | MultipeerConnectivity | 2–25 Mbps | ~200ft (iOS only) |
| 3 | BLE GATT | ~2 Mbps | ~100ft per hop |

If Wi-Fi drops, traffic falls back to BLE seamlessly. The PHP server never knows — it sees HTTP on localhost regardless of transport.

### BLE Chunking

HTTP payloads are chunked for BLE's MTU constraints (23–517 bytes per write). The chunking protocol is implemented identically in PHP, Swift, and Kotlin — flag byte + 4-byte length header, tested against MTU 23 (BLE 4.0), 247 (typical), and 517 (BLE 5.0 max). Maximum message size: 64KB over GATT.

### Background Persistence

- **iOS**: silent AVAudioEngine with `MixWithOthers` keeps the process alive. App Store precedent: PocketServer, Mob framework.
- **Android**: Foreground Service with persistent notification. `START_STICKY` for auto-restart.

## New in the Control Panel

Tab 14 ("Nearby") shows:

- This server's mesh identity (peer_id)
- Active transports (TCP, BLE, MultipeerConnectivity)
- Connected peers with transport type, hop count, encryption status
- Routing table (destination, next hop, hops)
- Encrypted sessions list
- Connect button for manually adding a TCP peer by address

## Test Summary

| Suite | Tests |
|---|---|
| Mesh identity + handshake | 37 |
| Transport registry + events | 52 |
| Encrypted P2P HTTP | 39 |
| Routing + multi-hop | 65 |
| Bloom filter sync | 59 |
| BLE transport simulation | 63 |
| Prolly tree sync | 41 |
| Integration (all wired) | 37 |
| Server (HTTP, panel, workers) | 71 |
| **Total** | **464** |

## Source Files (Mesh Layer)

| File | Lines | Purpose |
|---|---|---|
| Mesh.php | 718 | Identity, handshake, ECDH, AES-256-GCM |
| Transport.php | 692 | Peer registry, events, API, router wiring |
| MeshRouter.php | 537 | Distance-vector routing, FORWARD relay |
| MeshSync.php | 450 | Bloom filters, conflict resolution, sync flow |
| MeshBLE.php | 332 | Chunking protocol, rate limiter, simulator |
| ProllyTree.php | 448 | Content-addressed tree, O(d·log n) diff |
| TransportManager.swift | 844 | iOS: LAN + MC + BLE, auto-fallback |
| TransportManager.kt | 658 | Android: LAN + BLE, same protocol |

## Upgrading from v1.x

No breaking changes. All v1.x configuration, APIs, and behavior are preserved. The mesh layer is additive — it activates when peers are discovered and does nothing when running as a standalone server.

The mesh identity keypair is generated automatically on first run and stored in the data directory. Deleting it generates a new identity (same as losing an Ethereum wallet).

## What Was in v1.5

Everything from v1.5 is included: ECDSA M-of-N signing, Sigstore Rekor transparency log, SQLite auto-provisioning, PHP 8.6 Io\Poll epoll driver, Metrics/Analytics with clickstream, autohost for 15 frameworks, 4-platform CI, `--pack` single-binary mode, Windows COW fork.

## Fixes in this build

- **Framework code in namespaces.** The source rewriter emitted `Q_WebServer_Compat::_header(...)` without a leading backslash, so inside any `namespace` block PHP looked for `Vendor\Namespace\Q_WebServer_Compat` and the request failed with "class not found". Every Symfony, Laravel and Drupal response goes through a namespaced `Response::sendHeaders()`, so all three returned 500. Shims are now emitted fully qualified. Regression test: `tests/test_compat_namespace.php`.
- **`/Q/sync/*` and `/Q/api/transport/*` returned 500 for every request.** The raw query string was passed to `array_merge()`, which throws on a string. These are the endpoints the native TransportManager and remote peers call, so no peer could connect over HTTP.
- **Peer requests hung.** A server receiving an encrypted request from a peer made an HTTP call back to its own port from inside its event loop, which could never be answered, and used an undeclared `$listenPort` that always resolved to 8080. Requests are now dispatched in-process through the router.
- **A proxied peer response could crash the server.** API results whose `status` field was a string (`"ok"` from a peer's `/Q/health`) were used as the HTTP status code, and the metrics recorder then failed on arithmetic with a string. API status codes are now validated and metrics casts to int.
- **Bloom filters saturated.** Sync filters were a fixed 1KB, which gave a 93% false-positive rate at 5,000 keys, meaning most missing records were never sent. Filters are now sized to the table (about 1.8 bytes per key, ~0.1% false positives).
- `tests/test_mesh_e2e.sh` (two real servers: identity, handshake, encrypted request) now passes 14/14, and runs in CI with the other mesh suites.

New docs: [compatibility.md](docs/compatibility.md) (rewritten), [images.md](docs/images.md), [sync.md](docs/sync.md), [mobile.md](docs/mobile.md), [app-mode.md](docs/app-mode.md). The phar now bundles `docs/` so `/Q/docs` works from it.

Domains set up in the control panel now survive a restart. The server read `local/panel.json` relative to the folder it was started from, while the panel saves to the app folder or data directory, so after a restart the domain fell back to the welcome page until it was removed and added again. The server now loads the panel's own file as well, and moves its `domains` into `Q.webserver.domains` the same way on startup, on the 3-second watcher and on reload (2.3 never merged panel domains at startup at all).

The SPA fallback (`Q.webserver.fallback`) called a method that does not exist and failed the request; it now serves the file.

The server no longer asks for certificates at startup for a domain marked as proxied, or for a domain the panel added while the server only speaks HTTP, because TLS is handled in front of it. "Provision" in the panel still works. When the panel request came through a CDN (Cloudflare, CloudFront, Fastly, Akamai, Sucuri, Imperva, Bunny, Azure Front Door, Vercel, Netlify, or any proxy that sends forwarding headers) the server says so and asks for confirmation first, explaining that the CDN ends HTTPS itself and that a Let's Encrypt check would land on the CDN.

Domains: "Remove" is shown only for domains the panel itself manages, with a tooltip and confirmation that say it removes the panel's entry and nothing else (no certificate, DNS or files). The "Select another domain" dropdown for an app starts on a disabled placeholder, with the button disabled until a domain is chosen, and the row is left out when no other domain remains. An app's detail page now opens on a Domains tab in place of Actions and the separate Domains column; Configure and the editor buttons moved to the row above the tabs.

Every panel button gets a tooltip that says what it does, and all panel text can be translated. The language is picked from the browser (or `?lang=es`, remembered) and a selector in the sidebar lists the catalogs found in `src/Q/WebServer/lang/<code>.json` and `local/lang/<code>.json` (the second overrides the first). A catalog maps English text to its translation, with `{name}` placeholders allowed. "Export strings for translation" in the selector downloads every string the page has shown so far as a starting catalog. A Spanish starter catalog is included; the rest of the strings stay in English until a catalog covers them.

Binary Attestation no longer shows "FAILED" for a build that has no signatures; the status appears only once there is at least one signature, and without any the panel explains that the build is unsigned and what signing does. "Cron" is now called "Scheduled"

A root folder with no index file returned an internal error (HTTP 500) when it was served for a configured domain, because the code that tells "no app" from "app without an index file" read a host-config property that 2.3 never declared. It is declared and set per request now, and `tests/root-listing.sh` passes again.

The startup certificate skip now covers every domain in the panel's own config (Add, Enable and the app dropdown all write there), not only ones tagged as added by the panel, whenever the server is not serving HTTPS itself. A request that arrives with a CDN's own headers (Cloudflare's `cf-ray` and the like) is also remembered on the domain as `cdn`, in memory and in the panel config; startup then never requests a certificate for it, and the Domains tab shows "Behind Cloudflare" in place of "no cert" (3.2).

Workers: Uptime showed "NaNm" because the panel passed the dashboard's formatted string ("2h 3m") to a function that expects seconds. It now passes seconds.
