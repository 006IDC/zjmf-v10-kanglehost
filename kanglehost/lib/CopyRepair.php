<?php
namespace server\kanglehost\lib;

use app\common\model\ProductModel;
use server\kanglehost\Kanglehost;
use think\facade\Db;

/** Kangle-only failed-copy receipt and guarded same-target retry. */
final class CopyRepair
{
    private static function table() { return Db::name(Kanglehost::COPY_TABLE); }

    public static function fail($sourceId,$targetId,\Throwable $error)
    {
        $row=['source_id'=>(int)$sourceId,'status'=>'failed','error'=>mb_substr(get_class($error),0,200),
            'hidden'=>0,'update_time'=>time()];
        $existing=self::table()->where('copy_id',(int)$targetId)->find();
        if ($existing) self::table()->where('copy_id',(int)$targetId)->update($row);
        else self::table()->insert($row+['copy_id'=>(int)$targetId,'create_time'=>time()]);
    }

    /** The native catalogue owns visibility, including its cache and activity log. */
    public static function hide($targetId): bool
    {
        $targetId = (int)$targetId;
        $model = new ProductModel();
        $target = $model->find($targetId);
        if (!$target || $target->getModule() !== 'kanglehost') return false;
        if ((int)$target['hidden'] !== 1) {
            $model->hiddenProduct(['id' => $targetId, 'hidden' => 1]);
            $target = $model->find($targetId);
        }
        return $target && (int)$target['hidden'] === 1;
    }

    public static function complete($targetId)
    {
        self::table()->where('copy_id',(int)$targetId)->where('status','failed')
            ->update(['status'=>'complete','error'=>'','update_time'=>time()]);
    }

    public static function state($targetId)
    {
        $target=ProductModel::find((int)$targetId);
        if (!$target || $target->getModule()!=='kanglehost') throw new \InvalidArgumentException('Kangle商品不存在');
        $row=self::table()->where('copy_id',(int)$targetId)->find();
        if (!$row) return ['status'=>'none','target_id'=>(int)$targetId];
        return ['status'=>$row['status'],'source_id'=>(int)$row['source_id'],'target_id'=>(int)$targetId,
            'hidden'=>(int)$target['hidden'],'error'=>$row['error'],'updated_at'=>(int)$row['update_time']];
    }

    private static function hasTable(): bool
    {
        $table = Db::name(Kanglehost::COPY_TABLE)->getTable();
        return (bool)Db::query('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table]);
    }

    /** V10 product list condition hook, limited to the customer catalogue. */
    public static function excludeFailedCopies($params): void
    {
        if (empty($params['clientarea']) || !isset($params['product_object'])) return;
        try { $exists = self::hasTable(); }
        catch (\Throwable $e) { return; }
        if (!$exists) return;

        $params['product_object']->where(function ($scope) {
            $scope->whereRaw("COALESCE(s.module, ss.module, '') <> ?", ['kanglehost'])
                ->whereNotIn('p.id', function ($failed) {
                    $failed->name(Kanglehost::COPY_TABLE)->field('copy_id')->where('status', '<>', 'complete')->select();
                }, 'OR');
        });
    }

    public static function saleCheck($productId)
    {
        try {
            if (!self::hasTable()) {
                // This fresh-install edition requires the copy table from the first release.
                return ['status'=>400,'msg'=>'商品暂不可购买，请联系管理员修复 Kangle 模块结构'];
            }
            $row=self::table()->where('copy_id',(int)$productId)->find();
        }
        catch (\Throwable $e) { return ['status'=>400,'msg'=>'商品暂不可购买，请联系管理员完成 Kangle 模块升级']; }
        return $row && $row['status']!=='complete'
            ? ['status'=>400,'msg'=>'商品配置复制未完成，暂不可购买，请联系管理员修复']
            : ['status'=>200];
    }

    public static function retry($targetId)
    {
        $targetId=(int)$targetId;
        $state = self::state($targetId);
        if ($state['status'] !== 'failed') throw new \InvalidArgumentException('没有待修复的复制记录');
        if (!$state['hidden']) {
            AdminRequestGuard::authorizeVisibility();
            if (!self::hide($targetId)) throw new \InvalidArgumentException('原生停售暂未完成，副本仍禁止购买，请修复后重试');
        }
        return Db::transaction(function() use ($targetId) {
            $row=self::table()->where('copy_id',$targetId)->lock(true)->find();
            if (!$row || $row['status']!=='failed') throw new \InvalidArgumentException('没有待修复的复制记录');
            $source=ProductModel::find((int)$row['source_id']);
            $target=ProductModel::where('id',$targetId)->lock(true)->find();
            if (!$source || !$target || $source->getModule()!=='kanglehost' || $target->getModule()!=='kanglehost')
                throw new \InvalidArgumentException('商品模块或原始来源已变化');
            if ((int)$target['hidden']!==1) throw new \InvalidArgumentException('副本未隐藏，请先停售并核查');
            if (Db::name(Kanglehost::PRODUCT_TABLE)->where('product_id',$targetId)->find())
                throw new \InvalidArgumentException('副本已有配置，拒绝覆盖管理员更改');
            (new Kanglehost())->copyProductConfig((int)$row['source_id'],$targetId);
            // No saved module row is legitimate only if the source also uses defaults.
            $sourceConfig=Db::name(Kanglehost::PRODUCT_TABLE)->where('product_id',(int)$row['source_id'])->find();
            $targetConfig=Db::name(Kanglehost::PRODUCT_TABLE)->where('product_id',$targetId)->find();
            if ($sourceConfig && !$targetConfig) throw new \RuntimeException('副本配置未写入');
            self::complete($targetId);
            return self::state($targetId);
        });
    }
}
