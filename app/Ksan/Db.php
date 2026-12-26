<?php
declare(strict_types=1);
namespace App\Ksan;

use PDO;
use RuntimeException;

/** Небольшой слой подготовленных запросов. Пользователь и модель SQL не передают. */
final class Db
{
    private bool $webWrite=false;
    private int $transactionDepth=0;
    public function __construct(public readonly PDO $pdo)
    {
        if (method_exists($pdo, 'createFunction')) {
            $pdo->createFunction('ksan_fold', fn($s)=>Text::key((string)$s), 1);
            $pdo->createFunction('ksan_distance', [Text::class, 'distance'], 4);
            $pdo->createFunction('ksan_web_write', fn()=> $this->webWrite ? 1 : 0, 0);
        } elseif (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('ksan_fold', fn($s)=>Text::key((string)$s), 1);
            $pdo->sqliteCreateFunction('ksan_distance', [Text::class, 'distance'], 4);
            $pdo->sqliteCreateFunction('ksan_web_write', fn()=> $this->webWrite ? 1 : 0, 0);
        }
    }
    /** Флаг задаёт PHP, а не поле HTTP. Триггеры защищают также каскадные операции. */
    public function webWrites(bool $enabled=true): void
    {
        $this->webWrite=$enabled;
        if(method_exists($this->pdo,'setWebWrite'))$this->pdo->setWebWrite($enabled);
    }
    public static function open(string $path, bool $readOnly=false, bool $create=false): self
    {
        if (!$create && !is_file($path)) throw new RuntimeException('CATALOG_NOT_INSTALLED');
        if ($create && !is_dir(dirname($path)) && !mkdir(dirname($path),0700,true) && !is_dir(dirname($path))) {
            throw new RuntimeException('CATALOG_DIRECTORY');
        }
        $name = realpath($path) ?: $path;
        $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_TIMEOUT=>5];
        if ($readOnly) {
            // Флаг драйвера запрещает запись уже при открытии, независимо от поддержки URI в SQLite.
            // Названия драйверных констант учитывают PHP 8.3 и новые классы PDO в PHP 8.4+.
            $flag=defined('Pdo\\Sqlite::ATTR_OPEN_FLAGS')?'Pdo\\Sqlite::ATTR_OPEN_FLAGS':'PDO::SQLITE_ATTR_OPEN_FLAGS';
            $mode=defined('Pdo\\Sqlite::OPEN_READONLY')?'Pdo\\Sqlite::OPEN_READONLY':'PDO::SQLITE_OPEN_READONLY';
            if (!defined($flag)||!defined($mode)) throw new RuntimeException('PDO_SQLITE_REQUIRED');
            $options[constant($flag)]=constant($mode);
        }
        // PDO::connect возвращает Pdo\Sqlite с createFunction начиная с PHP 8.4.
        $pdo=method_exists(PDO::class,'connect')
            ? PDO::connect('sqlite:'.$name,null,null,$options)
            : new PDO('sqlite:'.$name,null,null,$options);
        $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000;');
        if ($readOnly) $pdo->exec('PRAGMA query_only=ON;');
        else $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL;');
        return new self($pdo);
    }
    public function all(string $sql,array $params=[]): array
    {
        $s=$this->statement($sql,$params); return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public function one(string $sql,array $params=[]): ?array { return $this->all($sql,$params)[0]??null; }
    public function value(string $sql,array $params=[]): mixed
    {
        $s=$this->statement($sql,$params);return $s->fetchColumn();
    }
    public function run(string $sql,array $params=[]): int
    {
        $s=$this->statement($sql,$params);return $s->rowCount();
    }
    /** PDO::execute без типов превращает числа в строки: выражения SQLite должны получать верный тип. */
    private function statement(string $sql,array $params): \PDOStatement
    {
        $s=$this->pdo->prepare($sql);
        foreach($params as $key=>$value){
            $type=$value===null?PDO::PARAM_NULL:(is_bool($value)?PDO::PARAM_BOOL:(is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR));
            $s->bindValue(is_int($key)?$key+1:':'.ltrim($key,':'),$value,$type);
        }
        $s->execute();return $s;
    }
    /** Названия полей поступают только из административного белого списка. */
    public function insert(string $table,array $data): int
    {
        foreach (array_merge([$table],array_keys($data)) as $name) {
            if (!preg_match('/^[a-z][a-z0-9_]*$/D',$name)) throw new RuntimeException('INVALID_IDENTIFIER');
        }
        $this->run('INSERT INTO '.$table.' ('.implode(',',array_keys($data)).') VALUES('.self::marks($data).')',array_values($data));
        return (int)$this->pdo->lastInsertId();
    }
    public static function marks(array $a): string { return implode(',',array_fill(0,count($a),'?')); }
    public function transaction(callable $fn,bool $immediate=true): mixed
    {
        $level=$this->transactionDepth++;
        $savepoint='ksan_nested_'.$level;
        try {
            $this->pdo->exec($level?'SAVEPOINT '.$savepoint:($immediate?'BEGIN IMMEDIATE':'BEGIN'));
            try {
                $result=$fn();
                $this->pdo->exec($level?'RELEASE SAVEPOINT '.$savepoint:'COMMIT');
                return $result;
            } catch (\Throwable $e) {
                if($level){$this->pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$this->pdo->exec('RELEASE SAVEPOINT '.$savepoint);}
                else $this->pdo->exec('ROLLBACK');
                throw $e;
            }
        } finally {$this->transactionDepth--;}
    }
}
