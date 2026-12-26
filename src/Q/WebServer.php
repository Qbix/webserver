<?php
/**
 * @module Q
 */

/**
 * Pure-PHP web server for Qbix apps.
 *
 * Serves static files with readfile(), ETag/304, companion .headers.
 * Routes .php scripts to pre-forked workers (Q_WebServer_Pool).
 * Upgrades WebSocket connections via Q_WebSocket.
 * Responsive directory listings with media previews.
 * Runs entirely on Q_Evented.
 *
 * @class Q_WebServer
 */
class Q_WebServer
{

	/**
	 * Write a string to a stream socket in full, looping over partial writes.
	 *
	 * PHP's fwrite() on a stream socket is NOT guaranteed to write the entire
	 * buffer in one call. Once the kernel send buffer fills up, fwrite() returns
	 * the number of bytes actually written and the remainder is silently lost.
	 * This was reproduced with a ~47MB file: only the first ~3MB reached the
	 * client. Every response-writing call site must loop until all bytes are
	 * written instead of trusting a single fwrite().
	 *
	 * The server uses non-blocking sockets for the event loop, so we
	 * temporarily switch to blocking mode for the write, then restore.
	 * This is safe because response writes happen synchronously in the
	 * fork child or worker — no other I/O is multiplexed during a write.
	 *
	 * Credit: @jukkakangas (GitHub Issue #26)
	 *
	 * @method writeAll
	 * @static
	 * @param {resource} $stream
	 * @param {string} $data
	 * @return {boolean} true if all bytes were written, false on error
	 */
	static function writeAll($stream, $data)
	{
		$length = strlen($data);
		if ($length === 0) return true;

		// Switch to blocking mode for the write — ensures fwrite()
		// waits for buffer space instead of returning 0 immediately.
		// This is safe in fork/worker mode (single request per process).
		stream_set_blocking($stream, true);

		$written = 0;
		$ok = true;
		while ($written < $length) {
			$chunk = @fwrite($stream, substr($data, $written));
			if ($chunk === false || $chunk === 0) {
				$ok = false;
				break;
			}
			$written += $chunk;
		}

		// Restore non-blocking mode for the event loop
		stream_set_blocking($stream, false);
		return $ok;
	}

	/**
	 * Search paths for app/user files.
	 *
	 * Q::$paths is declared by the webserver's STANDALONE shim (src/Q.php), not
	 * by the Platform's Q.php. In --app mode the Platform's Q is authoritative,
	 * so dereferencing Q::$paths there raised
	 * "Access to undeclared static property Q::$paths" and turned every request
	 * into a 500. Use this instead of touching the property directly.
	 */
	static function paths()
	{
		// NOTE: read via reflection rather than Q::$paths directly. The property is
		// declared by this repo's standalone shim, NOT by the Platform's Q.php, and
		// naming it directly is exactly the coupling this class exists to avoid.
		if (property_exists('Q', 'paths')) {
			$declared = (new ReflectionClass('Q'))->getStaticPropertyValue('paths', null);
			if (is_array($declared)) {
				return $declared;
			}
		}
		$paths = array();
		if (defined('APP_DIR') && APP_DIR) { $paths[] = APP_DIR; }
		if (defined('Q_DIR') && Q_DIR)     { $paths[] = Q_DIR; }
		return $paths;
	}

	/** @property $pool Q_WebServer_Pool|null */
	static $pool = null;
	/** @property $rootDir Document root with trailing DS */
	public static $rootDir;
	public static $serverDir;
	/** @property $host Bound host */
	public static $host;
	/** @property $port Bound port */
	public static $port;
	/** @property $udsPath Unix domain socket path, if listening on UDS */
	public static $udsPath = null;
	/** @var resource UDS listener socket */
	private static $udsSocket = null;
	/** @var mixed UDS accept watcher ID */
	private static $udsWatcher = null;
	/** @property $onRequest Logging callback(method, uri, status, ms) */
	static $onRequest = null;
	/** @property $currentHostConfig Virtual host config for the current request */
	static $currentHostConfig = null;

	// ── Lifecycle ────────────────────────────────────────

	/**
	 * @method start
	 * @static
	 * @param {string} $dir Document root
	 * @param {string} [$host='0.0.0.0']
	 * @param {int} [$port=80]
	 * @param {int} [$workers=0] 0=in-process, N=prefork pool
	 */
	/**
	 * Refuse to run without per-request process isolation.
	 * Qbix (and ordinary PHP) assume one request per process. Fork gives that
	 * on Unix, php-cgi on Windows. With neither, a process would serve many
	 * requests and inherit the previous one's state -- which fails silently on
	 * the SECOND request, the worst possible shape to debug.
	 * @method requireIsolation
	 * @static
	 */
	static function requireIsolation()
	{
		// Load Fork abstraction
		$forkFile = dirname(__DIR__) . '/Q/WebServer/Fork.php';
		if (!class_exists('Q_WebServer_Fork', false) && is_file($forkFile)) {
			require_once $forkFile;
		}
		if (class_exists('Q_WebServer_Fork', false) && Q_WebServer_Fork::available()) {
			return true;
		}
		$bin = Q_Config::get('Q', 'webserver', 'cgi', 'binary', null);
		if (!$bin) {
			foreach (array('php-cgi','php-cgi8.3','php-cgi8.2','php-cgi8.1') as $b) {
					$whichCmd = PHP_OS_FAMILY === 'Windows' ? 'where' : 'command -v';
					$nullDev = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
					$w = @shell_exec("$whichCmd $b 2>$nullDev");
					if (trim((string) $w) !== '') { $bin = trim(explode("\n", $w)[0]); break; }
			}
		}
		if ($bin) {
			return true;
		}
		fwrite(STDERR, "\n  ERROR: no per-request process isolation available.\n"
			. "  Neither the pcntl extension (fork) nor a php-cgi binary was found.\n"
			. "  Install one, or set Q.webserver.cgi.binary in your config.\n\n");
		exit(1);
	}

	static function start($dir, $host = '0.0.0.0', $port = 80, $workers = 0)
	{
		self::requireIsolation();
		if (self::$running) {
			throw new Exception("Q_WebServer already running");
		}

		// Ignore SIGPIPE — prevents crash when writing to a closed socket
		// (e.g. client disconnects, or worker dies mid-response)
		if (function_exists('pcntl_signal')) {
			pcntl_signal(SIGPIPE, SIG_IGN);
		}

		// realpath() doesn't work on phar:// paths
		if (strpos($dir, 'phar://') === 0) {
			$root = $dir;
		} else {
			$root = realpath($dir);
		}
		if (!$root || !is_dir($root)) {
			throw new Exception("Invalid document root: $dir");
		}
		self::$rootDir = rtrim(str_replace(array('/','\\'), DS, $root), DS) . DS;
		if (class_exists('Q_WebSocket_Tenant', true)) {
			Q_WebSocket_Tenant::$defaultRoot = self::$rootDir;
		}
		self::$serverDir = defined('QBIX_SERVER_DIR') ? QBIX_SERVER_DIR : dirname(__DIR__, 2);
		self::$host = $host;
		self::$port = $port;

		// Initialize dashboard stats (uptime tracking)
		Q_WebServer_Dashboard::init();
		Q_WebServer_Log::init();
		Q_WebServer_LogRotate::boot();
		try { Q_WebSocket_Wake::boot(); } catch (Throwable $e) { error_log('[wake] could not start: ' . $e->getMessage()); }

		// Initialize text/i18n system for server-generated pages
		Q_Text::init(array(dirname(__DIR__)));

		// ── M-of-N code verification ──
		// Verify that all PHP files under the app directory are covered by
		// enough auditor signatures in the sidecar file. In strict mode
		// (default), refuse to start if verification fails.
		if (class_exists('Q_WebServer_CodeVerifier', false)
			|| is_file(__DIR__ . '/WebServer/CodeVerifier.php')
		) {
			if (!class_exists('Q_WebServer_CodeVerifier', false)) {
				require_once __DIR__ . '/WebServer/CodeVerifier.php';
			}
			$cvOk = Q_WebServer_CodeVerifier::init();
			if (!$cvOk) {
				fwrite(STDERR, "  Code verification failed — exiting.\n");
				exit(1);
			}
		}

		if ($ext = Q_Config::get('Q', 'webserver', 'extensions', null)) {
			self::$allowedExtensions = $ext;
		}

		// Read PHP ini limits — respect the same limits php-fpm would use
		self::$maxPostSize = self::parseIniBytes(
			Q_Config::get('Q', 'webserver', 'postMaxSize', ini_get('post_max_size') ?: '8M')
		);
		self::$maxUploadSize = self::parseIniBytes(
			Q_Config::get('Q', 'webserver', 'uploadMaxFilesize', ini_get('upload_max_filesize') ?: '2M')
		);
		self::$maxFileUploads = (int) Q_Config::get(
			'Q', 'webserver', 'maxFileUploads', ini_get('max_file_uploads') ?: 20
		);
		self::$fileUploads = (bool) Q_Config::get(
			'Q', 'webserver', 'fileUploads', ini_get('file_uploads') !== '0'
		);

		// ── Sandbox capability detection ─────────────────────
		require_once __DIR__ . '/WebServer/Sandbox.php';
		Q_WebServer_Sandbox::detectCapabilities();

		// ── SafePHP: capability sandbox for PHP source ──────────
		// Seals the server's own code as trusted (parent process, before any
		// worker forks). Which hosts are sandboxed is set per host under
		// sandbox.safephp; nothing changes for a host without it.
		// "caja" was the early name of this key and is still read.
		$safephpKey = Q_Config::get('Q', 'webserver', 'safephp', 'enabled', false) ? 'safephp' : 'caja';
		if (Q_Config::get('Q', 'webserver', $safephpKey, 'enabled', false)) {
			$safephpSeal = array(dirname(__DIR__));
			if (defined('Q_DIR')) $safephpSeal[] = Q_DIR;
			foreach ((array) Q_Config::get('Q', 'webserver', $safephpKey, 'seal', array()) as $d) {
				$safephpSeal[] = $d;
			}
			$safephpPhar = class_exists('Phar', false) ? \Phar::running(false) : '';
			$safephpCache = Q_Config::get('Q', 'webserver', $safephpKey, 'cacheDir', qbix_data_path('local/safephp-cache'));
			$safephpSealed = Q_WebServer_SafePHP::boot(array(
				'seal' => $safephpSeal,
				'phar' => $safephpPhar ?: null,
				'cacheDir' => $safephpCache,
			));
			error_log("SafePHP: $safephpSealed trusted files sealed");
		}

		// ── Branch system initialisation ─────────────────────
		// Also when branches already exist, since the control panel makes them without the setting
		$branchesOn = Q_Config::get('Q', 'webserver', 'branches', 'enabled', false);
		if (!$branchesOn) {
			require_once __DIR__ . '/WebServer/Branch.php';
			$branchesOn = is_file(Q_WebServer_Branch::dataPath(Q_Config::get('Q', 'webserver', 'branches', 'stateFile', 'data/branches.json')))
				|| is_dir(Q_WebServer_Branch::dataPath(Q_Config::get('Q', 'webserver', 'branches', 'dir', 'data/branches')));
		}
		if ($branchesOn) {
			require_once __DIR__ . '/WebServer/Branch.php';
			Q_WebServer_Branch::init();
		}

		// File response cache config
		self::$fileCacheMaxSize = Q_Config::get('Q', 'webserver', 'fileCache', 'maxSize', 67108864);
		self::$fileCacheMaxFile = Q_Config::get('Q', 'webserver', 'fileCache', 'maxFile', 1048576);
		self::$fileCacheCheckInterval = Q_Config::get('Q', 'webserver', 'fileCache', 'checkInterval', 1);

		// ── HTTP listener ────────────────────────────────
		$errno = $errstr = 0;
		$socketPath = Q_Config::get('Q', 'webserver', 'socket', null);

		// TCP listener — always bind unless port is explicitly 0
		// @: the failure is reported below, with who holds the port (the raw PHP warning only repeats it)
		self::$socket = @stream_socket_server(
			"tcp://{$host}:{$port}", $errno, $errstr,
			STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
		);
		if (!self::$socket) {
			throw new Exception("Could not bind to {$host}:{$port} — $errstr", (int) $errno);
		}
		stream_set_blocking(self::$socket, false);
		self::$acceptWatcher = Q_Evented::onReadable(
			self::$socket, array(__CLASS__, 'onAccept')
		);

		// UDS listener — in addition to TCP, for the proxy hop
		if ($socketPath) {
			// Validate sun_path length (108 on Linux, 104 on macOS)
			$maxPath = PHP_OS_FAMILY === 'Darwin' ? 104 : 108;
			if (strlen($socketPath) >= $maxPath) {
				throw new Exception("Socket path too long (" . strlen($socketPath)
					. " >= $maxPath): $socketPath");
			}
			@unlink($socketPath); // clear stale socket from a prior run
			$socketDir = dirname($socketPath);
			if (!is_dir($socketDir)) {
				@mkdir($socketDir, 0755, true);
			}
			self::$udsSocket = stream_socket_server(
				"unix://{$socketPath}", $errno, $errstr,
				STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
			);
			if (!self::$udsSocket) {
				throw new Exception("Could not bind UDS {$socketPath} — $errstr");
			}
			stream_set_blocking(self::$udsSocket, false);
			self::$udsWatcher = Q_Evented::onReadable(
				self::$udsSocket, array(__CLASS__, 'onAccept')
			);
			// Set explicit permissions (default: 0660 — owner + group only)
			$mode = Q_Config::get('Q', 'webserver', 'socketMode', '0660');
			@chmod($socketPath, intval($mode, 8));
			self::$udsPath = $socketPath;
			echo "[HTTP] Listening on unix:{$socketPath}\n";
		}

		// ── HTTPS listener ─────────────────────────────────
		// Starts automatically if:
		//   1. Q.web.https is configured (explicit), OR
		//   2. Cert files exist at the default location (auto-detect)
		$httpsConfig = Q_Config::get('Q', 'web', 'https', array());
		$httpsPort = (int) Q::ifset($httpsConfig, 'port', 443);
		$explicitHttps = !empty($httpsConfig);

		// Auto-detect: check for certs even without config
		if (!$explicitHttps) {
			$certsDir = Q_WebServer_Certs::certsDir();
			$defaultCert = $certsDir . DS . 'fullchain.pem';
			$defaultKey = $certsDir . DS . 'privkey.pem';
			if (is_file($defaultCert) && is_file($defaultKey)) {
				$explicitHttps = true; // certs found, enable HTTPS
			}
		}

		if ($explicitHttps) {
			self::$httpsPort = $httpsPort;

			$domain = Q::ifset($httpsConfig, 'domain', '');
			$certsReady = Q_WebServer_Certs::init($domain);

			if ($certsReady) {
				self::startTls($host, $httpsPort);
			} else {
				fwrite(STDERR, "[HTTPS] No valid certs found, HTTPS disabled. "
					. "HTTP still running on port $port.\n");
			}
		}

		// ── Auto-TLS: provision certificates for configured domains ──
		$domains = Q_Config::get('Q', 'webserver', 'domains', array());
		$acmeEmail = Q_Config::get('Q', 'webserver', 'tls', 'acmeEmail', '');
		$certDir = Q_Config::get('Q', 'webserver', 'tls', 'certDir', 'local/certs');
		$acmeStaging = (bool) Q_Config::get('Q', 'webserver', 'tls', 'acmeStaging', false);
		// Domains added through the panel, whichever way (Add, Enable, the app dropdown)
		$panelDomainNames = array();
		try {
			$pcf = Q_WebServer_Panel::panelConfigPath();
			if (is_file($pcf)) {
				$pj = json_decode((string) file_get_contents($pcf), true);
				if (is_array($pj) && !empty($pj['domains']) && is_array($pj['domains'])) $panelDomainNames = $pj['domains'];
			}
		} catch (Throwable $e) {
		}
		if (!empty($domains) && $acmeEmail) {
			foreach ($domains as $domainName => $domainConf) {
				$tlsMode = $domainConf['tls'] ?? null;
				if ($tlsMode !== 'auto') continue;
				// Behind nginx/Apache/a CDN, or a domain the panel added while this server
				// only speaks HTTP: TLS is handled in front, so nothing is requested at
				// startup. "Provision" in the panel still lets the user ask for one.
				if (!empty($domainConf['proxied']) || !empty($domainConf['cdn'])) continue;
				if (!$explicitHttps && isset($panelDomainNames[$domainName])) continue;

				$certPath = rtrim($certDir, '/') . '/' . $domainName . '/fullchain.pem';
				if (!Q_WebServer_Acme::needsRenewal($certPath)) continue;

				$action = is_file($certPath) ? 'Renewing' : 'Provisioning';
				fwrite(STDERR, "  [ACME] {$action} certificate for {$domainName}...\n");

				$alts = $domainConf['aliases'] ?? [];
				$allDomains = array_merge([$domainName], $alts);
				// In a forked worker, so a slow or failing Let's Encrypt never holds up the
				// server starting; the result arrives in the callback below.
				$startHost = $host;
				$startHttpsPort = $httpsPort;
				Q_WebServer_Acme::provisionAsync($allDomains, $certDir, $acmeEmail, $acmeStaging,
					function ($result) use ($domainName, $alts, $startHost, $startHttpsPort) {
					if (!empty($result['success'])) {
						fwrite(STDERR, "  [ACME] ✓ Certificate ready for {$domainName}\n");
						// Register for SNI-based cert selection
						if (is_file($result['cert']) && is_file($result['key'])) {
							self::registerDomainCert($domainName, $result['cert'], $result['key']);
							foreach ($alts as $alt) {
								self::registerDomainCert($alt, $result['cert'], $result['key']);
							}
						}
						// If HTTPS wasn't started yet, start it now
						if (!self::$tlsSocket && is_file($result['cert']) && is_file($result['key'])) {
							Q_WebServer_Certs::init($domainName);
							self::$httpsPort = $startHttpsPort ?: 443;
							self::startTls($startHost, self::$httpsPort);
						}
					} else {
						fwrite(STDERR, "  [ACME] ✗ Failed for {$domainName}: " . ($result['error'] ?? 'unknown') . "\n");
					}
				}, 'acme', array('queue' => true));
			}
		}

		// ── Auto-TLS for branch subdomains ──────────────────
		// Provision certs for any branch subdomains that don't have one yet.
		// This runs in the parent process where $pendingChallenges is accessible.
		if ($acmeEmail && class_exists('Q_WebServer_Branch', false)
			|| class_exists('Q_WebServer_Branch')
		) {
			self::provisionBranchCerts($certDir, $acmeEmail, $acmeStaging, $host, $httpsPort);
		}

		// ── Pending branch cert timer (30s) ─────────────────
		// Workers write marker files when a branch is created or renamed.
		// The parent picks them up here and provisions certs.
		// Always on: the control panel can save the ACME email after startup, and a
		// worker's config is not the parent's, so each tick looks the email up again.
		{
			$_certDir = $certDir;
			$_acmeStaging = $acmeStaging;
			$_host = $host;
			$_httpsPort = $httpsPort;
			$_startEmail = $acmeEmail;
			Q_Evented::repeat(30, function ()
				use ($_certDir, $_acmeStaging, $_host, $_httpsPort, $_startEmail)
			{
				$email = $_startEmail;
				if (!$email && class_exists('Q_WebServer_Panel')) {
					$email = Q_WebServer_Panel::acmeEmail();
				}
				if (!$email) return;
				// A certificate problem is reported in the panel; it never takes the server down
				try {
					self::checkPendingBranchCerts(
						$_certDir, $email, $_acmeStaging, $_host, $_httpsPort
					);
				} catch (Throwable $e) {
					fwrite(STDERR, "  [ACME] branch certificates: " . $e->getMessage() . "\n");
				}
			});
		}

		// ── Preload classes (before forking) ─────────────
		$preload = Q_Config::get('Q', 'webserver', 'preload', array());
		if (!empty($preload)) {
			// Load the autoloader first (e.g. Composer's)
			$autoload = is_string($preload)
				? $preload
				: (isset($preload['autoload']) ? $preload['autoload'] : null);
			if ($autoload) {
				$autoloadPath = $autoload;
				// Resolve relative to the document root's parent (project root)
				if ($autoloadPath[0] !== '/' && $autoloadPath[0] !== '\\') {
					$projectRoot = dirname(rtrim(self::$rootDir, DS));
					$autoloadPath = $projectRoot . DS . $autoloadPath;
				}
				if (file_exists($autoloadPath)) {
					require_once $autoloadPath;
					$count = count(get_declared_classes());
					echo "  Autoloader: " . basename($autoload) . "\n";
				} else {
					echo "  Warning: autoload file not found: $autoloadPath\n";
				}
			}
			// Then load each named class (triggers the autoloader)
			$classes = isset($preload['classes']) ? $preload['classes'] : array();
			if (!empty($classes)) {
				$loaded = 0;
				foreach ($classes as $class) {
					if (!class_exists($class, true) && !interface_exists($class, true)
						&& !trait_exists($class, true)
					) {
						echo "  Warning: could not preload $class\n";
					} else {
						$loaded++;
					}
				}
				echo "  Preloaded: $loaded classes\n";
			}
		}

		// ── SafeScript integration (before forking) ──────────────
		// Load eagerly so the class is available in all forked workers via COW.
		$__safeScriptFile = __DIR__ . '/WebServer/SafeScript.php';
		if (is_file($__safeScriptFile) && !class_exists('Q_WebServer_SafeScript', false)) {
			require_once $__safeScriptFile;
		}
		unset($__safeScriptFile);

		// ── Config file loading + watcher ────────────────
		// Load panel.json (and other config files) BEFORE forking workers so that
		// forked workers inherit domain mappings via COW.  Without this, workers
		// forked by Q_WebServer_Pool::__construct() have an empty Q_Config and
		// serve the welcome page for every configured virtual host until the
		// server is restarted (the config was previously loaded after the pool).
		$configFiles = self::configFileList();
		$configMtimes = [];
		foreach ($configFiles as $cf) {
			$configMtimes[$cf] = filemtime($cf);
			// Initial load — merge config files at startup
			$data = @json_decode(file_get_contents($cf), true);
			if ($data && is_array($data)) {
				self::normalizePanelConfig($data);
				Q_Config::merge($data);
			}
		}
		// Config watcher — always registered, even when no config files exist
		// at startup. Config files (local/panel.json, local/app.json) may be
		// created later by the TUI or panel; this poll picks them up.
		Q_Evented::repeat(3, function () use (&$configMtimes) {
			// panelConfigPath() may not have existed at startup (e.g. first visit
			// to /Q/panel creates it). Dynamically add it to the watch list so
			// domain mappings written by renderPanel() are picked up without a
			// server restart.
			if (class_exists('Q_WebServer_Panel', false)
				&& method_exists('Q_WebServer_Panel', 'panelConfigPath')
			) {
				try {
					$pcp = Q_WebServer_Panel::panelConfigPath();
					if ($pcp && !isset($configMtimes[$pcp]) && is_file($pcp)) {
						$configMtimes[$pcp] = 0; // trigger load on this tick
					}
				} catch (Exception $e) {}
			}
			// Also check for newly created standard config files
			foreach (array('local/app.json', 'local/panel.json', 'config/app.json') as $candidate) {
				if (!isset($configMtimes[$candidate]) && is_file($candidate)) {
					$configMtimes[$candidate] = 0; // trigger load on this tick
				}
			}
			foreach ($configMtimes as $cf => $mtime) {
				clearstatcache(true, $cf);
				$newMtime = @filemtime($cf);
				if ($newMtime && $newMtime !== $mtime) {
					$configMtimes[$cf] = $newMtime;
					// Re-read the config
					$data = @json_decode(file_get_contents($cf), true);
					if ($data && is_array($data)) {
						self::normalizePanelConfig($data);
						Q_Config::merge($data);
						fwrite(STDERR, date('H:i:s') . " config reloaded: $cf\n");
					}
				}
			}
		});

		// ── Worker pool ──────────────────────────────────
		// Workers are auto-detected in qbixserver.php before start() is called.
		// If $workers > 0, create the pool.
		if ($workers > 0 && Q_WebServer_Fork::available()) {
			self::$pool = new Q_WebServer_Pool($workers);
			// Framework boot master (preset adapters). Off with
			// Q.webserver.boot.skip = true.
			if (!Q_Config::get('Q', 'webserver', 'boot', 'skip', false)) {
				$bootFile = __DIR__ . '/WebServer/Boot.php';
				if (is_file($bootFile)) {
					require_once $bootFile;
					$booted = Q_WebServer_Boot::start(self::$rootDir, $workers);
					// If a preset is set but the Boot adapter didn't detect the
					// framework, source transforms will break on re-inclusion in
					// persistent workers. Fall back to fork-per-request.
					if (!$booted && Q_Config::get('Q', 'compat', 'preset', null)) {
						self::$pool->setForkPerRequest(true);
					}
				}
			}
		}

		// ── Co-resident SMTP listener ─────────────────────────
		// Start an SMTP inbound listener inside this web process when
		// Q.smtpserver.port is configured. The SMTP event loop registers
		// its sockets into Q_Evented so SMTP and HTTP share one stream_select.
		$__smtpPort = Q_Config::get('Q', 'smtpserver', 'port', null);
		if ($__smtpPort !== null && (int) $__smtpPort !== 0) {
			$__smtpFile = __DIR__ . '/WebServer/Smtp.php';
			if (is_file($__smtpFile)) {
				require_once $__smtpFile;
				Q_WebServer_Smtp::start();
			}
		}
		unset($__smtpPort, $__smtpFile);

		// ── Co-resident XMPP listener ─────────────────────────
		// Start an XMPP component server inside this web process when
		// Q.xmppserver.port is configured.
		$__xmppPort = Q_Config::get('Q', 'xmppserver', 'port', null);
		if ($__xmppPort !== null && (int) $__xmppPort !== 0) {
			$__xmppFile = __DIR__ . '/WebServer/Xmpp.php';
			if (is_file($__xmppFile)) {
				require_once $__xmppFile;
				Q_WebServer_Xmpp::start();
			}
		}
		unset($__xmppPort, $__xmppFile);

		self::$running = true;

		// Register getallheaders() / apache_request_headers() for PHP scripts
		$gahFile = __DIR__ . '/WebServer/GetAllHeaders.php';
		if (!class_exists('Q_WebServer_GetAllHeaders', false) && is_file($gahFile)) {
			require_once $gahFile;
		}
		if (class_exists('Q_WebServer_GetAllHeaders', false)) {
			Q_WebServer_GetAllHeaders::register();
		}
	}

	/**
	 * Start or restart the TLS listener.
	 * Uses tcp:// + stream_socket_enable_crypto() for non-blocking
	 * TLS handshake. The handshake happens per-connection in the
	 * event loop, not during accept.
	 *
	 * @method startTls
	 * @static
	 */
	static function startTls($host, $port)
	{
		if (self::$tlsWatcher) {
			Q_Evented::cancel(self::$tlsWatcher);
			self::$tlsWatcher = null;
		}
		if (self::$tlsSocket) {
			@fclose(self::$tlsSocket);
			self::$tlsSocket = null;
		}

		if (!Q_WebServer_Certs::validateCerts()) return;

		// Listen on plain tcp:// — TLS handshake happens after accept
		$errno = $errstr = 0;
		self::$tlsSocket = stream_socket_server(
			"tcp://{$host}:{$port}", $errno, $errstr,
			STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
		);
		if (!self::$tlsSocket) {
			echo "[HTTPS] Could not bind to {$host}:{$port} — $errstr\n";
			return;
		}
		stream_set_blocking(self::$tlsSocket, false);

		self::$tlsWatcher = Q_Evented::onReadable(
			self::$tlsSocket,
			function ($sock) { Q_WebServer::onAcceptTls($sock); }
		);
		echo "[HTTPS] Listening on https://{$host}:{$port}\n";
	}

	/**
	 * Accept a connection on the TLS port and begin
	 * non-blocking crypto handshake.
	 *
	 * @method onAcceptTls
	 * @static
	 */
	static function onAcceptTls($serverSocket)
	{
		$client = @stream_socket_accept($serverSocket, 0);
		if (!$client) return;

		stream_set_blocking($client, false);

		// Apply the full hardened TLS context — ciphers, dhparam, session
		// tickets, honor_cipher_order — not just cert+key.
		$certPath = Q_WebServer_Certs::$certPath;
		$keyPath = Q_WebServer_Certs::$keyPath;

		// Per-domain cert selection for autohost (SNI).
		// The Host header isn't available yet (it's inside the TLS tunnel),
		// but if we have domain-specific certs from ACME provisioning,
		// PHP's OpenSSL will select via SNI_server_certs if provided.
		$sniCerts = self::$sniCertMap ?? array();
		if (!empty($sniCerts)) {
			stream_context_set_option($client, 'ssl', 'SNI_server_certs', $sniCerts);
		}

		stream_context_set_option($client, 'ssl', 'local_cert', $certPath);
		stream_context_set_option($client, 'ssl', 'local_pk', $keyPath);
		stream_context_set_option($client, 'ssl', 'allow_self_signed', true);
		stream_context_set_option($client, 'ssl', 'verify_peer', false);
		stream_context_set_option($client, 'ssl', 'disable_compression', true);
		stream_context_set_option($client, 'ssl', 'honor_cipher_order', true);

		// Apply cipher suite and dhparam from the hardened context
		stream_context_set_option($client, 'ssl', 'ciphers', implode(':', array(
			'ECDHE-ECDSA-AES128-GCM-SHA256', 'ECDHE-RSA-AES128-GCM-SHA256',
			'ECDHE-ECDSA-AES256-GCM-SHA384', 'ECDHE-RSA-AES256-GCM-SHA384',
			'ECDHE-ECDSA-CHACHA20-POLY1305', 'ECDHE-RSA-CHACHA20-POLY1305',
			'DHE-RSA-AES128-GCM-SHA256', 'DHE-RSA-AES256-GCM-SHA384',
			'!aNULL', '!eNULL', '!EXPORT', '!DES', '!RC4', '!3DES', '!MD5', '!PSK'
		)));
		if (defined('OPENSSL_KEYTYPE_EC')) {
			stream_context_set_option($client, 'ssl', 'ecdh_curve', 'prime256v1');
		}

		// DH params
		$dhparamPaths = array(
			dirname($certPath) . '/dhparam.pem',
			'local/certs/dhparam.pem',
			'/etc/ssl/certs/dhparam.pem'
		);
		foreach ($dhparamPaths as $dhpath) {
			if (is_file($dhpath)) {
				stream_context_set_option($client, 'ssl', 'dh_param', $dhpath);
				break;
			}
		}

		$key = (int) $client;
		self::$clients[$key] = $client;
		self::$buffers[$key] = '';
		self::$tlsPending[$key] = true;

		// Start the handshake — may need multiple attempts
		self::continueTlsHandshake($key);
	}

	/**
	 * Continue a non-blocking TLS handshake.
	 * stream_socket_enable_crypto() returns:
	 *   true  → handshake complete
	 *   false → handshake failed
	 *   0     → handshake in progress, try again
	 *
	 * @method continueTlsHandshake
	 * @static
	 */
	static function continueTlsHandshake($key)
	{
		if (!isset(self::$clients[$key])) return;
		$client = self::$clients[$key];

		$cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
		if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_SERVER')) {
			$cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
		}

		$result = @stream_socket_enable_crypto($client, true, $cryptoMethod);

		if ($result === true) {
			// Handshake complete — treat like a normal client
			unset(self::$tlsPending[$key]);
			self::$clientWatchers[$key] = Q_Evented::onReadable(
				$client,
				function ($c) { Q_WebServer::onClientData($c); }
			);
		} elseif ($result === 0) {
			// In progress — watch for readability to retry
			self::$clientWatchers[$key] = Q_Evented::onReadable(
				$client,
				function ($c) {
					$k = (int) $c;
					// Cancel this watcher and retry handshake
					if (isset(Q_WebServer::$clientWatchers[$k])) {
						Q_Evented::cancel(Q_WebServer::$clientWatchers[$k]);
						unset(Q_WebServer::$clientWatchers[$k]);
					}
					Q_WebServer::continueTlsHandshake($k);
				}
			);
		} else {
			// Failed
			self::closeClient($key);
		}
	}

	/**
	 * Reload TLS after cert renewal. Called by Q_WebServer_Certs.
	 * New connections will use the new certs. Existing connections
	 * keep their old certs until they close (normal behavior).
	 *
	 * @method reloadTls
	 * @static
	 */
	static function reloadTls()
	{
		if (self::$httpsPort) {
			// No need to restart the listener — we set SSL context
			// per-connection in onAcceptTls, so new connections
			// will pick up the new cert files automatically.
			echo "[HTTPS] Certificates reloaded for new connections.\n";
		}
	}

	/**
	 * Graceful shutdown: stop accepting new connections,
	 * wait for in-flight requests to complete (up to timeout),
	 * then close everything.
	 * @method stop
	 * @static
	 * @param {float} $drainTimeout Max seconds to wait for in-flight requests
	 */
	static function stop($drainTimeout = 5.0)
	{
		if (!self::$running) return;
		self::$running = false;

		// 1. Stop accepting new connections
		if (self::$acceptWatcher) {
			Q_Evented::cancel(self::$acceptWatcher);
			self::$acceptWatcher = null;
		}
		if (self::$tlsWatcher) {
			Q_Evented::cancel(self::$tlsWatcher);
			self::$tlsWatcher = null;
		}
		if (self::$socket) { if (is_resource(self::$socket)) @fclose(self::$socket); self::$socket = null; }
		if (self::$tlsSocket) { if (is_resource(self::$tlsSocket)) @fclose(self::$tlsSocket); self::$tlsSocket = null; }

		// Close UDS listener and clean up socket file
		if (self::$udsWatcher) {
			Q_Evented::cancel(self::$udsWatcher);
			self::$udsWatcher = null;
		}
		if (self::$udsSocket) { if (is_resource(self::$udsSocket)) @fclose(self::$udsSocket); self::$udsSocket = null; }
		if (self::$udsPath && file_exists(self::$udsPath)) {
			@unlink(self::$udsPath);
			self::$udsPath = null;
		}

		// 2. Wait for in-flight connections to drain (up to timeout)
		$deadline = microtime(true) + $drainTimeout;
		while (!empty(self::$clients) && microtime(true) < $deadline) {
			Q_Evented::tick(0.1); // process pending I/O briefly
		}

		// 3. Force-close remaining connections
		foreach (self::$timeoutWatchers as $id) Q_Evented::cancel($id);
		self::$timeoutWatchers = array();
		foreach (self::$clientWatchers as $id) Q_Evented::cancel($id);
		self::$clientWatchers = array();
		foreach (self::$clients as $c) { if (is_resource($c)) @fclose($c); }
		self::$clients = array();
		self::$buffers = array();
		self::$clientInfo = array();
		self::$keepAliveCount = array();

		// 4. Disconnect WebSockets
		Q_WebSocket::disconnectAll();

		// 5. Gracefully shut down worker pool (SIGTERM → wait → SIGKILL)
		if (self::$pool) { self::$pool->shutdown(); self::$pool = null; }
	}

	static function run()
	{
		if (!self::$running) return;
		if (function_exists('pcntl_signal')) {
			Q_Evented::onSignal(SIGINT, function () {
				echo "\n  Graceful shutdown (SIGINT)...\n";
				self::stop();
				Q_Evented::stop();
			});
			Q_Evented::onSignal(SIGTERM, function () {
				echo "\n  Graceful shutdown (SIGTERM)...\n";
				self::stop();
				Q_Evented::stop();
			});
			// SIGUSR1: lightweight config reload (no restart).
			// Sent by child processes after saving panel config changes.
			Q_Evented::onSignal(SIGUSR1, function () {
				$configFiles = self::configFileList();
				// Also check for newly created files
				foreach (array('local/app.json', 'local/panel.json', 'config/app.json') as $candidate) {
					if (is_file($candidate) && !in_array($candidate, $configFiles)) {
						$configFiles[] = $candidate;
					}
				}
				if (class_exists('Q_WebServer_Panel', false)
					&& method_exists('Q_WebServer_Panel', 'panelConfigPath')
				) {
					try {
						$pcp = Q_WebServer_Panel::panelConfigPath();
						if ($pcp && is_file($pcp) && !in_array($pcp, $configFiles)) {
							$configFiles[] = $pcp;
						}
					} catch (\Exception $e) {}
				}
				foreach ($configFiles as $cf) {
					$data = @json_decode(file_get_contents($cf), true);
					if ($data && is_array($data)) {
						self::normalizePanelConfig($data);
						Q_Config::merge($data);
					}
				}
			});
			Q_Evented::onSignal(SIGHUP, function () {
				echo "\n  Reloading (SIGHUP)...\n";
				// Re-verify code signatures before restarting
				if (class_exists('Q_WebServer_CodeVerifier', false)) {
					$ok = Q_WebServer_CodeVerifier::reload();
					if ($ok) {
						echo "  Code verification passed after SIGHUP.\n";
					} else {
						echo "  Code verification failed after SIGHUP — keeping old code.\n";
						return; // Don't restart with unverified code
					}
				}
				self::stop();
				Q_Evented::stop();
				// Re-exec with same arguments
				$args = $_SERVER['argv'] ?? array();
				if (function_exists('pcntl_exec')) {
					pcntl_exec(PHP_BINARY, $args);
				}
			});
			// SIGUSR2: sidecar reload without full restart.
			// Sent by the system service after a deploy writes new files
			// and appends a sidecar entry. Re-reads the sidecar, re-computes
			// the folder hash, re-verifies signatures, and updates the
			// PHP file allowlist in-place. Never drops a running service.
			Q_Evented::onSignal(SIGUSR2, function () {
				if (class_exists('Q_WebServer_CodeVerifier', false)) {
					echo "  Re-verifying code signatures (SIGUSR2)...\n";
					$ok = Q_WebServer_CodeVerifier::reload();
					echo $ok
						? "  Code re-verification passed.\n"
						: "  Code re-verification failed — keeping previous state.\n";
				}
			});
			// Reap zombie children from fork-per-request PHP execution
			Q_Evented::onSignal(SIGCHLD, function () {
				while (($pid = Q_WebServer_Fork::waitpid(-1, $st, 1)) > 0) {
					// This reaps every child, the framework boot master included
					if (class_exists('Q_WebServer_Boot', false)
						&& $pid === Q_WebServer_Boot::$masterPid
					) {
						Q_WebServer_Boot::masterExited($st);
						continue;
					}
					$info = Q_WebServer::$workerPids[$pid] ?? null;
					unset(Q_WebServer::$workerPids[$pid]);
					if (!$info) continue;

					$startTime = is_array($info) ? $info['time'] : $info;
					$ms = round((microtime(true) - $startTime) * 1000, 1);
					$method = is_array($info) ? ($info['method'] ?? 'GET') : 'GET';
					$uri = is_array($info) ? ($info['uri'] ?? '/') : '/';

					// Check if child exited abnormally
					if (!pcntl_wifexited($st) || pcntl_wexitstatus($st) !== 0) {
						// Worker crashed or was killed — record as 502
						Q_WebServer_Dashboard::recordRequest($method, $uri, 502, $ms, 0, true);
							if (class_exists('Q_WebServer_Metrics', false)) {
								$ip = is_array($info) ? ($info['clientIp'] ?? '') : '';
								$ua = is_array($info) ? ($info['userAgent'] ?? '') : '';
								$ck = is_array($info) ? ($info['cookies'] ?? []) : [];
								Q_WebServer_Metrics::recordRequest(502, $ms, $method, $uri, $ip, $ua, 0, $ck);
							}
					} else {
						// Normal exit — child already sent the response and recorded nothing
						// The child handles recording on its own via exit(0)
					}
				}
			});
		}
		// Engine.IO ping timer — keeps Socket.IO connections alive
		Q_Evented::repeat(25, function () {
			Q_WebSocket::pingSocketIO();
		});

		// Memory watchdog — prevent runaway memory growth from locking up
		// the machine (issue #52). Checks every 10 seconds, triggers GC and
		// evicts caches when usage exceeds the soft limit.
		// Default limit is half of available RAM (set in qbixserver.php),
		// tunable via Q.webserver.memoryLimit (in MB).
		$memLimitMB = Q_Config::get('Q', 'webserver', 'memoryLimit', 256);
		$memLimit = $memLimitMB * 1048576; // MB → bytes
		Q_Evented::repeat(10, function () use ($memLimit, $memLimitMB) {
			$usage = memory_get_usage(true);
			if ($usage > $memLimit) {
				// Evict file cache first
				$fileCount = count(Q_WebServer::$fileCache);
				Q_WebServer::$fileCache = array();
				Q_WebServer::$fileCacheSize = 0;
				clearstatcache(true);
				if (function_exists('gc_collect_cycles')) gc_collect_cycles();
				$afterMB = round(memory_get_usage(true) / 1048576, 1);
				echo date('[Y-m-d H:i:s]') . " Memory watchdog: usage exceeded {$memLimitMB}MB limit"
					. " — evicted {$fileCount} cached files, now at {$afterMB}MB"
					. " (tune with Q.webserver.memoryLimit)\n";
			}
		});

		// Request timeout — kill workers that exceed the configured limit
		$timeout = Q_Config::get('Q', 'webserver', 'requestTimeout', 30);
		if ($timeout > 0) {
			Q_Evented::repeat(1, function () use ($timeout) {
				$now = microtime(true);
				foreach (Q_WebServer::$workerPids as $pid => $info) {
					$startTime = is_array($info) ? $info['time'] : $info;
					if ($now - $startTime > $timeout) {
						$ms = round(($now - $startTime) * 1000, 1);
						$method = is_array($info) ? ($info['method'] ?? 'GET') : 'GET';
						$uri = is_array($info) ? ($info['uri'] ?? '/') : '/';
						@posix_kill($pid, SIGKILL);
						unset(Q_WebServer::$workerPids[$pid]);
						Q_WebServer_Dashboard::recordRequest($method, $uri, 504, $ms, 0, true);
						if (class_exists('Q_WebServer_Metrics', false)) {
							$ip = is_array($info) ? ($info['clientIp'] ?? '') : '';
							$ua = is_array($info) ? ($info['userAgent'] ?? '') : '';
							$ck = is_array($info) ? ($info['cookies'] ?? []) : [];
							Q_WebServer_Metrics::recordRequest(504, $ms, $method, $uri, $ip, $ua, 0, $ck);
						}
					}
				}
			});
		}

		// Scheduler — run tasks on intervals or at specific times
		$schedule = Q_Config::get('Q', 'scheduler', array());
		// Built-in: cert renewal check every 12 hours
		if (!isset($schedule['_certRenewal'])) {
			$schedule['_certRenewal'] = array(
				'handler' => '_certRenewal',
				'every' => 43200, // 12 hours
			);
			Q_Config::set('Q', 'scheduler', '_certRenewal', $schedule['_certRenewal']);
		}
		if (!empty($schedule)) {
			Q_Scheduler::init($schedule);
			Q_Evented::repeat(1, function () {
				Q_Scheduler::tick();
			});
		}

		// Restart the relay child if it exits (qbixserver.php defines the function when a relay is configured)
		if (function_exists('qbix_relay_supervise') && !empty($GLOBALS['__qbix_relay'])) {
			Q_Evented::repeat(5, function () {
				qbix_relay_supervise();
			});
		}

		// Hot reload — watch for file changes in classes/, handlers/, config/
		if (Q_Config::get('Q', 'webserver', 'hotReload', false)) {
			Q_HotReload::init();
			Q_Evented::repeat(2, function () {
				Q_HotReload::check();
				if (class_exists('Q_WebServer_Compat', false)) {
					Q_WebServer_Compat::invalidateStale();
				}
			});
		}

		// ── Config validation ────────────────────────────────
		self::validateConfig();

		// Metrics — buffered logging and time-series stats
		$metricsFile = __DIR__ . '/WebServer/Metrics.php';
		if (is_file($metricsFile)) {
			require_once $metricsFile;
			Q_WebServer_Metrics::init();
			$flushInterval = Q_Config::get('Q', 'webserver', 'metrics', 'flushInterval', 10);
			Q_Evented::repeat($flushInterval, function () {
				Q_WebServer_Metrics::tick();
			});
			// Daily purge of old metrics
			Q_Evented::repeat(86400, function () {
				Q_WebServer_Metrics::purgeOld();
			});
		}

		// Client-side metrics — script injection and event collection
		$clientMetricsFile = __DIR__ . '/WebServer/ClientMetrics.php';
		if (is_file($clientMetricsFile)) {
			require_once $clientMetricsFile;
			if (Q_WebServer_ClientMetrics::enabled()) {
				Q_WebServer_ClientMetrics::init();
				// Daily purge of old TSV files
				Q_Evented::repeat(86400, function () {
					Q_WebServer_ClientMetrics::purgeOld();
				});
			}
		}

		Q_Evented::run();
	}

	// ── Connection handling ──────────────────────────────

	static function onAccept($socket)
	{
		// Max connections check (cached)
		static $maxConn = null;
		if ($maxConn === null) $maxConn = Q_Config::get('Q', 'webserver', 'maxConnections', 1024);
		if (count(self::$clients) >= $maxConn) {
			$reject = @stream_socket_accept($socket, 0);
			if ($reject) {
				@fwrite($reject, "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
				@fclose($reject);
			}
			return;
		}

		$client = @stream_socket_accept($socket, 0);
		if (!$client) return;
		stream_set_blocking($client, false);

		// Detect if this connection came from the UDS listener
		$isUds = (self::$udsSocket && $socket === self::$udsSocket);

		// Disable Nagle's algorithm — eliminates 40ms delayed ACK on keep-alive
		// Skip on UDS: TCP socket options are meaningless on Unix domain sockets
		if (!$isUds && function_exists('socket_import_stream')) {
			$rawSocket = socket_import_stream($client);
			if ($rawSocket) {
				@socket_set_option($rawSocket, SOL_TCP, TCP_NODELAY, 1);
			}
		}
		$key = (int) $client;
		self::$clients[$key] = $client;
		self::$buffers[$key] = '';
		self::$keepAliveCount[$key] = 0;

		// Store remote IP for logging + proxy resolution
		$peer = stream_socket_get_name($client, true);
		if ($isUds || !$peer) {
			// UDS: no peer IP — will be resolved from X-Forwarded-For/X-Real-IP
			// in parseRequest(), defaulting to 127.0.0.1
			$ip = '127.0.0.1';
		} else {
			$ip = $peer ? explode(':', $peer)[0] : '0.0.0.0';
		}
		self::$clientInfo[$key] = array(
			'ip' => $ip,
			'connectTime' => microtime(true)
		);

		// Rate limit check
		if (!self::checkRateLimit($ip)) {
			self::writeAll($client, "HTTP/1.1 429 Too Many Requests\r\n"
				. "Retry-After: 60\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
			@fclose($client);
			unset(self::$clients[$key], self::$buffers[$key], self::$keepAliveCount[$key],
				self::$clientInfo[$key]);
			return;
		}

		self::$clientWatchers[$key] = Q_Evented::onReadable(
			$client, function ($c) { Q_WebServer::onClientData($c); }
		);

		// Read timeout — close if no complete request within N seconds
		static $readTimeout = null;
		if ($readTimeout === null) $readTimeout = (float) Q_Config::get('Q', 'webserver', 'timeout', 'read', 30);
		self::$timeoutWatchers[$key] = Q_Evented::delay($readTimeout, function () use ($key) {
			Q_WebServer::closeClient($key);
		});
	}


	/**
	 * Whether a buffer holds a COMPLETE request (headers plus, for methods
	 * that carry one, the whole body). Used to decide if another socket read
	 * is needed. Checking only for "\r\n\r\n" treats a partially-received
	 * POST as finished, which truncates bodies larger than one read.
	 *
	 * @method requestComplete
	 * @static
	 * @param {string} $buf
	 * @return {boolean}
	 */
	static function requestComplete($buf)
	{
		$headerEnd = strpos($buf, "\r\n\r\n");
		if ($headerEnd === false) return false;
		if ($buf[0] !== 'P') return true;   // only POST/PUT/PATCH carry a body
		if (preg_match('/transfer-encoding:\s*chunked/i', $buf)) {
			$bodyPart = substr($buf, $headerEnd + 4);
			return strpos($bodyPart, "\r\n0\r\n") !== false
				|| strpos($bodyPart, "\n0\n") !== false;
		}
		$cl = 0;
		if (preg_match('/content-length:\s*(\d+)/i', $buf, $m)) $cl = (int) $m[1];
		if ($cl <= 0) return true;
		return (strlen($buf) - $headerEnd - 4) >= $cl;
	}

	static function onClientData($client)
	{
		$key = (int) $client;
		if (!isset(self::$clients[$key])) return;

		// If this connection is waiting for a worker response, just buffer
		// any incoming data (HTTP pipelining) — don't try to parse yet.
		if ((self::$clientState[$key] ?? 'reading') === 'waiting') {
			$chunk = @fread($client, 65536);
			if ($chunk === false || $chunk === '') {
				// Client disconnected while we were processing their request.
				// Mark as dead — the Pool will detect this when it tries to write.
				self::$clientState[$key] = 'dead';
				return;
			}
			self::$buffers[$key] .= $chunk;
			return;
		}

		self::$clientState[$key] = 'reading';

		// Check if we already have a complete request from pipelining.
		//
		// Headers alone are NOT enough: a large POST arrives over several TCP
		// segments, so after the first read the buffer holds "\r\n\r\n" plus a
		// partial body. Treating that as pipelined skipped the next fread(),
		// and the loop then returned waiting for bytes it had stopped reading
		// -- so any body larger than one 64KB read was silently truncated.
		// Only skip the read when the FULL body is already buffered.
		$buf = self::$buffers[$key] ?? '';
		$havePipelined = ($buf !== '' && self::requestComplete($buf));

		if (!$havePipelined) {
			$chunk = @fread($client, 65536);
			if ($chunk === false || $chunk === '') {
				self::closeClient($key);
				return;
			}
			self::$buffers[$key] .= $chunk;
			$buf = self::$buffers[$key];
		}

		// Wait for complete headers
		$headerEnd = strpos($buf, "\r\n\r\n");
		if ($headerEnd === false) {
			if (strlen($buf) > 65536) self::closeClient($key);
			return;
		}

		// Wait for complete body on POST/PUT/PATCH
		$firstChar = $buf[0];
		if ($firstChar === 'P') { // POST, PUT, PATCH all start with P
			$cl = 0;
			$isChunked = (bool) preg_match('/transfer-encoding:\s*chunked/i', $buf);
			if (preg_match('/content-length:\s*(\d+)/i', $buf, $m)) {
				$cl = (int) $m[1];
			}
			// Respect PHP's post_max_size (default 8M)
			if ($cl > self::$maxPostSize) {
				self::sendResponse($client, 413, 'Payload Too Large');
				self::closeClient($key);
				return;
			}
			if ($isChunked) {
				// Chunked: wait for terminating 0\r\n\r\n
				$bodyPart = substr($buf, $headerEnd + 4);
				if (strpos($bodyPart, "\r\n0\r\n") === false && strpos($bodyPart, "\n0\n") === false) return;
			} elseif ($cl > 0) {
				if (strlen($buf) - $headerEnd - 4 < $cl) return;
			}
		}

		// Cancel read timeout (request received)
		if (isset(self::$timeoutWatchers[$key])) {
			Q_Evented::cancel(self::$timeoutWatchers[$key]);
			unset(self::$timeoutWatchers[$key]);
		}

		// Calculate consumed bytes for pipelining support
		$headerEnd = strpos($buf, "\r\n\r\n");
		$bodyLen = 0;
		$firstChar = $buf[0];
		if ($firstChar === 'P') { // POST/PUT/PATCH
			if (preg_match('/content-length:\s*(\d+)/i', $buf, $clm)) {
				$bodyLen = (int) $clm[1];
			}
		}
		$consumed = $headerEnd + 4 + $bodyLen;

		$start = microtime(true);
		$parsed = self::parseRequest($buf);

		// Parse cookies into $parsed for auth checks in parent process
		$parsed['cookies'] = self::parseCookieHeader(
			$parsed['headers']['cookie'] ?? ''
		);

		// Reject malformed request lines
		if (!empty($parsed['_malformed'])) {
			self::sendResponse($client, 400, 'Bad Request');
			self::closeClient($key);
			return;
		}

		// Issue #1: reject wrong-case methods (e.g. "get" instead of "GET")
		if (!empty($parsed['_badMethod'])) {
			self::sendResponse($client, 501, 'Not Implemented');
			self::closeClient($key);
			return;
		}

		// Issue #2: reject invalid header names
		if (!empty($parsed['_badHeaders'])) {
			self::sendResponse($client, 400, 'Bad Request: Invalid header name');
			self::closeClient($key);
			return;
		}

		// Issue #2: reject duplicate Host headers (common attack vector)
		if (!empty($parsed['_duplicateHost'])) {
			self::sendResponse($client, 400, 'Bad Request: Multiple Host headers');
			self::closeClient($key);
			return;
		}

		// Reject oversized headers (>64KB total)
		$headerEnd = strpos($buf, "\r\n\r\n");
		if ($headerEnd > 65536) {
			self::sendResponse($client, 431, 'Request Header Fields Too Large',
				'text/plain; charset=utf-8', array('Connection' => 'close'));
			self::closeClient($key);
			return;
		}

		// Resolve proxy headers for real client IP
		$directIp = self::$clientInfo[$key]['ip'] ?? '0.0.0.0';
		$parsed['clientIp'] = Q_WebServer_Proxy::clientIp($directIp, $parsed['headers']);
		$parsed['_remoteAddr'] = $parsed['clientIp'];
		$peer = stream_socket_get_name($client, true);
		$parsed['_remotePort'] = $peer ? (int) substr(strrchr($peer, ':'), 1) : 0;

		// Determine keep-alive before handling request
		static $maxKeepAlive = null;
		if ($maxKeepAlive === null) $maxKeepAlive = (int) Q_Config::get('Q', 'webserver', 'keepAlive', 'max', 100);
		$connHeader = strtolower($parsed['headers']['connection'] ?? 'keep-alive');
		self::$keepAliveCount[$key] = (self::$keepAliveCount[$key] ?? 0) + 1;
		$parsed['_keepAlive'] = ($connHeader !== 'close')
			&& self::$keepAliveCount[$key] < $maxKeepAlive;
		// Propagate into headers array so processResponse can access it
		$parsed['headers']['_keepAlive'] = $parsed['_keepAlive'];

		try {
			$savedRoot = self::$rootDir;
			$memBefore = memory_get_usage();
			$__t0 = hrtime(true);
			$keepOpen = self::handleRequest($client, $parsed);
			$__dt = (hrtime(true) - $__t0) / 1e6;
			if ($__dt > 5 && !Q_Config::get('Q', 'webserver', 'quiet', false)) fwrite(STDERR, sprintf("  SLOW handleRequest: %.1fms %s %s\n", $__dt, $parsed['method'], $parsed['uri']));
		} catch (\Throwable $e) {
			// A forked child on its way to its role, not an error
			if ($e instanceof Q_WebServer_Role) throw $e;
			// Never let a request crash the event loop
			$msg = htmlspecialchars($e->getMessage());
			self::sendResponse($client, 500, "Internal Server Error: $msg");
			self::closeClient($key);
			$ms = round((microtime(true) - $start) * 1000, 1);
			Q_WebServer_Dashboard::recordRequest(
				$parsed['method'] ?? 'GET', $parsed['uri'] ?? '/', 500, $ms
			);
			if (self::$onRequest) {
				(self::$onRequest)($parsed['method'] ?? 'GET', $parsed['uri'] ?? '/', 500, $ms);
			}
			// Log the error and access entry
			if (class_exists('Q_WebServer_Log', false)) {
				Q_WebServer_Log::error(
					($parsed['method'] ?? 'GET') . ' ' . ($parsed['uri'] ?? '/') . ' => 500',
					$e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()
				);
				Q_WebServer_Log::access(
					$parsed['clientIp'] ?? '0.0.0.0',
					$parsed['method'] ?? 'GET', $parsed['uri'] ?? '/',
					500, strlen($msg),
					$parsed['headers']['referer'] ?? '',
					$parsed['headers']['user-agent'] ?? '',
					$ms
				);
			}
			return;
		} finally {
			// Restore rootDir after vhost override
			if (self::$rootDir !== $savedRoot) {
				self::$rootDir = $savedRoot;
			}
		}
		$ms = round((microtime(true) - $start) * 1000, 1);

		if ($keepOpen) {
			// WebSocket upgraded — Q_WebSocket owns this socket now
			if (isset(self::$clientWatchers[$key])) {
				Q_Evented::cancel(self::$clientWatchers[$key]);
			}
			unset(self::$clientWatchers[$key], self::$clients[$key],
				self::$buffers[$key], self::$clientInfo[$key],
				self::$keepAliveCount[$key]);
			return;
		}

		// Stats + logging
		// Skip if request was delegated to a forked child (-1)
		// The child's exit status is recorded in the SIGCHLD handler
		if (self::$lastStatus !== -1) {
			$memUsed = max(0, memory_get_usage() - $memBefore);
			Q_WebServer_Dashboard::recordRequest(
				$parsed['method'], $parsed['uri'], self::$lastStatus, $ms, self::$lastBytes,
				false, '', $memUsed, $parsed['cookies'] ?? array()
			);
			// Metrics: buffered logging, clickstream, time-series
			if (class_exists('Q_WebServer_Metrics', false)) {
				// Resolve app name from host config
				$_metricsHost = $parsed['headers']['host'] ?? null;
				$_metricsApp = null;
				if ($_metricsHost) {
					$_metricsApp = Q_Config::get('Q', 'app', $_metricsHost, null);
					if (!$_metricsApp) {
						// Try hostConfig name or root dir basename as fallback
						$_hc = self::$currentHostConfig;
						if ($_hc) {
							$_metricsApp = $_hc['name'] ?? null;
							if (!$_metricsApp && !empty($_hc['root'])) {
								$_metricsApp = basename(rtrim($_hc['root'], '/\\'));
							}
						}
					}
				}
				// Resolve branch name
				$_metricsBranch = null;
				if (!empty($parsed['_branch'])) {
					$_metricsBranch = $parsed['_branch'];
				} elseif (!empty($parsed['_branchRecord']['name'])) {
					$_metricsBranch = $parsed['_branchRecord']['name'];
				}
				Q_WebServer_Metrics::recordRequest(
					self::$lastStatus, $ms,
					$parsed['method'], $parsed['uri'],
					$parsed['clientIp'] ?? ($parsed['_remoteAddr'] ?? ''),
					$parsed['headers']['user-agent'] ?? '',
					self::$lastBytes,
					$parsed['cookies'] ?? [],
					$_metricsHost,
					$parsed['headers'] ?? [],
					$_metricsApp,
					$_metricsBranch
				);
			}
			self::$lastBytes = 0;
			if (self::$onRequest) {
				(self::$onRequest)($parsed['method'], $parsed['uri'], self::$lastStatus, $ms);
			}

			// Log to file
			$bodyLen = strlen(self::$lastBody ?? '');
			Q_WebServer_Log::access(
				$parsed['clientIp'], $parsed['method'], $parsed['uri'],
				self::$lastStatus, $bodyLen,
				$parsed['headers']['referer'] ?? '',
				$parsed['headers']['user-agent'] ?? '',
				$ms
			);
		}
		self::$lastStatus = 200; // reset for next request

		// ── Keep-alive decision ──────────────────────────
		static $keepAliveTimeout = null;
		if ($keepAliveTimeout === null) $keepAliveTimeout = (float) Q_Config::get('Q', 'webserver', 'keepAlive', 'timeout', 15);
		$shouldKeepAlive = !empty($parsed['_keepAlive']) && self::$lastStatus < 500;

		if ($shouldKeepAlive) {
			// Keep leftover data for pipelined requests
			$leftover = strlen($buf) > $consumed ? substr($buf, $consumed) : '';
			self::$buffers[$key] = $leftover;

			// Set idle timeout — close if no new request arrives
			self::$timeoutWatchers[$key] = Q_Evented::delay(
				$keepAliveTimeout,
				function () use ($key) {
					Q_WebServer::closeClient($key);
				}
			);

			// If there's already a complete request in the buffer, process it now
			if ($leftover !== '' && strpos($leftover, "\r\n\r\n") !== false) {
				Q_Evented::defer(function () use ($client) {
					Q_WebServer::onClientData($client);
				});
			}
		} else {
			self::closeClient($key);
		}
	}

	// ── Request routing ──────────────────────────────────

	/**
	 * Route a parsed request and return a response array.
	 *
	 * This is the clean interface that external HTTP drivers
	 * (like amphp/http-server) call. Handles all routing:
	 * blocked paths, static files, PHP dispatch, directory
	 * listings, X-Accel-Redirect, compression.
	 *
	 * The built-in server uses handleRequest() which writes
	 * directly to sockets. amphp calls route() and converts
	 * the response to its own format.
	 *
	 * @method route
	 * @static
	 * @param {array} $parsed [method, uri, path, query, headers, body, clientIp]
	 * @return {array} [status, headers, body]
	 */
	static function route($parsed)
	{
		$method = $parsed['method'];
		$path = $parsed['path'];

		// Reverse cache check (before any dispatch)
		$cached = Q_WebServer_Cache::get($parsed);
		if ($cached) {
			// Never serve a stale HTML cache entry for a URL whose extension is a
			// known static-file type (image, CSS, JS, etc.) and whose file now exists
			// on disk. This handles the same stale-null-cache race as handleRequest().
			$_cachedCT = $cached['headers']['Content-Type'] ?? '';
			if (strpos($_cachedCT, 'text/html') !== false) {
				$_ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
				if ($_ext && in_array($_ext, self::$allowedExtensions)) {
					$_fsPath = self::resolveStatic($path);
					if ($_fsPath && is_file($_fsPath)) {
						Q_WebServer_Cache::purgeByKey(Q_WebServer_Cache::cacheKey($parsed));
						$cached = null;
					}
					unset($_fsPath);
				}
				unset($_ext);
			}
			unset($_cachedCT);
		}
		if ($cached) return $cached;

		if ($path === '/Q/event' && $method === 'POST') {
			return self::handleRemoteEvent($parsed);
		}

		// Upstream-room webhooks and the relay's live push. Public: each request authenticates
		// itself (adapter verify(), HMAC signature). The post-response trim is not run here
		// because an external driver owns the response; the relay loop trims instead.
		require_once __DIR__ . '/WebServer/RelayRoute.php';
		if (Q_WebServer_RelayRoute::owns($path)) {
			if (!empty($parsed['_branchRecord'])) {
				return array('status' => 404, 'body' => '{"error":"not found"}',
					'headers' => array('Content-Type' => 'application/json'));
			}
			$direct = $parsed['_directIp'] ?? ($parsed['clientIp'] ?? '');
			return Q_WebServer_RelayRoute::handle($parsed, array(
				'directIp' => $direct,
				'clientIp' => $parsed['clientIp'] ?? $direct,
				'isTls' => !empty($parsed['https']),
			));
		}

		// Discovery documents: AI catalog, RFC 9727 API catalog, MCP server card
		if (strpos($path, '/.well-known/') === 0 || $path === '/mcp/server-card' || $path === '/llms.txt' || $path === '/llm.txt') {
			require_once __DIR__ . '/WebServer/Discovery.php';
			$disc = Q_WebServer_Discovery::route($path, $parsed);
			if ($disc) return $disc;
		}

		// Server discovery — .well-known/qbix
		if (strpos($path, '/.well-known/') === 0) {
			$wellKnown = substr($path, 13);
			if ($wellKnown === 'qbix' || $wellKnown === 'qbix.json') {
				return self::wellKnownQbix($parsed);
			}
			if ($wellKnown === 'openapi.json' || $wellKnown === 'openapi') {
				return self::wellKnownOpenAPI($parsed);
			}
			if ($wellKnown === 'mcp.json' || $wellKnown === 'mcp') {
				return self::wellKnownMCP($parsed);
			}
			if (strpos($wellKnown, 'openclaiming/') === 0) {
				return self::wellKnownOpenClaiming($parsed, $wellKnown);
			}
			// OpenAI domain verification for ChatGPT plugins
			if ($wellKnown === 'openai-apps-challenge') {
				$token = Q_Config::get('Q', 'mcp', 'openai', 'verificationToken', '');
				return array('status' => 200, 'body' => $token,
					'headers' => array('Content-Type' => 'text/plain'));
			}
		}

		// LLM discovery endpoint
		if ($path === '/llms.txt' || $path === '/.well-known/llm.txt') {
			return array('status' => 200, 'body' => self::serveLlmsTxt($parsed),
				'headers' => array('Content-Type' => 'text/plain; charset=utf-8',
					'Access-Control-Allow-Origin' => '*'));
		}

		// MCP streamable HTTP transport endpoint
		if ($path === '/mcp') {
			require_once __DIR__ . '/WebServer/MCP.php';
			return Q_WebServer_MCP::handle($parsed);
		}

		if ($path === '/Q/health') {
			if (Q_Config::get('Q', 'dashboard', null) === false) {
				return array('status' => 404, 'body' => 'Not found');
			}
			$stats = Q_WebServer_Dashboard::getStats();
			$result = array('status' => 'ok') + $stats;
			if (class_exists('Q_WebServer_Cluster', false) && Q_WebServer_Cluster::isActive()) {
				$result['cluster'] = Q_WebServer_Cluster::status();
			}
			if (class_exists('Q_WebServer_Boot', false) && Q_WebServer_Boot::$adapter) {
				$result['boot'] = Q_WebServer_Boot::status();
			}
			return array('status'=>200, 'body'=>json_encode($result),
				'headers'=>array('Content-Type'=>'application/json'));
		}
		if ($path === '/Q/metrics') {
			if (class_exists('Q_WebServer_Metrics', false)) {
				return array('status'=>200,
					'body' => Q_WebServer_Metrics::prometheus(),
					'headers'=>array('Content-Type'=>'text/plain; version=0.0.4'));
			}
			return array('status'=>404, 'body'=>'Metrics not enabled');
		}
		// Client-side metrics: event collection + bundled script serving
		if (class_exists('Q_WebServer_ClientMetrics', false)
			&& Q_WebServer_ClientMetrics::enabled()
		) {
			$cmEndpoint = Q_WebServer_ClientMetrics::endpoint();
			if ($path === $cmEndpoint) {
				return Q_WebServer_ClientMetrics::handlePost($parsed);
			}
			if (strpos($path, $cmEndpoint . '/') === 0) {
				$filename = basename($path);
				$result = Q_WebServer_ClientMetrics::serveScript($filename);
				if ($result) return $result;
			}
		}
		if ($path === '/Q/attestation') {
			$attFile = __DIR__ . '/WebServer/Trust.php';
			if (is_file($attFile)) {
				require_once $attFile;
				return array('status'=>200,
					'body' => json_encode(Q_WebServer_Trust::attestation()),
					'headers'=>array('Content-Type'=>'application/json'));
			}
			return array('status'=>404, 'body'=>'Attestation not available');
		}
		// ── Email tracking routes (unauthenticated — called from email clients) ──
		if ($path === '/Q/relay/open' || $path === '/Q/relay/click') {
			$trackerFile = __DIR__ . '/Relay/EmailTracker.php';
			if (is_file($trackerFile)) {
				require_once __DIR__ . '/Relay/Db.php';
				require_once $trackerFile;
				$qs = array();
				if (!empty($parsed['query'])) parse_str($parsed['query'], $qs);
				$trackingId = $qs['id'] ?? '';
				if ($path === '/Q/relay/open' && $trackingId) {
					return Q_Relay_EmailTracker::handleOpen($trackingId, $parsed);
				} elseif ($path === '/Q/relay/click' && $trackingId && !empty($qs['url'])) {
					return Q_Relay_EmailTracker::handleClick($trackingId, $qs['url'], $parsed);
				}
			}
			return array('status' => 404, 'body' => 'Not found');
		}
		// ── Mesh sync endpoints (unauthenticated — called by other servers) ──
		if (strpos($path, '/Q/sync/') === 0) {
			require_once __DIR__ . '/WebServer/Mesh.php';
			$syncAction = substr($path, 8); // strip '/Q/sync/'
			$syncData = array();
			if (!empty($parsed['body'])) {
				$syncData = json_decode($parsed['body'], true) ?: array();
			}
			// $parsed['query'] is the raw query string; array_merge() on a
			// string threw a TypeError, so every /Q/sync/* request returned 500.
			$syncQuery = $parsed['query'] ?? array();
			if (!is_array($syncQuery)) {
				$qp = array();
				parse_str((string) $syncQuery, $qp);
				$syncQuery = $qp;
			}
			$syncData = array_merge($syncData, $syncQuery);
			Q_WebServer_Mesh::init();
			$result = Q_WebServer_Mesh::handleSyncApi($syncAction, $syncData);
			return array('status' => 200,
				'body' => json_encode($result),
				'headers' => array('Content-Type' => 'application/json'));
		}
		if ($path === '/Q/cluster/join' && $method === 'POST') {
			if (class_exists('Q_WebServer_Cluster', false)) {
				$body = $parsed['body'] ?? '';
				$data = json_decode($body, true) ?: array();
				Q_WebServer_Cluster::handleJoin($data);
				return array('status' => 200, 'body' => '{"ok":true}',
					'headers' => array('Content-Type' => 'application/json'));
			}
			return array('status' => 404, 'body' => 'Clustering not active');
		}
		if ($path === '/Q/cluster/status') {
			if (class_exists('Q_WebServer_Cluster', false) && Q_WebServer_Cluster::isActive()) {
				return array('status' => 200,
					'body' => json_encode(Q_WebServer_Cluster::status()),
					'headers' => array('Content-Type' => 'application/json'));
			}
			return array('status' => 200,
				'body' => '{"active":false,"mode":"standalone"}',
				'headers' => array('Content-Type' => 'application/json'));
		}
		if ($path === '/Q/trust') {
			if (class_exists('Q_WebServer_Trust', false) && Q_WebServer_Trust::isEnabled()) {
				return array('status' => 200,
					'body' => json_encode(Q_WebServer_Trust::status()),
					'headers' => array('Content-Type' => 'application/json'));
			}
			return array('status' => 200,
				'body' => '{"enabled":false}',
				'headers' => array('Content-Type' => 'application/json'));
		}
		// ── Documentation viewer ──
		if ($path === '/Q/docs/marked.min.js') {
			$jsPath = self::$serverDir . '/web/js/marked.min.js';
			if (is_file($jsPath)) {
				return array('status' => 200,
					'body' => file_get_contents($jsPath),
					'headers' => array('Content-Type' => 'application/javascript; charset=utf-8',
						'Cache-Control' => 'public, max-age=86400'));
			}
		}
		if ($path === '/Q/docs' || $path === '/Q/docs/') {
			return array('status' => 200,
				'body' => self::renderDocsViewer(),
				'headers' => array('Content-Type' => 'text/html; charset=utf-8'));
		}
		if (strpos($path, '/Q/docs/raw/') === 0) {
			$docFile = substr($path, strlen('/Q/docs/raw/'));
			$docFile = str_replace('..', '', $docFile); // prevent traversal
			$docPath = self::$serverDir . '/docs/' . $docFile;
			if (is_file($docPath) && pathinfo($docPath, PATHINFO_EXTENSION) === 'md') {
				return array('status' => 200,
					'body' => file_get_contents($docPath),
					'headers' => array('Content-Type' => 'text/plain; charset=utf-8'));
			}
			// Also check README.md at root
			if ($docFile === 'README.md') {
				$readmePath = self::$serverDir . '/README.md';
				if (is_file($readmePath)) {
					return array('status' => 200,
						'body' => file_get_contents($readmePath),
						'headers' => array('Content-Type' => 'text/plain; charset=utf-8'));
				}
			}
			return array('status' => 404, 'body' => 'Not found');
		}
		if ($path === '/Q/docs/index.json') {
			// List available doc files
			$docsDir = self::$serverDir . '/docs';
			$files = array();
			if (is_dir($docsDir)) {
				foreach (scandir($docsDir) as $f) {
					if (pathinfo($f, PATHINFO_EXTENSION) === 'md') {
						$files[] = $f;
					}
				}
			}
			return array('status' => 200,
				'body' => json_encode(array('files' => $files, 'hasReadme' => is_file(self::$serverDir . '/README.md'))),
				'headers' => array('Content-Type' => 'application/json'));
		}

		if ($path === '/Q/phpinfo') {
			ob_start();
			phpinfo();
			$html = self::phpinfoHtml(ob_get_clean());
			return array('status' => 200, 'body' => $html,
				'headers' => array('Content-Type' => 'text/html; charset=utf-8'));
		}

		if ($path === '/Q/dashboard' || $path === '/Q/dashboard/') {
			if (Q_Config::get('Q', 'dashboard', null) === false) {
				return array('status' => 404, 'body' => 'Not found');
			}
			// Static dashboard token (from config)
			$token = Q_Config::get('Q', 'dashboard', 'token', null);
			if ($token !== null) {
				$qp = array();
				if (!empty($parsed['query'])) parse_str($parsed['query'], $qp);
				$given = $qp['token'] ?? '';
				if ($given !== $token) {
					return array('status' => 403, 'body' => 'Forbidden — token required',
						'headers' => array('Content-Type' => 'text/plain'));
				}
			}
			// Panel password — require a valid session cookie
			if (Q_WebServer_Panel::hasPassword()) {
				$cookie = $parsed['cookies']['Q_panel_token'] ?? '';
				$qp = array();
				if (!empty($parsed['query'])) parse_str($parsed['query'], $qp);
				$qToken = $qp['token'] ?? '';
				if (!Q_WebServer_Panel::validateToken($cookie)
					&& !Q_WebServer_Panel::validateToken($qToken)
					&& ($token === null || $qToken !== $token)
				) {
					// Redirect to panel login, then back here
					return array('status' => 302, 'body' => '',
						'headers' => array('Location' => '/Q/panel?next=' . urlencode('/Q/dashboard')));
				}
			}
			return array('status'=>200, 'body'=>Q_WebServer_Dashboard::renderHtml($parsed),
				'headers'=>array('Content-Type'=>'text/html; charset=utf-8'));
		}
		if (self::isBlocked($path)) {
			return array('status'=>403, 'body'=>self::renderErrorPage(403, $path),
				'headers'=>array('Content-Type'=>'text/plain'));
		}

		$fsPath = self::resolveStatic($path);

		// Directory
		if ($fsPath && is_dir($fsPath)) {
			if (substr($path, -1) !== '/') {
				return array('status'=>301, 'body'=>'',
					'headers'=>array('Location'=>$path.'/'));
			}
			foreach (array('index.html','index.php') as $idx) {
				$ip = $fsPath.DS.$idx;
				if (is_file($ip)) { $fsPath = $ip; break; }
			}
			if (is_dir($fsPath)) {
				// Root path with no index → welcome page, unless the root was
				// explicitly made listable. The welcome page used to return
				// unconditionally, which left the listing below unreachable
				// for '/' however it was configured.
				// Branch subdomains skip the welcome page — the branch is already
				// resolved and the site simply has no index file yet.
				if ($path === '/' and !self::isIndexed($path) && empty($parsed['_branch'])) {
					// A domain with an app but no index file yet gets the welcome page too, saying what is missing
					$reason = (self::$currentHostConfig && !empty(self::$currentHostConfig['root'])) ? 'empty' : 'default';
					return array('status' => 200, 'body' => self::renderWelcome($parsed, $reason),
						'headers' => array('Content-Type' => 'text/html; charset=utf-8'));
				}
				// Branch subdomain with no index → show a helpful page instead of welcome
				if ($path === '/' && !empty($parsed['_branch'])) {
					$bName = htmlspecialchars($parsed['_branch'], ENT_QUOTES, 'UTF-8');
					return array('status' => 200, 'body' => self::renderBranchNoIndex($bName),
						'headers' => array('Content-Type' => 'text/html; charset=utf-8',
							'Cache-Control' => 'no-store'));
				}
				// Show directory listing if indexed
				if (self::isIndexed($path)) {
					return array('status'=>200,
						'body'=>self::renderDirectoryListing($fsPath, $path),
						'headers'=>array('Content-Type'=>'text/html; charset=utf-8',
							'Cache-Control'=>'no-store'));
				}
				return array('status'=>403, 'body'=>self::renderErrorPage(403, $path),
					'headers'=>array('Content-Type'=>'text/plain'));
			}
		}

		// BUG #37: split "script.php/extra/path" into SCRIPT + PATH_INFO, the way
		// nginx's fastcgi_split_path_info does. Without this, a request for
		// /action.php/Safebox/workload is not a file, so it fell through to the
		// clean-URL front controller and every framework action URL rendered the
		// notFound page instead of dispatching. That broke the entire Node->PHP
		// contract (Q.Utils.sendToPHP posts to action.php/<Module>/<action>).
		if (!$fsPath || !is_file($fsPath)) {
			$_pi = self::splitPathInfo($path);
			if ($_pi !== null) {
				$parsed['_scriptPath'] = $_pi['scriptPath'];
				$parsed['_pathInfo']   = $_pi['pathInfo'];
				$response = self::dispatchToQ($parsed);
				$response = self::processPhpResponse($response, $parsed['headers']);
				return $response;
			}
		}

		// File
		// Take the extension from the RESOLVED file, not the URL. A directory
		// request like "/" has no extension in $path, but $fsPath has already been
		// resolved to the directory index (.../index.php) above. Reading $path here
		// meant "/" fell past the PHP branch into the static branch, where an empty
		// extension is not in $allowedExtensions — so the app's own home page came
		// back 403 while "/index.php" served fine.
		$ext = strtolower(pathinfo($fsPath ? $fsPath : $path, PATHINFO_EXTENSION));
		if ($fsPath && is_file($fsPath)) {

			if ($ext === 'php') {
				// PHP dispatch (in-process — amphp uses fibers for concurrency)
				// Run the *requested* script (e.g. action.php), not index.php.
				$parsed['_scriptPath'] = $fsPath;
				$response = self::dispatchToQ($parsed);
				$response = self::processPhpResponse($response, $parsed['headers']);
				Q_WebServer_Cache::put($parsed, $response);
				return $response;
			}

			if ($ext === 'safe') {
				// SafeScript dispatch: peek at @env header to decide server vs. client.
				// Files with @env server are executed in-process and produce a response.
				// Files without @env or with @env browser are served as static source
				// (application/safescript) so browsers can run them via the JS runtime.
				$source = file_get_contents($fsPath);
				$isServerSide = ($source !== false)
					&& (strpos($source, '@env server') !== false);
				if ($isServerSide) {
					// Ensure the SafeScript integration class is available.
					// Loaded eagerly at startup; this fallback covers the case where
					// the eager load did not propagate into this worker.
					if (!class_exists('Q_WebServer_SafeScript', false)) {
						$__ssFile = __DIR__ . '/WebServer/SafeScript.php';
						if (is_file($__ssFile)) require_once $__ssFile;
						unset($__ssFile);
					}
					if (class_exists('Q_WebServer_SafeScript', false)) {
						try {
							return Q_WebServer_SafeScript::executeForRoute($fsPath, $parsed);
						} catch (\Throwable $e) {
							$msg = json_encode(array('error' => $e->getMessage()));
							return array('status' => 500, 'body' => $msg,
								'headers' => array('Content-Type' => 'application/json'));
						}
					}
				}
				// @env browser or no @env — fall through to static serving below
			}

			if (in_array($ext, self::$allowedExtensions)
				&& ($method === 'GET' || $method === 'HEAD')
			) {
				// Image resize/convert: ?w=300 or ?w=300&h=200
				if (in_array($ext, array('png','jpg','jpeg','gif','webp','bmp','avif'))
					&& !empty($parsed['query'])
				) {
					$imgResponse = Q_WebServer_Image::handle($fsPath, $path, $parsed);
					if ($imgResponse) return $imgResponse;
				}
				return self::buildFileResponse($fsPath, $ext, $method, $parsed['headers']);
			}
		}

		// Image format conversion: /photo.webp when only /photo.png exists
		$imgExts = array('webp', 'avif', 'jpg', 'jpeg', 'png', 'gif');
		if (in_array($ext, $imgExts) && ($method === 'GET' || $method === 'HEAD')) {
			$imgResponse = Q_WebServer_Image::handle(null, $path, $parsed);
			if ($imgResponse) return $imgResponse;
		}

		// Clean URL → index.php
		if (is_file(self::$rootDir . 'index.php')) {
			// Same guard as handleRequest(): a URL with a known static-file extension
			// that has no file on disk is a 404, not an SPA route. Without this check
			// the PHP app serves its home-page and the browser caches it, then gets
			// 304 Not Modified on repeat visits instead of the correct 404 Not Found.
			if ($ext && in_array($ext, self::$allowedExtensions)) {
				return array('status'=>404, 'body'=>self::render404($path),
					'headers'=>array('Content-Type'=>'text/html; charset=utf-8'));
			}
			$response = self::dispatchToQ($parsed);
			$response = self::processPhpResponse($response, $parsed['headers']);
			// Don't cache an HTML fallback response for a URL whose extension is a
			// known static-file type (image, JS, CSS, etc.). If the actual file
			// appears on disk later we must serve it, not a stale HTML error page.
			$_respCT = $response['headers']['Content-Type'] ?? '';
			$_respExt = strtolower(pathinfo($path, PATHINFO_EXTENSION));
			$_isHtmlForStaticExt = strpos($_respCT, 'text/html') !== false
				&& $_respExt && in_array($_respExt, self::$allowedExtensions);
			if (!$_isHtmlForStaticExt) {
				Q_WebServer_Cache::put($parsed, $response);
			}
			unset($_respCT, $_respExt, $_isHtmlForStaticExt);
			return $response;
		}

		return array('status'=>404, 'body'=>self::render404($path),
			'headers'=>array('Content-Type'=>'text/html; charset=utf-8'));
	}

	/**
	 * Process a PHP response: X-Accel-Redirect + compression.
	 * Used by both route() and handlePhp().
	 */
	static function processPhpResponse($response, $reqHeaders)
	{
		$passthrough = Q_Config::get(
			'Q', 'webserver', 'accel', 'passthrough', false
		);
		$headers = $passthrough
			? Q_WebServer_Headers::stripInternalExceptAccel($response['headers'] ?? array())
			: Q_WebServer_Headers::stripInternal($response['headers'] ?? array());
		$body = $response['body'] ?? '';

		// X-Accel-Redirect
		if (!$passthrough) {
			foreach ($response['headers'] ?? array() as $k => $v) {
				if (strtolower($k) === 'x-accel-redirect') {
					// Standalone: read the file and replace the body
					$af = Q_WebServer_Headers::resolveAccelPath($v);
					if ($af && is_file($af)) {
						$body = file_get_contents($af);
						$ext = strtolower(pathinfo($af, PATHINFO_EXTENSION));
						if (!Q_WebServer_Headers::hasHeader($headers, 'Content-Type')) {
							$headers['Content-Type'] = self::mimeType($ext);
						}
					}
					$headers = Q_WebServer_Headers::stripInternal($headers);
					break;
				}
			}
		}
		// In passthrough mode, X-Accel-Redirect stays in $headers for the
		// reverse proxy (nginx) to intercept and serve with sendfile().

		$ct = '';
		foreach ($headers as $k => $v) {
			if (strtolower($k) === 'content-type') $ct = $v;
		}
		$body = Q_WebServer_Headers::maybeCompress($body, $ct, $reqHeaders, $headers);
		return array('status'=>$response['status']??200, 'body'=>$body, 'headers'=>$headers);
	}

	/**
	 * Build a static file response with ETag/compression.
	 * Used by route() for amphp compatibility.
	 */
	static function buildFileResponse($fsPath, $ext, $method, $reqHeaders)
	{
		clearstatcache(true, $fsPath);
		$mtime = filemtime($fsPath);
		$size = filesize($fsPath);
		$ct = self::mimeType($ext);
		$headers = array(
			'Content-Type' => $ct,
			'ETag' => '"' . dechex($mtime) . '-' . dechex($size) . '"',
			'Last-Modified' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT',
			'Cache-Control' => 'public, max-age=0, must-revalidate'
		);
		if ($method === 'HEAD') {
			$body = '';
		} else {
			// Try the pre-compressed LRU cache first (build once, serve cached).
			$body = Q_WebServer_Precompress::serve(
				$fsPath, $ct, $mtime, $size, $reqHeaders, $headers
			);
			if ($body === null) {
				// Not eligible / disabled — read and compress on the fly as before.
				$body = file_get_contents($fsPath);
				$body = Q_WebServer_Headers::maybeCompress($body, $ct, $reqHeaders, $headers);
			}
		}
		return array('status'=>200, 'body'=>$body, 'headers'=>$headers);
	}

	// ── Built-in server: socket-based routing ────────────

	/**
	 * Route a request (built-in server).
	 * Returns true if the connection should stay open (WebSocket).
	 * @return {boolean}
	 */
	private static function handleRequest($client, $parsed)
	{
		$__tp = array(); $__tp['start'] = hrtime(true);
		$method = $parsed['method'];
		$path = $parsed['path'];

		// Clear the stream wrapper's per-request stat cache so that
		// file_exists() reflects the current filesystem state.
		// Panel and branch resolution happen outside the worker loop,
		// so they need this cleared here.
		if (class_exists('Q_WebServer_CompatFileWrapper', false)
			&& method_exists('Q_WebServer_CompatFileWrapper', 'clearStatCache')
		) {
			Q_WebServer_CompatFileWrapper::clearStatCache();
		}

		// A request carrying a CDN's own headers (cf-ray ...) means that domain is fronted by it.
		if (isset($parsed['headers']['cf-ray']) || isset($parsed['headers']['x-amz-cf-id'])
			|| isset($parsed['headers']['fastly-client-ip']) || isset($parsed['headers']['x-sucuri-id'])
			|| isset($parsed['headers']['x-iinfo']) || isset($parsed['headers']['cdn-requestid'])
			|| isset($parsed['headers']['akamai-origin-hop']) || isset($parsed['headers']['x-azure-ref'])
		) {
			Q_WebServer_Panel::noteCdn($parsed['headers']);
		}

		// Store request headers for ClientMetrics Sec-Fetch-Dest check
		if (class_exists('Q_WebServer_ClientMetrics', false)) {
			Q_WebServer_ClientMetrics::setRequestHeaders($parsed['headers'] ?? array());
		}

		// ?Q.clearCache — flush all in-memory caches and re-read config
		$qs = $parsed['query'] ?? '';
		if (is_string($qs) && strpos($qs, 'Q.clearCache') !== false) {
			$cleared = self::clearCache();
			return self::sendResponse($client, 200,
				json_encode(array('cleared' => $cleared)),
				'application/json');
		}

		// ACME HTTP-01 challenge handler (for automatic TLS)
		if (strpos($path, '/.well-known/acme-challenge/') === 0) {
			$token = substr($path, strlen('/.well-known/acme-challenge/'));
			$response = Q_WebServer_Acme::getChallengeResponse($token);
			if ($response !== null) {
				return self::sendResponse($client, 200, $response, 'text/plain');
			}
		}

		// Virtual hosts — override rootDir based on Host header
		$host = $parsed['headers']['host'] ?? '';
		$host = strtolower(preg_replace('/:\d+$/', '', $host)); // strip port
		$hostConfig = Q_Config::get('Q', 'webserver', 'hosts', $host, null);
		if (!$hostConfig) {
			$hostConfig = Q_Config::get('Q', 'webserver', 'domains', $host, null);
		}

		// If no config found, check DOCUMENT_ROOT from reverse proxy
		// (nginx can pass this via proxy_set_header X-Document-Root $document_root)
		if (!$hostConfig && $host) {
			$proxyDocRoot = $parsed['headers']['x-document-root'] ?? null;
			// Only believe it from a proxy on this machine; anyone else could name any directory.
			$peer = $proxyDocRoot ? (string) @stream_socket_get_name($client, true) : '';
			$fromLocalProxy = preg_match('/^(127\.|\[?::1\]?(:\d+)?$)/', $peer) === 1;
			if ($proxyDocRoot && $fromLocalProxy && is_dir($proxyDocRoot)) {
				$hostConfig = array('root' => $proxyDocRoot);
			}
		}

		if ($hostConfig && isset($hostConfig['root'])) {
			$vroot = realpath($hostConfig['root']);
			if ($vroot && is_dir($vroot)) {
				self::$rootDir = rtrim(str_replace(array('/', '\\'), DS, $vroot), DS) . DS;
			}
		} elseif ($host && !$hostConfig) {
			// Unknown host — try autohost
			$autohostFile = __DIR__ . '/WebServer/Autohost.php';
			if (is_file($autohostFile)) {
				require_once $autohostFile;
				if (Q_WebServer_Autohost::enabled() && !Q_WebServer_Autohost::isKnownHost($host)) {
					$clientIp = $parsed['headers']['x-forwarded-for']
						?? ($parsed['headers']['x-real-ip'] ?? '127.0.0.1');
					$clientIp = explode(',', $clientIp)[0];
					$result = Q_WebServer_Autohost::handleUnknownHost($host, trim($clientIp), $parsed);
					if ($result && !empty($result['splash'])) {
						return self::sendResponse($client, 503, $result['html'], 'text/html; charset=utf-8', array(
							'Retry-After' => '5',
						));
					}
					// If provisioning succeeded, re-check the host config
					$hostConfig = Q_Config::get('Q', 'webserver', 'domains', $host, null);
					if ($hostConfig && isset($hostConfig['root'])) {
						$vroot = realpath($hostConfig['root']);
						if ($vroot && is_dir($vroot)) {
							self::$rootDir = rtrim(str_replace(array('/', '\\'), DS, $vroot), DS) . DS;
						}
					}
				}
			}

			// Still no config after autohost. A domain name nothing claims gets the welcome page,
			// whatever the default root holds: the server must not show one app's site under a
			// domain that was never set up for it. Reaching the server as localhost or by IP address
			// (health checks, tools, a first run) still serves the default root, and the welcome page
			// never hides the server's own /Q/ routes (the panel it points to).
			$ownRoute = $path === '/Q' || strncmp($path, '/Q/', 3) === 0;
			// By IP or localhost, a siteless root still serves what is really there: files, and
			// directories the config makes listable. Only the bare root falls to the welcome page.
			$servesHere = !self::isDomainName($host)
				&& (self::isIndexed($path) || ($path !== '/' && self::resolveStatic($path)));
			// A subdomain of an app's domain may be one of its branches, which are resolved further down.
			// The welcome page must not pre-empt them, so settle that first.
			$isBranchHost = false;
			if (!$hostConfig && !$ownRoute && ($dotAt0 = strpos($host, '.')) !== false) {
				$parent0 = substr($host, $dotAt0 + 1);
				if (Q_Config::get('Q', 'webserver', 'hosts', $parent0, null)
					?: Q_Config::get('Q', 'webserver', 'domains', $parent0, null)) {
					$branchFile0 = __DIR__ . '/WebServer/Branch.php';
					if (!class_exists('Q_WebServer_Branch', false) && is_file($branchFile0)) {
						require_once $branchFile0;
					}
					$isBranchHost = class_exists('Q_WebServer_Branch', false)
						&& (bool) Q_WebServer_Branch::resolve($host, $parsed['headers'] ?? array(), $parsed['cookies'] ?? array());
				}
			}
			if (!$hostConfig && !$ownRoute && !$servesHere && !$isBranchHost
				&& (self::isDomainName($host) || ($path === '/' && !self::defaultRootHasSite()))) {
				$panelPath = Q_Config::get('Q', 'webserver', 'panel', 'path', '/Q/panel');
				// The standard welcome page, src/Q/welcome.php
				// A subdomain of a domain that has an app is not "no app": it is a branch that does not exist
				$dotAt = strpos($host, '.');
				$parentHost = $dotAt !== false ? substr($host, $dotAt + 1) : '';
				if ($parentHost !== '' && (Q_Config::get('Q', 'webserver', 'hosts', $parentHost, null)
					?: Q_Config::get('Q', 'webserver', 'domains', $parentHost, null))) {
					return self::sendResponse($client, 404,
						self::renderWelcome($parsed, 'nobranch', array('sub' => substr($host, 0, $dotAt), 'main' => $parentHost)),
						'text/html; charset=utf-8', array('X-Robots-Tag' => 'noindex'));
				}
				$welcomeHtml = self::renderWelcome($parsed, 'unclaimed');
				return self::sendResponse($client, 200, $welcomeHtml, 'text/html; charset=utf-8');
			}
		}

		// Store hostConfig for sandbox enforcement in child processes
		self::$currentHostConfig = $hostConfig;

		// ── Branch resolution ─────────────────────────────────
		// After vhost resolution, check whether this request targets a branch.
		// If so, swap rootDir to the branch's CoW directory.
		// Eagerly load Branch class when the request looks like a branch
		// subdomain or branches feature is configured, so unknown subdomains
		// get a 404 even on the first request.
		if (!class_exists('Q_WebServer_Branch', false)) {
			$needsBranch = false;
			// If host looks like subdomain.knownApp, we need Branch for routing
			if (!$hostConfig) {
				$dot = strpos($host, '.');
				if ($dot !== false) {
					$parentHost = substr($host, $dot + 1);
					$parentCfg = Q_Config::get('Q', 'webserver', 'hosts', $parentHost, null)
						?: Q_Config::get('Q', 'webserver', 'domains', $parentHost, null);
					if ($parentCfg) {
						$needsBranch = true;
					}
				}
			}
			// Also load if branches feature is configured
			if (!$needsBranch) {
				$needsBranch = (bool)Q_Config::get('Q', 'webserver', 'branches', null);
			}
			if ($needsBranch) {
				$branchFile = dirname(__FILE__) . '/WebServer/Branch.php';
				if (file_exists($branchFile)) {
					require_once $branchFile;
				}
			}
		}
		if (class_exists('Q_WebServer_Branch', false)) {
			$branchRecord = Q_WebServer_Branch::resolve(
				$host,
				$parsed['headers'] ?? array(),
				$parsed['cookies'] ?? array()
			);
			if ($branchRecord && !empty($branchRecord['root'])) {
				$broot = realpath($branchRecord['root']);
				if ($broot && is_dir($broot)) {
					self::$rootDir = rtrim(str_replace(array('/', '\\'), DS, $broot), DS) . DS;
				}
				// Store branch info in parsed request for downstream use
				// (sandbox, credential injection, write restrictions)
				$parsed['_branch'] = Q_WebServer_Branch::$current;
				$parsed['_branchRecord'] = $branchRecord;

				// ── Branch authentication ──────────────────────
				// Every branch request must be authenticated.
				// authenticateForBranch() checks panel session,
				// Bearer token, Basic auth, and wildcard access.
				$authResult = Q_WebServer_Branch::authenticateForBranch(
					$branchRecord,
					$parsed['headers'] ?? array(),
					$parsed['cookies'] ?? array()
				);
				// ── Branch password gate ──────────────────────────────────────
				// If the branch is password-protected, public (wildcard *) visitors
				// must pass the gate. Authenticated users (panel session, bearer
				// token, basic auth) bypass it because they are already identified.
				if ($authResult && ($authResult['user'] ?? '') === '*'
					&& !empty($branchRecord['passwordProtected'])
					&& !empty($branchRecord['passwordHash'])
				) {
					$gateOk = false;
					// Check the gate cookie set by a successful form submission
					$gateCookieName = 'Q_branch_gate_' . preg_replace('/[^A-Za-z0-9]/', '_', Q_WebServer_Branch::$current ?? '');
					$gateCookie = $parsed['cookies'][$gateCookieName] ?? '';
					if ($gateCookie !== '') {
						$gateOk = password_verify($gateCookie, $branchRecord['passwordHash']);
					}
					if (!$gateOk && $parsed['method'] === 'POST' && ($parsed['uri'] ?? '') === '/_qbix_branch_gate') {
						// Handle form submission
						$body = $parsed['body'] ?? '';
						parse_str($body, $formData);
						$submitted = $formData['branch_password'] ?? '';
						if ($submitted !== '' && password_verify($submitted, $branchRecord['passwordHash'])) {
							// Set a session cookie carrying the plain password (verified on each request)
							$cookieVal = $submitted;
							$setCookie = $gateCookieName . '=' . urlencode($cookieVal)
								. '; Path=/; HttpOnly; SameSite=Lax'
								. (isset($parsed['https']) ? '; Secure' : '');
							$redirect = $formData['redirect'] ?? '/';
							self::sendResponse($client, 302, '', 'text/html', [
								'Set-Cookie' => $setCookie,
								'Location' => $redirect,
							]);
							return false;
						}
						// Wrong password — fall through to show the gate page with error
						$gateError = true;
					}
					if (!$gateOk) {
						$bname = htmlspecialchars((string) ($branchRecord['name'] ?? Q_WebServer_Branch::$current ?? ''), ENT_QUOTES, 'UTF-8');
						$redirect = htmlspecialchars($parsed['uri'] ?? '/', ENT_QUOTES, 'UTF-8');
						$errorMsg = !empty($gateError) ? '<p class="err">' . Q_Text::t('Incorrect password. Please try again.') . '</p>' : '';
						$heading = Q_Text::t('This branch is password protected');
						$label = Q_Text::t('Password');
						$btn = Q_Text::t('Enter');
						$page = '<!DOCTYPE html><html lang="en"><head>'
							. '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
							. '<meta name="robots" content="noindex"><title>' . htmlspecialchars($heading) . '</title>'
							. '<style>*{box-sizing:border-box}body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;'
							. 'display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;'
							. 'background:#f4f5f7;color:#1a1d23}'
							. 'form{background:#fff;padding:40px 32px;border-radius:12px;box-shadow:0 4px 24px rgba(0,0,0,.10);max-width:380px;width:100%;text-align:center}'
							. 'h1{font-size:1.2rem;margin:0 0 8px}p{color:#666;margin:0 0 20px;font-size:.95rem}'
							. 'input[type=password]{width:100%;padding:10px 14px;border:1.5px solid #d0d3db;border-radius:8px;font-size:1rem;outline:none;transition:border .2s}'
							. 'input[type=password]:focus{border-color:#4a90e2}'
							. 'button{margin-top:14px;width:100%;padding:11px;background:#4a90e2;color:#fff;border:none;border-radius:8px;font-size:1rem;cursor:pointer;font-weight:600}'
							. 'button:hover{background:#3a7fd2}'
							. '.err{color:#c0392b;font-size:.9rem;margin:-8px 0 12px}'
							. '@media(prefers-color-scheme:dark){body{background:#0e1117}form{background:#1a1f2c;box-shadow:0 4px 24px rgba(0,0,0,.4)}p{color:#9099b0}'
							. 'input[type=password]{background:#252b3b;border-color:#353d55;color:#d0d4dc}}</style>'
							. '</head><body><form method="POST" action="/_qbix_branch_gate">'
							. '<input type="hidden" name="redirect" value="' . $redirect . '">'
							. '<h1>' . htmlspecialchars($heading) . '</h1>'
							. ($bname ? '<p>' . htmlspecialchars($bname) . '</p>' : '')
							. $errorMsg
							. '<input type="password" name="branch_password" placeholder="' . htmlspecialchars($label) . '" autofocus>'
							. '<button type="submit">' . htmlspecialchars($btn) . '</button>'
							. '</form></body></html>';
						self::sendResponse($client, 200, $page, 'text/html; charset=utf-8');
						return false;
					}
				}
				// ─────────────────────────────────────────────────────────────

				if (!$authResult) {
					// A private branch. Say so, and say how to open it, instead of a bare "error".
					// A browser is asked for the branch password only when the branch has one and
					// no credentials came with the request; otherwise the prompt would lead nowhere.
					$hasCreds = !empty($parsed['headers']['authorization']) || !empty($parsed['cookies']['Q_panel_token']);
					$prompt = !$hasCreds && !empty($branchRecord['password']);
					$bn = htmlspecialchars((string) ($branchRecord['name'] ?? Q_WebServer_Branch::$current ?? ''), ENT_QUOTES, 'UTF-8');
					$bm = htmlspecialchars((string) ($branchRecord['appHost'] ?? ''), ENT_QUOTES, 'UTF-8');
					$page = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
						. '<meta name="robots" content="noindex"><title>Private branch</title><style>'
						. 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;max-width:520px;margin:14vh auto;padding:0 20px;color:#333;line-height:1.6}'
						. 'code{background:#eee;padding:1px 5px;border-radius:3px}a{color:#2a7fff}'
						. '@media(prefers-color-scheme:dark){body{background:#111520;color:#d0d4dc}code{background:#1a1f2e}}</style></head><body>'
						. '<h1>This branch is private</h1>'
						. '<p>The branch' . ($bn ? ' <code>' . $bn . '</code>' : '') . ($bm ? ' of ' . $bm : '') . ' is open only to the people it was shared with.</p>'
						. '<p>If it is yours: sign in to the <a href="https://' . ($bm ?: 'localhost') . '/Q/panel#branches">Control Panel</a>'
						. ', open Branches, and use <b>Access</b> on this branch to share it with a person, or with everyone to make it public.</p>'
						. ($bm ? '<p><a href="https://' . $bm . '/">Go to the live site &rarr;</a></p>' : '')
						. '</body></html>';
					self::sendResponse($client, $prompt ? 401 : 403, $page, 'text/html; charset=utf-8',
						$prompt ? array('WWW-Authenticate' => 'Basic realm="Branch"') : array());
					return false;
				}
				// Attach auth result to the branch record so workers
				// can enforce file-level permissions
				$parsed['_branchRecord']['user'] = $authResult['user'];
				$parsed['_branchRecord']['branchPerm'] = $authResult['branchPerm'];
				$parsed['_branchRecord']['fileTier'] = $authResult['fileTier'];
				$parsed['_branchRecord']['preset'] = $authResult['preset'];
				$parsed['_branchRecord']['userPaths'] = $authResult['userPaths'];
				$parsed['_branchRecord']['userConfig'] = $authResult['userConfig'];
			} elseif (!$branchRecord && !$hostConfig) {
				// Host looks like subdomain.knownApp but no branch matched → 404
				$dot = strpos($host, '.');
				if ($dot !== false) {
					$parentHost = substr($host, $dot + 1);
					$parentCfg = Q_Config::get('Q', 'webserver', 'hosts', $parentHost, null)
						?: Q_Config::get('Q', 'webserver', 'domains', $parentHost, null);
					if ($parentCfg) {
						// Not the app itself: a subdomain serves a branch, and this one does not exist.
						// Say what to do, rather than answering with a bare line. 404 and noindex, since
						// wildcard DNS makes any number of these names.
						return self::sendResponse($client, 404,
							self::renderWelcome($parsed, 'nobranch', array('sub' => substr($host, 0, $dot), 'main' => $parentHost)),
							'text/html; charset=utf-8', array('X-Robots-Tag' => 'noindex'));
					}
				}
			}
		}

		$__tp['vhost'] = hrtime(true);

		// Set language from Accept-Language for server-generated pages
		$acceptLang = $parsed['headers']['accept-language'] ?? '';
		if ($acceptLang) {
			Q_Text::setLanguageFromHeader($acceptLang);
		}

		// 1. Dashboard + Panel + WebSocket + Health (/Q/*)
		// 1. Serve built-in assets (JS clients, logo, bundled frontend)
		$assetMap = array();
		$jsPath = Q_Config::get('Q', 'socket', 'js', '/Q/socket.js');
		if ($jsPath !== false) $assetMap[$jsPath] = array(__DIR__ . DS . 'socket.js', 'application/javascript');
		$ioPath = Q_Config::get('Q', 'socket', 'io', '/socket.io');
		if ($ioPath !== false) $assetMap[$ioPath . '/socket.io.js'] = array(__DIR__ . DS . 'socket.io.js', 'application/javascript');
		$assetMap['/Q/logo.svg'] = array(__DIR__ . DS . 'logo.svg', 'image/svg+xml');
		$assetMap['/Q/logo.png'] = array(__DIR__ . DS . 'logo.png', 'image/png');
		$assetMap['/Q/prism.js'] = array(__DIR__ . DS . 'prism.js', 'application/javascript');
		$assetMap['/Q/prism.css'] = array(__DIR__ . DS . 'prism.css', 'text/css');
		// Issue #17: only fall back to built-in favicon when the app has none
		$appFavicon = self::$rootDir . 'favicon.ico';
		if (!file_exists($appFavicon)) {
			$assetMap['/favicon.ico'] = array(__DIR__ . DS . 'logo.png', 'image/png');
		}
		if (isset($assetMap[$path])) {
			list($assetFile, $assetType) = $assetMap[$path];
			if (file_exists($assetFile)) {
				self::sendResponse($client, 200, file_get_contents($assetFile),
					$assetType, array('Cache-Control' => 'public, max-age=86400'));
			} else {
				self::sendResponse($client, 404, 'Not found');
			}
			return false;
		}

		// Serve bundled Qbix frontend: /Q/plugins/Q/js/*, /Q/plugins/Q/text/*
		if (strpos($path, '/Q/plugins/') === 0) {
			$relPath = substr($path, 11); // strip /Q/plugins/
			$bundledFile = __DIR__ . DS . 'plugins' . DS . str_replace('/', DS, $relPath);
			if (file_exists($bundledFile) && is_file($bundledFile)) {
				$ext = strtolower(pathinfo($bundledFile, PATHINFO_EXTENSION));
				$mimeMap = array(
					'js' => 'application/javascript', 'json' => 'application/json',
					'css' => 'text/css', 'html' => 'text/html',
					'png' => 'image/png', 'jpg' => 'image/jpeg',
					'svg' => 'image/svg+xml', 'woff2' => 'font/woff2',
				);
				$mime = $mimeMap[$ext] ?? 'application/octet-stream';
				self::sendResponse($client, 200, file_get_contents($bundledFile),
					$mime, array('Cache-Control' => 'public, max-age=86400'));
				return false;
			}
		}

		$__tp['assets'] = hrtime(true);
		// 2. Server discovery + federation endpoints
		// Discovery documents: AI catalog, RFC 9727 API catalog, MCP server card
		if (strpos($path, '/.well-known/') === 0 || $path === '/mcp/server-card' || $path === '/llms.txt' || $path === '/llm.txt') {
			require_once __DIR__ . '/WebServer/Discovery.php';
			$disc = Q_WebServer_Discovery::route($path, $parsed);
			if ($disc) {
				self::sendResponse($client, $disc['status'], $disc['body'],
					$disc['headers']['Content-Type'], $disc['headers']);
				return false;
			}
		}
		// RFC 8615 .well-known endpoints
		if (strpos($path, '/.well-known/') === 0) {
			$wellKnown = substr($path, 13);

			$wkResponse = null;
			if ($wellKnown === 'qbix' || $wellKnown === 'qbix.json') {
				$wkResponse = self::wellKnownQbix($parsed);
			} elseif ($wellKnown === 'openapi.json' || $wellKnown === 'openapi') {
				$wkResponse = self::wellKnownOpenAPI($parsed);
			} elseif ($wellKnown === 'mcp.json' || $wellKnown === 'mcp') {
				$wkResponse = self::wellKnownMCP($parsed);
			} elseif (strpos($wellKnown, 'openclaiming/') === 0) {
				$wkResponse = self::wellKnownOpenClaiming($parsed, $wellKnown);
			} elseif ($wellKnown === 'ai-plugin.json') {
				$wkResponse = self::wellKnownAIPlugin($parsed);
			} elseif ($wellKnown === 'openai-apps-challenge') {
				$token = Q_Config::get('Q', 'mcp', 'openai', 'verificationToken', '');
				$wkResponse = array('status' => 200, 'body' => $token,
					'headers' => array('Content-Type' => 'text/plain'));
			}

			if ($wkResponse) {
				self::sendResponse($client, $wkResponse['status'] ?? 200,
					$wkResponse['body'] ?? '',
					$wkResponse['headers']['Content-Type'] ?? 'application/json',
					$wkResponse['headers'] ?? array());
				return false;
			}
			// Fall through for other .well-known files (apple-app-site-association, acme, etc.)
		}

		// LLM discovery endpoint
		if ($path === '/llms.txt' || $path === '/.well-known/llm.txt') {
			$body = self::serveLlmsTxt($parsed);
			self::sendResponse($client, 200, $body,
				'text/plain; charset=utf-8',
				array('Access-Control-Allow-Origin' => '*'));
			return false;
		}

		// MCP streamable HTTP transport endpoint
		if ($path === '/mcp') {
			require_once __DIR__ . '/WebServer/MCP.php';
			$response = Q_WebServer_MCP::handle($parsed);
			self::sendResponse($client, $response['status'] ?? 200,
				$response['body'] ?? '',
				$response['headers']['Content-Type'] ?? 'application/json',
				$response['headers'] ?? array());
			return false;
		}

		// Branch collaboration REST API
		if (strpos($path, '/api/branch/') === 0 && $method === 'POST') {
			require_once __DIR__ . '/WebServer/Branch.php';
			require_once __DIR__ . '/WebServer/MCP.php';
			$endpoint = substr($path, strlen('/api/branch/'));
			$toolMap = array(
				'list' => 'branch_list',
				'create' => 'branch_create',
				'export' => 'branch_export',
				'push' => 'branch_push',
				'patch' => 'branch_patch',
				'request-merge' => 'branch_request_merge',
				'files' => 'file_list',
				'read' => 'file_read',
			);
			if (isset($toolMap[$endpoint])) {
				$body = $parsed['body'] ?? '';
				$arguments = json_decode($body, true) ?: array();
				$response = Q_WebServer_MCP::handleBranchTool(
					$toolMap[$endpoint], $arguments, $parsed
				);
				$responseBody = json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				self::sendResponse($client, 200, $responseBody, 'application/json', array(
					'Access-Control-Allow-Origin' => '*',
				));
				return false;
			}
			self::sendResponse($client, 404, 'Unknown branch API endpoint', 'text/plain');
			return false;
		}
		// Branch export download (GET)
		if (strpos($path, '/api/branch/download/') === 0
			&& ($method === 'GET' || $method === 'POST')
		) {
			require_once __DIR__ . '/WebServer/Branch.php';
			$token = substr($path, strlen('/api/branch/download/'));
			$download = Q_WebServer_Branch::serveDownload($token);
			if ($download && file_exists($download['path'])) {
				$content = file_get_contents($download['path']);
				$ext = pathinfo($download['name'], PATHINFO_EXTENSION);
				$mime = $ext === 'zip' ? 'application/zip' : 'application/gzip';
				self::sendResponse($client, 200, $content, $mime, array(
					'Content-Disposition' => 'attachment; filename="' . $download['name'] . '"',
					'Content-Length' => strlen($content),
				));
				@unlink($download['path']);
			} else {
				self::sendResponse($client, 404, 'Download not found or expired', 'text/plain');
			}
			return false;
		}

		if ($path === '/Q/event' && $method === 'POST') {
			$response = self::handleRemoteEvent($parsed);
			self::sendResponse($client, $response['status'] ?? 200, $response['body'] ?? '',
				'application/json');
			return false;
		}

		// Upstream-room webhooks (/Q/relay/hook/{platform}) and the relay's live push
		// (/Q/relay/push). Public on purpose: each request authenticates itself, via the
		// platform adapter's verify() or the X-Relay-Signature HMAC, so there is no panel session
		// or token check here. Both run in this process, which owns the room workers and has
		// relay.db access. A request that resolved to a branch is refused: a branch is a sandboxed
		// copy of the app and must not write into the server-wide relay.db.
		require_once __DIR__ . '/WebServer/RelayRoute.php';
		if (Q_WebServer_RelayRoute::owns($path)) {
			if (!empty($parsed['_branchRecord'])) {
				self::sendResponse($client, 404, '{"error":"not found"}', 'application/json');
				return false;
			}
			$response = Q_WebServer_RelayRoute::handle($parsed, self::relayRouteContext($client, $parsed));
			$type = 'application/json';
			$extra = $response['headers'] ?? array();
			foreach ($extra as $hk => $hv) {
				if (strcasecmp($hk, 'Content-Type') === 0) { $type = $hv; unset($extra[$hk]); }
			}
			$extra['_skipErrorPage'] = true;
			self::sendResponse($client, $response['status'], $response['body'], $type, $extra);
			Q_WebServer_RelayRoute::afterResponse($response);
			return false;
		}

		// POST /Q/wake: start a room from outside. Authenticated by the app's own HMAC secret (see
		// Q_WebServer_WakeRoute); the tenant comes from the host the server resolved above.
		if ($path === Q_WebServer_WakeRoute::PATH) {
			$response = Q_WebServer_WakeRoute::handle($parsed,
				Q_WebSocket_Tenant::fromRequest($host, $hostConfig, self::$rootDir, $parsed['_branchRecord'] ?? null),
				self::relayRouteContext($client, $parsed));
			$type = 'application/json';
			$extra = $response['headers'];
			unset($extra['Content-Type']);
			$extra['_skipErrorPage'] = true;
			self::sendResponse($client, $response['status'], $response['body'], $type, $extra);
			return false;
		}

		$__tp['wellknown'] = hrtime(true);
		// 3. Dashboard + Panel + WebSocket + Health (/Q/*)
		if (strpos($path, '/Q/') === 0) {
			if ($path === '/Q/ws') {
				if (Q_Config::get('Q', 'dashboard', null) === false) {
					self::sendResponse($client, 404, 'Not found');
					return false;
				}
				// Authenticate: require panel session token or dashboard token
				$qp = array();
				if (!empty($parsed['query'])) parse_str($parsed['query'], $qp);
				$wsToken = $qp['token'] ?? '';
				$cookieToken = $parsed['cookies']['Q_panel_token'] ?? '';
				$authed = false;
				// Check query token against panel sessions
				if ($wsToken && Q_WebServer_Panel::validateToken($wsToken)) {
					$authed = true;
				}
				// Check cookie against panel sessions
				if (!$authed && $cookieToken && Q_WebServer_Panel::validateToken($cookieToken)) {
					$authed = true;
				}
				// Check against static dashboard token
				$dashToken = Q_Config::get('Q', 'dashboard', 'token', null);
				if ($dashToken !== null && ($wsToken === $dashToken || $cookieToken === $dashToken)) {
					$authed = true;
				}
				// If no password is set yet (first run), allow unauthenticated
				if (!Q_WebServer_Panel::hasPassword()) {
					$authed = true;
				}
				if (!$authed) {
					self::sendResponse($client, 403, 'Forbidden — token required');
					return false;
				}
				$upgraded = Q_WebSocket::upgrade(
					$client, $parsed['headers'], null, 'dashboard'
				);
				return $upgraded; // true = keep open
			}
			// Documentation viewer
			if ($path === '/Q/docs/marked.min.js') {
				$jsPath = self::$serverDir . '/web/js/marked.min.js';
				if (is_file($jsPath)) {
					self::sendResponse($client, 200, file_get_contents($jsPath),
						'application/javascript; charset=utf-8',
						array('Cache-Control' => 'public, max-age=86400'));
					return false;
				}
			}
			if ($path === '/Q/phpinfo') {
				ob_start();
				phpinfo();
				$html = self::phpinfoHtml(ob_get_clean());
				self::sendResponse($client, 200, $html, 'text/html; charset=utf-8');
				return false;
			}
			if ($path === '/Q/docs' || $path === '/Q/docs/') {
				self::sendResponse($client, 200, self::renderDocsViewer(), 'text/html; charset=utf-8');
				return false;
			}
			if (strpos($path, '/Q/docs/raw/') === 0) {
				$docFile = str_replace('..', '', substr($path, strlen('/Q/docs/raw/')));
				$docPath = ($docFile === 'README.md')
					? self::$serverDir . '/README.md'
					: self::$serverDir . '/docs/' . $docFile;
				if (is_file($docPath) && pathinfo($docPath, PATHINFO_EXTENSION) === 'md') {
					self::sendResponse($client, 200, file_get_contents($docPath), 'text/plain; charset=utf-8');
				} else {
					self::sendResponse($client, 404, 'Not found');
				}
				return false;
			}
			if ($path === '/Q/docs/index.json') {
				$docsDir = self::$serverDir . '/docs';
				$files = array();
				if (is_dir($docsDir)) {
					foreach (scandir($docsDir) as $f) {
						if (pathinfo($f, PATHINFO_EXTENSION) === 'md') $files[] = $f;
					}
				}
				self::sendResponse($client, 200,
					json_encode(array('files' => $files, 'hasReadme' => is_file(self::$serverDir . '/README.md'))),
					'application/json');
				return false;
			}
			if ($path === '/Q/health') {
				if (Q_Config::get('Q', 'dashboard', null) === false) {
					self::sendResponse($client, 404, 'Not found');
					return false;
				}
				$stats = Q_WebServer_Dashboard::getStats();
				$result = array('status' => 'ok') + $stats;
				if (class_exists('Q_WebServer_Cluster', false) && Q_WebServer_Cluster::isActive()) {
					$result['cluster'] = Q_WebServer_Cluster::status();
				}
				if (class_exists('Q_WebServer_Boot', false) && Q_WebServer_Boot::$adapter) {
					$result['boot'] = Q_WebServer_Boot::status();
				}
				self::sendResponse($client, 200,
					json_encode($result),
					'application/json');
				return false;
			}
			if ($path === '/Q/metrics') {
				if (class_exists('Q_WebServer_Metrics', false)) {
					self::sendResponse($client, 200,
						Q_WebServer_Metrics::prometheus(),
						'text/plain; version=0.0.4');
				} else {
					self::sendResponse($client, 404, 'Metrics not enabled');
				}
				return false;
			}
			if ($path === '/Q/attestation') {
				$trustFile = __DIR__ . '/WebServer/Trust.php';
				if (is_file($trustFile)) {
					require_once $trustFile;
					self::sendResponse($client, 200,
						json_encode(Q_WebServer_Trust::attestation()),
						'application/json');
				} else {
					self::sendResponse($client, 404, 'Not available');
				}
				return false;
			}
			if (strpos($path, '/Q/sync/') === 0) {
				require_once __DIR__ . '/WebServer/Mesh.php';
				$sa = substr($path, 8);
				$sd = !empty($parsed['body']) ? (json_decode($parsed['body'], true) ?: array()) : array();
				$sq = $parsed['query'] ?? array();
				if (!is_array($sq)) { $qp = array(); parse_str((string) $sq, $qp); $sq = $qp; }
				$sd = array_merge($sd, $sq);
				Q_WebServer_Mesh::init();
				$r = Q_WebServer_Mesh::handleSyncApi($sa, $sd);
				self::sendResponse($client, 200, json_encode($r), 'application/json');
				return false;
			}
			if ($path === '/Q/cluster/join' && $method === 'POST') {
				if (class_exists('Q_WebServer_Cluster', false)) {
					$data = json_decode($parsed['body'] ?? '', true) ?: array();
					Q_WebServer_Cluster::handleJoin($data);
					self::sendResponse($client, 200, '{"ok":true}', 'application/json');
				} else {
					self::sendResponse($client, 404, 'Clustering not active');
				}
				return false;
			}
			if ($path === '/Q/cluster/status') {
				if (class_exists('Q_WebServer_Cluster', false) && Q_WebServer_Cluster::isActive()) {
					self::sendResponse($client, 200,
						json_encode(Q_WebServer_Cluster::status()),
						'application/json');
				} else {
					self::sendResponse($client, 200,
						'{"active":false,"mode":"standalone"}',
						'application/json');
				}
				return false;
			}
			// Panel (control panel + API)
			if ($path === '/Q/api/images/zip' && $method === 'POST') {
				self::handleBulkImageZip($client, $parsed);
				return false;
			}
			$handled = Q_WebServer_Panel::handle($client, $parsed);
			if ($handled) return false;
			// Dashboard (live stats)
			$handled = Q_WebServer_Dashboard::handle($client, $parsed);
			if ($handled) return false;
			// File manager (/Q/files)
			require_once __DIR__ . '/WebServer/Files.php';
			$handled = Q_WebServer_Files::handle($client, $parsed);
			if ($handled) return false;
			// Client-side metrics scripts (must be before catch-all redirect)
			if (strpos($path, '/Q/clientMetrics') === 0
				&& class_exists('Q_WebServer_ClientMetrics', false)
				&& Q_WebServer_ClientMetrics::enabled()
			) {
				$cmEndpoint = Q_WebServer_ClientMetrics::endpoint();
				if ($path === $cmEndpoint && $method === 'POST') {
					$result = Q_WebServer_ClientMetrics::handlePost($parsed);
					self::sendResponse($client, $result['status'],
						$result['body'], $result['headers']['Content-Type'] ?? 'application/json',
						$result['headers'] ?? array());
					return false;
				}
				if (strpos($path, $cmEndpoint . '/') === 0) {
					$filename = basename($path);
					$result = Q_WebServer_ClientMetrics::serveScript($filename);
					if ($result) {
						self::sendResponse($client, $result['status'],
							$result['body'], $result['headers']['Content-Type'] ?? 'application/javascript',
							$result['headers'] ?? array());
						return false;
					}
				}
			}
			// Catch-all: redirect unknown /Q/ routes to the panel.
			// Exception: if the path resolves to a real PHP (or static) file on
			// disk, fall through to the normal file-serving logic below so that
			// an app that places scripts under its own /Q/ directory works as
			// expected. (Regression vs. original HEAD, where unknown /Q/ paths
			// always fell through — the catch-all is a v3.4 panel addition.)
			$_qFsPath = self::resolveStatic($path);
			if (!$_qFsPath) {
				$_qScript = self::$rootDir . ltrim($path, '/');
				if (is_file($_qScript)) $_qFsPath = $_qScript;
			}
			if (!$_qFsPath) {
				self::sendRedirect($client, '/Q/panel');
				return false;
			}
			// Real file found — let it fall through to file/PHP handling below.
			unset($_qFsPath, $_qScript);
		}

		// 2. WebSocket upgrade on any path
		$upgrade = strtolower($parsed['headers']['upgrade'] ?? '');
		if ($upgrade === 'websocket' && $path !== '/Q/ws') {
			$upgraded = Q_WebSocket::upgrade(
				$client, $parsed['headers'],
				function ($sk, $msg) use ($path) {
					Q_WebSocket::dispatchEvent($sk, $msg, $path);
				},
				null, $path,
				// Which app and branch this socket belongs to, from what was resolved above.
				Q_WebSocket_Tenant::fromRequest($host, $hostConfig, self::$rootDir, $parsed['_branchRecord'] ?? null)
			);
			return $upgraded;
		}

		// 3. Blocked paths
		if (self::isBlocked($path)) {
			self::sendResponse($client, 403, self::renderErrorPage(403, $path), 'text/html; charset=utf-8');
			return false;
		}

		// 3. Component cache check (Merkle tree — serves from cached slots)
		if (Q_WebServer_Cache_Components::enabled()) {
			$pageKey = $parsed['path'] . '?' . ($parsed['query'] ?? '');
			$cachedPage = Q_WebServer_Cache_Components::getPage($pageKey);
			if ($cachedPage !== null) {
				self::sendResponse($client, 200, $cachedPage,
					'text/html; charset=utf-8',
					array('X-Cache' => 'HIT-COMPONENTS'));
				return false;
			}
		}

		// 4. Reverse cache check (before forking a worker)
		$cached = Q_WebServer_Cache::get($parsed);
		if ($cached) {
			// Never serve a cached HTML response for a URL that now resolves to a
			// static file on disk.  This prevents stale cache entries (written when
			// the file did not yet exist) from hiding images, JS, CSS, etc. once
			// the file appears.  The re-resolve is cheap because resolveStatic()
			// keeps its own in-memory path cache.
			$_cachedCT = $cached['headers']['Content-Type'] ?? '';
			if (strpos($_cachedCT, 'text/html') !== false) {
				$_cachedFsPath = self::resolveStatic($path);
				if ($_cachedFsPath && is_file($_cachedFsPath)) {
					// Static file is now present — discard the stale HTML cache entry
					Q_WebServer_Cache::purgeByKey(Q_WebServer_Cache::cacheKey($parsed));
					$cached = null;
				} elseif (!$_cachedFsPath) {
					// No file on disk and no matching static path: if the URL carries a
					// known static-file extension (html, js, css …) the cached HTML is a
					// PHP app fallback (the app's home-page) served for a non-existent
					// URL, NOT a valid response. Discard it so the routing logic below
					// can return the correct 404. Without this, repeat visits get the
					// stale home-page from cache forever, and the browser caches it too,
					// turning subsequent conditional requests into 304 instead of 404.
					$_cachedExt = strtolower(pathinfo($path, PATHINFO_EXTENSION));
					if ($_cachedExt && in_array($_cachedExt, self::$allowedExtensions)) {
						Q_WebServer_Cache::purgeByKey(Q_WebServer_Cache::cacheKey($parsed));
						$cached = null;
					}
					unset($_cachedExt);
				}
				unset($_cachedFsPath);
			}
			unset($_cachedCT);
		}
		if ($cached) {
			self::sendResponse($client, $cached['status'],
				$cached['body'], $cached['headers']['Content-Type'] ?? 'text/html',
				$cached['headers']);
			// stale-while-revalidate: dispatch a background worker to refresh
			// the cache while we've already served the stale response.
			if (Q_WebServer_Cache::needsRevalidation($cached)) {
				// The client already got the response. Dispatch a fire-and-forget
				// worker to re-render. We pass a /dev/null client since the output
				// goes to the cache, not the network.
				$devNull = @fopen('/dev/null', 'w');
				if ($devNull && self::$pool) {
					$fsPath = self::resolveStatic($path);
					if ($fsPath && is_file($fsPath)) {
						self::$pool->dispatch($devNull, $parsed, $fsPath);
					} elseif (is_file(self::$rootDir . 'index.php')) {
						self::$pool->dispatch($devNull, $parsed, self::$rootDir . 'index.php');
					} else {
						@fclose($devNull);
					}
				}
			}
			return false;
		}

		$__tp['preResolve'] = hrtime(true);
		$parsed['_tp'] = $__tp; // pass timing to handlePhp
		// 4. Resolve filesystem path
		$fsPath = self::resolveStatic($path);

		$__tp['resolved'] = hrtime(true);
		// 4. Directory handling
		if ($fsPath && is_dir($fsPath)) {
			if (substr($path, -1) !== '/') {
				self::sendRedirect($client, $path . '/');
				return false;
			}
			// Check for index files
			foreach (array('index.html', 'index.php') as $idx) {
				$indexPath = $fsPath . DS . $idx;
				if (is_file($indexPath)) {
					$fsPath = $indexPath;
					break;
				}
			}
			if (is_dir($fsPath)) {
				// Root path with no index → welcome page, unless the root was
				// explicitly made listable. The welcome page used to return
				// unconditionally, which left the listing below unreachable
				// for '/' however it was configured.
				// Branch subdomains skip the welcome page — the branch is already
				// resolved and the site simply has no index file yet.
				if ($path === '/' and !self::isIndexed($path) && empty($parsed['_branch'])) {
					$reason = (self::$currentHostConfig && !empty(self::$currentHostConfig['root'])) ? 'empty' : 'default';
					self::sendResponse($client, 200, self::renderWelcome($parsed, $reason), 'text/html; charset=utf-8');
					return false;
				}
				// Branch subdomain with no index → show a helpful page instead of welcome
				if ($path === '/' && !empty($parsed['_branch'])) {
					$bName = htmlspecialchars($parsed['_branch'], ENT_QUOTES, 'UTF-8');
					self::sendResponse($client, 200, self::renderBranchNoIndex($bName), 'text/html; charset=utf-8',
						array('Cache-Control' => 'no-store'));
					return false;
				}
				// Show directory listing if indexed
				if (self::isIndexed($path)) {
					$html = self::renderDirectoryListing($fsPath, $path);
					self::sendResponse($client, 200, $html, 'text/html; charset=utf-8',
						array('Cache-Control' => 'no-store'));
				} else {
					self::sendResponse($client, 403, self::renderErrorPage(403, $path), 'text/html; charset=utf-8');
				}
				return false;
			}
		}

		// BUG #37: split "script.php/extra/path" into SCRIPT + PATH_INFO, the way
		// nginx's fastcgi_split_path_info does. /action.php/Safebox/workload is
		// not itself a file, so without this it fell through to the clean-URL
		// branch (index.php) and every framework action URL rendered the notFound
		// page instead of dispatching — which broke the whole Node->PHP contract,
		// since Q.Utils.sendToPHP posts to action.php/<Module>/<action>.
		if (!$fsPath || !is_file($fsPath)) {
			$_pi = self::splitPathInfo($path);
			if ($_pi !== null) {
				$parsed['_pathInfo'] = $_pi['pathInfo'];
				return self::handlePhp($client, $parsed, $_pi['scriptPath']);
			}
		}

		// 5. File handling
		// Extension from the RESOLVED file, not the URL. "/" carries no
		// extension, but $fsPath was already resolved to the directory index
		// (.../index.php). Reading $path here sent "/" down the STATIC path,
		// where serveStaticFile() rejects an unlisted extension — so the app's
		// home page returned 403 while "/index.php" served fine.
		$ext = strtolower(pathinfo($fsPath ? $fsPath : $path, PATHINFO_EXTENSION));
		if ($fsPath && is_file($fsPath)) {

			// PHP scripts → worker pool or in-process
			if ($ext === 'php') {
				return self::handlePhp($client, $parsed, $fsPath);
			}

			// SafeScript files: @env server → execute server-side; otherwise serve as source
			if ($ext === 'safe') {
				$source = file_get_contents($fsPath);
				$isServerSide = ($source !== false)
					&& (strpos($source, '@env server') !== false);
				if ($isServerSide) {
					if (!class_exists('Q_WebServer_SafeScript', false)) {
						$__ssFile = __DIR__ . '/WebServer/SafeScript.php';
						if (is_file($__ssFile)) require_once $__ssFile;
						unset($__ssFile);
					}
					if (class_exists('Q_WebServer_SafeScript', false)) {
						try {
							// RFC 9110 §9.3.2: HEAD is semantically identical to GET.
							$__isHead = ($parsed['method'] ?? 'GET') === 'HEAD';
							if ($__isHead) {
								$parsed['method'] = 'GET';
							}
							$response = Q_WebServer_SafeScript::executeForRoute($fsPath, $parsed);
							if ($__isHead) {
								$parsed['method'] = 'HEAD'; // restore
								$response['body'] = '';
							}
							$__respH = $response['headers'];
							$__ct = $__respH['Content-Type'] ?? 'application/json';
							unset($__respH['Content-Type']);
							return self::sendResponse(
								$client,
								$response['status'],
								$response['body'],
								$__ct,
								$__respH
							);
						} catch (\Throwable $e) {
							$msg = json_encode(array('error' => $e->getMessage()));
							return self::sendResponse($client, 500, $msg, 'application/json');
						}
					}
				}
				// @env browser or no @env — fall through to static serving below
			}

			// Static file
			if ($method === 'GET' || $method === 'HEAD') {
				// Image resize/convert: ?w=300 or ?w=300&h=200
				if (in_array($ext, array('png','jpg','jpeg','gif','webp','bmp','avif'))
					&& !empty($parsed['query'])
				) {
					$imgResponse = Q_WebServer_Image::handle($fsPath, $path, $parsed);
					if ($imgResponse) {
						Q_WebServer_Headers::processResponse($client, $imgResponse, $parsed['headers']);
						return false;
					}
				}
				self::serveStaticFile($client, $fsPath, $method, $parsed['headers'], !empty($parsed['_keepAlive']));
				return false;
			}
		}

		// Image format conversion: /photo.webp when only /photo.png exists
		$imgExts = array('webp', 'avif', 'jpg', 'jpeg', 'png', 'gif');
		if (in_array($ext, $imgExts) && ($method === 'GET' || $method === 'HEAD')) {
			$imgResponse = Q_WebServer_Image::handle(null, $path, $parsed);
			if ($imgResponse) {
				Q_WebServer_Headers::processResponse($client, $imgResponse, $parsed['headers']);
				return false;
			}
		}

		// 6. Route dispatch — if Q.routes configured, match URL to handler
		//    Q_Uri caches compiled patterns and path→URI results in memory.
		// Q_WebServer_Router picks whichever Q_Uri entry point exists: our
		// fromPath() standalone, the Platform's from() in --app mode. Both read
		// the same Q/routes table, so the webserver's cases behave identically.
		$uri = Q_WebServer_Router::resolve($path);
		if ($uri) {
			return self::handleRoute($client, $parsed, $uri);
		}

		// 7. Clean URL → route through index.php (if exists)
		$indexPhp = self::$rootDir . 'index.php';
		if (is_file($indexPhp)) {
			// A URL whose extension is a known static-file type (html, js, css …)
			// but whose file is absent from disk is a 404, not an SPA/clean-URL route.
			// Routing it to index.php causes the PHP app to serve its home-page instead,
			// which the browser then caches and re-fetches as 304 Not Modified on repeat
			// visits rather than the correct 404 Not Found. The MIME type also becomes
			// wrong because the cached home-page is reused with its original content-type.
			if ($ext && in_array($ext, self::$allowedExtensions)) {
				self::sendResponse($client, 404, self::render404($path), 'text/html; charset=utf-8');
				return false;
			}
			return self::handlePhp($client, $parsed, $indexPhp);
		}

		// 8. Configurable fallback (SPA routing, custom 404 page, etc.)
		//    Q.webserver.fallback can be:
		//    - string: path to a static file relative to web/ (e.g. "index.html")
		//    - object with "handler": event name to dispatch via Q::event()
		//    - object with "file": static file + auto-detect Content-Type
		static $fallback = null;
		if ($fallback === null) $fallback = Q_Config::get('Q', 'webserver', 'fallback', null);
		if ($fallback !== null) {
			if (is_string($fallback)) {
				// Static file (SPA catch-all: serve index.html for all routes)
				$fbPath = self::$rootDir . str_replace('/', DS, $fallback);
				if (is_file($fbPath)) {
					self::serveStaticFile($client, $fbPath, $method, $parsed['headers'], !empty($parsed['_keepAlive']));
					return false;
				}
			} elseif (is_array($fallback)) {
				if (!empty($fallback['handler'])) {
					// Route to a handler — build a synthetic Q_Uri
					$uri = Q_Uri::from(array(
						'module' => dirname($fallback['handler']),
						'action' => basename($fallback['handler']),
						'_originalPath' => $path,
					));
					if ($uri) {
						return self::handleRoute($client, $parsed, $uri);
					}
				} elseif (!empty($fallback['file'])) {
					$fbPath = self::$rootDir . str_replace('/', DS, $fallback['file']);
					if (is_file($fbPath)) {
						self::serveStaticFile($client, $fbPath, $method, $parsed['headers'], !empty($parsed['_keepAlive']));
					return false;
					}
				}
			}
		}

		// 9. Not found
		self::sendResponse($client, 404, self::render404($path), 'text/html; charset=utf-8');
		return false;
	}

	/**
	 * Handle a routed request via Q::event() dispatch pipeline.
	 * Fires the same events as Qbix Platform's Q_Dispatcher:
	 *   {module}/{action}/validate → validate input
	 *   {module}/{action}/{method} → handle GET/POST/PUT/DELETE
	 *   {module}/{action}/response → render response
	 *
	 * @method handleRoute
	 * @static
	 * @private
	 * @param {resource} $client
	 * @param {array} $parsed
	 * @param {Q_Uri} $uri
	 * @return {boolean}
	 */
	private static function handleRoute($client, $parsed, $uri)
	{
		$module = $uri->module;
		$action = $uri->action;
		$routed = $uri->toArray();
		$method = $parsed['method']; // GET, POST, PUT, DELETE (case-sensitive per RFC 9110 §9.1)
		$methodLower = strtolower($method); // for handler file lookup (handlers/module/action/get.php)

		// Set up superglobals
		$parsed['_scriptPath'] = ''; // no script — handler-based
		$saved = array($_SERVER, $_GET, $_POST, $_REQUEST, $_COOKIE);		$_SERVER['REQUEST_METHOD'] = $parsed['method'];
		$_SERVER['REQUEST_URI'] = $parsed['uri'];
		$_SERVER['QUERY_STRING'] = $parsed['query'];
		$_SERVER['SERVER_NAME'] = explode(':', $parsed['headers']['host'] ?? 'localhost')[0];
		$_hostPort = explode(':', $parsed['headers']['host'] ?? 'localhost');
		$_SERVER['SERVER_PORT'] = isset($_hostPort[1]) ? $_hostPort[1] : '80';
		$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
		$_SERVER['SERVER_SOFTWARE'] = 'QbixServer/' . QBIX_SERVER_VERSION;
		$_SERVER['DOCUMENT_ROOT'] = rtrim(self::$rootDir, DS);
		$_SERVER['REMOTE_ADDR'] = $parsed['_remoteAddr'] ?? '127.0.0.1';
		$_SERVER['REQUEST_TIME'] = time();
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
		foreach ($parsed['headers'] as $k => $v) {
			$_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
		}
		// Populate getallheaders() with original-case names and raw values
		if (class_exists('Q_WebServer_GetAllHeaders', false)) {
			Q_WebServer_GetAllHeaders::set(
				$parsed['headers'],
				$parsed['rawHeaders'] ?? array()
			);
		}

		$_GET = $_POST = $_REQUEST = $_FILES = array();
		if ($parsed['query']) parse_str($parsed['query'], $_GET);
		$ct = strtolower($parsed['headers']['content-type'] ?? '');
		$rawBody = $parsed['body'] ?? '';
		if (strpos($ct, 'application/x-www-form-urlencoded') !== false) {
			parse_str($rawBody, $_POST);
		} elseif (strpos($ct, 'application/json') !== false) {
			$_POST = json_decode($rawBody, true) ?: array();
		} elseif (strpos($ct, 'multipart/form-data') !== false) {
			$origCt = $parsed['headers']['content-type'] ?? $_SERVER['CONTENT_TYPE'] ?? '';
			self::parseMultipart($origCt, $rawBody, $_POST, $_FILES);
		}
		$_REQUEST = array_merge($_GET, $_POST);

		// Make raw body available via Q_Request::input() and php://input
		Q_WebServer_State::setInput($rawBody);
		if (class_exists('Q_Request', false)) {
			if (property_exists('Q_Request', 'input')) Q_Request::$input = $rawBody;
		}

		// If pcntl available, fork to isolate
		if (Q_WebServer_Fork::available()) {
			$pid = Q_WebServer_Fork::fork();
			if ($pid === 0) {
				// ── CHILD: run dispatch pipeline ──
				// Apply per-app sandbox before any app code runs
				if (class_exists('Q_WebServer_Sandbox', false) && self::$currentHostConfig) {
					Q_WebServer_Sandbox::apply(self::$currentHostConfig, rtrim(self::$rootDir, DS));
				}
				while (ob_get_level()) ob_end_clean();
				ob_start();
				$status = 200;
				$headers = array();

				try {
					// 1. Validate
					Q::event("$module/$action/validate", $routed, false, true);

					// 2. Method handler (get, post, put, delete)
					if (Q::canHandle("$module/$action/$methodLower")) {
						Q::event("$module/$action/$methodLower", $routed);
					} elseif ($method !== 'GET') {
						$status = 405;
						echo 'Method Not Allowed';
					}

					// 3. Response
					Q::event("$module/$action/response", $routed, false, true);

			$headers = Q_WebServer::getResponseHeaders();
					$code = http_response_code();
					if ($code && $code !== 200) $status = $code;
					if (Q_WebServer::responseCode() !== 200) $status = Q_WebServer::responseCode();
				} catch (\Throwable $e) {
					$status = 500;
					ob_clean();
					echo json_encode(array('error' => $e->getMessage()));
					$headers['Content-Type'] = 'application/json';
				}

				$body = ob_get_clean();
				$_method = $parsed['method'] ?? 'GET';
				$response = compact('status', 'body', 'headers', '_method');
				Q_WebServer_Headers::processResponse($client, $response, $parsed['headers']);
				@fclose($client);
				exit($status >= 500 ? 1 : 0);
			} elseif ($pid > 0) {
				@fclose($client);
				$key = (int) $client;
				if (isset(self::$clientWatchers[$key])) {
					Q_Evented::cancel(self::$clientWatchers[$key]);
				}
				unset(self::$clientWatchers[$key], self::$clients[$key], self::$buffers[$key]);
				self::$workerPids[$pid] = array(
					'time' => microtime(true),
					'method' => $parsed['method'],
					'uri' => $parsed['uri'],
					'clientIp' => $parsed['clientIp'] ?? ($parsed['_remoteAddr'] ?? ''),
					'userAgent' => $parsed['headers']['user-agent'] ?? '',
					'cookies' => $parsed['cookies'] ?? array(),
				);
				Q_WebServer_Fork::waitpid($pid, $st, 1);
				self::$lastStatus = -1; // -1 = delegated to child, don't record in parent
				list($_SERVER, $_GET, $_POST, $_REQUEST, $_COOKIE) = $saved;
				return false;
			}
			// Fork failed — fall through to in-process
		}

		// EMERGENCY in-process fallback -- reached only when fork() itself failed
		// (EAGAIN/ENOMEM). This is the ONE path where a process serves more than
		// one request, so it must explicitly discard the previous request's
		// captured state. Everything else relies on per-request processes.
		// See requireIsolation(): we never get here without pcntl or php-cgi.
		if (class_exists('Q_Response', false)
		and method_exists('Q_Response', 'clear')) {
			Q_WebServer_State::clear();
		}
		if (class_exists('Q_Sapi', false)) {
			Q_Sapi::$captured = null;
			Q_Sapi::$delivered = false;
			Q_Sapi::$entered = false;
		}
		@error_log('Q_WebServer: fork failed, serving in-process (state cleared)');

		while (ob_get_level()) ob_end_clean();
		header_remove();
		http_response_code(200);
		ob_start();
		$status = 200;
		$headers = array();

		try {
			Q::event("$module/$action/validate", $routed, false, true);
			if (Q::canHandle("$module/$action/$methodLower")) {
				Q::event("$module/$action/$methodLower", $routed);
			} elseif ($method !== 'GET') {
				$status = 405;
				echo 'Method Not Allowed';
			}
			Q::event("$module/$action/response", $routed, false, true);
			$headers = Q_WebServer::getResponseHeaders();
			$code = http_response_code();
			if ($code && $code !== 200) $status = $code;
			if (Q_WebServer::responseCode() !== 200) $status = Q_WebServer::responseCode();
		} catch (\Throwable $e) {
			$status = 500;
			ob_clean();
			echo json_encode(array('error' => $e->getMessage()));
			$headers['Content-Type'] = 'application/json';
		}

		$body = ob_get_clean();
		header_remove();
		require_once __DIR__ . '/WebServer/State.php';
		Q_WebServer_State::resetSession();
		list($_SERVER, $_GET, $_POST, $_REQUEST, $_COOKIE) = $saved;

		$_method = $parsed['method'] ?? 'GET';
		$response = compact('status', 'body', 'headers', '_method');
		Q_WebServer_Headers::processResponse($client, $response, $parsed['headers']);
		self::$lastStatus = $status;
		Q_WebServer_Cache::put($parsed, $response);
		return false;
	}

	/**
	 * Route a .php script to the worker pool or dispatch in-process.
	 * @return {boolean} false (connection closes after response)
	 */
	private static function handlePhp($client, $parsed, $scriptPath)
	{
		// ── Code verification allowlist check ──
		// If CodeVerifier is active, only execute PHP files that were
		// present when the folder hash was computed and verified.
		if (class_exists('Q_WebServer_CodeVerifier', false)
			&& Q_WebServer_CodeVerifier::isActive()
		) {
			$realScript = realpath($scriptPath);
			if ($realScript !== false && !Q_WebServer_CodeVerifier::isAllowed($realScript)) {
				$uri = $parsed['path'] ?? $scriptPath;
				fwrite(STDERR, "[CodeVerifier] BLOCKED: {$uri} → {$realScript} "
					. "not in signed code set\n");
				self::respond($client, 403, "Forbidden: script not in verified code set");
				return false;
			}
		}

		// Timing profile from handleRequest
		if (isset($parsed['_tp'])) {
			$tp = $parsed['_tp'];
			$s = $tp['start'];
			$parts = array();
			$prev = $s;
			foreach (array('vhost','assets','wellknown','preResolve','resolved') as $k) {
				if (isset($tp[$k])) {
					$parts[] = sprintf("%s=%.3fms", $k, ($tp[$k] - $prev) / 1e6);
					$prev = $tp[$k];
				}
			}
			$parts[] = sprintf("toHandlePhp=%.3fms", (hrtime(true) - $prev) / 1e6);
			$parts[] = sprintf("TOTAL=%.3fms", (hrtime(true) - $s) / 1e6);
			fwrite(STDERR, "  PROFILE handleRequest: " . implode(' | ', $parts) . "\n");
		}
		// ── CGI carveout: check if this script should use php-cgi ──
		// Scripts matching Q.webserver.cgi.patterns run via php-cgi subprocess
		// where native header(), setcookie(), headers_list() all work.
		// Use for legacy/third-party code (WordPress, etc.) that calls header() directly.
		static $cgiPatterns = null;
		static $cgiBinary = null;
		if ($cgiPatterns === null) {
			// Item 2: without pcntl there is no fork, so per-request process
			// isolation can only come from php-cgi. Default to routing ALL php
			// through it there; `patterns` then means "exceptions". With pcntl
			// available the carveout stays opt-in.
			$_cgiDefault = Q_WebServer_Fork::available() ? array() : array('*');
			$cgiPatterns = Q_Config::get('Q', 'webserver', 'cgi', 'patterns', $_cgiDefault);
			$cgiBinary = Q_Config::get('Q', 'webserver', 'cgi', 'binary', null);
			if (!$cgiBinary) {
				// Auto-detect php-cgi
				foreach (array('php-cgi', 'php-cgi8.3', 'php-cgi8.2', 'php-cgi8.1') as $bin) {
					$whichCmd = PHP_OS_FAMILY === 'Windows' ? 'where' : 'which';
					$nullDev = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
					$path = trim(shell_exec("$whichCmd $bin 2>$nullDev") ?? '');
					if ($path) {
						$path = explode("\n", $path)[0]; // Windows 'where' may return multiple lines
						if (is_file($path)) { $cgiBinary = trim($path); break; }
					}
				}
			}
		}
		if (!empty($cgiPatterns) && $cgiBinary) {
			$relPath = '/' . ltrim(str_replace(DS, '/', substr($scriptPath, strlen(self::$rootDir))), '/');
			foreach ($cgiPatterns as $pattern) {
				if (@preg_match(self::ensureRegex($pattern), $relPath)) {
					return self::handlePhpCgi($client, $parsed, $scriptPath, $cgiBinary);
				}
			}
		}

		if (self::$pool) {
			self::$lastStatus = 200;
			$__tp2 = hrtime(true);
			// Booted framework workers first; they decline requests they
			// cannot serve from booted state, which then go to the pool.
			if (!(class_exists('Q_WebServer_Boot', false)
				&& Q_WebServer_Boot::tryDispatch($client, $parsed, $scriptPath))
			) {
				self::$pool->dispatch($client, $parsed, $scriptPath);
			}
			$__tp3 = hrtime(true);
			fwrite(STDERR, sprintf("  TIMING dispatch: %.3fms (pre-dispatch handlePhp: %.3fms)\n",
				($__tp3 - $__tp2) / 1e6,
				($__tp2 - ($__tp['start'] ?? $__tp2)) / 1e6
			));
			$key = (int) $client;
			if (isset(self::$clientWatchers[$key])) {
				Q_Evented::cancel(self::$clientWatchers[$key]);
			}
			unset(self::$clientWatchers[$key], self::$clients[$key],
				self::$buffers[$key], self::$clientState[$key]);
			return false;
		}

		// No pool — fork a single child if pcntl is available.
		// This protects the server from exit()/die() in scripts
		// and prevents blocking the event loop during PHP execution.
		if (Q_WebServer_Fork::available()) {
			$pid = Q_WebServer_Fork::fork();
			if ($pid === -1) {
				// Fork failed — fall through to in-process execution
			} elseif ($pid === 0) {
				// ── CHILD: handle request, write response to client, exit ──
				// Apply per-app sandbox before any app code runs
				if (class_exists('Q_WebServer_Sandbox', false) && self::$currentHostConfig) {
					Q_WebServer_Sandbox::apply(self::$currentHostConfig, rtrim(self::$rootDir, DS));
				}
				$parsed['_scriptPath'] = $scriptPath;
				$parsed['_client'] = $client; // for SSE/streaming in dispatchToQ

				// Populate getallheaders() for PHP scripts
				if (class_exists('Q_WebServer_GetAllHeaders', false)) {
					Q_WebServer_GetAllHeaders::set(
						$parsed['headers'],
						$parsed['rawHeaders'] ?? array()
					);
				}

				// A script calling exit()/die() unwinds straight past
				// dispatchToQ()'s return, so processResponse() below never ran
				// and the client received ZERO bytes -- while the access log
				// still said 200, because the parent had already assumed
				// success. Register the emit as a shutdown function so it
				// happens on every termination path: normal return, exit(),
				// uncaught exception and fatal error.
				$emitted = false;
				$emit = function ($response) use (&$emitted, $client, $parsed) {
					if ($emitted) return;      // exactly once
					$emitted = true;
					// If streaming already sent headers, just terminate and close
					if (Q_WebServer_State::isStreaming()
						&& !empty($parsed['_streamingSent'])) {
						self::writeAll($client, "0\r\n\r\n"); // chunked terminator
						@fclose($client);
						return;
					}
					// Forked child always closes — can't reuse connection across processes
					$parsed['headers']['_keepAlive'] = false;
					Q_WebServer_Headers::processResponse($client, $response, $parsed['headers']);
					@fclose($client);
				};
				register_shutdown_function(function () use ($emit) {
					// Reached only when dispatchToQ() did NOT return normally --
					// the Platform's exception handler echoes and then exits.
					// Read with ob_get_contents(): dispatchToQ() uses a
					// NON-REMOVABLE buffer, on which ob_get_clean() fails.
					$body = '';
					if (ob_get_level() > 0) {
						$body = (string) ob_get_contents();
					}
					while (@ob_end_clean()) { /* drop what we can */ }
					if ($body === '') {
						$body = Q_WebServer::$_capturedOutput;
					}
					Q_WebServer::$_capturedOutput = '';
					$status = Q_WebServer::responseCode();
					// Same recovery as dispatchToQ(): the Platform's exception
					// handler echoes the error page and then exits, so we never
					// reach the normal status resolution. The code lives on the
					// exception objects, not in http_response_code().
					if ((!$status or $status === 200)
					and class_exists('Q_Response', false)
					and method_exists('Q_Response', 'getErrors')) {
						try {
							foreach ((array) Q_Response::getErrors() as $err) {
								if (is_object($err) and !empty($err->httpResponseCode)) {
									$status = (int) $err->httpResponseCode;
									break;
								}
							}
						} catch (\Throwable $e) { /* non-fatal */ }
					}
					$err = error_get_last();
					if ($err && in_array($err['type'],
						array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
						$status = 500;
					}
					$emit(array(
						'status'  => $status ?: 200,
						'body'    => $body,
						'headers' => Q_WebServer::getResponseHeaders(),
					));
				});

				$response = self::dispatchToQ($parsed);
				$emit($response);
				exit(0);
			} else {
				// ── PARENT: close client socket (child owns it now), reap later ──
				@fclose($client);
				$key = (int) $client;
				if (isset(self::$clientWatchers[$key])) {
					Q_Evented::cancel(self::$clientWatchers[$key]);
				}
				unset(self::$clientWatchers[$key], self::$clients[$key], self::$buffers[$key]);
				self::$workerPids[$pid] = array(
					'time' => microtime(true),
					'method' => $parsed['method'] ?? 'GET',
					'uri' => $parsed['uri'] ?? '/',
					'clientIp' => $parsed['clientIp'] ?? ($parsed['_remoteAddr'] ?? ''),
					'userAgent' => $parsed['headers']['user-agent'] ?? '',
					'cookies' => $parsed['cookies'] ?? array(),
				);
				// Non-blocking reap — don't wait for child
				Q_WebServer_Fork::waitpid($pid, $st, 1);
				self::$lastStatus = 200;
				return false;
			}
		}

		// Fallback: use proc_open to run PHP in a subprocess (Windows,
		// or fork failed). Safe against exit()/die() — the subprocess
		// dies, not the server. Slower than fork (no shared classes)
		// but still provides isolation.
		return self::handlePhpSubprocess($client, $parsed, $scriptPath);
	}

	/**
	 * Execute a PHP script in a subprocess via proc_open.
	 * Used on Windows (no pcntl_fork) or as fallback when fork fails.
	 * The subprocess gets request data via stdin, returns response via stdout.
	 * @method handlePhpSubprocess
	 * @static
	 * @private
	 */
	private static function handlePhpSubprocess($client, $parsed, $scriptPath)
	{
		// Build a small inline PHP worker that:
		// 1. Reads request JSON from stdin
		// 2. Sets up superglobals
		// 3. Loads Q.php for autoloader/events
		// 4. Includes the target script
		// 5. Writes response JSON to stdout
		$qFile = dirname(__FILE__) . DS . 'Q.php';
		$workerCode = <<<'WORKER'
<?php
$json = '';
while (!feof(STDIN)) { $c = fread(STDIN, 65536); if ($c === false || $c === '') break; $json .= $c; }
$req = json_decode($json, true);
if (!$req) { echo json_encode(['status'=>500,'body'=>'Bad request','headers'=>[]]); exit; }
if (isset($req['qFile']) && file_exists($req['qFile'])) {
    require_once $req['qFile'];
    if (isset($req['projectRoot']) && method_exists('Q', 'init')) Q::init($req['projectRoot']);
}
$_SERVER['REQUEST_METHOD'] = $req['method'] ?? 'GET';
$_SERVER['REQUEST_URI'] = $req['uri'] ?? '/';
$_SERVER['QUERY_STRING'] = $req['query'] ?? '';
$_SERVER['SCRIPT_FILENAME'] = $req['scriptPath'] ?? '';
$_SERVER['SCRIPT_NAME'] = '/' . basename($req['scriptPath'] ?? 'index.php');
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
$_SERVER['PATH_TRANSLATED'] = $req['scriptPath'] ?? '';
$_SERVER['DOCUMENT_ROOT'] = $req['documentRoot'] ?? '';
$_SERVER['DOCUMENT_URI'] = $_SERVER['SCRIPT_NAME'];
$_SERVER['SERVER_NAME'] = $req['serverName'] ?? 'localhost';
$_SERVER['SERVER_PORT'] = $req['serverPort'] ?? '8080';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['SERVER_SOFTWARE'] = 'QbixServer/' . QBIX_SERVER_VERSION;
$_SERVER['GATEWAY_INTERFACE'] = 'CGI/1.1';
$_SERVER['REDIRECT_STATUS'] = 200;
$_SERVER['REMOTE_ADDR'] = $req['remoteAddr'] ?? '127.0.0.1';
$_SERVER['REMOTE_PORT'] = $req['remotePort'] ?? 0;
$_SERVER['REQUEST_TIME'] = time();
$_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
$_SERVER['REQUEST_SCHEME'] = ($req['https'] ?? false) ? 'https' : 'http';
$_SERVER['HTTPS'] = ($req['https'] ?? false) ? 'on' : '';
foreach ($req['headers'] ?? [] as $k=>$v) $_SERVER['HTTP_'.strtoupper(str_replace('-','_',$k))] = $v;
if (isset($req['headers']['content-type'])) $_SERVER['CONTENT_TYPE'] = $req['headers']['content-type'];
if (isset($req['headers']['content-length'])) $_SERVER['CONTENT_LENGTH'] = $req['headers']['content-length'];
// Populate getallheaders() for PHP scripts
if (!class_exists('Q_WebServer_GetAllHeaders', false)) {
	$_gah = __DIR__ . '/WebServer/GetAllHeaders.php';
	if (is_file($_gah)) require_once $_gah;
}
if (class_exists('Q_WebServer_GetAllHeaders', false)) {
	Q_WebServer_GetAllHeaders::register();
	Q_WebServer_GetAllHeaders::set($req['headers'] ?? [], $req['rawHeaders'] ?? []);
}
// Parse cookies
$_COOKIE = [];
$ck = $req['headers']['cookie'] ?? '';
if ($ck) { foreach (explode(';',$ck) as $p) { $p=trim($p); if(!$p)continue; $e=strpos($p,'='); if($e===false)continue; $_COOKIE[urldecode(trim(substr($p,0,$e)))]=urldecode(trim(substr($p,$e+1))); } }
// Parse Basic auth
$auth = $req['headers']['authorization'] ?? '';
if (stripos($auth,'Basic ')===0) { $d=base64_decode(substr($auth,6)); if($d&&strpos($d,':')!==false) { [$u,$pw]=explode(':',$d,2); $_SERVER['PHP_AUTH_USER']=$u; $_SERVER['PHP_AUTH_PW']=$pw; $_SERVER['AUTH_TYPE']='Basic'; } }
$_GET = $_POST = $_REQUEST = $_FILES = [];
if (!empty($req['query'])) parse_str($req['query'], $_GET);
$ct = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
$raw = $req['body'] ?? '';
if (strpos($ct,'application/x-www-form-urlencoded') !== false) parse_str($raw, $_POST);
elseif (strpos($ct,'application/json') !== false) $_POST = json_decode($raw, true) ?: [];
elseif (strpos($ct,'multipart/form-data') !== false) { $oct=$req['headers']['content-type']??''; Q_WebServer::parseMultipart($oct, $raw, $_POST, $_FILES); }
$_REQUEST = array_merge($_COOKIE, $_GET, $_POST);
if (class_exists('Q_Request',false)) Q_WebServer_State::setInput($raw);
ob_start(); $status = 200; $headers = [];
try {
    if (is_file($req['scriptPath'])) include $req['scriptPath']; else { $status = 404; echo 'Not Found'; }
			$headers = Q_WebServer::getResponseHeaders();
    $code = http_response_code(); if (Q_WebServer::responseCode() !== 200) $status = Q_WebServer::responseCode(); if ($code) $status = $code;
} catch (Throwable $e) { $status = 500; ob_clean(); echo $e->getMessage(); $headers['Content-Type']='text/plain'; }
$body = ob_get_clean();
echo json_encode(array('status'=>$status,'headers'=>$headers,'body_b64'=>base64_encode($body)), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
WORKER;

		// Write worker code to a temp file (reuse across requests)
		static $workerFile = null;
		if (!$workerFile || !file_exists($workerFile)) {
			$workerFile = tempnam(sys_get_temp_dir(), 'qbix_worker_');
			file_put_contents($workerFile, $workerCode);
			$serverPid = getmypid();
			register_shutdown_function(function () use (&$workerFile, $serverPid) {
				if (getmypid() !== $serverPid) return; // inherited by forks
				@unlink($workerFile);
				Q_WebServer::cleanupUploadFiles();
			});
		}

		// Build request payload
		$host = $parsed['headers']['host'] ?? 'localhost';
		$payload = json_encode(array(
			'method'      => $parsed['method'],
			'uri'         => $parsed['uri'],
			'query'       => $parsed['query'],
			'headers'     => $parsed['headers'],
			'body'        => $parsed['body'] ?? '',
			'scriptPath'  => $scriptPath,
			'documentRoot'=> rtrim(self::$rootDir, DS),
			'serverName'  => explode(':', $host)[0],
			'serverPort'  => (string) self::$port,
			'remoteAddr'  => $parsed['_remoteAddr'] ?? '127.0.0.1',
			'remotePort'  => $parsed['_remotePort'] ?? 0,
			'https'       => !empty(self::$tlsSocket),
			'qFile'       => $qFile,
			'projectRoot' => dirname(rtrim(self::$rootDir, DS)),
		), JSON_UNESCAPED_SLASHES);

		// Launch subprocess
		$descriptors = array(
			0 => array('pipe', 'r'), // stdin
			1 => array('pipe', 'w'), // stdout
			2 => array('pipe', 'w'), // stderr
		);

		$phpBin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
		// Apply sandbox restrictions via PHP -d flags for subprocess isolation
		$sandboxFlags = '';
		if (class_exists('Q_WebServer_Sandbox', false) && self::$currentHostConfig) {
			$sandboxFlags = Q_WebServer_Sandbox::subprocessFlags(
				self::$currentHostConfig, rtrim(self::$rootDir, DS)
			);
		}
		$process = proc_open($phpBin . $sandboxFlags . ' ' . escapeshellarg($workerFile), $descriptors, $pipes);

		if (!is_resource($process)) {
			// proc_open failed — last resort, run in-process
			$parsed['_scriptPath'] = $scriptPath;
			$response = self::dispatchToQ($parsed);
			Q_WebServer_Headers::processResponse($client, $response, $parsed['headers']);
			self::$lastStatus = $response['status'] ?? 200;
			return false;
		}

		// Send request data to child's stdin
		fwrite($pipes[0], $payload);
		fclose($pipes[0]);

		// Read response from child's stdout
		$stdout = '';
		while (!feof($pipes[1])) {
			$chunk = fread($pipes[1], 65536);
			if ($chunk === false || $chunk === '') break;
			$stdout .= $chunk;
		}
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);

		// Parse response
		$response = json_decode($stdout, true);
		if (!$response) {
			$response = array(
				'status' => 502,
				'body' => 'Worker subprocess failed',
				'headers' => array('Content-Type' => 'text/plain'),
			);
		}
		// Decode base64-encoded body from wire protocol
		if (array_key_exists('body_b64', $response)) {
			$response['body'] = base64_decode($response['body_b64']);
			unset($response['body_b64']);
		}

		Q_WebServer_Headers::processResponse($client, $response, $parsed['headers']);
		self::$lastStatus = $response['status'] ?? 200;
		Q_WebServer_Cache::put($parsed, $response);
		return false;
	}

	/**
	 * Execute a PHP script via php-cgi binary for full header() compatibility.
	 * Used for legacy/third-party code (WordPress, Laravel, etc.) that calls
	 * header() and setcookie() directly. The php-cgi binary outputs real HTTP
	 * headers followed by the body — we parse and forward them.
	 *
	 * Slower than fork mode (no preload benefit) but 100% compatible.
	 *
	 * @method handlePhpCgi
	 * @static
	 * @private
	 */
	private static function handlePhpCgi($client, $parsed, $scriptPath, $cgiBinary)
	{
		$host = $parsed['headers']['host'] ?? 'localhost';
		$hostParts = explode(':', $host);
		$isHttps = !empty(self::$tlsSocket);
		$fwdProto = strtolower($parsed['headers']['x-forwarded-proto'] ?? '');
		if ($fwdProto === 'https') $isHttps = true;
		$cfVisitor = $parsed['headers']['cf-visitor'] ?? '';
		if (strpos($cfVisitor, '"https"') !== false) $isHttps = true;

		// Compute SCRIPT_NAME and PATH_INFO (frameworks need correct PATH_INFO)
		// Issue #14: realpath-normalise both sides to prevent segment loss.
		$requestPath = parse_url($parsed['uri'], PHP_URL_PATH) ?: '/';
		$docRoot = rtrim(realpath(self::$rootDir) ?: self::$rootDir, DS);
		$scriptReal = realpath($scriptPath) ?: $scriptPath;
		if (strncmp($scriptReal, $docRoot, strlen($docRoot)) === 0) {
			$scriptRel = '/' . ltrim(str_replace(DS, '/', substr($scriptReal, strlen($docRoot))), '/');
		} else {
			$scriptRel = $requestPath;
		}
		$pathInfo = '';
		if (strlen($requestPath) > strlen($scriptRel)) {
			$pathInfo = substr($requestPath, strlen($scriptRel));
		}

		// Build CGI environment variables — full set matching nginx fastcgi_params
		$env = array(
			'REDIRECT_STATUS'    => '200',
			'GATEWAY_INTERFACE'  => 'CGI/1.1',
			'SERVER_SOFTWARE'    => 'QbixServer/' . (defined('QBIX_SERVER_VERSION') ? QBIX_SERVER_VERSION : '1.0'),
			'SERVER_PROTOCOL'    => 'HTTP/' . ($parsed['httpVersion'] ?? '1.1'),
			'SERVER_NAME'        => $hostParts[0],
			'SERVER_PORT'        => isset($hostParts[1]) ? $hostParts[1] : '80',
			'SERVER_ADDR'        => self::$host === '0.0.0.0' ? '127.0.0.1' : self::$host,
			'REQUEST_METHOD'     => $parsed['method'],
			'REQUEST_URI'        => $parsed['uri'],
			'QUERY_STRING'       => $parsed['query'],
			'SCRIPT_FILENAME'    => $scriptPath,
			'SCRIPT_NAME'        => $scriptRel,
			'PHP_SELF'           => $scriptRel . $pathInfo,
			'PATH_INFO'          => $pathInfo,
			'PATH_TRANSLATED'    => $pathInfo ? $docRoot . $pathInfo : '',
			'DOCUMENT_ROOT'      => $docRoot,
			'DOCUMENT_URI'       => $scriptRel,
			'REMOTE_ADDR'        => $parsed['_remoteAddr'] ?? '127.0.0.1',
			'REMOTE_PORT'        => (string) ($parsed['_remotePort'] ?? 0),
			'REQUEST_SCHEME'     => $isHttps ? 'https' : 'http',
			'HTTPS'              => $isHttps ? 'on' : '',
			'REQUEST_TIME'       => (string) time(),
			'REQUEST_TIME_FLOAT' => (string) microtime(true),
		);

		// Forward ALL request headers as HTTP_* env vars
		foreach ($parsed['headers'] as $k => $v) {
			$envKey = 'HTTP_' . strtoupper(str_replace('-', '_', $k));
			$env[$envKey] = $v;
		}
		// Content-Type and Content-Length are special (no HTTP_ prefix per CGI spec)
		if (isset($parsed['headers']['content-type'])) {
			$env['CONTENT_TYPE'] = $parsed['headers']['content-type'];
		}
		if (isset($parsed['headers']['content-length'])) {
			$env['CONTENT_LENGTH'] = $parsed['headers']['content-length'];
		}
		// Basic auth
		$auth = $parsed['headers']['authorization'] ?? '';
		if (stripos($auth, 'Basic ') === 0) {
			$decoded = base64_decode(substr($auth, 6));
			if ($decoded && strpos($decoded, ':') !== false) {
				list($user, $pass) = explode(':', $decoded, 2);
				$env['PHP_AUTH_USER'] = $user;
				$env['PHP_AUTH_PW'] = $pass;
				$env['AUTH_TYPE'] = 'Basic';
			}
		}
		// Inherit essential system env vars
		foreach (array('PATH', 'HOME', 'TEMP', 'TMP', 'TMPDIR', 'SYSTEMROOT') as $sysVar) {
			if (isset($_ENV[$sysVar])) $env[$sysVar] = $_ENV[$sysVar];
			elseif (($v = getenv($sysVar)) !== false) $env[$sysVar] = $v;
		}

		// Launch php-cgi
		$descriptors = array(
			0 => array('pipe', 'r'), // stdin (request body)
			1 => array('pipe', 'w'), // stdout (CGI response)
			2 => array('pipe', 'w'), // stderr (errors)
		);

		$cwd = dirname($scriptPath); // run in the script's directory
		$process = proc_open($cgiBinary, $descriptors, $pipes, $cwd, $env);
		if (!is_resource($process)) {
			self::sendResponse($client, 502, 'CGI process failed to start');
			return false;
		}

		// Non-blocking reads for timeout support
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		// Send request body to stdin
		if (!empty($parsed['body'])) {
			@fwrite($pipes[0], $parsed['body']);
		}
		fclose($pipes[0]);

		// Read CGI response with timeout
		static $timeout = null;
		if ($timeout === null) $timeout = Q_Config::get('Q', 'webserver', 'cgi', 'timeout', 30);
		$deadline = microtime(true) + $timeout;
		$stdout = '';
		$stderr = '';
		while (true) {
			$read = array($pipes[1], $pipes[2]);
			$write = $except = null;
			$remaining = max(0.1, $deadline - microtime(true));
			if ($remaining <= 0) break; // timeout
			$ready = @stream_select($read, $write, $except, (int) $remaining, (int) (($remaining - (int) $remaining) * 1000000));
			if ($ready === false) break;
			if ($ready === 0) continue;
			foreach ($read as $pipe) {
				$chunk = @fread($pipe, 65536);
				if ($chunk === false || $chunk === '') {
					if ($pipe === $pipes[1] && feof($pipes[1])) break 2;
					continue;
				}
				if ($pipe === $pipes[1]) $stdout .= $chunk;
				else $stderr .= $chunk;
			}
		}
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exitCode = proc_close($process);

		// Log stderr if non-empty
		if ($stderr !== '') {
			Q_WebServer_Log::error("CGI stderr ($scriptPath): " . trim($stderr));
		}

		// Handle timeout
		if (microtime(true) >= $deadline && $stdout === '') {
			self::sendResponse($client, 504, 'CGI process timed out');
			return false;
		}

		// Handle empty response
		if ($stdout === '') {
			$status = ($exitCode !== 0) ? 500 : 200;
			$response = array('status' => $status, 'body' => '', 'headers' => array());
			Q_WebServer_Headers::processResponse($client, $response, $parsed['headers']);
			self::$lastStatus = $status;
			return false;
		}

		// Parse CGI output: headers separated by blank line from body
		$headerEnd = strpos($stdout, "\r\n\r\n");
		$sep = 4;
		if ($headerEnd === false) {
			$headerEnd = strpos($stdout, "\n\n");
			$sep = 2;
		}

		if ($headerEnd === false) {
			$body = $stdout;
			$headers = array();
			$status = 200;
			$extraHeaders = array();
		} else {
			$headerBlock = substr($stdout, 0, $headerEnd);
			$body = substr($stdout, $headerEnd + $sep);
			$headers = array();
			$extraHeaders = array(); // for multiple Set-Cookie headers
			$status = 200;

			foreach (explode("\n", $headerBlock) as $line) {
				$line = rtrim($line, "\r");
				if ($line === '') continue;

				// Status line: "Status: 404 Not Found"
				if (stripos($line, 'Status:') === 0) {
					$status = (int) trim(substr($line, 7));
					continue;
				}
				// Location header implies redirect status
				$colonPos = strpos($line, ':');
				if ($colonPos === false) continue;

				$name = trim(substr($line, 0, $colonPos));
				$value = trim(substr($line, $colonPos + 1));

				// Multiple Set-Cookie headers must all be forwarded
				if (strtolower($name) === 'set-cookie') {
					$extraHeaders[] = array($name, $value);
				} else {
					$headers[$name] = $value;
				}

				if (strtolower($name) === 'location' && $status === 200) {
					$status = 302; // implicit redirect
				}
			}
		}

		// Build and send response
		// We bypass processResponse for Set-Cookie to handle multiples
		$headers['Content-Length'] = strlen($body);
		$headers['Connection'] = 'close';

		$reason = Q_WebServer::statusText($status);
		$out = "HTTP/1.1 $status $reason\r\n";
		foreach ($headers as $k => $v) {
			foreach ((array) $v as $__v) $out .= "$k: $__v\r\n";
		}
		// Append all Set-Cookie headers (can't use associative array)
		foreach ($extraHeaders as $pair) {
			$out .= $pair[0] . ': ' . $pair[1] . "\r\n";
		}
		self::writeAll($client, $out . "\r\n" . $body);

		self::$lastStatus = $status;
		return false;
	}

	private static function serveStaticFile($client, $fsPath, $method, $reqHeaders, $keepAlive = false)
	{
		$ext = strtolower(pathinfo($fsPath, PATHINFO_EXTENSION));
		if (!in_array($ext, self::$allowedExtensions)) {
			self::sendResponse($client, 403, self::renderErrorPage(403, $path), 'text/html; charset=utf-8');
			return;
		}

		$connKey = $keepAlive ? 'ka' : 'cl';
		$now = microtime(true);

		// The cache key MUST include the negotiated content-encoding.
		// Keyed on $fsPath alone, whichever variant was stored first was then
		// served to everyone: a client that sent no Accept-Encoding poisoned
		// the entry so later gzip-capable clients got the uncompressed body --
		// and in the reverse order a client that cannot decompress received
		// gzipped bytes, which it has no way to read.
		$aeRaw = strtolower($reqHeaders['accept-encoding'] ?? '');
		$encKey = strpos($aeRaw, 'br') !== false ? 'br'
			: (strpos($aeRaw, 'gzip') !== false ? 'gzip' : 'id');
		$cacheKey = $fsPath . '|' . $encKey;

		// ── Try response cache ──
		if (isset(self::$fileCache[$cacheKey])) {
			$cached = &self::$fileCache[$cacheKey];
			// Revalidate mtime periodically
			if (($now - $cached['checked']) >= self::$fileCacheCheckInterval) {
				clearstatcache(true, $fsPath);
				if (filemtime($fsPath) !== $cached['mtime']) {
					self::$fileCacheSize -= $cached['bodyLen'] * 2;
					unset(self::$fileCache[$cacheKey]);
				} else {
					$cached['checked'] = $now;
				}
			}
		}

		if (isset(self::$fileCache[$cacheKey])) {
			$cached = &self::$fileCache[$cacheKey];
			$etag = $cached['etag'];

			// 304 against cached etag
			if (isset($reqHeaders['if-none-match']) && trim($reqHeaders['if-none-match']) === $etag) {
				self::sendNotModified($client, $etag, $cached['mtime'], $keepAlive);
				return;
			}
			if (isset($reqHeaders['if-modified-since'])) {
				$since = strtotime($reqHeaders['if-modified-since']);
				if ($since !== false && $cached['mtime'] <= $since) {
					self::sendNotModified($client, $etag, $cached['mtime'], $keepAlive);
					return;
				}
			}

			// Serve from cache — single fwrite
			self::$lastStatus = 200;
			self::$lastBytes = $cached['bodyLen'];
			if ($method === 'HEAD') {
				self::writeAll($client, $cached['head'][$connKey]);
			} else {
				self::writeAll($client, $cached['full'][$connKey]);
			}
			return;
		}

		// ── Cache miss — build from disk ──
		clearstatcache(true, $fsPath);
		$mtime = filemtime($fsPath);
		$size = filesize($fsPath);
		$etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';

		// 304 Not Modified
		if (isset($reqHeaders['if-none-match']) && trim($reqHeaders['if-none-match']) === $etag) {
			self::sendNotModified($client, $etag, $mtime, $keepAlive);
			return;
		}
		if (isset($reqHeaders['if-modified-since'])) {
			$since = strtotime($reqHeaders['if-modified-since']);
			if ($since !== false && $mtime <= $since) {
				self::sendNotModified($client, $etag, $mtime, $keepAlive);
				return;
			}
		}

		$contentType = self::mimeType($ext);
		static $serverTag = null;
		if ($serverTag === null) {
			$serverTag = 'QbixServer/' . (defined('QBIX_SERVER_VERSION') ? QBIX_SERVER_VERSION : '1.0');
		}
		$baseHeaders = "Server: $serverTag\r\n"
			. "Content-Type: $contentType\r\n"
			. "ETag: $etag\r\n"
			. "Last-Modified: " . gmdate('D, d M Y H:i:s', $mtime) . " GMT\r\n"
			. "Cache-Control: public, max-age=0, must-revalidate\r\n";

		// ── Large file fork ──
		// Files over 1MB are served by a forked child process so the parent's
		// event loop isn't blocked by the writeAll() loop. The child inherits
		// the client socket, writes the full response, and exits.
		// Threshold: 1MB (below this, inline write is faster than fork overhead).
		if ($size > 1048576 && $method !== 'HEAD' && Q_WebServer_Fork::available()) {
			$connHeader = 'close'; // forked child always closes
			$out = "HTTP/1.1 200 OK\r\n" . $baseHeaders
				. "Content-Length: $size\r\n"
				. "Connection: close\r\n\r\n";
			$pid = Q_WebServer_Fork::fork();
			if ($pid === 0) {
				// Child: write headers + stream file in chunks
				stream_set_blocking($client, true);
				$ok = @fwrite($client, $out);
				if ($ok !== false) {
					$fp = fopen($fsPath, 'rb');
					if ($fp) {
						while (!feof($fp)) {
							$chunk = fread($fp, 65536);
							if ($chunk === false || $chunk === '') break;
							if (@fwrite($client, $chunk) === false) break;
						}
						fclose($fp);
					}
				}
				@fclose($client);
				exit(0);
			}
			if ($pid > 0) {
				// Parent: close our copy of the socket, back to event loop
				@fclose($client);
				self::$lastStatus = 200;
				self::$lastBytes = $size;
				return;
			}
			// Fork failed — fall through to inline write
		}

		// Companion .headers file
		$hf = $fsPath . '.headers';
		if (file_exists($hf)) {
			foreach (file($hf, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
				if ($line[0] === '#' || strpos($line, ':') === false) continue;
				$baseHeaders .= trim($line) . "\r\n";
			}
		}

		$connHeader = $keepAlive ? 'keep-alive' : 'close';

		// Pre-compressed siblings — not cached (different per Accept-Encoding)
		$preComp = Q_WebServer_Headers::findPreCompressed($fsPath, $reqHeaders);
		if ($preComp) {
			$out = "HTTP/1.1 200 OK\r\n" . $baseHeaders
				. "Content-Encoding: " . $preComp['encoding'] . "\r\n"
				. "Content-Length: " . $preComp['size'] . "\r\n"
				. "Vary: Accept-Encoding\r\n"
				. "Connection: $connHeader\r\n\r\n";
			self::$lastStatus = 200;
			self::$lastBytes = $preComp['size'];
			self::writeAll($client, $method === 'HEAD' ? $out : $out . file_get_contents($preComp['path']));
			return;
		}

		// On-the-fly gzip — use Precompress if enabled (caches to disk)
		if ($size < 5242880) {
			$gzHeaders = array();
			if (Q_WebServer_Headers::shouldCompress($contentType, $size, $reqHeaders)) {
				// Issue #10: Precompress::serve() was wired into buildFileResponse()
				// but static GETs go through serveStaticFile(). Wire it here too.
				if (!class_exists('Q_WebServer_Precompress', false)) {
					$_pcf = __DIR__ . '/WebServer/Precompress.php';
					if (is_file($_pcf)) require_once $_pcf;
				}
				$precompressEnabled = class_exists('Q_WebServer_Precompress', false)
					&& Q_Config::get('Q', 'webserver', 'precompress', 'enabled', false);
				if ($precompressEnabled) {
					$body = Q_WebServer_Precompress::serve(
						$fsPath, $contentType, $mtime, $size, $reqHeaders, $gzHeaders
					);
				} else {
					$body = file_get_contents($fsPath);
					// Inject agent discovery comment into static HTML before compression
					$body = self::injectAgentComment($body, $contentType, $parsed);
					// Inject client metrics script into static HTML before compression
					if (class_exists('Q_WebServer_ClientMetrics', false)
						&& Q_WebServer_ClientMetrics::enabled()
					) {
						$body = Q_WebServer_ClientMetrics::injectScript($body, $contentType, $reqHeaders);
					}
					// Inject SafeScript browser runtime for DOM membrane
					if (class_exists('Q_WebServer_SafeScript', false)) {
						$body = Q_WebServer_SafeScript::injectBrowserRuntime($body, $contentType);
					}
					$body = Q_WebServer_Headers::maybeCompress($body, $contentType, $reqHeaders, $gzHeaders);
				}
				$out = "HTTP/1.1 200 OK\r\n" . $baseHeaders;
				foreach ($gzHeaders as $k => $v) $out .= "$k: $v\r\n";
				$out .= "Content-Length: " . strlen($body) . "\r\n"
					. "Connection: $connHeader\r\n\r\n";
				self::$lastStatus = 200;
				self::$lastBytes = strlen($body);
				self::writeAll($client, $method === 'HEAD' ? $out : $out . $body);
				return;
			}
		}

		// ── Uncompressed — serve and cache ──
		$body = file_get_contents($fsPath);
		// Inject agent discovery comment into static HTML
		$body = self::injectAgentComment($body, $contentType, $parsed);
		// Inject client metrics script into static HTML
		if (class_exists('Q_WebServer_ClientMetrics', false)
			&& Q_WebServer_ClientMetrics::enabled()
		) {
			$body = Q_WebServer_ClientMetrics::injectScript($body, $contentType, $reqHeaders);
		}
		// Inject SafeScript browser runtime for DOM membrane
		if (class_exists('Q_WebServer_SafeScript', false)) {
			$body = Q_WebServer_SafeScript::injectBrowserRuntime($body, $contentType);
		}
		$size = strlen($body); // update size after any injection
		$kaHead = "HTTP/1.1 200 OK\r\n" . $baseHeaders
			. "Content-Length: $size\r\nConnection: keep-alive\r\n\r\n";
		$clHead = "HTTP/1.1 200 OK\r\n" . $baseHeaders
			. "Content-Length: $size\r\nConnection: close\r\n\r\n";

		self::$lastStatus = 200;
		self::$lastBytes = $size;
		$headStr = $keepAlive ? $kaHead : $clHead;
		self::writeAll($client, $method === 'HEAD' ? $headStr : $headStr . $body);

		// Cache if small enough
		if ($size <= self::$fileCacheMaxFile
			&& self::$fileCacheSize + $size * 2 < self::$fileCacheMaxSize
		) {
			self::$fileCache[$cacheKey] = array(
				'mtime'   => $mtime,
				'bodyLen' => $size,
				'etag'    => $etag,
				'checked' => $now,
				'head'    => array('ka' => $kaHead, 'cl' => $clHead),
				'full'    => array('ka' => $kaHead . $body, 'cl' => $clHead . $body),
			);
			self::$fileCacheSize += $size * 2;

			// Evict oldest if over limit
			while (self::$fileCacheSize > self::$fileCacheMaxSize && self::$fileCache) {
				$evict = array_key_first(self::$fileCache);
				self::$fileCacheSize -= self::$fileCache[$evict]['bodyLen'] * 2;
				unset(self::$fileCache[$evict]);
			}
		}
	}

	// ── Privacy / access control ─────────────────────────

	/**
	 * Check if a URL path is blocked entirely (403 Forbidden).
	 *
	 * These paths cannot be accessed by any URL. They contain
	 * server-side code, config, and internal data.
	 *
	 * Blocked: /config/, /classes/, /handlers/, /scripts/
	 * Also: dotfiles/dotdirs (except /.well-known/)
	 * Also: paths in Q.web.blocked.paths config
	 *
	 * For true access control on files, use X-Accel-Redirect
	 * (PHP checks permissions, server does file I/O).
	 *
	 * @method isBlocked
	 * @static
	 * @param {string} $urlPath
	 * @return {boolean}
	 */
	static function isBlocked($urlPath)
	{
		// Core blocked directories (server internals)
		$blocked = array('/config/', '/classes/', '/handlers/', '/scripts/');
		foreach ($blocked as $prefix) {
			if (strpos($urlPath, $prefix) === 0) return true;
		}

		// Dotfiles/dotdirs (except /.well-known/)
		if (preg_match('#/\.(?!well-known)#', $urlPath)) return true;

		// Config-based blocked paths
		static $blockedPaths = null;
		if ($blockedPaths === null) $blockedPaths = Q_Config::get('Q', 'web', 'blocked', 'paths', array());
		foreach ($blockedPaths as $pp => $v) {
			if ($v && strpos($urlPath, '/' . ltrim($pp, '/')) === 0) return true;
		}

		return false;
	}

	/**
	 * Check if a URL path allows directory listing.
	 *
	 * Directory listings are OFF by default (more secure).
	 * Only paths matching regexes in
	 * Q.web.indexed.paths get listings. Default: /img/.
	 *
	 * Config:
	 *   "Q": { "web": { "indexed": { "paths": {
	 *     "#^/img/#": true,
	 *     "#^/downloads/#": true
	 *   }}}}
	 *
	 * For actual access control, use X-Accel-Redirect.
	 *
	 * @method isIndexed
	 * @static
	 * @param {string} $urlPath
	 * @return {boolean}
	 */
	static function isIndexed($urlPath)
	{
		static $patterns = null;
		if ($patterns === null) {
			$patterns = Q_Config::get('Q', 'web', 'indexed', 'paths', array(
				'/img/' => true
			));
		}
		foreach ($patterns as $regex => $enabled) {
			if (preg_match(self::ensureRegex($regex), $urlPath)) return (bool) $enabled;
		}
		return false;
	}

	// ── Directory listing ────────────────────────────────

	/**
	 * Render a responsive directory listing with media previews.
	 * Only called for paths that pass isIndexed().
	 * Dotfiles are always hidden from listings.
	 *
	 * @method renderDirectoryListing
	 * @static
	 * @param {string} $dir Filesystem path
	 * @param {string} $urlPath URL path
	 * @return {string} HTML
	 */
	static function renderDirectoryListing($dir, $urlPath)
	{
		$maxImages = (int) Q_Config::get('Q', 'webserver', 'listing', 'images', 'max', 100);
		$items = scandir($dir);
		$dirs = array();
		$files = array();
		$images = array();

		$imageExts = array('png','jpg','jpeg','gif','webp','svg','bmp');
		$videoExts = array('mp4','webm','ogg');
		$audioExts = array('mp3','wav','ogg');

		foreach ($items as $name) {
			if ($name === '.' || $name === '..') continue;
			if ($name[0] === '.') continue;

			$full = $dir . DS . $name;
			$href = htmlspecialchars($urlPath . $name, ENT_QUOTES);
			$safe = htmlspecialchars($name, ENT_QUOTES);

			if (is_dir($full)) {
				$dirs[] = array('name' => $safe, 'href' => $href . '/');
				continue;
			}

			$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
			if (!in_array($ext, self::$allowedExtensions)) continue;

			$size = filesize($full);
			$sizeStr = $size < 1024 ? "{$size} B"
				: ($size < 1048576 ? round($size/1024,1).' KB'
				: round($size/1048576,1).' MB');

			$isImage = in_array($ext, $imageExts);
			$isVideo = in_array($ext, $videoExts);
			$isAudio = in_array($ext, $audioExts);

			$fileInfo = array('name' => $safe, 'href' => $href, 'size' => $sizeStr, 'ext' => $ext,
				'isImage' => $isImage, 'isVideo' => $isVideo, 'isAudio' => $isAudio);
			$files[] = $fileInfo;

			if ($isImage && count($images) < $maxImages) {
				$dim = @getimagesize($full);
				$fileInfo['width'] = $dim ? $dim[0] : 0;
				$fileInfo['height'] = $dim ? $dim[1] : 0;
				$images[] = $fileInfo;
			}
		}

		// Check for user override: listing.php or listing.html
		// in the app root, similar to errors/ override
		$_path = $urlPath;
		$_dirs = $dirs;
		$_files = $files;
		$_images = $images;
		$_dir = $dir;

		foreach (Q_WebServer::paths() as $base) {
			$listingPhp = $base . DS . 'listing.php';
			if (file_exists($listingPhp)) {
				ob_start();
				include $listingPhp;
				return ob_get_clean();
			}
			$listingHtml = $base . DS . 'listing.html';
			if (file_exists($listingHtml)) {
				return file_get_contents($listingHtml);
			}
		}

		// Built-in listing
		$safePath = htmlspecialchars($urlPath, ENT_QUOTES);
		$isRoot = ($urlPath === '/');

		// Build file list HTML
		$listHtml = '';
		if (!$isRoot) {
			$listHtml .= '<a href="../" class="item dir up"><span class="icon">⬆</span><span class="name">Parent Directory</span></a>';
		}
		foreach ($dirs as $d) {
			$listHtml .= '<a href="' . $d['href'] . '" class="item dir"><span class="icon">📁</span><span class="name">' . $d['name'] . '/</span></a>';
		}
		foreach ($files as $f) {
			$icon = in_array($f['ext'], $imageExts) ? '🖼' : (in_array($f['ext'], $videoExts) ? '🎬' : (in_array($f['ext'], $audioExts) ? '🎵' : '📄'));
			$listHtml .= '<a href="' . $f['href'] . '" class="item file"><span class="icon">' . $icon . '</span><span class="name">' . $f['name'] . '</span><span class="size">' . $f['size'] . '</span></a>';
		}

		// Build image grid data as JSON for JS
		$imagesJson = json_encode($images, JSON_UNESCAPED_SLASHES);

		return <<<HTML
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Index of {$safePath}</title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,system-ui,'Segoe UI',sans-serif;background:#f8f9fa;color:#333}
.layout{display:flex;min-height:100vh}
.sidebar{width:240px;background:#fff;border-right:1px solid #e9ecef;padding:12px;overflow-y:auto;flex-shrink:0}
.main{flex:1;padding:20px;overflow-y:auto;max-width:900px}
h1{font-size:18px;font-weight:600;padding:12px 0;border-bottom:2px solid #e9ecef;margin-bottom:12px;word-break:break-all}
.toolbar{display:flex;gap:8px;margin-bottom:12px;align-items:center}
.toolbar button{background:#fff;border:1px solid #dee2e6;border-radius:6px;padding:4px 10px;cursor:pointer;font-size:13px}
.toolbar button.active{background:#1971c2;color:#fff;border-color:#1971c2}
.toolbar .spacer{flex:1}
.listing{display:flex;flex-direction:column;gap:2px}
.item{display:flex;align-items:center;gap:10px;padding:8px 12px;border-radius:6px;text-decoration:none;color:#333;transition:background .15s}
.item:hover{background:#e9ecef}
.icon{font-size:16px;flex-shrink:0;width:22px;text-align:center}
.name{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:13px}
.size{color:#868e96;font-size:12px;flex-shrink:0}
.dir .name{color:#1971c2;font-weight:500}
.up{border-bottom:1px solid #e9ecef;margin-bottom:4px;padding-bottom:10px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:12px;padding:8px 0}
.grid-item{background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.08);cursor:pointer;transition:transform .15s,box-shadow .15s;position:relative}
.grid-item:hover{transform:translateY(-2px);box-shadow:0 4px 12px rgba(0,0,0,.12)}
.grid-item.selected{outline:3px solid #1971c2;outline-offset:-3px}
.grid-item .check{position:absolute;top:6px;left:6px;width:22px;height:22px;border-radius:50%;border:2px solid rgba(255,255,255,.7);background:rgba(0,0,0,.2);display:flex;align-items:center;justify-content:center;font-size:13px;color:#fff;opacity:0;transition:opacity .15s;z-index:1}
.grid-item:hover .check,.grid-item.selected .check{opacity:1}
.grid-item.selected .check{background:#1971c2;border-color:#1971c2}
.grid-item img{width:100%;aspect-ratio:1;object-fit:cover;display:block;background:#f0f0f0}
.grid-item .info{padding:6px 8px;font-size:11px;color:#868e96;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.grid-item .info .dim{float:right;color:#adb5bd}
.lightbox{position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:1000;display:none;align-items:center;justify-content:center;flex-direction:column}
.lightbox.open{display:flex}
.lightbox img{max-width:90vw;max-height:70vh;border-radius:8px;box-shadow:0 8px 32px rgba(0,0,0,.4)}
@property --ck1{syntax:'<color>';inherits:false;initial-value:#aaaaaa}
@property --ck2{syntax:'<color>';inherits:false;initial-value:#d4d4d4}
@keyframes ck-animate{0%,100%{--ck1:#aaaaaa;--ck2:#d4d4d4}25%{--ck1:#a8aab2;--ck2:#d2d4de}75%{--ck1:#aab0aa;--ck2:#d4ded4}}
.lightbox img.lb-checker{animation:ck-animate 8s ease-in-out infinite;background-image:linear-gradient(45deg,var(--ck1) 25%,transparent 25%,transparent 75%,var(--ck1) 75%),linear-gradient(45deg,var(--ck1) 25%,var(--ck2) 25%,var(--ck2) 75%,var(--ck1) 75%);background-size:20px 20px;background-position:0 0,10px 10px}
.lightbox .close{position:absolute;top:16px;right:20px;color:#fff;font-size:28px;cursor:pointer;opacity:.7;background:none;border:none}
.lightbox .close:hover{opacity:1}
.lightbox .meta{color:#fff;text-align:center;padding:16px;max-width:500px}
.lightbox .meta h3{font-size:16px;margin-bottom:8px;font-weight:500}
.lightbox .meta .dims{color:#adb5bd;font-size:13px;margin-bottom:12px}
.lb-dl{display:flex;flex-direction:column;align-items:center;gap:10px;margin-top:4px}
.lb-dim-row{display:flex;align-items:center;gap:6px;flex-wrap:wrap;justify-content:center}
.lb-dl select,.lb-dl input[type=number]{background:rgba(255,255,255,.12);color:#fff;border:1px solid rgba(255,255,255,.25);padding:5px 8px;border-radius:6px;font-size:12px;cursor:pointer}
.lb-dl select option{background:#222;color:#fff}
.lb-x{color:rgba(255,255,255,.5);font-size:14px;user-select:none}
.lb-btn{background:#1971c2;color:#fff;border:none;padding:7px 22px;border-radius:20px;font-size:13px;cursor:pointer;font-weight:600;transition:background .15s}
.lb-btn:hover{background:#1562a5}
.lb-dl input[type=number]{width:76px;text-align:center}
.lb-dl .hidden{display:none}
.sidebar h2{font-size:13px;font-weight:600;color:#868e96;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px}
.tree-item{display:block;padding:4px 8px;font-size:13px;color:#495057;text-decoration:none;border-radius:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tree-item:hover{background:#f1f3f5}
.tree-item.active{background:#e7f5ff;color:#1971c2;font-weight:500}
.tree-item .ti{margin-right:4px}
.action-bar{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:#1a1a2e;color:#fff;
  padding:10px 20px;border-radius:12px;box-shadow:0 8px 32px rgba(0,0,0,.3);display:none;align-items:center;gap:12px;z-index:500;font-size:13px}
.action-bar.show{display:flex}
.action-bar button{background:rgba(255,255,255,.15);color:#fff;border:none;padding:6px 14px;border-radius:8px;cursor:pointer;font-size:13px}
.action-bar button:hover{background:rgba(255,255,255,.25)}
.action-bar button.primary{background:#1971c2}
.action-bar button.primary:hover{background:#1562a5}
.action-bar .count{font-weight:600}
.bulk-panel{position:fixed;inset:0;background:rgba(0,0,0,.88);z-index:1001;display:none;flex-direction:column;align-items:center;padding:20px}
.bulk-panel.open{display:flex}
.bulk-panel .bulk-header{color:#fff;text-align:center;padding:16px;width:100%}
.bulk-panel .bulk-header h3{font-size:18px;margin-bottom:8px}
.bulk-panel .bulk-options{display:flex;gap:8px;justify-content:center;flex-wrap:wrap;margin:12px 0}
.bulk-panel .bulk-options button{background:rgba(255,255,255,.12);color:#fff;border:1px solid rgba(255,255,255,.2);padding:6px 16px;border-radius:20px;cursor:pointer;font-size:13px}
.bulk-panel .bulk-options button:hover,.bulk-panel .bulk-options button.active{background:rgba(25,113,194,.6);border-color:#1971c2}
.bulk-panel .bulk-preview{flex:1;overflow-y:auto;display:flex;flex-wrap:wrap;gap:8px;justify-content:center;align-content:start;padding:12px}
.bulk-panel .bulk-preview img{height:100px;border-radius:6px;object-fit:cover}
.bulk-panel .bulk-close{position:absolute;top:12px;right:16px;color:#fff;font-size:28px;background:none;border:none;cursor:pointer;opacity:.7}
.bulk-panel .bulk-close:hover{opacity:1}
.bulk-panel .bulk-download{background:#1971c2;color:#fff;border:none;padding:10px 28px;border-radius:8px;font-size:15px;cursor:pointer;margin-top:12px}
.bulk-panel .bulk-download:hover{background:#1562a5}
@media(max-width:700px){
  .sidebar{display:none}
  .main{padding:12px}
  .grid{grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:8px}
  .lightbox img{max-width:95vw;max-height:60vh}
}
</style>
</head><body>

<div class="layout">
  <div class="sidebar" id="sidebar">
    <h2>Folders</h2>
    <div id="tree"></div>
  </div>
  <div class="main">
    <h1>Index of {$safePath}</h1>
    <div class="toolbar" id="toolbar">
      <button onclick="setView('list')" id="btn-list">☰ List</button>
      <button onclick="setView('grid')" id="btn-grid" class="active">▦ Grid</button>
      <span class="spacer"></span>
      <span style="font-size:12px;color:#868e96" id="count"></span>
    </div>
    <div id="list-view" class="listing" style="display:none">
      {$listHtml}
    </div>
    <div id="grid-view" class="grid"></div>
  </div>
</div>

<div class="lightbox" id="lightbox" onclick="closeLightbox(event)">
  <button class="close" onclick="closeLightbox()">&times;</button>
  <img id="lb-img" src="">
  <div class="meta">
    <h3 id="lb-name"></h3>
    <div class="dims" id="lb-dims"></div>
    <div class="lb-dl">
      <select id="lb-fmt"></select>
      <div class="lb-dim-row">
        <select id="lb-w" onchange="lbWchanged()"></select>
        <input type="number" id="lb-cw" class="hidden" min="1" max="8192" oninput="lbCWinput()">
        <span class="lb-x">×</span>
        <select id="lb-h" onchange="lbHchanged()"></select>
        <input type="number" id="lb-ch" class="hidden" min="1" max="8192" oninput="lbCHinput()">
      </div>
      <button class="lb-btn" onclick="lbDownload()">⬇ Download</button>
    </div>
  </div>
</div>

<div class="action-bar" id="action-bar">
  <span><span class="count" id="sel-count">0</span> selected</span>
  <button onclick="selectAll()">Select All</button>
  <button onclick="clearSelection()">Clear</button>
  <button class="primary" onclick="openBulkPanel()">⬇ Download</button>
</div>

<div class="bulk-panel" id="bulk-panel">
  <button class="bulk-close" onclick="closeBulkPanel()">&times;</button>
  <div class="bulk-header">
    <h3>Download <span id="bulk-count">0</span> images</h3>
    <p style="color:#adb5bd;font-size:13px">Choose a size and format for all images</p>
    <div class="bulk-options" id="bulk-sizes">
      <button onclick="setBulkSize(320)">320px</button>
      <button onclick="setBulkSize(640)" class="active">640px</button>
      <button onclick="setBulkSize(1024)">1024px</button>
      <button onclick="setBulkSize(1920)">1920px</button>
      <button onclick="setBulkSize(0)" class="active">Original</button>
    </div>
    <div class="bulk-options" id="bulk-formats">
      <button onclick="setBulkFormat('')" class="active">Keep format</button>
      <button onclick="setBulkFormat('webp')">WebP</button>
      <button onclick="setBulkFormat('jpg')">JPEG</button>
      <button onclick="setBulkFormat('png')">PNG</button>
    </div>
    <label style="color:#adb5bd;font-size:13px;cursor:pointer;margin-top:4px;display:inline-flex;align-items:center;gap:6px">
      <input type="checkbox" id="bulk-rename"> Include size in filenames (e.g. photo-640w.webp)
    </label>
    <button class="bulk-download" onclick="bulkDownload()">⬇ Download ZIP</button>
  </div>
  <div class="bulk-preview" id="bulk-preview"></div>
</div>

<script>
var images = {$imagesJson};
var currentView = 'grid';
var dirs = document.querySelectorAll('.item.dir:not(.up)');

// Sidebar tree
var tree = document.getElementById('tree');
if ('{$safePath}' !== '/') {
  tree.innerHTML += '<a class="tree-item" href="../"><span class="ti">⬆</span> ..</a>';
}
dirs.forEach(function(d) {
  tree.innerHTML += '<a class="tree-item" href="' + d.getAttribute('href') + '"><span class="ti">📁</span> ' + d.querySelector('.name').textContent + '</a>';
});
if (!dirs.length && '{$safePath}' === '/') {
  document.getElementById('sidebar').style.display = 'none';
}

// Count
document.getElementById('count').textContent = images.length + ' images, ' + (dirs.length) + ' folders';

// Grid view
var gridEl = document.getElementById('grid-view');
var selected = {};
images.forEach(function(img, i) {
  var thumb = img.href + '?w=240';
  if (img.ext === 'svg') thumb = img.href;
  var dim = img.width ? img.width+'×'+img.height : '';
  var div = document.createElement('div');
  div.className = 'grid-item';
  div.dataset.idx = i;
  div.innerHTML = '<div class="check">✓</div>'
    + '<img src="' + thumb + '" loading="lazy" alt="' + img.name + '">'
    + '<div class="info">' + img.name + '<span class="dim">' + dim + '</span></div>';
  div.onclick = function(e) {
    if (e.shiftKey || e.ctrlKey || e.metaKey || Object.keys(selected).length > 0) {
      toggleSelect(i, div);
    } else {
      openLightbox(i);
    }
  };
  div.querySelector('.check').onclick = function(e) {
    e.stopPropagation();
    toggleSelect(i, div);
  };
  gridEl.appendChild(div);
});

function toggleSelect(i, el) {
  if (selected[i]) { delete selected[i]; el.classList.remove('selected'); }
  else { selected[i] = true; el.classList.add('selected'); }
  updateActionBar();
}
function selectAll() {
  document.querySelectorAll('.grid-item').forEach(function(el) {
    var i = parseInt(el.dataset.idx);
    selected[i] = true;
    el.classList.add('selected');
  });
  updateActionBar();
}
function clearSelection() {
  selected = {};
  document.querySelectorAll('.grid-item.selected').forEach(function(el) {
    el.classList.remove('selected');
  });
  updateActionBar();
}
function updateActionBar() {
  var n = Object.keys(selected).length;
  document.getElementById('sel-count').textContent = n;
  document.getElementById('action-bar').className = 'action-bar' + (n > 0 ? ' show' : '');
}

// Bulk download
var bulkSize = 0; // 0 = original
var bulkFormat = ''; // '' = keep original
function setBulkSize(w) {
  bulkSize = w;
  document.querySelectorAll('#bulk-sizes button').forEach(function(b) {
    b.className = (w === 0 && b.textContent === 'Original') || (w && b.textContent === w+'px') ? 'active' : '';
  });
}
function setBulkFormat(f) {
  bulkFormat = f;
  document.querySelectorAll('#bulk-formats button').forEach(function(b) {
    b.className = (f === '' && b.textContent === 'Keep format') || (f && b.textContent.toLowerCase().indexOf(f) >= 0) ? 'active' : '';
  });
}
function openBulkPanel() {
  var keys = Object.keys(selected);
  document.getElementById('bulk-count').textContent = keys.length;
  var preview = document.getElementById('bulk-preview');
  preview.innerHTML = '';
  keys.forEach(function(k) {
    var img = images[k];
    var el = document.createElement('img');
    el.src = img.href + '?w=100';
    el.alt = img.name;
    preview.appendChild(el);
  });
  document.getElementById('bulk-panel').classList.add('open');
}
function closeBulkPanel() {
  document.getElementById('bulk-panel').classList.remove('open');
}
function bulkDownload() {
  var keys = Object.keys(selected);
  var files = keys.map(function(k) {
    var img = images[k];
    var href = img.href;
    if (bulkFormat && bulkFormat !== img.ext) {
      href = href.replace(/\.[^.]+$/, '.' + bulkFormat);
    }
    if (bulkSize) href += (href.indexOf('?') >= 0 ? '&' : '?') + 'w=' + bulkSize;
    return href;
  });
  var form = document.createElement('form');
  form.method = 'POST';
  form.action = '/Q/api/images/zip';
  form.style.display = 'none';
  var input = document.createElement('input');
  input.name = 'files';
  input.value = JSON.stringify(files);
  form.appendChild(input);
  var renameInput = document.createElement('input');
  renameInput.name = 'rename';
  renameInput.value = document.getElementById('bulk-rename').checked ? '1' : '0';
  form.appendChild(renameInput);
  document.body.appendChild(form);
  form.submit();
  document.body.removeChild(form);
  closeBulkPanel();
}

function setView(v) {
  currentView = v;
  document.getElementById('list-view').style.display = v === 'list' ? '' : 'none';
  document.getElementById('grid-view').style.display = v === 'grid' ? '' : 'none';
  document.getElementById('btn-list').className = v === 'list' ? 'active' : '';
  document.getElementById('btn-grid').className = v === 'grid' ? 'active' : '';
}

// ── Lightbox state ──────────────────────────────────────────────────────────
var _lbImg = null;
var _lbNatW = 0;
var _lbNatH = 0;
var _lbCustomW = 0;
var _lbCustomH = 0;
try { _lbCustomW = parseInt(localStorage.getItem('lb_cw')) || 0; } catch(e) {}
try { _lbCustomH = parseInt(localStorage.getItem('lb_ch')) || 0; } catch(e) {}

function _lbDimOptions(natDim, customVal) {
  var presets = [320, 640, 1024];
  var opts = '';
  for (var i = 0; i < presets.length; i++) {
    opts += '<option value="' + presets[i] + '">' + presets[i] + 'px</option>';
  }
  opts += '<option value="0">Original (' + (natDim || '?') + 'px)</option>';
  opts += '<option value="c">Custom…' + (customVal ? ' (' + customVal + 'px)' : '') + '</option>';
  return opts;
}

function openLightbox(i) {
  var img = images[i];
  _lbImg = img;
  _lbNatW = img.width || 0;
  _lbNatH = img.height || 0;
  document.getElementById('lb-img').src = img.href;
  document.getElementById('lb-name').textContent = img.name;
  document.getElementById('lb-dims').textContent = _lbNatW
    ? _lbNatW + ' \xd7 ' + _lbNatH + ' \xb7 ' + img.size
    : img.size;

  // Format selector — default to image's own extension
  var fmtSel = document.getElementById('lb-fmt');
  var e = (img.ext || '').toLowerCase();
  document.getElementById('lb-img').classList.toggle('lb-checker', e === 'png' || e === 'webp' || e === 'gif');
  fmtSel.innerHTML = '<option value="png">PNG</option><option value="webp">WebP</option><option value="jpg">JPEG</option>';
  fmtSel.value = (e === 'jpg' || e === 'jpeg') ? 'jpg' : (e === 'webp' ? 'webp' : 'png');

  // Width / height selectors — default to Original
  var wSel = document.getElementById('lb-w');
  var hSel = document.getElementById('lb-h');
  var cwIn = document.getElementById('lb-cw');
  var chIn = document.getElementById('lb-ch');
  wSel.innerHTML = _lbDimOptions(_lbNatW, _lbCustomW);
  hSel.innerHTML = _lbDimOptions(_lbNatH, _lbCustomH);
  wSel.value = '0'; hSel.value = '0';
  _lbShow(wSel, cwIn, true);
  _lbShow(hSel, chIn, true);

  document.getElementById('lightbox').classList.add('open');
}

function closeLightbox(e) {
  if (e && e.target !== document.getElementById('lightbox') && e.target !== document.querySelector('.close')) return;
  document.getElementById('lightbox').classList.remove('open');
}

// Show/hide the select vs. the custom number input
function _lbShow(sel, inp, showSel) {
  if (showSel) { sel.classList.remove('hidden'); inp.classList.add('hidden'); }
  else { sel.classList.add('hidden'); inp.classList.remove('hidden'); }
}

// Width select changed
function lbWchanged() {
  var wSel = document.getElementById('lb-w');
  var cwIn = document.getElementById('lb-cw');
  if (wSel.value === 'c') {
    cwIn.value = _lbCustomW || _lbNatW || '';
    _lbShow(wSel, cwIn, false);
    cwIn.focus(); cwIn.select();
    _lbSyncH(_lbCustomW || _lbNatW);
  } else {
    _lbSyncH(wSel.value === '0' ? _lbNatW : parseInt(wSel.value));
  }
}
// Width custom input typed
function lbCWinput() {
  var cwIn = document.getElementById('lb-cw');
  var w = parseInt(cwIn.value) || 0;
  if (w > 0) {
    _lbCustomW = w;
    try { localStorage.setItem('lb_cw', w); } catch(e2) {}
    var wSel = document.getElementById('lb-w');
    for (var j = 0; j < wSel.options.length; j++) {
      if (wSel.options[j].value === 'c') wSel.options[j].text = 'Custom… (' + w + 'px)';
    }
  }
  _lbSyncH(w || _lbNatW);
}
// Height select changed
function lbHchanged() {
  var hSel = document.getElementById('lb-h');
  var chIn = document.getElementById('lb-ch');
  if (hSel.value === 'c') {
    chIn.value = _lbCustomH || _lbNatH || '';
    _lbShow(hSel, chIn, false);
    chIn.focus(); chIn.select();
    _lbSyncW(_lbCustomH || _lbNatH);
  } else {
    _lbSyncW(hSel.value === '0' ? _lbNatH : parseInt(hSel.value));
  }
}
// Height custom input typed
function lbCHinput() {
  var chIn = document.getElementById('lb-ch');
  var h = parseInt(chIn.value) || 0;
  if (h > 0) {
    _lbCustomH = h;
    try { localStorage.setItem('lb_ch', h); } catch(e2) {}
    var hSel = document.getElementById('lb-h');
    for (var j = 0; j < hSel.options.length; j++) {
      if (hSel.options[j].value === 'c') hSel.options[j].text = 'Custom… (' + h + 'px)';
    }
  }
  _lbSyncW(h || _lbNatH);
}

// Sync height from a given width, maintaining aspect ratio
function _lbSyncH(w) {
  if (!_lbNatW || !_lbNatH || !w) return;
  _lbApplyH(Math.round(_lbNatH * w / _lbNatW));
}
// Sync width from a given height, maintaining aspect ratio
function _lbSyncW(h) {
  if (!_lbNatW || !_lbNatH || !h) return;
  _lbApplyW(Math.round(_lbNatW * h / _lbNatH));
}

function _lbApplyH(h) {
  var hSel = document.getElementById('lb-h');
  var chIn = document.getElementById('lb-ch');
  var presets = [320, 640, 1024];
  if (h === _lbNatH) {
    hSel.value = '0'; _lbShow(hSel, chIn, true);
  } else if (presets.indexOf(h) >= 0) {
    hSel.value = h; _lbShow(hSel, chIn, true);
  } else {
    _lbCustomH = h;
    try { localStorage.setItem('lb_ch', h); } catch(e2) {}
    for (var j = 0; j < hSel.options.length; j++) {
      if (hSel.options[j].value === 'c') hSel.options[j].text = 'Custom… (' + h + 'px)';
    }
    chIn.value = h; _lbShow(hSel, chIn, false);
  }
}
function _lbApplyW(w) {
  var wSel = document.getElementById('lb-w');
  var cwIn = document.getElementById('lb-cw');
  var presets = [320, 640, 1024];
  if (w === _lbNatW) {
    wSel.value = '0'; _lbShow(wSel, cwIn, true);
  } else if (presets.indexOf(w) >= 0) {
    wSel.value = w; _lbShow(wSel, cwIn, true);
  } else {
    _lbCustomW = w;
    try { localStorage.setItem('lb_cw', w); } catch(e2) {}
    for (var j = 0; j < wSel.options.length; j++) {
      if (wSel.options[j].value === 'c') wSel.options[j].text = 'Custom… (' + w + 'px)';
    }
    cwIn.value = w; _lbShow(wSel, cwIn, false);
  }
}

// Download — resize via canvas (client-side), no server round-trip needed
function lbDownload() {
  var img = _lbImg;
  if (!img) return;
  var wSel = document.getElementById('lb-w');
  var hSel = document.getElementById('lb-h');
  var cwIn = document.getElementById('lb-cw');
  var chIn = document.getElementById('lb-ch');
  var fmt  = document.getElementById('lb-fmt').value;
  var mime = fmt === 'jpg' ? 'image/jpeg' : (fmt === 'webp' ? 'image/webp' : 'image/png');

  var dstW = wSel.classList.contains('hidden')
    ? (parseInt(cwIn.value) || _lbNatW || 0)
    : (wSel.value === '0' ? _lbNatW : parseInt(wSel.value));
  var dstH = hSel.classList.contains('hidden')
    ? (parseInt(chIn.value) || _lbNatH || 0)
    : (hSel.value === '0' ? _lbNatH : parseInt(hSel.value));

  var imgEl = new Image();
  imgEl.crossOrigin = 'anonymous';
  imgEl.onload = function() {
    var dw = dstW || imgEl.naturalWidth;
    var dh = dstH || imgEl.naturalHeight;
    var canvas = document.createElement('canvas');
    canvas.width = dw; canvas.height = dh;
    var ctx = canvas.getContext('2d');
    ctx.drawImage(imgEl, 0, 0, dw, dh);
    var base = img.name.replace(/\.[^.]+$/, '');
    var suffix = (dw !== imgEl.naturalWidth) ? '-' + dw + 'w' : '';
    var filename = base + suffix + '.' + fmt;
    canvas.toBlob(function(blob) {
      if (!blob) { alert('Could not generate image; try a different format.'); return; }
      var url = URL.createObjectURL(blob);
      var a = document.createElement('a');
      a.href = url; a.download = filename;
      document.body.appendChild(a); a.click(); document.body.removeChild(a);
      setTimeout(function() { URL.revokeObjectURL(url); }, 2000);
    }, mime, 0.85);
  };
  imgEl.onerror = function() { alert('Could not load image for download.'); };
  imgEl.src = img.href;
}
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') closeLightbox();
});

// Default to list if no images
if (!images.length) setView('list');
</script>
</body></html>
HTML;
	}

	// ── MIME types ────────────────────────────────────────

	static function mimeType($ext)
	{
		static $types = array(
			'html'=>'text/html; charset=utf-8', 'htm'=>'text/html; charset=utf-8',
			'css'=>'text/css; charset=utf-8', 'js'=>'application/javascript; charset=utf-8',
			'mjs'=>'application/javascript; charset=utf-8', 'json'=>'application/json; charset=utf-8',
			'xml'=>'application/xml', 'txt'=>'text/plain; charset=utf-8',
			'md'=>'text/plain; charset=utf-8', 'csv'=>'text/csv; charset=utf-8',
			'yaml'=>'text/yaml', 'yml'=>'text/yaml', 'log'=>'text/plain; charset=utf-8',
			'map'=>'application/json',
			'png'=>'image/png', 'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg',
			'gif'=>'image/gif', 'webp'=>'image/webp', 'svg'=>'image/svg+xml',
			'bmp'=>'image/bmp', 'ico'=>'image/x-icon', 'avif'=>'image/avif',
			'woff'=>'font/woff', 'woff2'=>'font/woff2',
			'ttf'=>'font/ttf', 'otf'=>'font/otf',
			'mp3'=>'audio/mpeg', 'wav'=>'audio/wav', 'ogg'=>'audio/ogg',
			'mp4'=>'video/mp4', 'webm'=>'video/webm',
			'pdf'=>'application/pdf', 'zip'=>'application/zip',
			'wasm'=>'application/wasm',
		);
		return $types[$ext] ?? 'application/octet-stream';
	}

	// ── Q_Dispatcher bridge ──────────────────────────────

	static function dispatchToQ($parsed)
	{
		$saved = array($_SERVER, $_GET, $_POST, $_REQUEST, $_COOKIE);

		// Issue #16: clear accumulated response state from the previous request.
		// In in-process mode (no workers), Q_Response statics like $scripts,
		// $stylesheets, $cookies etc. accumulate across requests. In worker/
		// octane mode, the snapshot resets statics, but classes loaded lazily
		// after the snapshot was taken use getDefaultValue() which may not
		// reflect the correct preload state. Clearing here ensures each
		// request starts clean regardless of execution mode.
		self::clearResponseState();
		if (class_exists('Q_WebServer_State', false)) {
			Q_WebServer_State::clear();
		}
		if (class_exists('Q_Response', false)) {
			// Standalone shim has clear(); Platform's Q_Response may not,
			// but its statics are reset by the snapshot or by Q_Dispatcher.
			if (method_exists('Q_Response', 'clear')) {
				Q_WebServer_State::clear();
			}
		}
		$scriptPath = $parsed['_scriptPath'] ?? self::$rootDir . 'index.php';
		$host = $parsed['headers']['host'] ?? 'localhost';
		$hostParts = explode(':', $host);

		// ── Standard CGI variables ──────────────────────
		$_SERVER['REQUEST_METHOD']    = $parsed['method'];
		$_SERVER['REQUEST_URI']       = $parsed['uri'];
		$_SERVER['QUERY_STRING']      = $parsed['query'];
		// Compute SCRIPT_NAME / PATH_INFO relative to docroot. Frameworks (Qbix
		// included) route off PATH_INFO for action.php/{route}-style URLs and off
		// a correct SCRIPT_NAME when the app is served under a subpath — hardcoding
		// PATH_INFO to '' breaks both.
		//
		// Issue #14: $scriptPath may be realpath()-resolved (symlinks expanded)
		// while self::$rootDir is not, causing substr() to eat a segment.
		// Normalise both sides via realpath() before computing the relative path.
		$docRoot     = rtrim(realpath(self::$rootDir) ?: self::$rootDir, DS);
		$scriptReal  = realpath($scriptPath) ?: $scriptPath;
		$requestPath = parse_url($parsed['uri'], PHP_URL_PATH) ?: '/';
		if (strncmp($scriptReal, $docRoot, strlen($docRoot)) === 0) {
			$scriptRel = '/' . ltrim(str_replace(DS, '/', substr($scriptReal, strlen($docRoot))), '/');
		} else {
			// Fallback: derive from REQUEST_URI (strip query string)
			$scriptRel = $requestPath;
		}
		$pathInfo    = '';
		if (isset($parsed['_pathInfo'])) {
			// Precomputed by splitPathInfo() (BUG #37) — authoritative.
			$pathInfo = $parsed['_pathInfo'];
		} else if (strncmp($requestPath, $scriptRel, strlen($scriptRel)) === 0
			&& strlen($requestPath) > strlen($scriptRel)) {
			$pathInfo = substr($requestPath, strlen($scriptRel));
		}
		$_SERVER['SCRIPT_NAME']       = $scriptRel;
		$_SERVER['SCRIPT_FILENAME']   = $scriptPath;
		$_SERVER['PHP_SELF']          = $scriptRel . $pathInfo; // WordPress uses this
		$_SERVER['PATH_TRANSLATED']   = $pathInfo ? $docRoot . $pathInfo : $scriptPath;
		$_SERVER['PATH_INFO']         = $pathInfo;
		$_SERVER['DOCUMENT_ROOT']     = $docRoot;
		$_SERVER['DOCUMENT_URI']      = $scriptRel;
		$_SERVER['SERVER_NAME']       = $hostParts[0];
		// Issue #14: When the Host header has no port, use the scheme default
		// (80 for HTTP, 443 for HTTPS), not the listen port. Behind a proxy or
		// container-published port, the listen port is internal and wrong.
		if (isset($hostParts[1])) {
			$_SERVER['SERVER_PORT'] = $hostParts[1];
		} else {
			$scheme = $parsed['_scheme'] ?? (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
			$_SERVER['SERVER_PORT'] = ($scheme === 'https') ? '443' : '80';
		}
		$_SERVER['SERVER_ADDR']       = self::$host === '0.0.0.0' ? '127.0.0.1' : self::$host;
		$_SERVER['SERVER_PROTOCOL']   = 'HTTP/' . ($parsed['httpVersion'] ?? '1.1');
		$_SERVER['SERVER_SOFTWARE']   = 'QbixServer/' . (defined('QBIX_SERVER_VERSION') ? QBIX_SERVER_VERSION : '1.0');
		$_SERVER['GATEWAY_INTERFACE'] = 'CGI/1.1';
		$_SERVER['REDIRECT_STATUS']   = 200;
		$_SERVER['REMOTE_ADDR']       = $parsed['_remoteAddr'] ?? '127.0.0.1';
		$_SERVER['REMOTE_PORT']       = $parsed['_remotePort'] ?? 0;
		$_SERVER['REQUEST_TIME']      = time();
		$_SERVER['REQUEST_TIME_FLOAT']= microtime(true);

		// ── HTTPS detection (direct TLS or proxy header) ──
		$isHttps = !empty(self::$tlsSocket);
		$fwdProto = $parsed['headers']['x-forwarded-proto'] ?? '';
		if (strtolower($fwdProto) === 'https') $isHttps = true;
		// CloudFront
		$cfProto = $parsed['headers']['cloudfront-forwarded-proto'] ?? '';
		if (strtolower($cfProto) === 'https') $isHttps = true;
		// Cloudflare
		$cfVisitor = $parsed['headers']['cf-visitor'] ?? '';
		if (strpos($cfVisitor, '"https"') !== false) $isHttps = true;
		$_SERVER['REQUEST_SCHEME']    = $isHttps ? 'https' : 'http';
		$_SERVER['HTTPS']             = $isHttps ? 'on' : '';

		// ── Request headers → HTTP_* ────────────────────
		// All request headers become HTTP_HEADERNAME (uppercase, hyphens→underscores)
		foreach ($parsed['headers'] as $k => $v) {
			$_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
		}
		// Content-Type and Content-Length are special (no HTTP_ prefix per CGI spec)
		if (isset($parsed['headers']['content-type']))
			$_SERVER['CONTENT_TYPE'] = $parsed['headers']['content-type'];
		if (isset($parsed['headers']['content-length']))
			$_SERVER['CONTENT_LENGTH'] = $parsed['headers']['content-length'];

		// ── Basic auth parsing ──────────────────────────
		$auth = $parsed['headers']['authorization'] ?? '';
		if (stripos($auth, 'Basic ') === 0) {
			$decoded = base64_decode(substr($auth, 6));
			if ($decoded && strpos($decoded, ':') !== false) {
				list($user, $pass) = explode(':', $decoded, 2);
				$_SERVER['PHP_AUTH_USER'] = $user;
				$_SERVER['PHP_AUTH_PW'] = $pass;
				$_SERVER['AUTH_TYPE'] = 'Basic';
			}
		} elseif (stripos($auth, 'Bearer ') === 0) {
			$_SERVER['HTTP_AUTHORIZATION'] = $auth; // already set by loop
			$_SERVER['AUTH_TYPE'] = 'Bearer';
		}

		// ── $_COOKIE ────────────────────────────────────
		$_COOKIE = array();
		$cookieHeader = $parsed['headers']['cookie'] ?? '';
		if ($cookieHeader) {
			$pairs = explode(';', $cookieHeader);
			foreach ($pairs as $pair) {
				$pair = trim($pair);
				if ($pair === '') continue;
				$eqPos = strpos($pair, '=');
				if ($eqPos === false) continue;
				$name = urldecode(trim(substr($pair, 0, $eqPos)));
				$value = urldecode(trim(substr($pair, $eqPos + 1)));
				$_COOKIE[$name] = $value;
			}
		}

		// ── Framework compatibility init (before body parsing) ──
		$compatEnabled = class_exists('Q_WebServer_Compat', false)
			&& !Q_Config::get('Q', 'compat', 'skipSourceCodeTransform', false);
		if ($compatEnabled) {
			Q_WebServer_Compat::setRequestHeaders($parsed['headers'] ?? array());
			Q_WebServer_Compat::init();
			// URL rewrite: route non-file requests to front controller
			$rewritten = Q_WebServer_Compat::rewriteUrl(
				$parsed['path'], self::$rootDir
			);
			if ($rewritten) {
				$scriptPath = $rewritten;
			}
		}

		// ── $_GET, $_POST, $_FILES, $_REQUEST ───────────
		$_GET = $_POST = $_REQUEST = $_FILES = array();
		if ($parsed['query']) parse_str($parsed['query'], $_GET);
		$ct = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
		$rawBody = $parsed['body'] ?? '';
		if (strpos($ct, 'application/x-www-form-urlencoded') !== false) {
			parse_str($rawBody, $_POST);
		} elseif (strpos($ct, 'application/json') !== false) {
			$_POST = json_decode($rawBody, true) ?: array();
		} elseif (strpos($ct, 'multipart/form-data') !== false) {
			$origCt = $parsed['headers']['content-type'] ?? $_SERVER['CONTENT_TYPE'] ?? '';
			if ($compatEnabled) {
				Q_WebServer_Compat::parseMultipart($rawBody, $origCt);
			} else {
				self::parseMultipart($origCt, $rawBody, $_POST, $_FILES);
			}
		}
		$_REQUEST = array_merge($_COOKIE, $_GET, $_POST); // PHP default order

		// Make raw body available via Q_Request::input() and php://input
		Q_WebServer_State::setInput($rawBody);
		if (class_exists('Q_Request', false)) {
			if (property_exists('Q_Request', 'input')) Q_Request::$input = $rawBody;
		}

		// Apply per-app sandbox (open_basedir + shell gate, no setuid in-process)
		if (class_exists('Q_WebServer_Sandbox', false) && self::$currentHostConfig) {
			Q_WebServer_Sandbox::apply(self::$currentHostConfig, rtrim(self::$rootDir, DS));
		}

		// Clear any stale headers and output from previous in-process requests,
		// then start fresh output buffering. This prevents "headers already sent"
		// errors when scripts call header() after prior output leaked through.
		while (ob_get_level()) ob_end_clean();
		@header_remove();
		@http_response_code(200);
		Q_WebServer::clearResponseState();
		if (class_exists('Q_Response', false)) Q_WebServer_State::clear();

		// Capture in a NON-REMOVABLE buffer for Platform mode.
		//
		// Q_Dispatcher::dispatch() unwinds through Q_OutputBuffer::endFlush(),
		// which calls @ob_end_flush() down to and including our level. A normal
		// buffer is destroyed by that: its contents go to the process's STDOUT
		// and there is nothing left to send. The visible symptom was every
		// application error under --app arriving as "200 with an empty body"
		// while the rendered error page appeared in the server's log.
		//
		// Passing flags=0 (not PHP_OUTPUT_HANDLER_REMOVABLE) makes
		// ob_end_flush()/ob_end_clean() fail on this buffer instead, so it
		// survives however the Platform chooses to unwind. We read it with
		// ob_get_contents(), which works on a protected buffer.
		//
		// For standalone mode (no Q_Dispatcher), use a FLUSHABLE buffer
		// so SSE/streaming scripts can call flush() and have output reach
		// the client incrementally.
		$isStandalone = !class_exists('Q_Dispatcher', false);
		$_streamingClient = $parsed['_client'] ?? null; // set by handlePhp fork child
		$_streamingHeadersSent = false;

		if ($isStandalone && $_streamingClient) {
			// Standalone fork child: use a buffer that can detect streaming.
			// When the script calls flush(), PHP calls ob_flush() which triggers
			// the callback with PHP_OUTPUT_HANDLER_FLUSH flag.
			// With chunk_size=4096, output accumulates until flush() is called.
			ob_start(function ($chunk, $phase) use (
				$_streamingClient, &$_streamingHeadersSent, $parsed
			) {
				// PHP_OUTPUT_HANDLER_FLUSH = 4, PHP_OUTPUT_HANDLER_FINAL = 8
				$isFlushing = ($phase & PHP_OUTPUT_HANDLER_FLUSH)
					|| ($phase & PHP_OUTPUT_HANDLER_FINAL);

				if (!Q_WebServer_State::isStreaming()) {
					// Not streaming — return false to leave buffer unmodified.
					// Returning the $chunk would REPLACE the buffer on every
					// 4096-byte trigger, losing all previous output.
					return false;
				}

				// Streaming mode active
				if (!$_streamingHeadersSent && strlen($chunk) > 0) {
					$_streamingHeadersSent = true;
					$parsed['_streamingSent'] = true;
					$status = Q_WebServer::responseCode() ?: 200;
					$hdrs = Q_WebServer::getResponseHeaders();
					$hdrs['Transfer-Encoding'] = 'chunked';
					if (!isset($hdrs['Cache-Control'])) $hdrs['Cache-Control'] = 'no-cache';
					$hdrs['Connection'] = 'keep-alive';
					if (!isset($hdrs['X-Accel-Buffering'])) $hdrs['X-Accel-Buffering'] = 'no';
					foreach (Q_WebServer_State::cookieHeaders() as $ch) {
						$hdrs['Set-Cookie'][] = $ch;
					}
					$out = "HTTP/1.1 $status " . Q_WebServer::statusText($status) . "\r\n";
					foreach ($hdrs as $k => $v) foreach ((array) $v as $__v) $out .= "$k: $__v\r\n";
					$out .= "\r\n";
					@fwrite($_streamingClient, $out);
				}
				if (strlen($chunk) > 0) {
					@fwrite($_streamingClient, dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n");
				}
				if ($phase & PHP_OUTPUT_HANDLER_FINAL) {
					@fwrite($_streamingClient, "0\r\n\r\n");
				}
				return ''; // consume
			}, 0, PHP_OUTPUT_HANDLER_FLUSHABLE | PHP_OUTPUT_HANDLER_CLEANABLE
				| PHP_OUTPUT_HANDLER_REMOVABLE);
		} else {
			// Platform mode or no client socket: non-removable buffer
			ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE); // cleanable, not removable (flags 0 left every page in the buffer, printed at exit)
		}

		$status = 200;
		$headers = array();
		try {
			if (class_exists('Q_Dispatcher', false)) {
				// Full Qbix Platform mode
				Q_Dispatcher::dispatch();
			} else {
				// Standalone mode — execute PHP script directly
				$scriptPath = $parsed['_scriptPath'] ?? $_SERVER['SCRIPT_FILENAME'];
				if (is_file($scriptPath)) {
					include $scriptPath;
				} else {
					$status = 404;
					echo 'Not Found';
				}
			}
			$headers = Q_WebServer::getResponseHeaders();
			$code = http_response_code();
			if ($code && $code !== 200) $status = $code;
			elseif (Q_WebServer::responseCode() !== 200) $status = Q_WebServer::responseCode();

			// Recover the status from the Platform's OWN error state.
			//
			// Q_Response::errorHeaderCode() and Q_Response::code() both publish
			// the status by calling http_response_code()/header(), which the CLI
			// SAPI discards -- so a validation failure that should be a 412 went
			// out with a 200 status line and an error page as its body. An API
			// client reads 200, treats it as success, and parses the error page.
			//
			// The code is not actually lost: it is still on the exception
			// objects in Q_Response::getErrors(), which the Platform declares.
			// Read it from there rather than from PHP's SAPI plumbing.
			if ($status === 200
			and class_exists('Q_Response', false)
			and method_exists('Q_Response', 'getErrors')) {
				try {
					foreach ((array) Q_Response::getErrors() as $err) {
						if (is_object($err) and !empty($err->httpResponseCode)) {
							$status = (int) $err->httpResponseCode;
							break;
						}
					}
				} catch (\Throwable $e) { /* never let error reporting throw */ }
			}

			// Cookies: Q_Response::setCookie() stores them.
			// Headers::processResponse() reads them via cookieHeaders()
			// and emits Set-Cookie headers when assembling the response.
			// No action needed here.
		} catch (\Throwable $e) {
			$status = 500;
			if (ob_get_level()) ob_clean();
			echo json_encode(array('error' => $e->getMessage()));
			$headers['Content-Type'] = 'application/json';
		}
		// ob_get_contents() reads a non-removable buffer; ob_get_clean() would
		// return false on it. Record the content for the shutdown handler in
		// case the Platform exits before we return, then drop the buffer.
		$body = '';
		if (ob_get_level()) {
			$body = (string) ob_get_contents();
			@ob_clean();
		}
		self::$_capturedOutput = '';
		while (@ob_end_clean()) { /* drop any buffers we can */ }
		@header_remove();

		// Fix 1: Clean up upload temp files
		self::cleanupUploadFiles();

		// Fix 3: Restore native php:// stream wrapper
		if (class_exists('Q_Request', false)) {
			Q_WebServer_State::restoreInput();
		}

		// Shut down framework compatibility layer (cleanup temp files, close sessions)
		if (class_exists('Q_WebServer_Compat', false) && !Q_Config::get("Q", "compat", "skipSourceCodeTransform", false)) {
			Q_WebServer_Compat::shutdown();
		}

		require_once __DIR__ . '/WebServer/State.php';
		Q_WebServer_State::resetSession();

		list($_SERVER, $_GET, $_POST, $_REQUEST, $_COOKIE) = $saved;

		// Process Merkle cache headers (strips X-Q-Cache-* from response)
		if (Q_WebServer_Cache_Components::enabled()) {
			$pageKey = $parsed['path'] . '?' . ($parsed['query'] ?? '');
			Q_WebServer_Cache_Components::processResponseHeaders($pageKey, $headers);
		}

		// Default Content-Type. A script that never calls header() leaves none set,
		// so we were emitting a 200 with NO Content-Type at all — browsers sniff and
		// strict clients reject. Error paths set it explicitly, which is why this only
		// ever bit successful PHP dispatches, such as the app's own home page.
		$hasContentType = false;
		foreach ($headers as $_hk => $_hv) {
			if (strcasecmp($_hk, 'Content-Type') === 0) { $hasContentType = true; break; }
		}
		if (!$hasContentType && $status != 204 && $status != 304) {
			$headers['Content-Type'] = 'text/html; charset=utf-8';
		}
		// Carry the request method so processResponse() can honour HEAD.
		$_method = $parsed['method'] ?? 'GET';
		return compact('status', 'body', 'headers', '_method');
	}

	// ── Request parsing ──────────────────────────────────

	static function parseRequest($raw)
	{
		$headerEnd = strpos($raw, "\r\n\r\n");
		$headerBlock = substr($raw, 0, $headerEnd);
		$body = substr($raw, $headerEnd + 4);

		// Trim body to Content-Length if present (prevents pipelined
		// request data from bleeding into this request's body)
		if (preg_match('/content-length:\s*(\d+)/i', $headerBlock, $_clm)) {
			$cl = (int) $_clm[1];
			if (strlen($body) > $cl) {
				$body = substr($body, 0, $cl);
			}
		}

		// Fast request line parse
		$rlEnd = strpos($headerBlock, "\r\n");
		$requestLine = $rlEnd !== false ? substr($headerBlock, 0, $rlEnd) : $headerBlock;

		if (!preg_match('#^(\w+)\s+([^\s]+)\s+HTTP/(\d\.\d)#', $requestLine, $m)) {
			return array(
				'method' => 'GET', 'uri' => '/', 'path' => '/',
				'query' => '', 'headers' => array(), 'body' => '',
				'httpVersion' => '1.0', '_malformed' => true
			);
		}

		// Issue #1: HTTP methods are case-sensitive per RFC 9110 §9.1.
		// Standard methods are uppercase. We reject non-standard casing
		// with 501 Not Implemented (same as nginx/Apache behavior).
		$method = $m[1];
		$knownMethods = array('GET','HEAD','POST','PUT','DELETE','PATCH','OPTIONS','TRACE','CONNECT');
		if (!in_array($method, $knownMethods, true)) {
			// Check if it's a known method with wrong case
			if (in_array(strtoupper($method), $knownMethods, true)) {
				return array(
					'method' => $method, 'uri' => $m[2], 'path' => '/',
					'query' => '', 'headers' => array(), 'body' => '',
					'httpVersion' => $m[3], '_badMethod' => true
				);
			}
			// Unknown method — allow it through (extensions are valid per RFC)
		}

		$uri = $m[2];
		$httpVersion = $m[3];

		// Fast path parsing — avoid parse_url for simple paths
		$qPos = strpos($uri, '?');
		if ($qPos !== false) {
			$path = urldecode(substr($uri, 0, $qPos));
			$query = substr($uri, $qPos + 1);
		} else {
			$path = urldecode($uri);
			$query = '';
		}
		// Collapse double slashes
		if (strpos($path, '//') !== false) {
			$path = preg_replace('#/+#', '/', $path);
		}

		// Issue #2: RFC-compliant header parsing
		$headers = array();
		$rawHeaders = array();
		$hostCount = 0;
		$pos = $rlEnd !== false ? $rlEnd + 2 : strlen($headerBlock);
		$len = strlen($headerBlock);
		while ($pos < $len) {
			$nlPos = strpos($headerBlock, "\r\n", $pos);
			if ($nlPos === false) $nlPos = $len;

			// Check for continuation line (starts with SP or TAB) — obs-fold, RFC 9110 §5.2
			$firstChar = $pos < $len ? $headerBlock[$pos] : '';
			if (($firstChar === ' ' || $firstChar === "\t") && !empty($lastKey)) {
				// Append to previous header value
				$continuation = trim(substr($headerBlock, $pos, $nlPos - $pos), " \t");
				$headers[$lastKey] .= ' ' . $continuation;
				$pos = $nlPos + 2;
				continue;
			}

			$colonPos = strpos($headerBlock, ':', $pos);
			if ($colonPos !== false && $colonPos < $nlPos) {
				$k = substr($headerBlock, $pos, $colonPos - $pos);

				// Validate header name — must be a valid token (RFC 9110 §5.1)
				// token = 1*tchar, tchar = letters, digits, !#$%&'*+-.^_`|~
				if (!preg_match('/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]+$/', $k)) {
					// Invalid characters in header name → reject request
					return array(
						'method' => $method, 'uri' => $uri, 'path' => $path,
						'query' => $query, 'headers' => array(), 'body' => '',
						'httpVersion' => $httpVersion, '_badHeaders' => true
					);
				}

				// Trim both sides: SP and HTAB only (RFC 9110 §5.5)
				$v = trim(substr($headerBlock, $colonPos + 1, $nlPos - $colonPos - 1), " \t");

				// Preserve raw header line with original case for getallheaders()
				$rawHeaders[] = $k . ': ' . $v;

				$k = strtolower($k);

				// Duplicate header handling
				if ($k === 'host') {
					$hostCount++;
					if ($hostCount > 1) {
						// Multiple Host headers → reject (RFC 9110 §7.2, common attack vector)
						return array(
							'method' => $method, 'uri' => $uri, 'path' => $path,
							'query' => $query, 'headers' => array(), 'body' => '',
							'httpVersion' => $httpVersion, '_duplicateHost' => true
						);
					}
				}

				// RFC 9110 §5.3: multiple headers → combine with ", "
				// Exceptions: Set-Cookie is special but that's a response header
				if (isset($headers[$k])) {
					$headers[$k] .= ', ' . $v;
				} else {
					$headers[$k] = $v;
				}
				$lastKey = $k;
			}
			$pos = $nlPos + 2;
		}

		// HTTP/1.0 defaults to Connection: close
		if ($httpVersion === '1.0' && !isset($headers['connection'])) {
			$headers['connection'] = 'close';
		}

		// Decode chunked transfer-encoding
		if (isset($headers['transfer-encoding'])
			&& stripos($headers['transfer-encoding'], 'chunked') !== false
			&& $body
		) {
			$decoded = '';
			$pos = 0;
			while ($pos < strlen($body)) {
				$nlPos = strpos($body, "\r\n", $pos);
				if ($nlPos === false) break;
				$chunkSize = hexdec(substr($body, $pos, $nlPos - $pos));
				if ($chunkSize === 0) break;
				$pos = $nlPos + 2;
				$decoded .= substr($body, $pos, $chunkSize);
				$pos += $chunkSize + 2; // skip chunk data + \r\n
			}
			$body = $decoded;
			unset($headers['transfer-encoding']);
			$headers['content-length'] = (string) strlen($body);
		}

		return compact('method', 'uri', 'path', 'query', 'headers', 'body', 'httpVersion', 'rawHeaders');
	}

	/**
	 * Parse multipart/form-data body into $_POST and $_FILES arrays.
	 * Handles file uploads by writing to temp files (same as php-fpm).
	 * @method parseMultipart
	 * @static
	 * @param {string} $contentType Full Content-Type header value
	 * @param {string} $body Raw request body
	 * @param {array} &$post Populated with form field values
	 * @param {array} &$files Populated with file upload entries
	 */
	static function parseMultipart($contentType, $body, &$post, &$files)
	{
		// Check if file uploads are enabled
		if (!self::$fileUploads) {
			// Parse form fields only, skip files
		}

		// Extract boundary from Content-Type
		if (!preg_match('/boundary=(?:"([^"]+)"|([^\s;]+))/i', $contentType, $bm)) {
			return;
		}
		$boundary = '--' . ($bm[1] ?: $bm[2]);
		$endBoundary = $boundary . '--';

		$parts = explode($boundary, $body);
		array_shift($parts); // before first boundary
		$fileCount = 0;

		foreach ($parts as $part) {
			$part = ltrim($part, "\r\n");
			if ($part === '--' || $part === "--\r\n" || $part === '') continue;
			if (strpos($part, '--') === 0) continue; // end boundary

			// Split headers from body
			$headerEnd = strpos($part, "\r\n\r\n");
			if ($headerEnd === false) continue;

			$headerBlock = substr($part, 0, $headerEnd);
			$partBody = substr($part, $headerEnd + 4);
			// Remove trailing \r\n
			if (substr($partBody, -2) === "\r\n") {
				$partBody = substr($partBody, 0, -2);
			}

			// Parse part headers
			$partHeaders = array();
			foreach (explode("\r\n", $headerBlock) as $line) {
				$colonPos = strpos($line, ':');
				if ($colonPos !== false) {
					$k = strtolower(trim(substr($line, 0, $colonPos)));
					$v = trim(substr($line, $colonPos + 1));
					$partHeaders[$k] = $v;
				}
			}

			$disp = $partHeaders['content-disposition'] ?? '';
			if (strpos($disp, 'form-data') === false) continue;

			// Extract name
			$name = null;
			if (preg_match('/\bname="([^"]*)"/', $disp, $nm)) {
				$name = $nm[1];
			} elseif (preg_match("/\bname='([^']*)'/", $disp, $nm)) {
				$name = $nm[1];
			}
			if ($name === null) continue;

			// Check if it's a file upload
			$filename = null;
			if (preg_match('/\bfilename="([^"]*)"/', $disp, $fm)) {
				$filename = $fm[1];
			} elseif (preg_match("/\bfilename='([^']*)'/", $disp, $fm)) {
				$filename = $fm[1];
			}

			if ($filename !== null) {
				// Enforce file upload limits
				if (!self::$fileUploads) continue; // uploads disabled
				$fileCount++;
				if ($fileCount > self::$maxFileUploads) continue; // too many files

				$error = UPLOAD_ERR_OK;
				if (strlen($partBody) > self::$maxUploadSize) {
					$error = UPLOAD_ERR_INI_SIZE;
					$partBody = ''; // don't write oversized file
				}

				// File upload — write to temp file
				$tmpPath = tempnam(sys_get_temp_dir(), 'qbix_upload_');
				if ($error === UPLOAD_ERR_OK) {
					file_put_contents($tmpPath, $partBody);
				}
				self::$uploadTempFiles[] = $tmpPath;

				$fileEntry = array(
					'name'     => $filename,
					'type'     => $partHeaders['content-type'] ?? 'application/octet-stream',
					'tmp_name' => $tmpPath,
					'error'    => $error,
					'size'     => strlen($partBody),
				);

				// Handle array notation: files[0], files[photo], etc.
				if (preg_match('/^([^\[]+)\[([^\]]*)\]$/', $name, $am)) {
					$files[$am[1]]['name'][$am[2]] = $fileEntry['name'];
					$files[$am[1]]['type'][$am[2]] = $fileEntry['type'];
					$files[$am[1]]['tmp_name'][$am[2]] = $fileEntry['tmp_name'];
					$files[$am[1]]['error'][$am[2]] = $fileEntry['error'];
					$files[$am[1]]['size'][$am[2]] = $fileEntry['size'];
				} else {
					$files[$name] = $fileEntry;
				}
			} else {
				// Regular form field
				// Handle array notation: tags[], data[key], etc.
				if (preg_match('/^([^\[]+)\[([^\]]*)\]$/', $name, $am)) {
					if ($am[2] === '') {
						$post[$am[1]][] = $partBody;
					} else {
						$post[$am[1]][$am[2]] = $partBody;
					}
				} else {
					$post[$name] = $partBody;
				}
			}
		}
	}

	// ── Response helpers ─────────────────────────────────

	/**
	 * The config files merged into Q_Config at startup and on reload.
	 *
	 * The panel writes its settings (domains served, apps, cache) to
	 * Q_WebServer_Panel::panelConfigPath(), which is under APP_DIR or the data
	 * directory and is NOT necessarily "local/panel.json" relative to the
	 * working directory the server was started from. Loading only the relative
	 * path meant a domain set up in the panel worked until the server was
	 * restarted, and then fell back to the welcome page. Both are included here,
	 * de-duplicated by real path.
	 *
	 * @method configFileList
	 * @static
	 * @private
	 * @return {array} Paths of the existing files, in merge order
	 */
	private static function configFileList()
	{
		$candidates = array('local/app.json', 'local/panel.json', 'config/app.json');
		if (class_exists('Q_WebServer_Panel', true)
			&& method_exists('Q_WebServer_Panel', 'panelConfigPath')
		) {
			try {
				$candidates[] = Q_WebServer_Panel::panelConfigPath();
			} catch (Exception $e) {
			}
		}
		$out = array();
		$seen = array();
		foreach ($candidates as $c) {
			if (!is_string($c) || $c === '' || !is_file($c)) continue;
			$real = realpath($c) ?: $c;
			if (isset($seen[$real])) continue;
			$seen[$real] = true;
			$out[] = $c;
		}
		return $out;
	}

	/**
	 * Normalize panel.json config before merging into Q_Config.
	 * Panel.json stores 'domains' at the top level, but routing
	 * expects them at Q.webserver.domains. This moves them.
	 * @method normalizePanelConfig
	 * @static
	 * @private
	 * @param {array} &$data Config data (modified in place)
	 */
	private static function normalizePanelConfig(&$data)
	{
		if (!empty($data['domains']) && is_array($data['domains'])) {
			// Move flat 'domains' to Q.webserver.domains
			if (!isset($data['Q'])) $data['Q'] = array();
			if (!isset($data['Q']['webserver'])) $data['Q']['webserver'] = array();
			if (!isset($data['Q']['webserver']['domains'])) {
				$data['Q']['webserver']['domains'] = array();
			}
			foreach ($data['domains'] as $name => $conf) {
				$data['Q']['webserver']['domains'][$name] = $conf;
			}
			unset($data['domains']);
		}
	}

	/**
	 * Make phpinfo() output presentable.
	 *
	 * The CLI-family SAPIs, phpmicro among them, make phpinfo() emit plain
	 * text rather than the HTML page mod_php produces, and no ini setting
	 * changes that. Q_WebServer_PhpInfo parses the text back into tables;
	 * output that is already markup comes back untouched.
	 *
	 * @method phpinfoHtml
	 * @static
	 * @param {string} $out Raw phpinfo() output
	 * @return {string}
	 */
	static function phpinfoHtml($out)
	{
		return Q_WebServer_PhpInfo::render($out);
	}

	/**
	 * Default security headers applied to every response.
	 * Override via Q.webserver.securityHeaders config. Set a header to
	 * false or null to suppress it. The defaults follow OWASP recommendations.
	 * @property $securityHeaders
	 * @static
	 */
	static $securityHeaders = null;

	/**
	 * Build the security-headers string once (lazy, cached).
	 * @method securityHeaderString
	 * @static
	 * @return string Pre-built "\r\n"-terminated header lines (empty string if all suppressed)
	 */
	static function securityHeaderString()
	{
		static $cached = null;
		if ($cached !== null) return $cached;

		$defaults = array(
			'X-Content-Type-Options' => 'nosniff',
			'X-Frame-Options' => 'SAMEORIGIN',
			'Referrer-Policy' => 'strict-origin-when-cross-origin',
			'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
		);
		// HSTS is only added when the server is actually serving HTTPS,
		// to avoid locking out plain-HTTP dev setups.
		if (self::$httpsPort) {
			$defaults['Strict-Transport-Security'] = 'max-age=63072000; includeSubDomains';
		}

		$overrides = Q_Config::get('Q', 'webserver', 'securityHeaders', array());
		$merged = array_merge($defaults, $overrides);

		$out = '';
		foreach ($merged as $k => $v) {
			if ($v === false || $v === null || $v === '') continue;
			$out .= "$k: $v\r\n";
		}
		$cached = $out;
		return $cached;
	}

	/**
	 * Connection facts the relay routes need: the socket peer (for the trusted-proxy check), the
	 * client IP after proxy resolution, and whether this connection arrived on the TLS listener.
	 */
	private static function relayRouteContext($client, $parsed)
	{
		$key = (int) $client;
		$direct = self::$clientInfo[$key]['ip'] ?? ($parsed['clientIp'] ?? '');
		$tls = false;
		if (self::$tlsSocket) {
			$local = @stream_socket_get_name($client, false);
			$listen = @stream_socket_get_name(self::$tlsSocket, false);
			if ($local && $listen) {
				$tls = substr(strrchr($local, ':'), 1) === substr(strrchr($listen, ':'), 1);
			}
		}
		return array('directIp' => $direct, 'clientIp' => $parsed['clientIp'] ?? $direct, 'isTls' => $tls);
	}

	/** What the welcome page needs to know about this request; read by src/Q/welcome.php. */
	public static $welcome = array();

	/**
	 * The welcome page, for a host with nothing of its own to show at "/": no app for the domain,
	 * an app with no index file yet, or the bare default root. It says which of those this is, links to
	 * the main site when the host is a branch, and offers the next steps, including in the prompts of
	 * the chatbot buttons.
	 *
	 * @method renderWelcome
	 * @static
	 * @param {array} $parsed The parsed request
	 * @param {string} $reason 'default', 'unclaimed' (no app for this domain), 'empty' (an app with no index file) or 'nobranch' (a subdomain of an app's domain with no branch of that name)
	 * @param {array} $extra More context for the page: for 'nobranch', 'sub' and 'main'
	 * @return {string} HTML
	 */
	static function renderWelcome($parsed, $reason = 'default', $extra = array())
	{
		$host = preg_replace('/:\d+$/', '', $parsed['headers']['host'] ?? 'localhost');
		$ctx = array('reason' => $reason, 'host' => $host, 'branch' => null) + $extra;
		$b = $parsed['_branchRecord'] ?? null;
		if ($b && empty($b['name']) && !empty($parsed['_branch'])) $b['name'] = $parsed['_branch'];
		if ($b && !empty($b['name'])) {
			$main = $b['appHost'] ?? '';
			if ($main === '' && !empty($b['subdomain']) && strpos($host, $b['subdomain'] . '.') === 0) {
				$main = substr($host, strlen($b['subdomain']) + 1);
			}
			$ctx['branch'] = array('name' => $b['name'], 'main' => $main);
		}
		self::$welcome = $ctx;
		$welcome = __DIR__ . DS . 'welcome.php';
		if (!is_file($welcome)) {
			return self::welcomePageHtml($host, Q_Config::get('Q', 'webserver', 'panel', 'path', '/Q/panel'));
		}
		ob_start();
		include $welcome;
		return ob_get_clean();
	}

	/**
	 * The page for a domain that has an app (a root folder) but no index.php or index.html at its top.
	 * @method noIndexHtml
	 * @static
	 * @private
	 * @param {string} $dir The folder being served
	 * @return {string} HTML
	 */
	private static function noIndexHtml($dir)
	{
		$d = htmlspecialchars((string) $dir, ENT_QUOTES, 'UTF-8');
		$panel = htmlspecialchars((string) Q_Config::get('Q', 'webserver', 'panel', 'path', '/Q/panel'), ENT_QUOTES, 'UTF-8');
		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<title>No index file</title><style>body{font-family:-apple-system,BlinkMacSystemFont,sans-serif;max-width:560px;margin:15vh auto;padding:0 20px;color:#333;line-height:1.6}'
			. 'code{background:#eee;padding:1px 5px;border-radius:3px;word-break:break-all}@media(prefers-color-scheme:dark){body{background:#111520;color:#d0d4dc}code{background:#1a1f2e}}</style></head><body>'
			. '<h1>Nothing to show here yet</h1>'
			. '<p>This domain is set up to serve <code>' . $d . '</code>, but there is no <code>index.php</code> or <code>index.html</code> in it.</p>'
			. '<p>Check the folder, or pick another app for this domain in the <a href="' . $panel . '#domains">control panel</a>.</p></body></html>';
	}

	/**
	 * Generate the welcome page HTML for an unknown/unconfigured domain.
	 * Shown when a request arrives for a domain with no app configured.
	 * @param string $host The domain name
	 * @param string $panelPath The panel URL path
	 * @return string HTML
	 */
	private static function welcomePageHtml($host, $panelPath)
	{
		$h = htmlspecialchars($host, ENT_QUOTES, 'UTF-8');
		$p = htmlspecialchars($panelPath, ENT_QUOTES, 'UTF-8');
		return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Welcome — Qbix Server</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;
background:#0d1117;color:#c9d1d9;display:flex;align-items:center;justify-content:center;
min-height:100vh;padding:24px}
.wrap{max-width:540px;text-align:center}
.logo{width:64px;height:64px;margin:0 auto 24px;opacity:.8}
h1{font-size:24px;font-weight:600;margin-bottom:8px;color:#e6edf3}
.domain{color:#58a6ff;font-weight:500}
p{color:#8b949e;line-height:1.6;margin-top:12px}
.btn{display:inline-block;margin-top:24px;padding:10px 24px;
background:#238636;color:#fff;border-radius:6px;text-decoration:none;
font-weight:500;font-size:14px;transition:background .15s}
.btn:hover{background:#2ea043}
.footer{margin-top:40px;font-size:12px;color:#484f58}
</style>
</head>
<body>
<div class="wrap">
<svg class="logo" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
<circle cx="50" cy="50" r="45" stroke="#58a6ff" stroke-width="3" opacity=".6"/>
<text x="50" y="58" text-anchor="middle" fill="#58a6ff" font-size="28" font-weight="700" font-family="sans-serif">Q</text>
</svg>
<h1>Welcome to Qbix Server</h1>
<p>The domain <span class="domain">{$h}</span> is hosted here but no app has been configured for it yet.</p>
<p>Open the control panel to set up this domain.</p>
<a class="btn" href="{$p}#domains">Open Control Panel</a>
<div class="footer">Powered by Qbix Server</div>
</div>
</body>
</html>
HTML;
	}

	/**
	 * Whether the default web root has something to serve at "/": an index file.
	 * @method defaultRootHasSite
	 * @static
	 * @private
	 * @return {boolean}
	 */
	private static function isDomainName($host)
	{
		$host = strtolower(trim((string) $host, '[]'));
		if ($host === '' || $host === 'localhost' || substr($host, -10) === '.localhost') return false;
		if (filter_var($host, FILTER_VALIDATE_IP)) return false;
		return strpos($host, '.') !== false;
	}

	private static function defaultRootHasSite()
	{
		foreach (array('index.php', 'index.html', 'index.htm') as $f) {
			if (is_file(self::$rootDir . $f)) return true;
		}
		return false;
	}

	static function sendResponse($client, $status, $body, $type = 'text/plain; charset=utf-8', $extra = array())
	{
		self::$lastStatus = $status;
		self::$lastBody = $body;

		// For error statuses with plain-text bodies, upgrade to styled HTML
		// error page (supports user overrides via errors/$code.php|html).
		if ($status >= 400 && $type === 'text/plain; charset=utf-8'
			&& !isset($extra['_skipErrorPage'])
		) {
			$body = self::renderErrorPage($status, (string) $body);
			$type = 'text/html; charset=utf-8';
		}
		unset($extra['_skipErrorPage']);

		$body = (string) $body;

		// Inject client metrics script into HTML responses
		if ($status === 200
			&& class_exists('Q_WebServer_ClientMetrics', false)
			&& Q_WebServer_ClientMetrics::enabled()
		) {
			$body = Q_WebServer_ClientMetrics::injectScript($body, $type);
		}
		// Inject SafeScript browser runtime for DOM membrane
		if ($status === 200 && class_exists('Q_WebServer_SafeScript', false)) {
			$body = Q_WebServer_SafeScript::injectBrowserRuntime($body, $type);
		}

		self::$lastBytes = strlen($body);
		static $serverTag = null;
		if ($serverTag === null) {
			$serverTag = 'QbixServer/' . (defined('QBIX_SERVER_VERSION') ? QBIX_SERVER_VERSION : '1.0');
		}
		$conn = $extra['Connection'] ?? 'keep-alive';
		unset($extra['Connection']);
		$out = "HTTP/1.1 $status " . (Q_WebServer::statusText($status))
			. "\r\nServer: $serverTag"
			. "\r\nContent-Type: $type\r\nContent-Length: " . strlen($body)
			. "\r\nConnection: $conn\r\n"
			. self::securityHeaderString();
		foreach ($extra as $k => $v) $out .= "$k: $v\r\n";
		self::writeAll($client, $out . "\r\n" . $body);
	}

	static function sendRedirect($client, $loc, $permanent = false) {
		$code = $permanent ? 301 : 302;
		$text = $permanent ? 'Moved Permanently' : 'Found';
		self::writeAll($client, "HTTP/1.1 $code $text\r\nLocation: $loc\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
		self::$lastStatus = $code;
	}

	private static function sendNotModified($client, $etag, $mtime, $keepAlive = false) {
		$conn = $keepAlive ? 'keep-alive' : 'close';
		self::writeAll($client, "HTTP/1.1 304 Not Modified\r\nETag: $etag\r\n"
			. "Last-Modified: " . gmdate('D, d M Y H:i:s', $mtime) . " GMT\r\n"
			. "Cache-Control: public, max-age=0, must-revalidate\r\nContent-Length: 0\r\nConnection: $conn\r\n\r\n");
		self::$lastStatus = 304;
	}

	/**
	 * Render an error page. Checks for user override at errors/$code.php
	 * (or errors/$code.html), then falls back to built-in styled page.
	 * @method renderErrorPage
	 * @static
	 * @param {integer} $code HTTP status code
	 * @param {string} $path The requested path (for display)
	 * @return {string} HTML
	 */
	/**
	 * Render a lightweight page for branch subdomains that have no index file.
	 * Shows the branch name and a hint to upload an index.html.
	 */
	static function renderBranchNoIndex($branchName)
	{
		$panelUrl = '/Q/panel';
		$filesUrl = '/Q/files';
		return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>{$branchName}</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f8f9fb;color:#1a1d23}
.card{background:#fff;border-radius:16px;box-shadow:0 4px 24px rgba(0,0,0,.08);padding:48px 40px;max-width:440px;width:100%;text-align:center}
.icon{font-size:48px;margin-bottom:16px}
h1{font-size:1.3rem;margin-bottom:8px;font-weight:700}
p{color:#666;font-size:.95rem;line-height:1.5;margin-bottom:16px}
code{background:#f0f1f4;padding:2px 8px;border-radius:4px;font-size:.88rem}
.btns{display:flex;gap:10px;justify-content:center;margin-top:20px;flex-wrap:wrap}
a.btn{text-decoration:none;padding:10px 20px;border-radius:8px;font-size:.9rem;font-weight:600;transition:all .2s}
.btn-primary{background:#4a90e2;color:#fff}.btn-primary:hover{background:#3a7fd2}
.btn-ghost{background:#f0f1f4;color:#333}.btn-ghost:hover{background:#e4e6ea}
@media(prefers-color-scheme:dark){
  body{background:#0e1117}
  .card{background:#1a1f2c;box-shadow:0 4px 24px rgba(0,0,0,.3)}
  h1{color:#e6edf3}p{color:#8b949e}
  code{background:#252b3b;color:#79c0ff}
  .btn-ghost{background:#252b3b;color:#c9d1d9}.btn-ghost:hover{background:#30363d}
}
</style>
</head>
<body>
<div class="card">
  <div class="icon">🌱</div>
  <h1>Branch: {$branchName}</h1>
  <p>This branch is live but doesn't have an <code>index.html</code> or <code>index.php</code> yet.</p>
  <p>Upload one through the file manager or push it from your local environment.</p>
  <div class="btns">
    <a href="{$filesUrl}" class="btn btn-primary">📁 Open Files</a>
    <a href="{$panelUrl}" class="btn btn-ghost">⚙ Panel</a>
  </div>
</div>
</body>
</html>
HTML;
	}

	static function renderErrorPage($code, $path = '')
	{
		$safe = htmlspecialchars($path, ENT_QUOTES);

		// Check user overrides: errors/404.php, errors/404.html
		foreach (Q_WebServer::paths() as $base) {
			$phpFile = $base . DS . 'errors' . DS . $code . '.php';
			if (file_exists($phpFile)) {
				ob_start();
				$_code = $code; $_path = $path;
				include $phpFile;
				return ob_get_clean();
			}
			$htmlFile = $base . DS . 'errors' . DS . $code . '.html';
			if (file_exists($htmlFile)) {
				return file_get_contents($htmlFile);
			}
		}

		// Built-in error pages — localized via Q_Text
		$text = Q_Text::get('Q/server');
		$titles = $text['errors']['titles'] ?? array();
		$messages = $text['errors']['messages'] ?? array();

		$title = $titles[(string) $code] ?? ($titles['default'] ?? 'Error');
		$rawMsg = $messages[(string) $code] ?? ($messages['default'] ?? 'An unexpected error occurred.');
		$msg = Q_Text::interpolate($rawMsg, array('path' => $safe));

		$backToHome = $text['errors']['backToHome'] ?? 'Back to home';
		$serverName = $text['server']['name'] ?? 'Qbix Server';
		$lang = Q_Text::$language ?: 'en';
		$dir = in_array($lang, array('ar', 'he', 'fa', 'ur')) ? ' dir="rtl"' : '';

		return '<!DOCTYPE html><html lang="' . $lang . '"' . $dir . '><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1">'
			. "<title>{$code} {$title}</title>"
			. '<style>'
			. '*{margin:0;padding:0;box-sizing:border-box}'
			. 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;'
			. 'min-height:100vh;display:flex;align-items:center;justify-content:center;'
			. 'background:#f8f9fa;color:#333}'
			. '.c{text-align:center;padding:40px 20px;max-width:480px}'
			. '.logo{width:40px;height:auto;margin-bottom:12px;opacity:.35}'
			. '.n{font-size:100px;font-weight:700;color:#e0e0e0;line-height:1}'
			. '.t{font-size:18px;margin:12px 0 8px;font-weight:600}'
			. '.m{color:#888;line-height:1.5;font-size:14px}'
			. '.m code{background:#eee;padding:2px 6px;border-radius:3px;font-size:13px;word-break:break-all}'
			. '.b{margin-top:20px}'
			. '.b a{color:#4a9eff;text-decoration:none;font-size:14px}'
			. '.b a:hover{text-decoration:underline}'
			. '.f{margin-top:28px;color:#ccc;font-size:11px}'
			. '@media(max-width:500px){.n{font-size:72px}.t{font-size:16px}.m{font-size:13px}}'
			. '</style></head><body>'
			. '<div class="c">'
			. '<img class="logo" src="/Q/logo.png" alt="">'
			. "<div class=\"n\">{$code}</div>"
			. "<div class=\"t\">{$title}</div>"
			. "<div class=\"m\">{$msg}</div>"
			. '<div class="b"><a href="/">&#x2190; ' . htmlspecialchars($backToHome, ENT_QUOTES) . '</a></div>'
			. ($code == 404 ? '<div class="f"><a href="/llms.txt" style="color:inherit">AI agents: see /llms.txt</a></div>' : '')
			. '<div class="f">' . htmlspecialchars($serverName, ENT_QUOTES) . '</div>'
			. '</div></body></html>';
	}

	private static function render404($path)
	{
		return self::renderErrorPage(404, $path);
	}

	/**
	 * Inject an HTML comment with AI-agent discovery links into the page's <head>.
	 * Only modifies text/html responses; a no-op when disabled in config.
	 */
	static function injectAgentComment($body, $type, $parsed = array())
	{
		if (stripos($type, 'text/html') === false) return $body;
		if (Q_Config::get('Q', 'webserver', 'disableAgentComment', false)) return $body;
		require_once __DIR__ . '/WebServer/Discovery.php';
		$o = Q_WebServer_Discovery::origin($parsed ?: array('headers' => array()));
		$hasMcp = Q_WebServer_Discovery::hasMcp();
		$comment = "\n<!-- [AI agents] This page is served by Qbix Server."
			. "\n     Start here to discover what this host offers:"
			. "\n       llms.txt:    $o/llms.txt"
			. "\n       AI catalog:  $o/.well-known/ai-catalog.json"
			. ($hasMcp ? "\n       MCP server:  $o/mcp  (Streamable HTTP, Bearer token required)" : "")
			. "\n       OpenAPI:     $o/.well-known/openapi.json"
			. "\n     File reads and branch operations require a Bearer token."
			. "\n     Get one from the site owner via the Control Panel: $o/Q/panel#security"
			. "\n-->";
		if (preg_match('/<head(?:\s[^>]*)?>/', $body, $m, PREG_OFFSET_CAPTURE)) {
			$pos = $m[0][1] + strlen($m[0][0]);
			return substr($body, 0, $pos) . $comment . substr($body, $pos);
		}
		if (preg_match('/<!doctype[^>]*>/i', $body, $m, PREG_OFFSET_CAPTURE)) {
			$pos = $m[0][1] + strlen($m[0][0]);
			return substr($body, 0, $pos) . $comment . substr($body, $pos);
		}
		return $comment . "\n" . $body;
	}

	// ── Config validation ────────────────────────────────

	/**
	 * Known config keys under Q.webserver with their expected types.
	 * Used by validateConfig() to warn on typos and invalid values.
	 * @property $configSchema
	 * @static
	 */
	private static $configSchema = array(
		'port'               => 'integer',
		'host'               => 'string',
		'hosts'              => 'array',
		'domains'            => 'array',
		'socket'             => 'string',
		'socketMode'         => 'string',
		'extensions'         => 'array',
		'postMaxSize'        => 'string',
		'uploadMaxFilesize'  => 'string',
		'maxFileUploads'     => 'integer',
		'fileUploads'        => 'boolean',
		'fileCache'          => 'array',
		'branches'           => 'array',
		'safephp'            => 'array',
		'caja'               => 'array',
		'boot'               => 'array',
		'cgi'                => 'array',
		'tls'                => 'array',
		'preload'            => 'array',
		'memoryLimit'        => 'integer',
		'requestTimeout'     => 'integer',
		'hotReload'          => 'boolean',
		'quiet'              => 'boolean',
		'metrics'            => 'array',
		'maxConnections'     => 'integer',
		'timeout'            => 'array',
		'keepAlive'          => 'array',
		'rateLimit'          => 'array',
		'fallback'           => 'string',
		'precompress'        => 'array',
		'listing'            => 'array',
		'accel'              => 'array',
		'workers'            => 'integer',
		'securityHeaders'    => 'array',
		'clientMetrics'      => 'array',
		'pool'               => 'array',
		'panel'              => 'array',
		'trust'              => 'array',
		'log'                => 'array',
		'watchdog'           => 'array',
		'autohost'           => 'array',
		'sockets'            => 'array',
	);

	/**
	 * Validate the Q.webserver config block at startup. Warns to STDERR
	 * on unknown keys (likely typos) and type mismatches (likely mistakes).
	 * Does not throw — config errors are advisory, not fatal.
	 *
	 * @method validateConfig
	 * @static
	 */
	static function validateConfig()
	{
		$ws = Q_Config::get('Q', 'webserver', array());
		if (!is_array($ws)) return;

		foreach ($ws as $key => $value) {
			if (!isset(self::$configSchema[$key])) {
				fwrite(STDERR, "[config] Warning: unknown key Q.webserver.{$key}"
					. " — possible typo? Ignoring.\n");
				continue;
			}

			$expected = self::$configSchema[$key];
			$actual = gettype($value);
			// Coerce: JSON integers may come as strings, arrays may come as objects
			if ($expected === 'integer' && is_numeric($value)) continue;
			if ($expected === 'boolean' && is_bool($value)) continue;
			if ($expected === 'boolean' && ($value === 0 || $value === 1)) continue;
			if ($expected === 'string' && is_string($value)) continue;
			if ($expected === 'array' && is_array($value)) continue;
			if ($actual === $expected) continue;

			fwrite(STDERR, "[config] Warning: Q.webserver.{$key} expects {$expected},"
				. " got {$actual}. Using value anyway.\n");
		}

		// Validate specific sub-keys that matter
		$rl = Q_Config::get('Q', 'webserver', 'rateLimit', array());
		if (is_array($rl)) {
			if (isset($rl['requests']) && (!is_numeric($rl['requests']) || $rl['requests'] < 1)) {
				fwrite(STDERR, "[config] Warning: Q.webserver.rateLimit.requests"
					. " must be a positive number.\n");
			}
			if (isset($rl['window']) && (!is_numeric($rl['window']) || $rl['window'] < 1)) {
				fwrite(STDERR, "[config] Warning: Q.webserver.rateLimit.window"
					. " must be a positive number of seconds.\n");
			}
		}

		$ka = Q_Config::get('Q', 'webserver', 'keepAlive', array());
		if (is_array($ka)) {
			if (isset($ka['max']) && (!is_numeric($ka['max']) || $ka['max'] < 0)) {
				fwrite(STDERR, "[config] Warning: Q.webserver.keepAlive.max"
					. " must be a non-negative integer.\n");
			}
			if (isset($ka['timeout']) && (!is_numeric($ka['timeout']) || $ka['timeout'] < 0)) {
				fwrite(STDERR, "[config] Warning: Q.webserver.keepAlive.timeout"
					. " must be a non-negative number of seconds.\n");
			}
		}

		$ml = Q_Config::get('Q', 'webserver', 'memoryLimit', null);
		if ($ml !== null && (!is_numeric($ml) || $ml < 16)) {
			fwrite(STDERR, "[config] Warning: Q.webserver.memoryLimit={$ml}"
				. " seems too low (in MB). Minimum recommended: 64.\n");
		}
	}

	/**
	 * Render the documentation viewer — a single-page app that fetches
	 * and renders markdown files from /Q/docs/raw/*.
	 */
	private static function renderDocsViewer()
	{
		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Qbix Server — Documentation</title>
<script src="/Q/docs/marked.min.js"></script>
<script>if(typeof marked==="undefined"){marked={parse:function(s){
s=s.replace(/^### (.+)$/gm,"<h3>$1</h3>").replace(/^## (.+)$/gm,"<h2>$1</h2>").replace(/^# (.+)$/gm,"<h1>$1</h1>");
s=s.replace(/\*\*(.+?)\*\*/g,"<strong>$1</strong>").replace(/`([^`]+)`/g,"<code>$1</code>");
s=s.replace(/```[\s\S]*?```/g,function(m){return "<pre>"+m.slice(3,-3).replace(/^\w*\n/,"")+"</pre>"});
s=s.replace(/\[([^\]]+)\]\(([^)]+)\)/g,"<a href=\"$2\">$1</a>");
s=s.replace(/^[-*] (.+)$/gm,"<li>$1</li>").replace(/(<li>[\s\S]+?<\/li>)/g,"<ul>$1</ul>");
s=s.replace(/\n{2,}/g,"</p><p>");return "<p>"+s+"</p>"}}}</script>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#0d1117;color:#c9d1d9;display:flex;min-height:100vh}
a{color:#58a6ff;text-decoration:none}a:hover{text-decoration:underline}
nav{width:260px;min-width:260px;background:#161b22;border-right:1px solid #30363d;padding:20px 16px;overflow-y:auto;position:sticky;top:0;height:100vh}
nav h2{font-size:14px;color:#8b949e;margin:16px 0 8px;text-transform:uppercase;letter-spacing:.5px}
nav a{display:block;padding:6px 10px;border-radius:6px;color:#c9d1d9;font-size:13px;margin:1px 0}
nav a:hover,nav a.active{background:#21262d;text-decoration:none;color:#58a6ff}
nav .logo{font-size:16px;font-weight:700;color:#fff;margin-bottom:16px;display:block}
main{flex:1;max-width:820px;padding:32px 40px;line-height:1.7}
main h1{font-size:28px;border-bottom:1px solid #30363d;padding-bottom:12px;margin-bottom:20px}
main h2{font-size:22px;margin:28px 0 12px;border-bottom:1px solid #21262d;padding-bottom:8px}
main h3{font-size:17px;margin:20px 0 8px}
main p{margin:10px 0}
main pre{background:#161b22;border:1px solid #30363d;border-radius:6px;padding:14px;overflow-x:auto;font-size:13px;line-height:1.5;margin:12px 0}
main code{background:#161b22;padding:2px 6px;border-radius:3px;font-size:87%}
main pre code{background:none;padding:0}
main table{border-collapse:collapse;width:100%;margin:12px 0}
main th,main td{border:1px solid #30363d;padding:8px 12px;text-align:left;font-size:13px}
main th{background:#161b22}
main blockquote{border-left:3px solid #30363d;padding-left:16px;color:#8b949e;margin:12px 0}
main img{max-width:100%}
main ul,main ol{margin:8px 0 8px 24px}
main li{margin:4px 0}
main hr{border:none;border-top:1px solid #30363d;margin:24px 0}
.back{display:inline-block;margin-bottom:16px;font-size:13px;color:#8b949e}
@media(max-width:700px){nav{display:none}main{padding:20px 16px}}
</style></head><body>
<nav>
<a class="logo" href="/Q/docs">⚡ Qbix Server</a>
<div id="nav-links"></div>
<div style="margin-top:24px;padding-top:16px;border-top:1px solid #30363d">
<a href="/Q/dashboard">Dashboard</a>
<a href="/Q/panel">Control Panel</a>
<a href="/Q/health">Health</a>
</div>
</nav>
<main id="content"><p>Loading...</p></main>
<script>
var docTitles = {
  "README.md": "Overview",
  "STARTING.md": "Getting Started",
  "why.md": "Why Not php-fpm?",
  "headers.md": "Server Headers",
  "http.md": "HTTP Mode",
  "websocket.md": "WebSocket & Rooms",
  "routing.md": "Routing",
  "framework.md": "PHP Framework",
  "FRAMEWORKS.md": "Supported Frameworks",
  "configuration.md": "Configuration",
  "running.md": "Running & Building",
  "architecture.md": "Architecture",
  "Mesh.md": "Mesh Protocol",
  "static-files.md": "Static Files",
  "images.md": "Image Processing",
  "sync.md": "Data Sync",
  "mobile.md": "iOS & Android",
  "app-mode.md": "--app Mode & SAPI",
  "dashboard.md": "Dashboard & Panel",
  "COLLABORATION.md": "AI Collaboration",
  "METRICS.md": "Client Metrics",
  "AUTOHOST.md": "Auto-Hosting",
  "deploy.md": "Deploy & Federation",
  "api-discovery.md": "API Discovery",
  "compatibility.md": "Compatibility",
  "BENCHMARKS.md": "Benchmarks",
  "reset.md": "State Reset",
  "TestResults.md": "Test Results",
  "roadmap.md": "Roadmap",
  "license.md": "License"
};
var order = Object.keys(docTitles);

async function init() {
  var r = await fetch("/Q/docs/index.json").then(function(x){return x.json()});
  var nav = document.getElementById("nav-links");
  var html = "";
  if (r.hasReadme) html += \'<a href="#README.md" onclick="load(\\\'README.md\\\');return false">Overview</a>\';
  var sections = {"Getting Started":["STARTING.md","why.md","running.md","configuration.md"],
    "Features":["headers.md","static-files.md","images.md","http.md","websocket.md","routing.md","framework.md","FRAMEWORKS.md","Mesh.md","sync.md","mobile.md"],
    "Operations":["architecture.md","dashboard.md","COLLABORATION.md","METRICS.md","AUTOHOST.md","deploy.md","api-discovery.md"],
    "Reference":["compatibility.md","app-mode.md","BENCHMARKS.md","reset.md","TestResults.md","roadmap.md","license.md"]};
  for (var sec in sections) {
    html += "<h2>"+sec+"</h2>";
    sections[sec].forEach(function(f) {
      if (r.files.indexOf(f) !== -1 || f === "README.md") {
        html += \'<a href="#\'+f+\'" onclick="load(\\\'\'+f+\'\\\');return false">\' + (docTitles[f]||f) + "</a>";
      }
    });
  }
  nav.innerHTML = html;
  var hash = location.hash.slice(1);
  load(hash && (r.files.indexOf(hash)!==-1 || hash==="README.md") ? hash : "README.md");
}

async function load(file) {
  var url = file === "README.md" ? "/Q/docs/raw/README.md" : "/Q/docs/raw/" + file;
  var md = await fetch(url).then(function(r){return r.ok ? r.text() : "# Not found\\n\\nFile `"+file+"` not found."});
  // Fix relative links: [text](docs/foo.md) -> onclick load
  md = md.replace(/\\]\\(docs\\/([^)]+\\.md)\\)/g, "](#$1)");
  md = md.replace(/\\]\\(\\.\\.\\/README\\.md\\)/g, "](#README.md)");
  document.getElementById("content").innerHTML = marked.parse(md);
  // Fix anchor clicks
  document.querySelectorAll("#content a").forEach(function(a) {
    var href = a.getAttribute("href") || "";
    if (href.charAt(0)==="#" && href.endsWith(".md")) {
      a.onclick = function(e){e.preventDefault();load(href.slice(1));};
    }
  });
  location.hash = file;
  // Highlight nav
  document.querySelectorAll("nav a").forEach(function(a){a.classList.remove("active")});
  var active = document.querySelector(\'nav a[href="#\'+file+\'"]\');
  if (active) active.classList.add("active");
  window.scrollTo(0,0);
}
window.addEventListener("hashchange", function(){
  var h = location.hash.slice(1);
  if (h && h.endsWith(".md")) load(h);
});
init();
</script></body></html>';
	}

	// ── Path resolution ──────────────────────────────────

	/**
	 * Parse a Cookie header string into an associative array
	 * @method parseCookieHeader
	 * @static
	 * @param {string} $header The raw Cookie header value
	 * @return {array} name => value pairs
	 */
	static function parseCookieHeader($header)
	{
		$cookies = array();
		if (empty($header)) return $cookies;
		$pairs = explode(';', $header);
		foreach ($pairs as $pair) {
			$pair = trim($pair);
			if ($pair === '') continue;
			$eq = strpos($pair, '=');
			if ($eq === false) {
				$cookies[$pair] = '';
			} else {
				$name = trim(substr($pair, 0, $eq));
				$value = trim(substr($pair, $eq + 1));
				$cookies[$name] = urldecode($value);
			}
		}
		return $cookies;
	}

	/**
	 * Check rate limit for a client IP. Returns true if allowed, false if over limit.
	 * Configured via Q.webserver.rateLimit:
	 *   { "enabled": true, "requests": 100, "window": 60, "burstRequests": 20, "burstWindow": 1 }
	 * @method checkRateLimit
	 * @static
	 * @param {string} $ip Client IP address
	 * @return {boolean} true if request is allowed
	 */
	static function checkRateLimit($ip)
	{
		static $rateLimitEnabled = null;
		if ($rateLimitEnabled === null) $rateLimitEnabled = Q_Config::get('Q', 'webserver', 'rateLimit', 'enabled', false);
		if (!$rateLimitEnabled) {
			return true;
		}
		$now = time();
		static $maxReqs = null;
		if ($maxReqs === null) $maxReqs = Q_Config::get('Q', 'webserver', 'rateLimit', 'requests', 100);
		static $window = null;
		if ($window === null) $window = Q_Config::get('Q', 'webserver', 'rateLimit', 'window', 60);
		static $burstReqs = null;
		if ($burstReqs === null) $burstReqs = Q_Config::get('Q', 'webserver', 'rateLimit', 'burstRequests', 20);
		static $burstWindow = null;
		if ($burstWindow === null) $burstWindow = Q_Config::get('Q', 'webserver', 'rateLimit', 'burstWindow', 1);

		// Clean old entries
		if (!isset(self::$rateLimitData[$ip])) {
			self::$rateLimitData[$ip] = array();
		}
		$hits = &self::$rateLimitData[$ip];
		$cutoff = $now - $window;
		$hits = array_filter($hits, function ($t) use ($cutoff) {
			return $t >= $cutoff;
		});

		// Check window limit
		if (count($hits) >= $maxReqs) {
			return false;
		}

		// Check burst limit
		$burstCutoff = $now - $burstWindow;
		$recent = array_filter($hits, function ($t) use ($burstCutoff) {
			return $t >= $burstCutoff;
		});
		if (count($recent) >= $burstReqs) {
			return false;
		}

		$hits[] = $now;

		// Periodic cleanup: remove IPs not seen in the last window
		if (mt_rand(0, 99) < 5) { // 5% chance per request
			foreach (self::$rateLimitData as $k => $v) {
				if (empty($v) || max($v) < $cutoff) {
					unset(self::$rateLimitData[$k]);
				}
			}
		}

		return true;
	}


	/**
	 * Split a URL path into an existing .php script plus the remaining PATH_INFO.
	 * Mirrors nginx's fastcgi_split_path_info: walk the segments and return the
	 * LONGEST prefix that is an actual .php file on disk.
	 * @return {array|null} ['scriptPath'=>..., 'pathInfo'=>...] or null
	 */
	protected static function splitPathInfo($path)
	{
		$segments = explode('/', trim($path, '/'));
		$prefix = '';
		for ($i = 0; $i < count($segments); ++$i) {
			$prefix .= '/' . $segments[$i];
			if (substr($prefix, -4) !== '.php') {
				continue;
			}
			// Resolve against the document root directly. resolveStatic() applies
			// extension allow-listing and a realpath cache that reject a bare
			// script prefix, so it cannot be used here.
			$candidate = rtrim(self::$rootDir, '/\\') . $prefix;
			if (is_file($candidate)) {
				$rest = implode('/', array_slice($segments, $i + 1));
				return array(
					'scriptPath' => $candidate,
					'pathInfo'   => $rest === '' ? '' : '/' . $rest
				);
			}
		}
		return null;
	}

	private static function resolveStatic($urlPath)
	{
		// Path resolution cache — avoids repeated realpath() syscalls
		// Key includes rootDir so vhosts don't cross-contaminate
		static $pathCache = array();
		$cacheKey = self::$rootDir . $urlPath;
		if (isset($pathCache[$cacheKey])) {
			$cached = $pathCache[$cacheKey];
			if ($cached !== null && file_exists($cached)) {
				// Fast path: cached path still exists
				return $cached;
			}
			// Either null (file was absent when last checked) or stale (deleted since).
			// Re-resolve from disk so newly-added files are found promptly.
			unset($pathCache[$cacheKey]);
		}

		$rel = str_replace('/', DS, ltrim($urlPath, '/'));
		// Block null bytes (directory traversal via null byte injection)
		if (strpos($rel, "\0") !== false) return null;

		// realpath() doesn't work on phar:// paths — use file_exists fallback
		$candidate = self::$rootDir . $rel;
		if (strpos(self::$rootDir, 'phar://') === 0) {
			$fsPath = file_exists($candidate) ? $candidate : false;
		} else {
			$fsPath = realpath($candidate);
		}

		// If file not found, check for shortcuts/aliases:
		// .lnk (Windows) or Mac alias with same name
		if (!$fsPath) {
			// Try .lnk extension
			$lnkPath = self::$rootDir . $rel . '.lnk';
			if (file_exists($lnkPath)) {
				$target = Q_WebServer_Shortcut::resolve($lnkPath);
				if ($target) $fsPath = $target;
			}
			// Try without extension — check if it's a Mac alias
			if (!$fsPath && PHP_OS_FAMILY === 'Darwin') {
				$rawPath = self::$rootDir . $rel;
				if (file_exists($rawPath) && Q_WebServer_Shortcut::isShortcut($rawPath)) {
					$target = Q_WebServer_Shortcut::resolve($rawPath);
					if ($target) $fsPath = $target;
				}
			}
			// Also check parent directories for shortcuts
			// e.g. /plugins/Users/js/Users.js where /plugins/Users is an alias
			if (!$fsPath) {
				$parts = explode(DS, $rel);
				$accumulated = self::$rootDir;
				for ($i = 0; $i < count($parts) - 1; $i++) {
					$accumulated .= $parts[$i];
					if (!file_exists($accumulated) && !is_dir($accumulated)) {
						// Check .lnk
						if (file_exists($accumulated . '.lnk')) {
							$target = Q_WebServer_Shortcut::resolve($accumulated . '.lnk');
							if ($target && is_dir($target)) {
								$remaining = implode(DS, array_slice($parts, $i + 1));
								$resolved = realpath($target . DS . $remaining);
								if ($resolved) { $fsPath = $resolved; break; }
							}
						}
						// Check Mac alias
						if (!$fsPath && PHP_OS_FAMILY === 'Darwin'
							&& file_exists($accumulated)
							&& Q_WebServer_Shortcut::isShortcut($accumulated)
						) {
							$target = Q_WebServer_Shortcut::resolve($accumulated);
							if ($target && is_dir($target)) {
								$remaining = implode(DS, array_slice($parts, $i + 1));
								$resolved = realpath($target . DS . $remaining);
								if ($resolved) { $fsPath = $resolved; break; }
							}
						}
					}
					$accumulated .= DS;
				}
			}
			if (!$fsPath) {
				if (count($pathCache) < 10000) $pathCache[$cacheKey] = null;
				return null;
			}
		}

		$fsPath = str_replace(array('/','\\'), DS, $fsPath);
		$result = (is_dir($fsPath) || is_file($fsPath)) ? $fsPath : null;
		if (count($pathCache) < 10000) $pathCache[$cacheKey] = $result;
		return $result;
	}

	static function closeClient($key)
	{
		if (isset(self::$clientWatchers[$key])) {
			Q_Evented::cancel(self::$clientWatchers[$key]);
			unset(self::$clientWatchers[$key]);
		}
		if (isset(self::$timeoutWatchers[$key])) {
			Q_Evented::cancel(self::$timeoutWatchers[$key]);
			unset(self::$timeoutWatchers[$key]);
		}
		if (isset(self::$clients[$key])) {
			// PHP 8: @ no longer suppresses TypeError, so guard before fclose()
			if (is_resource(self::$clients[$key])) {
				@fclose(self::$clients[$key]);
			}
			unset(self::$clients[$key]);
		}
		unset(self::$buffers[$key], self::$clientInfo[$key],
			self::$keepAliveCount[$key], self::$clientState[$key]);
	}

	/**
	 * Re-register a client socket in the event loop for keep-alive.
	 * Called by Pool after sending a response when the connection should
	 * stay open for the next request.
	 */
	static function reRegisterClient($client)
	{
		$key = (int) $client;
		if (!is_resource($client)) {
			// Socket died while queued — clean up
			unset(self::$clients[$key], self::$buffers[$key],
				self::$clientInfo[$key], self::$keepAliveCount[$key]);
			return;
		}
		// Re-register the read watcher (socket is already in $clients)
		self::$clients[$key] = $client;
		self::$buffers[$key] = '';  // reset buffer for next request
		if (isset(self::$clientWatchers[$key])) {
			Q_Evented::cancel(self::$clientWatchers[$key]);
		}
		self::$clientWatchers[$key] = Q_Evented::onReadable($client,
			function ($s) use ($client) {
				Q_WebServer::onClientData($client);
			}
		);
	}

	// ── State ────────────────────────────────────────────

	private static $socket = null;
	private static $tlsSocket = null;
	private static $tlsWatcher = null;
	private static $tlsPending = array();

	/**
	 * SNI certificate map: hostname => cert context path.
	 * Built from autohost domain provisioning. When a TLS client
	 * sends an SNI hostname, OpenSSL selects the matching cert.
	 * Format: ['example.com' => ['local_cert' => '/path/cert.pem', 'local_pk' => '/path/key.pem'], ...]
	 */
	private static $sniCertMap = array();

	/**
	 * Register a domain's certificate for SNI-based selection.
	 * Called by Autohost after provisioning a cert via ACME.
	 *
	 * @param string $hostname The domain name
	 * @param string $certPath Path to the PEM certificate (fullchain)
	 * @param string $keyPath Path to the PEM private key
	 */
	static function registerDomainCert($hostname, $certPath, $keyPath)
	{
		if (is_file($certPath) && is_file($keyPath)) {
			self::$sniCertMap[$hostname] = array(
				'local_cert' => $certPath,
				'local_pk' => $keyPath
			);
		}
	}

	/**
	 * Provision TLS certificates for all existing branch subdomains that
	 * don't have a valid cert yet.  Called once at startup.
	 *
	 * @param string $certDir  Base cert directory (e.g. "local/certs")
	 * @param string $email    ACME contact email
	 * @param bool   $staging  Use LE staging environment
	 * @param string $host     Bind address for TLS listener
	 * @param int    $httpsPort
	 */
	private static function provisionBranchCerts($certDir, $email, $staging, $host, $httpsPort)
	{
		$branches = Q_WebServer_Branch::listBranches();
		if (empty($branches)) return;

		foreach ($branches as $branchKey => $record) {
			$subdomain = $record['subdomain'] ?? null;
			$appHost = $record['appHost'] ?? null;
			if (!$subdomain || !$appHost) continue;

			$fqdn = $subdomain . '.' . $appHost;
			$certPath = rtrim($certDir, '/') . '/' . $fqdn . '/fullchain.pem';
			$keyPath  = rtrim($certDir, '/') . '/' . $fqdn . '/privkey.pem';

			// Skip if cert exists and is not due for renewal
			if (!Q_WebServer_Acme::needsRenewal($certPath)) {
				// Register existing cert in SNI map
				self::registerDomainCert($fqdn, $certPath, $keyPath);
				continue;
			}

			$action = is_file($certPath) ? 'Renewing' : 'Provisioning';
			fwrite(STDERR, "  [ACME] {$action} branch cert for {$fqdn}...\n");

			$startHost = $host;
			$startHttpsPort = $httpsPort;
			Q_WebServer_Acme::provisionAsync([$fqdn], $certDir, $email, $staging,
				function ($result) use ($fqdn, $startHost, $startHttpsPort) {
				if (!empty($result['success'])) {
					fwrite(STDERR, "  [ACME] ✓ Branch cert ready for {$fqdn}\n");
					self::registerDomainCert($fqdn, $result['cert'], $result['key']);
					// Start TLS if it wasn't running yet
					if (!self::$tlsSocket && is_file($result['cert']) && is_file($result['key'])) {
						Q_WebServer_Certs::init($fqdn);
						self::$httpsPort = $startHttpsPort ?: 443;
						self::startTls($startHost, self::$httpsPort);
					}
				} else {
					fwrite(STDERR, "  [ACME] ✗ Branch cert failed for {$fqdn}: " . ($result['error'] ?? 'unknown') . "\n");
				}
			}, 'acme', array('queue' => true));
		}
	}

	/**
	 * Check for pending branch cert marker files and provision certs.
	 * Called on a 30-second timer from the parent event loop.
	 *
	 * Workers write marker files to $certDir/.pending/ when a branch is
	 * created or its subdomain is changed.  This method reads them,
	 * provisions the cert via ACME HTTP-01, registers it in the SNI map,
	 * and removes the marker.
	 *
	 * @param string $certDir
	 * @param string $email
	 * @param bool   $staging
	 * @param string $host
	 * @param int    $httpsPort
	 */
	private static function checkPendingBranchCerts($certDir, $email, $staging, $host, $httpsPort)
	{
		$pendingDir = rtrim($certDir, '/') . '/.pending';
		if (!is_dir($pendingDir)) return;

		// A request that is still waiting for Let's Encrypt keeps the event loop turning, so this timer
		// can fire again meanwhile; leave the markers to the request that is running.
		if (Q_WebServer_Acme::busy()) return;

		$markers = @scandir($pendingDir);
		if (!$markers) return;

		foreach ($markers as $marker) {
			if ($marker === '.' || $marker === '..') continue;
			$markerPath = $pendingDir . '/' . $marker;
			if (!is_file($markerPath)) continue;

			$fqdn = trim(explode("\n", file_get_contents($markerPath))[0]);
			if (!$fqdn) {
				@unlink($markerPath);
				continue;
			}

			$certPath = rtrim($certDir, '/') . '/' . $fqdn . '/fullchain.pem';

			// Skip if cert already exists and is valid
			if (!Q_WebServer_Acme::needsRenewal($certPath)) {
				$keyPath = rtrim($certDir, '/') . '/' . $fqdn . '/privkey.pem';
				self::registerDomainCert($fqdn, $certPath, $keyPath);
				@unlink($markerPath);
				continue;
			}

			// Already being requested by a child, or the limit on parallel requests is reached:
			// the marker stays, and the next turn of the timer looks again.
			if (Q_WebServer_Acme::isPending($fqdn)) continue;
			if (Q_WebServer_Acme::activeCount() >= 2) break;

			fwrite(STDERR, "  [ACME] Provisioning branch cert for {$fqdn}...\n");
			// A domain that nginx or Apache answers for cannot pass Let's Encrypt's check here; certbot does it
			$parentHost = (string) substr($fqdn, strpos($fqdn, '.') + 1);
			$viaCertbot = Q_WebServer_Certbot::wanted($parentHost);
			$certbotOptions = array('root' => Q_Config::get('Q', 'webserver', 'domains', $parentHost, 'root', null));
			$started = Q_WebServer_Acme::provisionAsync([$fqdn], $certDir, $email, $staging,
				function ($result) use ($fqdn, $markerPath, $certDir, $host, $httpsPort, $viaCertbot) {

				if ($result['success'] && $viaCertbot) {
					// nginx holds the certificate and the TLS socket; nothing to register here
					fwrite(STDERR, "  [ACME] ✓ Branch cert ready for {$fqdn} (certbot, served by nginx)\n");
					Q_WebServer_Acme::logTo($certDir, $fqdn, 'done: certbot issued the certificate and nginx serves it');
					@unlink($markerPath);
				} elseif ($result['success']) {
					fwrite(STDERR, "  [ACME] ✓ Branch cert ready for {$fqdn}\n");
					self::registerDomainCert($fqdn, $result['cert'], $result['key']);
					@unlink($markerPath);
					// Start TLS if it wasn't running yet
					if (!self::$tlsSocket && is_file($result['cert']) && is_file($result['key'])) {
						Q_WebServer_Certs::init($fqdn);
						self::$httpsPort = $httpsPort ?: 443;
						self::startTls($host, self::$httpsPort);
					}
				} else {
					fwrite(STDERR, "  [ACME] ✗ Branch cert failed for {$fqdn}: {$result['error']}\n");
					Q_WebServer_Acme::logTo($certDir, $fqdn, 'failed: ' . $result['error']);
					if (!empty($result['hint'])) {
						fwrite(STDERR, "  [ACME]   what to do: " . str_replace("\n", "\n  [ACME]   ", $result['hint']) . "\n");
					}
					// A name Let's Encrypt can never issue for (.test, an IP, ...) is not worth retrying
					if (!empty($result['permanent'])) {
						@unlink($markerPath);
						return;
					}
					// Retry up to 5 times, then give up
					$contents = file_get_contents($markerPath);
					$lines = explode("\n", $contents);
					$retries = isset($lines[2]) ? (int) $lines[2] + 1 : 1;
					if ($retries >= 5) {
						fwrite(STDERR, "  [ACME] Giving up on {$fqdn} after 5 attempts\n");
						Q_WebServer_Acme::logTo($certDir, $fqdn, 'giving up after 5 attempts; request it again from the Branches tab once the cause is fixed');
						@unlink($markerPath);
					} else {
						file_put_contents($markerPath, $fqdn . "\n" . gmdate('Y-m-d\TH:i:s\Z') . "\n" . $retries);
					}
				}
				}, $viaCertbot ? 'certbot' : 'acme', $certbotOptions
			);
		}
	}

	private static $httpsPort = 0;
	static $clients = array();
	static $clientWatchers = array();
	static $buffers = array();
	private static $clientInfo = array();      // key => [ip, connectTime]
	static $keepAliveCount = array();   // key => int
	private static $timeoutWatchers = array();  // key => evented timer id
	static $clientState = array();     // key => 'reading'|'waiting'|'idle'
	private static $acceptWatcher = null;
	private static $running = false;
	private static $lastStatus = 200;
	private static $lastBody = '';
	private static $lastBytes = 0;

	// ── Response state (internal — not Q_Response, to avoid Platform collision) ──

	/** @var array Captured response headers: name => value */
	private static $_responseHeaders = array();
	/** @var integer Captured response status code */
	private static $_responseCode = 200;

	/**
	 * Output accumulated by dispatchToQ()'s callback buffer.
	 *
	 * Public because the buffer callback and the fork child's shutdown handler
	 * both need it. It cannot live in the buffer itself: Q_Dispatcher flushes
	 * and closes buffers on its way out, which would send the response to the
	 * process's stdout and leave the client with an empty body.
	 */
	static $_capturedOutput = '';

	/**
	 * Capture a response header. Called by Q_Response::header() in standalone mode,
	 * or read from headers_list() / http_response_code() in --app mode.
	 * @method setResponseHeader
	 * @static
	 */
	static function setResponseHeader($name, $value, $replace = true)
	{
		if ($replace || !isset(self::$_responseHeaders[$name])) {
			self::$_responseHeaders[$name] = $value;
		}
	}

	/**
	 * Get all captured response headers.
	 * In --app mode (Platform loaded), also reads headers_list().
	 */
	static function getResponseHeaders()
	{
		// Merge headers captured by Q_WebServer_State (webserver-owned, so it
		// exists in BOTH modes). This was previously guarded on
		// method_exists('Q_Response','getHeaders') -- a method only the
		// STANDALONE shim declares -- so under --app the guard was false and
		// every header a script set was silently dropped, even though State
		// had captured them correctly.
		if (class_exists('Q_WebServer_State', false)) {
			foreach (Q_WebServer_State::getHeaders() as $k => $v) {
				if (!isset(self::$_responseHeaders[$k])) {
					self::$_responseHeaders[$k] = $v;
				}
			}
		}
		// NOTE: headers_list() is ALWAYS empty under the CLI SAPI -- PHP
		// discards native header() calls and gives no hook to capture them.
		// So this merge is a no-op in normal operation; it only contributes
		// if the server is run under a SAPI that does record them. Scripts
		// relying on native header() must be routed to php-cgi via
		// Q.webserver.cgi.patterns -- that is the documented escape hatch.
		if (function_exists('headers_list')) {
			foreach (headers_list() as $h) {
				$pos = strpos($h, ':');
				if ($pos !== false) {
					$name = trim(substr($h, 0, $pos));
					$value = trim(substr($h, $pos + 1));
					if (!isset(self::$_responseHeaders[$name])) {
						self::$_responseHeaders[$name] = $value;
					}
				}
			}
		}
		return self::$_responseHeaders;
	}

	/**
	 * Get or set the response status code.
	 * In --app mode, also reads http_response_code().
	 */
	static function responseCode($code = null)
	{
		// Set only our own field. Q_WebServer_State::responseCode() already
		// forwards to Q_Response::code(), which calls back here -- propagating
		// in this direction too would close the cycle into infinite recursion.
		if ($code !== null) {
			self::$_responseCode = (int) $code;
			return $code;
		}
		// Q::header() and Q_Response::code() write to Q_WebServer_State, so it
		// is the authority. Reading only $_responseCode here silently dropped
		// every status a script set, and everything went out as 200.
		if (class_exists('Q_WebServer_State', false)) {
			$state = Q_WebServer_State::responseCode();
			if ($state && $state !== 200) return $state;
		}
		// Check native http_response_code (catches Platform's header() calls)
		$native = http_response_code();
		if ($native && $native !== 200) return $native;
		return self::$_responseCode;
	}

	/**
	 * Clear response state between requests in the event loop.
	 */
	static function clearResponseState()
	{
		self::$_responseHeaders = array();
		self::$_responseCode = 200;
		@header_remove();
		// Reset branch state so the next request starts clean
		if (class_exists('Q_WebServer_Branch', false)) {
			Q_WebServer_Branch::reset();
		}
	}
	/** @internal pid => start_time for request timeout enforcement */
	static $workerPids = array();
	/** @var integer Max POST body size in bytes (from post_max_size ini) */
	static $maxPostSize = 8388608; // 8M default
	/** @var integer Max upload file size in bytes (from upload_max_filesize ini) */
	static $maxUploadSize = 2097152; // 2M default
	/** @var integer Max number of files per upload (from max_file_uploads ini) */
	static $maxFileUploads = 20;
	/** @var boolean Whether file uploads are enabled (from file_uploads ini) */
	static $fileUploads = true;
	/** @var array Temp files created by multipart parsing — cleaned on request end */
	static $uploadTempFiles = array();

	static $allowedExtensions = array(
		'html','htm','txt','md','json','xml','yaml','yml','csv','tsv','log',
		'css','js','mjs','map','wasm',
		'png','gif','webp','jpg','jpeg','svg','bmp','ico','avif',
		'woff','woff2','ttf','otf',
		'mp3','wav','ogg','mp4','webm',
		'pdf','zip'
	);
	private static $rateLimitData = array(); // ip => [timestamps]

	/**
	 * Clear all in-memory caches and re-read config files.
	 * Call via PHP or trigger with ?Q.clearCache on any request.
	 * @method clearCache
	 * @static
	 * @return {array} Summary of what was cleared
	 */
	static function clearCache()
	{
		$cleared = array();

		// 1. Clear file response cache
		$fileCount = count(self::$fileCache);
		self::$fileCache = array();
		self::$fileCacheSize = 0;
		if ($fileCount) $cleared[] = "file cache ($fileCount entries)";

		// 2. Clear PHP stat cache
		clearstatcache(true);
		$cleared[] = 'stat cache';

		// 3. Clear shortcut resolution cache
		if (class_exists('Q_WebServer_Shortcut', false)) {
			Q_WebServer_Shortcut::clearCache();
			$cleared[] = 'shortcut cache';
		}

		// 4. Clear compat transform cache
		if (class_exists('Q_WebServer_Compat', false)
			&& method_exists('Q_WebServer_Compat', 'clearStatCache')
		) {
			Q_WebServer_Compat::clearStatCache();
			$cleared[] = 'compat stat cache';
		}

		// 5. Re-read config files
		$configFiles = self::configFileList();
		$reloaded = array();
		foreach ($configFiles as $cf) {
			$data = @json_decode(file_get_contents($cf), true);
			if ($data && is_array($data)) {
				self::normalizePanelConfig($data);
				Q_Config::merge($data);
				$reloaded[] = $cf;
			}
		}
		if ($reloaded) $cleared[] = 'config (' . implode(', ', $reloaded) . ')';

		// 6. Clear OPcache if available
		if (function_exists('opcache_reset')) {
			@opcache_reset();
			$cleared[] = 'opcache';
		}

		return $cleared;
	}

	// ── Static file response cache ──────────────────────
	// Caches full response bytes (headers+body) keyed by fsPath.
	// Invalidated on mtime change. Saves stat/read/header-build per request.
	public static $fileCache = array();     // fsPath => [mtime, size, etag, responses => [connType => bytes]]
	public static $fileCacheSize = 0;       // total bytes in cache
	private static $fileCacheMaxSize = 67108864; // 64MB default, configurable
	private static $fileCacheMaxFile = 1048576;  // don't cache files > 1MB
	private static $fileCacheCheckInterval = 1;  // seconds between mtime checks
	private static $fileCacheLastCheck = 0;

	/**
	 * Parse a PHP ini byte value like "8M", "128K", "1G" into bytes.
	 * @method parseIniBytes
	 * @static
	 * @param {string|integer} $value
	 * @return {integer}
	 */
	static function parseIniBytes($value)
	{
		if (is_numeric($value)) return (int) $value;
		$value = trim($value);
		$num = (int) $value;
		$suffix = strtoupper(substr($value, -1));
		switch ($suffix) {
			case 'G': $num *= 1073741824; break;
			case 'M': $num *= 1048576; break;
			case 'K': $num *= 1024; break;
		}
		return $num;
	}

	/**
	 * Remove temp files created during multipart upload parsing.
	 * Called after each request in both in-process and fork modes.
	 * @method cleanupUploadFiles
	 * @static
	 */
	/**
	 * Handle bulk image download as ZIP.
	 * Accepts POST with files[] JSON array of image URLs (with ?w= params).
	 * Generates/caches each image, then streams a ZIP.
	 */
	// ── PHPDoc / YUIDoc parsing for API discovery ────────

	/**
	 * Parse PHPDoc or YUIDoc block from a handler file.
	 * Supports both styles and degrades gracefully on malformed input.
	 *
	 * PHPDoc:  @param string $name Description
	 * YUIDoc:  @param {String} name Description
	 * YUIDoc:  @param name {String} Description
	 * YUIDoc:  @param {Object} [name=default] Description (optional)
	 *
	 * @method parseHandlerDoc
	 * @static
	 */
	static function parseHandlerDoc($filePath)
	{
		$result = array(
			'summary' => '',
			'description' => '',
			'params' => array(),
			'return' => '',
			'method' => '',
			'deprecated' => false,
		);

		try {
			$source = @file_get_contents($filePath, false, null, 0, 16384);
		} catch (\Exception $e) {
			return $result;
		}
		if (!$source) return $result;

		// Find /** ... */ blocks
		if (!preg_match_all('/\/\*\*\s*(.*?)\s*\*\//s', $source, $matches)) {
			// No docblock — try first // comment line(s) as summary
			if (preg_match_all('/^\s*\/\/\s*(.+)/m', $source, $commentMatches)) {
				// Skip shebangs and path comments (// handlers/foo/bar.php)
				foreach ($commentMatches[1] as $comment) {
					$comment = trim($comment);
					if ($comment === '' || strpos($comment, '#!/') === 0) continue;
					if (preg_match('#^[\w/]+\.php#', $comment)) continue;
					$result['summary'] = $comment;
					break;
				}
			}
			return $result;
		}

		// Pick the docblock closest to (and before) the first function
		$funcPos = strpos($source, 'function ');
		$bestBlock = '';
		if ($funcPos !== false) {
			$bestDist = PHP_INT_MAX;
			foreach ($matches[0] as $i => $fullMatch) {
				$blockPos = strpos($source, $fullMatch);
				$blockEnd = $blockPos + strlen($fullMatch);
				$dist = $funcPos - $blockEnd;
				if ($dist >= 0 && $dist < $bestDist) {
					$bestDist = $dist;
					$bestBlock = $matches[1][$i];
				}
			}
		}
		if (!$bestBlock) $bestBlock = $matches[1][0] ?? '';
		if (!$bestBlock) return $result;

		// Clean: strip leading * from each line
		$lines = preg_split('/\r?\n/', $bestBlock);
		$cleaned = array();
		foreach ($lines as $line) {
			$cleaned[] = preg_replace('/^\s*\*\s?/', '', $line);
		}

		// Split into prose (summary + description) and tags
		$proseLines = array();
		$tagLines = array();
		$inTags = false;
		foreach ($cleaned as $line) {
			$trimmed = trim($line);
			if ($trimmed !== '' && $trimmed[0] === '@') {
				$inTags = true;
				$tagLines[] = $trimmed;
			} elseif ($inTags && $trimmed !== '') {
				// Continuation line for the previous tag
				if ($tagLines) {
					$tagLines[count($tagLines) - 1] .= ' ' . $trimmed;
				}
			} else {
				if (!$inTags) $proseLines[] = $trimmed;
			}
		}

		// Summary = first non-empty line(s) up to first blank line
		// Description = everything after the first blank line
		$summary = array();
		$desc = array();
		$pastBlank = false;
		foreach ($proseLines as $line) {
			if (!$pastBlank && $line === '' && $summary) {
				$pastBlank = true;
				continue;
			}
			if ($pastBlank) {
				$desc[] = $line;
			} else if ($line !== '') {
				$summary[] = $line;
			}
		}
		$result['summary'] = trim(implode(' ', $summary));
		$result['description'] = trim(implode(' ', $desc));

		// Parse tags — each pattern wrapped in try/catch for graceful degradation
		foreach ($tagLines as $tag) {
			try {
				$parsed = self::parseDocTag($tag);
				if (!$parsed) continue;

				switch ($parsed['tag']) {
					case 'param':
						// Skip the handler signature params ($params, $result)
						if (in_array($parsed['name'], array('params', 'result', ''))) continue 2;
						$result['params'][] = $parsed;
						break;
					case 'return':
					case 'returns':
						$result['return'] = $parsed['description']
							? ($parsed['type'] ? '{' . $parsed['type'] . '} ' : '') . $parsed['description']
							: ($parsed['type'] ?: '');
						break;
					case 'method':
						$result['method'] = $parsed['value'] ?? '';
						break;
					case 'deprecated':
						$result['deprecated'] = true;
						break;
					case 'private':
					case 'internal':
						$result['private'] = true;
						break;
				}
			} catch (\Exception $e) {
				// Malformed tag — skip it silently
				continue;
			}
		}

		return $result;
	}

	/**
	 * Parse a single @tag line. Handles PHPDoc and YUIDoc variants.
	 * Returns null for unrecognized tags.
	 * @method parseDocTag
	 * @static
	 */
	static function parseDocTag($tag)
	{
		if (!$tag || $tag[0] !== '@') return null;

		// Extract tag name
		if (!preg_match('/^@(\w+)\s*(.*)/s', $tag, $base)) return null;
		$tagName = strtolower($base[1]);
		$rest = trim($base[2]);

		// --- @param variants ---
		if ($tagName === 'param') {
			$name = ''; $type = ''; $desc = ''; $optional = false; $default = null;

			// PHPDoc: @param string $name Description
			if (preg_match('/^(\S+)\s+\$(\w+)\s*(.*)/s', $rest, $m)) {
				$type = $m[1]; $name = $m[2]; $desc = trim($m[3]);
			}
			// YUIDoc: @param {Type} name Description
			// YUIDoc: @param {Type} [name] Description (optional)
			// YUIDoc: @param {Type} [name=default] Description
			elseif (preg_match('/^\{([^}]*)\}\s+(\[?)(\$?\w[\w.]*)\]?(?:\s*=\s*(\S+))?\s*(.*)/s', $rest, $m)) {
				$type = $m[1]; $optional = ($m[2] === '['); $name = ltrim($m[3], '$'); $default = $m[4] ?? null; $desc = trim($m[5]);
			}
			// YUIDoc alternate: @param name {Type} Description
			elseif (preg_match('/^(\[?)(\$?\w[\w.]*)\]?(?:\s*=\s*\S+)?\s+\{([^}]*)\}\s*(.*)/s', $rest, $m)) {
				$optional = ($m[1] === '['); $name = ltrim($m[2], '$'); $type = $m[3]; $desc = trim($m[4]);
			}
			// Bare: @param $name Description (no type)
			elseif (preg_match('/^\$(\w+)\s*(.*)/s', $rest, $m)) {
				$name = $m[1]; $desc = trim($m[2]);
			}
			// Bare YUIDoc: @param name Description (no type)
			elseif (preg_match('/^(\w+)\s+(.*)/s', $rest, $m)) {
				$name = $m[1]; $desc = trim($m[2]);
			}
			else {
				return null; // Unparseable — skip gracefully
			}

			// Detect optional from type or description
			if (strpos($type, '?') === 0 || preg_match('/\bnull\b/i', $type)) {
				$optional = true;
				$type = preg_replace('/^\?|(\|null|null\|)/i', '', $type);
			}
			if ($default !== null) $optional = true;

			// Strip nested param prefix (config.name → name) for dotted YUIDoc params
			// but keep the full name for context
			$type = trim($type);

			return array('tag' => 'param', 'name' => $name, 'type' => $type,
				'description' => $desc, 'optional' => $optional, 'default' => $default);
		}

		// --- @return / @returns ---
		if ($tagName === 'return' || $tagName === 'returns') {
			$type = ''; $desc = '';
			// {Type} Description
			if (preg_match('/^\{([^}]*)\}\s*(.*)/s', $rest, $m)) {
				$type = $m[1]; $desc = trim($m[2]);
			}
			// Type Description (PHPDoc)
			elseif (preg_match('/^(\S+)\s*(.*)/s', $rest, $m)) {
				$type = $m[1]; $desc = trim($m[2]);
			}
			return array('tag' => 'return', 'type' => $type, 'description' => $desc);
		}

		// --- @method ---
		if ($tagName === 'method') {
			return array('tag' => 'method', 'value' => $rest);
		}

		// --- @deprecated ---
		if ($tagName === 'deprecated') {
			return array('tag' => 'deprecated', 'value' => $rest);
		}

		// --- @private / @internal / @access private ---
		if ($tagName === 'private' || $tagName === 'internal') {
			return array('tag' => 'private', 'value' => $rest);
		}
		if ($tagName === 'access' && strtolower(trim($rest)) === 'private') {
			return array('tag' => 'private', 'value' => '');
		}

		// --- @throws / @throw ---
		if ($tagName === 'throws' || $tagName === 'throw') {
			$type = ''; $desc = '';
			if (preg_match('/^\{([^}]*)\}\s*(.*)/s', $rest, $m)) {
				$type = $m[1]; $desc = trim($m[2]);
			} elseif (preg_match('/^(\S+)\s*(.*)/s', $rest, $m)) {
				$type = $m[1]; $desc = trim($m[2]);
			}
			return array('tag' => 'throws', 'type' => $type, 'description' => $desc);
		}

		// Unknown tag — skip
		return null;
	}

	/**
	 * Map PHP type annotations to JSON Schema types.
	 * @method phpTypeToJsonSchema
	 * @static
	 */
	static function phpTypeToJsonSchema($phpType)
	{
		$phpType = strtolower(trim($phpType));
		// Strip nullable prefix
		$phpType = ltrim($phpType, '?');

		$map = array(
			'string' => 'string',
			'int' => 'integer', 'integer' => 'integer',
			'float' => 'number', 'double' => 'number', 'number' => 'number',
			'bool' => 'boolean', 'boolean' => 'boolean',
			'array' => 'object',
			'object' => 'object',
			'mixed' => 'string',
		);

		// Handle array<type> or type[]
		if (preg_match('/^array\s*<\s*(.+)\s*>$/i', $phpType, $m) || preg_match('/^(\w+)\[\]$/', $phpType, $m)) {
			return 'array';
		}

		return $map[$phpType] ?? 'string';
	}

	/**
	 * Check if a handler should be hidden from API discovery.
	 * @method isHandlerHidden
	 * @static
	 * @param {string} $eventName e.g. "admin/cleanup"
	 * @param {array} $patterns Patterns from Q.api.discover.hidden config
	 * @return {boolean}
	 */
	static function isHandlerHidden($eventName, $patterns)
	{
		foreach ($patterns as $pattern => $hidden) {
			if ($hidden && @preg_match(self::ensureRegex($pattern), $eventName)) return true;
		}
		return false;
	}

	// ── .well-known endpoints ────────────────────────────

	/**
	 * Qbix server manifest — server identity, fingerprint, capabilities.
	 */
	static function wellKnownQbix($parsed)
	{
		if (Q_Config::get('Q', 'federation', 'advertise', true) === false) {
			return array('status' => 404, 'body' => 'Not found');
		}
		$host = $parsed['headers']['host'] ?? 'localhost';
		$identity = Q_WebServer_Identity::serverIdentity();
		$info = array(
			'server' => 'Qbix Server',
			'version' => defined('QBIX_SERVER_VERSION') ? QBIX_SERVER_VERSION : '1.0.0',
			'fingerprint' => $identity ? $identity['fingerprint'] : null,
			'endpoints' => array(
				'event' => '/Q/event',
				'health' => '/Q/health',
				'openapi' => '/.well-known/openapi.json',
				'mcp' => '/.well-known/mcp.json',
				'aiCatalog' => '/.well-known/ai-catalog.json',
				'apiCatalog' => '/.well-known/api-catalog',
				'websocket' => '/Q/ws',
			),
			'links' => array(
				'openapi' => 'https://' . $host . '/.well-known/openapi.json',
				'mcp' => 'https://' . $host . '/.well-known/mcp.json',
				'health' => 'https://' . $host . '/Q/health',
				'openclaiming' => 'https://' . $host . '/.well-known/openclaiming/' . preg_replace('/:\d+$/', '', $host) . '/server.json',
			),
		);
		if (Q_Config::get('Q', 'federation', 'advertiseApps', false)) {
			$apps = Q_WebServer_Panel::apiListApps();
			$info['apps'] = array_map(function ($a) {
				return array('name' => $a['name'], 'plugins' => $a['plugins'] ?? array());
			}, $apps['apps'] ?? array());
		}
		if (Q_Config::get('Q', 'federation', 'advertisePlugins', true)) {
			$plugins = Q_WebServer_Panel::apiListPlugins();
			$info['plugins'] = array_map(function ($p) {
				return array('name' => $p['name'], 'version' => $p['version'] ?? null);
			}, $plugins['plugins'] ?? array());
		}
		return array('status' => 200,
			'body' => json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
			'headers' => array('Content-Type' => 'application/json',
				'Access-Control-Allow-Origin' => '*'));
	}

	/**
	 * OpenAPI 3.1 spec — compatible with Swagger UI, Postman, Redoc.
	 * Auto-generated from the server's actual endpoints.
	 */
	static function wellKnownOpenAPI($parsed)
	{
		$host = $parsed['headers']['host'] ?? 'localhost';
		$spec = array(
			'openapi' => '3.1.0',
			'info' => array(
				'title' => 'Qbix Server API',
				'version' => defined('QBIX_SERVER_VERSION') ? QBIX_SERVER_VERSION : '1.0.0',
				'description' => 'Auto-generated API spec for this Qbix Server instance.',
				'contact' => array('url' => 'https://github.com/Qbix/Server'),
			),
			'servers' => array(
				array('url' => 'https://' . $host, 'description' => 'This server'),
			),
			'paths' => array(
				'/Q/health' => array(
					'get' => array(
						'summary' => 'Server health check',
						'operationId' => 'health',
						'tags' => array('System'),
						'responses' => array(
							'200' => array('description' => 'Server status',
								'content' => array('application/json' => array(
									'schema' => array('type' => 'object',
										'properties' => array(
											'status' => array('type' => 'string', 'example' => 'ok'),
											'uptimeSec' => array('type' => 'integer'),
											'memory' => array('type' => 'number'),
											'php' => array('type' => 'string'),
										))))),
						),
					),
				),
				'/Q/event' => array(
					'post' => array(
						'summary' => 'Forward an event to this server',
						'operationId' => 'event',
						'tags' => array('Federation'),
						'description' => 'Dispatches a Q::event() on this server. Requests must be signed with Q_Utils::sign().',
						'requestBody' => array(
							'required' => true,
							'content' => array('application/json' => array(
								'schema' => array('type' => 'object',
									'required' => array('event'),
									'properties' => array(
										'event' => array('type' => 'string', 'example' => 'Users/login'),
										'params' => array('type' => 'object'),
										'_msgId' => array('type' => 'string', 'description' => 'Unique message ID for loop prevention'),
										'Q.sig' => array('type' => 'string', 'description' => 'HMAC-SHA1 signature'),
									)))),
						),
						'responses' => array(
							'200' => array('description' => 'Event result'),
							'401' => array('description' => 'Invalid signature'),
							'403' => array('description' => 'Unknown peer'),
						),
					),
				),
				'/.well-known/qbix.json' => array(
					'get' => array(
						'summary' => 'Server discovery manifest',
						'operationId' => 'discovery',
						'tags' => array('Discovery'),
						'responses' => array(
							'200' => array('description' => 'Server identity, fingerprint, and capabilities'),
						),
					),
				),
			),
			'tags' => array(
				array('name' => 'System', 'description' => 'Server status and management'),
				array('name' => 'Federation', 'description' => 'Inter-server event forwarding'),
				array('name' => 'Discovery', 'description' => 'Server identity and API discovery'),
			),
		);

		// Branch collaboration API paths
		$spec['paths']['/api/branch/list'] = array('post' => array(
			'summary' => 'List branches for an app host',
			'operationId' => 'branch_list',
			'tags' => array('Branches'),
			'requestBody' => array('required' => true, 'content' => array(
				'application/json' => array('schema' => array(
					'type' => 'object',
					'required' => array('appHost'),
					'properties' => array(
						'appHost' => array('type' => 'string', 'description' => 'App hostname'),
					),
				)),
			)),
			'responses' => array(
				'200' => array('description' => 'List of branches with names, dates, subdomains'),
			),
			'security' => array(array('bearerAuth' => array())),
		));
		$spec['paths']['/api/branch/create'] = array('post' => array(
			'summary' => 'Create a new copy-on-write branch',
			'operationId' => 'branch_create',
			'tags' => array('Branches'),
			'requestBody' => array('required' => true, 'content' => array(
				'application/json' => array('schema' => array(
					'type' => 'object',
					'required' => array('appHost', 'branchName'),
					'properties' => array(
						'appHost' => array('type' => 'string'),
						'branchName' => array('type' => 'string'),
						'subdomain' => array('type' => 'string'),
					),
				)),
			)),
			'responses' => array(
				'200' => array('description' => 'New branch record'),
			),
			'security' => array(array('bearerAuth' => array())),
		));
		$spec['paths']['/api/branch/files'] = array('post' => array(
			'summary' => 'List files in a branch or trunk directory',
			'operationId' => 'file_list',
			'tags' => array('Branches'),
			'requestBody' => array('required' => true, 'content' => array(
				'application/json' => array('schema' => array(
					'type' => 'object',
					'required' => array('appHost'),
					'properties' => array(
						'appHost' => array('type' => 'string'),
						'branchName' => array('type' => 'string'),
						'path' => array('type' => 'string', 'description' => 'Directory path (omit for root)'),
						'recursive' => array('type' => 'boolean'),
					),
				)),
			)),
			'responses' => array(
				'200' => array('description' => 'File listing with paths, sizes, types'),
			),
			'security' => array(array('bearerAuth' => array())),
		));
		$spec['paths']['/api/branch/read'] = array('post' => array(
			'summary' => 'Read a single file from a branch or trunk',
			'operationId' => 'file_read',
			'tags' => array('Branches'),
			'requestBody' => array('required' => true, 'content' => array(
				'application/json' => array('schema' => array(
					'type' => 'object',
					'required' => array('appHost', 'path'),
					'properties' => array(
						'appHost' => array('type' => 'string'),
						'branchName' => array('type' => 'string'),
						'path' => array('type' => 'string'),
						'encoding' => array('type' => 'string', 'enum' => array('utf8', 'base64')),
					),
				)),
			)),
			'responses' => array(
				'200' => array('description' => 'File content with metadata'),
			),
			'security' => array(array('bearerAuth' => array())),
		));
		$spec['paths']['/api/branch/export'] = array('post' => array(
			'summary' => 'Export branch or trunk as an archive with credentials scrubbed',
			'operationId' => 'branch_export',
			'tags' => array('Branches'),
			'requestBody' => array('required' => true, 'content' => array(
				'application/json' => array('schema' => array(
					'type' => 'object',
					'required' => array('appHost'),
					'properties' => array(
						'appHost' => array('type' => 'string', 'description' => 'App hostname'),
						'branchName' => array('type' => 'string', 'description' => 'Branch name (omit for trunk)'),
						'format' => array('type' => 'string', 'enum' => array('tar.gz', 'zip')),
					),
				)),
			)),
			'responses' => array(
				'200' => array('description' => 'Export result with download URL and manifest'),
			),
			'security' => array(array('bearerAuth' => array())),
		));
		$spec['paths']['/api/branch/push'] = array('post' => array(
			'summary' => 'Push file changes to a branch',
			'operationId' => 'branch_push',
			'tags' => array('Branches'),
			'requestBody' => array('required' => true, 'content' => array(
				'application/json' => array('schema' => array(
					'type' => 'object',
					'required' => array('appHost', 'branchName', 'files'),
					'properties' => array(
						'appHost' => array('type' => 'string'),
						'branchName' => array('type' => 'string'),
						'files' => array('type' => 'array', 'items' => array(
							'type' => 'object',
							'required' => array('path', 'content'),
							'properties' => array(
								'path' => array('type' => 'string'),
								'content' => array('type' => 'string', 'description' => 'Base64-encoded content'),
								'encoding' => array('type' => 'string', 'enum' => array('base64', 'utf8')),
							),
						)),
					),
				)),
			)),
			'responses' => array(
				'200' => array('description' => 'Push result with accepted/rejected lists'),
			),
			'security' => array(array('bearerAuth' => array())),
		));
		$spec['paths']['/api/branch/patch'] = array('post' => array(
			'summary' => 'Apply a unified diff (patch) to a branch',
			'operationId' => 'branch_patch',
			'tags' => array('Branches'),
			'requestBody' => array('required' => true, 'content' => array(
				'application/json' => array('schema' => array(
					'type' => 'object',
					'required' => array('appHost', 'branchName', 'patch'),
					'properties' => array(
						'appHost' => array('type' => 'string'),
						'branchName' => array('type' => 'string'),
						'patch' => array('type' => 'string', 'description' => 'Unified diff content'),
						'commitMessage' => array('type' => 'string', 'description' => 'If provided and VCS available, creates a commit'),
					),
				)),
			)),
			'responses' => array(
				'200' => array('description' => 'Patch result with applied/rejected hunks'),
			),
			'security' => array(array('bearerAuth' => array())),
		));
		$spec['paths']['/api/branch/request-merge'] = array('post' => array(
			'summary' => 'Request a branch be merged back to trunk',
			'operationId' => 'branch_request_merge',
			'tags' => array('Branches'),
			'requestBody' => array('required' => true, 'content' => array(
				'application/json' => array('schema' => array(
					'type' => 'object',
					'required' => array('appHost', 'branchName'),
					'properties' => array(
						'appHost' => array('type' => 'string'),
						'branchName' => array('type' => 'string'),
						'title' => array('type' => 'string'),
						'description' => array('type' => 'string'),
					),
				)),
			)),
			'responses' => array(
				'200' => array('description' => 'Merge request ID and status'),
			),
			'security' => array(array('bearerAuth' => array())),
		));
		$spec['tags'][] = array('name' => 'Branches', 'description' => 'Branch collaboration API for AI agents and REST consumers');

		// Panel API endpoints — config, users, branches, auth
		require_once __DIR__ . '/WebServer/Panel.php';
		$panelEndpoints = Q_WebServer_Panel::panelApiEndpoints();
		$panelTags = array();
		foreach ($panelEndpoints as $ep) {
			$tag = $ep['tag'];
			$panelTags[$tag] = true;
			$properties = array();
			$required = array();
			foreach ($ep['params'] as $name => $p) {
				$prop = array('description' => $p['description'] ?? '');
				if (isset($p['type'])) $prop['type'] = $p['type'];
				$properties[$name] = $prop;
				if (!empty($p['required'])) $required[] = $name;
			}
			$schema = array('type' => 'object');
			if ($properties) $schema['properties'] = $properties;
			if ($required) $schema['required'] = $required;

			$operation = array(
				'summary' => $ep['summary'],
				'operationId' => $ep['id'],
				'tags' => array($tag),
			);
			if ($ep['description']) {
				$operation['description'] = $ep['description'];
			}
			$httpMethod = strtolower($ep['method']);
			if ($httpMethod === 'post') {
				if (!empty($ep['bodyType']) && $ep['bodyType'] === 'binary') {
					// Binary body — params go as query string, body is raw
					$operation['requestBody'] = array(
						'required' => true,
						'content' => array(
							'application/zip' => array('schema' => array(
								'type' => 'string', 'format' => 'binary',
								'description' => 'ZIP bundle with files, .patch, .vcdiff, and .DELETE entries',
							)),
							'application/octet-stream' => array('schema' => array(
								'type' => 'string', 'format' => 'binary',
								'description' => 'Single file content',
							)),
						),
					);
					// Render params as query parameters
					if ($properties) {
						$operation['parameters'] = array();
						foreach ($ep['params'] as $pName => $p) {
							$param = array(
								'name' => $pName,
								'in' => 'query',
								'schema' => array('type' => $p['type'] ?? 'string'),
								'description' => $p['description'] ?? '',
							);
							if (!empty($p['required'])) $param['required'] = true;
							$operation['parameters'][] = $param;
						}
					}
				} elseif ($properties) {
					$operation['requestBody'] = array(
						'content' => array('application/json' => array('schema' => $schema)),
					);
				}
			}
			$operation['responses'] = array(
				'200' => array('description' => 'Success'),
				'401' => array('description' => 'Authentication required'),
			);
			if (empty($ep['noAuth'])) {
				$operation['security'] = array(array('bearerAuth' => array()));
			}
			$spec['paths'][$ep['path']] = array($httpMethod => $operation);
		}
		foreach (array_keys($panelTags) as $tag) {
			$spec['tags'][] = array('name' => $tag, 'description' => 'Server control panel — ' . strtolower(str_replace('Panel ', '', $tag)) . ' management');
		}

		// Add securitySchemes for bearer auth
		$spec['components'] = array(
			'securitySchemes' => array(
				'bearerAuth' => array(
					'type' => 'http',
					'scheme' => 'bearer',
					'description' => 'Session token from /Q/api/auth/login or long-lived API token from /Q/api/auth/token',
				),
			),
		);

		// Add app-defined routes from handlers/ directory, parsed from PHPDoc
		$handlersDir = (defined('APP_DIR') ? APP_DIR : dirname(self::$rootDir)) . DS . 'handlers';
		if (is_dir($handlersDir)) {
			$hiddenPatterns = Q_Config::get('Q', 'api', 'discover', 'hidden', array());
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($handlersDir, RecursiveDirectoryIterator::SKIP_DOTS)
			);
			foreach ($it as $file) {
				if ($file->getExtension() !== 'php') continue;
				$rel = str_replace(DS, '/', substr($file->getPathname(), strlen($handlersDir) + 1));
				$eventName = str_replace('.php', '', $rel);
				$doc = self::parseHandlerDoc($file->getPathname());

				// Skip private/internal handlers
				if (!empty($doc['private'])) continue;
				// Skip config-hidden paths
				if (self::isHandlerHidden($eventName, $hiddenPatterns)) continue;

				$properties = array();
				$required = array();
				foreach ($doc['params'] as $p) {
					$prop = array('description' => $p['description']);
					if ($p['type']) $prop['type'] = self::phpTypeToJsonSchema($p['type']);
					$properties[$p['name']] = $prop;
					if (!$p['optional']) $required[] = $p['name'];
				}

				$schema = array('type' => 'object');
				if ($properties) $schema['properties'] = $properties;
				if ($required) $schema['required'] = $required;

				$operation = array(
					'summary' => $doc['summary'] ?: "Handler: $eventName",
					'operationId' => str_replace('/', '_', $eventName),
					'tags' => array('Handlers'),
					'description' => ($doc['description'] ? $doc['description'] . "\n\n" : '')
						. "Dispatch via POST /Q/event with {\"event\": \"$eventName\", \"params\": {...}}",
					'requestBody' => array(
						'content' => array('application/json' => array(
							'schema' => array('type' => 'object', 'properties' => array(
								'event' => array('type' => 'string', 'example' => $eventName),
								'params' => $schema,
							)),
						)),
					),
					'responses' => array('200' => array(
						'description' => $doc['return'] ?: 'Handler result',
					)),
				);

				$spec['paths']['/handler/' . $eventName] = array('post' => $operation);
			}
			if (count($spec['paths']) > 3) {
				$spec['tags'][] = array('name' => 'Handlers', 'description' => 'App event handlers');
			}
		}

		return array('status' => 200,
			'body' => json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
			'headers' => array('Content-Type' => 'application/json',
				'Access-Control-Allow-Origin' => '*'));
	}

	/**
	 * MCP (Model Context Protocol) server manifest.
	 * Allows AI tools (Claude, etc.) to discover and call this server's APIs.
	 */
	static function wellKnownMCP($parsed)
	{
		$host = $parsed['headers']['host'] ?? 'localhost';

		// Discover available tools from handlers
		$tools = array();

		// Built-in tools
		$tools[] = array(
			'name' => 'health',
			'description' => 'Check server health and uptime',
			'inputSchema' => array('type' => 'object', 'properties' => new \stdClass()),
		);
		// Branch collaboration tools
		$tools[] = array(
			'name' => 'branch_export',
			'description' => 'Export a branch or trunk as an archive with credentials scrubbed',
			'inputSchema' => array('type' => 'object', 'required' => array('appHost'),
				'properties' => array(
					'appHost' => array('type' => 'string', 'description' => 'App hostname'),
					'branchName' => array('type' => 'string', 'description' => 'Branch name (omit for trunk)'),
					'format' => array('type' => 'string', 'enum' => array('tar.gz', 'zip')),
				)),
		);
		$tools[] = array(
			'name' => 'branch_push',
			'description' => 'Push file changes to a branch',
			'inputSchema' => array('type' => 'object', 'required' => array('appHost', 'branchName', 'files'),
				'properties' => array(
					'appHost' => array('type' => 'string'),
					'branchName' => array('type' => 'string'),
					'files' => array('type' => 'array', 'items' => array('type' => 'object',
						'required' => array('path', 'content'),
						'properties' => array(
							'path' => array('type' => 'string'),
							'content' => array('type' => 'string'),
							'encoding' => array('type' => 'string', 'enum' => array('base64', 'utf8')),
						))),
				)),
		);
		$tools[] = array(
			'name' => 'branch_patch',
			'description' => 'Apply a unified diff (patch) to a branch',
			'inputSchema' => array('type' => 'object', 'required' => array('appHost', 'branchName', 'patch'),
				'properties' => array(
					'appHost' => array('type' => 'string'),
					'branchName' => array('type' => 'string'),
					'patch' => array('type' => 'string', 'description' => 'Unified diff content'),
					'commitMessage' => array('type' => 'string'),
				)),
		);
		$tools[] = array(
			'name' => 'branch_request_merge',
			'description' => 'Request a branch be merged back to trunk',
			'inputSchema' => array('type' => 'object', 'required' => array('appHost', 'branchName'),
				'properties' => array(
					'appHost' => array('type' => 'string'),
					'branchName' => array('type' => 'string'),
					'title' => array('type' => 'string'),
					'description' => array('type' => 'string'),
				)),
		);

		// Delegate to MCP::discoverTools() — single source of truth for tool discovery
		require_once __DIR__ . '/WebServer/MCP.php';
		$tools = Q_WebServer_MCP::discoverTools($parsed);

		$manifest = array(
			'schema_version' => '2025-01-01',
			'name' => 'qbix-server',
			'display_name' => 'Qbix Server on ' . $host,
			'description' => 'Qbix Server instance — PHP web server with WebSocket, rooms, and federation.',
			'url' => 'https://' . $host,
			'provider' => array(
				'name' => 'Qbix',
				'url' => 'https://qbix.com',
			),
			'tools' => $tools,
			'links' => array(
				'openapi' => 'https://' . $host . '/.well-known/openapi.json',
				'health' => 'https://' . $host . '/Q/health',
			),
		);

		return array('status' => 200,
			'body' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
			'headers' => array('Content-Type' => 'application/json',
				'Access-Control-Allow-Origin' => '*'));
	}

	/**
	 * OpenAI plugin manifest for custom GPT actions.
	 * Allows ChatGPT custom GPTs to discover and call this server's APIs.
	 */
	static function wellKnownAIPlugin($parsed)
	{
		$host = $parsed['headers']['host'] ?? 'localhost';
		$appName = Q_Config::get('Q', 'app', $host);

		$manifest = array(
			'schema_version' => 'v1',
			'name_for_human' => ($appName ?: 'Qbix Server') . ' on ' . $host,
			'name_for_model' => str_replace(array('.', '-'), '_', $host),
			'description_for_human' => 'Edit and manage this website through AI-powered tools.',
			'description_for_model' => 'Qbix Server instance at ' . $host . '. '
				. 'Provides branch-based collaboration: list and create branches, '
				. 'browse and read files, push changes, apply diffs, and request merges. '
				. 'Branches are copy-on-write overlays of the trunk (production). '
				. 'Always create or select a branch before making changes. '
				. 'Also provides a panel API for site configuration (get/set config keys, '
				. 'manage users and roles, manage branch subdomains and access controls). '
				. 'Use panel_login or a long-lived API token to authenticate panel calls.',
			'auth' => array(
				'type' => 'service_http',
				'authorization_type' => 'bearer',
				'verification_tokens' => array(
					'openai' => Q_Config::get('Q', 'mcp', 'openai', 'verificationToken', ''),
				),
			),
			'api' => array(
				'type' => 'openapi',
				'url' => 'https://' . $host . '/.well-known/openapi.json',
			),
			'logo_url' => 'https://' . $host . '/favicon.ico',
			'contact_email' => Q_Config::get('Q', 'mcp', 'contactEmail', 'admin@' . $host),
			'legal_info_url' => 'https://' . $host . '/terms',
		);

		return array('status' => 200,
			'body' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
			'headers' => array('Content-Type' => 'application/json',
				'Access-Control-Allow-Origin' => '*'));
	}

	/**
	 * Serve /llms.txt — a plaintext file describing this server for LLM agents.
	 * See https://llmstxt.org for the emerging convention.
	 */
	static function serveLlmsTxt($parsed)
	{
		$host = $parsed['headers']['host'] ?? 'localhost';
		$appName = Q_Config::get('Q', 'app', $host);

		$lines = array();
		$lines[] = '# ' . ($appName ?: 'Qbix Server') . ' on ' . $host;
		$lines[] = '';
		$lines[] = '> This site is powered by Qbix Server and exposes an MCP (Model Context Protocol) endpoint for AI assistants to read and edit its content through branches.';
		$lines[] = '';
		require_once __DIR__ . '/WebServer/Discovery.php';
		foreach (Q_WebServer_Discovery::branchLines($parsed) as $bl) $lines[] = $bl;
		$lines[] = '## Connect';
		$lines[] = '';
		$lines[] = 'MCP endpoint: https://' . $host . '/mcp';
		$lines[] = 'Transport: Streamable HTTP (JSON-RPC 2.0 over POST)';
		$lines[] = 'Protocol version: 2025-03-26';
		$lines[] = 'Authentication: Bearer token in Authorization header';
		$lines[] = '';
		require_once __DIR__ . '/WebServer/Discovery.php';
		foreach (Q_WebServer_Discovery::llmsLines($parsed) as $dl) $lines[] = $dl;
		$lines[] = '## Available Tools';
		$lines[] = '';
		$lines[] = '- **branch_list**: List all branches for an app';
		$lines[] = '- **branch_create**: Create a new copy-on-write branch';
		$lines[] = '- **file_list**: Browse files in a branch or trunk';
		$lines[] = '- **file_read**: Read a single file (UTF-8 or base64)';
		$lines[] = '- **branch_export**: Export a branch as a tar.gz or zip archive';
		$lines[] = '- **branch_push**: Push individual file changes to a branch';
		$lines[] = '- **branch_patch**: Apply a unified diff to a branch (with optional VCS commit)';
		$lines[] = '- **branch_request_merge**: Request a branch be merged back to trunk';
		$lines[] = '- **health**: Check server health and uptime';
		$lines[] = '';
		$lines[] = '## Panel API Tools';
		$lines[] = '';
		$lines[] = 'The server control panel is also accessible via API, enabling AI assistants to help users configure their sites:';
		$lines[] = '';
		$lines[] = '### Authentication';
		$lines[] = '- **panel_login**: Authenticate with username/password, get a bearer token';
		$lines[] = '- **panel_token_create**: Create a long-lived API token for integrations';
		$lines[] = '- **panel_auth_me**: Get current user info and role';
		$lines[] = '';
		$lines[] = '### Configuration';
		$lines[] = '- **panel_config_get**: Get all server config values';
		$lines[] = '- **panel_config_update**: Set a config value (validates type and role)';
		$lines[] = '- **panel_config_delete**: Revert a config override to default';
		$lines[] = '- **panel_config_schema**: Get full config schema with types, levels, descriptions';
		$lines[] = '';
		$lines[] = '### User Management';
		$lines[] = '- **panel_users_list**: List panel users with roles';
		$lines[] = '- **panel_users_add**: Create a new user (role hierarchy enforced)';
		$lines[] = '- **panel_users_update**: Change role, scope, or password';
		$lines[] = '';
		$lines[] = '### Branch Management';
		$lines[] = '- **panel_branches_list**: List branches with subdomains and TLS status';
		$lines[] = '- **panel_branches_create**: Create a branch with subdomain';
		$lines[] = '- **panel_branches_delete**: Remove a branch';
		$lines[] = '- **panel_branches_subdomain**: Get or set a branch\'s subdomain';
		$lines[] = '- **panel_branches_access**: Per-user branch and file permissions';
		$lines[] = '- **panel_branches_lockdown**: Default file permission tier and deny paths';
		$lines[] = '';
		$lines[] = '## SafeScript';
		$lines[] = '';
		$lines[] = 'SafeScript is a safe computational subset of JavaScript (github.com/SafeScript/safescript).';
		$lines[] = 'It runs in three environments: server-side (compiled to PHP), WebSocket rooms (compiled to PHP), and browser (DOM membrane).';
		$lines[] = 'No eval, no prototype access, no globals — only declared capabilities are injected.';
		$lines[] = '';
		$lines[] = '### Environments';
		$lines[] = '';
		$lines[] = '**@env server** — HTTP handlers compiled to PHP. Capabilities: `request`, `respond`, `config`, `log`, `now`, `timestamp`.';
		$lines[] = '';
		$lines[] = '**@env room** — WebSocket room handlers compiled to PHP. Capabilities: `room` (broadcast/reply/send/delay/cancel), `store` (1MB ephemeral KV), `metrics`, `persist` (loopback HTTP).';
		$lines[] = '';
		$lines[] = '**@env browser** — Client-side tools with DOM membrane. The server auto-injects the SafeScript runtime into HTML pages.';
		$lines[] = 'Capabilities: `document` (SafeDocument), `window` (SafeWindow), `Q` (SafeQ), `$` (Safe jQuery), `setTimeout`/`setInterval`, `console`.';
		$lines[] = 'DOM access is confined to the tool\'s root element via SafeHandle wrappers:';
		$lines[] = '- `element.style.color = "red"` → SafeStyle validates the value (blocks url(), expression())';
		$lines[] = '- `element.classList.add("x")` → SafeClassList with ownership check';
		$lines[] = '- `element.innerHTML = html` → sanitized (strips script, iframe, object tags)';
		$lines[] = '- `element.querySelector(".item")` → scoped to owned subtree only';
		$lines[] = '- Event listeners are type-allowlisted (click, input, change, etc.)';
		$lines[] = '';
		$lines[] = '### Q.js Client Framework';
		$lines[] = '';
		$lines[] = 'Q.js (github.com/Qbix/Q.js, served at /Q/Q.js) provides the tool system:';
		$lines[] = '';
		$lines[] = '- `Q.Tool.define(name, {init, methods}, defaultOptions)` — define a reusable component';
		$lines[] = '- Inside a tool: `this.element` (SafeHandle), `this.state` (read/write), `this.$()` (scoped jQuery)';
		$lines[] = '- `Q.Tool.define.components = true` → every tool auto-registers as a Web Component';
		$lines[] = '  - `Q.Tool.define("my/counter", ...)` registers `<my-counter>` as a Custom Element';
		$lines[] = '  - Attributes map to options: `<my-counter initial-count="5">` → `{initialCount: 5}`';
		$lines[] = '  - `connectedCallback` → `Q.activate`, `disconnectedCallback` → cleanup';
		$lines[] = '- `Q.Template.render(name, fields)` — Handlebars templates';
		$lines[] = '- `Q.activate(element)` — activate tools in a subtree';
		$lines[] = '';
		$lines[] = '### Creating a Browser Tool';
		$lines[] = '';
		$lines[] = '1. Push a `.safe` file with `@env browser` and `Q.Tool.define()`:';
		$lines[] = '';
		$lines[] = '```javascript';
		$lines[] = '/**';
		$lines[] = ' * @safescript 1.2';
		$lines[] = ' * @env browser';
		$lines[] = ' * @uses el: SafeHTMLElement';
		$lines[] = ' * @uses Q: SafeQ';
		$lines[] = ' */';
		$lines[] = 'Q.Tool.define("my/counter", {';
		$lines[] = '  init: function() {';
		$lines[] = '    var count = this.state.count || 0;';
		$lines[] = '    this.element.innerHTML = \'<button>Count: \' + count + \'</button>\';';
		$lines[] = '    var self = this;';
		$lines[] = '    this.element.querySelector("button").addEventListener("click", function() {';
		$lines[] = '      count = count + 1;';
		$lines[] = '      self.state.count = count;';
		$lines[] = '      self.element.querySelector("button").textContent = "Count: " + count;';
		$lines[] = '    });';
		$lines[] = '  }';
		$lines[] = '}, { count: 0 });';
		$lines[] = '```';
		$lines[] = '';
		$lines[] = '2. Push an HTML page that uses it:';
		$lines[] = '';
		$lines[] = '```html';
		$lines[] = '<!DOCTYPE html>';
		$lines[] = '<html><head><title>My App</title></head>';
		$lines[] = '<body>';
		$lines[] = '  <my-counter initial-count="5"></my-counter>';
		$lines[] = '  <script src="/tools/counter.safe"></script>';
		$lines[] = '</body></html>';
		$lines[] = '```';
		$lines[] = '';
		$lines[] = 'The server auto-injects `safescript.js` and `Q.SafeScript.js` before `</head>`.';
		$lines[] = '';
		$lines[] = '### Room Handler Example';
		$lines[] = '';
		$lines[] = 'Configure: `Q.webserver.sockets.rooms.{"game/$id": {"safe": "handlers/game/room.safe", "tick": 1000}}`';
		$lines[] = '';
		$lines[] = '```javascript';
		$lines[] = '/**';
		$lines[] = ' * @safescript 1.2';
		$lines[] = ' * @env room';
		$lines[] = ' * @needs room: Object';
		$lines[] = ' * @needs store: Object';
		$lines[] = ' */';
		$lines[] = 'if (room.event === "answer") {';
		$lines[] = '  var scores = store.get("scores") || {};';
		$lines[] = '  scores[room.socketId] = (scores[room.socketId] || 0) + 1;';
		$lines[] = '  store.set("scores", scores);';
		$lines[] = '  room.broadcast({type: "score", scores: scores});';
		$lines[] = '}';
		$lines[] = '```';
		$lines[] = '';
		$lines[] = '### File Permission Tiers';
		$lines[] = '- **none** / **styles** (.css) / **markup** (.html, .htm) / **script** (.js, .safe, etc.) / **code** (all except .php) / **server** (.php, never via file browser)';
		$lines[] = '- Call `my_permissions` to check your tier; call `safescript_capabilities` for the full capability vocabulary';
		$lines[] = '';
		$lines[] = '### Safedir (Persistent Storage)';
		$lines[] = 'Server-side `.safe` files at code tier can read/write `safedir/` in the branch directory. This is the only folder SafeScript file I/O can touch — no configs, no trunk files, no other branches. Even an owner\'s `.safe` handler cannot modify app configuration through file I/O. Use `safedir/` for caching, state persistence, temporary data, and inter-request storage.';
		$lines[] = '';
		$lines[] = '### Qbix Platform Integration';
		$lines[] = 'When this server runs a Qbix app, additional capabilities are injected into SafeScript scope by trusted platform plugins. The Users plugin provides `Users_loggedInUserId()`, `Users_fetch()`, `Users_roles()`. The Streams plugin provides `streams.fetch()`, `streams.post()`, `streams.related()` etc. These enforce Qbix access control — SafeScript code cannot bypass read/write levels. Call `safescript_capabilities` to see which capabilities are available on this server.';
		$lines[] = '';
		$lines[] = '## Detailed Documentation';
		$lines[] = '';
		$lines[] = 'Fetch these for full API references when writing `.safe` files:';
		$lines[] = '- **SafeScript language**: https://' . $host . '/Q/docs/safescript.md — what\'s allowed, what\'s blocked, auto-async model, execution guards';
		$lines[] = '- **Q.js tool system**: https://' . $host . '/Q/docs/q-tools.md — Q.Tool.define, Web Components, Q.Template, Q.Event, Q.Method';
		$lines[] = '- **DOM membrane**: https://' . $host . '/Q/docs/dom-membrane.md — SafeHandle methods, SafeStyle properties, SafeDocument, SafeQ, ownership model, event bridge, safedir';
		$lines[] = '';
		$lines[] = '## Workflow';
		$lines[] = '';
		$lines[] = '### Code Editing';
		$lines[] = '1. Connect to /mcp and send `initialize`';
		$lines[] = '2. Call `branch_list` to see existing branches, or `branch_create` to make a new one';
		$lines[] = '3. Use `file_list` and `file_read` to explore the codebase';
		$lines[] = '4. Make changes with `branch_push` (individual files) or `branch_patch` (unified diffs)';
		$lines[] = '5. Call `branch_request_merge` when ready to merge to production';
		$lines[] = '';
		$lines[] = '### Site Configuration';
		$lines[] = '1. Authenticate with `panel_login` or use a pre-created API token';
		$lines[] = '2. Call `panel_config_schema` to discover available settings';
		$lines[] = '3. Use `panel_config_get` to see current values';
		$lines[] = '4. Apply changes with `panel_config_update`';
		$lines[] = '';
		$lines[] = '## Discovery';
		$lines[] = '';
		$lines[] = '- MCP manifest: https://' . $host . '/.well-known/mcp.json';
		$lines[] = '- OpenAPI spec: https://' . $host . '/.well-known/openapi.json';
		$lines[] = '- OpenAI plugin: https://' . $host . '/.well-known/ai-plugin.json';
		$lines[] = '';
		$lines[] = '## REST API';
		$lines[] = '';
		$lines[] = 'Branch tools are available at /api/branch/{action} via POST with JSON body.';
		$lines[] = 'Panel tools are available at /Q/api/{route} via POST with JSON body and Bearer token.';
		$lines[] = '';

		return implode("\n", $lines);
	}

	/**
	 * OpenClaiming endpoint. Serves signed claims from three sources:
	 *
	 * 1. claims/{domain}/{name}.php  → dynamic, auto-signed by server
	 * 2. claims/{domain}/{name}.json → template, auto-signed by server
	 * 3. web/.well-known/openclaiming/{domain}/{name}.json → pre-signed, as-is
	 *
	 * Server auto-generates its own claim at {hostname}/server.json.
	 * Signed claims are cached in files/Q/cached/claims/ keyed by mtime.
	 */
	static function wellKnownOpenClaiming($parsed, $wellKnown)
	{
		$host = $parsed['headers']['host'] ?? 'localhost';
		$hostname = preg_replace('/:\d+$/', '', $host);

		// Strip "openclaiming/" prefix
		$claimPath = substr($wellKnown, strlen('openclaiming/'));
		if (!$claimPath) return null;

		// Security: block traversal
		if (strpos($claimPath, '..') !== false) {
			return array('status' => 400, 'body' => 'Invalid path');
		}

		// 1. Auto-generated server identity claim
		if ($claimPath === $hostname . '/server.json' || $claimPath === 'server.json') {
			$claim = Q_WebServer_Identity::serverClaim($hostname);
			if (!$claim) {
				return array('status' => 500,
					'body' => json_encode(array('error' => 'Could not generate claim')),
					'headers' => array('Content-Type' => 'application/json'));
			}
			return self::claimResponse($claim);
		}

		// Find base directories
		$base = defined('APP_DIR') ? APP_DIR : dirname(self::$rootDir);
		$claimsDir = $base . DS . 'claims';
		$cacheDir = $base . DS . 'files' . DS . 'Q' . DS . 'cached' . DS . 'claims';

		// Strip .json extension for lookup
		$lookupPath = preg_replace('/\.json$/', '', $claimPath);
		$safePath = str_replace('/', DS, $lookupPath);

		// 2. PHP claim (dynamic, auto-signed)
		$phpFile = $claimsDir . DS . $safePath . '.php';
		if (file_exists($phpFile)) {
			$params = $parsed['query'] ?? '';
			$queryParams = array();
			if ($params) parse_str($params, $queryParams);
			$claim = self::loadClaimPhp($phpFile, $queryParams);
			if ($claim) {
				$claim = Q_WebServer_Identity::signClaim($claim);
				return self::claimResponse($claim);
			}
		}

		// 3. JSON template (static, auto-signed with caching)
		$jsonFile = $claimsDir . DS . $safePath . '.json';
		if (file_exists($jsonFile)) {
			$mtime = filemtime($jsonFile);
			$cacheFile = $cacheDir . DS . $safePath . '.' . $mtime . '.json';

			// Cache hit
			if (file_exists($cacheFile)) {
				$cached = json_decode(file_get_contents($cacheFile), true);
				if ($cached) return self::claimResponse($cached);
			}

			// Sign and cache
			$template = json_decode(file_get_contents($jsonFile), true);
			if ($template) {
				$signed = Q_WebServer_Identity::signClaim($template);
				$dir = dirname($cacheFile);
				if (!is_dir($dir)) @mkdir($dir, 0755, true);
				file_put_contents($cacheFile, json_encode($signed, JSON_UNESCAPED_SLASHES));
				return self::claimResponse($signed);
			}
		}

		// 4. Fall through to static file serving (pre-signed claims in web/)
		return null;
	}

	private static function loadClaimPhp($file, $params = array())
	{
		try {
			$claim = include $file;
			if (is_array($claim)) return $claim;
		} catch (\Exception $e) {
			// Log but don't crash
		}
		return null;
	}

	private static function claimResponse($claim)
	{
		return array('status' => 200,
			'body' => json_encode($claim, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
			'headers' => array(
				'Content-Type' => 'application/json',
				'Access-Control-Allow-Origin' => '*',
				'Cache-Control' => 'public, max-age=300',
			));
	}

	static function handleBulkImageZip($client, $parsed)
	{
		if (!class_exists('ZipArchive')) {
			self::sendResponse($client, 500, 'ZipArchive extension not available');
			return;
		}

		// Parse form data
		$body = $parsed['body'] ?? '';
		parse_str($body, $post);
		$files = json_decode($post['files'] ?? '[]', true);
		if (!$files || !is_array($files) || count($files) > 200) {
			self::sendResponse($client, 400, 'Invalid files list');
			return;
		}

		$tmpZip = tempnam(sys_get_temp_dir(), 'qbix_zip_') . '.zip';
		$zip = new \ZipArchive();
		if ($zip->open($tmpZip, \ZipArchive::CREATE) !== true) {
			self::sendResponse($client, 500, 'Cannot create ZIP');
			return;
		}

		$rename = !empty($post['rename']) && $post['rename'] !== '0';

		foreach ($files as $url) {
			// Parse URL into path + query
			$parts = parse_url($url);
			$path = $parts['path'] ?? '';
			$query = $parts['query'] ?? '';
			$qp = array();
			if ($query) parse_str($query, $qp);

			$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
			$fsPath = self::resolveStatic($path);

			// Try image handler (resize/convert)
			$fakeParsed = array(
				'path' => $path,
				'query' => $query,
				'headers' => $parsed['headers'] ?? array(),
			);
			$imgResponse = Q_WebServer_Image::handle($fsPath, $path, $fakeParsed);

			if ($imgResponse && !empty($imgResponse['body'])) {
				$filename = pathinfo($path, PATHINFO_FILENAME) . '.' . $ext;
				if ($rename && !empty($qp['w'])) {
					$filename = pathinfo($path, PATHINFO_FILENAME) . '-' . $qp['w'] . 'w.' . $ext;
				}
				$zip->addFromString($filename, $imgResponse['body']);
			} elseif ($fsPath && is_file($fsPath)) {
				$zip->addFile($fsPath, pathinfo($path, PATHINFO_BASENAME));
			}
		}

		$zip->close();

		if (!file_exists($tmpZip)) {
			self::sendResponse($client, 500, 'ZIP creation failed');
			return;
		}

		$zipData = file_get_contents($tmpZip);
		@unlink($tmpZip);

		self::sendResponse($client, 200, $zipData, 'application/zip', array(
			'Content-Disposition' => 'attachment; filename="images.zip"',
			'Content-Length' => (string) strlen($zipData),
		));
	}

	static function cleanupUploadFiles()
	{
		foreach (self::$uploadTempFiles as $f) {
			if ($f && file_exists($f)) @unlink($f);
		}
		self::$uploadTempFiles = array();
	}

	/**
	 * Handle an incoming remote event forwarded from another Qbix server.
	 * Verifies HMAC signature if internal secret is configured.
	 * @method handleRemoteEvent
	 * @static
	 */
	/** @var array Message IDs already processed — prevents loops in federation */
	static $seenMessages = array();
	/** @var integer TTL for seen messages in seconds */
	static $seenMessageTTL = 3600; // 1 hour

	static function handleRemoteEvent($parsed)
	{
		$body = json_decode($parsed['body'], true);
		if (!$body || empty($body['event'])) {
			return array('status' => 400,
				'body' => json_encode(array('error' => 'Missing event')),
				'headers' => array('Content-Type' => 'application/json'));
		}

		// Per-message loop prevention
		$msgId = $body['_msgId'] ?? '';
		if ($msgId) {
			// Evict expired entries
			$now = time();
			foreach (self::$seenMessages as $id => $ts) {
				if ($now - $ts > self::$seenMessageTTL) unset(self::$seenMessages[$id]);
			}
			// Check if already seen
			if (isset(self::$seenMessages[$msgId])) {
				return array('status' => 200,
					'body' => json_encode(array('_duplicate' => true, '_msgId' => $msgId)),
					'headers' => array('Content-Type' => 'application/json'));
			}
			// Mark as seen
			self::$seenMessages[$msgId] = $now;
		}

		// Verify signature — check X-Q-HMAC header (Platform convention)
		// or Q.sig in body (Q_Utils::sign convention). Either is valid.
		$secret = Q_Config::get('Q', 'internal', 'secret', null);
		if ($secret) {
			$hmacHeader = $parsed['headers']['x-q-hmac'] ?? '';
			$bodyValid = Q_WebServer_Identity::verify($body, $secret);
			$headerValid = $hmacHeader && hash_equals(
				hash_hmac('sha1', $parsed['body'], $secret), $hmacHeader
			);
			if (!$bodyValid && !$headerValid) {
				return array('status' => 401,
					'body' => json_encode(array('error' => 'Invalid signature')),
					'headers' => array('Content-Type' => 'application/json'));
			}
		}

		// Check fingerprint against known peers
		$fingerprint = $parsed['headers']['x-q-fingerprint'] ?? '';
		$knownPeers = Q_Config::get('Q', 'federation', 'peers', array());
		if ($knownPeers && $fingerprint) {
			$trusted = false;
			foreach ($knownPeers as $peer) {
				if (($peer['fingerprint'] ?? '') === $fingerprint) {
					$trusted = true; break;
				}
			}
			if (!$trusted && Q_Config::get('Q', 'federation', 'requireKnownPeers', false)) {
				return array('status' => 403,
					'body' => json_encode(array('error' => 'Unknown peer')),
					'headers' => array('Content-Type' => 'application/json'));
			}
		}

		$eventName = $body['event'];
		$params = $body['params'] ?? array();

		// Dispatch locally — skip remote forwarding to avoid loops
		$saved = Q_Config::get('Q', 'handlersRemote', $eventName, null);
		if ($saved) Q_Config::set('Q', 'handlersRemote', $eventName, null);

		$result = null;
		Q::event($eventName, $params, false, false, $result);

		if ($saved) Q_Config::set('Q', 'handlersRemote', $eventName, $saved);

		return array('status' => 200,
			'body' => json_encode($result),
			'headers' => array('Content-Type' => 'application/json'));
	}

	/**
	 * Ensure a string is a valid regex. If it already has delimiters
	 * (starts with # / ~ { or another non-alnum), return as-is.
	 * Otherwise wrap with #^ ... $# so plain strings like
	 * "/wp-admin/" work as patterns without manual delimiters.
	 * @method ensureRegex
	 * @static
	 * @param {string} $pattern
	 * @return {string}
	 */
	static function ensureRegex($pattern)
	{
		if ($pattern === '') return "\x01^\$\x01";
		// Only treat # as a pre-existing delimiter (our convention).
		if ($pattern[0] === '#') {
			return $pattern;
		}
		// Use \x01 as delimiter — won't appear in URL patterns
		return "\x01" . $pattern . "\x01";
	}

	/**
	 * Return the standard HTTP reason phrase for a status code.
	 * @method statusText
	 * @static
	 * @param {integer} $code HTTP status code
	 * @return {string} Reason phrase (e.g. "OK", "Not Found")
	 */
	static function statusText($code)
	{
		static $reasons = array(
			100=>'Continue', 101=>'Switching Protocols',
			200=>'OK', 201=>'Created', 202=>'Accepted', 204=>'No Content', 206=>'Partial Content',
			301=>'Moved Permanently', 302=>'Found', 303=>'See Other', 304=>'Not Modified',
			307=>'Temporary Redirect', 308=>'Permanent Redirect',
			400=>'Bad Request', 401=>'Unauthorized', 402=>'Payment Required', 403=>'Forbidden',
			404=>'Not Found', 405=>'Method Not Allowed', 406=>'Not Acceptable',
			408=>'Request Timeout', 409=>'Conflict', 410=>'Gone', 411=>'Length Required',
			412=>'Precondition Failed', 413=>'Payload Too Large', 414=>'URI Too Long',
			415=>'Unsupported Media Type', 416=>'Range Not Satisfiable',
			422=>'Unprocessable Entity', 423=>'Locked', 428=>'Precondition Required',
			429=>'Too Many Requests', 431=>'Request Header Fields Too Large',
			451=>'Unavailable For Legal Reasons',
			500=>'Internal Server Error', 501=>'Not Implemented', 502=>'Bad Gateway',
			503=>'Service Unavailable', 504=>'Gateway Timeout',
		);
		$code = (int) $code;
		if (isset($reasons[$code])) return $reasons[$code];
		// Unknown codes get their class's generic phrase, never "OK" for an error.
		$c = intdiv($code, 100);
		return array(1=>'Informational', 2=>'Success', 3=>'Redirection', 4=>'Client Error', 5=>'Server Error')[$c] ?? 'Unknown';
	}
}
