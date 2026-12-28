<?php
// In-memory V10 adapter for isolated lifecycle checks. No persistent connection.
namespace think\facade {
    class Db {
        public static $rows=[],$locked=false,$busy=false,$locks=0;
        public static function connect(){return new self();}
        public static function name($table){return new \MemoryQuery($table);}
        public static function query($sql,$args=[]){
            if(strpos($sql,'GET_LOCK')!==false){self::$locks++;if(self::$busy)return [['acquired'=>0]];self::$locked=true;return [['acquired'=>1]];}
            if(strpos($sql,'RELEASE_LOCK')!==false){self::$locked=false;return [];}
            if(strpos($sql,'SELECT 1 FROM information_schema.TABLES')===0)return [[1]];
            if (strpos($sql,'SHOW COLUMNS FROM `module_kanglehost_host`')===0) return array_map(function($field){return ['Field'=>$field];},array_keys(\server\kanglehost\lib\ModuleSchema::definitions()['host']));
            if(strpos($sql,'SHOW TABLES LIKE')===0) return strpos($sql,'module_kanglehost_')!==false ? [[1]] : [];
            if(strpos($sql,'SELECT TABLE_NAME, ENGINE')===0) return [['ENGINE'=>'InnoDB']];
            if(preg_match('/SHOW (FULL COLUMNS|INDEX) FROM .module_kanglehost_(host|product)./', $sql, $matches)){
                $kind=$matches[2];
                if($matches[1]==='INDEX') return [
                    ['Non_unique'=>0,'Key_name'=>'PRIMARY','Column_name'=>'id','Seq_in_index'=>1,'Sub_part'=>null],
                    ['Non_unique'=>0,'Key_name'=>'binding','Column_name'=>$kind.'_id','Seq_in_index'=>1,'Sub_part'=>null],
                ];
                $rows=[];
                foreach(\server\kanglehost\lib\ModuleSchema::definitions()[$kind] as $key=>$definition){
                    $rows[]=['Field'=>$key,'Type'=>strtok($definition,' '),'Null'=>'NO','Extra'=>$key==='id'?'auto_increment':''];
                }
                return $rows;
            }
            throw new \RuntimeException('Unexpected SQL');
        }
    }
}
namespace {
    use think\facade\Db;
    class MemoryQuery {
        private $table,$where=[],$sets=[];
        function __construct($table){$this->table=$table;}
        function getTable(){return $this->table;}
        function where($key,$value){$this->where[$key]=$value;return $this;}
        function whereIn($key,$values){$this->sets[$key]=$values;return $this;}
        function column($key){return array_column(array_filter(Db::$rows[$this->table]??[],function($r){return $this->matches($r);}),$key);}
        private function matches($row){foreach($this->sets as $k=>$set)if(!in_array($row[$k]??null,$set,true))return false;foreach($this->where as $key=>$value)if(($row[$key]??null)!=$value)return false;return true;}
        function find(){foreach(Db::$rows[$this->table]??[] as $row)if($this->matches($row))return $row;return null;}
        function value($field){return $this->find()[$field]??null;}
        function insert($row){Db::$rows[$this->table][]=$row;return 1;}
        function update($data){$n=0;foreach(Db::$rows[$this->table] as &$row)if($this->matches($row)){$row=array_merge($row,$data);$n++;}return $n;}
        function delete(){Db::$rows[$this->table]=array_values(array_filter(Db::$rows[$this->table]??[],function($row){return !$this->matches($row);}));return 1;}
    }
    function aes_password_encode($value){return 'synthetic:'.base64_encode($value);}
    function aes_password_decode($value){return base64_decode(substr($value,10));}
    function password_decrypt($value){return aes_password_decode($value);}
}
