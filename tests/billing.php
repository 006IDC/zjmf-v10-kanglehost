<?php
namespace app\common\model {
    class HostIpModel {
        function hostIpSave(array $values) {
            $table=\think\facade\Db::name('host_ip')->where('host_id',$values['host_id']);
            return $table->find() ? $table->update($values) : $table->insert($values);
        }
    }
}
namespace {
    require __DIR__.'/host_memory.php';
    require __DIR__.'/../kanglehost/Kanglehost.php';
    require __DIR__.'/../kanglehost/lib/KanglehostUi.php';
    use server\kanglehost\lib\KanglehostUi;
    use think\facade\Db;
    class WebAddressTest extends \server\kanglehost\Kanglehost {
        public function confirm(){ $this->fillMissingHostIp(101,7); }
    }
    function configuration($key) {return $key==='currency_prefix'?'¥':'';}
    function verify($ok,$case) {if(!$ok)throw new RuntimeException($case);echo "PASS $case\n";}
    $m=new WebAddressTest;
    $m->confirm();
    verify(empty(Db::$rows['host_ip']),'no implicit panel address');
    Db::$rows[WebAddressTest::PRODUCT_TABLE]=[['product_id'=>7,'web_ip'=>'1.1.1.1']];
    Db::$rows['host_ip']=[['host_id'=>101,'dedicate_ip'=>'','assign_ip'=>'1.0.0.1'],['host_id'=>102,'dedicate_ip'=>'1.0.0.2']];
    $m->confirm();
    Db::$rows[WebAddressTest::PRODUCT_TABLE][0]['web_ip']='8.8.8.8';
    $m->confirm();
    verify(Db::$rows['host_ip'][0]['dedicate_ip']==='1.1.1.1' && Db::$rows['host_ip'][0]['assign_ip']==='1.0.0.1' && Db::$rows['host_ip'][1]['dedicate_ip']==='1.0.0.2','keeps existing IPs and other hosts');
    $host=['id'=>101,'product_id'=>3,'status'=>'Active','billing_cycle'=>'recurring_prepayment','billing_cycle_name'=>'月付','renew_amount'=>'12.3400','active_time'=>1700000000,'due_time'=>1702592000,'name'=>'"><img src=x>'];
    $html=KanglehostUi::billing(new ArrayObject($host));
    verify(strpos($html,'¥12.34')!==false && strpos($html,date('Y-m-d H:i:s',$host['active_time']))!==false && strpos($html,date('Y-m-d H:i:s',$host['due_time']))!==false && strpos($html,'月付')!==false && strpos($html,'<img')===false,'stored amount, dates, cycle and escaped name');
    $valid=$host; $valid['due_time']=time()+86400;
    verify(strpos(KanglehostUi::billing($valid),'kh-upgrade')!==false,'active prepaid host can request an upgrade');
    verify(strpos(KanglehostUi::billing($valid),'kh-unsubscribe')!==false && strpos(KanglehostUi::billing(['status'=>'Suspended']+$valid),'kh-unsubscribe')===false,'native unsubscribe only for active host');
    foreach([['status'=>'Suspended'],['billing_cycle'=>'recurring_postpaid'],['billing_cycle'=>'free'],['due_time'=>time()-1],['change_billing_cycle_id'=>55]] as $override)
        verify(strpos(KanglehostUi::billing($override+$valid),'kh-upgrade')===false,'upgrade hidden for '.json_encode($override));
    foreach([['status'=>'Deleted'],['status'=>'Pending'],['renew_forbidden'=>1],['change_billing_cycle_id'=>55],['billing_cycle'=>'free'],['billing_cycle'=>'onetime']] as $override)
        verify(strpos(KanglehostUi::billing($override+$host),'kh-bill-mount')===false,'no renewal for '.json_encode($override));
    verify(strpos($html,'kh-bill-mount')!==false && strpos(KanglehostUi::billing(['status'=>'Suspended']+$host),'kh-bill-mount')!==false,'eligible active and suspended');
}
