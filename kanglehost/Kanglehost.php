<?php
namespace server\kanglehost;

use server\kanglehost\lib\KanglehostApi;
use server\kanglehost\lib\PurchaseConfig;
use server\kanglehost\lib\KanglehostOrderUi;
use server\kanglehost\lib\KanglehostUi;
use think\facade\Cache;
use think\facade\Db;
use server\kanglehost\lib\EasyPanelState;
use server\kanglehost\lib\ProvisioningTerms;

require_once __DIR__.'/lib/EasyPanelState.php';
require_once __DIR__.'/lib/ProvisioningTerms.php';

/**
 * Kangle EasyPanel virtual host module.
 */
class Kanglehost
{
    const PRODUCT_TABLE = 'module_kanglehost_product';
    const HOST_TABLE = 'module_kanglehost_host';
    const COPY_TABLE = 'module_kanglehost_copy';
    const LEGACY_HOST_TABLE = 'module_idcsmart_common_server_host_link';

    public function metaData()
    {
        return ['display_name' => '零零陆康乐虚拟主机', 'version' => '1.0.2'];
    }

    protected $heldHostLocks = [];

    protected function withHostLock($params, callable $operation)
    {
        $id=(int)($params['host']['id'] ?? 0);
        if ($id <= 0 || empty($params['server']['id']) || ($params['server']['module'] ?? '') !== 'kanglehost') return ['status'=>400,'msg'=>'实例接口不匹配'];
        $key='kh:host:'.hash('sha256',$this->fullTable(self::HOST_TABLE).':'.$id);
        $key=substr($key,0,64);
        if (!empty($this->heldHostLocks[$key])) return $operation();
        try { $locked=Db::query('SELECT GET_LOCK(?, 0) AS acquired',[$key]); }
        catch (\Throwable $e) { return ['status'=>400,'msg'=>'暂时无法锁定实例，请稍后重试']; }
        if (empty($locked[0]['acquired'])) return ['status'=>429,'msg'=>'该实例正在处理其他请求，请稍后重试'];
        $this->heldHostLocks[$key]=true;
        try { return $operation(); }
        catch (\Throwable $e) { return ['status'=>400,'msg'=>'操作未完成，请核对实例状态后重试']; }
        finally {
            unset($this->heldHostLocks[$key]);
            try { Db::query('SELECT RELEASE_LOCK(?)',[$key]); } catch (\Throwable $e) { /* Connection teardown also releases advisory locks. */ }
        }
    }

    public function syncAccount($params)
    {
        return $this->withHostLock($params, function() use ($params) { return $this->syncAccountLocked($params); });
    }

    protected function syncAccountLocked($params, $upgrade = true, $forCreate = false)
    {
        if ($upgrade) $this->requireSchema();
        $hostId = (int)($params['host']['id'] ?? 0);
        $server = $params['server'] ?? [];
        if (!$hostId || empty($server['id']) || ($server['module'] ?? '') !== 'kanglehost') return ['status'=>400,'msg'=>'实例接口不匹配'];
        $link = $this->hostLink($hostId,$server);
        $name = trim((string)($link['remote_name'] ?? $link['username'] ?? ''));
        $record = Db::name(self::HOST_TABLE)->where('host_id',$hostId)->find();
        if (($record['status'] ?? '') === 'deleted') return ['status'=>400,'msg'=>'实例已终止，请通过原生开通操作重新创建'];
        if (!$record) Db::name(self::HOST_TABLE)->insert(['host_id'=>$hostId,'status'=>'pending','create_time'=>time()]);
        try {
            $evidence = json_decode((string)($record['raw_response'] ?? ''), true);
            if (!empty($evidence['pending_create_endpoint']) && (new KanglehostApi($server))->provisioningEndpointId() !== $evidence['pending_create_endpoint']) {
                throw new \RuntimeException('原宿主机接口地址已改变，请先核对原实例');
            }
            if ($name === '') throw new \RuntimeException('没有可核实的远端账号，需补充原关联信息');
            $result = $this->api($server,[])->info(['name'=>$name]);
            $uncertain = !empty($result['uncertain']);
            if ($result['status'] !== 200) throw new \RuntimeException($result['msg']);
            // A reply for an existing account must never trigger a second creation.
            $uncertain = true;
            $info = EasyPanelState::account($result['data'] ?? [], $name);
            if ($info === null) throw new \RuntimeException('远端返回的实例身份或状态不完整');
            $confirmedIdentityInfo = $info;
            $opening = in_array($record['status'] ?? '', ['creating', 'create_failed', 'create_uncertain'], true);
            if ($forCreate || $opening) {
                if ((int)$info['status'] !== 0) throw new \RuntimeException('宿主机实例尚不可用，请核对状态后重试');
                $purchased = ProvisioningTerms::purchaseSnapshot($record);
                if ($purchased === null) {
                    $import = !$opening && ($record['config_options'] ?? '') === '' ? $this->legacyHostLink($hostId, $server) : [];
                    if (($import['remote_name'] ?? null) !== $name) throw new \RuntimeException('缺少有效的原订单购买快照，请核对原订单');
                } else {
                    $issue = ProvisioningTerms::provisionIssue($purchased, $info);
                    if ($issue !== '') throw new \RuntimeException($issue);
                }
            }
            $save = ['server_id'=>(int)$server['id'],'username'=>$name,'remote_name'=>$name,
                'remote_id'=>(string)($info['id'] ?? $link['remote_id'] ?? ''),
                'status'=>(int)$info['status']===0?'active':'suspended',
                'raw_response'=>json_encode(['runtime'=>$info],JSON_UNESCAPED_UNICODE),
                'sync_status'=>'ok','sync_error'=>'','last_sync_time'=>time(),'update_time'=>time()];
            if (!empty($link['legacy'])) {
                $save['password'] = $link['password'] !== '' ? aes_password_encode($link['password']) : '';
                $save['panel_url'] = $this->panelUrl($server,[],$name);
            }
            if (empty($link['password'])) {
                $save['sync_status']='failed';
                $save['sync_error']='远端实例已核实，但原密码缺失或无法解密；请补全凭据后重试';
            }
            if ($save['sync_status'] === 'ok') {
                $this->fillMissingHostIp($hostId, (int)$params['product']['id']);
            }
            // Actual resources remain separate from the immutable purchased snapshot.
            Db::name(self::HOST_TABLE)->where('host_id',$hostId)->update($save);
            if ($save['sync_status'] !== 'ok') return ['status'=>400,'msg'=>$save['sync_error'],'data'=>['host_id'=>$hostId,'sync_status'=>'failed']];
            return ['status'=>200,'msg'=>'同步成功，原账号及计费信息已保留','data'=>['host_id'=>$hostId,'sync_status'=>'ok','synced_at'=>time(),'base_info'=>$params['host']['base_info'] ?? '']];
        } catch (\Throwable $e) {
            $error = get_class($e) === \RuntimeException::class ? mb_substr($e->getMessage(),0,450) : '同步未完成，请检查数据库或接口配置后重试';
            $failure = ['sync_status'=>'failed','sync_error'=>$error,'last_sync_time'=>time(),'update_time'=>time()];
            if ($forCreate || !empty($opening)) {
                $evidence = is_array($evidence ?? null) ? $evidence : [];
                $evidence['provision_pending'] = true;
                if (isset($confirmedIdentityInfo)) $evidence['runtime'] = $confirmedIdentityInfo;
                $failure['raw_response'] = json_encode($evidence, JSON_UNESCAPED_UNICODE);
            }
            if (!empty($uncertain) && in_array($record['status'] ?? '', ['creating', 'create_failed', 'create_uncertain'], true)) {
                $failure['status'] = 'create_uncertain';
            }
            Db::name(self::HOST_TABLE)->where('host_id',$hostId)->update($failure);
            return ['status'=>400,'msg'=>$error,'uncertain'=>!empty($uncertain),'lookup_empty'=>!empty($result['lookup_empty']),
                'data'=>['host_id'=>$hostId,'sync_status'=>'failed']];
        }
    }

    protected function schema($migration = false, $includeCopy = true)
    {
        $connection = null;
        if ($migration) {
            // Do not replace Db's cached connection: V10 localUpgrade owns its transaction.
            $connection = new \think\db\connector\Mysql(config('database.connections.mysql'));
            $connection->setDb(app('db'));
        }
        $tables = [
            'product'=>$this->fullTable(self::PRODUCT_TABLE),
            'host'=>$this->fullTable(self::HOST_TABLE),
        ];
        if ($includeCopy) $tables['copy']=$this->fullTable(self::COPY_TABLE);
        return new \server\kanglehost\lib\ModuleSchema($tables, $connection);
    }

    public function schemaStatus()
    {
        return $this->schema()->inspect() + ['version'=>$this->metaData()['version']];
    }

    protected function requireSchema()
    {
        try { $ready = $this->schema(false, false)->inspect()['ready']; }
        catch (\Throwable $e) { $ready = false; }
        if (!$ready) throw new \RuntimeException('模块结构未就绪，请先由管理员完成模块升级');
    }

    protected function requireCopySchema()
    {
        if (!$this->schemaStatus()['ready']) throw new \RuntimeException('复制修复结构未就绪，请先由管理员完成模块升级');
    }

    public function upgrade($oldVersion = '')
    {
        $this->schema(true)->migrate();
        return true;
    }

    public function afterCreateFirstServer()
    {
        return $this->upgrade();
    }

    public function afterDeleteLastServer()
    {
        \server\kanglehost\lib\LastServerGuard::assertUnused();
        // Preserve historical account mappings and purchased snapshots.
    }

    public function testConnect($params)
    {
        $server = $params['server'] ?? [];
        $api = $this->api($server, []);
        return $api->ping();
    }

    public function createAccount($params)
    {
        return $this->withHostLock($params, function() use ($params) { return $this->createAccountLocked($params); });
    }

    protected function createAccountLocked($params)
    {
        $this->requireSchema();
        $hostId = (int)$params['host']['id'];
        $server = $params['server'];
        $storedLink = Db::name(self::HOST_TABLE)->where('host_id',$hostId)->find();
        if (!empty($storedLink['server_id']) && (int)$storedLink['server_id'] !== (int)$server['id']) return ['status'=>400,'msg'=>'实例已关联其他宿主机，不能重新开通；请先核对接口'];
        if ($this->tableExists(self::LEGACY_HOST_TABLE)) {
            $legacyIdentity=Db::name(self::LEGACY_HOST_TABLE)->where('host_id',$hostId)->find();
            if (!empty($legacyIdentity['username']) && !empty($legacyIdentity['server_id']) && (int)$legacyIdentity['server_id'] !== (int)$server['id']) return ['status'=>400,'msg'=>'旧实例关联了其他宿主机，请核对原接口后同步'];
        }
        $link = $this->hostLink($hostId,$server);
        $endpoint = (new KanglehostApi($server))->provisioningEndpointId();
        $evidence = json_decode((string)($storedLink['raw_response'] ?? ''), true);
        $reservedEndpoint = $evidence['pending_create_endpoint'] ?? '';
        $replays = (int)($evidence['pending_create_replays'] ?? 0);
        if ($reservedEndpoint !== '' && ($endpoint === '' || $endpoint !== $reservedEndpoint)) {
            return ['status'=>400,'msg'=>'原宿主机接口地址已改变，请先核对原实例'];
        }
        $retry = false;
        if (!empty($link['remote_name']) || !empty($link['username'])) {
            $synced = $this->syncAccountLocked($params, false, true);
            if ($synced['status'] === 200) return ['status'=>200,'msg'=>'已确认原实例，未重复开通'];
            if (!empty($synced['uncertain'])) return ['status'=>400,'msg'=>$synced['msg']];
            // GET failure alone cannot distinguish a missing name from a database or protocol error.
            // The same host lock covers both reads and the same-name, creation-only replay.
            $retry = in_array($link['status'] ?? '', ['creating', 'create_failed', 'create_uncertain'], true)
                && (int)($link['server_id'] ?? 0) === (int)$server['id'] && $reservedEndpoint !== '' && $replays < 2
                && !empty($link['password']) && !empty($synced['lookup_empty']) && ProvisioningTerms::purchaseSnapshot($storedLink) !== null
                && $this->api($server, [])->confirmsAbsent($link['remote_name'] ?: $link['username']);
            if (!$retry) return ['status'=>400,'msg'=>'已有开通记录，未重新创建。请在原宿主机核对预留账号；确认缺号可按原账号、原密码及购买配置补开，再重试原实例'];
        }
        $purchased = ProvisioningTerms::purchaseSnapshot($storedLink);
        if ($purchased === null) return ['status'=>400,'msg'=>'缺少有效的原订单购买快照，请核对原订单'];
        $config = $this->normalizeProductConfig($purchased);
        if ($endpoint === '') return ['status'=>400,'msg'=>'请配置有效的 HTTPS 宿主机接口地址后再开通'];
        $name = $retry ? ($link['remote_name'] ?: $link['username']) : $this->newAccountName($hostId);
        if (!$this->validAccountName($name)) return ['status'=>400,'msg'=>'原开通失败记录的账号格式不符合 EasyPanel 2–16 位限制；请管理员先核对宿主机并修复失败关联，未重建账号'];
        // A fresh account must not overwrite an existing virtual host.
        if (!$retry) {
            $lookup = $this->api($server, $config)->info(['name'=>$name]);
            if (($lookup['status'] ?? 0) === 200) return ['status'=>400,'msg'=>'宿主机已有同名账号，已停止开通'];
            if (empty($lookup['lookup_empty']) || !empty($lookup['uncertain'])) {
                return ['status'=>400,'msg'=>'无法核实宿主机账号是否可用，已停止开通'];
            }
        }
        $password = $retry ? $link['password'] : bin2hex(random_bytes(12));
        $save = ['host_id'=>$hostId,'server_id'=>(int)$server['id'],'username'=>$name,'remote_name'=>$name,'password'=>aes_password_encode($password),'status'=>'creating','raw_response'=>json_encode(['pending_create_endpoint'=>$endpoint, 'pending_create_replays'=>$retry ? $replays + 1 : 0]),
            'config_options'=>$storedLink['config_options'],'panel_url'=>$this->panelUrl($server,[],$name),'update_time'=>time()];
        // A valid purchase snapshot requires an existing order binding.
        Db::name(self::HOST_TABLE)->where('host_id',$hostId)->update($save);
        $api = $this->api($server,$config);
        $result = $api->create(ProvisioningTerms::request($config,$name,$password));
        $sync = $this->syncAccountLocked($params, false, true);
        if ($sync['status'] === 200) return ['status'=>200,'msg'=>'虚拟主机开通成功，已核对宿主机实例'];
        if (!empty($sync['uncertain'])) return ['status'=>400,'msg'=>$sync['msg']];
        if ($result['status'] !== 200 && empty($result['uncertain'])) {
            Db::name(self::HOST_TABLE)->where('host_id',$hostId)->update(['status'=>'create_failed','sync_error'=>$result['msg'],'update_time'=>time()]);
            return ['status'=>400,'msg'=>'宿主机拒绝开通，请修正接口或配置后重试；重试将保留同一账号'];
        }
        Db::name(self::HOST_TABLE)->where('host_id',$hostId)->update(['status'=>'create_uncertain','sync_error'=>'开通结果待核对：'.($result['msg'] ?? '未确认'),'update_time'=>time()]);
        return ['status'=>400,'msg'=>'开通结果尚未确认，请同步此实例；系统已保留账号信息以避免重复开通'];
    }

