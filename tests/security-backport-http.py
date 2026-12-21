#!/usr/bin/env python3
"""Run Qbix 2.6 security regressions against disposable real listeners."""
import argparse,base64,http.client,json,os,pathlib,socket,signal,subprocess,tempfile,time,shutil
p=argparse.ArgumentParser();p.add_argument('--server',default=str(pathlib.Path(__file__).resolve().parents[1]/'qbixserver.php'));p.add_argument('--browser',action='store_true');args=p.parse_args()
checks=0
def check(ok,label):
 global checks
 assert ok,label
 checks+=1;print('PASS '+label,flush=True)
def port():
 with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]
with tempfile.TemporaryDirectory(prefix='qbix-backport-') as tmp:
 base=pathlib.Path(tmp);web=base/'web';web.mkdir();(base/'local').mkdir()
 (web/'index.html').write_text('<p>Fixture</p>');(web/'index.php').write_text('<?php echo "native-fixture";')
 (web/'request-meta.php').write_text('''<?php header('Content-Type: application/json');echo json_encode(array('port'=>$_SERVER['SERVER_PORT'],'scheme'=>$_SERVER['REQUEST_SCHEME'],'ip'=>$_SERVER['REMOTE_ADDR']));''')
 app=base/'apps/demo';app.mkdir(parents=True);(app/'page.html').write_text('inside')
 other=base/'apps/demo-other';other.mkdir();(other/'outside.txt').write_text('outside')
 (app/'escape').symlink_to(other,target_is_directory=True)
 hp=port();host='127.0.0.1:'+str(hp);origin='http://'+host
 config={'Q':{'panel':{'remote':True},'dashboard':{'token':'fixture-monitor-token'},'webserver':{'panel':{'appsDir':str(base/'apps'),'fileBrowser':{'demo':True}},'autohost':{'enabled':False},'metrics':{'enabled':False},'proxy':{'trusted':['127.0.0.1']},'sockets':{'maxConnectionsPerIp':2,'maxMessagesPerSecond':3,'allowedOrigins':['https://extra.test:444']}}}}
 (base/'config.json').write_text(json.dumps(config))
 server=str(pathlib.Path(args.server).resolve());php=os.environ.get('PHP','php')
 def launch():
  log=(base/'listener.log').open('a');proc=subprocess.Popen([php,server,'--root='+str(web),'--config='+str(base/'config.json'),'--host=127.0.0.1','--port='+str(hp),'--https-port=0','--workers=2'],cwd=base,stdout=log,stderr=log,start_new_session=True);log.close()
  for _ in range(160):
   if proc.poll() is not None:raise RuntimeError('listener exited')
   try:
    if req('/Q/health')[0]==200:return proc
   except OSError:pass
   time.sleep(.05)
  proc.terminate();raise RuntimeError('listener startup timed out')
 def req(path,method='GET',body=None,headers=None):
  h={'Host':host,'Connection':'close'}
  if body is not None:h['Content-Type']='application/json';body=json.dumps(body)
  h.update(headers or {})
  c=http.client.HTTPConnection('127.0.0.1',hp,timeout=8)
  try:
   c.request(method,path,body,h);r=c.getresponse();return r.status,dict(r.getheaders()),r.read()
  finally:c.close()
 def stop(proc):
  try:os.killpg(proc.pid,signal.SIGTERM)
  except ProcessLookupError:pass
  try:proc.wait(8)
  except subprocess.TimeoutExpired:pass
  try:os.killpg(proc.pid,signal.SIGKILL)
  except ProcessLookupError:pass
  proc.wait()
 def upgrade(path,origin_header=None,ip='192.0.2.10',extra=None):
  s=socket.create_connection(('127.0.0.1',hp),timeout=3);live.append(s)
  h={'Host':host,'Upgrade':'websocket','Connection':'Upgrade','Sec-WebSocket-Version':'13','Sec-WebSocket-Key':base64.b64encode(os.urandom(16)).decode(),'X-Forwarded-For':ip}
  if origin_header is not None:h['Origin']=origin_header
  h.update(extra or {})
  s.sendall(('GET '+path+' HTTP/1.1\r\n'+'\r\n'.join(k+': '+v for k,v in h.items())+'\r\n\r\n').encode())
  r=b''
  while b'\r\n\r\n' not in r:
   b=s.recv(4096)
   if not b:raise AssertionError('Incomplete upgrade reply')
   r+=b
  code=int(r.split()[1])
  if code!=101:s.close()
  return code,s
 def frame(masked=True):
  return b'\x89\x81abcd'+bytes([ord('x')^ord('a')]) if masked else b'\x89\x01x'
 def closed(s):
  try:
   while s.recv(4096):pass
   return True
  except (ConnectionResetError,BrokenPipeError):return True
  except TimeoutError:return False
 live=[];proc=launch()
 try:
  check(json.loads(req('/Q/health')[2])=={'status':'ok'},'public health limited to liveness')
  for route in ('stats','metrics','phpinfo','cluster/status'):check(req('/Q/'+route)[0]==401,'anonymous '+route+' denied')
  check(req('/Q/dashboard')[0]==302,'dashboard requires authentication')
  check(b'Set Panel Password' in req('/Q/panel')[2] and b'initPanel' not in req('/Q/panel')[2],'first run shows setup only')
  r=req('/Q/api/auth/setup','POST',{'password':'fixture-password'},{'Origin':origin})
  check(r[0]==200 and json.loads(r[2])=={'ok':True} and 'HttpOnly' in r[1].get('Set-Cookie','') and 'SameSite=Strict' in r[1].get('Set-Cookie',''),'loopback browser receives only HttpOnly cookie')
  cookie=r[1]['Set-Cookie'].split(';')[0];session={'Cookie':cookie,'Origin':origin}
  check(b'initPanel' in req('/Q/panel',headers=session)[2],'signed-in panel served')
  check(b'initPanel' not in req('/Q/panel')[2],'signed-out panel source withheld')
  check(req('/Q/api/system',headers=session)[0]==200,'authenticated panel API works')
  check(req('/Q/api/cache/clear',headers=session)[0]==405,'GET mutation denied')
  check(req('/Q/api/cache/clear','POST',{},dict(session,Origin='http://evil.test'))[0]==403,'cross-origin mutation denied')
  check(req('/Q/api/cache/clear','POST',{},session)[0]==200,'same-origin mutation accepted')
  check(req('/Q/api/apps/files?app=demo',headers=session)[0]==200 and b'escape' not in req('/Q/api/apps/files?app=demo',headers=session)[2],'file list excludes outside symlink')
  check(req('/Q/api/apps/files?app=demo&path=escape/outside.txt',headers=session)[0]==400,'sibling prefix file traversal denied')
  check(req('/Q/api/apps/files?app=demo&path=page.html',headers=session)[0]==200,'authorized in-app file read works')
  check(req('/Q/dashboard',headers=session)[0]==200 and cookie.split('=',1)[1].encode() not in req('/Q/dashboard',headers=session)[2],'dashboard works without embedding session secret')
  check(req('/Q/stats',headers={'Authorization':'Bearer fixture-monitor-token'})[0]==200,'configured monitoring bearer works')
  check(req('/Q/stats?token=fixture-monitor-token')[0]==401,'URL credential rejected')
  proxy={'Origin':'https://public.test','X-Forwarded-Proto':'https','X-Forwarded-Host':'public.test','X-Forwarded-For':'192.0.2.20'}
  r=req('/Q/api/auth/login','POST',{'password':'fixture-password'},proxy)
  check(r[0]==200 and '__Host-Q_panel_session=' in r[1].get('Set-Cookie','') and 'Secure' in r[1]['Set-Cookie'],'trusted HTTPS proxy receives Secure host cookie')
  check(req('/Q/api/system',headers=dict(proxy,Cookie=r[1]['Set-Cookie'].split(';')[0]))[0]==200,'HTTPS proxy cookie authenticates')
  check(req('/Q/api/auth/login','POST',{'password':'fixture-password'},{'Origin':origin,'X-Forwarded-For':'192.0.2.21'})[0]==403,'remote HTTP browser login refused')
  check(json.loads(req('/request-meta.php',headers={'Host':'fixture.test:8092'})[2])=={'port':'8092','scheme':'http','ip':'127.0.0.1'},'worker receives actual request port and scheme')
  check(json.loads(req('/request-meta.php',headers=proxy)[2])=={'port':'443','scheme':'https','ip':'192.0.2.20'},'worker receives trusted proxy metadata')
  for _ in range(5):check(req('/Q/api/auth/login','POST',{'password':'wrong'},{'X-Forwarded-For':'192.0.2.10'})[0]==401,'failed attempt counted')
  check(req('/Q/api/auth/login','POST',{'password':'fixture-password'},{'X-Forwarded-For':'192.0.2.10'})[0]==429,'sixth login blocked')
  stop(proc);proc=launch()
  check(req('/Q/api/auth/login','POST',{'password':'fixture-password'},{'X-Forwarded-For':'192.0.2.10'})[0]==429,'rate limit survives restart')
  r=req('/Q/api/auth/login','POST',{'password':'fixture-password'},{'X-Forwarded-For':'192.0.2.11'})
  check(r[0]==200 and 'token' in json.loads(r[2]) and 'Set-Cookie' not in r[1],'native bearer login on independent IP')
  bearer=json.loads(r[2])['token']
  check(req('/Q/api/system',headers={'Authorization':'Bearer '+bearer})[0]==200,'native bearer authenticates')
  check(req('/Q/api/system',headers={'Cookie':'Q_panel_token='+bearer})[0]==401,'legacy cookie rejected')
  state=json.loads((base/'local/panel-auth.json').read_text())
  check(all(k.startswith('sha256:') for k in state['sessions']) and bearer not in json.dumps(state),'sessions stored as digests')
  for o in ('https://'+host,'http://127.0.0.1:1','http://evil.test','null'):
   check(upgrade('/app',o)[0]==403,'WebSocket denies '+o)
  code,a=upgrade('/app',origin);check(code==101,'exact same-origin WebSocket upgrade')
  code,b=upgrade('/app','https://extra.test:444');check(code==101,'explicit allowed origin upgrade')
  check(upgrade('/app',origin)[0]==429,'per-IP connection cap')
  code,c=upgrade('/app',None,'192.0.2.12');check(code==101,'another IP native WebSocket upgrade')
  a.sendall(frame());check(a.recv(3)==b'\x8a\x01x','valid masked ping receives pong')
  a.sendall(frame()*4);check(closed(a),'frame flood disconnects')
  c.sendall(frame(False));check(closed(c),'unmasked frame rejected')
  b.close();time.sleep(.1)
  check(upgrade('/Q/ws',origin,ip='127.0.0.1',extra={'Cookie':cookie})[0]==101,'authenticated dashboard socket upgrades')
  check(upgrade('/Q/ws',origin,ip='192.0.2.13')[0]==403,'anonymous dashboard socket rejected')
  check(req('/Q/api/auth/logout','POST',{},session)[0]==200,'logout revokes prior session')
  check(req('/Q/api/system',headers=session)[0]==401,'revoked browser cookie cannot authenticate')
  if args.browser:
   env=os.environ.copy();env['TEST_ORIGIN']=origin;subprocess.run(['node',str(pathlib.Path(__file__).with_name('security-backport-browser.cjs'))],env=env,check=True)
 except Exception:
  print((base/'listener.log').read_text(errors='replace'));raise
 finally:
  for s in live:s.close()
  stop(proc)
print(f'Qbix security HTTP checks: {checks} passed')
