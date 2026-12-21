<?php
namespace server\kanglehost\controller\admin;

use server\kanglehost\Kanglehost;

class HostController
{
    public function credentials()
    {
        $result = ['status'=>403, 'msg'=>'无权查看或当前主机不可用，请核对权限、主机状态与 HTTPS 配置'];
        try {
            $id = request()->route('id');
            $action = request()->post('action');
            if (is_scalar($id) && preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)
                && in_array($action, ['reveal','login'], true)) {
                $data = (new Kanglehost())->adminPanelCredentials((int)$id);
                if ($data) {
                    if ($action === 'reveal') $data = ['password'=>$data['password']];
                    $result = ['status'=>200, 'msg'=>'获取成功', 'data'=>$data];
                }
            }
        } catch (\Throwable $e) {
            // Fail closed without returning a panel or database error.
        }
        return json($result)->header(['Cache-Control'=>'no-store, private']);
    }
}
