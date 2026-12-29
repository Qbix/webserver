<?php
/**
 * Q_WebServer_DbProvisioner
 *
 * Auto-provisions SQLite databases for Qbix apps when no MySQL/Postgres
 * connection is configured. This lets apps work out of the box without
 * requiring a separate database server.
 *
 * Usage:
 *   Q_WebServer_DbProvisioner::ensureDbConfig($appDir);
 *
 * On first run this creates:
 *   local/db.json  — Db connection config pointing to SQLite files
 *   local/db/      — directory containing the .sqlite files
 *
 * When MySQL or Postgres is already configured (via local/db.json or the
 * app's config/app.json), this class does nothing.
 *
 * For branches, call cloneForBranch() to copy the main SQLite databases
 * into the branch's CoW directory.
 */
class Q_WebServer_DbProvisioner
{
	/**
	 * Check whether the app has DB connections configured.
	 * If not, auto-provision SQLite databases.
	 *
	 * @method ensureDbConfig
	 * @static
	 * @param {string} $appDir  The app's root directory (APP_DIR)
	 * @return {array}  Status: ['provisioned' => bool, 'connections' => [...]]
	 */
	static function ensureDbConfig($appDir)
	{
		$localDbJson = $appDir . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . 'db.json';

		// If local/db.json already exists, the user has configured their DB
		if (file_exists($localDbJson)) {
			$existing = json_decode(file_get_contents($localDbJson), true);
			$conns = $existing['Db']['connections'] ?? array();
			// Check if any connection is non-SQLite
			foreach ($conns as $name => $info) {
				$dsn = $info['dsn'] ?? '';
				if ($dsn && stripos($dsn, 'sqlite') !== 0) {
					// MySQL/Postgres configured — don't touch it
					return array('provisioned' => false, 'connections' => $conns, 'reason' => 'external_db_configured');
				}
			}
			// SQLite already configured — still fine
			if (!empty($conns)) {
				return array('provisioned' => false, 'connections' => $conns, 'reason' => 'sqlite_already_configured');
			}
		}

		// Read the app's config to find declared connections
		$appJsonPath = $appDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.json';
		if (!file_exists($appJsonPath)) {
			return array('provisioned' => false, 'connections' => array(), 'reason' => 'no_app_json');
		}

		$appJson = self::parseJson($appJsonPath);
		if (!$appJson) {
			return array('provisioned' => false, 'connections' => array(), 'reason' => 'invalid_app_json');
		}

		$appName = $appJson['Q']['app'] ?? basename($appDir);
		$appConnections = $appJson['Q']['appInfo']['connections'] ?? array();

		// Also scan plugins for their connections
		$plugins = $appJson['Q']['plugins'] ?? array();
		$pluginConnections = array();
		foreach ($plugins as $k => $v) {
			$pluginName = is_numeric($k) ? $v : $k;
			$pluginDir = self::findPluginDir($appDir, $pluginName);
			if ($pluginDir) {
				$pJson = self::parseJson($pluginDir . '/config/plugin.json');
				if ($pJson) {
					$pConns = $pJson['Q']['pluginInfo'][$pluginName]['connections'] ?? array();
					foreach ($pConns as $conn) {
						$pluginConnections[$conn] = $pluginName;
					}
				}
			}
		}

		// Merge: app connections + plugin connections
		$allConnections = array_unique(array_merge($appConnections, array_keys($pluginConnections)));
		if (empty($allConnections)) {
			return array('provisioned' => false, 'connections' => array(), 'reason' => 'no_connections_declared');
		}

		// Create local/db/ directory
		$dbDir = $appDir . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . 'db';
		if (!is_dir($dbDir)) {
			@mkdir($dbDir, 0755, true);
		}

		// Build the config
		$dbConfig = array('Db' => array('connections' => array()));
		foreach ($allConnections as $connName) {
			$dbFile = $dbDir . DIRECTORY_SEPARATOR . strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $connName)) . '.sqlite';
			$dbConfig['Db']['connections'][$connName] = array(
				'dsn' => 'sqlite:' . $dbFile,
				'prefix' => strtolower(preg_replace('/[^a-z0-9]/i', '_', $connName)) . '_',
				'driver_options' => array('3' => 2), // PDO::ATTR_ERRMODE => ERRMODE_EXCEPTION
			);
		}

		// Ensure local/ directory exists
		$localDir = $appDir . DIRECTORY_SEPARATOR . 'local';
		if (!is_dir($localDir)) {
			@mkdir($localDir, 0755, true);
		}

		// Write the config
		file_put_contents($localDbJson, json_encode($dbConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

		return array(
			'provisioned' => true,
			'connections' => $dbConfig['Db']['connections'],
			'dbDir' => $dbDir,
			'configFile' => $localDbJson,
		);
	}

	/**
	 * Clone the main (trunk) SQLite databases for a branch.
	 *
	 * Copies each .sqlite file from the app's local/db/ into the branch's
	 * CoW root, and writes a local/db.json pointing at the copies.
	 *
	 * @method cloneForBranch
	 * @static
	 * @param {string} $appDir     The trunk app directory
	 * @param {string} $branchRoot The branch's CoW root directory
	 * @param {array|null} $overrideConfig  Optional DB config override (e.g. specific MySQL for this branch)
	 * @return {array}  Status
	 */
	static function cloneForBranch($appDir, $branchRoot, $overrideConfig = null)
	{
		// If override specifies a non-SQLite DB, use that
		if ($overrideConfig) {
			$branchLocalDir = $branchRoot . DIRECTORY_SEPARATOR . 'local';
			if (!is_dir($branchLocalDir)) @mkdir($branchLocalDir, 0755, true);
			$branchDbJson = $branchLocalDir . DIRECTORY_SEPARATOR . 'db.json';
			file_put_contents($branchDbJson, json_encode(
				array('Db' => array('connections' => $overrideConfig)),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			));
			return array('cloned' => false, 'reason' => 'override_applied', 'config' => $overrideConfig);
		}

		// Find the trunk's SQLite databases
		$trunkDbDir = $appDir . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . 'db';
		if (!is_dir($trunkDbDir)) {
			return array('cloned' => false, 'reason' => 'no_trunk_db_dir');
		}

		// Read the trunk's db.json to understand connections
		$trunkDbJson = $appDir . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . 'db.json';
		if (!file_exists($trunkDbJson)) {
			return array('cloned' => false, 'reason' => 'no_trunk_db_config');
		}
		$trunkConfig = json_decode(file_get_contents($trunkDbJson), true);
		$trunkConns = $trunkConfig['Db']['connections'] ?? array();

		// Create branch's db directory
		$branchDbDir = $branchRoot . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . 'db';
		if (!is_dir($branchDbDir)) @mkdir($branchDbDir, 0755, true);

		// Clone each SQLite file and update the DSN
		$branchConns = array();
		$clonedFiles = array();
		foreach ($trunkConns as $connName => $connInfo) {
			$dsn = $connInfo['dsn'] ?? '';
			if (stripos($dsn, 'sqlite:') !== 0) {
				// Non-SQLite — keep as-is (branch shares the same MySQL/Postgres)
				$branchConns[$connName] = $connInfo;
				continue;
			}
			$trunkDbFile = substr($dsn, 7); // strip "sqlite:"
			$branchDbFile = $branchDbDir . DIRECTORY_SEPARATOR . basename($trunkDbFile);

			if (file_exists($trunkDbFile)) {
				// Copy the SQLite file — this gives the branch its own data
				copy($trunkDbFile, $branchDbFile);
				$clonedFiles[] = basename($trunkDbFile);
			}
			// Point the branch's DSN at the clone
			$branchConns[$connName] = $connInfo;
			$branchConns[$connName]['dsn'] = 'sqlite:' . $branchDbFile;
		}

		// Write branch's db.json
		$branchLocalDir = $branchRoot . DIRECTORY_SEPARATOR . 'local';
		if (!is_dir($branchLocalDir)) @mkdir($branchLocalDir, 0755, true);
		$branchDbJsonPath = $branchLocalDir . DIRECTORY_SEPARATOR . 'db.json';
		file_put_contents($branchDbJsonPath, json_encode(
			array('Db' => array('connections' => $branchConns)),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		));

		return array(
			'cloned' => true,
			'clonedFiles' => $clonedFiles,
			'branchDbDir' => $branchDbDir,
			'connections' => $branchConns,
		);
	}

	/**
	 * Get the status of database provisioning for an app.
	 *
	 * @method status
	 * @static
	 * @param {string} $appDir
	 * @return {array}
	 */
	static function status($appDir)
	{
		$localDbJson = $appDir . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . 'db.json';
		$dbDir = $appDir . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . 'db';

		$result = array(
			'configured' => false,
			'type' => null,
			'connections' => array(),
			'databases' => array(),
		);

		if (file_exists($localDbJson)) {
			$config = json_decode(file_get_contents($localDbJson), true);
			$conns = $config['Db']['connections'] ?? array();
			$result['configured'] = !empty($conns);
			$result['connections'] = $conns;

			// Determine type
			$types = array();
			foreach ($conns as $name => $info) {
				$dsn = $info['dsn'] ?? '';
				$type = 'unknown';
				if (stripos($dsn, 'sqlite:') === 0) {
					$type = 'sqlite';
					$dbFile = substr($dsn, 7);
					$result['databases'][$name] = array(
						'type' => 'sqlite',
						'file' => $dbFile,
						'exists' => file_exists($dbFile),
						'size' => file_exists($dbFile) ? filesize($dbFile) : 0,
					);
				} elseif (stripos($dsn, 'mysql:') === 0) {
					$type = 'mysql';
				} elseif (stripos($dsn, 'pgsql:') === 0) {
					$type = 'pgsql';
				}
				$types[] = $type;
			}
			$types = array_unique($types);
			$result['type'] = count($types) === 1 ? $types[0] : 'mixed';
		}

		return $result;
	}

	// ── Private helpers ──

	/**
	 * Parse a JSON file with Qbix-style comments and trailing commas.
	 */
	private static function parseJson($path)
	{
		if (!is_file($path)) return null;
		$raw = file_get_contents($path);
		// Strip // comments and /* */ comments outside strings
		$len = strlen($raw);
		$out = '';
		$i = 0;
		while ($i < $len) {
			$ch = $raw[$i];
			if ($ch === '"') {
				$out .= $ch; $i++;
				while ($i < $len) {
					$c = $raw[$i]; $out .= $c; $i++;
					if ($c === '\\' && $i < $len) { $out .= $raw[$i]; $i++; }
					elseif ($c === '"') break;
				}
			} elseif ($ch === '/' && $i + 1 < $len && $raw[$i + 1] === '/') {
				$i += 2;
				while ($i < $len && $raw[$i] !== "\n") $i++;
			} elseif ($ch === '/' && $i + 1 < $len && $raw[$i + 1] === '*') {
				$i += 2;
				while ($i < $len - 1 && !($raw[$i] === '*' && $raw[$i + 1] === '/')) $i++;
				if ($i < $len - 1) $i += 2;
			} else {
				$out .= $ch; $i++;
			}
		}
		$out = preg_replace('/,\s*([\]\}])/', '$1', $out);
		$out = str_replace(array("\t", "\r"), array('  ', ''), $out);
		return json_decode($out, true);
	}

	/**
	 * Find a plugin's directory on disk.
	 */
	private static function findPluginDir($appDir, $pluginName)
	{
		$candidates = array(
			$appDir . '/platform/plugins/' . $pluginName,
			$appDir . '/platform/platform/plugins/' . $pluginName,
			$appDir . '/../platform/plugins/' . $pluginName,
			$appDir . '/../platform/platform/plugins/' . $pluginName,
		);

		// Also check local/paths.json for the platform path
		$pathsJson = $appDir . '/local/paths.json';
		if (file_exists($pathsJson)) {
			$paths = json_decode(file_get_contents($pathsJson), true);
			if (!empty($paths['platform'])) {
				array_unshift($candidates, $paths['platform'] . '/plugins/' . $pluginName);
			}
		}

		foreach ($candidates as $dir) {
			if (is_dir($dir)) return realpath($dir);
		}
		return null;
	}
}
