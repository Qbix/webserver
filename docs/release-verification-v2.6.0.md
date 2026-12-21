# Local release verification — Qbix Server 2.6.0

Base: upstream Qbix/webserver main, commit `19a154c`, following tag v2.5.0.
Testing used PHP 8.4.27 on Linux and headless Chromium via Playwright, with
temporary local application fixtures and isolated listeners. No remote changes
were pushed.

| Verification | Result |
|---|---|
| PHP syntax checks across src, tests, CLI and builder | 140 passed |
| Security unit checks, including legacy credential migration and cache isolation | 15 passed |
| HTTP framing parser and mesh dispatch checks | 70 passed |
| HTTP framing over real sockets: source (persistent worker, fork-per-request, in-process) | 22 passed in each mode |
| HTTP framing over real sockets: packaged PHAR (persistent worker) | 22 passed |
| Live security/proxy/auth/file/WebSocket checks: source | 51 passed |
| Live security/proxy/auth/file/WebSocket checks: PHAR | 51 passed |
| Actual browser checks: source and PHAR | 6 passed each |
| Existing upstream comprehensive HTTP suite, including SERVER_PORT | 45 passed, 0 failed |
| Existing upstream PHP test programs | 20 successful exits |
| PHAR file contents | 414 entries, byte hashes match source |
| Version smoke tests | both CLI entrypoints report v2.6.0 |

Existing PHP programs exercised panel UX, config restart, domain/app management,
app serving, timers, compatibility namespaces, discovery, Prolly trees, certificate
errors, CLI, logs, mesh, mesh routing/sync/integration/P2P/BLE, ACME async loop,
ACME email and transport. The CLI test was rerun using a complete temporary PHP
configuration because its nested PHP process initially lacked the PHAR extension.
All 20 eventually exited successfully; their tests predate the final worker metadata
fix, which was independently verified by the final live HTTP suite and both
security suites.

Tests can be rerun with:
```sh
php tests/security-backport.php
php tests/http-framing.php
python3 tests/http-framing-http.py
python3 tests/http-framing-http.py --mode fork
python3 tests/http-framing-http.py --mode no-pool
python3 tests/security-backport-http.py --browser
python3 tests/security-backport-http.py --server bin/qbixserver.phar --browser
python3 tests/http-framing-http.py --server bin/qbixserver.phar
bash tests/testHttp.sh
```

Scope limitation: local Linux/PHP verification, including simulated trusted HTTPS
proxy headers. Actual external TLS termination, real production applications and
load, multi-host deployments, native standalone C binary and other OS releases
were not verified. The PHAR was rebuilt; the existing unrelated C binary was not.
The release intentionally excludes Git history and generated mesh identities. If
applying this archive over an existing clone, remove tracked
`bin/qbixserver.data/keys/mesh.key` and `mesh.crt` from the Git index and rotate
the old identity if used. See the upgrade guide; this is not an assurance
that every possible vulnerability has been eliminated.
