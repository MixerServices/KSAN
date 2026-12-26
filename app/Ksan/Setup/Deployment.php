<?php
declare(strict_types=1);
namespace App\Ksan\Setup;
use App\Ksan\{Db,Schema,Indexer,FileCache};
use App\Ksan\Console\Toolkit;
use App\Ksan\Parser\{PrivateFiles,Lease,ParserException};
use App\Ksan\Parser\Browser\{ChromeBinary,DuskDriver};
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/** Один запуск команды; каждый этап Artisan получает свежую конфигурацию в новом PHP-процессе. */
final class Deployment
{
    private string $directory;
    public function __construct(private Command $command,private ?\Closure $invoke=null)
    { $this->directory=storage_path('app/private/ksan/deployment'); }
    public static function lockPath(): string {return OperationLock::projectPath();}
    public function run(string $mode): int
    {
        if(!in_array($mode,['install','upgrade'],true))throw new \InvalidArgumentException('DEPLOY_MODE');
        if(Environment::applySetupProxy($this->command->option('proxy')))$this->command->line('Прокси установки задан для этого запуска; реквизиты скрыты.');
        if($proxyNames=Environment::normalizeSetupProxies())$this->command->warn(Environment::setupProxyNotice($proxyNames));
        if($this->command->option('apply'))return $this->apply($mode);
        $wait=(string)$this->command->option('wait');
        if(!preg_match('/^\d{1,4}$/D',$wait)||(int)$wait>3600)throw new \RuntimeException('--wait должен быть от 0 до 3600 секунд.');
        $lock=OperationLock::acquire(self::lockPath(),true,(int)$wait);
        $stateFile=$this->directory.'/state.json';$old=is_file($stateFile)?json_decode(file_get_contents($stateFile),true):[];
        // A failed/running install is a continuation of the first installation,
        // not an upgrade of a live catalog. Persist this distinction explicitly.
        $resumeInstall=$mode==='install'
            && ($old['mode']??'')==='install'
            && in_array(($old['status']??''),['failed','running'],true);
        $wasDown=app()->isDownForMaintenance();
        $owns=!$wasDown||(in_array($old['status']??'',['failed','running'],true)&&!empty($old['owns_maintenance']));
        $token=bin2hex(random_bytes(24));
        $state=['status'=>'running','mode'=>$mode,'resume_install'=>$resumeInstall,'owns_maintenance'=>$owns,'started_at'=>gmdate('c'),'token'=>$token];
        $write=function() use (&$state,$stateFile): void { PrivateFiles::write($stateFile,json_encode($state,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)); };
        try {
            if($mode==='install')Environment::prepare(base_path());
            elseif(!is_file(base_path('.env')))throw new \RuntimeException('Не найден .env установленного проекта. Обновление не создаёт новый ключ или настройки.');
            $catalogPath=(string)config('ksan.database');
            // SQLite may create a 4 KiB file merely by opening a configured path.
            // File size alone does NOT mean that a KSAN catalog exists.
            $catalogExists=false;
            if(is_file($catalogPath)&&filesize($catalogPath)>0){
                $probe=Db::open($catalogPath,true);
                $catalogExists=(bool)$probe->value("SELECT 1 FROM sqlite_master WHERE type='table' AND name='meta'");
                if(!$catalogExists){
                    $tables=(int)$probe->value("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
                    if($tables>0)throw new \RuntimeException('CATALOG_PARTIAL: файл каталога содержит таблицы, но не имеет служебной таблицы meta. Данные не изменены; требуется диагностика или восстановление.');
                }
            }
            if($catalogExists){
                if($mode==='install'){
                    if(!$resumeInstall){
                        throw new \RuntimeException('CATALOG_EXISTS: обнаружен существующий каталог KSAN, но нет подтверждённого состояния незавершённой первоначальной установки. Данные не изменены. Для существующей системы используйте ksan:upgrade; для продолжения установки повторите именно незавершённую команду.');
                    }
                    $this->command->warn('Обнаружен каталог от незавершённой первоначальной установки. Резервная копия не создаётся; существующие данные сохраняются.');
                }else{
                    $this->command->warn('Обновление существующего каталога: автоматическая резервная копия и запрос пароля отключены. Создавайте резервные копии вручную из административной панели перед обслуживанием, когда это необходимо.');
                }
            }
            $write();
            if($mode==='install'&&!$this->command->option('prepared')&&!class_exists(\Laravel\Dusk\Browser::class))
                $this->process([PHP_BINARY,base_path('ksan-install.php'),'--prepare-only']);
            $this->step('config:clear');
            if(!$wasDown)$this->step('down',['--retry=60']);
            // Не используем optimize:clear: cache:clear удалил бы рабочие lock/rate-limit/queue сигналы.
            foreach(['route:clear','view:clear','event:clear'] as $step)$this->step($step);
            $args=['--apply','--wait='.$wait];
            if($mode==='install'&&$this->command->option('skip-browser'))$args[]='--skip-browser';
            $this->step('ksan:'.$mode,$args,['KSAN_DEPLOY_TOKEN'=>$token]);
            foreach(['config:cache','view:cache','queue:restart','schedule:interrupt'] as $step)$this->step($step);
            if($owns)$this->step('up');
            $state['status']='complete';$state['finished_at']=gmdate('c');unset($state['token']);
            PrivateFiles::write($stateFile,json_encode($state,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
            $this->command->info($mode==='upgrade'?'Обновление завершено. APP_KEY, аккаунты, настройки и данные сохранены.':'Установка завершена. Административная панель: /'.config('ksan.admin.path','contorlPanel'));
            if(!$owns)$this->command->warn('Maintenance был включён до команды; он оставлен включённым.');
            $this->command->line('Supervisor/systemd и планировщик, если уже настроены, продолжают работу. Их системная установка не изменялась.');
            return Command::SUCCESS;
        }catch(\Throwable $e){
            $state['status']='failed';$state['finished_at']=gmdate('c');unset($state['token']);
            try{PrivateFiles::write($stateFile,json_encode($state,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));}catch(\Throwable){}
            $this->command->error($e->getMessage());
            $this->command->warn('Успех не подтверждён. Автоматическое снятие maintenance не выполняется. После устранения причины повторите ту же команду.');
            return Command::FAILURE;
        }finally{$lock->release();}
    }
    private function step(string $name,array $arguments=[],array $environment=[]): void
    {
        $this->command->line('→ '.$name);
        $this->process([PHP_BINARY,base_path('artisan'),$name,...$arguments,'--no-interaction'],$environment);
    }
    private function process(array $arguments,array $environment=[]): void
    {
        if($this->invoke){$code=($this->invoke)($arguments,$environment);}
        else {
            $process=new Process($arguments,base_path(),$environment,null,null);
            $code=$process->run(fn($type,$buffer)=>$this->command->getOutput()->write($buffer));
        }
        if($code!==0)throw new \RuntimeException('Этап завершился с ошибкой (код '.(int)$code.'). Следующие этапы не выполнялись.');
    }
    private function apply(string $mode): int
    {
        $file=$this->directory.'/state.json';$state=is_file($file)?json_decode(file_get_contents($file),true):[];
        $token=(string)getenv('KSAN_DEPLOY_TOKEN');
        if($token===''||($state['status']??'')!=='running'||($state['mode']??'')!==$mode||!hash_equals((string)($state['token']??''),$token))
            throw new \RuntimeException('--apply — внутренний этап. Запустите обычную команду без этого параметра.');
        foreach(['pdo_sqlite','mbstring','fileinfo','sodium'] as $extension)if(!extension_loaded($extension))throw new \RuntimeException('Нужно расширение PHP '.$extension.' для CLI и PHP-FPM.');
        if(!config('app.key')){
            if($mode!=='install')throw new \RuntimeException('APP_KEY отсутствует. Обновление не генерирует новый ключ.');
            Environment::assertKeyMayBeCreated([config('ksan.database'),config('ksan.state_database'),config('ksan-parser.database'),storage_path('app/private/ksan/system-settings.enc')]);
            if($this->command->call('key:generate',['--force'=>true])!==0)throw new \RuntimeException('Не удалось создать APP_KEY для новой установки.');
        }
        // Применяем настройки после подготовки ключа, не на bootstrap пустой установки.
        app(\App\Ksan\Admin\SystemSettings::class)->apply();
        $leases=$this->parserLocks((int)$this->command->option('wait'));
        try {
            $this->snapshot();
            if($mode==='install'){
                $this->prepareSqlite();
                if($this->command->call('migrate',['--force'=>true])!==0)throw new \RuntimeException('Не завершились обычные миграции Laravel. Данные не пересоздавались.');
                (new Toolkit($this->command))->install();
            }else {
                $db=Db::open(config('ksan.database'));
                $version=(int)$db->value('SELECT schema_version FROM meta WHERE id=1');
                if(!in_array($version,Schema::SUPPORTED,true))throw new \RuntimeException('Неподдерживаемая версия каталога.');
                Schema::upgrade($db);
                $stateDb=Db::open(config('ksan.state_database'));
                $stateDb->pdo->exec(file_get_contents(database_path('ksan/state.sql')));
            }
            if($this->command->call('ksan:parser:install')!==0)throw new \RuntimeException('Не удалось подготовить базу парсера.');
            app(\App\Ksan\Admin\SystemSettings::class)->migrateLegacy();
            $mediaReport=(new \App\Ksan\MediaMaintenance(Db::open(config('ksan.database')),config('ksan.media_path'),storage_path('app')))->run(true);
            $this->command->line('Изображения: читаются '.$mediaReport['readable'].'; отсутствуют/недоступны '.($mediaReport['missing']+$mediaReport['unreadable']).'; привязок восстановлено '.$mediaReport['linked'].'.');
            if($mediaReport['permission_failures'])$this->command->warn('Не все права медиа можно изменить этим пользователем. Если веб не читает картинки, проверьте общую группу или ACL; ksan:media:repair --permissions показывает пути.');
            (new Indexer(Db::open(config('ksan.database'))))->refresh(true);
            (new FileCache(config('ksan.cache_path'),(int)config('ksan.cache_max_bytes')))->prune(true);
            if($mode==='install'&&!$this->command->option('skip-browser'))$this->prepareBrowser();
            if($mode==='install'&&$this->command->option('skip-browser'))$this->command->warn('Подготовка ChromeDriver пропущена явно: парсер пока не проверен.');
            if($this->command->call('ksan:doctor')!==0)throw new \RuntimeException('Локальная проверка проекта не завершилась.');
            $this->command->info('Схема каталога '.Schema::CURRENT.', служебная база и база парсера готовы.');
            return Command::SUCCESS;
        }finally{foreach(array_reverse($leases) as $lease)$lease->release();}
    }
    /** Защита от парсеров v18, стартовавших до появления общей блокировки. */
    private function parserLocks(int $wait): array
    {
        $path=(string)config('ksan.database');if(!is_file($path)||filesize($path)===0)return [];
        $db=Db::open($path,true);
        if(!$db->value("SELECT 1 FROM sqlite_master WHERE type='table' AND name='parser_accounts'"))return [];
        $end=microtime(true)+$wait;$root=(string)config('ksan-parser.root');
        do {
            $leases=[];
            try {
                foreach($db->all('SELECT id FROM platforms ORDER BY id') as $row)$leases[]=Lease::configuration($root,(int)$row['id']);
                foreach($db->all('SELECT id,platform_id FROM parser_accounts ORDER BY platform_id,id') as $row)$leases[]=Lease::profile($root,'platform-'.$row['platform_id'],'account-'.$row['id']);
                return $leases;
            }catch(ParserException $e){
                foreach(array_reverse($leases) as $lease)$lease->release();
                if(!in_array($e->reason,['PROFILE_BUSY','SETTINGS_BUSY'],true)||microtime(true)>=$end)throw $e;
                usleep(200000);
            }
        }while(true);
    }
    /** No unencrypted persistent backup snapshots. The outer CLI creates an authenticated archive. */
    private function snapshot(): void
    {
        $path=(string)config('ksan.database');
        if(!is_file($path)||filesize($path)===0)return;

        // SQLite creates a non-empty 4 KiB file on first open. That is not a
        // catalog and must never trigger the encrypted-backup requirement.
        $probe=Db::open($path,true);
        $hasMeta=(bool)$probe->value("SELECT 1 FROM sqlite_master WHERE type='table' AND name='meta'");
        if(!$hasMeta){
            $tables=(int)$probe->value("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
            if($tables===0)return; // fresh, empty catalog: first installation may continue
            throw new \RuntimeException('CATALOG_PARTIAL: база содержит таблицы, но не содержит meta. Резервная копия не заменяет диагностику; данные не изменены.');
        }

        // Backups are user-initiated from the KSAN administration panel.
        // Installation/update commands never prompt for a backup password and
        // never create an automatic backup. Catalog integrity checks above stay.
        $this->command->line('Проверка каталога пройдена. Автоматическая резервная копия не создаётся; резервные копии управляются из административной панели.');

    }
    private function prepareSqlite(): void
    {
        $main=config('database.connections.'.config('database.default'),[]);
        if(($main['driver']??'')!=='sqlite')return;
        $path=(string)($main['database']??'');
        if($path===''||$path===':memory:')throw new \RuntimeException('Для установки нужна постоянная основная база Laravel.');
        if($path[0]!=='/')$path=base_path($path);
        if(!is_file($path)){if(!is_dir(dirname($path))&&!mkdir(dirname($path),0755,true))throw new \RuntimeException('Нет доступа к каталогу SQLite Laravel.');if(!touch($path))throw new \RuntimeException('Не удалось создать SQLite Laravel.');chmod($path,0600);}
    }
    private function persistEnv(string $key,string $value): void
    {
        $file=base_path('.env');
        if(!is_file($file)||is_link($file))throw new \RuntimeException('Нельзя безопасно сохранить '.$key.': .env отсутствует или является ссылкой.');
        $raw=(string)file_get_contents($file);$quoted='"'.str_replace(['\\','"'],['\\\\','\\"'],$value).'"';
        $pattern='/^'.preg_quote($key,'/').'=.*/m';
        $next=preg_match($pattern,$raw)?preg_replace($pattern,$key.'='.$quoted,$raw,1):rtrim($raw,"\r\n")."\n".$key.'='.$quoted."\n";
        $tmp=$file.'.ksan-tmp-'.bin2hex(random_bytes(4));
        if(file_put_contents($tmp,$next,LOCK_EX)!==strlen($next))throw new \RuntimeException('Не удалось обновить '.$key.' в .env.');
        chmod($tmp,fileperms($file)&0777);
        if(!rename($tmp,$file)){@unlink($tmp);throw new \RuntimeException('Не удалось атомарно обновить '.$key.' в .env.');}
    }
    private function prepareBrowser(): void
    {
        $settings=config('ksan-parser');$binary=ChromeBinary::resolve((string)($settings['chrome_binary']??''));
        $probe=new Process([$binary,'--version']);$probe->setTimeout(10);$probe->run();
        if(!$probe->isSuccessful()||!preg_match('/(\d+)\.\d+\.\d+\.\d+/',$probe->getOutput(),$matches))throw new \RuntimeException('Не удалось определить версию установленного Chrome/Chromium. Установщик не ставит системные пакеты.');
        $major=$matches[1];$valid=false;
        // Prefer an already installed system driver (e.g. /usr/local/bin/chromedriver).
        // This avoids a needless Google Storage download on Desktop installations.
        if(empty($settings['chromedriver_binary'])){
            foreach(['/usr/local/bin/chromedriver','/usr/bin/chromedriver','/usr/bin/chromium-chromedriver'] as $candidate){
                if(!is_file($candidate)||!is_executable($candidate))continue;
                try{
                    $candidateSettings=$settings;$candidateSettings['chromedriver_binary']=$candidate;
                    if(explode('.',DuskDriver::chromeDriverVersion($candidateSettings))[0]===$major){
                        $settings['chromedriver_binary']=$candidate;
                        config(['ksan-parser.chromedriver_binary'=>$candidate]);
                        $this->persistEnv('KSAN_PARSER_CHROMEDRIVER',$candidate);
                        $valid=true;
                        $this->command->info('Используется уже установленный совместимый ChromeDriver: '.$candidate);
                        break;
                    }
                }catch(ParserException){/* try next candidate */}
            }
        }
        if(!$valid){
            try{$valid=explode('.',DuskDriver::chromeDriverVersion($settings))[0]===$major;}catch(ParserException $e){if(!empty($settings['chromedriver_binary']))throw $e;}
        }
        if(!$valid){
            if(!empty($settings['chromedriver_binary']))throw new \RuntimeException('Версия явно заданного ChromeDriver не совпадает с Chrome. Настроенный бинарник автоматически не заменяется.');
            $this->command->line('→ Подготовка ChromeDriver '.$major.'; системный драйвер не найден, загрузчик использует системные HTTP(S)/ALL_PROXY, а не прокси маркетплейса.');
            $attempts=5;$delays=[5,10,20,40];$lastCode=1;
            for($attempt=1;$attempt<=$attempts;$attempt++){
                $lastCode=$this->command->call('dusk:chrome-driver',['version'=>$major]);
                if($lastCode===0){
                    try{if(explode('.',DuskDriver::chromeDriverVersion($settings))[0]===$major){$valid=true;break;}}catch(ParserException){}
                }
                if($attempt<$attempts){$delay=$delays[$attempt-1]??40;$this->command->warn('ChromeDriver: попытка '.$attempt.'/'.$attempts.' не прошла. Повтор через '.$delay.' сек.');sleep($delay);}
            }
            if(!$valid)throw new \RuntimeException('Не удалось загрузить/проверить ChromeDriver после '.$attempts.' попыток (код '.$lastCode.'). Существующий браузер и данные сохранены.');
        }
        $this->command->info('ChromeDriver и установленный браузер одной основной версии. Запуск сайта и проверка прокси не выполнялись.');
    }
}
