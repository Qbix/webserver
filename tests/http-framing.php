<?php
// Parser contracts with inert fixture data; no external host or application.
$root = getenv('QBIXSERVER_TEST_ROOT') ?: dirname(__DIR__);
require_once $root . '/src/Q.php';
require_once $root . '/src/Q/WebServer.php';
$checks = 0;
function framingCheck($ok, $name) {
    global $checks;
    if (!$ok) throw new RuntimeException($name);
    ++$checks; echo "PASS HTTP framing $name\n";
}
function requestFixture($method, $headers = '', $body = '') {
    return "$method /fixture?key=value HTTP/1.1\r\nHost: fixture.test\r\n" . $headers . "\r\n" . $body;
}
foreach (array('GET','HEAD','POST','PUT','PATCH','DELETE','OPTIONS','PROPFIND') as $method) {
    $body = "fixture-data\r\ncontent-length: ordinary text\r\n";
    $head = requestFixture($method, 'Content-Length: '.strlen($body)."\r\n");
    framingCheck(!Q_WebServer::requestComplete($head.substr($body,0,5)), "$method waits for its whole body");
    $parsed = Q_WebServer::parseRequest($head.$body);
    framingCheck($parsed['body'] === $body && $parsed['method'] === $method
        && $parsed['_consumed'] === strlen($head.$body), "$method reader and parser agree");
}
$one = requestFixture('POST', "Content-Length: 5\r\n", 'hello');
$two = requestFixture('GET');
$parsed = Q_WebServer::parseRequest($one.$two);
framingCheck($parsed['body'] === 'hello' && $parsed['_consumed'] === strlen($one), 'fixed body leaves the next ordinary request intact');
framingCheck(Q_WebServer::parseRequest(substr($one.$two,$parsed['_consumed']))['method'] === 'GET', 'next ordinary request parses independently');
framingCheck(Q_WebServer::parseRequest($two.'unused')['body'] === '', 'absent framing means an empty body');
$data = "A\r\n0\r\nB";
$chunkHead = requestFixture('DELETE', "Transfer-Encoding: chunked\r\nTrailer: X-Fixture\r\n");
$chunkBody = dechex(strlen($data)).";fixture=yes\r\n".$data."\r\n0\r\nX-Fixture: observed\r\n\r\n";
$chunk = $chunkHead.$chunkBody;
framingCheck(!Q_WebServer::requestComplete(substr($chunk,0,-1)), 'chunked readiness waits through the final trailer terminator');
framingCheck(!Q_WebServer::requestComplete($chunkHead.dechex(strlen($data))."\r\n".$data), 'ordinary body bytes do not terminate a chunk');
$parsed = Q_WebServer::parseRequest($chunk.$two);
framingCheck($parsed['body'] === $data && $parsed['_consumed'] === strlen($chunk), 'chunk extensions and trailers preserve the exact wire boundary');
framingCheck($parsed['headers']['content-length'] === (string)strlen($data)
    && !isset($parsed['headers']['transfer-encoding'], $parsed['headers']['x-fixture']), 'decoded headers match the application body and exclude trailers');
framingCheck(!preg_grep('/^(Transfer-Encoding|Trailer):/i',$parsed['rawHeaders'])
    && in_array('Content-Length: '.strlen($data),$parsed['rawHeaders'],true), 'raw application headers match normalized framing');
