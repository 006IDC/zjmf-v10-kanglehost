<?php
use server\kanglehost\Kanglehost;
use think\facade\Db;
require __DIR__.'/host_memory.php';
foreach (['lib/KanglehostApi','lib/PurchaseConfig','lib/KanglehostUi','lib/KanglehostOrderUi','Kanglehost'] as $f)
    require_once __DIR__.'/../kanglehost/'.$f.'.php';
function config($key,$default) {return $default;}
function configuration($key) {return $key==='currency_prefix'?'¥':'';}
function detail($status,$state) {
    Db::$rows[Kanglehost::HOST_TABLE]=$state===null ? [] : [[
        'host_id'=>5,'status'=>$state,'config_options'=>'{"web_quota":512}',
        'username'=>$state==='pending'?'':'synthetic','password'=>''
    ]];
    return (new Kanglehost)->clientArea([
        'host'=>['id'=>5,'name'=>'demo','status'=>$status,'product_id'=>7,
                 'billing_cycle'=>'recurring_prepayment','renew_amount'=>9.9],
        'product'=>['id'=>7,'name'=>'Demo'],
        'server'=>['url'=>'https://panel.invalid','module'=>'kanglehost']
    ]);
}
function checkView($html,$expected,$absent) {
    foreach($expected as $text) if(strpos($html,$text)===false) throw new RuntimeException("Missing ".$text);
    foreach($absent as $text) if(strpos($html,$text)!==false) throw new RuntimeException("Unexpected ".$text);
}
$hidden=['data-action=','data-kh-domain=','kh-bill-mount','进入Kangle管理','主机密码','开通时间'];
checkView(detail('Pending','pending'),['开通中','刷新页面','请勿重复下单','512 MB'],$hidden);
echo "PASS pending detail keeps the order and avoids premature requests\n";
checkView(detail('Unpaid','pending'),['未付款','原订单','512 MB'],array_merge($hidden,['开通中','开通待核实']));
checkView(detail('Pending',null),['开通中','刷新页面'],$hidden);
checkView(detail('Pending','create_uncertain'),['开通待核实','联系服务商'],array_merge($hidden,['主机正在开通']));
checkView(detail('Failed','create_failed'),['开通待核实','联系服务商'],$hidden);
checkView(detail('Active','active'),['data-action="status"','data-action="off"','kh-bill-mount','主机密码'],['请勿重复下单']);
echo "PASS unpaid, no link, uncertain, failed and active are distinct\n";
foreach (['pending','creating','active'] as $linkState) {
    $page=detail($linkState==='active'?'Active':'Pending',$linkState);
    if (substr_count($page,'<div')!==substr_count($page,'</div>'))
        throw new RuntimeException("Unbalanced detail layout ".$linkState);
}
echo "PASS opening and active layouts are balanced\n";