    public function suspendAccount($params)
    {
        return $this->setRuntime($params, 1, 'Easypanel虚拟主机暂停成功');
    }

    public function unsuspendAccount($params)
    {
        return $this->setRuntime($params, 0, 'Easypanel虚拟主机解除暂停成功');
    }

    public function terminateAccount($params)
    {
        return $this->withHostLock($params, function () use ($params) {
            return $this->terminateLocked($params);
        });
    }

    /** No cycle switching. V10's renewal plugin supplies the instance's original
     * cycle and base price, then applies its own renew_amount and discount rules.
     * An absent method makes ModuleLogic reject the request before this fallback.
     */
    public function durationPrice($params)
    {
        return ['status'=>200, 'msg'=>'', 'data'=>[]];
    }

    public function renew($params)
    {
        // V10's renewal plugin separately lifts overdue suspensions. Manual/security suspensions must remain.
        return ['status'=>200,'msg'=>'Kangle虚拟主机续费成功'];
    }

    public function on($params)
    {
        return $this->setRuntime($params, 0, 'Kangle虚拟主机开启成功', true);
    }

    public function off($params)
    {
        return $this->setRuntime($params, 1, 'Kangle虚拟主机暂停成功', true);
    }

    public function status($params)
    {
        return $this->withHostLock($params, function() use ($params) { return $this->statusLocked($params); });
    }

    protected function statusLocked($params)
    {
        $hostId = (int)($params['host']['id'] ?? 0);
        $link = $this->hostLink($hostId, $params['server']);
        $target = $this->remoteTarget($link);
        if ($target['name'] === '') return ['status'=>400, 'msg'=>'未找到Kangle虚拟主机实例'];
        $config = $this->hostConfig($params, (int)($params['product']['id'] ?? 0));
        $api = $this->api($params['server'], $config);
        $result = $this->readRuntime($api, $target, $link);
        if ($result['status'] === 200 && !$this->isProvisionPending($link, json_decode((string)($link['raw_response'] ?? ''), true))) {
            try {
                $result['data']['domains'] = ['bound'=>$api->boundDomains($target['name'])];
            } catch (\Throwable $e) {
                // Optional domain queries must not fail a status check.
            }
        }
        return $result;
    }

    private function readRuntime($api, $target, $link)
    {
        $result = $api->info(['name'=>$target['name'], 'id'=>$target['id'], 'vhost_id'=>$target['vhost_id']]);
        if ($result['status'] !== 200) {
            return $result;
        }
        $info = EasyPanelState::account($result['data'] ?? [], $target['name']);
        if ($info === null) return ['status'=>400,'msg'=>'远端返回的实例身份或状态不完整'];
        $evidence = json_decode((string)($link['raw_response'] ?? ''), true);
        $remoteStatus = $this->isProvisionPending($link, $evidence)
            ? ['name'=>'开通待核实', 'class'=>'kh-status-warning']
            : EasyPanelState::label((int)($info['status'] ?? -1));
        return [
            'status' => 200,
            'msg' => '查询成功',
            'data' => array_merge($info, [
                'status_name' => $remoteStatus['name'],
                'status_class' => $remoteStatus['class'],
            ]),
        ];
    }

    public function resetPassword($params)
    {
        return $this->withHostLock($params, function() use ($params) { return $this->resetPasswordLocked($params); });
    }

    protected function resetPasswordLocked($params)
    {
        $hostId = (int)($params['host']['id'] ?? 0);
        $password = trim((string)($params['password'] ?? ''));
        if ($hostId <= 0 || !preg_match('/^[\x21-\x7e]{8,64}$/D',$password)) {
            return ['status' => 400, 'msg' => '请输入新的主机密码'];
        }

        $link = $this->hostLink($hostId, $params['server'] ?? []);
        if (empty($link)) {
            return ['status' => 400, 'msg' => '未找到Kangle虚拟主机实例'];
        }
        if (!empty($link['legacy'])) { $synced=$this->syncAccount($params); if($synced['status']!==200)return $synced; }
        $config = $this->hostConfig($params, (int)($params['product']['id'] ?? 0));
        $name = $link['remote_name'] ?: $link['username'];
        $result = $this->api($params['server'] ?? [], $config)->resetPassword([
            'name' => $name,
            'passwd' => $password,
        ]);
        if ($result['status'] !== 200) {
            return $result;
        }

        Db::name(self::HOST_TABLE)->where('host_id', $hostId)->update([
            'password' => aes_password_encode($password),
            'update_time' => time(),
        ]);
        return ['status' => 200, 'msg' => 'Kangle虚拟主机密码重置成功'];
    }

    public function crackPassword($params, $newPassword = '')
    {
        if (empty($params['password']) && $newPassword !== '') {
            $params['password'] = $newPassword;
        }
        return $this->resetPassword($params);
    }

    public function changePackage($params)
    {
        return $this->withHostLock($params, function() use ($params) { return $this->changePackageLocked($params); });
    }

    protected function changePackageLocked($params)
    {
        // Core configuration upgrades also run inside a transaction; schema migration is an admin step.
        $columns=array_column(Db::query('SHOW COLUMNS FROM `'.$this->fullTable(self::HOST_TABLE).'`'),'Field');
        if (array_diff(['config_history','sync_status','sync_error','last_sync_time','remote_name','config_options'],$columns)) return ['status'=>400,'msg'=>'请先由管理员完成模块升级再调整配置'];
        $hostId=(int)$params['host']['id'];
        $existing=Db::name(self::HOST_TABLE)->where('host_id',$hostId)->find();
        if (!empty($existing['server_id']) && (int)$existing['server_id'] !== (int)($params['server']['id'] ?? 0)) return ['status'=>400,'msg'=>'不支持通过商品升降级迁移宿主机，请选择原接口上的商品'];
        $link=$this->hostLink($hostId,$params['server'] ?? []);
        if(empty($link['remote_name']))return ['status'=>400,'msg'=>'未找到可更新的原实例'];
        $product=is_object($params['product'])?$params['product']->toArray():$params['product'];
        $copyCheck=\server\kanglehost\lib\CopyRepair::saleCheck((int)($product['id']??0));
        if ($copyCheck['status']!==200) return $copyCheck;
        $custom=$params['custom'] ?? [];
        unset($custom['customfield'],$custom['self_defined_field'],$custom['settle_qty']);
        $quote=PurchaseConfig::quote($this->productConfig((int)$product['id']),$product,$custom);
        if($quote['status']!==200)return $quote;
        $config=$quote['data']['config'];
        $config['buyer_terms_version'] = 1;
        if (array_key_exists('kh_plan',$params)) {
            $expected = $this->upgradeFingerprint($product['id'], $config, $quote['data']['cycle'], $quote['data']['price']);
            if (!is_string($params['kh_plan']) || $params['kh_plan'] !== $expected) {
                return ['status'=>400,'msg'=>'待执行的套餐内容已变更，请核对原订单和节点配置'];
            }
        }
        $synced=$this->syncAccountLocked($params,false);
        if($synced['status']!==200)return $synced;
        $api=$this->api($params['server'],$config);
        $request=ProvisioningTerms::request($config,$link['remote_name'],'');
        unset($request['passwd']);
        $result=$api->update($request);
        if($result['status']!==200)return $result;
        $infoResult=$api->info(['name'=>$link['remote_name']]);
        if($infoResult['status']!==200)return ['status'=>400,'msg'=>'配置提交后尚未核实，请同步后重试'];
        $info = EasyPanelState::account($infoResult['data'] ?? [], $link['remote_name']);
        if ($info === null)return ['status'=>400,'msg'=>'配置更新后实例身份或状态不匹配'];
        $issue = ProvisioningTerms::provisionIssue($config, $info);
        if ($issue !== '') return ['status'=>400,'msg'=>$issue];
        $row=Db::name(self::HOST_TABLE)->where('host_id',$hostId)->find();
        $history=json_decode((string)($row['config_history'] ?? ''),true) ?: [];
        $history[]=['time'=>time(),'order_id'=>(int)($params['order_id'] ?? 0),'previous'=>json_decode((string)$row['config_options'],true)];
        Db::name(self::HOST_TABLE)->where('host_id',$hostId)->update(['config_options'=>json_encode($config,JSON_UNESCAPED_UNICODE),'config_history'=>json_encode($history,JSON_UNESCAPED_UNICODE),'raw_response'=>json_encode(['runtime'=>$info],JSON_UNESCAPED_UNICODE),'update_time'=>time()]);
        return ['status'=>200,'msg'=>'宿主机配置已更新，原账号和历史配置已保留'];
    }

    /** Serialize native checkout, including its own unpaid-order replacement step. */
    public function localProxyInboundOrder($action, array $context, callable $nativeOrder)
    {
        if ($action !== 'product_upgrade/order') return $nativeOrder($context);
        $hostId = (int)($context['host_id'] ?? 0);
        $clientId = (int)($context['client_id'] ?? 0);
        if (!$clientId || !$hostId || $hostId !== (int)($context['params']['id'] ?? 0) ||
            !Db::name('host')->where('id',$hostId)->where('client_id',$clientId)->where('is_delete',0)->find()) {
            return ['status'=>400,'msg'=>'主机不可用'];
        }
        $key = substr('kh:order:'.hash('sha256',$this->fullTable(self::HOST_TABLE).':'.$hostId),0,64);
        $lock = Db::query('SELECT GET_LOCK(?, 0) AS acquired',[$key]);
        if (empty($lock[0]['acquired'])) return ['status'=>429,'msg'=>'变配订单正在处理，请稍后核对'];
        try {
            $ids = Db::name('upgrade')->where('host_id',$hostId)->where('client_id',$clientId)
                ->whereIn('status',['Unpaid','Pending'])->column('order_id');
            if ($ids && Db::name('order')->where('client_id',$clientId)->whereIn('id',$ids)
                ->whereIn('status',['Unpaid','Paid','WaitUpload','WaitReview','ReviewFail'])->find()) {
                return ['status'=>400,'msg'=>'已有变配订单，请先在订单中心核对原订单'];
            }
            return $nativeOrder($context);
        } finally {
            Db::query('SELECT RELEASE_LOCK(?)',[$key]);
        }
    }

    private function upgradeFingerprint($id, $cfg, $cycle, $price)
    {
        $terms = ProvisioningTerms::request($cfg, '', '');
        return hash('sha256', json_encode([(int)$id, $cycle, (int)round($price*100), $terms], JSON_THROW_ON_ERROR));
    }

