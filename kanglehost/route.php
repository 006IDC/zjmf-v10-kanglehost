<?php
use think\facade\Route;
Route::group('console/v1/kanglehost', function () {
    Route::get(':id/status', '\\server\\kanglehost\\controller\\home\\PanelController@statusAction');
    Route::post(':id/panel_login', '\\server\\kanglehost\\controller\\home\\PanelController@login')->middleware(\app\http\middleware\CheckClientOperatePassword::class);
    Route::post(':id/on', '\\server\\kanglehost\\controller\\home\\PanelController@onAction')->middleware(\app\http\middleware\CheckClientOperatePassword::class);
    Route::post(':id/off', '\\server\\kanglehost\\controller\\home\\PanelController@offAction')->middleware(\app\http\middleware\CheckClientOperatePassword::class);
    Route::post(':id/reset_password', '\\server\\kanglehost\\controller\\home\\PanelController@resetPasswordAction')->middleware(\app\http\middleware\CheckClientOperatePassword::class);
})->middleware(\app\http\middleware\CheckHome::class)->middleware(\server\kanglehost\lib\ClientRequestGuard::class)->middleware(\app\http\middleware\ParamFilter::class);
Route::group(DIR_ADMIN.'/v1/kanglehost', function () {
    Route::post('host/:id/credentials', '\\server\\kanglehost\\controller\\admin\\HostController@credentials')
        ->middleware(\app\http\middleware\CheckAdminOperatePassword::class, 'host_operate');
    Route::get('product/:product_id/schema', '\\server\\kanglehost\\controller\\admin\\ProductConfigController@schemaStatus');
    Route::post('product/:product_id/upgrade', '\\server\\kanglehost\\controller\\admin\\ProductConfigController@upgrade');
    Route::get('product/:product_id/sync_report', '\\server\\kanglehost\\controller\\admin\\ProductConfigController@syncReport');
    Route::post('product/:product_id/config', '\\server\\kanglehost\\controller\\admin\\ProductConfigController@save');
    Route::get('product/:product_id/copy_repair', '\\server\\kanglehost\\controller\\admin\\ProductConfigController@copyRepairState');
    Route::post('product/:product_id/copy_repair', '\\server\\kanglehost\\controller\\admin\\ProductConfigController@copyRepairRetry');
})->middleware(\app\http\middleware\CheckAdmin::class)->middleware(\server\kanglehost\lib\AdminRequestGuard::class)->middleware(\app\http\middleware\ParamFilter::class);
