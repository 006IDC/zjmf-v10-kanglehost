<?php
use server\kanglehost\lib\PurchaseConfig;
use server\kanglehost\lib\ProvisioningTerms;
require __DIR__.'/../kanglehost/lib/PurchaseConfig.php';
require __DIR__.'/../kanglehost/lib/ProvisioningTerms.php';

function expectPurchase($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
}
$product = ['pay_type'=>'recurring_prepayment'];
$config = [
    'open_type'=>0, 'web_quota'=>200, 'cycle_options'=>[
        ['code'=>'monthly', 'enabled'=>1, 'price'=>'10.00'],
        ['code'=>'annually', 'enabled'=>1, 'price'=>'100.00'],
    ],
    'option_limits'=>['web_quota'=>[
        'enabled'=>1, 'min'=>200, 'max'=>1000, 'step'=>100,
        'unit_prices'=>['monthly'=>'2.50', 'annually'=>'20.00'],
    ]],
];
foreach (['monthly'=>17.5, 'annually'=>160] as $cycle=>$price) {
    $selection = ['cycle'=>$cycle, 'kanglehost'=>['web_quota'=>'500']];
    $quote = PurchaseConfig::quote($config, $product, $selection);
    expectPurchase($quote['status'] === 200 && $quote['data']['price'] == $price
        && $quote['data']['config']['web_quota'] === 500, "correct price and capacity for $cycle");
}
foreach ([199, 250, 1001, '500MB', null] as $size) {
    $selection['kanglehost']['web_quota'] = $size;
    expectPurchase(PurchaseConfig::quote($config, $product, $selection)['status'] === 400,
        'invalid web quota rejected');
}
$plan = ['open_type'=>1, 'remote_product_id'=>'4', 'product_type'=>0, 'buyer_terms_version'=>1,
    'web_quota'=>500, 'db_quota'=>50, 'traffic'=>100, 'domain_limit'=>2,
    'subdir_limit'=>1, 'max_connect'=>8, 'bandwidth_limit'=>20];
$observed = ['product_id'=>4, 'cdn'=>0, 'web_quota'=>500, 'db_quota'=>50,
    'flow_limit'=>100, 'domain'=>2, 'max_subdir'=>1, 'max_connect'=>8, 'speed_limit'=>20480];
expectPurchase(ProvisioningTerms::provisionIssue($plan, $observed) === '', '20 KB/s confirmed in bytes/s');
foreach (array_keys($observed) as $key) {
    $wrong = $observed;
    $wrong[$key]++;
    expectPurchase(ProvisioningTerms::provisionIssue($plan, $wrong) !== '', "detect mismatched $key");
    unset($wrong[$key]);
    expectPurchase(ProvisioningTerms::provisionIssue($plan, $wrong) !== '', "detect missing $key");
}