    // V10 validates ownership, the configured product relation and the running task.
    // Return only the target tariff. The core calculates the remaining-term difference.
    private function upgradeOffer($params)
    {
        $host = $params['host'];
        $product = $params['target_product'];
        $server = $params['server'];
        $sid = (int)($server['id'] ?? 0);
        $id = (int)($product['id'] ?? 0);
        $blocked = ['status'=>400,'msg'=>'仅支持同一接口、相同预付周期的有效虚拟主机套餐'];
        if (!$sid || !$id || (int)$host['product_id'] === $id ||
            $host['status'] !== 'Active' || (int)$host['due_time'] <= time() ||
            $host['billing_cycle'] !== 'recurring_prepayment' || !empty($host['change_billing_cycle_id']) ||
            $product['pay_type'] !== 'recurring_prepayment' || $product['type'] !== 'server' ||
            (int)$product['rel_id'] !== $sid || (int)$host['server_id'] !== $sid ||
            ($server['module'] ?? '') !== 'kanglehost') return $blocked;
        $cycle = array_search((int)$host['billing_cycle_time'], array_column(PurchaseConfig::CYCLES, 1), true);
        if ($cycle === false) return $blocked;
        $code = array_keys(PurchaseConfig::CYCLES)[$cycle];
        $link = $this->hostLink((int)$host['id'], $server, false);
        $old = ProvisioningTerms::purchaseSnapshot($link);
        if (empty($link['remote_name']) || (int)($link['server_id'] ?? 0) !== $sid ||
            empty($old['web_quota']) || !empty($old['product_type']) || !empty($old['open_type']) ||
            !Db::name(self::PRODUCT_TABLE)->where('product_id',$id)->find()) return $blocked;
        $cfg = $this->productConfig($id);
        if ($cfg['product_type'] || $cfg['open_type'] || !$cfg['web_quota'] ||
            $cfg['db_quota'] !== (int)($old['db_quota'] ?? -1) ||
            $cfg['default_dir'] !== ($old['default_dir'] ?? 'wwwroot')) return $blocked;
        // Self-service changes may adjust web space only. Keep other entitlements intact.
        foreach (ProvisioningTerms::PROVISION_FIELDS + ProvisioningTerms::FEATURE_FIELDS as $field => $unused) {
            if ($field !== 'web_quota' && (string)$cfg[$field] !== (string)$old[$field]) return $blocked;
        }
        foreach (['php_version','custom_control','web_ip'] as $field) {
            if ((string)$cfg[$field] !== (string)($old[$field] ?? '')) return $blocked;
        }
        $options = ['cycle'=>$code];
        $res = $this->quoteSale(['product'=>$product,'custom'=>$options], $cfg);
        if ($res['status'] !== 200) return $res;
        $options['kh_plan'] = $this->upgradeFingerprint($id, $cfg, $code, $res['data']['price']);
        $res['data']['config_options'] = $options;
        return $res;
    }

    public function productUpgradeTargetAvailable($params)
    {
        return $this->upgradeOffer($params);
    }

    public function productUpgradeConfig($params)
    {
        return $this->upgradeOffer($params);
    }

    public function productUpgradePrice($params)
    {
        return $this->upgradeOffer($params);
    }

    public function changeProduct($params)
    {
        // Native product orders append transition metadata, not purchase options.
        if (isset($params['custom']['kh_plan'])) {
            $params['kh_plan'] = $params['custom']['kh_plan'];
            unset($params['custom']['kh_plan']);
        }
        unset($params['custom']['old_product_id'], $params['custom']['host_billing_cycle']);
        return $this->changePackage($params);
    }

    public function cartCalculatePrice($params)
    {
        return $this->quoteSale($params);
    }

    private function quoteSale($params, $cfg = null)
    {
        try { $this->requireSchema(); }
        catch (\RuntimeException $e) { return ['status'=>400,'msg'=>'商品暂不可购买，请联系管理员完成模块升级']; }
        $product = (array)(is_object($params['product']) ? $params['product']->toArray() : $params['product']);
        $copyCheck=\server\kanglehost\lib\CopyRepair::saleCheck((int)($product['id']??0));
        if ($copyCheck['status']!==200) return $copyCheck;
        $custom=$params['custom'] ?? [];
        unset($custom['customfield'],$custom['self_defined_field'],$custom['settle_qty']);
        $quote = PurchaseConfig::quote($cfg ?? $this->productConfig((int)$product['id']), $product, $custom);
        if ($quote['status'] !== 200) return $quote;
        $data = $quote['data'];
        $summary = $this->productSummary($data['config']);
        $preview = array_map(function($item) use ($data) { return $item + ['price'=>$data['option_prices'][$item['name']] ?? 0]; }, $summary);
        $preview[] = ['name'=>'基础套餐','value'=>$data['billing_cycle'],'price'=>$data['base_price']];
        return ['status'=>200,'msg'=>'价格计算成功','data'=>[
            'price'=>$data['price'], 'renew_price'=>$data['price'], 'base_price'=>$data['price'],
            'billing_cycle'=>$data['billing_cycle'], 'duration'=>$data['duration'],
            'description'=>($product['name'] ?? '虚拟主机')."\n".$this->summaryText($summary),
            'preview'=>$preview, 'order_item'=>[],
        ]];
    }

    public function clientProductConfigOption($params)
    {
        $sale = \server\kanglehost\lib\CopyRepair::saleCheck((int)$params['product']['id']);
        if ($sale['status'] !== 200) return '<p role="status">'.htmlspecialchars($sale['msg'], ENT_QUOTES, 'UTF-8').'</p>';
        $product = is_object($params['product']) ? $params['product']->toArray() : $params['product'];
        $config = $this->productConfig((int)$product['id']);
        $offerError = PurchaseConfig::cdnStorageOfferError($config);
        if ($offerError !== '') return '<p role="status">该 CDN 商品配置待修正，暂不可购买。</p>';
        $pay = $config['sale_pay_type'];
        $cycles = in_array($pay,['free','onetime'],true)
            ? [['code'=>$pay,'name'=>$pay==='free'?'免费':'一次性','price'=>$pay==='free'?0:$product['price']]]
            : $this->activeSaleCycles($config, (float)$product['price']);
        return KanglehostOrderUi::purchase(['product'=>$product,'config'=>$config,'cycles'=>$cycles,'summary'=>$this->productSummary($config)]);
    }

    public function hostList($params)
    {
        $theme = configuration('clientarea_theme');
        $template = "template/clientarea/pc/{$theme}/product_list.html";
        if (!file_exists(__DIR__ . '/' . $template)) {
            $template = 'template/clientarea/pc/default/product_list.html';
        }

        return ['template' => $template];
    }

    public function afterSettle($params)
    {
        $hostId = (int)($params['host_id'] ?? $params['host']['id'] ?? 0);
        if (!$hostId || empty($params['product'])) return;
        // Core invokes this inside the order transaction: never run CREATE/ALTER here.
        $this->requireSchema();
        $existing = Db::name(self::HOST_TABLE)->where('host_id',$hostId)->find();
        // Settlement retries must never reinterpret an already purchased or provisioned instance.
        if (!empty($existing['config_options']) || !empty($existing['remote_name']) || !empty($existing['username'])) return;
        $product = is_object($params['product']) ? $params['product']->toArray() : $params['product'];
        $copyCheck=\server\kanglehost\lib\CopyRepair::saleCheck((int)($product['id']??0));
        if ($copyCheck['status']!==200) throw new \RuntimeException($copyCheck['msg']);
        $custom = $params['custom'] ?? [];
        unset($custom['customfield'],$custom['self_defined_field'],$custom['settle_qty']); // V10 injects these after the order has been validated.
        $quote = PurchaseConfig::quote($this->productConfig((int)$product['id']),$product,$custom);
        if ($quote['status'] !== 200) throw new \RuntimeException($quote['msg']);
        // A single conditional upsert makes concurrent settlement callbacks idempotent.
        // The first persisted purchase wins; existing identities/snapshots are immutable here.
        $config = $quote['data']['config'];
        $config['buyer_terms_version'] = 1;
        $snapshot=json_encode($config,JSON_UNESCAPED_UNICODE);
        Db::execute('INSERT INTO `'.$this->fullTable(self::HOST_TABLE).'` (host_id,config_options,status,create_time,update_time) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE config_options=IF(COALESCE(config_options,\'\')=\'\' AND COALESCE(remote_name,\'\')=\'\' AND COALESCE(username,\'\')=\'\',VALUES(config_options),config_options)',[$hostId,$snapshot,'pending',time(),time()]);
    }

    public function serverConfigOption($params)
    {
        $productId = (int)($params['product']['id'] ?? 0);
        try { $report = $this->schemaStatus(); }
        catch (\server\kanglehost\lib\SchemaException $e) { $report = ['ready'=>false,'missing'=>[],'conflicts'=>[],'error'=>$e->getMessage(),'version'=>$this->metaData()['version']]; }
        $schemaUi = \server\kanglehost\lib\SchemaUi::render($productId, $report);
        try { $baseReady=$this->schema(false,false)->inspect()['ready']; }
        catch (\Throwable $ignored) { $baseReady=false; }
        if (!$baseReady) return $schemaUi;
        $copyUi = $report['ready'] ? \server\kanglehost\lib\CopyRepairUi::render($productId) : '';
        $config = $this->productConfig($productId);
        if (empty($config['cycle_options']) && !empty($params['product']['pay_type'])) {
            $config['sale_pay_type'] = $params['product']['pay_type'];
        }
        return $schemaUi.$copyUi.$this->renderProductConfig($productId, $config);
    }

    public function clientArea($params)
    {
        try {
            // Keep the client view independent of the remote panel. A panel timeout must not
            // leave the whole product detail page blank.
            return $this->renderClientArea($this->areaVars($params, false));
        } catch (\Throwable $e) {
            return '<div class="kanglehost-client-detail"><div class="kanglehost-client-empty">虚拟主机详情暂时不可用，请稍后刷新页面。</div></div>';
        }
    }

    public function adminArea($params)
    {
        $vars = $this->areaVars($params, true);
        $link = $vars['link'] ?? [];
        $status = !empty($vars['provision_pending']) ? '开通待核实'
            : ($vars['has_realtime_info'] ? EasyPanelState::label((int)$vars['info']['status'])['name'] : $this->hostStatusName((string)($link['status'] ?? '')));
        // Never label cached runtime or product defaults as a fresh panel observation.
        $live = !empty($vars['panel_live']) && empty($vars['provision_pending']);
        $quotas = [];
        if ($live) {
            foreach (['web_quota','db_quota','domain'] as $field) {
                $value = $vars['observed'][$field] ?? null;
                if (ProvisioningTerms::isProtocolInteger($value)) $quotas[$field] = $value;
            }
        }
        // Only pass fields actually rendered. Never assign the server, panel response or credentials.
        $fields = ['username','remote_id','sync_status','last_sync_time'];
        $public = array_intersect_key($link, array_flip($fields));
        $public['panel_url'] = !empty($link['panel_url']) ? $this->checkedPanelUrl($params['server'] ?? [], $link) : '';
        if (!$link) $public = [];
        return ['template'=>'template/admin/host_detail.html', 'vars'=>[
            'host_id'=>(int)($params['host']['id'] ?? 0),
            'login_username'=>$vars['login_username'] ?? '',
            'link'=>$public,
            'info'=>$quotas,
            'panel_live'=>$live,
            'admin_spec_groups'=>$this->adminSpecGroups($link['config_options'] ?? ''),
            'runtime_status_name'=>$status,
            'can_access'=>!empty($public['panel_url']) && empty($vars['provision_pending']) && ($link['status'] ?? '') === 'active'
                && ($params['host']['status'] ?? '') === 'Active' && lib\AdminRequestGuard::canAccessHost(),
        ]];
    }

    public function adminPanelCredentials($hostId)
    {
        if (!lib\AdminRequestGuard::canAccessHost()) return [];
        $host = \app\common\model\HostModel::find($hostId);
        if (!$host || $host['is_delete'] || $host['is_sub'] || $host['status'] !== 'Active'
            || (int)$host['client_id'] <= 0 || $host->getModule() !== 'kanglehost') return [];
        $limits = hook('plugin_check_client_limit', ['client_id'=>(int)$host['client_id']]);
        if (!is_array($limits)) return [];
        foreach ($limits as $limit) {
            if (!is_array($limit) || (int)($limit['status'] ?? 0) !== 200) return [];
        }
        $server = $host->getModuleParams()['server'] ?? [];
        if (empty($server['id']) || (int)$server['id'] !== (int)$host['server_id']) return [];
        $link = $this->hostLink($hostId, $server);
        if (($link['status'] ?? '') !== 'active' || empty($link['password']) || (int)($link['server_id'] ?? 0) !== (int)$server['id']
            || $this->isProvisionPending($link, json_decode($link['raw_response'] ?? '', true))) return [];
        $url = $this->checkedPanelUrl($server, $link);
        $name = trim((string)(!empty($link['remote_name']) ? $link['remote_name'] : ($link['username'] ?? '')));
        if ($url === '' || $name === '') return [];
        return ['username'=>$name, 'url'=>$url, 'password'=>$link['password']];
    }

    protected function adminSpecGroups($snapshot)
    {
        // Display only recorded business fields; do not merge current sale defaults.
        $config = is_string($snapshot) ? json_decode($snapshot, true, 32) : null;
        if (!is_array($config)) return [];
        $groups = [];
        $definitions = [
            '基础配置' => [
                'open_type' => ['开通方式', [0=>'自定义配置', 1=>'宿主机套餐', 2=>'弹性配置']],
                'product_type' => ['服务类型', [0=>'虚拟主机', 1=>'CDN']],
                'remote_product_id' => ['宿主机套餐 ID', 'text'],
                'default_dir' => ['默认目录', 'text'],
            ],
            '资源额度' => [
                'web_quota'=>['网页空间',' MB'], 'db_quota'=>['数据库空间',' MB'],
                'traffic'=>['月流量',' GB',0], 'domain_limit'=>['域名绑定数',' 个',-1],
                'subdir_limit'=>['子目录数',' 个',0], 'bandwidth_limit'=>['带宽上限',' KB/s',0],
                'max_connect'=>['连接数上限',' 个',0],
            ],
            '功能设置' => [
                'bind_subdir'=>['绑定子目录','bool'], 'ftp_enable'=>['FTP','bool'],
                'custom_control'=>['自定义控制','bool'], 'ssl'=>['SSL','bool'],
                'rewrite'=>['伪静态','bool'], 'ssi'=>['SSI','bool'],
                'log_separate'=>['独立日志','bool'], 'log_analysis'=>['日志分析','bool'],
            ],
        ];
        foreach ($definitions as $title => $fields) {
            $rows = [];
            foreach ($fields as $key => $definition) {
                if (!array_key_exists($key, $config)) continue;
                $value = $config[$key];
                if (!is_scalar($value) || $value === '') continue;
                $format = $definition[1];
                if ($format === 'text') {
                    $text = (string)$value;
                } elseif ($format === 'bool') {
                    if (!in_array($value, [0,1,'0','1',false,true], true)) continue;
                    $text = !empty($value) ? '已开启' : '未开启';
                } else {
                    if (!preg_match('/^-?\d{1,10}$/D', (string)$value)) continue;
                    $number = (int)$value;
                    if (is_array($format)) {
                        if (!array_key_exists($number, $format)) continue;
                        $text = $format[$number];
                    } elseif (isset($definition[2]) && $number === $definition[2]) {
                        $text = '不限';
                    } else {
                        if ($number < 0) continue;
                        $text = (string)$number . $format;
                    }
                }
                $rows[] = ['label'=>$definition[0], 'value'=>$text];
            }
            if ($rows) $groups[] = ['title'=>$title, 'rows'=>$rows];
        }
        return $groups;
    }

