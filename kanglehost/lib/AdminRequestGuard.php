<?php
namespace server\kanglehost\lib;

use app\admin\model\AuthRuleModel;

/** Use the native product-module permission, including immediate role revocation. */
class AdminRequestGuard
{
    public static function canAccessHost(): bool
    {
        try {
            $id = (int)get_admin_id();
            if ($id === 1) return true;
            if ($id <= 0) return false;
            $rules = (new AuthRuleModel())->getAdminAuthRule($id);
            return in_array('app\admin\controller\HostController::index', $rules, true)
                && in_array('app\admin\controller\HostController::adminArea', $rules, true)
                && in_array('app\admin\controller\ProductController::moduleServerConfigOption', $rules, true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function authorizeVisibility(): void
    {
        $id = (int)get_admin_id();
        if ($id === 1) return;
        if ($id <= 0 || !in_array('app\\admin\\controller\\ProductController::hidden', (new AuthRuleModel())->getAdminAuthRule($id), true)) {
            throw new \InvalidArgumentException('请由有商品停售权限的管理员先停售，再重试这份副本');
        }
    }

    public function handle($request, \Closure $next)
    {
        $id=(int)get_admin_id();
        if ($id <= 0) return json(['status'=>401,'msg'=>'请先登录'],401);
        try {
            $allowed=$id === 1 || in_array('app\\admin\\controller\\ProductController::moduleServerConfigOption', (new AuthRuleModel())->getAdminAuthRule($id), true);
        } catch (\Throwable $e) {
            return json(['status'=>403,'msg'=>'无法核实管理员权限'],403);
        }
        if (!$allowed) return json(['status'=>403,'msg'=>'无权管理商品接口配置'],403);
        return $next($request);
    }
}
