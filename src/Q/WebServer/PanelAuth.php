<?php
require_once __DIR__.'/Proxy.php';
/** Private password/session state for the existing single-owner Qbix control panel. */
class Q_WebServer_PanelAuth
{
    const COOKIE = '__Host-Q_panel_session';
    const DEV_COOKIE = 'Q_panel_session_dev';

    static function digest($token) { return 'sha256:'.hash('sha256',$token); }

    private static function readJson($path)
    {
        $data=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Invalid panel state');
        return $data;
    }

    private static function write($path,$data)
    {
        $tmp=tempnam(dirname($path),'.panel-auth-');
        if (!$tmp) throw new RuntimeException('Cannot create panel state');
        try {
            chmod($tmp,0600);
            $json=json_encode($data,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
            if (file_put_contents($tmp,$json)!==strlen($json) || !rename($tmp,$path)) throw new RuntimeException('Cannot save panel state');
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }

    /** Keep credentials independent of the mutable app/domain configuration. */
    static function transaction($callback)
    {
        $legacy=Q_WebServer_Panel::panelConfigPath();
        $dir=dirname($legacy);
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Cannot create panel state directory');
        $path=$dir.'/panel-auth.json';
        $lock=fopen($path.'.lock','c+b');
        if (!$lock) throw new RuntimeException('Cannot lock panel state');
        @chmod($path.'.lock',0600);
        try {
            if (!flock($lock,LOCK_EX)) throw new RuntimeException('Cannot lock panel state');
            clearstatcache(true,$path);
            if (class_exists('Q_WebServer_CompatFileWrapper',false)) Q_WebServer_CompatFileWrapper::clearStatCache();
            if (is_file($path)) {
                $state=self::readJson($path);
                if (!array_key_exists('passwordHash',$state) || !isset($state['sessions']) || !is_array($state['sessions'])) throw new RuntimeException('Invalid authentication state');
            } else {
                $old=is_file($legacy)?self::readJson($legacy):array();
                $state=array('passwordHash'=>$old['passwordHash']??null,'sessions'=>array(),'salt'=>bin2hex(random_bytes(32)),'attempts'=>array());
                if (isset($old['sessions']) && is_array($old['sessions'])) foreach ($old['sessions'] as $key=>$expiry) {
                    if (is_string($key) && is_numeric($expiry) && $expiry>time()) $state['sessions'][strpos($key,'sha256:')===0?$key:self::digest($key)]=(int)$expiry;
                }
                self::write($path,$state);
                // The new file is authoritative before removing migrated secrets.
                if (array_key_exists('passwordHash',$old) || array_key_exists('sessions',$old)) {
                    unset($old['passwordHash'],$old['sessions'],$old['_loginAttempts'],$old['_rateSalt']);
                    self::write($legacy,$old);
                }
            }
            $before=$state;
            $result=$callback($state);
            if ($state!==$before) self::write($path,$state);
            return $result;
        } finally { flock($lock,LOCK_UN);fclose($lock); }
    }

    static function read() { return self::transaction(static fn(&$s)=>$s); }

    static function browser($parsed)
    {
        $h=$parsed['headers']??array();
        return isset($h['origin']) || isset($h['sec-fetch-site']) || !empty($parsed['cookies']);
    }

    static function loopback($parsed)
    {
        $host=parse_url(Q_WebServer_Proxy::requestOrigin($parsed)??'',PHP_URL_HOST);
        return in_array($host,array('localhost','127.0.0.1','[::1]'),true)
            && in_array($parsed['clientIp']??$parsed['_remoteAddr']??'',array('127.0.0.1','::1'),true);
    }

    static function transportAllowed($parsed)
    {
        return strpos(Q_WebServer_Proxy::requestOrigin($parsed)??'','https://')===0 || self::loopback($parsed);
    }

    static function sameOrigin($parsed)
    {
        $origin=$parsed['headers']['origin']??null;
        $expected=Q_WebServer_Proxy::requestOrigin($parsed);
        return $expected!==null && Q_WebServer_Proxy::canonicalOrigin($origin)===$expected;
    }

    static function token($parsed,$cookieOnly=false)
    {
        $h=$parsed['headers']??array();
        if (!$cookieOnly) {
            if (isset($h['authorization'])) return preg_match('/^Bearer ([^\s]+)$/iD',$h['authorization'],$m)?$m[1]:'';
            if (isset($h['x-panel-token'])) return is_string($h['x-panel-token'])?$h['x-panel-token']:'';
        }
        if (!self::transportAllowed($parsed)) return '';
        $name=strpos(Q_WebServer_Proxy::requestOrigin($parsed)??'','https://')===0?self::COOKIE:self::DEV_COOKIE;
        $token=$parsed['cookies'][$name]??'';
        return is_string($token)?$token:'';
    }

    static function valid($token)
    {
        if (!is_string($token) || $token==='') return false;
        try { $state=self::read(); return !empty($state['passwordHash']) && ($state['sessions'][self::digest($token)]??0)>time(); }
        catch (Throwable $e) { return false; }
    }

    static function cookie($parsed,$token,$maxAge=604800)
    {
        $secure=strpos(Q_WebServer_Proxy::requestOrigin($parsed)??'','https://')===0;
        return ($secure?self::COOKIE:self::DEV_COOKIE).'='.$token.'; Path=/; Max-Age='.$maxAge.'; HttpOnly; SameSite=Strict'.($secure?'; Secure':'');
    }

    static function issue(&$state,$parsed)
    {
        $now=time();
        $state['sessions']=array_filter($state['sessions'],static fn($exp)=>is_numeric($exp)&&$exp>$now);
        asort($state['sessions']);
        while(count($state['sessions'])>=256) array_shift($state['sessions']);
        $token=bin2hex(random_bytes(32));
        $state['sessions'][self::digest($token)]=$now+604800;
        if (self::browser($parsed)) return array('ok'=>true,'_cookie'=>self::cookie($parsed,$token));
        return array('ok'=>true,'token'=>$token);
    }

    static function login($route,$parsed)
    {
        $data=json_decode($parsed['body']??'',true);
        if (!is_array($data)) return array('status'=>400,'error'=>'Invalid JSON');
        return self::transaction(static function (&$s) use ($data,$route,$parsed) {
            $password=$data['password']??null;
            // Read-only legacy status probe does not consume the login budget.
            if ($route==='auth/login' && !array_key_exists('password',$data)) return array('needsSetup'=>empty($s['passwordHash']));
            if ($route==='auth/setup') {
                if (!empty($s['passwordHash'])) return array('status'=>409,'error'=>'Password already set. Use auth/login.','needsSetup'=>false);
                if (!is_string($password) || strlen($password)<6 || strlen($password)>72 || strpos($password,"\0")!==false) return array('status'=>400,'error'=>'Password must be 6–72 bytes');
                $s['passwordHash']=password_hash($password,PASSWORD_DEFAULT);
                return self::issue($s,$parsed);
            }
            if (empty($s['passwordHash'])) return array('needsSetup'=>true);
            $now=time();
            if (empty($s['salt'])) $s['salt']=bin2hex(random_bytes(32));
            $ip=$parsed['clientIp']??$parsed['_remoteAddr']??'';
            $packed=is_string($ip)?@inet_pton($ip):false;
            $key=hash_hmac('sha256',$packed===false?'unknown':$packed,$s['salt']);
            $fresh=array();
            foreach ($s['attempts']??array() as $id=>$times) {
                if (!is_array($times)) continue;
                $times=array_values(array_filter($times,static fn($t)=>is_int($t)&&$t>$now-300&&$t<=$now));
                if ($times) $fresh[$id]=array_slice($times,-5);
            }
            $s['attempts']=$fresh;
            if (count($fresh[$key]??array())>=5 || (!isset($fresh[$key]) && count($fresh)>=4096)) return array('status'=>429,'error'=>'Too many attempts, try again later');
            if (!is_string($password) || strlen($password)>72 || strpos($password,"\0")!==false || !password_verify($password,$s['passwordHash'])) {
                $s['attempts'][$key][]=$now;
                return array('status'=>401,'error'=>'Wrong password');
            }
            unset($s['attempts'][$key]);
            return self::issue($s,$parsed);
        });
    }

    static function passwordOrLogout($parsed,$logout)
    {
        return self::transaction(static function(&$s) use ($parsed,$logout) {
            $token=self::token($parsed);
            $key=self::digest($token);
            if (!$token || ($s['sessions'][$key]??0)<=time()) return array('status'=>401,'error'=>'Not authenticated');
            if ($logout) { unset($s['sessions'][$key]); return array('ok'=>true,'_cookie'=>self::cookie($parsed,'',0)); }
            $body=json_decode($parsed['body']??'',true);
            $old=$body['oldPassword']??null;$new=$body['newPassword']??null;
            if (!is_string($old)||!password_verify($old,$s['passwordHash'])) return array('status'=>403,'error'=>'Current password is wrong');
            if (!is_string($new)||strlen($new)<6||strlen($new)>72||strpos($new,"\0")!==false) return array('status'=>400,'error'=>'Password must be 6–72 bytes');
            $s['passwordHash']=password_hash($new,PASSWORD_DEFAULT);
            $s['sessions']=array($key=>time()+604800);
            return array('ok'=>true);
        });
    }
}