    public function saveProductConfig($productId, $customfield)
    {
        $data = $customfield['kanglehost'] ?? [];
        if (empty($data) || !is_array($data)) {
            return;
        }
        $product = \app\common\model\ProductModel::find((int)$productId);
        if (!$product || $product->getModule() !== 'kanglehost') throw new \InvalidArgumentException('商品模块不匹配');
        // Structure upgrades belong to the native module lifecycle. Running DDL
        // from a product-edit hook can implicitly commit its caller's transaction.
        $this->requireSchema();
        $allowed = array_fill_keys(array_keys($this->productConfig(0)),true);
        foreach (array_keys(PurchaseConfig::CYCLES) as $cycle) { $allowed['cycle_'.$cycle.'_enabled']=true; $allowed['cycle_'.$cycle.'_price']=true; }
        // Legacy editors may submit retired fields. Only known settings can reach storage.
        $data = array_intersect_key($data, $allowed);
        if (isset($data['option_limits']) && is_array($data['option_limits'])) {
            $options = $data['option_limits'];
            $data['option_limits'] = array_intersect_key($options, PurchaseConfig::FIELDS);
            if ($options && !$data['option_limits']) unset($data['option_limits']);
        }
        if (!$data) return;
        if (array_key_exists('web_ip', $data)) {
            if (!is_string($data['web_ip'])) throw new \InvalidArgumentException('共享解析 IP 格式错误');
            $data['web_ip'] = trim($data['web_ip']);
            if ($data['web_ip'] !== '' && !filter_var($data['web_ip'], FILTER_VALIDATE_IP)) {
                throw new \InvalidArgumentException('共享解析 IP 请填写单个 IPv4 或 IPv6 地址');
            }
        }
        // Retained clients may still post this field. Payment type belongs to
        // the native product editor; a module form cannot override it afterward.
        unset($data['sale_pay_type']);
        $save = $this->normalizeProductConfig(array_merge(
            $this->productConfig((int)$productId),
            $data,
            ['sale_pay_type'=>(string)$product['pay_type']]
        ));
        if ((int)$save['open_type'] !== 1 && (int)$save['product_type'] === 1) $save['bind_subdir'] = 1;
        $enabledOptions=[];
        foreach ((array)$save['option_limits'] as $field=>$rule) {
            if (!array_key_exists($field,PurchaseConfig::FIELDS)) throw new \InvalidArgumentException('选配字段无效');
            if ((int)$save['open_type'] !== 1 && !empty($rule['enabled'])) $enabledOptions[$field] = $rule['max'] ?? '';
        }
        $pay=$save['sale_pay_type'];
        $cycles=in_array($pay,['free','onetime'],true)?[['code'=>$pay]]:$this->activeSaleCycles($save);
        if (!$cycles) throw new \InvalidArgumentException('请至少开放一个销售周期');
        foreach($cycles as $cycle){
            $q=PurchaseConfig::quote($save,['price'=>Db::name('product')->where('id',$productId)->value('price') ?? 0,'pay_type'=>$pay],['cycle'=>$cycle['code'],'kanglehost'=>$enabledOptions]);
            if($q['status']!==200) throw new \InvalidArgumentException($q['msg']);
        }
        unset($save['id'],$save['create_time']);
        $save['option_limits'] = json_encode($save['option_limits'], JSON_UNESCAPED_UNICODE);
        $save['product_id'] = (int)$productId;
        $save['update_time'] = time();

        Db::transaction(function () use ($productId, $save) {
            $native = \app\common\model\ProductModel::where('id',(int)$productId)->lock(true)->find();
            if (!$native || (string)$native['pay_type'] !== $save['sale_pay_type']) {
                throw new \InvalidArgumentException('原生付款类型已变化，请重新读取商品后保存');
            }
            $exist = Db::name(self::PRODUCT_TABLE)->where('product_id', (int)$productId)->find();
            if ($exist) {
                Db::name(self::PRODUCT_TABLE)->where('product_id', (int)$productId)->update($save);
            } else {
                $save['create_time'] = time();
                Db::name(self::PRODUCT_TABLE)->insert($save);
            }
            $this->syncNativeProductPricing((int)$productId, $save);
        });
    }

    public function deleteProductConfig($productId)
    {
        if (!$this->tableExists(self::PRODUCT_TABLE)) {
            return;
        }
        Db::name(self::PRODUCT_TABLE)->where('product_id', (int)$productId)->delete();
    }

    public function copyProductConfig($sourceProductId, $targetProductId)
    {
        $source = \app\common\model\ProductModel::find((int)$sourceProductId);
        if (!$source || $source->getModule() !== 'kanglehost') {
            return false;
        }
        // A copied Kangle product is already committed by Core. Missing module
        // storage must be reported to the hook so that the target is hidden.
        $this->requireCopySchema();

        return Db::transaction(function () use ($sourceProductId, $targetProductId) {
            // Native product copies commit before this global hook. Serialize retries on that target.
            $target = \app\common\model\ProductModel::where('id', (int)$targetProductId)->lock(true)->find();
            if (!$target || $target->getModule() !== 'kanglehost') {
                return false;
            }
            $existing = Db::name(self::PRODUCT_TABLE)->where('product_id', (int)$targetProductId)->find();
            if ($existing) {
                return false;
            }

            // Unconfigured products already get defaults at read time. Copy only saved module settings.
            $config = Db::name(self::PRODUCT_TABLE)->where('product_id', (int)$sourceProductId)->find();
            if (!$config) {
                return true;
            }
            unset($config['id']);
            $config['product_id'] = (int)$targetProductId;
            $config['create_time'] = $config['update_time'] = time();
            Db::name(self::PRODUCT_TABLE)->insert($config);
            return true;
        });
    }

    public function deleteHostLink($hostId)
    {
        if (!$this->tableExists(self::HOST_TABLE)) {
            return;
        }
        Db::name(self::HOST_TABLE)->where('host_id', (int)$hostId)->delete();
    }

    private function remoteTarget($link)
    {
        $name = ($link['remote_name'] ?? '') ?: ($link['username'] ?? '');
        return [
            'name'=>$name, 'hostname'=>$name, 'username'=>$link['username'] ?? $name,
            'domain'=>$link['domain'] ?? '', 'id'=>$link['remote_id'] ?? '',
            'vhost_id'=>$link['remote_id'] ?? '',
        ];
    }

    private function terminateLocked($params)
    {
        $this->requireSchema();
        $hostId = (int)$params['host']['id'];
        $server = $params['server'];
        $link = $this->hostLink($hostId, $server);
        $success = ['status'=>200, 'msg'=>'Easypanel虚拟主机删除成功'];
        if (!$link) {
            $terminated = Db::name(self::HOST_TABLE)->where('host_id', $hostId)
                ->where('server_id', (int)$server['id'])->where('status', 'deleted')->find();
            return $terminated ? $success : ['status'=>400, 'msg'=>'未找到Easypanel虚拟主机实例'];
        }
        $target = $this->remoteTarget($link);
        if ($target['name'] === '') return ['status'=>400, 'msg'=>'尚未关联宿主机账号'];
        $config = $this->hostConfig($params, (int)$params['product']['id']);
        $result = $this->api($server, $config)->delete($target);
        if ($result['status'] !== 200) return $result;

        // A terminal marker also hides any older imported mapping after termination.
        $save = [
            'host_id'=>$hostId, 'server_id'=>(int)$server['id'], 'username'=>$target['username'],
            'remote_name'=>$target['name'], 'remote_id'=>(string)$target['id'],
            'password'=>'', 'panel_url'=>'', 'raw_response'=>'', 'status'=>'deleted',
            'sync_status'=>'terminated', 'sync_error'=>'', 'last_sync_time'=>time(), 'update_time'=>time(),
        ];
        if (Db::name(self::HOST_TABLE)->where('host_id', $hostId)->find()) {
            Db::name(self::HOST_TABLE)->where('host_id', $hostId)->update($save);
        } else {
            Db::name(self::HOST_TABLE)->insert($save + ['create_time'=>time()]);
        }
        return $success;
    }

    // V10 owns billing suspension. Customer on/off additionally requires an active product.
    private function setRuntime($params, $targetStatus, $message, $customer = false)
    {
        return $this->withHostLock($params, function () use ($params, $targetStatus, $message, $customer) {
            if ($customer && ($params['host']['status'] ?? '') !== 'Active') {
                return ['status'=>400, 'msg'=>'当前产品状态不允许此操作'];
            }
            $hostId = (int)$params['host']['id'];
            $link = $this->hostLink($hostId, $params['server']);
            $target = $this->remoteTarget($link);
            if ($target['name'] === '') return ['status'=>400, 'msg'=>'未找到Kangle虚拟主机实例'];
            $config = $this->hostConfig($params, (int)$params['product']['id']);
            $api = $this->api($params['server'], $config);
            if ($customer) {
                $current = $this->readRuntime($api, $target, $link);
                if ($current['status'] !== 200) return $current;
                if (in_array((int)$current['data']['status'], [2,3], true)) {
                    return ['status'=>400, 'msg'=>'主机状态为“'.$current['data']['status_name'].'”，请先处理资源超限后再操作'];
                }
            }
            $result = $targetStatus === 0 ? $api->unsuspend($target) : $api->suspend($target);
            if ($result['status'] !== 200) return $result;

            // update_vh acknowledges the request. Only getvh confirms the actual state.
            $reply = $api->info(['name'=>$target['name']]);
            $actual = EasyPanelState::account($reply['data'] ?? [], $target['name']);
            if ($reply['status'] !== 200 || $actual === null || (int)$actual['status'] !== $targetStatus) {
                return ['status'=>400, 'msg'=>'宿主机尚未确认目标状态，请同步实例后重试'];
            }
            $cached = json_decode((string)($link['raw_response'] ?? ''), true);
            $cached = is_array($cached) ? $cached : [];
            $cached['runtime'] = $actual;
            $save = ['raw_response'=>json_encode($cached, JSON_UNESCAPED_UNICODE), 'update_time'=>time()];
            if (!$this->isProvisionPending($link, $cached)) {
                $save['status'] = $targetStatus === 0 ? 'active' : 'suspended';
            }
            Db::name(self::HOST_TABLE)->where('host_id', $hostId)->update($save);
            return ['status'=>200, 'msg'=>$message];
        });
    }

    protected function hostConfig($params, $productId)
    {
        $hostId = (int)($params['host']['id'] ?? $params['host_id'] ?? 0);
        if ($hostId > 0 && $this->tableExists(self::HOST_TABLE)) {
            $stored = Db::name(self::HOST_TABLE)->where('host_id',$hostId)->value('config_options');
            $snapshot = json_decode((string)$stored, true);
            if (is_array($snapshot) && $snapshot) return $this->normalizeProductConfig($snapshot);
        }
        return $this->productConfig($productId);
    }

    protected function validatedPurchaseConfig($config, $custom)
    {
        return PurchaseConfig::quote($config, ['price'=>0,'pay_type'=>$config['sale_pay_type']], $custom);
    }

    protected function normalizeProductConfig($config)
    {
        $config = array_merge($this->productConfig(0), is_array($config) ? $config : []);
        foreach (['remote_product_id', 'default_dir',
            'api_create_path', 'api_suspend_path', 'api_unsuspend_path', 'api_delete_path',
            'api_info_path', 'success_keywords'] as $field) {
            $config[$field] = trim((string)($config[$field] ?? ''));
        }
        foreach (['web_quota', 'db_quota', 'traffic', 'subdir_limit', 'bandwidth_limit', 'max_connect'] as $field) {
            $config[$field] = max(0, (int)($config[$field] ?? 0));
        }
        $config['open_type'] = min(2, max(0, (int)($config['open_type'] ?? 0)));
        $config['product_type'] = min(1, max(0, (int)($config['product_type'] ?? 0)));
        $config['domain_limit'] = (int)($config['domain_limit'] ?? 10);
        foreach (['bind_subdir', 'ftp_enable', 'custom_control', 'log_separate', 'log_analysis', 'ssi', 'rewrite', 'ssl'] as $field) {
            $config[$field] = !empty($config[$field]) ? 1 : 0;
        }
        $config['api_method'] = strtoupper((string)($config['api_method'] ?? 'POST')) === 'GET' ? 'GET' : 'POST';
        $payTypes = ['free', 'onetime', 'recurring_prepayment', 'recurring_postpaid'];
        $config['sale_pay_type'] = in_array(($config['sale_pay_type'] ?? ''), $payTypes, true)
            ? $config['sale_pay_type']
            : 'recurring_prepayment';
        $config['cycle_options'] = json_encode($this->saleCycles($config), JSON_UNESCAPED_UNICODE);
        $limits = $config['option_limits'] ?? [];
        if (is_string($limits)) $limits = json_decode($limits, true) ?: [];
        $config['option_limits'] = is_array($limits) ? $limits : [];
        foreach (['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'] as $cycleCode) {
            unset($config['cycle_' . $cycleCode . '_enabled'], $config['cycle_' . $cycleCode . '_price']);
        }
        if ($config['default_dir'] === '') {
            $config['default_dir'] = 'wwwroot';
        }
        if ($config['success_keywords'] === '') {
            $config['success_keywords'] = 'success,ok,200';
        }
        return $config;
    }

