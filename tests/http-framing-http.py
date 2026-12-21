#!/usr/bin/env python3
"""Ordinary HTTP body/fragmentation/pipeline checks on a disposable local server."""
import argparse
import hashlib
import http.client
import json
import os
import pathlib
import socket
import signal
import subprocess
import tempfile
import time

parser = argparse.ArgumentParser()
parser.add_argument('--server', default=str(pathlib.Path(__file__).resolve().parents[1] / 'qbixserver.php'))
parser.add_argument('--mode', choices=['persistent', 'fork', 'no-pool'], default='persistent')
args = parser.parse_args()
checks = 0


def check(ok, name):
    global checks
    if not ok:
        raise AssertionError(name)
    checks += 1
    print('PASS HTTP framing ' + name, flush=True)


with tempfile.TemporaryDirectory(prefix='qbix-framing-') as temporary:
    base = pathlib.Path(temporary)
    web = base / 'web'
    web.mkdir()
    (web / 'health.txt').write_text('fixture-ready')
    (web / 'body.php').write_text('''<?php
header('Content-Type: application/json');
$data=file_get_contents('php://input');
echo json_encode(array('method'=>$_SERVER['REQUEST_METHOD'],'bytes'=>strlen($data),
    'hash'=>hash('sha256',$data),'length'=>$_SERVER['CONTENT_LENGTH']??null));
''')
    with socket.socket() as chosen:
        chosen.bind(('127.0.0.1', 0))
        port = chosen.getsockname()[1]
    config = {'Q': {'webserver': {
        'autohost': {'enabled': False}, 'metrics': {'enabled': False},
        'clientMetrics': {'enabled': False}, 'branches': {'enabled': False},
        'forkPerRequest': args.mode == 'fork', 'postMaxSize': '128K',
        'rateLimit': {'enabled': False}, 'quiet': True,
    }}}
    (base / 'config.json').write_text(json.dumps(config))
    command = [os.environ.get('PHP', 'php'), str(pathlib.Path(args.server).resolve()),
               '--root=' + str(web), '--config=' + str(base / 'config.json'),
               '--host=127.0.0.1', '--port=' + str(port), '--https-port=0',
               '--workers=' + ('-1' if args.mode == 'no-pool' else '2')]
    with (base / 'server.log').open('w') as log:
        server = subprocess.Popen(command, cwd=base, stdout=log, stderr=log,start_new_session=True)

        def request(method, body, chunked=False):
            connection = http.client.HTTPConnection('127.0.0.1', port, timeout=8)
            try:
                headers = {'Connection': 'close', 'Content-Type': 'application/octet-stream'}
                if chunked:
                    headers['Transfer-Encoding'] = 'chunked'
                connection.request(method, '/body.php', body, headers, encode_chunked=chunked)
                response = connection.getresponse()
                return response.status, response.read()
            finally:
                connection.close()

        def refused_size(method, chunked):
            # Require rejection at the declared size, before uploading bytes.
            # Sending the rest of an already-refused upload races TCP close.
            connection = http.client.HTTPConnection('127.0.0.1', port, timeout=8)
            try:
                connection.putrequest(method, '/body.php')
                connection.putheader('Connection', 'close')
                connection.putheader('Transfer-Encoding' if chunked else 'Content-Length',
                                     'chunked' if chunked else str(128 * 1024 + 1))
                connection.endheaders()
                if chunked:
                    connection.send(format(128 * 1024 + 1, 'x').encode() + b'\r\n')
                response = connection.getresponse()
                response.read()
                return response.status
            finally:
                connection.close()

        try:
            deadline = time.monotonic() + 15
            while time.monotonic() < deadline:
                if server.poll() is not None:
                    raise RuntimeError('fixture server exited')
                try:
                    connection = http.client.HTTPConnection('127.0.0.1', port, timeout=1)
                    connection.request('GET', '/health.txt', headers={'Connection': 'close'})
                    response = connection.getresponse()
                    ready = response.status == 200 and response.read() == b'fixture-ready'
                    connection.close()
                    if ready:
                        break
                except OSError:
                    pass
                time.sleep(.05)
            else:
                raise RuntimeError('fixture readiness deadline')
            # More than a socket read, with ordinary header-like text inside data.
            body = (b'fixture data\r\ncontent-length: ordinary text\r\n' * 1600)
            for method in ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS']:
                status, raw = request(method, body)
                check(status == 200 and raw.lstrip().startswith(b'{'), method + ' fixture JSON response: ' + repr(raw[:500]))
                result = json.loads(raw)
                check(status == 200 and result['bytes'] == len(body)
                      and result['hash'] == hashlib.sha256(body).hexdigest()
                      and result['length'] == str(len(body)), method + ' complete fixed body in ' + args.mode)
            for method in ['POST', 'DELETE']:
                status, raw = request(method, iter([body[:50000], body[50000:]]), chunked=True)
                result = json.loads(raw)
                check(status == 200 and result['bytes'] == len(body)
                      and result['hash'] == hashlib.sha256(body).hexdigest()
                      and result['length'] == str(len(body)), method + ' decoded chunked body in ' + args.mode)
            status, raw = request('POST', iter([]), chunked=True)
            check(status == 200 and json.loads(raw)['bytes'] == 0, 'empty chunked request completes')
            # Several normal static requests on one connection exercise the actual
            # keep-alive byte consumption, independent of native worker close rules.
            first = b'GET /health.txt HTTP/1.1\r\nHost: localhost\r\nContent-Length: 5\r\n\r\nhello'
            middle = b'GET /health.txt HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n0\r\n\r\n'
            last = b'GET /health.txt HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n'
            with socket.create_connection(('127.0.0.1', port), timeout=5) as peer:
                peer.sendall(first + middle + last)
                data = bytearray()
                while True:
                    part = peer.recv(65536)
                    if not part:
                        break
                    data.extend(part)
            check(data.count(b'HTTP/1.1 200') == 3 and data.count(b'fixture-ready') == 3,
                  'three ordinary requests retain their distinct boundaries')
            with socket.create_connection(('127.0.0.1', port), timeout=5) as peer:
                peer.sendall(b'GET /health.txt HTTP/1.1\r\nHost: localhost\r\nConnection: keep-alive, close\r\n\r\n')
                response = http.client.HTTPResponse(peer)
                response.begin()
                check(response.status == 200 and response.read() == b'fixture-ready'
                      and response.getheader('Connection') == 'close' and peer.recv(1) == b'',
                      'a close token in a connection list closes the socket')
            for method in ['POST', 'DELETE']:
                check(refused_size(method, False) == 413, method + ' declared fixed upload exceeds the configured budget')
                check(refused_size(method, True) == 413, method + ' declared chunked upload has the same decoded budget')
            check(server.poll() is None, 'server remains available after refused uploads')
            print('HTTP framing wire checks: ' + str(checks) + ' passed (' + args.mode + ')', flush=True)
        except BaseException:
            print((base / 'server.log').read_text()[-8000:], flush=True)
            raise
        finally:
            try: os.killpg(server.pid,signal.SIGTERM)
            except ProcessLookupError: pass
            try: server.wait(timeout=5)
            except subprocess.TimeoutExpired: pass
            try: os.killpg(server.pid,signal.SIGKILL)
            except ProcessLookupError: pass
            server.wait()
