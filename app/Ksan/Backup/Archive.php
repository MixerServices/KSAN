<?php
declare(strict_types=1);
namespace App\Ksan\Backup;
/** Потоковый tar.gz без внешних программ, unserialize и распаковки непроверенных путей. */
final class Archive
{
    public const MANIFEST='KSAN-BACKUP.json';
    public const MAX_FILES=200000;
    public static function name(string $name): string
    {
        if($name===''||strlen($name)>4096||preg_match('/[\x00-\x1f\x7f\\\\:]/',$name)||$name[0]==='/'||array_intersect(explode('/',$name),['','.','..']))throw new \RuntimeException('BACKUP_UNSAFE_NAME');
        if($name!==self::MANIFEST&&!str_starts_with($name,'project/')&&!preg_match('~^external/[a-z_]+/.+~D',$name))throw new \RuntimeException('BACKUP_UNSAFE_NAME');
        return $name;
    }
    private static function header(string $name,int $size,int $mode,string $type='0'): string
    {
        if($size<0||$size>8589934591)throw new \RuntimeException('BACKUP_FILE_TOO_LARGE');
        $prefix='';if(strlen($name)>100){$split=strrpos(substr($name,0,156),'/');if($split===false||strlen(substr($name,$split+1))>100)throw new \RuntimeException('BACKUP_LONG_NAME');$prefix=substr($name,0,$split);$name=substr($name,$split+1);}
        $header=str_pad($name,100,"\0").sprintf('%07o',($mode&0777))."\0".str_repeat("0000000\0",2).sprintf('%011o',$size)."\0".sprintf('%011o',time())."\0".str_repeat(' ',8).$type.str_repeat("\0",100)."ustar\0".'00'.str_repeat("\0",80).str_pad($prefix,155,"\0").str_repeat("\0",12);
        if(strlen($header)!==512)throw new \LogicException('BACKUP_HEADER');
        $sum=array_sum(unpack('C*',$header));return substr_replace($header,sprintf('%06o', $sum)."\0 ",148,8);
    }
    private static function writeBytes($gz,string $data): void
    {
        for($offset=0,$length=strlen($data);$offset<$length;){$n=gzwrite($gz,substr($data,$offset));if(!$n)throw new \RuntimeException('BACKUP_WRITE');$offset+=$n;}
    }
    private static function startFile($gz,string $name,int $size,int $mode): void
    {
        if(strlen($name)>240||strlen(basename($name))>100){
            $record='path='.$name."\n";$length=strlen($record)+2;
            do{$previous=$length;$length=strlen((string)$previous)+1+strlen($record);}while($length!==$previous);
            $pax=$length.' '.$record;self::writeBytes($gz,self::header('PaxHeader',strlen($pax),0600,'x'));self::writeBytes($gz,$pax.str_repeat("\0",(512-strlen($pax)%512)%512));
            $name='pax-file';
        }
        self::writeBytes($gz,self::header($name,$size,$mode));
    }
    public function create(string $path,iterable $files,array $metadata,int $maxBytes,callable $check): array
    {
        if(file_exists($path)||is_link($path))throw new \RuntimeException('BACKUP_EXISTS');
        $gz=@gzopen($path,'wb6');if(!$gz)throw new \RuntimeException('BACKUP_WRITE');chmod($path,0600);$entries=[];$total=0;
        try{
            foreach($files as $file){
                $check();$name=self::name($file['name']);if($name===self::MANIFEST||isset($entries[$name])||count($entries)>=self::MAX_FILES)throw new \RuntimeException('BACKUP_DUPLICATE');
                if(is_link($file['path'])||!is_file($file['path']))throw new \RuntimeException('BACKUP_CHANGED');
                $in=@fopen($file['path'],'rb');if(!$in)throw new \RuntimeException('BACKUP_READ');
                try{
                    $stat=fstat($in);$size=$stat['size'];$total+=$size;if($total>$maxBytes)throw new \RuntimeException('BACKUP_SIZE_LIMIT');
                    self::startFile($gz,$name,$size,(int)$stat['mode']);$hash=hash_init('sha256');$remaining=$size;
                    while($remaining>0){$check();$bytes=fread($in,min(1048576,$remaining));if($bytes===false||$bytes==='')throw new \RuntimeException('BACKUP_CHANGED');$remaining-=strlen($bytes);hash_update($hash,$bytes);self::writeBytes($gz,$bytes);}
                    $after=fstat($in);if($after['size']!==$size||$after['mtime']!==$stat['mtime']||$after['ctime']!==$stat['ctime'])throw new \RuntimeException('BACKUP_CHANGED');
                    self::writeBytes($gz,str_repeat("\0",(512-$size%512)%512));
                    $entries[$name]=['size'=>$size,'sha256'=>hash_final($hash),'mode'=>$stat['mode']&0777];
                }finally{fclose($in);}
            }
            $manifest=['format'=>'ksan-full-v1','created_at'=>gmdate('c'),'files'=>$entries,'uncompressed_bytes'=>$total,'metadata'=>$metadata];
            $bytes=json_encode($manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);if(strlen($bytes)>33554432)throw new \RuntimeException('BACKUP_MANIFEST_LIMIT');
            self::startFile($gz,self::MANIFEST,strlen($bytes),0600);self::writeBytes($gz,$bytes.str_repeat("\0",(512-strlen($bytes)%512)%512).str_repeat("\0",1024));
        }finally{gzclose($gz);}
        return $manifest;
    }
    private static function readBytes($gz,int $count): string
    {
        $out='';while(strlen($out)<$count){$part=@gzread($gz,$count-strlen($out));if(!is_string($part)||$part==='')throw new \RuntimeException('BACKUP_TRUNCATED');$out.=$part;}return $out;
    }
    private static function octal(string $value): int
    { $value=trim($value,"\0 ");if(!preg_match('/^[0-7]{1,12}$/D',$value))throw new \RuntimeException('BACKUP_HEADER');return (int)octdec($value); }
    /** Проверка не извлекает файлов. Ограничения применяются и к распакованному потоку. */
    public function verify(string $path,int $maxBytes,?callable $check=null): array
    { return $this->read($path,$maxBytes,$check??static function(){},null); }
    private function read(string $path,int $maxBytes,callable $check,?string $destination): array
    {
        $gz=@gzopen($path,'rb');if(!$gz)throw new \RuntimeException('BACKUP_READ');$seen=[];$bytesTotal=0;$manifest=null;$pax=null;$headers=0;
        try{
            while(true){
                $check();if(++$headers>self::MAX_FILES*2+2)throw new \RuntimeException('BACKUP_FILE_LIMIT');$h=self::readBytes($gz,512);
                if($h===str_repeat("\0",512)){
                    if(self::readBytes($gz,512)!==$h||!$manifest||$pax!==null)throw new \RuntimeException('BACKUP_TRUNCATED');
                    // Наш формат не допускает скрытый второй архив после завершающих блоков.
                    if(gzread($gz,1)!=='')throw new \RuntimeException('BACKUP_TRAILING_DATA');break;
                }
                $sum=self::octal(substr($h,148,8));$test=substr_replace($h,str_repeat(' ',8),148,8);
                if($sum!==array_sum(unpack('C*',$test))||substr($h,257,5)!=='ustar')throw new \RuntimeException('BACKUP_HEADER');
                $size=self::octal(substr($h,124,12));$type=$h[156];
                $name=rtrim(substr($h,0,100),"\0");$prefix=rtrim(substr($h,345,155),"\0");if($prefix!=='')$name=$prefix.'/'.$name;
                $bytesTotal+=$size;if($bytesTotal>$maxBytes+33554432)throw new \RuntimeException('BACKUP_SIZE_LIMIT');
                if($type==='x'){
                    if($pax!==null||$size>8192)throw new \RuntimeException('BACKUP_HEADER');$raw=self::readBytes($gz,$size);
                    if(!preg_match('/^(\d+) path=(.+)\n$/sD',$raw,$m)||(int)$m[1]!==strlen($raw))throw new \RuntimeException('BACKUP_HEADER');$pax=self::name($m[2]);
                    if($size%512)self::readBytes($gz,512-$size%512);continue;
                }
                if(!in_array($type,["\0",'0'],true))throw new \RuntimeException('BACKUP_LINK_OR_SPECIAL_FILE');
                $name=self::name($pax??$name);$pax=null;
                if(isset($seen[$name])||($name===self::MANIFEST&&$manifest!==null))throw new \RuntimeException('BACKUP_DUPLICATE');
                if($manifest!==null)throw new \RuntimeException('BACKUP_MANIFEST_ORDER');
                if(count($seen)>=self::MAX_FILES&&$name!==self::MANIFEST)throw new \RuntimeException('BACKUP_FILE_LIMIT');
                $mode=self::octal(substr($h,100,8))&0777;$hash=hash_init('sha256');$remaining=$size;$contents='';$out=null;
                if($name===self::MANIFEST&&$size>33554432)throw new \RuntimeException('BACKUP_MANIFEST_LIMIT');
                if($destination!==null){
                    $target=$destination.'/'.$name;self::safeDirectory(dirname($target),$destination);
                    $out=@fopen($target,'xb');if(!$out)throw new \RuntimeException('BACKUP_EXTRACT');chmod($target,($mode&0100)?0700:0600);
                }
                try{
                    while($remaining){$check();$chunk=self::readBytes($gz,min(1048576,$remaining));$remaining-=strlen($chunk);hash_update($hash,$chunk);
                        if($name===self::MANIFEST)$contents.=$chunk;
                        if($out){$offset=0;while($offset<strlen($chunk)){$n=fwrite($out,substr($chunk,$offset));if(!$n)throw new \RuntimeException('BACKUP_EXTRACT');$offset+=$n;}}
                    }
                }finally{if(is_resource($out))fclose($out);}
                if($size%512)self::readBytes($gz,512-$size%512);
                if($name===self::MANIFEST){try{$manifest=json_decode($contents,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new \RuntimeException('BACKUP_MANIFEST_INVALID');}}
                else $seen[$name]=['size'=>$size,'sha256'=>hash_final($hash),'mode'=>$mode];
            }
            if(!is_array($manifest)||($manifest['format']??'')!=='ksan-full-v1'||!is_array($manifest['files']??null)||count($manifest['files'])!==count($seen))throw new \RuntimeException('BACKUP_MANIFEST_INVALID');
            foreach($seen as $name=>$data){$expected=$manifest['files'][$name]??null;if(!is_array($expected)||($expected['size']??null)!==$data['size']||($expected['mode']??null)!==$data['mode']||!is_string($expected['sha256']??null)||!hash_equals($data['sha256'],$expected['sha256']))throw new \RuntimeException('BACKUP_CHECKSUM');}
            if(!isset($seen['project/.env']))throw new \RuntimeException('BACKUP_ENV_MISSING');
            if(array_sum(array_column($seen,'size'))>$maxBytes)throw new \RuntimeException('BACKUP_SIZE_LIMIT');
            if(($manifest['uncompressed_bytes']??null)!==array_sum(array_column($seen,'size'))||!is_array($manifest['metadata']??null)||!is_string($manifest['created_at']??null))throw new \RuntimeException('BACKUP_MANIFEST_INVALID');
            return $manifest;
        }finally{gzclose($gz);}
    }
    private static function safeDirectory(string $directory,string $root): void
    {
        $current=$root;foreach(explode('/',substr($directory,strlen($root)+1)) as $part){if($part==='')continue;$current.='/'.$part;if(is_link($current))throw new \RuntimeException('BACKUP_UNSAFE_NAME');if(!is_dir($current)&&!mkdir($current,0700))throw new \RuntimeException('BACKUP_EXTRACT');}
    }
    /** Только новый каталог. Никогда не заменяет исполняемые файлы работающего приложения. */
    public function extract(string $path,string $destination,int $maxBytes,?callable $check=null): array
    {
        $check??=static function(){};$manifest=$this->verify($path,$maxBytes,$check);
        if(file_exists($destination)||is_link($destination))throw new \RuntimeException('BACKUP_DESTINATION_EXISTS');
        // Не меняем права существующего родительского каталога (например /tmp или /srv).
        $parent=realpath(dirname($destination));if(!$parent||!is_dir($parent)||!is_writable($parent))throw new \RuntimeException('BACKUP_DESTINATION_PARENT');
        if(!mkdir($destination,0700))throw new \RuntimeException('BACKUP_EXTRACT');
        return $this->read($path,$maxBytes,$check,$destination);
    }
}