    protected function saleCycles($config, $fallbackPrice = 0)
    {
        $definitions = [
            ['code' => 'monthly', 'name' => '月付'],
            ['code' => 'quarterly', 'name' => '季付'],
            ['code' => 'semiannually', 'name' => '半年付'],
            ['code' => 'annually', 'name' => '年付'],
            ['code' => 'biennially', 'name' => '两年付'],
            ['code' => 'triennially', 'name' => '三年付'],
        ];
        $stored = $config['cycle_options'] ?? [];
        if (is_string($stored)) {
            $stored = json_decode($stored, true) ?: [];
        }
        $storedByCode = [];
        foreach ((array)$stored as $item) {
            if (!empty($item['code'])) {
                $storedByCode[$item['code']] = $item;
            }
        }
        $cycles = [];
        foreach ($definitions as $definition) {
            $code = $definition['code'];
            $storedItem = $storedByCode[$code] ?? [];
            $enabledKey = 'cycle_' . $code . '_enabled';
            $priceKey = 'cycle_' . $code . '_price';
            $enabled = array_key_exists($enabledKey, (array)$config)
                ? !empty($config[$enabledKey])
                : (!empty($storedItem['enabled']) || ($code === 'monthly' && empty($storedByCode)));
            $price = array_key_exists($priceKey, (array)$config)
                ? (float)$config[$priceKey]
                : (float)($storedItem['price'] ?? ($code === 'monthly' ? $fallbackPrice : 0));
            $cycles[] = [
                'code' => $code,
                'name' => $definition['name'],
                'enabled' => $enabled ? 1 : 0,
                'price' => max(0, $price),
            ];
        }
        return $cycles;
    }

    protected function activeSaleCycles($config, $fallbackPrice = 0)
    {
        return array_values(array_filter($this->saleCycles($config, $fallbackPrice), function ($cycle) {
            return !empty($cycle['enabled']);
        }));
    }

    protected function saleCycle($config, $code, $fallbackPrice = 0)
    {
        $active = $this->activeSaleCycles($config, $fallbackPrice);
        foreach ($active as $cycle) {
            if ($cycle['code'] === $code) {
                return $cycle;
            }
        }
        return $active[0] ?? ['code' => 'monthly', 'name' => '月付', 'enabled' => 1, 'price' => (float)$fallbackPrice];
    }

    protected function syncNativeProductPricing($productId, $config)
    {
        $product = \app\common\model\ProductModel::find($productId);
        if (empty($product)) {
            return;
        }
        $payType = (string)$product['pay_type'];
        $cycle = $this->saleCycle($config, 'monthly', (float)($product['price'] ?? 0));
        $cycleData = $this->cycleData($cycle['code'], $payType);
        // Core already persisted the payment type. Only publish the module's
        // price/cycle summary through the same interface as the default module.
        $price = in_array($payType,['free','onetime'],true) ? null : $cycle['price'];
        (new \app\common\model\ProductModel())->setPriceCycle($product, $price, $cycleData['name']);
        idcsmart_cache('product:list', null);
    }

    protected function productConfig($productId)
    {
        $default = [
            'web_ip' => '',
            'php_version' => '',
            'open_type' => 0,
            'remote_product_id' => '',
            'product_type' => 0,
            'default_dir' => 'wwwroot',
            'web_quota' => 200,
            'db_quota' => 50,
            'traffic' => 1024,
            'domain_limit' => 10,
            'subdir_limit' => 0,
            'bind_subdir' => 1,
            'ftp_enable' => 1,
            'bandwidth_limit' => 0,
            'max_connect' => 0,
            'option_limits' => [],
            'custom_control' => 1,
            'log_separate' => 1,
            'log_analysis' => 1,
            'ssi' => 1,
            'rewrite' => 1,
            'ssl' => 1,
            'api_create_path' => '/api/index.php',
            'api_suspend_path' => '/api/index.php',
            'api_unsuspend_path' => '/api/index.php',
            'api_delete_path' => '/api/index.php',
            'api_info_path' => '/api/index.php',
            'api_method' => 'POST',
            'success_keywords' => 'success,ok,200',
            'sale_pay_type' => 'recurring_prepayment',
            'cycle_options' => '',
        ];
        if ($productId <= 0) {
            return $default;
        }
        if (!$this->tableExists(self::PRODUCT_TABLE)) {
            return $default;
        }
        $config = Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->find();
        $merged = array_merge($default, $config ?: []);
        $product = Db::name('product')->where('id',$productId)->find() ?: [];
        $merged['sale_pay_type'] = $product['pay_type'] ?? $merged['sale_pay_type'];
        if (empty($merged['cycle_options'])) {
            $merged['cycle_options'] = json_encode($this->saleCycles($merged,(float)($product['price'] ?? 0)));
        }
        return $this->normalizeProductConfig($merged);
    }

    protected function renderProductConfig($productId, $config)
    {
        $specFields = [
            ['web_quota', '网页空间', 'number', '单位：MB'],
            ['db_quota', '数据库大小', 'number', '单位：MB，输入 0 为不开通'],
            ['subdir_limit', '子目录数', 'number', '输入 0 为不限制；对应接口字段 max_subdir'],
            ['traffic', '月流量限制', 'number', '单位：GB，输入 0 为不限制'],
            ['domain_limit', '域名绑定数', 'number', '输入 -1 为不限制；对应接口字段 domain'],
            ['bandwidth_limit', '限制带宽', 'number', '单位：KB/s，输入 0 为不限制；对应接口字段 speed_limit'],
            ['max_connect', '最大连接数', 'number', '输入 0 为不限制'],
        ];
        $switches = [
            ['bind_subdir', '是否允许绑定子目录'],
            ['ftp_enable', '是否开启FTP功能'],
            ['custom_control', '是否启用自定义控制'],
            ['log_separate', '是否开启日志独立'],
            ['log_analysis', '是否开启日志分析'],
            ['ssi', '是否开启ssi支持'],
            ['rewrite', '是否开启伪静态'],
            ['ssl', '是否开启SSL'],
        ];
        $html = '<div class="kanglehost-config-panel">';
        $html .= '<style>.kanglehost-config-panel{max-width:1120px;margin:24px;padding:24px;background:#fff;border:1px solid #e7e7e7;border-radius:4px;box-shadow:0 1px 2px rgba(0,0,0,.04);color:#1f2329}.kanglehost-config-panel h3{margin:0 0 18px;font-size:18px;font-weight:600}.kanglehost-config-panel h4{margin:26px 0 16px;padding-top:18px;border-top:1px solid #e7e7e7;font-size:16px;font-weight:600}.kanglehost-note{margin:0 0 18px;padding:10px 12px;background:#f2f7ff;border:1px solid #d8e8ff;border-radius:4px;color:#4e5969;font-size:13px;line-height:20px}.kanglehost-grid{display:grid;grid-template-columns:repeat(2,minmax(260px,1fr));gap:18px 24px}.kanglehost-field label{display:block;margin-bottom:6px;color:#4e5969;font-size:13px;line-height:20px}.kanglehost-field input,.kanglehost-field select{width:100%;height:32px;padding:0 11px;border:1px solid #dcdfe6;border-radius:3px;background:#fff;box-sizing:border-box;color:#1f2329;outline:none}.kanglehost-field input:focus,.kanglehost-field select:focus{border-color:#0052d9}.kanglehost-tip{margin-top:5px;color:#86909c;font-size:12px;line-height:18px}.kanglehost-cycle-list{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-top:14px}.kanglehost-cycle{display:grid;grid-template-columns:auto 1fr;gap:8px;align-items:center;padding:12px;border:1px solid #e7e7e7;border-radius:4px}.kanglehost-cycle input[type=checkbox]{width:14px;height:14px}.kanglehost-cycle label{margin:0;font-size:13px}.kanglehost-cycle input[type=number]{grid-column:1 / -1}.kanglehost-advanced{margin-top:24px}.kanglehost-advanced summary{cursor:pointer;color:#0052d9;font-size:14px}.kanglehost-actions{display:flex;align-items:center;gap:12px;margin-top:24px}.kanglehost-save{min-width:92px;height:32px;padding:0 16px;border:1px solid #0052d9;border-radius:3px;background:#0052d9;color:#fff;cursor:pointer}.kanglehost-save:disabled{border-color:#a6c8ff;background:#a6c8ff;cursor:not-allowed}.kanglehost-msg{color:#4e5969;font-size:13px}@media(max-width:960px){.kanglehost-config-panel{margin:16px}.kanglehost-grid{grid-template-columns:1fr}.kanglehost-cycle-list{grid-template-columns:1fr}}</style>';
        $html .= '<h3>Kangle虚拟主机套餐配置</h3>';
        $html .= '<div class="kanglehost-note">一个魔方商品对应一个销售套餐。付款类型沿用商品基础设置，销售周期和价格由模块提供；下面的资源规格会在开通时传给 Kangle。</div>';
        $html .= '<form onsubmit="event.preventDefault();var f=this,b=f.querySelector(\'.kanglehost-save\'),m=f.querySelector(\'.kanglehost-msg\'),d={};new FormData(f).forEach(function(v,k){d[k]=v});d.option_limits={};f.querySelectorAll(\'[data-option]\').forEach(function(i){var k=i.dataset.option;d.option_limits[k]=d.option_limits[k]||{unit_prices:{}};if(i.dataset.priceCycle){d.option_limits[k].unit_prices[i.dataset.priceCycle]=i.value}else{d.option_limits[k][i.dataset.rule]=i.value}});b.disabled=true;m.innerText=\'保存中...\';Axios.post(\'/kanglehost/product/' . (int)$productId . '/config\',{kanglehost:d}).then(function(r){if(!r.data||r.data.status!==200)throw Error(r.data&&r.data.msg||\'保存失败\');m.innerText=r.data.msg}).catch(function(e){var r=e&&e.response&&e.response.data;m.innerText=(r&&r.msg)||(e&&e.data&&e.data.msg)||(e&&e.message)||\'保存失败\'}).finally(function(){b.disabled=false});return false;">';
        $html .= '<div class="kanglehost-grid">';
        $payNames=['recurring_prepayment'=>'周期先付','recurring_postpaid'=>'周期后付','onetime'=>'一次性','free'=>'免费'];
        $nativePay=$config['sale_pay_type'] ?? 'recurring_prepayment';
        $payField=$this->renderChoiceField('sale_pay_type','付款类型',$nativePay,$payNames);
        $payField=str_replace('<select name="sale_pay_type">','<select name="sale_pay_type" disabled aria-readonly="true">',$payField);
        $html .= str_replace('</select>','</select><div class="kanglehost-tip">由商品基础设置管理，模块沿用原生付款类型。</div>',$payField);
        $html .= $this->renderInputField('web_ip', '共享解析 IP', 'text', $config['web_ip'] ?? '', '填网站实际解析地址，开通和同步时只补空缺的主 IP。各实例地址不同请留空，在实例中单独设置。');
        $html .= $this->renderChoiceField('open_type', '开通方式', (int)$config['open_type'], [0 => '0_自定义配置开通', 1 => '1_产品ID开通', 2 => '2_弹性配置开通']);
        $html .= $this->renderChoiceField('product_type', '类型', (int)$config['product_type'], [0 => '0_主机', 1 => '1_CDN']);
        $html .= '<div class="kanglehost-product-id">' . $this->renderInputField('remote_product_id', '产品ID', 'text', $config['remote_product_id'], '填写宿主套餐编号，下面七项应与宿主套餐一致，客户会按这些规格购买') . '</div>';
        foreach ($specFields as $field) {
            $html .= $this->renderInputField($field[0], $field[1], $field[2], $config[$field[0]] ?? '', $field[3]);
        }
        $html .= '<div class="kanglehost-spec-fields">';
        $html .= $this->renderInputField('default_dir', '默认绑定目录', 'text', $config['default_dir'], '默认 wwwroot；对应接口字段 subdir');
        foreach ($switches as $field) {
            $html .= $this->renderSelectField($field[0], $field[1], (int)($config[$field[0]] ?? 1));
        }
        $html .= '</div></div><h4>销售周期与价格</h4>' . $this->renderSaleCycleFields($config);
        $html .= '<div class="kanglehost-sale-options">' . KanglehostOrderUi::adminOptions($config) . '</div>';
        $html .= '<div class="kanglehost-note" style="margin-top:20px">接口管理页填写 Kangle 面板地址、3312端口及安全码（Access Hash）。自定义和弹性 CDN 固定开启子目录绑定。宿主套餐的其他功能由上游管理。</div>';
        $html .= '<div class="kanglehost-actions"><button type="submit" class="kanglehost-save">保存销售套餐</button><span class="kanglehost-msg"></span></div>';
        $html .= '</form><script>(function(){var f=document.querySelector(".kanglehost-config-panel form");if(!f){return;}var mode=f.querySelector("[name=open_type]"),pid=f.querySelector(".kanglehost-product-id"),spec=f.querySelector(".kanglehost-spec-fields"),pay=f.querySelector("[name=sale_pay_type]"),cycles=f.querySelector(".kanglehost-cycle-list");function sync(){var isProduct=mode.value==="1",recurring=pay.value.indexOf("recurring_")===0;pid.style.display=isProduct?"block":"none";var bind=f.querySelector("[name=bind_subdir]"),cdn=f.querySelector("[name=product_type]").value==="1";if(!isProduct&&cdn){bind.value="1";bind.disabled=true;}else{bind.disabled=false;}spec.style.display=isProduct?"none":"contents";f.querySelector(".kanglehost-sale-options").style.display=isProduct?"none":"";cycles.style.opacity=recurring?"1":".55";cycles.querySelectorAll("input").forEach(function(i){i.disabled=!recurring;});}mode.addEventListener("change",sync);f.querySelector("[name=product_type]").addEventListener("change",sync);pay.addEventListener("change",sync);sync();})();</script></div>';
        return $html . \server\kanglehost\lib\KanglehostSyncUi::render($productId);
    }

