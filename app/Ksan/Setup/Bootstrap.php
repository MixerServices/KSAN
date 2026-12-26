<?php
declare(strict_types=1);
namespace App\Ksan\Setup;
/** Начальная установка без vendor. Все процессы вызываются массивом аргументов, не через shell. */
final class Bootstrap
{
    public static function run(string $root,array $args): int
    {
        $flags=[];$proxy=null;$input=array_slice($args,1);
        for($i=0;$i<count($input);$i++){
            $arg=$input[$i];
            if($arg==='--proxy'){
                if($proxy!==null||!isset($input[$i+1])||str_starts_with($input[$i+1],'--'))throw new \RuntimeException('Для --proxy нужен адрес.');
                $proxy=$input[++$i];continue;
            }
            if(str_starts_with($arg,'--proxy=')){if($proxy!==null)throw new \RuntimeException('--proxy указан дважды.');$proxy=substr($arg,8);continue;}
            $flags[]=$arg;
        }
        if(in_array('--help',$flags,true)||in_array('-h',$flags,true)){echo "php ksan-install.php [--proxy=scheme://host:port] [--skip-browser] [--register-only] [--prepare-only] [--no-interaction]\nKSAN_INSTALL_PROXY is a private environment alternative to --proxy.\n";return 0;}
        $allowed=['--register-only','--prepare-only','--replace-old-provider','--skip-browser','--no-interaction'];
        foreach($flags as $flag)if(!in_array($flag,$allowed,true))throw new \RuntimeException('Неизвестный параметр установки. См. --help.');
        $register=in_array('--register-only',$flags,true);
        if(!$register&&Environment::applySetupProxy($proxy))echo "Прокси установки задан для этого запуска. Реквизиты скрыты; .env не изменяется.\n";
        if(!$register && ($proxyNames=Environment::normalizeSetupProxies()))echo Environment::setupProxyNotice($proxyNames)."\n";
        $composer=null;
        if(!is_file($root.'/artisan')||!is_file($root.'/bootstrap/providers.php')){
            if($register)throw new \RuntimeException('Не найден установленный Laravel.');
            if(is_file($root.'/composer.json'))throw new \RuntimeException('Неполный или нестандартный Laravel. Установщик не заменяет существующий composer.json шаблоном.');
            $composer=self::composer($root);
            $tmp=sys_get_temp_dir().'/ksan-framework-'.bin2hex(random_bytes(8));
            echo "Подготовка Laravel 13 в отдельной временной папке. Рабочие файлы не перезаписываются.\n";
            try {
                self::process([...$composer,'create-project','laravel/laravel',$tmp,'^13.0','--no-install','--no-scripts','--prefer-dist','--no-interaction'],$root);
                self::copyMissing($tmp,$root);
            }finally{self::remove($tmp);}
        }
        self::register($root,in_array('--replace-old-provider',$flags,true));
        if($register)return 0;
        Environment::prepare($root);
        $composer??=self::composer($root);
        $changed=self::dependencies($root);
        $command=$changed&&is_file($root.'/composer.lock')?['update','laravel/dusk','--with-all-dependencies']:['install'];
        self::process([...$composer,...$command,'--prefer-dist','--no-dev','--no-interaction','--optimize-autoloader'],$root);
        if(in_array('--prepare-only',$flags,true))return 0;
        $command=[PHP_BINARY,$root.'/artisan','ksan:install','--prepared'];
        foreach(['--skip-browser','--no-interaction'] as $flag)if(in_array($flag,$flags,true))$command[]=$flag;
        self::process($command,$root);return 0;
    }
    public static function register(string $root,bool $replace=false): void
    {
        $file=$root.'/bootstrap/providers.php';
        if(!is_file($file)||is_link($file))throw new \RuntimeException('Нужен обычный bootstrap/providers.php Laravel.');
        $old=file_get_contents($file);$new=$old;
        if($replace)$new=preg_replace('/^\h*\\\\?App\\\\Providers\\\\Ksan(?:V[0-9]+)?ServiceProvider::class,?\h*\R/m','',$new);
        if(!str_contains($new,'KsanServiceProvider::class')){
            $count=0;$new=preg_replace('/\];\s*$/',"    App\\Providers\\KsanServiceProvider::class,\n];\n",$new,1,$count);
            if($count!==1)throw new \RuntimeException('Нестандартный providers.php: автоматическое добавление остановлено.');
        }
        if($new!==$old){self::backup($file);self::atomic($file,$new);}
        echo "Провайдер KSAN зарегистрирован.\n";
    }
    public static function dependencies(string $root): bool
    {
        $file=$root.'/composer.json';
        if(is_link($file)||!is_file($file))throw new \RuntimeException('Не найден обычный composer.json.');
        $raw=file_get_contents($file);$data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);$before=$data;
        $data['require']['laravel/dusk']=$data['require']['laravel/dusk']??$data['require-dev']['laravel/dusk']??'^8.0';
        unset($data['require-dev']['laravel/dusk']);
        $skip=$data['extra']['laravel']['dont-discover']??[];
        if(!is_array($skip))throw new \RuntimeException('Некорректный extra.laravel.dont-discover.');
        if(!in_array('*',$skip,true)&&!in_array('laravel/dusk',$skip,true))$skip[]='laravel/dusk';
        $data['extra']['laravel']['dont-discover']=$skip;
        if($data===$before)return false;
        // Сохраняем {} в незатронутых секциях Composer: [] вместо объекта нарушает его схему.
        $document=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
        $document->require=(object)$data['require'];
        if(empty($data['require-dev']))unset($document->{'require-dev'});else $document->{'require-dev'}=(object)$data['require-dev'];
        $document->extra??=new \stdClass;$document->extra->laravel??=new \stdClass;
        $document->extra->laravel->{'dont-discover'}=$skip;
        self::backup($file);self::atomic($file,json_encode($document,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");return true;
    }
    private static function composer(string $root): array
    {
        $explicit=getenv('KSAN_COMPOSER_BINARY');
        $candidates=$explicit?[$explicit]:[$root.'/composer.phar',...array_map(fn($p)=>rtrim($p,'/').'/composer',explode(PATH_SEPARATOR,getenv('PATH')?:''))];
        foreach($candidates as $path)if(is_file($path)&&(is_executable($path)||str_ends_with($path,'.phar')))
            return str_ends_with($path,'.phar')?[PHP_BINARY,$path]:[$path];
        throw new \RuntimeException('Не найден Composer. Установите его один раз на сервере либо задайте KSAN_COMPOSER_BINARY (путь без аргументов).');
    }
    private static function process(array $command,string $root): void
    {
        $isComposer = isset($command[1],$command[2])
            && str_ends_with((string)$command[1],'.phar')
            && in_array((string)$command[2],['create-project','install','update','require'],true);
        // Composer has no supported "http.timeout" config key. Raise PHP's
        // stream timeout for Composer subprocesses; curl transport uses its
        // own defaults and failed Composer runs are retried by this bootstrap.
        $createProjectTarget = $isComposer && ($command[2]??'')==='create-project' ? ($command[4]??null) : null;
        if($isComposer)array_splice($command,1,0,['-d','default_socket_timeout=60']);
        $attempts = $isComposer ? max(1,min(8,(int)(getenv('KSAN_COMPOSER_RETRIES')?:5))) : 1;
        $delay = max(1,min(60,(int)(getenv('KSAN_COMPOSER_RETRY_DELAY')?:5)));
        for($attempt=1;$attempt<=$attempts;$attempt++){
            // create-project leaves a partial directory after a network failure.
            // Remove only its unique /tmp staging target before retrying.
            if($createProjectTarget!==null && $attempt>1){
                $target=$createProjectTarget;
                if(is_string($target) && str_starts_with($target,sys_get_temp_dir().DIRECTORY_SEPARATOR)
                    && basename($target)!=='' && !is_link($target)) self::remove($target);
            }
            $process=proc_open($command,[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,$root,null,['bypass_shell'=>true]);
            $code=is_resource($process)?proc_close($process):127;
            if($code===0)return;
            if(!$isComposer || $attempt===$attempts)
                throw new \RuntimeException('Этап установки не завершился (код '.$code.'). Исправьте указанную выше причину и повторите ту же команду.');
            $wait=min(60,$delay*(2**($attempt-1)));
            fwrite(STDERR,"[KSAN] Composer: попытка {$attempt}/{$attempts} завершилась ошибкой (код {$code}). Повтор через {$wait} сек. Прокси установки сохраняется.\n");
            sleep($wait);
        }
        throw new \RuntimeException('Composer: исчерпаны повторные попытки.');
    }
    private static function copyMissing(string $source,string $target): void
    {
        foreach(new \DirectoryIterator($source) as $item){
            if($item->isDot()||$item->getFilename()==='.git')continue;
            if($item->isLink())throw new \RuntimeException('Шаблон содержит символическую ссылку.');
            $to=$target.'/'.$item->getFilename();
            if(is_link($to))throw new \RuntimeException('Символическая ссылка в пути установки.');
            if($item->isDir()){
                if(!file_exists($to)&&!mkdir($to,0755))throw new \RuntimeException('Нет прав создать каталог Laravel.');
                if(!is_dir($to))throw new \RuntimeException('Файл мешает созданию каталога Laravel.');
                self::copyMissing($item->getPathname(),$to);
            }elseif(!file_exists($to)&&!copy($item->getPathname(),$to))throw new \RuntimeException('Не удалось скопировать файл Laravel.');
        }
    }
    private static function remove(string $path): void
    {
        if(!is_dir($path)||is_link($path))return;
        foreach(new \DirectoryIterator($path) as $f){if($f->isDot())continue;if($f->isDir()&&!$f->isLink())self::remove($f->getPathname());else @unlink($f->getPathname());}
        @rmdir($path);
    }
    private static function backup(string $file): void
    { $backup=$file.'.ksan-'.gmdate('YmdHis').'-'.bin2hex(random_bytes(3)).'.bak';if(!copy($file,$backup))throw new \RuntimeException('Не удалось сохранить резервную копию настройки.');chmod($backup,0600); }
    private static function atomic(string $file,string $data): void
    {
        $tmp=$file.'.ksan-tmp-'.bin2hex(random_bytes(4));
        try{if(file_put_contents($tmp,$data,LOCK_EX)!==strlen($data))throw new \RuntimeException('Ошибка записи настройки.');chmod($tmp,fileperms($file)&0777);if(!rename($tmp,$file))throw new \RuntimeException('Ошибка замены настройки.');}
        finally{if(is_file($tmp))unlink($tmp);}
    }
}
