<?php
require __DIR__.'/host_memory.php';
foreach (['lib/EasyPanelState','lib/KanglehostApi','lib/ProvisioningTerms','Kanglehost'] as $file)
    require __DIR__.'/../kanglehost/'.$file.'.php';
class AdminStatusTest extends \server\kanglehost\Kanglehost {
    public $reply = ['status'=>400];
    protected function api($server,$config){return $this;}
    public function info($query){return $this->reply;}
    protected function productConfig($id){return ['web_quota'=>888,'db_quota'=>333,'domain_limit'=>7];}
    protected function hostLink($id,$server=[],$withPassword=true){
        return ['username'=>'demo','remote_name'=>'demo','status'=>'active',
            'raw_response'=>json_encode(['runtime'=>['status'=>0,'web_quota'=>123]])];
    }
    function view(){
        return $this->adminArea(['host'=>['id'=>5],'product'=>['id'=>3],
            'server'=>['url'=>'https://panel.invalid']])['vars'];
    }
}
$test=new AdminStatusTest();
foreach ([['status'=>400],['status'=>200,'data'=>['name'=>'different','status'=>1]]] as $reply) {
    $test->reply=$reply;
    $vars=$test->view();
    if (!empty($vars['panel_live']) || $vars['info']!==[] || $vars['runtime_status_name']!=='运行中')
        throw new RuntimeException('Cached data presented as live');
}
$test->reply=['status'=>200,'data'=>['name'=>'demo','status'=>2,'web_quota'=>0,'domain'=>-1]];
$vars=$test->view();
if (!$vars['panel_live'] || $vars['runtime_status_name']!=='流量超限' ||
    $vars['info']!==['web_quota'=>0,'domain'=>-1]) throw new RuntimeException('Live quotas must exclude missing fields');
echo "PASS admin panel unavailable, different account, live status, zero vs unknown quota\n";
