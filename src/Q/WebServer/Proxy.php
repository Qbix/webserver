<?php
/**
 * @module Q
 */

/**
 * Reverse proxy header handling for Q_WebServer.
 *
 * When behind Cloudflare, AWS ALB, Caddy, nginx, etc.,
 * the client's real IP and protocol are in X-Forwarded-*
 * headers. This class extracts them from trusted proxies.
 *
 * Config:
 *   "Q": { "webserver": { "proxy": {
 *     "trusted": ["127.0.0.1", "10.0.0.0/8", "172.16.0.0/12",
 *       "192.168.0.0/16", "173.245.48.0/20", "103.21.244.0/22"],
 *     "headers": {
 *       "ip": "X-Forwarded-For",
 *       "proto": "X-Forwarded-Proto",
 *       "host": "X-Forwarded-Host"
 *     }
 *   }}}
 *
 * Only loopback is trusted by default. Add your
 * own load balancer IPs as needed.
 *
 * @class Q_WebServer_Proxy
 */
class Q_WebServer_Proxy
{
	static $trusted = null;

	/**
	 * Extract the real client IP from proxy headers.
	 * Only trusts headers from configured proxy IPs.
	 *
	 * @method clientIp
	 * @static
	 * @param {string} $directIp The socket-level remote IP
	 * @param {array} $headers Request headers (lowercase keys)
	 * @return {string} Real client IP
	 */
	static function clientIp($directIp, $headers)
	{
		if (!self::isTrusted($directIp)) return $directIp;

		$headerName = strtolower(Q_Config::get(
			'Q', 'webserver', 'proxy', 'headers', 'ip',
			'x-forwarded-for'
		));

		$forwarded = $headers[$headerName] ?? '';
		if (!$forwarded) return $directIp;

		// X-Forwarded-For: client, proxy1, proxy2
		// Rightmost untrusted IP is the real client
		if (!is_string($forwarded) || strlen($forwarded)>8192) return $directIp;
		$ips = array_map('trim', explode(',', $forwarded));
		foreach ($ips as $ip) if (!filter_var($ip,FILTER_VALIDATE_IP)) return $directIp;
		for ($i = count($ips) - 1; $i >= 0; $i--) {
			if (!self::isTrusted($ips[$i])) {
				return $ips[$i];
			}
		}
		return $ips[0]; // all trusted, use leftmost
	}

	/**
	 * Extract the real protocol (http/https).
	 *
	 * @method clientProto
	 * @static
	 * @param {string} $directIp
	 * @param {array} $headers
	 * @param {boolean} $isTls Whether connection is TLS
	 * @return {string} 'http' or 'https'
	 */
	static function clientProto($directIp, $headers, $isTls = false)
	{
		if ($isTls) return 'https';
		if (!self::isTrusted($directIp)) return 'http';

		$headerName = strtolower(Q_Config::get(
			'Q', 'webserver', 'proxy', 'headers', 'proto',
			'x-forwarded-proto'
		));
		$proto = $headers[$headerName] ?? '';
		return is_string($proto) && strtolower(trim($proto)) === 'https' ? 'https' : 'http';
	}

	/**
	 * Extract the real host.
	 *
	 * @method clientHost
	 * @static
	 * @param {string} $directIp
	 * @param {array} $headers
	 * @return {string}
	 */
	static function clientHost($directIp, $headers)
	{
		if (self::isTrusted($directIp)) {
			$headerName = strtolower(Q_Config::get(
				'Q', 'webserver', 'proxy', 'headers', 'host',
				'x-forwarded-host'
			));
			$host = $headers[$headerName] ?? '';
			if ($host) return $host;
		}
		return $headers['host'] ?? 'localhost';
	}

    /** Canonical serialized HTTP origin: never compare only hostnames. */
    static function canonicalOrigin($value)
    {
        if (!is_string($value) || !preg_match('~^(https?)://([a-z0-9.-]+|\[[a-f0-9:]+\])(?::([0-9]{1,5}))?$~iD',$value,$m)) return null;
        $scheme = strtolower($m[1]); $host = strtolower($m[2]);
        $port = isset($m[3]) ? (int)$m[3] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) return null;
        if ($host[0] === '[' && !filter_var(substr($host,1,-1),FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)) return null;
        return $scheme.'://'.$host.(($scheme==='https'&&$port===443)||($scheme==='http'&&$port===80)?'':':'.$port);
    }

    static function requestOrigin($parsed)
    {
        $headers = array_change_key_case($parsed['headers'] ?? array(),CASE_LOWER);
        $direct = $parsed['_directIp'] ?? '';
        $host = $direct ? self::clientHost($direct,$headers) : ($headers['host'] ?? '');
        $scheme = $parsed['_scheme'] ?? $parsed['scheme'] ?? null;
        if ($scheme !== 'http' && $scheme !== 'https') $scheme = self::clientProto($direct,$headers,!empty($parsed['_isTls']));
        return self::canonicalOrigin($scheme.'://'.$host);
    }

    /** Exact configured origin allowlist; non-browser missing origins are handled by callers. */
    static function allowedOrigin($origin,$parsed,$configured=array())
    {
        $origin = self::canonicalOrigin($origin);
        if (!$origin) return false;
        if ($origin === self::requestOrigin($parsed)) return true;
        foreach ((array)$configured as $candidate) if ($origin === self::canonicalOrigin($candidate)) return true;
        return false;
    }

    /** Valid IP from a TCP peer endpoint, including IPv6. */
    static function peerIp($peer)
    {
        if (!is_string($peer) || $peer === '') return null;
        if (filter_var($peer,FILTER_VALIDATE_IP)) return inet_ntop(inet_pton($peer));
        if (preg_match('/^\[([^\]]+)\]:[0-9]+$/D',$peer,$m)) $ip=$m[1];
        else $ip=substr($peer,0,strrpos($peer,':') ?: 0);
        return filter_var($ip,FILTER_VALIDATE_IP) ? inet_ntop(inet_pton($ip)) : null;
    }

	/**
	 * Check if an IP is a trusted proxy.
	 *
	 * @method isTrusted
	 * @static
	 * @param {string} $ip
	 * @return {boolean}
	 */
	static function isTrusted($ip)
	{
		if (self::$trusted === null) {
			self::$trusted = Q_Config::get(
				'Q', 'webserver', 'proxy', 'trusted',
				array('127.0.0.1', '::1')
			);
		}
		if (!is_array(self::$trusted) || !filter_var($ip,FILTER_VALIDATE_IP)) return false;
		foreach (self::$trusted as $range) {
			if (!is_string($range)) continue;
			if (strpos($range, '/') !== false) {
				if (self::ipInCidr($ip, $range)) return true;
			} else {
				if ($ip === $range) return true;
			}
		}
		return false;
	}

	/**
	 * Check if IP is within a CIDR range.
	 */
	static function ipInCidr($ip, $cidr)
	{
        list($subnet,$bits)=explode('/',$cidr,2);
        $a=@inet_pton($ip);$b=@inet_pton($subnet);
        if ($a===false||$b===false||strlen($a)!==strlen($b)||!ctype_digit($bits)||(int)$bits>strlen($a)*8) return false;
        $n=(int)$bits;$bytes=intdiv($n,8);$rest=$n%8;
        return substr($a,0,$bytes)===substr($b,0,$bytes) && (!$rest || ((ord($a[$bytes])^ord($b[$bytes])) & (255 << (8-$rest)))===0);
    }
}
