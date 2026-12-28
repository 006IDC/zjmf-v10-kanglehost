<?php
require __DIR__.'/host_memory.php';
foreach (['Kanglehost','lib/PurchaseConfig','lib/KanglehostApi','lib/CopyRepair'] as $file)
    require_once __DIR__.'/../kanglehost/'.$file.'.php';
use server\kanglehost\Kanglehost;
use think\facade\Db;
function config($key,$default){return '';}
function checkPlan($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
class Plans extends Kanglehost {
    protected function requireSchema(){}
    public function defaults(){return $this->productConfig(0);}
    protected function api($server,$config){throw new RuntimeException('quote must not contact panel');}
}
$m=new Plans;
$h=['id'=>9,'product_id'=>1,'status'=>'Active','billing_cycle'=>'recurring_prepayment','billing_cycle_time'=>2592000,'due_time'=>time()+80000,'server_id'=>8];
$target=['id'=>2,'type'=>'server','rel_id'=>8,'name'=>'Plan B','pay_type'=>'recurring_prepayment'];
$p=['host'=>$h,'target_product'=>$target,'server'=>['id'=>8,'module'=>'kanglehost'],'custom'=>['price'=>0,'config_options'=>['cycle'=>'free','kanglehost'=>['web_quota'=>999]]]];
Db::$rows['product']=[$target];
Db::$rows[Kanglehost::HOST_TABLE]=[['host_id'=>9,'remote_name'=>'buyer','server_id'=>8,'status'=>'active','config_options'=>json_encode(['web_quota'=>7,'db_quota'=>0]+$m->defaults())]];
Db::$rows[Kanglehost::PRODUCT_TABLE]=[['product_id'=>2,'web_quota'=>19,'db_quota'=>0,'cycle_options'=>json_encode([['code'=>'monthly','enabled'=>1,'price'=>'19.90']])]];
checkPlan(is_callable([$m,'productUpgradePrice']),'native self-service quote supported');
$q=$m->productUpgradePrice($p);
checkPlan($q['status']==200 && $q['data']['price']==19.90 && $q['data']['renew_price']==19.90 && $q['data']['config_options']['cycle']==='monthly' && !isset($q['data']['price_difference']) && !isset($q['data']['config_options']['kanglehost']),'server terms and native proration');
foreach (['status'=>'Suspended','billing_cycle_time'=>31536000,'due_time'=>1,'server_id'=>32] as $k=>$v){
    $bad=$p;$bad['host'][$k]=$v;
    checkPlan($m->productUpgradePrice($bad)['status']==400,'unavailable '.$k);
}
Db::$rows[Kanglehost::PRODUCT_TABLE][0]['web_quota']=5;
foreach (['productUpgradeTargetAvailable','productUpgradeConfig','productUpgradePrice'] as $hook) {
    checkPlan($m->$hook($p)['status']===200,'direct reduction without a panel request: '.$hook);
}
Db::$rows[Kanglehost::PRODUCT_TABLE][0]['domain_limit']=1;
checkPlan($m->productUpgradePrice($p)['status']==400,'different domain limits require separate capacity review');
$ctx=['client_id'=>3,'host_id'=>9,'params'=>['id'=>9,'product_id'=>2]];
$called=0;
$native=function($params)use(&$called){$called++;return ['status'=>200];};
checkPlan(is_callable([$m,'localProxyInboundOrder']),'native order callback guarded');
Db::$rows['host']=[['id'=>9,'client_id'=>3,'server_id'=>8,'is_delete'=>0]];
Db::$rows['upgrade']=[['client_id'=>3,'host_id'=>9,'status'=>'Unpaid','order_id'=>7]];
Db::$rows['order']=[['id'=>7,'client_id'=>3,'status'=>'Unpaid']];
checkPlan($m->localProxyInboundOrder('product_upgrade/order',$ctx,$native)['status']===400 && !$called,'unpaid change order is preserved');
Db::$rows['upgrade']=[];
checkPlan($m->localProxyInboundOrder('product_upgrade/order',$ctx,$native)['status']===200 && $called===1 && !Db::$locked,'one native order callback, lock released');
checkPlan(isset($q['data']['config_options']['kh_plan']) && strlen($q['data']['config_options']['kh_plan'])===64,'execution tied to quoted plan');

require_once __DIR__.'/../kanglehost/lib/ModuleSchema.php';
unset(Db::$rows[Kanglehost::PRODUCT_TABLE][0]['domain_limit']);

// Drive the full product change with recorded response shapes, including the final readback.
class PlanPanel extends \server\kanglehost\lib\KanglehostApi {
    public $mode='ok', $account, $actions=[];
    protected function request($action,$params=[]) {
        $this->actions[]=$action;
        if ($action==='getvh' && $params===['name'=>'buyer']) return $this->interpretResponse($action,['result'=>200]+$this->account);
        if ($action==='add_vh' && $params['name']==='buyer' && $params['init']===1 && $params['edit']===1 && !array_key_exists('passwd',$params)) {
            if ($this->mode==='reject') return $this->interpretResponse($action,['result'=>500]);
            if ($this->mode!=='stale') $this->account['web_quota']=$params['web_quota'];
            if ($this->mode==='other') $this->account['name']='other';
            return $this->interpretResponse($action,['result'=>200]);
        }
        throw new RuntimeException('unexpected panel request');
    }
}
class QuotedPlans extends Kanglehost {
    public $panel;
    protected function requireSchema(){}
    protected function api($server,$config){return $this->panel;}
}
$flow=new QuotedPlans;
$panel=$flow->panel=new PlanPanel([]);
$old=json_decode(Db::$rows[Kanglehost::HOST_TABLE][0]['config_options'],true);
$panel->account=\server\kanglehost\lib\ProvisioningTerms::request($old,'buyer','');
unset($panel->account['passwd']);
$panel->account['status']=0;
$panel->account['speed_limit']*=1024;
$panel->account['log_file']=$old['log_separate']?'logs/access.log':null;
$panel->account['htaccess']=$old['rewrite']?'.htaccess':null;
Db::$rows[Kanglehost::HOST_TABLE][0]['password']=aes_password_encode('test');
$offer=$flow->productUpgradePrice($p);
checkPlan($offer['status']===200 && !$panel->actions,'quote 7 to 5 MB without usage lookup');
$job=['product'=>$target,'server'=>$p['server'],'host'=>$h,'custom'=>$offer['data']['config_options'],'order_id'=>101];
$initial=$panel->account;
$prior=Db::$rows[Kanglehost::HOST_TABLE][0];
Db::$rows[Kanglehost::PRODUCT_TABLE][0]['web_quota']=4;
checkPlan($flow->changeProduct($job)['status']===400 && !$panel->actions,'reject plan changed since quote before contacting panel');
Db::$rows[Kanglehost::PRODUCT_TABLE][0]['web_quota']=5;
foreach (['wrong-account','reject','stale','other','ok'] as $mode) {
    Db::$rows[Kanglehost::HOST_TABLE][0]=$prior;
    $panel->actions=[];
    $panel->mode=$mode;
    $panel->account=$initial;
    if ($mode==='wrong-account') $panel->account['name']='other';
    $out=$flow->changeProduct($job);
    $row=Db::$rows[Kanglehost::HOST_TABLE][0];
    $actions=$mode==='wrong-account'?['getvh']:($mode==='reject'?['getvh','add_vh']:['getvh','add_vh','getvh']);
    checkPlan($panel->actions===$actions && !Db::$locked,'exact panel calls: '.$mode);
    if ($mode!=='ok') {
        checkPlan($out['status']===400 && $row['config_options']===$prior['config_options']
            && empty($row['config_history']),'no false completion: '.$mode);
    } else {
        checkPlan($out['status']===200 && (int)json_decode($row['config_options'],true)['web_quota']===5
            && json_decode($row['config_history'],true)[0]['previous']['web_quota']===7
            && $row['remote_name']==='buyer' && $row['password']===$prior['password'],'direct edit, verified readback and preserved account');
    }
}
