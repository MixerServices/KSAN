<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** Общие публичные ответы и личные ответы хранятся отдельно; файлы находятся вне public. */
final class FileCache
{
    public function __construct(private string $path,private int $maxBytes=134217728)
    {
        foreach([$path,$path.'/data',$path.'/locks'] as $dir){
            if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('CACHE_DIRECTORY');
        }
    }
    private function file(string $key): string {return $this->path.'/data/'.hash('sha256',$key).'.json';}
    public function get(string $key): ?array
    {
        $file=$this->file($key);if(!is_file($file))return null;
        $raw=@file_get_contents($file);if($raw===false||strlen($raw)>524288)return null;
        $r=json_decode($raw,true);
        if(!is_array($r)||($r['expires']??0)<=time()||!is_array($r['value']??null)){@unlink($file);return null;}
        return $r['value'];
    }
    public function put(string $key,array $value,int $ttl): void
    {
        if($ttl<=0)return;
        $raw=Text::json(['expires'=>time()+$ttl,'value'=>$value]);if(strlen($raw)>524288)return;
        $file=$this->file($key);$tmp=$file.'.'.bin2hex(random_bytes(6)).'.tmp';
        if(file_put_contents($tmp,$raw,LOCK_EX)===false)throw new RuntimeException('CACHE_WRITE');
        chmod($tmp,0600);
        if(!rename($tmp,$file)){@unlink($tmp);throw new RuntimeException('CACHE_WRITE');}
        // Уборка выполняется редко, а также отдельной командой по расписанию.
        if(random_int(1,50)===1)$this->prune();
    }
    /** Блокировка автоматически снимается ОС при падении PHP. Ожидающий запрос не запускает дубль ИИ. */
    public function lock(string $key,int $waitSeconds=0,?callable $heartbeat=null): mixed
    {
        // Фиксированное число полос исключает бесконечное накопление lock-файлов от разных запросов.
        $prefix=explode(':',$key,2)[0];
        if(!in_array($prefix,['actor','query','answer','merge','doctor'],true))$prefix='other';
        $stripe=$prefix.'-'.substr(hash('sha256',$key),0,3);
        $fp=fopen($this->path.'/locks/'.$stripe.'.lock','c');if(!$fp)throw new RuntimeException('CACHE_LOCK');
        $until=microtime(true)+max(0,$waitSeconds);$beat=0;
        do{
            if(flock($fp,LOCK_EX|LOCK_NB))return $fp;
            if($heartbeat && microtime(true)-$beat>=2){$heartbeat();$beat=microtime(true);}
            if(microtime(true)>=$until)break;
            usleep(150000);
        }while(true);
        fclose($fp);return null;
    }
    public function unlock(mixed $fp): void {if(is_resource($fp)){flock($fp,LOCK_UN);fclose($fp);}}
    /** Lock-файлы не удаляются: удаление активного inode нарушило бы single-flight. */
    public function prune(bool $all=false): array
    {
        $rows=[];$deleted=0;$size=0;
        foreach(glob($this->path.'/data/*')?:[] as $f){
            $mtime=filemtime($f)?:0;
            if(str_ends_with($f,'.tmp')){if($mtime<time()-600){@unlink($f);$deleted++;}continue;}
            $r=json_decode(@file_get_contents($f)?:'null',true);
            if($all||!is_array($r)||($r['expires']??0)<=time()){@unlink($f);$deleted++;continue;}
            $bytes=filesize($f)?:0;$size+=$bytes;$rows[]=['path'=>$f,'size'=>$bytes,'mtime'=>$mtime];
        }
        usort($rows,fn($a,$b)=>$a['mtime']<=>$b['mtime']);
        foreach($rows as $r){if($size<=$this->maxBytes)break;if(@unlink($r['path'])){$size-=$r['size'];$deleted++;}}
        return ['bytes'=>$size,'deleted'=>$deleted];
    }
}
