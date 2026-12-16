<?php
namespace server\kanglehost\lib;
use think\facade\Db;

/** The native last-server callback runs before ServerModel commits its delete/unbind.
 * Throwing RuntimeException vetoes that transaction; returning a value does not.
 * Retained module facts are checked because native rel_id/server_id are already zero.
 */
final class LastServerGuard
{
    const MODULE='kanglehost';
    const PRODUCTS=['module_kanglehost_product'];
    const HOSTS=['module_kanglehost_host'=>true];
    const TASKS=[];
    const RETIRED=['deleted'];
    const LEGACY_HOSTS='module_idcsmart_common_server_host_link';

    public static function assertUnused()
    {
        try {
            $present=[];foreach(Db::query('SHOW TABLES') as $row)$present=array_merge($present,array_values($row));
            $has=function($name)use($present){return in_array(Db::name($name)->getTable(),$present,true);};
            $products=[];
            foreach(self::PRODUCTS as $table)if($has($table)) {
                foreach(Db::name($table)->field('product_id')->lock(true)->select()->toArray() as $row)$products[(int)$row['product_id']]=true;
            }
            foreach(array_keys($products) as $id) {
                $product=Db::name('product')->where('id',$id)->field('id,type,rel_id')->lock(true)->find();
                if($product && !self::productMigrated($product))throw new \RuntimeException('仍有该模块的商品配置，请先迁移或删除商品后再移除最后一个接口');
            }
            $retired=[];
            foreach(self::HOSTS as $table=>$hasStatus)if($hasStatus && $has($table)){
                foreach(Db::name($table)->field('host_id,status')->lock(true)->select()->toArray() as $row)if(in_array((string)$row['status'],self::RETIRED,true))$retired[(int)$row['host_id']]=true;
            }
            foreach(self::HOSTS as $table=>$hasStatus)if($has($table)) {
                $fields=$hasStatus?'host_id,status':'host_id';
                foreach(Db::name($table)->field($fields)->lock(true)->select()->toArray() as $row) {
                    if(isset($retired[(int)$row['host_id']]))continue;
                    if(self::hostStillOwned((int)$row['host_id']))throw new \RuntimeException('仍有该模块的实例或购买快照，请先完成迁移或终止后再移除最后一个接口');
                }
            }
            // This shared historical table does not prove Kangle ownership. Native
            // deletion has already cleared host.server_id, so unresolved live
            // mappings must veto removal until an administrator verifies them.
            if($has(self::LEGACY_HOSTS)) {
                foreach(Db::name(self::LEGACY_HOSTS)->field('host_id')->lock(true)->select()->toArray() as $row) {
                    if(isset($retired[(int)$row['host_id']]) || !self::legacyHostNeedsReview((int)$row['host_id']))continue;
                    throw new \RuntimeException('存在无法确认归属的旧实例映射，请先核对迁移或终止记录后再移除最后一个接口');
                }
            }
            foreach(self::TASKS as $table=>$terminal)if($has($table)) {
                foreach(Db::name($table)->whereNotIn('status',$terminal)->field('host_id')->lock(true)->select()->toArray() as $row) {
                    if(self::hostStillOwned((int)$row['host_id']))throw new \RuntimeException('仍有该模块未完成的任务，请先处理后再移除最后一个接口');
                }
            }
        } catch(\RuntimeException $e) { throw $e; }
        catch(\Throwable $e) { throw new \RuntimeException('无法核对模块遗留绑定，已停止移除最后一个接口'); }
    }

    /** Existing foreign bindings prove migration; absent native products are history. */
    private static function productMigrated(array $product)
    {
        if($product['type']==='server' && (int)$product['rel_id']>0) {
            $server=Db::name('server')->where('id',(int)$product['rel_id'])->field('module')->find();
            return $server && (string)$server['module']!=='' && (string)$server['module']!==self::MODULE;
        }
        if($product['type']==='server_group' && (int)$product['rel_id']>0) {
            $modules=Db::name('server')->where('server_group_id',(int)$product['rel_id'])->column('module');
            return $modules && !in_array('',array_map('strval',$modules),true) && !in_array(self::MODULE,$modules,true);
        }
        return false;
    }

    private static function hostStillOwned($id)
    {
        if($id<=0)return false;
        $host=Db::name('host')->where('id',$id)->field('id,server_id,is_delete')->lock(true)->find();
        if(!$host || (int)$host['is_delete']!==0)return false;
        if((int)$host['server_id']>0) {
            $server=Db::name('server')->where('id',(int)$host['server_id'])->field('module')->find();
            if($server && (string)$server['module']!=='' && (string)$server['module']!==self::MODULE)return false;
        }
        return true;
    }

    /** A shared legacy row requires an explicit foreign binding, not a missing module name. */
    private static function legacyHostNeedsReview($id)
    {
        if($id<=0)return false;
        $host=Db::name('host')->where('id',$id)->field('id,server_id,is_delete')->lock(true)->find();
        if(!$host || (int)$host['is_delete']!==0)return false;
        if((int)$host['server_id']>0) {
            $server=Db::name('server')->where('id',(int)$host['server_id'])->field('module')->find();
            if($server && (string)$server['module']!=='' && (string)$server['module']!==self::MODULE)return false;
        }
        return true;
    }
}