framingCheck(Q_WebServer::parseRequest(requestFixture('POST', "Transfer-Encoding: chunked\r\n", "0\r\n\r\n"))['body'] === '', 'empty chunked body completes');
foreach (array(
    "Content-Length: 1\r\nContent-Length: 1\r\n",
    "Content-Length: 1, 1\r\n", "Content-Length: -1\r\n", "Content-Length: +1\r\n",
    "Content-Length: 1x\r\n", "Content-Length: \r\n", "Content-Length: 1\r\nTransfer-Encoding: chunked\r\n",
    "Transfer-Encoding: gzip\r\n", "Transfer-Encoding: chunked\r\nTransfer-Encoding: chunked\r\n",
    "Content-Length: 1\r\n continuation\r\n", "Host: second.test\r\n",
    "Bad Header: value\r\n", "Missing-Colon\r\n", "X-Fixture: value\0\r\n"
) as $i => $headers) {
    $raw = requestFixture('POST',$headers);
    $frame = Q_WebServer_HttpFraming::inspect($raw);
    framingCheck($frame['error'] === 400 && Q_WebServer::requestComplete($raw), "invalid header metadata $i is immediately refused");
    framingCheck(!empty(Q_WebServer::parseRequest($raw)['_framingStatus']), "invalid metadata $i cannot produce an application request");
}
framingCheck(Q_WebServer::parseRequest(requestFixture('get'))['_framingStatus'] === 501, 'wrong-case known methods retain 501');
framingCheck(Q_WebServer::parseRequest(str_replace('HTTP/1.1', 'HTTP/1.1 extra', $two))['_framingStatus'] === 400, 'request line has an exact ending');
framingCheck(Q_WebServer::parseRequest(requestFixture('GET', "X-Fixture: first\r\n\tsecond\r\n"))['headers']['x-fixture'] === 'first second', 'ordinary legacy header continuation remains supported');
framingCheck(Q_WebServer_HttpFraming::inspect(requestFixture('POST', "Content-Length: 65\r\n"),64)['error'] === 413, 'declared body budget is checked before buffering');
framingCheck(Q_WebServer_HttpFraming::inspect(requestFixture('POST', "Content-Length: ".str_repeat('9',40)."\r\n"),64)['error'] === 413, 'large decimal lengths cannot overflow');
framingCheck(Q_WebServer_HttpFraming::inspect(requestFixture('POST', "Transfer-Encoding: chunked\r\n", "41\r\n"),64)['error'] === 413, 'decoded chunk budget is checked before buffering');
framingCheck(Q_WebServer_HttpFraming::inspect(requestFixture('POST', "Transfer-Encoding: chunked\r\n", str_repeat('f',40)."\r\n"),64)['error'] === 413, 'large hexadecimal lengths cannot overflow');
framingCheck(Q_WebServer_HttpFraming::inspect(requestFixture('GET', 'X-Fixture: '.str_repeat('x',65536)."\r\n"))['error'] === 431, 'complete headers have a byte ceiling');
framingCheck(Q_WebServer_HttpFraming::inspect(str_repeat('x',65537))['error'] === 431, 'incomplete headers have the same byte ceiling');
framingCheck(Q_WebServer_HttpFraming::inspect(requestFixture('POST', "Transfer-Encoding: chunked\r\n", '1;'.str_repeat('x',65536)))['error'] === 413, 'incomplete chunk metadata has a byte ceiling');
foreach (array("1\r\naXX", "z\r\n", "0\r\nContent-Length: 0\r\n\r\n", "0\r\nX-Fixture: bad\0\r\n\r\n") as $i => $body) {
    framingCheck(Q_WebServer_HttpFraming::inspect(requestFixture('POST', "Transfer-Encoding: chunked\r\n",$body))['error'] === 400, "invalid chunk metadata $i is refused");
}
framingCheck(Q_WebServer_HttpFraming::bufferLimit(64) === 64+131072, 'pending input has an explicit bounded allowance');
require_once $root.'/src/Q/WebServer/Mesh.php';
framingCheck(strpos(Q_WebServer_Mesh::dispatchLocal(requestFixture('POST',"Content-Length: invalid\r\n"),'fixture'),'HTTP/1.1 400') === 0, 'mesh refuses invalid framing before routing');
framingCheck(strpos(Q_WebServer_Mesh::dispatchLocal($two.$two,'fixture'),'HTTP/1.1 400') === 0, 'one mesh message cannot contain multiple requests');
echo "HTTP framing checks: $checks passed\n";
