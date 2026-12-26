<?php
// -S отключает сторонний sitecustomize: адаптеру нужны только модули стандартной библиотеки.
// Только для тестов: выполняет исходный SQL через постоянное соединение Python SQLite. Веб-приложение этот файл не загружает.
class TestPDO extends PDO
{
    private $process;private array $pipes=[];private int $last=0;
    public function __construct(string $path,bool $ro=false){$this->process=proc_open(['python3','-S',__DIR__.'/sqlite_bridge.py',$path,$ro?'ro':'rw'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$this->pipes);if(!is_resource($this->process))throw new RuntimeException('Cannot start SQLite adapter');}
    public function rpc(string $sql,array $bind=[],string $op='query'):array{fwrite($this->pipes[0],json_encode(['op'=>$op,'sql'=>$sql,'bind'=>$bind],JSON_THROW_ON_ERROR)."\n");$line=fgets($this->pipes[1]);if($line===false)throw new RuntimeException('SQLite adapter exited');$r=json_decode($line,true,128,JSON_THROW_ON_ERROR);if(isset($r['error']))throw new PDOException($r['error'].' [SQL: '.$sql.']');$this->last=(int)$r['last'];return $r;}
    public function setWebWrite(bool $enabled):void{$this->rpc($enabled?'1':'',[],'web_mode');}
    public function exec(string $statement):int|false{return $this->rpc($statement,[],'batch')['count'];}
    public function script(string $sql):void{$this->rpc($sql,[],'script');}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new TestStatement($this,$query);}
    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs):PDOStatement|false{$s=$this->prepare($query);$s->execute();return $s;}
    public function lastInsertId(?string $name=null):string|false{return (string)$this->last;}
    public function __destruct(){foreach($this->pipes??[]as $p)if(is_resource($p))fclose($p);if(is_resource($this->process))proc_close($this->process);}
}
class TestStatement extends PDOStatement
{
    private array $rows=[];private int $pos=0;private int $count=0;private array $bindings=[];
    public function __construct(private TestPDO $connection,private string $sql){}
    public function bindValue(string|int $param,mixed $value,int $type=PDO::PARAM_STR):bool{
        $key=is_int($param)?$param-1:ltrim($param,':');
        $this->bindings[$key]=match($type){PDO::PARAM_INT=>(int)$value,PDO::PARAM_BOOL=>(int)(bool)$value,PDO::PARAM_NULL=>null,default=>(string)$value};return true;
    }
    public function execute(?array $params=null):bool{$r=$this->connection->rpc($this->sql,$params??$this->bindings);$this->rows=$r['rows'];$this->pos=0;$this->count=$r['count'];return true;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return $this->rows[$this->pos++]??false;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{$r=array_slice($this->rows,$this->pos);$this->pos=count($this->rows);return $r;}
    public function fetchColumn(int $column=0):mixed{$r=$this->fetch();return $r===false?false:(array_key_exists($column,array_values($r))?array_values($r)[$column]:false);}
    public function rowCount():int{return $this->count;}
}
