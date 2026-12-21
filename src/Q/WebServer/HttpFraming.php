<?php
/** One bounded HTTP/1 request boundary for readiness, parsing and pipelining. */
class Q_WebServer_HttpFraming
{
    const HEADER_BYTES = 65536;
    const CHUNK_METADATA_BYTES = 65536;

    static function bodyLimit($limit)
    {
        return $limit > 0 ? min((int)$limit, PHP_INT_MAX - 131072) : 8388608;
    }

    static function bufferLimit($limit)
    {
        return self::bodyLimit($limit) + self::HEADER_BYTES + self::CHUNK_METADATA_BYTES;
    }

    private static function error($status = 400, $flag = '_malformed')
    {
        return array('complete'=>false, 'error'=>$status, 'flag'=>$flag);
    }

    private static function token($name)
    {
        return (bool)preg_match('/\A[A-Za-z0-9!#$%&\'*+\-.^_`|~]+\z/', $name);
    }

    private static function field($line)
    {
        $colon = strpos($line, ':');
        if ($colon === false || !self::token(substr($line, 0, $colon))) return null;
        $value = trim(substr($line, $colon + 1), " \t");
        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)) return null;
        return array(substr($line, 0, $colon), $value);
    }

    /** Incomplete input has no error. Invalid input is rejected before dispatch. */
    static function inspect($raw, $maxBody = 8388608, $decode = false)
    {
        $maxBody = self::bodyLimit($maxBody);
        $length = strlen($raw);
        $end = strpos($raw, "\r\n\r\n");
        if ($end === false) return $length > self::HEADER_BYTES
            ? self::error(431) : array('complete'=>false, 'error'=>0);
        $offset = $end + 4;
        if ($offset > self::HEADER_BYTES) return self::error(431);
        $lines = explode("\r\n", substr($raw, 0, $end));
        $requestLine = array_shift($lines);
        if (!preg_match('/\A([^ ]+) ([^\x00-\x20\x7f]+) HTTP\/(1\.[01])\z/', $requestLine, $match)
            || !self::token($match[1])) return self::error();
        $method = $match[1]; $uri = $match[2]; $httpVersion = $match[3];
        $known = array('GET','HEAD','POST','PUT','DELETE','PATCH','OPTIONS','TRACE','CONNECT');
        if (!in_array($method, $known, true) && in_array(strtoupper($method), $known, true)) {
            return self::error(501, '_badMethod');
        }
        $headers = array(); $rawHeaders = array(); $last = null;
        foreach ($lines as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                // Preserve legacy folding for ordinary fields only. Routing and
                // framing fields must have one unambiguous physical field line.
                if ($last === null || in_array($last, array('host','content-length','transfer-encoding'), true)
                    || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $line)) return self::error(400, '_badHeaders');
                $continuation = ' ' . trim($line, " \t");
                $headers[$last] .= $continuation;
                $rawHeaders[count($rawHeaders)-1] .= $continuation;
                continue;
            }
            $field = self::field($line);
            if ($field === null) return self::error(400, '_badHeaders');
            list($name, $value) = $field;
            $key = strtolower($name);
            if (isset($headers[$key]) && in_array($key, array('host','content-length','transfer-encoding'), true)) {
                return self::error(400, $key === 'host' ? '_duplicateHost' : '_malformed');
            }
            $headers[$key] = isset($headers[$key]) ? $headers[$key] . ', ' . $value : $value;
            $rawHeaders[] = $name . ': ' . $value;
            $last = $key;
        }
        $chunked = isset($headers['transfer-encoding']);
        if ($chunked && (isset($headers['content-length']) || $httpVersion !== '1.1'
            || strtolower($headers['transfer-encoding']) !== 'chunked')) return self::error();
        $bodyBytes = 0;
        if (isset($headers['content-length'])) {
            $value = $headers['content-length'];
            if (!preg_match('/\A[0-9]+\z/', $value)) return self::error();
            $value = ltrim($value, '0');
            $ceiling = (string)$maxBody;
            if (strlen($value) > strlen($ceiling)
                || (strlen($value) === strlen($ceiling) && strcmp($value, $ceiling) > 0)) return self::error(413);
            $bodyBytes = (int)$value;
        }
        $result = compact('method', 'uri', 'httpVersion', 'headers', 'rawHeaders');
        $result += array('complete'=>false, 'error'=>0, 'body'=>'');
        if (!$chunked) {
            $consumed = $offset + $bodyBytes;
            if ($length < $consumed) return $result;
            $result['complete'] = true; $result['consumed'] = $consumed;
            if ($decode) $result['body'] = substr($raw, $offset, $bodyBytes);
            return $result;
        }
        $position = $offset; $metadata = 0; $parts = array();
        while (true) {
            $lineEnd = strpos($raw, "\r\n", $position);
            if ($lineEnd === false) return $length - $position + $metadata > self::CHUNK_METADATA_BYTES
                ? self::error(413) : $result;
            $metadata += $lineEnd - $position + 2;
            if ($metadata > self::CHUNK_METADATA_BYTES) return self::error(413);
            $line = substr($raw, $position, $lineEnd - $position);
            if (!preg_match('/\A([0-9a-fA-F]+)(?:[ \t]*;[^\x00-\x08\x0a-\x1f\x7f]*)?\z/', $line, $sizeMatch)) return self::error();
            $hex = ltrim(strtolower($sizeMatch[1]), '0');
            $ceiling = dechex($maxBody - $bodyBytes);
            if (strlen($hex) > strlen($ceiling)
                || (strlen($hex) === strlen($ceiling) && strcmp($hex, $ceiling) > 0)) return self::error(413);
            $size = $hex === '' ? 0 : (int)hexdec($hex);
            $position = $lineEnd + 2;
            if ($size === 0) {
                // Consume and validate the complete trailer section. Trailers
                // never become application headers or change routing/identity.
                while (true) {
                    $lineEnd = strpos($raw, "\r\n", $position);
                    if ($lineEnd === false) return $length - $position + $metadata > self::CHUNK_METADATA_BYTES
                        ? self::error(413) : $result;
                    $metadata += $lineEnd - $position + 2;
                    if ($metadata > self::CHUNK_METADATA_BYTES) return self::error(413);
                    $line = substr($raw, $position, $lineEnd - $position);
                    $position = $lineEnd + 2;
                    if ($line === '') {
                        $result['complete'] = true; $result['consumed'] = $position;
                        unset($result['headers']['transfer-encoding'], $result['headers']['trailer']);
                        $result['headers']['content-length'] = (string)$bodyBytes;
                        // getallheaders() must describe the same normalized body.
                        $result['rawHeaders'] = array_values(array_filter($rawHeaders, static function($line) {
                            return !preg_match('/\A(?:transfer-encoding|trailer):/i', $line);
                        }));
                        $result['rawHeaders'][] = 'Content-Length: ' . $bodyBytes;
                        if ($decode) $result['body'] = implode('', $parts);
                        return $result;
                    }
                    $field = self::field($line);
                    if ($field === null || in_array(strtolower($field[0]), array('host','content-length','transfer-encoding',
                        'content-type','content-encoding','authorization','proxy-authorization','cookie','connection',
                        'trailer','te','upgrade','origin','forwarded'), true)
                        || stripos($field[0], 'x-forwarded-') === 0) return self::error();
                }
            }
            if ($length - $position < $size + 2) return $result;
            if (substr($raw, $position + $size, 2) !== "\r\n") return self::error();
            $bodyBytes += $size; $metadata += 2;
            if ($metadata > self::CHUNK_METADATA_BYTES) return self::error(413);
            if ($decode) $parts[] = substr($raw, $position, $size);
            $position += $size + 2;
        }
    }
}
