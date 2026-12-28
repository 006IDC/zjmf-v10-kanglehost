<?php
// In-memory database adapter. Run the real server-module initialization callback without a site.
namespace think\db\connector {
    class Mysql {
        public static $tables = [], $record, $creates = 0, $locked = false;
        public function __construct($options = []) {}
        public function setDb($db) {}
        public function getPdo() { return $this; }
        public function inTransaction() { return false; }
        public function query($sql, $args = []) {
            if ($sql === 'SELECT 1') return [[1]];
            if (strpos($sql, 'GET_LOCK') !== false) {
                if (self::$locked) return [['acquired'=>0]];
                self::$locked = true;
                return [['acquired'=>1]];
            }
            if (strpos($sql, 'RELEASE_LOCK') !== false) { self::$locked = false; return [[1]]; }
            if (strpos($sql, 'information_schema.TABLES') !== false) {
                return isset(self::$tables[$args[0]]) ? [['ENGINE'=>'InnoDB']] : [];
            }
            if (preg_match('/SHOW (FULL COLUMNS|INDEX) FROM .(test_module_kanglehost_(host|product|copy))./', $sql, $m)) {
                if (!isset(self::$tables[$m[2]])) throw new \Exception('Missing table');
                if ($m[1] === 'INDEX') return [
                    ['Non_unique'=>0,'Key_name'=>'PRIMARY','Column_name'=>'id','Seq_in_index'=>1,'Sub_part'=>null],
                    ['Non_unique'=>0,'Key_name'=>'binding','Column_name'=>$m[3].'_id','Seq_in_index'=>1,'Sub_part'=>null]
                ];
                return self::$tables[$m[2]];
            }
            throw new \Exception('Unexpected SQL');
        }
        public function execute($sql) {
            if (strpos($sql,'SET SESSION') === 0) return;
            $q = chr(96);
            if (!self::$locked || !preg_match('/^CREATE TABLE .(test_module_kanglehost_(product|host|copy)). /',$sql,$m)
                || isset(self::$tables[$m[1]]) || strpos($sql, 'PRIMARY KEY ('.$q.'id'.$q.')') === false
                || strpos($sql,'UNIQUE KEY '.$q.$m[2].'_id'.$q.' ('.$q.$m[2].'_id'.$q.')') === false) {
                throw new \Exception('Unexpected DDL');
            }
            $rows = [];
            foreach (\server\kanglehost\lib\ModuleSchema::definitions()[$m[2]] as $field=>$spec) {
                if (strpos($sql,$q.$field.$q.' '.$spec)===false) throw new \Exception('Missing field');
                $rows[]=['Field'=>$field,'Type'=>strtok($spec,' '),'Null'=>'NO','Extra'=>$field==='id'?'auto_increment':''];
            }
            self::$tables[$m[1]] = $rows;
            self::$creates++;
        }
        public function getTable() { return 'test_module_kanglehost_copy'; }
        public function where($k,$id) { if ($k !== 'copy_id' || $id !== 7) throw new \Exception('Wrong copy'); return $this; }
        public function find() { return self::$record; }
    }
}
namespace think\facade {
    class Db {
        public static function connect() { return new \think\db\connector\Mysql(); }
        public static function query($sql,$args) { return self::connect()->query($sql,$args); }
        public static function name($name) {
            if ($name !== 'module_kanglehost_copy') throw new \Exception('Unexpected table');
            return self::connect();
        }
    }
}
namespace {
    use think\db\connector\Mysql;
    use server\kanglehost\lib\CopyRepair;
    function config($key, $default=null) { return $key==='database.connections.mysql.prefix' ? 'test_' : []; }
    function app($key) { return null; }
    function verify($ok,$message) {
        if (!$ok) throw new \RuntimeException($message);
        echo "PASS ".$message.PHP_EOL;
    }
    $base=$argv[1]??(__DIR__.'/../kanglehost');
    foreach (['Kanglehost','lib/SchemaException','lib/ModuleSchema','lib/CopyRepair'] as $name) require $base.'/'.$name.'.php';
    $module = new \server\kanglehost\Kanglehost();
    verify($module->metaData() === ['display_name'=>'零零陆康乐虚拟主机','version'=>'1.0.2'],'server metadata');
    verify(CopyRepair::saleCheck(7)['status'] === 400,'no checkout without copy table');
    verify($module->afterCreateFirstServer() && Mysql::$creates===3 && !Mysql::$locked,'first interface creates exactly three tables');
    verify($module->schemaStatus()['ready'] && $module->upgrade('1.0.0') && $module->upgrade('1.0.1') && Mysql::$creates===3,'repeat migration preserves schema');
    verify(CopyRepair::saleCheck(7)['status']===200,'ordinary product available');
    Mysql::$record=['status'=>'failed'];
    verify(CopyRepair::saleCheck(7)['status']===400,'failed copy blocked');
    Mysql::$record=['status'=>'complete'];
    verify(CopyRepair::saleCheck(7)['status']===200,'repaired copy available');
    unset(Mysql::$tables['test_module_kanglehost_copy']);
    verify(CopyRepair::saleCheck(7)['status']===400 && !$module->schemaStatus()['ready'],'missing table blocks sale after installation');
}
