<?php
namespace server\kanglehost\controller\home;
use app\event\controller\BaseController;
use app\common\model\HostModel;
use server\kanglehost\Kanglehost;

class PanelController extends BaseController
{
    private function host($action = 'status')
    {
        $rawId=$this->request->param('id',0);
        if ((!is_int($rawId) && !is_string($rawId)) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$rawId)) throw new \RuntimeException('产品不存在');
        $id = (int)$rawId;
        $host = HostModel::find($id);
        if (!$host || $host['is_delete'] || $host['is_sub'] || (int)$host['client_id'] !== (int)get_client_id() || $host->getModule() !== 'kanglehost') throw new \RuntimeException('产品不存在');
        $actor=(int)get_client_id(false);$isChild=$actor !== (int)get_client_id();$restricted=false;
        foreach ((array)hook('get_client_host_id',['client_id'=>$actor]) as $permission) {
            if (is_array($permission) && (int)($permission['status'] ?? 0) === 200) {
                $restricted=true;$ids=[];
                foreach ((array)($permission['data']['host'] ?? []) as $item) $ids[]=(int)(is_array($item)?($item['host_id'] ?? 0):$item);
                if (!in_array($id,$ids,true)) throw new \RuntimeException('产品不存在');
            }
        }
        if ($isChild && !$restricted) throw new \RuntimeException('无法核实子账户产品权限');
        $rules=['on'=>'on','off'=>'off','resetPassword'=>'reset_password','panel_login'=>'vnc'];
        if (isset($rules[$action])) {
            foreach ((array)hook('home_check_access',['rule'=>$rules[$action],'client_id'=>$actor]) as $permission) {
                if (is_array($permission) && isset($permission['status']) && (int)$permission['status'] !== 200) throw new \RuntimeException('无权执行此操作');
            }
        }
        return $host;
    }
    public function login()
    {
        try {
            $host = $this->host('panel_login');
            if ($host['status'] !== 'Active') return json(['status'=>400,'msg'=>'当前产品状态不允许登录面板']);
            return json((new Kanglehost())->resolvePanelLoginToken((int)$host['id'],(int)get_client_id(),(string)$this->request->param('token',''),(int)get_client_id(false)));
        } catch (\Throwable $e) { return json(['status'=>400,'msg'=>'产品不存在或无权操作']); }
    }
    private function operate($method)
    {
        try {
            $host = $this->host($method);
            if ($method !== 'status' && $host['status'] !== 'Active') return json(['status'=>400,'msg'=>'当前产品状态不允许此操作']);
            $params = $host->getModuleParams();
            if ($method === 'resetPassword') {
                $password = (string)$this->request->param('password','');
                if (!preg_match('/^[\x21-\x7e]{8,64}$/D',$password)) return json(['status'=>400,'msg'=>'密码须为8至64位字母、数字或符号，不能包含空格']);
                $params['password'] = $password;
            }
            return json((new Kanglehost())->{$method}($params));
        } catch (\Throwable $e) { return json(['status'=>400,'msg'=>'产品不存在或操作失败，请稍后重试']); }
    }
    public function statusAction() { return $this->operate('status'); }
    public function onAction() { return $this->operate('on'); }
    public function offAction() { return $this->operate('off'); }
    public function resetPasswordAction() { return $this->operate('resetPassword'); }
}