    protected function renderInputField($name, $label, $type, $value, $tip = '')
    {
        $html = '<div class="kanglehost-field"><label>' . $this->e($label) . '</label>';
        $html .= '<input type="' . $this->e($type) . '" name="' . $this->e($name) . '" value="' . $this->e($value) . '">';
        if ($tip !== '') {
            $html .= '<div class="kanglehost-tip">' . $this->e($tip) . '</div>';
        }
        $html .= '</div>';
        return $html;
    }

    protected function renderSelectField($name, $label, $value)
    {
        $html = '<div class="kanglehost-field"><label>' . $this->e($label) . '</label><select name="' . $this->e($name) . '">';
        $html .= '<option value="1"' . ($value === 1 ? ' selected' : '') . '>是</option>';
        $html .= '<option value="0"' . ($value === 0 ? ' selected' : '') . '>否</option>';
        $html .= '</select></div>';
        return $html;
    }

    protected function renderChoiceField($name, $label, $value, $options)
    {
        $html = '<div class="kanglehost-field"><label>' . $this->e($label) . '</label><select name="' . $this->e($name) . '">';
        foreach ($options as $optionValue => $optionLabel) {
            $html .= '<option value="' . $this->e($optionValue) . '"' . ((string)$optionValue === (string)$value ? ' selected' : '') . '>' . $this->e($optionLabel) . '</option>';
        }
        return $html . '</select></div>';
    }

    protected function renderSaleCycleFields($config)
    {
        $html = '<div class="kanglehost-cycle-list">';
        foreach ($this->saleCycles($config) as $cycle) {
            $code = $cycle['code'];
            $html .= '<div class="kanglehost-cycle"><input type="hidden" name="cycle_' . $this->e($code) . '_enabled" value="0">';
            $html .= '<input id="kangle-cycle-' . $this->e($code) . '" type="checkbox" name="cycle_' . $this->e($code) . '_enabled" value="1"' . (!empty($cycle['enabled']) ? ' checked' : '') . '>';
            $html .= '<label for="kangle-cycle-' . $this->e($code) . '">' . $this->e($cycle['name']) . '</label>';
            $html .= '<input type="number" min="0" step="0.01" name="cycle_' . $this->e($code) . '_price" value="' . $this->e(number_format((float)$cycle['price'], 2, '.', '')) . '" placeholder="价格">';
            $html .= '</div>';
        }
        return $html . '</div>';
    }

