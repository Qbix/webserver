<?php
// Unit-level compatibility and authentication persistence checks.
$base=sys_get_temp_dir().'/qbix-auth-test-'.bin2hex(random_bytes(6));
mkdir($base.'/local',0700,true);
function qbix_data_path($p) {global $base;return $base.'/'.$p;}
require_once dirname(__DIR__).'/src/Q.php';
Q::init(dirname(__DIR__));
$n=0;
function check($ok,$name) {global $n;if (!$ok) throw new RuntimeException($name); ++$n;echo "PASS $name\n";}
try {
    $legacy=$base.'/local/panel.json';
    $token=str_repeat('a',64);
    $hash=password_hash('fixture-password',PASSWORD_DEFAULT);
    file_put_contents($legacy,json_encode(array('passwordHash'=>$hash,'sessions'=>array($token=>time()+60,'expired'=>time()-100),'appsDir'=>'fixture')));
    check(Q_WebServer_Panel::validateToken($token),'unexpired legacy bearer migrates');
    $state=Q_WebServer_PanelAuth::read();
    check($state['passwordHash']===$hash&&array_keys($state['sessions'])===array(Q_WebServer_PanelAuth::digest($token)),'password retained, active token digested, expired token removed');
    $config=json_decode(file_get_contents($legacy),true);
    check($config===array('appsDir'=>'fixture'),'legacy settings retained, old secrets removed');
    check((fileperms($base.'/local/panel-auth.json')&0777)===0600,'auth state has private permissions');
    file_put_contents($legacy,json_encode(array('appsDir'=>'new-fixture')));
    check(Q_WebServer_Panel::validateToken($token),'app settings write cannot invalidate session');
    check(Q_WebServer_PanelAuth::passwordOrLogout(array('headers'=>array('authorization'=>'Bearer '.$token),'body'=>json_encode(array('oldPassword'=>'fixture-password','newPassword'=>'new-password'))),false)['ok'],'password change works');
    check(password_verify('new-password',Q_WebServer_PanelAuth::read()['passwordHash']),'new password saved');
    check(Q_WebServer_PanelAuth::passwordOrLogout(array('headers'=>array('authorization'=>'Bearer '.$token)),true)['ok']&&!Q_WebServer_Panel::validateToken($token),'logout revokes bearer');
    check(Q_WebServer_Headers::headerLines("X-Fixture\r\nOther",'value')==='','invalid response header name excluded');
    check(Q_WebServer_Headers::headerLines('Set-Cookie',array('one=1','two=2'))==="Set-Cookie: one=1\r\nSet-Cookie: two=2\r\n",'repeated response cookies preserved');
    check(Q_WebServer_Headers::headerLines('X-Fixture',"one\r\nother\0")==="X-Fixture: oneother\r\n",'response header controls removed');
    Q_WebServer_Proxy::$trusted=array('127.0.0.1','2001:db8::/32');
    check(Q_WebServer_Proxy::isTrusted('2001:db8::1234')&&!Q_WebServer_Proxy::isTrusted('2001:db9::1'),'IPv6 CIDR boundary');
    check(Q_WebServer_Proxy::clientIp('192.0.2.1',array('x-forwarded-for'=>'127.0.0.1'))==='192.0.2.1','untrusted proxy metadata ignored');
    check(Q_WebServer_Proxy::clientIp('127.0.0.1',array('x-forwarded-for'=>'invalid'))==='127.0.0.1','malformed proxy chain rejected');
    Q_Config::set('Q','web','cache',array('enabled'=>true,'defaultTtl'=>60));
    Q_WebServer_Cache::init();
    $request=array('method'=>'GET','path'=>'/Q/stats','uri'=>'/Q/stats','headers'=>array('host'=>'fixture.test'));
    Q_WebServer_Cache::put($request,array('status'=>200,'body'=>'private fixture','headers'=>array('Cache-Control'=>'max-age=60')));
    check(Q_WebServer_Cache::get($request)===null,'diagnostics bypass response cache even with public TTL');
    echo "Security unit checks: $n passed\n";
} finally {foreach(glob($base.'/local/*') as $f) unlink($f);rmdir($base.'/local');rmdir($base);}
