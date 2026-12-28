<?php
// Optional native integration. Point V10_TEMPLATE_SRC at the host's vendor/topthink/think-template/src.
$src = getenv('V10_TEMPLATE_SRC');
if (!$src) {
    echo "SKIP native mobile render (set V10_TEMPLATE_SRC)\n";
    exit;
}
if (!is_file($src.'/Template.php')) throw new RuntimeException('Missing Think template engine');
spl_autoload_register(function ($class) use ($src) {
    if (strpos($class, 'think\\') !== 0) return;
    $path = $src.'/'.str_replace('\\', '/', substr($class, 6)).'.php';
    if (is_file($path)) require $path;
});
function view_tpl_replace($content) { return $content; }
$cache = sys_get_temp_dir().'/kangle-render-'.bin2hex(random_bytes(8)).'/';
if (!mkdir($cache,0700)) throw new RuntimeException('No template cache');
try {
    $tpl = new think\Template(['cache_path'=>$cache, 'tpl_cache'=>false]);
    $page = ($argv[1] ?? __DIR__.'/../kanglehost').'/template/clientarea/mobile/default/product_list.html';
    $states = ['Unpaid'=>'未付款','Pending'=>'开通中','Active'=>'正常','Suspended'=>'已暂停',
        'Deleted'=>'已删除','Failed'=>'开通失败','Grace'=>'宽限','Keep'=>'保留'];
    $cases = $states + array_combine(array_values($states),array_values($states)) +
        ['Unknown'=>'状态待确认',''=>'状态待确认'];
    $hosts = [];
    foreach ($cases as $input=>$expected) {
        $host = ['id'=>count($hosts)+1, 'name'=>'示例', 'product_name'=>'套餐'];
        if ($input !== '') $host['status'] = $input;
        $hosts[] = $host;
    }
    ob_start();
    $tpl->fetch($page, ['hosts'=>$hosts,'products'=>[],'has_linked_products'=>false]);
    $html = ob_get_clean();
    preg_match_all('/套餐 ·\s*([^<]+)<\/div>/u', $html, $matches);
    if (array_map('trim',$matches[1]) !== array_values($cases)
        || substr_count(html_entity_decode($html, ENT_QUOTES, "UTF-8"),'IP：—') !== count($hosts)
        || strpos($html,'该导航尚未关联商品') === false) {
        throw new RuntimeException('Unexpected mobile host statuses, IP or empty state');
    }
    echo "PASS mobile native render, 8 codes, 8 translated labels, unknown and missing status, absent IP\n";
} finally {
    foreach (glob($cache.'*.php') as $entry) unlink($entry);
    rmdir($cache);
}
