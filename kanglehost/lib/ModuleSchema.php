<?php
namespace server\kanglehost\lib;

use think\facade\Db;

/** Additive module migrations. No business records or V10 core tables are rewritten. */
class ModuleSchema
{
    private $db;
    private $tables;

    public function __construct(array $tables, $connection = null)
    {
        foreach ($tables as $table) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) throw new SchemaException('模块表名配置无效');
        }
        $this->tables = $tables;
        $this->db = $connection ?: Db::connect();
    }

    public static function definitions()
    {
        return [
            'copy' => [
                'id' => "int(11) unsigned NOT NULL AUTO_INCREMENT",
                'copy_id' => "int(11) NOT NULL DEFAULT '0' COMMENT '副本商品ID'",
                'source_id' => "int(11) NOT NULL DEFAULT '0' COMMENT '来源商品ID'",
                'status' => "varchar(20) NOT NULL DEFAULT 'failed'",
                'error' => "varchar(200) NOT NULL DEFAULT ''",
                'hidden' => "tinyint(1) NOT NULL DEFAULT '0'",
                'create_time' => "int(11) NOT NULL DEFAULT '0'",
                'update_time' => "int(11) NOT NULL DEFAULT '0'",
            ],
            'product' => [
                'id' => "int(11) unsigned NOT NULL AUTO_INCREMENT",
                'product_id' => "int(11) NOT NULL DEFAULT '0' COMMENT '商品ID'",
                'web_ip' => "varchar(45) NOT NULL DEFAULT '' COMMENT '虚拟主机共享解析IP'",
                'plan_name' => "varchar(100) NOT NULL DEFAULT '' COMMENT 'Easypanel套餐/产品名'",
                'open_type' => "int(11) NOT NULL DEFAULT '0' COMMENT '开通方式'",
                'remote_product_id' => "varchar(100) NOT NULL DEFAULT '' COMMENT '产品ID'",
                'product_type' => "int(11) NOT NULL DEFAULT '0' COMMENT '类型'",
                'default_dir' => "varchar(100) NOT NULL DEFAULT 'wwwroot' COMMENT '默认绑定目录'",
                'web_quota' => "int(11) NOT NULL DEFAULT '200' COMMENT '网页空间MB'",
                'db_quota' => "int(11) NOT NULL DEFAULT '50' COMMENT '数据库空间MB,0不开通'",
                'traffic' => "int(11) NOT NULL DEFAULT '1024' COMMENT '月流量GB,0不限'",
                'domain_limit' => "int(11) NOT NULL DEFAULT '10' COMMENT '绑定域名数,-1不限'",
                'subdir_limit' => "int(11) NOT NULL DEFAULT '0' COMMENT '子目录数,0不限'",
                'bind_subdir' => "int(11) NOT NULL DEFAULT '1' COMMENT '绑定子目录'",
                'bandwidth_limit' => "int(11) NOT NULL DEFAULT '0' COMMENT '限制带宽kb,0不限'",
                'max_connect' => "int(11) NOT NULL DEFAULT '0' COMMENT '最大连接数,0不限'",
                'custom_control' => "tinyint(1) NOT NULL DEFAULT '1' COMMENT '启用自定义控制'",
                'log_separate' => "tinyint(1) NOT NULL DEFAULT '1' COMMENT '日志独立'",
                'log_analysis' => "tinyint(1) NOT NULL DEFAULT '1' COMMENT '日志分析'",
                'ssi' => "tinyint(1) NOT NULL DEFAULT '1' COMMENT 'SSI支持'",
                'rewrite' => "tinyint(1) NOT NULL DEFAULT '1' COMMENT '伪静态'",
                'ssl' => "tinyint(1) NOT NULL DEFAULT '1' COMMENT 'SSL'",
                'ftp_limit' => "int(11) NOT NULL DEFAULT '1' COMMENT 'FTP数,0不限'",
                'db_limit' => "int(11) NOT NULL DEFAULT '1' COMMENT '数据库数量,0不限'",
                'email_limit' => "int(11) NOT NULL DEFAULT '0' COMMENT '邮局数量,0不限'",
                'template' => "varchar(100) NOT NULL DEFAULT '' COMMENT '面板模板/产品模板'",
                'php_version' => "varchar(50) NOT NULL DEFAULT '' COMMENT 'PHP版本'",
                'api_create_path' => "varchar(255) NOT NULL DEFAULT '/api/index.php' COMMENT 'Kangle接口路径'",
                'api_suspend_path' => "varchar(255) NOT NULL DEFAULT '/api/index.php' COMMENT 'Kangle接口路径'",
                'api_unsuspend_path' => "varchar(255) NOT NULL DEFAULT '/api/index.php' COMMENT 'Kangle接口路径'",
                'api_delete_path' => "varchar(255) NOT NULL DEFAULT '/api/index.php' COMMENT 'Kangle接口路径'",
                'api_info_path' => "varchar(255) NOT NULL DEFAULT '/api/index.php' COMMENT 'Kangle接口路径'",
                'api_method' => "varchar(10) NOT NULL DEFAULT 'POST' COMMENT 'GET/POST'",
                'success_keywords' => "varchar(255) NOT NULL DEFAULT 'success,ok,200' COMMENT '成功关键字'",
                'sale_pay_type' => "varchar(30) NOT NULL DEFAULT 'recurring_prepayment' COMMENT '魔方付款类型'",
                'cycle_options' => "text COMMENT '销售周期及价格JSON'",
                'create_time' => "int(11) NOT NULL DEFAULT '0'",
                'update_time' => "int(11) NOT NULL DEFAULT '0'",
                'ftp_enable' => "tinyint(1) NOT NULL DEFAULT '1' COMMENT 'FTP功能'",
                'option_limits' => "text COMMENT '可选资源规则JSON'",
            ],
            'host' => [
                'id' => "int(11) unsigned NOT NULL AUTO_INCREMENT",
                'host_id' => "int(11) NOT NULL DEFAULT '0' COMMENT '产品ID'",
                'server_id' => "int(11) NOT NULL DEFAULT '0' COMMENT '接口ID'",
                'username' => "varchar(100) NOT NULL DEFAULT ''",
                'password' => "varchar(255) NOT NULL DEFAULT ''",
                'domain' => "varchar(255) NOT NULL DEFAULT ''",
                'panel_url' => "varchar(255) NOT NULL DEFAULT ''",
                'remote_id' => "varchar(100) NOT NULL DEFAULT ''",
                'remote_name' => "varchar(100) NOT NULL DEFAULT '' COMMENT 'Easypanel主机名称'",
                'config_options' => "text COMMENT '下单套餐规格快照'",
                'status' => "varchar(30) NOT NULL DEFAULT 'created'",
                'raw_response' => "text",
                'create_time' => "int(11) NOT NULL DEFAULT '0'",
                'update_time' => "int(11) NOT NULL DEFAULT '0'",
                'config_history' => "mediumtext COMMENT '配置变更历史'",
                'sync_status' => "varchar(20) NOT NULL DEFAULT '' COMMENT '最近同步状态'",
                'sync_error' => "varchar(500) NOT NULL DEFAULT '' COMMENT '最近同步错误'",
                'last_sync_time' => "int(11) NOT NULL DEFAULT '0' COMMENT '最近同步时间'",
            ],
        ];
    }

    private function columns($table)
    {
        $exists = $this->db->query('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table]);
        if (!$exists) return [];
        if (strtolower((string)$exists[0]['ENGINE']) !== 'innodb') throw new SchemaException('模块表 '.$table.' 不是 InnoDB，请先核对存储引擎；未自动转换');
        return array_column($this->db->query('SHOW FULL COLUMNS FROM `'.$table.'`'), null, 'Field');
    }

    private function indexPresent($table, $field, $primary = false)
    {
        $groups = [];
        foreach ($this->db->query('SHOW INDEX FROM `'.$table.'`') as $row) {
            if ((int)$row['Non_unique'] === 0 && $row['Sub_part'] === null) $groups[$row['Key_name']][(int)$row['Seq_in_index']] = $row['Column_name'];
        }
        foreach ($groups as $name => $columns) {
            if ((!$primary || $name === 'PRIMARY') && count($columns) === 1 && ($columns[1] ?? '') === $field) return true;
        }
        return false;
    }

    private function compatible($actual, $definition)
    {
        $type = strtolower($actual['Type']);
        if (strpos($definition, 'int(') === 0 || strpos($definition, 'tinyint(') === 0) {
            $ok = preg_match('/^(?:tinyint|smallint|mediumint|int|bigint)(?:\(|$)/', $type);
            if (strpos($definition, 'int(') === 0) $ok = preg_match('/^(?:int|bigint)(?:\(|$)/', $type);
        } elseif (preg_match('/^varchar\((\d+)\)/', $definition, $m)) {
            $ok = preg_match('/^varchar\((\d+)\)/', $type, $n) && (int)$n[1] >= (int)$m[1];
        } elseif (strpos($definition, 'mediumtext') === 0) $ok = in_array($type, ['mediumtext','longtext'], true);
        else $ok = in_array($type, ['text','mediumtext','longtext'], true);
        if (strpos($definition, 'AUTO_INCREMENT') !== false) $ok = $ok && strpos($actual['Extra'], 'auto_increment') !== false;
        if (strpos($definition, 'NOT NULL') !== false) $ok = $ok && $actual['Null'] === 'NO';
        return (bool)$ok;
    }

    public function inspect()
    {
        try {
            $missing = []; $conflicts = [];
            foreach (self::definitions() as $kind => $definitions) {
                if (!isset($this->tables[$kind])) continue;
                $table = $this->tables[$kind]; $columns = $this->columns($table);
                if (!$columns) { $missing[] = $table.'（表）'; continue; }
                foreach ($definitions as $field => $definition) {
                    if (!isset($columns[$field])) $missing[] = $table.'.'.$field;
                    elseif (!$this->compatible($columns[$field], $definition)) $conflicts[] = $table.'.'.$field.'（类型不兼容）';
                }
                foreach (['id', $kind.'_id'] as $field) {
                    if (!$this->indexPresent($table, $field, $field === 'id')) $missing[] = $table.'.'.$field.'（'.($field === 'id' ? '主键' : '唯一索引').'）';
                }
            }
            return ['ready'=>!$missing && !$conflicts, 'missing'=>$missing, 'conflicts'=>$conflicts];
        } catch (SchemaException $e) { throw $e; }
        catch (\Throwable $e) { throw $this->failure('读取结构', $e); }
    }

    /** Called only by administrator/install/upgrade entries, using a separate ORM connection. */
    public function migrate()
    {
        $lock = 'kh:schema:'.substr(hash('sha256', implode(':', $this->tables)),0,48);
        $locked = false; $step = '连接数据库';
        try {
            $this->db->query('SELECT 1');
            if ($this->db->getPdo()->inTransaction()) throw new SchemaException('结构升级连接正在事务中，已停止升级');
            $step = '获取结构升级锁';
            $result = $this->db->query('SELECT GET_LOCK(?, 0) AS acquired', [$lock]);
            if (empty($result[0]['acquired'])) throw new SchemaException('另一项模块结构升级正在执行，请稍后重试');
            $locked = true;
            $this->db->execute('SET SESSION lock_wait_timeout=5');
            $report = $this->inspect();
            if ($report['conflicts']) throw new SchemaException('结构冲突：'.implode('、', $report['conflicts']).'；未自动转换字段');
            foreach (self::definitions() as $kind => $definitions) {
                if (!isset($this->tables[$kind])) continue;
                $table = $this->tables[$kind]; $columns = $this->columns($table);
                if (!$columns) {
                    $step = '创建 '.$table;
                    $parts = [];
                    foreach ($definitions as $field => $definition) $parts[] = '`'.$field.'` '.$definition;
                    $parts[] = 'PRIMARY KEY (`id`)'; $parts[] = 'UNIQUE KEY `'.$kind.'_id` (`'.$kind.'_id`)';
                    $this->db->execute('CREATE TABLE `'.$table.'` ('.implode(',', $parts).') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                    continue;
                }
                foreach ($definitions as $field => $definition) {
                    if (isset($columns[$field])) continue;
                    $step = '补齐 '.$table.'.'.$field;
                    if (in_array($field,['id','product_id','host_id','server_id','username','password'],true) && $this->db->query('SELECT 1 FROM `'.$table.'` LIMIT 1')) {
                        throw new SchemaException('缺少关键关联字段 '.$table.'.'.$field.'，现有数据需人工核对恢复；未填造关联或凭据');
                    }
                    // AUTO_INCREMENT must be indexed in the same ALTER statement.
                    $extra = $field === 'id' ? ', ADD PRIMARY KEY (`id`)' : '';
                    $this->db->execute('ALTER TABLE `'.$table.'` ADD COLUMN `'.$field.'` '.$definition.$extra);
                }
                foreach (['id', $kind.'_id'] as $field) {
                    if ($this->indexPresent($table, $field, $field === 'id')) continue;
                    $step = '补齐 '.$table.'.'.$field.' 索引';
                    if ($this->db->query('SELECT 1 FROM `'.$table.'` GROUP BY `'.$field.'` HAVING COUNT(*)>1 LIMIT 1')) throw new SchemaException($table.'.'.$field.' 存在重复关联，无法增加唯一索引；未删除或合并记录');
                    $index = $field === 'id' ? 'PRIMARY KEY (`id`)' : 'UNIQUE KEY `kh_'.$field.'_unique` (`'.$field.'`)';
                    $this->db->execute('ALTER TABLE `'.$table.'` ADD '.$index);
                }
            }
            $report = $this->inspect();
            if (!$report['ready']) throw new SchemaException('结构升级后核验未通过：'.implode('、', array_merge($report['missing'],$report['conflicts'])));
            return $report;
        } catch (SchemaException $e) { throw $e; }
        catch (\Throwable $e) { throw $this->failure($step, $e); }
        finally {
            if ($locked) { try { $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]); } catch (\Throwable $ignored) {} }
        }
    }

    private function failure($step, $e)
    {
        // Never disclose raw SQL, connection configuration, or database values.
        $code = '';
        if (preg_match('/SQLSTATE\[([A-Z0-9]{5})\](?:[^:]*:)?(?:[^0-9]*([0-9]{3,5}))?/', $e->getMessage(), $m)) $code = ' SQLSTATE '.$m[1].(!empty($m[2]) ? ' / '.$m[2] : '');
        return new SchemaException('模块结构升级失败：'.$step.$code.'。请检查数据库权限、锁等待与表结构；已完成的新增项保留，可修复后重试');
    }
}
