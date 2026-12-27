<?php
// Synthetic V10 collaborators. Even one transport attempt on a rejected URL fails the test.
namespace server\kanglehost\lib {
    function curl_init($url) { throw new \RuntimeException('Unexpected request'); }
}
namespace think\facade {
    class Cache {
        public static $value, $mode = 'ok';
        public static function set($key,$value,$ttl) {
            if (self::$mode === 'throw') throw new \RuntimeException('storage unavailable');
            if (self::$mode === 'fail') return false;
            self::$value = $value;
            return true;
        }
        public static function get($key) { return self::$value; }
    }
}
namespace app\common\model {
    class HostModel extends \ArrayObject {
        public static $server;
        public static function find($id) { return new self(['client_id'=>2,'status'=>'Active','is_delete'=>0]); }
        public function getModule() { return 'kanglehost'; }
        public function getModuleParams() { return ['server'=>self::$server]; }
    }
}
namespace {
    use app\common\model\HostModel;
    use server\kanglehost\lib\KanglehostApi;
    use think\facade\Cache;
    require __DIR__.'/../kanglehost/lib/KanglehostApi.php';
    require __DIR__.'/../kanglehost/Kanglehost.php';
    function get_client_id($flag) { return 2; }
    function check($ok,$case) { if (!$ok) throw new RuntimeException($case); }
    class ModuleTest extends \server\kanglehost\Kanglehost {
        public $link;
        protected function hostLink($id,$server=[],$withPassword=true) { return $this->link; }
        protected function areaVars($params,$isAdmin) {
            return ['link'=>$this->link,'info'=>[],'has_realtime_info'=>false];
        }
        public function issue($server) {
            return $this->issuePanelLoginToken(['host'=>['id'=>7,'client_id'=>2],'server'=>$server],$this->link);
        }
    }
    $m=new ModuleTest();
    $m->link=['password'=>'fixture','raw_response'=>'fixture','username'=>'demo'];
    check(strpos(json_encode($m->adminArea([])), 'fixture')===false, 'admin template has no credentials');
    $good=['url'=>'https://panel.example.test:8443/api/index.php'];
    $login='https://panel.example.test:8443/vhost/index.php?c=session&a=login';
    $link=['panel_url'=>$login,'remote_name'=>'demo','password'=>'fixture'];
    foreach (['http://panel.example.test','HtTp://panel.example.test','ftp://panel.example.test',
              'https://user@localhost','https://panel.example.test?q=1','https://panel.example.test#x',
              'https://panel.example.test\path','//panel.example.test'] as $url) {
        foreach (['url','hostname','ip_address'] as $field) {
            $server=[$field=>$url,'hash'=>'fixture'];
            $api=new KanglehostApi($server);
            check($api->provisioningEndpointId()==='' && $api->panelBaseUrl()==='', 'invalid endpoint');
            check($m->testConnect(['server'=>$server])['status']===400,'ping');
            check($api->create(['passwd'=>'fixture'])['status']===400,'provisioning');
            check($api->resetPassword(['passwd'=>'fixture'])['status']===400,'password reset');
            $m->link=$link;
            check($m->issue($server)==='' && $m->adminArea(['server'=>$server])['vars']['link']['panel_url']==='', 'login disabled');
        }
    }
    echo "PASS HTTP and malformed addresses rejected before transport or login\n";
    foreach ([$good,['url'=>'panel.example.test:8443'],['hostname'=>'panel.example.test','port'=>8443]] as $server) {
        $api=new KanglehostApi($server);
        check($api->panelBaseUrl()==='https://panel.example.test:8443','HTTPS default and port');
        $m->link=$link;
        HostModel::$server=$server;
        $token=$m->issue($server);
        check(strlen($token)===64 && $m->resolvePanelLoginToken(7,2,$token)['data']['url']===$login,'HTTPS login');
        check($m->adminArea(['server'=>$server])['vars']['link']['panel_url']===$login,'HTTPS admin');
        check($m->resolvePanelLoginToken(7,2,$token,3)['status']===400,'different actor');
        HostModel::$server=['url'=>'http://panel.example.test:8443'];
        check(!isset($m->resolvePanelLoginToken(7,2,$token)['data']),'protocol change');
        HostModel::$server=$server;
        foreach (['http://panel.example.test:8443','https://panel.example.test:9443','https://other.example.test'] as $base) {
            Cache::$value['panel_url']=$m->link['panel_url']=$base.'/vhost/index.php?c=session&a=login';
            $result=$m->resolvePanelLoginToken(7,2,$token);
            check($result['status']===400 && !isset($result['data']),'stale token');
            check($m->issue($server)==='' && $m->adminArea(['server'=>$server])['vars']['link']['panel_url']==='', 'stale link');
        }
    }
    $m->link = $link;
    foreach (['fail', 'throw'] as $mode) {
        Cache::$mode = $mode;
        check($m->issue($good) === '', 'no login token when cache cannot write');
    }
    Cache::$mode = 'ok';
    check(strlen($m->issue($good)) === 64, 'login recovers after cache is available');
    echo "PASS cache failure and recovery\n";
    echo "PASS HTTPS API, user and admin login, old links and tokens denied\n";
}
