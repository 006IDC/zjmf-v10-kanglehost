<?php
namespace server\kanglehost\controller\admin;

use server\kanglehost\Kanglehost;

/**
 * @title Easypanel虚拟主机商品配置
 * @desc Easypanel虚拟主机商品配置
 * @use server\kanglehost\controller\admin\ProductConfigController
 */
class ProductConfigController
{
    public function copyRepairState()
    {
        try { return json(['status'=>200,'data'=>\server\kanglehost\lib\CopyRepair::state((int)request()->param('product_id',0))]); }
        catch (\Throwable $e) { return json(['status'=>400,'msg'=>'无法读取副本修复状态，请先核对模块结构']); }
    }

    public function copyRepairRetry()
    {
        try { return json(['status'=>200,'msg'=>'副本配置已补齐，请核对后手工上架',
            'data'=>\server\kanglehost\lib\CopyRepair::retry((int)request()->param('product_id',0))]); }
        catch (\InvalidArgumentException $e) { return json(['status'=>400,'msg'=>$e->getMessage()]); }
        catch (\Throwable $e) { return json(['status'=>400,'msg'=>'重试失败，副本仍暂停购买，请检查模块结构后再试']); }
    }
    /**
     * @title 保存Easypanel商品配置
     * @desc 保存Easypanel商品配置
     * @url /admin/v1/kanglehost/product/:product_id/config
     * @method POST
     */
    public function save()
    {
        $param = request()->param();
        $productId = (int)($param['product_id'] ?? 0);
        if ($productId <= 0) {
            return json(['status' => 400, 'msg' => '商品ID错误']);
        }
        $product = \app\common\model\ProductModel::find($productId);
        if (!$product || $product->getModule() !== 'kanglehost') return json(['status'=>400,'msg'=>'商品模块不匹配']);
        if (empty($param['kanglehost']) || !is_array($param['kanglehost'])) {
            return json(['status' => 400, 'msg' => 'Easypanel配置不能为空']);
        }

        try {
            (new Kanglehost())->saveProductConfig($productId, ['kanglehost' => $param['kanglehost']]);
            return json(['status' => 200, 'msg' => 'Easypanel商品配置保存成功']);
        } catch (\server\kanglehost\lib\SchemaException $e) {
            return json(['status'=>400,'msg'=>$e->getMessage()]);
        } catch (\InvalidArgumentException $e) {
            return json(['status'=>400,'msg'=>$e->getMessage()]);
        } catch (\Throwable $e) {
            return json(['status' => 400, 'msg' => '保存失败，请检查商品配置或稍后重试']);
        }
    }
    /** Read-only structure status, scoped to the native module configuration permission. */
    public function schemaStatus()
    {
        return $this->schemaAction(false);
    }

    public function upgrade()
    {
        return $this->schemaAction(true);
    }

    private function schemaAction($upgrade)
    {
        $productId = (int)request()->param('product_id',0);
        $product = \app\common\model\ProductModel::find($productId);
        if (!$product || $product->getModule() !== 'kanglehost') return json(['status'=>400,'msg'=>'商品模块不匹配']);
        try {
            $module = new Kanglehost();
            if ($upgrade) $module->upgrade();
            return json(['status'=>200,'msg'=>$upgrade ? '模块结构升级完成，现有数据已保留' : '结构检查完成','data'=>$module->schemaStatus()]);
        } catch (\server\kanglehost\lib\SchemaException $e) {
            return json(['status'=>400,'msg'=>$e->getMessage()]);
        } catch (\Throwable $e) {
            return json(['status'=>400,'msg'=>'无法检查模块结构，请核对数据库连接配置']);
        }
    }

    public function syncReport()
    {
        $productId=(int)request()->param('product_id',0);
        $product=\app\common\model\ProductModel::find($productId);
        if(!$product || $product->getModule()!=='kanglehost')return json(['status'=>400,'msg'=>'商品模块不匹配']);
        $page=max(1,(int)request()->param('page',1));$limit=min(100,max(1,(int)request()->param('limit',100)));
        $query=\think\facade\Db::name('host')->where('product_id',$productId)->where('is_delete',0)->where('is_sub',0)->whereIn('status',['Active','Suspended']);
        $count=(clone $query)->count();
        $hosts=$query->field('id,status,server_id')->order('id')->page($page,$limit)->select()->toArray();
        foreach($hosts as &$host){
            $link=\think\facade\Db::name(Kanglehost::HOST_TABLE)->where('host_id',$host['id'])->field('username,sync_status,sync_error,last_sync_time')->find();
            $host += $link ?: ['username'=>'','sync_status'=>'','sync_error'=>'','last_sync_time'=>0];
        }
        return json(['status'=>200,'data'=>['list'=>$hosts,'count'=>$count]]);
    }
}
