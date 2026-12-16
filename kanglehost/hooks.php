<?php

use server\kanglehost\Kanglehost;

add_hook('after_product_create', function ($param) {
    (new Kanglehost())->saveProductConfig($param['id'], $param['customfield'] ?? []);
});

add_hook('after_product_edit', function ($param) {
    (new Kanglehost())->saveProductConfig($param['id'], $param['customfield'] ?? []);
});

add_hook('after_product_delete', function ($param) {
    if (!isset($param['module']) || $param['module'] !== 'kanglehost') {
        return false;
    }
    (new Kanglehost())->deleteProductConfig($param['id']);
});

add_hook('after_product_copy', function ($param) {
    $module = new Kanglehost();
    $pairs = [(int)$param['product_id'] => (int)$param['id']] + ($param['son_product_id'] ?? []);
    $failed = [];
    foreach ($pairs as $sourceId => $targetId) {
        try {
            $copied = $module->copyProductConfig($sourceId, $targetId);
            if ($copied) {
                try { \server\kanglehost\lib\CopyRepair::complete((int)$targetId); }
                catch (\Throwable $ignored) { /* Do not invalidate a successful copy. */ }
            }
        } catch (\Throwable $e) {
            // The native copy has already committed. Persist the sale guard before trying to hide it.
            $hidden = false;
            try {
                $target = \app\common\model\ProductModel::find((int)$targetId);
                if (!$target || $target->getModule() !== 'kanglehost') continue;
                \server\kanglehost\lib\CopyRepair::fail((int)$sourceId, (int)$targetId, $e);
            } catch (\Throwable $receiptError) {
                error_log('Kangle copy receipt failed for product '.(int)$targetId);
            }
            try { $hidden = \server\kanglehost\lib\CopyRepair::hide((int)$targetId); }
            catch (\Throwable $hideError) { error_log('Kangle native hide failed for product '.(int)$targetId); }
            $failed[] = ['source'=>(int)$sourceId, 'target'=>(int)$targetId, 'hidden'=>$hidden];
            $message = 'Kangle商品配置复制失败：来源 '.(int)$sourceId.'，副本 '.(int)$targetId
                .'，副本'.($hidden?'已隐藏，可在同一副本重试':'原生停售未完成，请核查副本修复状态并重试')
                .'；错误类型：'.get_class($e);
            try { if (function_exists('active_log')) active_log($message,'product',(int)$targetId); }
            catch (\Throwable $ignored) { error_log($message); }
        }
    }
    // Global V10 listeners are sequential; do not abort the physical module.
    return ['status'=>$failed?400:200,'failed'=>$failed];
});

add_hook('product_left_join_append', [\server\kanglehost\lib\CopyRepair::class, 'excludeFailedCopies']);

add_hook('after_host_delete', function ($param) {
    if (isset($param['module']) && $param['module'] === 'kanglehost') {
        (new Kanglehost())->deleteHostLink($param['id']);
    }
});
