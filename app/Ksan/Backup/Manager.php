<?php
declare(strict_types=1);
namespace App\Ksan\Backup;
use App\Ksan\SecretFiles as PrivateFiles;
/** Приватная дисковая очередь: исполнитель — ksan:backups:work (планировщик Laravel). */
final class Manager
{
    public function __construct(private string $project,private string $root,private array $resources,private array $options=[],private ?\Closure $snapshot=null,private array $mainDatabase=[],private ?\App\Ksan\Parser\Vault $vault=null) {}
    public function __debugInfo(): array {return ['backup'=>'private'];}
    public function __serialize(): array {throw new \LogicException('BACKUP_NOT_SERIALIZABLE');}
    public function limit(): int {return max(1,min(500,(int)($this->options['max_gb']??50)))*1073741824;}
    private function id(string $id): string {if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \RuntimeException('BACKUP_NOT_FOUND');return $id;}
    private function path(string $id,string $suffix): string {return $this->root.'/'.$this->id($id).$suffix;}
    private function write(array $job): void {PrivateFiles::write($this->path($job['id'],'.json'),json_encode($job,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));}
    public function get(string $id): array
    {
        $file=$this->path($id,'.json');if(is_link($file)||!is_file($file)||filesize($file)>65536)throw new \RuntimeException('BACKUP_NOT_FOUND');
        try{$job=json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new \RuntimeException('BACKUP_RECORD');}
        if(!is_array($job)||($job['id']??null)!==$id)throw new \RuntimeException('BACKUP_RECORD');return $job;
    }
    public function all(): array
    {
        PrivateFiles::directory($this->root);$jobs=[];
        foreach(glob($this->root.'/*.json')?:[] as $path){$id=basename($path,'.json');if(!preg_match('/^[a-f0-9]{32}$/D',$id))continue;try{$jobs[]=$this->get($id);}catch(\Throwable){}}
        usort($jobs,fn($a,$b)=>strcmp($b['created_at'],$a['created_at']));return $jobs;
    }
    public function queue(int $actor,#[\SensitiveParameter] string $password,string $initial='queued'): array
    {
        EncryptedArchive::password($password);if(!$this->vault)throw new \RuntimeException('BACKUP_VAULT_REQUIRED');
        PrivateFiles::directory($this->root);$lock=$this->lock('queue');
        try{
            $active=array_filter($this->all(),fn($j)=>in_array($j['status'],['queued','running','uploading'],true));if(count($active)>=3)throw new \RuntimeException('BACKUP_QUEUE_FULL');
            $job=['id'=>bin2hex(random_bytes(16)),'actor_id'=>$actor,'status'=>$initial,'created_at'=>gmdate('c'),'kind'=>'created','error'=>null];$secret=$this->path($job['id'],'.secret');PrivateFiles::write($secret,$this->vault->encrypt($password));try{$this->write($job);}catch(\Throwable $e){@unlink($secret);throw $e;}return $job;
        }finally{$this->unlock($lock);}
    }
    public function queueImport(string $source,int $actor,#[\SensitiveParameter] string $password): array
    {
        if(!is_file($source)||filesize($source)>max(1,(int)($this->options['upload_mb']??2048))*1048576)throw new \RuntimeException('BACKUP_UPLOAD_LIMIT');
        $job=$this->queue($actor,$password,'uploading');$lock=$this->lock($job['id']);
        try{
            $target=$this->path($job['id'],'.upload');
            if(!copy($source,$target))throw new \RuntimeException('BACKUP_WRITE');chmod($target,0600);
            $job['kind']='imported';$job['status']='queued';$this->write($job);return $job;
        }catch(\Throwable $e){$job['status']='failed';$job['error']='BACKUP_UPLOAD_FAILED';$this->write($job);@unlink($this->path($job['id'],'.secret'));@unlink($this->path($job['id'],'.upload'));throw $e;}
        finally{$this->unlock($lock);}
    }
    private function lock(string $name,bool $wait=true)
    {
        PrivateFiles::directory($this->root);$path=$this->root.'/'.$name.'.lock';if(is_link($path))throw new \RuntimeException('BACKUP_UNSAFE_PATH');
        $old=umask(0077);$fp=fopen($path,'c');umask($old);if(!$fp)throw new \RuntimeException('BACKUP_LOCK');chmod($path,0600);
        if(!flock($fp,LOCK_EX|($wait?0:LOCK_NB))){fclose($fp);return null;}return $fp;
    }
    private function unlock($fp): void {if(is_resource($fp)){flock($fp,LOCK_UN);fclose($fp);}}
    private function excluded(string $relative,string $absolute): bool
    {
        if($absolute===$this->root||str_starts_with($absolute,$this->root.'/'))return true;
        foreach($this->options['exclude_paths']??[] as $path)if($path!==''&&($absolute===$path||str_starts_with($absolute,rtrim($path,'/').'/')))return true;
        foreach(['.git','.svn','bootstrap/cache','storage/framework/cache','storage/framework/views','storage/framework/sessions','storage/framework/testing','storage/app/private/ksan/cache'] as $prefix)if($relative===$prefix||str_starts_with($relative,$prefix.'/'))return true;
        foreach(explode('/',$relative) as $part)if(in_array($part,['.cache','.thumb-cache','.render-cache','Cache','Cache_Data','Code Cache','GPUCache','ShaderCache','GrShaderCache','DawnCache','Crashpad','tmp','temp'],true))return true;
        $base=basename($relative);
        if(str_ends_with($base,'.lock')&&(str_starts_with($relative,'storage/')||str_contains('/'.$relative,'/locks/')||str_contains('/'.$relative,'/profiles/')))return true;
        return preg_match('/(?:-wal|-shm|-journal|\.tmp(?:-[a-z0-9]+)?)$/D',$base)===1||str_starts_with($base,'Singleton')||in_array($base,['DevToolsActivePort','LOCK','lockfile'],true);
    }
    /** Не следуем симлинкам. Они перечисляются в manifest для ручного восстановления. */
    private function collect(string $directory,string $prefix,array &$seen,array &$links): array
    {
        $files=[];$walk=function(string $path,string $relative)use(&$walk,&$files,&$seen,&$links,$prefix){
            if($this->excluded($relative,$path))return;
            if(is_link($path)){$links[]=['name'=>$prefix.'/'.$relative,'target'=>readlink($path)];return;}
            if(is_dir($path)){$items=scandir($path);if($items===false)throw new \RuntimeException('BACKUP_READ');foreach($items as $item)if($item!=='.'&&$item!=='..')$walk($path.'/'.$item,ltrim($relative.'/'.$item,'/'));return;}
            if(!is_file($path))throw new \RuntimeException('BACKUP_SPECIAL_FILE');
            if(isset($seen[$path]))return;$seen[$path]=$prefix.'/'.$relative;$files[]=['path'=>$path,'name'=>Archive::name($prefix.'/'.$relative)];
            if(count($seen)>Archive::MAX_FILES)throw new \RuntimeException('BACKUP_FILE_LIMIT');
        };
        if(is_dir($directory))$walk($directory,'');else $walk($directory,basename($directory));return $files;
    }
    private function sqlite(string $source,string $target): void
    {
        if($this->snapshot){($this->snapshot)($source,$target);return;}
        $db=\App\Ksan\Db::open($source);$db->run('VACUUM INTO ?',[$target]);
        $copy=\App\Ksan\Db::open($target,true);if($copy->value('PRAGMA quick_check')!=='ok')throw new \RuntimeException('BACKUP_SQLITE_CHECK');chmod($target,0600);
    }
    private function dump(string $stage,float $deadline): ?array
    {
        $config=$this->mainDatabase;$driver=$config['driver']??'sqlite';if($driver==='sqlite')return null;
        if(!in_array($driver,['mysql','mariadb','pgsql'],true))throw new \RuntimeException('BACKUP_DATABASE_UNSUPPORTED');
        if(!class_exists(\Symfony\Component\Process\Process::class))throw new \RuntimeException('BACKUP_DUMP_TOOL');
        $file=$stage.'/laravel-database.sql';$env=[];
        if($driver==='pgsql'){
            $args=['pg_dump','--no-password','--format=plain','--no-owner','--no-acl','--host='.(string)($config['host']??'localhost'),'--port='.(string)($config['port']??5432),'--username='.(string)($config['username']??''),'--dbname='.(string)($config['database']??'')];$env['PGPASSWORD']=(string)($config['password']??'');
        }else{
            $args=['mysqldump','--single-transaction','--quick','--hex-blob','--routines','--events','--triggers','--no-tablespaces','--host='.(string)($config['host']??'localhost'),'--port='.(string)($config['port']??3306),'--user='.(string)($config['username']??'')];
            if(!empty($config['unix_socket']))$args[]='--socket='.$config['unix_socket'];$args[]='--';$args[]=(string)($config['database']??'');$env['MYSQL_PWD']=(string)($config['password']??'');
        }
        $out=fopen($file,'xb');if(!$out)throw new \RuntimeException('BACKUP_WRITE');chmod($file,0600);$size=0;
        try{
            $process=new \Symfony\Component\Process\Process($args,null,$env,null,max(1,$deadline-microtime(true)));
            $process->run(function($type,$chunk)use($out,&$size,$process){
                if($type!==\Symfony\Component\Process\Process::OUT)return;$size+=strlen($chunk);if($size>$this->limit())throw new \RuntimeException('BACKUP_SIZE_LIMIT');
                $offset=0;while($offset<strlen($chunk)){$n=fwrite($out,substr($chunk,$offset));if(!$n)throw new \RuntimeException('BACKUP_WRITE');$offset+=$n;}
                // Не сохраняем полный дамп дополнительно в памяти Symfony Process.
                $process->clearOutput();$process->clearErrorOutput();
            });
            if(!$process->isSuccessful())throw new \RuntimeException('BACKUP_DUMP_FAILED');
        }catch(\Throwable $e){if(isset($process)&&$process->isRunning())$process->stop(1);throw new \RuntimeException(str_starts_with($e->getMessage(),'BACKUP_')?$e->getMessage():'BACKUP_DUMP_FAILED');}
        finally{fclose($out);}
        return ['path'=>$file,'name'=>'external/laravel_database/database.sql'];
    }
    public function run(string $id): array
    {
        $this->id($id);$global=$this->lock('worker',false);if(!$global)throw new \RuntimeException('BACKUP_WORKER_BUSY');$lock=$this->lock($id,false);$stage=$this->root.'/.work-'.$id;$part=$this->path($id,'.part');$encrypted=$this->path($id,'.encrypted.part');
        try{
            if(!$lock)throw new \RuntimeException('BACKUP_WORKER_BUSY');$job=$this->get($id);if($job['status']!=='queued')return $job;
            $job['status']='running';$job['started_at']=gmdate('c');$this->write($job);
            $deadline=microtime(true)+max(60,min(14400,(int)($this->options['timeout']??3600)));
            $check=static function()use($deadline){if(microtime(true)>=$deadline)throw new \RuntimeException('BACKUP_TIMEOUT');};
            try{
                $secret=$this->path($id,'.secret');if(!$this->vault||is_link($secret)||!is_file($secret))throw new \RuntimeException('BACKUP_SECRET_MISSING');$password=$this->vault->decrypt(file_get_contents($secret));
                if(($job['kind']??'')==='imported'){
                    $source=$this->path($id,'.upload');
                    (new EncryptedArchive)->decrypt($source,$part,$password,$this->limit(),$check);
                    $manifest=(new Archive)->verify($part,$this->limit(),$check);
                    $job['sha256']=hash_file('sha256',$source);$job['bytes']=filesize($source);$job['files']=count($manifest['files']);$job['uncompressed_bytes']=$manifest['uncompressed_bytes'];
                    if(!rename($source,$this->path($id,'.ksan')))throw new \RuntimeException('BACKUP_WRITE');
                    $job['status']='ready';$job['finished_at']=gmdate('c');$this->write($job);return $job;
                }
                $project=realpath($this->project);if(!$project||!is_file($project.'/.env'))throw new \RuntimeException('BACKUP_ENV_MISSING');
                PrivateFiles::directory($stage);$seen=[];$links=[];$files=$this->collect($project,'project',$seen,$links);$mapping=[];
                // Единственное разрешённое разыменование симлинка внутри проекта: явно запрошенный .env.
                // Остальные ссылки не обходятся, чтобы не копировать произвольные области сервера.
                if(is_link($project.'/.env')){
                    $env=realpath($project.'/.env');if(!$env||!is_file($env))throw new \RuntimeException('BACKUP_ENV_MISSING');
                    $files[]=['path'=>$env,'name'=>'project/.env'];$seen[$env]='project/.env';
                    $links=array_values(array_filter($links,fn($link)=>$link['name']!=='project/.env'));
                }
                foreach($this->resources as $alias=>$path){
                    if(!preg_match('/^[a-z_]+$/D',$alias))throw new \RuntimeException('BACKUP_RESOURCE');
                    if(!is_string($path)||$path===''||$path===':memory:')throw new \RuntimeException('BACKUP_RESOURCE');
                    $real=realpath($path);if(!$real){if(in_array($alias,['catalog','state','laravel_sqlite'],true))throw new \RuntimeException('BACKUP_RESOURCE_MISSING');continue;}
                    if($real===$project||str_starts_with($real,$project.'/'))$mapping[$alias]='project/'.ltrim(substr($real,strlen($project)),'/');
                    elseif(isset($seen[$real]))$mapping[$alias]=$seen[$real];
                    else{$mapping[$alias]='external/'.$alias.(is_file($real)?'/'.basename($real):'');$files=array_merge($files,$this->collect($real,'external/'.$alias,$seen,$links));}
                }
                $snapshots=[];
                foreach($files as $i=>$file){
                    $check();$fp=fopen($file['path'],'rb');if(!$fp)throw new \RuntimeException('BACKUP_READ');$header=fread($fp,16);fclose($fp);
                    if($header==="SQLite format 3\0"){$snapshot=$stage.'/db-'.$i.'.sqlite';$this->sqlite($file['path'],$snapshot);$files[$i]['path']=$snapshot;$snapshots[]=['name'=>$file['name'],'at'=>gmdate('c')];}
                }
                $dump=$this->dump($stage,$deadline);if($dump)$files[]=$dump;
                $metadata=['scope'=>'Project files + configured KSAN storage + default Laravel database','database_driver'=>$this->mainDatabase['driver']??'sqlite','resources'=>$mapping,'sqlite_snapshots'=>$snapshots,'symlinks'=>$links,
                    'consistency'=>'Each SQLite database is a separate consistent snapshot, not one atomic multi-database/application snapshot. Quiesce writers for disaster-recovery consistency.',
                    'excludes'=>'Backups themselves; known cache/temp directories; Laravel sessions/views/cache; browser caches/locks; SQLite WAL/SHM (merged into snapshots); VCS metadata. External services are not copied.'];
                $manifest=(new Archive)->create($part,$files,$metadata,$this->limit(),$check);
                (new Archive)->verify($part,$this->limit(),$check);
                (new EncryptedArchive)->encrypt($part,$encrypted,$password,$this->limit(),$check);
                $job['sha256']=hash_file('sha256',$encrypted);$job['bytes']=filesize($encrypted);$job['files']=count($manifest['files']);$job['uncompressed_bytes']=$manifest['uncompressed_bytes'];
                if(!rename($encrypted,$this->path($id,'.ksan')))throw new \RuntimeException('BACKUP_WRITE');
                $job['status']='ready';$job['finished_at']=gmdate('c');$this->write($job);
            }catch(\Throwable $e){
                $job['status']='failed';$job['error']=preg_match('/^BACKUP_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'BACKUP_FAILED';$job['finished_at']=gmdate('c');$this->write($job);
            }
            return $job;
        }finally{if(isset($password)&&is_string($password))sodium_memzero($password);foreach([$part,$encrypted] as $temporary)if(is_file($temporary))@unlink($temporary);if(isset($job)&&in_array($job['status'],['ready','failed'],true)){@unlink($this->path($id,'.secret'));@unlink($this->path($id,'.upload'));}$this->removeTree($stage);$this->unlock($lock);$this->unlock($global);}
    }
    public function work(): array
    {
        PrivateFiles::write($this->root.'/worker-heartbeat.json',json_encode(['at'=>gmdate('c')]));
        // После аварийного завершения процесса не считаем неполный архив готовым.
        foreach($this->all() as $job){
            if(in_array($job['status'],['running','uploading'],true)&&time()-strtotime($job['started_at']??$job['created_at'])>max(60,(int)($this->options['timeout']??3600))+60){
                $lock=$this->lock($job['id'],false);if($lock){try{$fresh=$this->get($job['id']);if(in_array($fresh['status'],['running','uploading'],true)){$fresh['status']='failed';$fresh['error']='BACKUP_INTERRUPTED';$fresh['finished_at']=gmdate('c');$this->write($fresh);@unlink($this->path($job['id'],'.secret'));@unlink($this->path($job['id'],'.encrypted.part'));@unlink($this->path($job['id'],'.part'));@unlink($this->path($job['id'],'.upload'));$this->removeTree($this->root.'/.work-'.$job['id']);}}finally{$this->unlock($lock);}}
            }
        }
        foreach(array_reverse($this->all()) as $job)if($job['status']==='queued')return $this->run($job['id']);return [];
    }
    public function heartbeat(): ?string
    { $p=$this->root.'/worker-heartbeat.json';if(!is_file($p)||is_link($p))return null;$data=json_decode(file_get_contents($p),true);return is_string($data['at']??null)?$data['at']:null; }
    public function download(string $id): string
    {
        $job=$this->get($id);$path=$this->path($id,'.ksan');if($job['status']!=='ready'||is_link($path)||!is_file($path))throw new \RuntimeException('BACKUP_NOT_READY');
        if((int)filesize($path)!==(int)$job['bytes'])throw new \RuntimeException('BACKUP_CHECKSUM');return $path;
    }
    public function import(string $source,int $actor,#[\SensitiveParameter] string $password): array
    { $job=$this->queueImport($source,$actor,$password);return $this->run($job['id']); }
    public function extract(string $id,string $destination,#[\SensitiveParameter] string $password): void
    {
        $this->extractFile($this->download($id),$destination,$password);
    }
    /** Restores a transferred archive without its old metadata or the old APP_KEY. */
    public function extractFile(string $source,string $destination,#[\SensitiveParameter] string $password): void
    {
        PrivateFiles::directory($this->root);$temp=$this->root.'/.extract-'.bin2hex(random_bytes(16));
        try{(new EncryptedArchive)->decrypt($source,$temp,$password,$this->limit());(new Archive)->extract($temp,$destination,$this->limit());}
        finally{if(is_file($temp))@unlink($temp);}
    }
    public function delete(string $id): void
    {
        $lock=$this->lock($this->id($id),false);if(!$lock)throw new \RuntimeException('BACKUP_WORKER_BUSY');
        try{$job=$this->get($id);if($job['status']==='running')throw new \RuntimeException('BACKUP_WORKER_BUSY');foreach(['.ksan','.part','.encrypted.part','.secret','.upload','.json'] as $suffix){$p=$this->path($id,$suffix);if(is_link($p))throw new \RuntimeException('BACKUP_UNSAFE_PATH');if(is_file($p)&&!unlink($p))throw new \RuntimeException('BACKUP_DELETE');}$this->removeTree($this->root.'/.work-'.$id);}
        finally{$this->unlock($lock);}
    }
    private function removeTree(string $dir): void
    {
        if(!is_dir($dir)||is_link($dir))return;foreach(scandir($dir)?:[] as $name){if($name==='.'||$name==='..')continue;$p=$dir.'/'.$name;if(is_dir($p)&&!is_link($p))$this->removeTree($p);else @unlink($p);}@rmdir($dir);
    }
}
