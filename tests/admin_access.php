<?php
namespace app\admin\model {
    class AuthRuleModel {
        public static $rules=[];
        public function getAdminAuthRule($id) {return self::$rules;}
    }
}
namespace app\common\model {
    class HostModel extends \ArrayObject {
        public static $row, $server, $module='kanglehost';
        public static function find($id) {return $id===7 ? new self(self::$row) : null;}
        public function getModule() {return self::$module;}
        public function getModuleParams() {return ['server'=>self::$server];}
    }
}
namespace {
    use app\admin\model\AuthRuleModel;
    use app\common\model\HostModel;
    use server\kanglehost\controller\admin\HostController;
    use server\kanglehost\Kanglehost;
    use think\facade\Db;
    require __DIR__.'/host_memory.php';
    foreach (['lib/AdminRequestGuard','lib/KanglehostApi','Kanglehost','controller/admin/HostController'] as $file)
        require __DIR__.'/../kanglehost/'.$file.'.php';
    function config($key,$default=null){return $default;}
    function get_admin_id(){return $GLOBALS['admin'];}
    function hook($name,$args){
        if ($name!=='plugin_check_client_limit'||$args!==['client_id'=>2]) throw new Exception('bad scope');
        return $GLOBALS['limits'];
    }
    function request(){return new class {
        function route($key){return $GLOBALS['routeId'];}
        function post($key){return $GLOBALS['action'];}
    };}
    function json($payload){return new class($payload) {
        public $result;
        function __construct($payload){$this->result=$payload;}
        function header($values){
            if (strpos($values['Cache-Control'],'no-store')===false) throw new Exception('missing no-store');
            return $this->result;
        }
    };}
    function verifyAccess($expected,$case){
        $result=(new HostController())->credentials();
        if (($result['data']??null)!==$expected || $result['status']!==($expected===null?403:200)) throw new Exception($case);
        echo "PASS $case\n";
    }
    $routeId='7'; $admin=3; $action='reveal'; $limits=[];
    HostModel::$row=['id'=>7,'is_delete'=>0,'is_sub'=>0,'status'=>'Active','client_id'=>2,'server_id'=>9];
    HostModel::$server=['id'=>9,'url'=>'https://panel.example.test'];
    $url='https://panel.example.test/vhost/index.php?c=session&a=login';
    $secret=['password'=>'synthetic-only'];
    Db::$rows[Kanglehost::HOST_TABLE]=[['host_id'=>7,'server_id'=>9,'username'=>'demo','remote_name'=>'demo','panel_url'=>$url,'password'=>aes_password_encode($secret['password']),'status'=>'active']];
    $rules=['app\admin\controller\HostController::index','app\admin\controller\HostController::adminArea','app\admin\controller\ProductController::moduleServerConfigOption'];
    AuthRuleModel::$rules=$rules;
    verifyAccess($secret,'authorized reveal only');
    $action='login';
    verifyAccess(['username'=>'demo','url'=>$url]+$secret,'authorized HTTPS login');
    foreach ($rules as $rule){
        AuthRuleModel::$rules=array_diff($rules,[$rule]);
        verifyAccess(null,'revoked '.$rule);
    }
    AuthRuleModel::$rules=$rules;
    $admin=0;verifyAccess(null,'anonymous');$admin=3;
    $limits=[['status'=>400]];verifyAccess(null,'client scope denied');$limits=[];
    $routeId='8';verifyAccess(null,'other host');$routeId='7';
    HostModel::$module='other';verifyAccess(null,'wrong module');HostModel::$module='kanglehost';
    foreach (['is_delete'=>1,'is_sub'=>1,'server_id'=>12,'status'=>'Suspended'] as $field=>$value){
        $previous=HostModel::$row[$field];HostModel::$row[$field]=$value;
        verifyAccess(null,'host '.$field);HostModel::$row[$field]=$previous;
    }
    HostModel::$server['url']='http://panel.example.test';verifyAccess(null,'HTTP blocked');
    HostModel::$server['url']='https://other.example.test';verifyAccess(null,'stale URL');
    HostModel::$server['url']='https://panel.example.test';
    Db::$rows[Kanglehost::HOST_TABLE][0]['status']='suspended';verifyAccess(null,'suspended panel account');
    Db::$rows[Kanglehost::HOST_TABLE][0]['status']='creating';verifyAccess(null,'pending instance');
    Db::$rows[Kanglehost::HOST_TABLE][0]['status']='deleted';verifyAccess(null,'deleted instance');
}