    protected function e($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    protected function browserTitleScript($page)
    {
        $pageJson = json_encode((string)$page, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<script>(function(){var page=' . $pageJson . ';try{var data=JSON.parse(localStorage.getItem("common_set_before")||"{}");document.title=data.website_name?data.website_name+" - "+page:page;}catch(e){document.title=page;}})();</script>';
    }

    protected function hostLink($hostId, $server = [], $withPassword = true)
    {
        $row = $this->tableExists(self::HOST_TABLE) ? (Db::name(self::HOST_TABLE)->where('host_id',(int)$hostId)->find() ?: []) : [];
        // A confirmed termination belongs to this module and must suppress stale legacy credentials.
        if (($row['status'] ?? '') === 'deleted') return [];
        if (!empty($row['remote_name']) || !empty($row['username'])) {
            if (!empty($server['id']) && !empty($row['server_id']) && (int)$row['server_id'] !== (int)$server['id']) return [];
            if (!$withPassword) {
                unset($row['password']);
                return $row;
            }
            try { $row['password'] = !empty($row['password']) ? aes_password_decode($row['password']) : ''; }
            catch (\Throwable $e) { $row['password'] = ''; }
            return $row;
        }
        if (!$withPassword) unset($row['password']);
        $legacy = $this->legacyHostLink($hostId,$server,$withPassword);
        return $legacy ?: $row;
    }

    protected function legacyHostLink($hostId, $server = [], $withPassword = true)
    {
        if (empty($server['id']) || ($server['module'] ?? '') !== 'kanglehost' || !$this->tableExists(self::LEGACY_HOST_TABLE)) {
            return [];
        }
        $legacy = Db::name(self::LEGACY_HOST_TABLE)
            ->where('host_id', (int)$hostId)
            ->find();
        if (empty($legacy['username']) || (!empty($legacy['server_id']) && (int)$legacy['server_id'] !== (int)$server['id'])) {
            return [];
        }

        try {
            $password = $withPassword && !empty($legacy['password']) ? password_decrypt($legacy['password']) : '';
        } catch (\Throwable $e) {
            $password = '';
        }
        $username = trim((string)$legacy['username']);
        return [
            'host_id' => (int)$hostId,
            'server_id' => (int)($legacy['server_id'] ?? 0),
            'username' => $username,
            'password' => $password,
            'domain' => $username,
            'panel_url' => $this->panelUrl($server, [], $username),
            'remote_id' => (string)($legacy['vserverid'] ?? ''),
            'remote_name' => $username,
            'config_options' => '',
            'status' => 'active',
            'raw_response' => '',
            'legacy' => 1,
        ];
    }

    private function termText($key, $value)
    {
        if ($key === 'default_dir' || $key === 'plan') return (string)$value;
        if ($key === 'type') return $value === 1 ? 'CDN' : '虚拟主机';
        if (isset(ProvisioningTerms::FEATURE_FIELDS[$key])) return $value === 1 ? '已开启' : '未开启';
        if (($key === 'domain_limit' && $value < 0) || ($value == 0 && in_array($key, ['traffic','subdir_limit','bandwidth_limit','max_connect'], true))) return '不限';
        return (string)$value.' '.KanglehostOrderUi::UNITS[$key];
    }

    private function displayedTerm($key, $purchased, $observed)
    {
        if ($observed === null) return $purchased === null ? '待核实' : $this->termText($key, $purchased).'（订单约定，宿主待核实）';
        $actual = $this->termText($key, $observed);
        if ($purchased === null || $this->termText($key, $purchased) === $actual) return $actual;
        return $this->termText($key, $purchased).'（宿主实测：'.$actual.'）';
    }

    protected function renderClientArea(array $vars)
    {
        $link = $vars['link'] ?? [];
        $config = $vars['config'] ?? [];
        $info = $vars['info'] ?? [];
        $status = $vars['host']['status'] ?? '';
        $unpaid = $status === 'Unpaid';
        $waiting = $unpaid || $status === 'Pending' || !empty($vars['provision_pending']);
        $queued = $status === 'Pending' && (!$link || in_array($link['status'] ?? '', ['pending','creating'], true));
        $notice = $unpaid ? '未付款' : ($queued ? '开通中' : '开通待核实');
        if (!$link) {
            $body = $waiting ? '<strong>'.$notice.'</strong>'.KanglehostUi::provisionNotice($notice)
                : '暂未找到主机信息，请联系服务商核对原订单。';
            return '<div class="kanglehost-client-detail"><div class="kanglehost-client-empty">'.$body.'</div></div>';
        }

        $remoteStatus = $waiting
            ? ['name'=>$notice, 'class'=>'kh-status-warning']
            : (!empty($vars['has_realtime_info'])
                ? EasyPanelState::label((int)($info['status'] ?? -1))
                : ['name'=>$this->hostStatusName((string)($link['status'] ?? '')), 'class'=>'']);
        $purchase = json_decode((string)($link['config_options'] ?? ''), true);
        $purchase = is_array($purchase) ? $purchase : [];
        $runtime = $vars['observed'] ?? [];
        $amounts = [];
        foreach (ProvisioningTerms::PROVISION_FIELDS as $key => $field) {
            $expected = ProvisioningTerms::isProtocolInteger($purchase[$key] ?? null) ? (int)$purchase[$key] : null;
            $actual = ProvisioningTerms::isProtocolInteger($runtime[$field] ?? null) ? (int)$runtime[$field] : null;
            if ($actual !== null && $key === 'bandwidth_limit') $actual /= ProvisioningTerms::BYTES_PER_KB;
            $amounts[$key] = $this->displayedTerm($key, $expected, $actual);
        }
        $traffic = $amounts['traffic'];
        $domains = $amounts['domain_limit'];
        $productName = $vars['product']['name'] ?? 'Kangle虚拟主机';
        $productMarker = $vars['host']['name'] ?? '';
        $hostName = $vars['login_username'] ?? ($link['username'] ?? '');
        $webQuota = $amounts['web_quota'];
        $dbQuota = $amounts['db_quota'];
        $serverIp = trim((string)($vars['server_ip'] ?? ''));
        $serverPort = trim((string)($vars['server_port'] ?? ''));
        $hostId = (int)($vars['host']['id'] ?? 0);
        $panelLoginToken = trim((string)($vars['panel_login_token'] ?? ''));
        $soldType = in_array($purchase['product_type'] ?? null, [0, 1, '0', '1'], true) ? (int)$purchase['product_type'] : null;
        $actualType = in_array($runtime['cdn'] ?? null, [0, 1, '0', '1'], true) ? (int)$runtime['cdn'] : null;
        $connectionRows = [
            ['解析 IP', $serverIp !== '' ? $serverIp : '--'],
        ];
        if (!$waiting) {
            $connectionRows[] = ['已绑定域名', !empty($vars['endpoint_ready']) ? '查询中…' : '暂无法查询', 'bound'];
        }
        $connectionRows[] = ['管理端口', $serverPort !== '' ? $serverPort : '--'];
        $connectionRows[] = ['服务类型', $this->displayedTerm('type', $soldType, $actualType)];
        if ((int)($purchase['open_type'] ?? 0) === 1) {
            $connectionRows[] = ['宿主套餐编号', $this->displayedTerm('plan',
                PurchaseConfig::remotePlanId($purchase['remote_product_id'] ?? null),
                PurchaseConfig::remotePlanId($runtime['product_id'] ?? null))];
        }
        $featureRows = [
            ['域名绑定数', $domains], ['子目录数', $amounts['subdir_limit']],
            ['限制带宽', $amounts['bandwidth_limit']], ['最大连接数', $amounts['max_connect']],
        ];
        if (ProvisioningTerms::soldFeatures($purchase)) {
            foreach (ProvisioningTerms::FEATURE_FIELDS as $key => $field) {
                $sold = ProvisioningTerms::validPurchasedFeature($key, $purchase[$key] ?? null) ? $purchase[$key] : null;
                if ($sold !== null && $key !== 'default_dir') $sold = (int)$sold;
                $featureRows[] = [$field[1], $this->displayedTerm($key, $sold, ProvisioningTerms::observedFeature($key, $runtime))];
            }
        }
        $html = <<<'HTML'
<style>
.kanglehost-client-detail{--kh-ink:#172b4d;--kh-muted:#69788f;--kh-line:#edf0f5;--kh-blue:#2563dc;max-width:1160px;margin:0 auto;padding:32px;color:var(--kh-ink);background:#fff;font-size:14px;line-height:1.6;box-sizing:border-box}
.kanglehost-client-detail *{box-sizing:border-box}
.kanglehost-client-detail .kh-detail-head{display:flex;align-items:center;justify-content:space-between;gap:20px;margin-bottom:20px}
.kanglehost-client-detail .kh-detail-eyebrow{margin:0 0 6px;color:var(--kh-muted);font-size:12px;letter-spacing:1px}
.kanglehost-client-detail .kh-detail-title{margin:0;color:var(--kh-ink);font-size:26px;font-weight:650;line-height:1.4}
.kanglehost-client-detail .kh-detail-host{margin-top:7px;color:var(--kh-muted);font:12px/1.6 Menlo,Consolas,monospace;overflow-wrap:anywhere}
.kanglehost-client-detail .kh-status{display:inline-flex;align-items:center;flex-shrink:0;gap:7px;padding:5px 12px;border-radius:20px;background:#e9f7f1;color:#198460;font-size:12px;font-weight:600;white-space:nowrap}
.kanglehost-client-detail .kh-status-muted{background:#f1f3f6;color:#69788f}
.kanglehost-client-detail .kh-status-warning{background:#fff5e4;color:#9b6514}
.kanglehost-client-detail .kh-status-error{background:#fff0ef;color:#ba3838}
.kanglehost-client-detail .kh-billing{margin:20px 0 0;padding:18px 0;border-block:1px solid var(--kh-line)}
.kanglehost-client-detail .kh-billing dl{display:grid;grid-template-columns:repeat(2,minmax(0,1fr)) minmax(80px,.6fr) minmax(80px,.7fr);gap:12px;margin:0}
.kanglehost-client-detail .kh-billing dt{color:var(--kh-muted);font-size:12px;margin-bottom:5px}
.kanglehost-client-detail .kh-billing dd{font-size:14px;line-height:1.6;margin:0;overflow-wrap:anywhere;font-variant-numeric:tabular-nums}
.kanglehost-client-detail .kh-billing-actions,.kanglehost-client-detail .kh-auto{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.kanglehost-client-detail .kh-billing-actions{margin-top:16px;gap:18px}
.kanglehost-client-detail .kh-auto{font-size:14px}
.kanglehost-client-detail .kh-renew-button,.kanglehost-client-detail .kh-auto-retry{border:0;border-radius:4px;font:inherit;font-size:14px;cursor:pointer}
.kanglehost-client-detail .kh-renew-button{padding:8px 26px;color:white;background:var(--color-primary,#1856e8)}
.kanglehost-client-detail .kh-auto-retry{color:var(--color-primary,#1856e8);background:transparent}
@media(max-width:780px){.kanglehost-client-detail .kh-billing dl{grid-template-columns:repeat(2,minmax(0,1fr))}}
.kanglehost-client-detail .kh-overview{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin:24px 0 28px}
.kanglehost-client-detail .kh-overview-item{min-width:0;padding:20px 22px;border-radius:10px;background:#f3f6fc}
.kanglehost-client-detail .kh-overview-item:nth-child(2){background:#f2f7fa}
.kanglehost-client-detail .kh-overview-item:nth-child(3){background:#f5f5fa}
.kanglehost-client-detail .kh-overview-label{display:block;margin-bottom:8px;color:var(--kh-muted);font-size:12px}
.kanglehost-client-detail .kh-overview-value{font-size:24px;font-weight:650;letter-spacing:-.5px;color:var(--kh-ink);overflow-wrap:anywhere}
.kanglehost-client-detail .kh-detail-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.25fr);gap:32px}
.kanglehost-client-detail .kh-connection,.kanglehost-client-detail .kh-detail-section{min-width:0;margin:0;border:0;background:#fff}
.kanglehost-client-detail .kh-connection-title,.kanglehost-client-detail .kh-detail-section-title{margin:0 0 16px;padding:0;color:var(--kh-ink);font-size:16px;font-weight:600}
.kanglehost-client-detail .kh-connection-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 20px;margin:0 0 22px;padding:0 0 22px;border-bottom:1px solid var(--kh-line);list-style:none}
.kanglehost-client-detail .kh-connection-label{display:block;margin-bottom:4px;color:var(--kh-muted);font-size:12px}
.kanglehost-client-detail .kh-connection-value,.kanglehost-client-detail .kh-account-value{color:var(--kh-ink);font:13px/1.6 Menlo,Consolas,monospace;overflow-wrap:anywhere}
.kanglehost-client-detail .kh-account{padding:0}
.kanglehost-client-detail .kh-account-row{display:grid;grid-template-columns:90px minmax(0,1fr);gap:12px;align-items:start;padding:10px 0}
.kanglehost-client-detail .kh-account-label{color:var(--kh-muted);font-size:12px;line-height:21px}
.kanglehost-client-detail .kh-spec-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 20px;margin:0;padding:0;list-style:none}
.kanglehost-client-detail .kh-spec-list li{display:flex;align-items:center;justify-content:space-between;gap:12px;min-width:0;min-height:47px;padding:10px 0;border-bottom:1px solid var(--kh-line)}
.kanglehost-client-detail .kh-spec-list li:nth-last-child(-n+2){border-bottom:0}
.kanglehost-client-detail .kh-spec-name{color:var(--kh-muted);font-size:12px}
.kanglehost-client-detail .kh-spec-value{color:var(--kh-ink);font-size:13px;text-align:right;overflow-wrap:anywhere}
.kanglehost-client-detail .kh-provision{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:12px 0 22px;padding:14px 16px;background:#f4f7fc;border-radius:8px}
.kanglehost-client-detail .kh-provision p{flex:1 1 240px;margin:0;line-height:1.65}
.kanglehost-client-detail .kh-provision button{padding:9px 16px;color:#fff;background:#2563dc;border:0;border-radius:6px;cursor:pointer}
.kanglehost-client-empty{padding:28px;border:1px solid #edf0f5;border-radius:10px;background:#fff;color:#69788f}
@media(max-width:1000px){.kanglehost-client-detail .kh-detail-grid{grid-template-columns:1fr;gap:28px}.kanglehost-client-detail .kh-connection-grid{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media(max-width:600px){.kanglehost-client-detail{padding:20px 16px}.kanglehost-client-detail .kh-detail-head{align-items:flex-start;gap:12px}.kanglehost-client-detail .kh-detail-title{font-size:21px}.kanglehost-client-detail .kh-overview{gap:8px;margin:20px 0 24px}.kanglehost-client-detail .kh-overview-item{padding:14px 10px}.kanglehost-client-detail .kh-overview-value{font-size:18px}.kanglehost-client-detail .kh-connection-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.kanglehost-client-detail .kh-spec-list{gap:0 14px}.kanglehost-client-detail .kh-spec-list li{align-items:flex-start;flex-direction:column;gap:4px}.kanglehost-client-detail .kh-spec-value{text-align:left}}
</style>
HTML;
        $html .= '<div class="kanglehost-client-detail" data-v10-capability-schema="1" data-v10-default-capability="core.summary"><header class="kh-detail-head"><div><p class="kh-detail-eyebrow">虚拟主机</p><h2 class="kh-detail-title">' . $this->e($productName) . '</h2><div class="kh-detail-host">' . $this->e($productMarker ?: $hostName) . '</div></div><span class="kh-status ' . $this->e($remoteStatus['class']) . '">' . $this->e($remoteStatus['name']) . '</span></header>';
        if ($waiting) {
            $html .= KanglehostUi::provisionNotice($notice);
            $panelLoginToken = '';
        } elseif (isset($vars['endpoint_ready']) && !$vars['endpoint_ready']) {
            $html .= '<p class="kh-connection-label" role="status">主机管理暂不可用，状态为上次同步结果。</p>';
        } else {
            $html .= KanglehostUi::renderClient(['host_id'=>$hostId,'active'=>$status==='Active','panel_available'=>$panelLoginToken !== '']);
        }
        if (!$waiting) $html .= KanglehostUi::billing($vars['host']);
        $html .= '<div class="kh-overview"><div class="kh-overview-item"><span class="kh-overview-label">网页空间</span><span class="kh-overview-value">' . $this->e($webQuota) . '</span></div><div class="kh-overview-item"><span class="kh-overview-label">数据库空间</span><span class="kh-overview-value">' . $this->e($dbQuota) . '</span></div><div class="kh-overview-item"><span class="kh-overview-label">月流量</span><span class="kh-overview-value">' . $this->e($traffic) . '</span></div></div>';
        $html .= '<div class="kh-detail-grid"><section class="kh-connection"><h3 class="kh-connection-title">服务连接</h3><ul class="kh-connection-grid">';
        foreach ($connectionRows as $row) {
            $attr = ($row[2] ?? '') === 'bound' ? ' data-kh-domain="bound"' : '';
            $html .= '<li><span class="kh-connection-label">' . $this->e($row[0]) . '</span><span class="kh-connection-value"' . $attr . '>' . $this->e($row[1]) . '</span></li>';
        }
        $html .= '</ul>';
        if (!$waiting) $html .= '<h3 class="kh-detail-section-title">账户信息</h3><div class="kh-account"><div class="kh-account-row"><span class="kh-account-label">产品标识</span><span class="kh-account-value">' . $this->e($productMarker) . '</span></div><div class="kh-account-row"><span class="kh-account-label">Kangle 主机名</span><span class="kh-account-value">' . $this->e($hostName) . '</span></div><div class="kh-account-row"><span class="kh-account-label">主机密码</span><span class="kh-account-value">••••••</span></div>';
        if (!$waiting) $html .= '</div>';
        $html .= '</section><section class="kh-detail-section"><h3 class="kh-detail-section-title">套餐资源</h3><ul class="kh-spec-list">';
        foreach ($featureRows as $row) {
            $html .= '<li><span class="kh-spec-name">' . $this->e($row[0]) . '</span><span class="kh-spec-value">' . $this->e($row[1]) . '</span></li>';
        }
        $summary = [
            'available' => true,
            'login' => $waiting ? [] : array_values(array_filter([
                $this->summaryItem('username', '用户名', $hostName),
                $panelLoginToken !== '' ? [
                    'key' => 'password',
                    'label' => '登录密码',
                    'value' => '••••••',
                    'format' => 'credential',
                    'revealAction' => 'reveal_password',
                    'copyAction' => 'copy_password',
                ] : null,
                $this->summaryItem('server-address', '解析 IP', $serverIp),
                $this->summaryItem('management-port', '管理端口', $serverPort),
            ])),
            'system' => [],
            'specification' => array_values(array_filter([
                $this->summaryItem('web-quota', '网页空间', $webQuota),
                $this->summaryItem('db-quota', '数据库空间', $dbQuota),
                $this->summaryItem('traffic', '月流量', $traffic),
                $this->summaryItem('domain-limit', '域名绑定数', $domains),
            ])),
        ];
        $contractScript = $this->productDetailContractScript(
            $hostId,
            $panelLoginToken,
            $summary
        );
        return $this->browserTitleScript($productName . ' - 产品详情') . $html . '</ul></section></div></div>' . $contractScript;
    }

    protected function summaryItem($key, $label, $value)
    {
        $text = trim((string)$value);
        if ($text === '' || $text === '--') {
            return null;
        }
        return [
            'key' => (string)$key,
            'label' => (string)$label,
            'value' => $text,
            'format' => 'text',
            'state' => null,
        ];
    }

    protected function productDetailContractScript($hostId, $token, array $summary)
    {
        $model=json_encode(['id'=>(int)$hostId,'token'=>(string)$token,'summary'=>$summary],JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        return '<script>(function(model){'.<<<'JS'
function credentials(password){
    return Axios.post('/kanglehost/'+model.id+'/panel_login',{token:model.token,client_operate_password:password||''}).catch(function(e){var b=e&&e.data||e&&e.response&&e.response.data;if(b&&b.data&&b.data.operate_password)return {data:b};throw e}).then(function(res){var b=res.data;if(b&&b.data&&b.data.operate_password&&window.khRequestOperatePassword)return window.khRequestOperatePassword().then(credentials);if(!b||b.status!==200)throw Error(b&&b.msg||'面板登录失败');return b.data});
}
function panelLogin(){
    var target='kangle-panel-'+model.id,win=window.open('',target);
    return credentials().then(function(data){if(!/^https:\/\//i.test(data.url||''))throw Error('面板地址无效');var f=document.createElement('form');f.method='post';f.target=target;f.action=data.url;f.style.display='none';[['username',data.username],['passwd',data.password]].forEach(function(pair){var i=document.createElement('input');i.type='hidden';i.name=pair[0];i.value=pair[1];f.appendChild(i)});document.body.appendChild(f);f.submit();f.remove();data.password=''}).catch(function(e){if(win)win.close();throw e});
}
var button=document.getElementById('kangle-panel-login-'+model.id);
if(button&&!button.dataset.v10PanelLoginBound){button.dataset.v10PanelLoginBound='true';button.addEventListener('click',function(){if(button.disabled)return;button.disabled=true;panelLogin().catch(function(e){alert(e&&e.message||'面板登录失败')}).finally(function(){button.disabled=false})})}
var registry=window.V10ProductDetailContracts;
if(registry&&registry.schemaVersion==='1')registry.register({schemaVersion:'1',resourceId:String(model.id),capabilities:['core.summary','instance.credentials','instance.specification','instance.panel'],summary:function(){return model.summary},actions:{panel_login:{available:function(){return !!model.token},run:panelLogin},reveal_password:{available:function(){return !!model.token},run:function(){return credentials().then(function(d){return d.password})}},copy_password:{available:function(){return !!model.token},run:function(){return credentials().then(function(d){return navigator.clipboard.writeText(d.password)})}}}});
JS
        . '})('.$model.');</script>';
    }

    // Stored links and outstanding tokens must still match the configured HTTPS panel.
    private function checkedPanelUrl($server, $link)
    {
        $expected = $this->panelUrl($server, []);
        $saved = trim((string)($link['panel_url'] ?? ''));
        return $saved === '' || $saved === $expected ? $expected : '';
    }

    protected function issuePanelLoginToken(array $vars, array $link)
    {
        $hostId = (int)($vars['host']['id'] ?? 0);
        $clientId = (int)($vars['host']['client_id'] ?? 0);
        $panelUrl = $this->checkedPanelUrl($vars['server'] ?? [], $link);
        $username = trim((string)($vars['login_username'] ?? ($link['remote_name'] ?? $link['username'] ?? '')));
        if ($hostId <= 0 || $clientId <= 0 || $panelUrl === '' || $username === '' || empty($link['password'])) {
            return '';
        }
        try {
            $token = bin2hex(random_bytes(32));
            $saved = Cache::set('kanglehost_panel_login_' . hash('sha256', $token), [
                'host_id' => $hostId,
                'client_id' => $clientId,
                'actor_id' => (int)get_client_id(false) ?: $clientId,
                'panel_url' => $panelUrl,
                'username' => $username,
            ], 900);
            return $saved ? $token : '';
        } catch (\Throwable $e) {
            // A cache outage must not break the rest of the host detail page.
            return '';
        }
    }

    public function resolvePanelLoginToken($hostId, $clientId, $token, $actorId = 0)
    {
        $hostId = (int)$hostId;
        $clientId = (int)$clientId;
        $token = trim((string)$token);
        if ($hostId <= 0 || $clientId <= 0 || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return ['status' => 400, 'msg' => '面板登录凭证无效'];
        }
        $context = Cache::get('kanglehost_panel_login_' . hash('sha256', $token));
        if (!is_array($context) || (int)($context['host_id'] ?? 0) !== $hostId || (int)($context['client_id'] ?? 0) !== $clientId || (int)($context['actor_id'] ?? 0) !== ($actorId ?: $clientId)) {
            return ['status' => 400, 'msg' => '面板登录凭证已失效，请刷新页面'];
        }
        $host=\app\common\model\HostModel::find($hostId);
        if (!$host || (int)$host['client_id'] !== $clientId || $host['status'] !== 'Active' || $host['is_delete'] || $host->getModule() !== 'kanglehost') return ['status'=>400,'msg'=>'产品不存在或无权操作'];
        $params=$host->getModuleParams();
        $link = $this->hostLink($hostId, $params['server'] ?? []);
        if (($link['remote_name'] ?? $link['username'] ?? '') !== ($context['username'] ?? '')) return ['status'=>400,'msg'=>'实例关联已变更，请刷新页面'];
        $currentPanelUrl = $this->checkedPanelUrl($params['server'] ?? [], $link);
        if ($currentPanelUrl === '' || $currentPanelUrl !== ($context['panel_url'] ?? '')) {
            return ['status'=>400,'msg'=>'请核对 HTTPS 面板地址并刷新页面'];
        }
        $password = trim((string)($link['password'] ?? ''));
        $panelUrl = $currentPanelUrl;
        $username = trim((string)($context['username'] ?? ''));
        if ($password === '' || $username === '') {
            return ['status' => 400, 'msg' => '当前面板登录信息不可用'];
        }
        return [
            'status' => 200,
            'msg' => '获取成功',
            'data' => [
                'url' => $panelUrl,
                'username' => $username,
                'password' => $password,
            ],
        ];
    }

    protected function hostStatusName($status)
    {
        $names = [
            'active' => '运行中',
            'suspended' => '暂停中',
            'pending' => '开通中',
            'deleted' => '已删除',
        ];
        return $names[strtolower($status)] ?? '状态待确认';
    }

    private function isProvisionPending($link, $cached)
    {
        return !empty($cached['provision_pending']) || in_array($link['status'] ?? '', ['creating','create_failed','create_uncertain','pending'], true);
    }

    protected function areaVars($params, $isAdmin)
    {
        $link = $this->hostLink((int)$params['host']['id'], $params['server'] ?? [], !$isAdmin);
        $config = $this->productConfig((int)$params['product']['id']);
        $cached = json_decode((string)($link['raw_response'] ?? ''),true);
        $sharedWebIp = (string)($config['web_ip'] ?? '');
        $pending = $this->isProvisionPending($link, $cached);
        $info = $cached['runtime'] ?? [];
        $hasRealtimeInfo = array_key_exists('status',$info);
        if (!empty($link['config_options'])) {
            $snapshot = json_decode((string)$link['config_options'], true);
            if (is_array($snapshot) && !empty($snapshot)) {
                $config = $this->normalizeProductConfig($snapshot);
            }
        }
        $panelLive = false;
        if ($isAdmin && !empty($link) && !empty($params['server'])) {
            $api = $this->api($params['server'], $config);
            $result = $api->info([
                'name' => $link['remote_name'] ?: $link['username'],
                'username' => $link['remote_name'] ?: $link['username'],
                'domain' => $link['remote_name'] ?: $link['username'],
                'id' => $link['remote_id'] ?? '',
                'vhost_id' => $link['remote_id'] ?? '',
            ]);
            if ($result['status'] === 200) {
                $candidate = EasyPanelState::account($result['data'] ?? [], (string)($link['remote_name'] ?: $link['username']));
                if ($candidate !== null) {
                    $info=$candidate;
                    $panelLive=true;
                    $hasRealtimeInfo=true;
                }
            }
        }
        if (empty($link['config_options'])) {
            if (ProvisioningTerms::isProtocolInteger($info['speed_limit'] ?? null)) {
                $config['bandwidth_limit'] = (int)$info['speed_limit'] / ProvisioningTerms::BYTES_PER_KB;
            }
            foreach (['web_quota'=>'web_quota','db_quota'=>'db_quota','traffic'=>'flow_limit','domain_limit'=>'domain','subdir_limit'=>'max_subdir','max_connect'=>'max_connect','default_dir'=>'subdir','ftp_enable'=>'ftp'] as $key=>$remote) {
                if (array_key_exists($remote,$info)) $config[$key]=$info[$remote];
            }
        }
        $observed = $info;
        $info = array_merge([
            'web_quota' => $config['web_quota'],
            'db_quota' => $config['db_quota'],
            'domain' => $config['domain_limit'],
        ], $info);
        $panelLoginToken = '';
        $endpointReady = (new KanglehostApi($params['server'] ?? []))->provisioningEndpointId() !== '';
        if (!$isAdmin && !empty($link)) {
            unset($link['raw_response']);
            $panelLoginToken = ($pending || !$endpointReady || ($params['host']['status'] ?? '') !== 'Active') ? '' : $this->issuePanelLoginToken([
                'host' => $params['host'],
                'server' => $params['server'] ?? [],
                'login_username' => !empty($link['remote_name']) ? $link['remote_name'] : ($link['username'] ?? ''),
            ], $link);
            unset($link['password']);
        }
        return [
            'host' => $params['host'],
            'product' => $params['product'],
            'server' => $params['server'] ?? [],
            'config' => $config,
            'info' => $info,
            'has_realtime_info' => $hasRealtimeInfo,
            'observed' => $observed,
            'panel_live' => $panelLive,
            'provision_pending' => $pending,
            'link' => $link ?: [],
            'login_username' => !empty($link['remote_name']) ? $link['remote_name'] : ($link['username'] ?? ''),
            'server_ip' => Db::name('host_ip')->where('host_id', (int)$params['host']['id'])->value('dedicate_ip')
                ?: $sharedWebIp,
            'server_port' => $this->serverPort($params['server'] ?? []),
            'endpoint_ready' => $endpointReady,
            'panel_login_token' => $panelLoginToken,
            'is_admin' => $isAdmin,
        ];
    }

    protected function api($server, $config)
    {
        return new KanglehostApi($server, $config);
    }

    protected function fullTable($name)
    {
        return (string)config('database.connections.mysql.prefix', 'idcsmart_') . $name;
    }

    protected function tableExists($name)
    {
        try {
            $table = $this->fullTable($name);
            $result = Db::query("SHOW TABLES LIKE '{$table}'");
            return !empty($result);
        } catch (\Exception $e) {
            return false;
        }
    }

    /** Fixed 16 characters for the full unsigned V10 host-ID range. */
    protected function newAccountName($hostId)
    {
        if (!is_int($hostId) || $hostId <= 0 || $hostId > 4294967295) throw new \InvalidArgumentException('实例ID超出支持范围');
        // 1 prefix + 7 base36 ID characters + 8 random characters; never grows with decimal ID length.
        return 'v'.str_pad(base_convert((string)$hostId,10,36),7,'0',STR_PAD_LEFT).bin2hex(random_bytes(4));
    }

    protected function validAccountName($name)
    {
        return is_string($name) && preg_match('/^[0-9a-z_]{2,16}$/D',$name) === 1 && !in_array($name,['root','mysql'],true);
    }

    protected function makeUsername($params)
    {
        $name = strtolower((string)($params['host']['name'] ?? ''));
        $name = preg_replace('/[^a-z0-9_-]/', '', $name);
        if ($name !== '') {
            return $name;
        }
        $hostId = (int)($params['host']['id'] ?? 0);
        return 'vh' . $hostId . strtolower(rand_str(4));
    }

    /** Panel management addresses are not evidence of a site's DNS target. */
    protected function fillMissingHostIp($hostId, $productId)
    {
        $product = Db::name(self::PRODUCT_TABLE)->where('product_id', $productId)->find();
        $ip = trim((string)($product['web_ip'] ?? ''));
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return;
        $existing = Db::name('host_ip')->where('host_id', $hostId)->find();
        if (!empty($existing['dedicate_ip'])) return;
        $saved = (new \app\common\model\HostIpModel())->hostIpSave([
            'host_id'=>$hostId, 'dedicate_ip'=>$ip, 'assign_ip'=>(string)($existing['assign_ip'] ?? ''),
        ]);
        if (!$saved) throw new \RuntimeException('主机 IP 保存失败，请重新同步实例');
    }

    protected function serverHost($server)
    {
        return parse_url($this->serverBaseUrl($server), PHP_URL_HOST) ?: '';
    }

    protected function serverPort($server)
    {
        $base = $this->serverBaseUrl($server);
        return $base === '' ? '' : (parse_url($base, PHP_URL_PORT) ?: '443');
    }

    protected function panelUrl($server, $data, $remoteName = '')
    {
        $base = $this->serverBaseUrl($server);
        if ($base === '') {
            return '';
        }
        return rtrim($base, '/') . '/vhost/index.php?c=session&a=login';
    }

    protected function serverBaseUrl($server)
    {
        return (new KanglehostApi($server))->panelBaseUrl();
    }

    protected function extractRemoteName($data)
    {
        $value = $this->extractRemoteValue($data, ['name', 'hostname', 'host_name', 'vhost_name']);
        if ($value === '') {
            $value = $this->extractRemoteValue($data, ['domain', 'username']);
        }
        if ($value === '') {
            return '';
        }
        return trim((string)$value);
    }

    protected function extractRemoteValue($data, $keys)
    {
        if (!is_array($data)) {
            return '';
        }
        foreach ($keys as $key) {
            if (isset($data[$key]) && !is_array($data[$key]) && trim((string)$data[$key]) !== '') {
                return (string)$data[$key];
            }
        }
        foreach (['data', 'result', 'vhost', 'account', 'host'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $value = $this->extractRemoteValue($data[$key], $keys);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return '';
    }

    protected function productSummary($config)
    {
        $config = $this->normalizeProductConfig($config);
        $summary = [
            ['name' => '类型', 'value' => (int)$config['product_type'] === 1 ? 'CDN' : '虚拟主机'],
            ['name' => '默认绑定目录', 'value' => $config['default_dir']],
            ['name' => '网页空间', 'value' => $config['web_quota'] . ' MB'],
            ['name' => '数据库空间', 'value' => $config['db_quota'] > 0 ? $config['db_quota'] . ' MB' : '不开通'],
            ['name' => '月流量', 'value' => $config['traffic'] > 0 ? $config['traffic'] . ' GB' : '不限'],
            ['name' => '域名绑定数', 'value' => $config['domain_limit'] < 0 ? '不限' : (string)$config['domain_limit']],
            ['name' => '子目录数', 'value' => $config['subdir_limit'] > 0 ? (string)$config['subdir_limit'] : '不限'],
            ['name' => '绑定子目录', 'value' => $config['bind_subdir'] ? '开启' : '关闭'],
            ['name' => 'FTP 功能', 'value' => $config['ftp_enable'] ? '开启' : '关闭'],
            ['name' => '限制带宽', 'value' => $config['bandwidth_limit'] > 0 ? $config['bandwidth_limit'] . ' KB/s' : '不限'],
            ['name' => '最大连接数', 'value' => $config['max_connect'] > 0 ? (string)$config['max_connect'] : '不限'],
            ['name' => '允许 HTTPS 端口', 'value' => $config['ssl'] ? '开启' : '关闭'],
            ['name' => '伪静态', 'value' => $config['rewrite'] ? '开启' : '关闭'],
            ['name' => 'SSI', 'value' => $config['ssi'] ? '开启' : '关闭'],
            ['name' => '日志独立', 'value' => $config['log_separate'] ? '开启' : '关闭'],
            ['name' => '日志分析', 'value' => $config['log_analysis'] ? '开启' : '关闭'],
        ];
        if ((int)$config['open_type'] === 1) {
            $hidden = array_column(ProvisioningTerms::FEATURE_FIELDS, 1);
            $summary = array_values(array_filter($summary, function ($row) use ($hidden) {
                return !in_array($row['name'], $hidden, true);
            }));
            array_splice($summary, 1, 0, [['name'=>'宿主套餐编号', 'value'=>$config['remote_product_id']]]);
        }
        return $summary;
    }

    protected function openTypeName($openType)
    {
        $names = [0 => '0_自定义配置开通', 1 => '1_产品ID开通', 2 => '2_弹性配置开通'];
        return $names[(int)$openType] ?? '0_自定义配置开通';
    }

    protected function cycleData($cycle, $payType)
    {
        if ($payType === 'free' || $cycle === 'free') {
            return ['name' => '免费', 'duration' => 0];
        }
        if ($payType === 'onetime' || $cycle === 'onetime') {
            return ['name' => '一次性', 'duration' => 0];
        }
        $cycles = [
            'monthly' => ['name' => '月付', 'duration' => 30 * 24 * 3600],
            'quarterly' => ['name' => '季付', 'duration' => 90 * 24 * 3600],
            'semiannually' => ['name' => '半年付', 'duration' => 180 * 24 * 3600],
            'annually' => ['name' => '年付', 'duration' => 365 * 24 * 3600],
            'biennially' => ['name' => '两年付', 'duration' => 2 * 365 * 24 * 3600],
            'triennially' => ['name' => '三年付', 'duration' => 3 * 365 * 24 * 3600],
        ];
        return $cycles[$cycle] ?? $cycles['monthly'];
    }

    protected function summaryText($summary)
    {
        $items = [];
        foreach ((array)$summary as $item) {
            if (!empty($item['name'])) {
                $items[] = $item['name'] . '：' . ($item['value'] ?? '');
            }
        }
        return implode("\n", $items);
    }
}
