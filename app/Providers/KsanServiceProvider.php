<?php
declare(strict_types=1);
namespace App\Providers;
use App\Ksan\{Db,Catalog,State,FileCache,Search};
use Illuminate\Support\ServiceProvider;
use Illuminate\Console\Scheduling\Schedule;

/** Провайдер не изменяет routes/web.php, APP_KEY и основное подключение базы Laravel. */
final class KsanServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(base_path('config/ksan.php'),'ksan');
        $this->mergeConfigFrom(base_path('config/ksan-parser.php'),'ksan-parser');
        $this->mergeConfigFrom(base_path('config/ksan-captcha.php'),'ksan-captcha');
        // v30: register on EVERY bootstrap, including config:cache and long-lived workers.
        \App\Ksan\Parser\QueuePolicy::install($this->app['config']);
        $this->app->scoped(\App\Ksan\Captcha\Contracts\Transport::class,fn()=>new \App\Ksan\Captcha\LaravelTransport((string)config('ksan-captcha.proxy'),(bool)config('ksan-captcha.allow_direct'),(float)config('ksan-captcha.connect_timeout',10),(float)config('ksan-captcha.request_timeout',30)));
        $this->app->scoped(\App\Ksan\Captcha\Manager::class,fn($app)=>new \App\Ksan\Captcha\Manager(config('ksan-captcha.providers',[]),
            function(string $id,array $definition)use($app){
                $class=$definition['class']??null;
                if(!is_string($class)||!is_subclass_of($class,\App\Ksan\Captcha\Contracts\Provider::class))throw new \App\Ksan\Captcha\CaptchaException('CAPTCHA_PROVIDER_INVALID','Проверьте регистрацию сервиса CAPTCHA.');
                return $app->makeWith($class,['http'=>$app->make(\App\Ksan\Captcha\Contracts\Transport::class),'key'=>(string)($definition['key']??''),'language'=>(string)($definition['language']??'en')]);
            },policy:config('ksan-captcha',[])));
        $this->app->scoped(\App\Ksan\Parser\Vault::class,fn($app)=>\App\Ksan\Parser\Vault::laravel($app->make('encrypter')));
        $this->app->scoped(\App\Ksan\Parser\Profiles::class,fn()=>new \App\Ksan\Parser\Profiles(config('ksan-parser.root')));
        $this->app->scoped(\App\Ksan\Admin\ParserSettings::class,fn($app)=>new \App\Ksan\Admin\ParserSettings($app->make(\App\Ksan\Admin\CatalogEditor::class),$app->make(\App\Ksan\Parser\Vault::class),$app->make(\App\Ksan\Parser\Registry::class),$app->make(\App\Ksan\Parser\Profiles::class),config('ksan-parser.root'),config('ksan-parser'),$app->make(\App\Ksan\Captcha\Manager::class),fn(int $platform,array $ids)=>$app->make(\App\Ksan\Parser\RunStore::class)->accountStatistics($platform,$ids)));
        $this->app->scoped(\App\Ksan\MediaAttachment::class,fn($app)=>new \App\Ksan\MediaAttachment($db=Db::open(config('ksan.database')),new \App\Ksan\Parser\CollectionWriter($db,config('ksan.media_path'),(int)config('ksan.media_max_bytes'))));
        $this->app->scoped(\App\Ksan\MediaJobs::class,fn($app)=>new \App\Ksan\MediaJobs(Db::open(config('ksan.state_database')),$app->make(\App\Ksan\MediaAttachment::class),$app->make(\App\Ksan\Parser\Vault::class),config('ksan-parser'),authenticatedFetch:function(array $job,array $payload,?\Closure $stop=null)use($app){
            $settings=new \App\Ksan\Parser\Settings(config('ksan-parser'),config('ksan.database'),$app->make(\App\Ksan\Parser\Vault::class));
            $runner=new \App\Ksan\Parser\Runner($settings,$app->make(\App\Ksan\Parser\Registry::class),$app->make(\App\Ksan\Parser\Contracts\BrowserDriver::class),$app->make(\App\Ksan\Parser\RunStore::class));
            return (new \App\Ksan\Parser\MediaSession($runner,$settings,headless:(bool)config('ksan-parser.media_headless',true)))($job,$payload,$stop);
        }));
        $this->app->scoped(\App\Ksan\Parser\SyncStore::class,fn()=>new \App\Ksan\Parser\SyncStore(Db::open(config('ksan.database')),config('ksan-parser.root')));
        $this->app->scoped(\App\Ksan\Parser\CollectionWriter::class,fn()=>new \App\Ksan\Parser\CollectionWriter(Db::open(config('ksan.database')),config('ksan.media_path'),(int)config('ksan.media_max_bytes')));
        // Сервисы парсера ленивые: публичный поиск не открывает Chrome и parser.sqlite.
        $this->app->scoped(\App\Ksan\Parser\Settings::class,fn()=>new \App\Ksan\Parser\Settings(config('ksan-parser'),config('ksan.database'),$this->app->make(\App\Ksan\Parser\Vault::class)));
        $this->app->scoped(\App\Ksan\Parser\Registry::class,fn()=>new \App\Ksan\Parser\Registry(config('ksan-parser.modules',[])));
        $this->app->bind(\App\Ksan\Parser\Contracts\BrowserDriver::class,\App\Ksan\Parser\Browser\DuskDriver::class);
        $this->app->scoped(\App\Ksan\Parser\RunStore::class,function(){
            $path=(string)config('ksan-parser.database');
            if(!is_file($path))throw new \App\Ksan\Parser\ParserException('PARSER_NOT_INSTALLED','Сначала выполните php artisan ksan:parser:install.');
            $store=new \App\Ksan\Parser\RunStore(Db::open($path));$store->check();return $store;
        });
        config(['database.connections.ksan'=>['driver'=>'sqlite','database'=>config('ksan.database'),'prefix'=>'','foreign_key_constraints'=>true,'options'=>[\PDO::ATTR_TIMEOUT=>5]]]);
        $this->app->scoped(\App\Ksan\Backup\Manager::class,function(){
            $resources=['catalog'=>(string)config('ksan.database'),'state'=>(string)config('ksan.state_database'),
                'parser'=>(string)config('ksan-parser.root'),'parser_database'=>(string)config('ksan-parser.database'),'media'=>(string)config('ksan.media_path')];
            $main=config('database.connections.'.config('database.default'),[]);
            // Laravel URL-конфигурация должна быть разобрана штатным менеджером соединений.
            if(!empty($main['url']))$main=app('db')->connection()->getConfig();
            if(($main['driver']??'')==='sqlite'){
                $path=(string)($main['database']??'');if($path!==''&&$path[0]!=='/'&&$path!==':memory:')$path=base_path($path);
                $resources['laravel_sqlite']=$path;
            }
            $options=config('ksan.backup',[]);$options['exclude_paths']=[(string)config('ksan.cache_path'),(string)config('ksan.thumbnail_path','')];
            return new \App\Ksan\Backup\Manager(base_path(),storage_path('app/private/ksan/backups'),$resources,$options,null,$main,app(\App\Ksan\Parser\Vault::class));
        });
        $this->app->scoped(Catalog::class,fn()=>new Catalog(Db::open(config('ksan.database'),true),config('ksan'),$this->app->make(\App\Ksan\Analytics::class),$this->app->make(FileCache::class)));
        $this->app->scoped(\App\Ksan\ExchangeRates::class,fn($app)=>new \App\Ksan\ExchangeRates($app->make(FileCache::class),config('ksan.currency',[]),store:new \App\Ksan\RateSnapshot(Db::open(config('ksan.state_database')))));
        $this->app->scoped(\App\Ksan\ApiBalances::class,fn($app)=>new \App\Ksan\ApiBalances($app->make(FileCache::class),config('ksan.ai',[]),config('ksan-captcha',[]),
            static fn(array $ai)=>\App\Ksan\AiGateway::balances($ai),
            fn(string $id)=>$app->make(\App\Ksan\Captcha\Manager::class)->provider($id)->getBalance()));
        $this->app->scoped(\App\Ksan\Admin\Operations::class,fn($app)=>new \App\Ksan\Admin\Operations(Db::open(config('ksan.state_database')),$app->make(\App\Ksan\Admin\Accounts::class),storage_path('app/private/ksan/admin-operations.lock')));
        $this->app->scoped(State::class,fn($app)=>new State(Db::open(config('ksan.state_database')),$app->make(FileCache::class)));
        $this->app->scoped(FileCache::class,fn()=>new FileCache(config('ksan.cache_path'),(int)config('ksan.cache_max_bytes')));
        $this->app->scoped(\App\Ksan\Admin\Accounts::class,function(){
            $db=Db::open(config('ksan.state_database'));$db->webWrites(true);
            return new \App\Ksan\Admin\Accounts($db,config('ksan.admin'));
        });
        $this->app->scoped(\App\Ksan\Admin\ChatStore::class,fn($app)=>new \App\Ksan\Admin\ChatStore($app->make(\App\Ksan\Admin\Accounts::class)->db,storage_path('app/private/ksan/admin-ai'),(int)config('ksan.admin_ai.upload_mb',8)*1048576));
        $this->app->scoped(\App\Ksan\Admin\TwoFactor::class,fn($app)=>new \App\Ksan\Admin\TwoFactor($app->make(\App\Ksan\Admin\Accounts::class),$app->make(\App\Ksan\Parser\Vault::class)));
        $this->app->scoped(\App\Ksan\Admin\CatalogEditor::class,fn($app)=>new \App\Ksan\Admin\CatalogEditor(
            Db::open(config('ksan.database')),$app->make(\App\Ksan\Admin\Accounts::class)));
        $this->app->scoped(\App\Ksan\Analytics::class,fn($app)=>new \App\Ksan\Analytics($app->make(State::class)->db,config('ksan.analytics'),$app->make(FileCache::class)));
        $this->app->scoped(\App\Ksan\LinkAnalytics::class,fn($app)=>new \App\Ksan\LinkAnalytics($app->make(State::class)->db,$app->make(\App\Ksan\Analytics::class),config('ksan.analytics'),$app->make(FileCache::class)));
        $this->app->scoped(\App\Ksan\Outbound::class,fn($app)=>new \App\Ksan\Outbound($app->make(State::class)->db,$app->make(Catalog::class)));
        $this->app->scoped(\App\Ksan\Media::class,function(){ $db=Db::open(config('ksan.database'));$db->webWrites(true);return new \App\Ksan\Media($db,config('ksan.media_path'),(int)config('ksan.media_max_bytes')); });
        $this->app->scoped(Search::class,fn($app)=>new Search($app->make(Catalog::class),$app->make(State::class),$app->make(FileCache::class),config('ksan')));
    }
    public function boot(): void
    {
        $base=['ksan'=>config('ksan'),'ksan-parser'=>config('ksan-parser'),'ksan-captcha'=>config('ksan-captcha')];
        $this->app->singleton(\App\Ksan\Admin\SystemSettings::class,fn($app)=>new \App\Ksan\Admin\SystemSettings(
            storage_path('app/private/ksan/system-settings.json'),\App\Ksan\Parser\Vault::laravel($app->make('encrypter')),$base,storage_path('app/private/ksan/system-settings.enc')));
        // До Router/controller DI, в том числе при HTTP-тесте под CLI. При config:cache код не исполняется.
        $this->callAfterResolving(\Illuminate\Contracts\Http\Kernel::class,function($kernel){
            $kernel->prependMiddleware(\App\Ksan\Middleware\HomeErrors::class);
            $kernel->prependMiddleware(\App\Ksan\Middleware\RuntimeSettings::class);
        });
        $this->app['events']->listen(\Illuminate\Console\Events\CommandStarting::class,function($event){
            $command=(string)$event->command;
            if(!in_array($command,['ksan:install','ksan:inslaa','ksan:upgrade'],true)&&(str_starts_with($command,'ksan:')||in_array($command,['queue:work','queue:listen','horizon','tinker'],true)))
                $this->app->make(\App\Ksan\Admin\SystemSettings::class)->apply();
        });
        // Worker перечитывает overrides ДО разрешения scoped Settings/Manager для следующего задания.
        $this->app['events']->listen(\Illuminate\Queue\Events\JobProcessing::class,fn()=> $this->app->make(\App\Ksan\Admin\SystemSettings::class)->apply());
        // TrimStrings не должен менять пробелы в паролях из textarea.
        \Illuminate\Foundation\Http\Middleware\TrimStrings::except(['_parser_accounts','password','password_confirmation','current_password','archive_password','archive_password_confirmation']);
        // Eloquent/Query Builder тоже получают функцию защиты locked-записей.
        $this->app['events']->listen(\Illuminate\Database\Events\ConnectionEstablished::class,function($event){
            if($event->connectionName!=='ksan')return;
            $guard=new Db($event->connection->getPdo());
            $guard->webWrites(!$this->app->runningInConsole());
        });
        $this->app->booted(function(){
            // Register after routes/web.php so the Laravel welcome route cannot replace Vexa.
            $this->loadRoutesFrom(base_path('routes/ksan.php'));
            if(!$this->app->routesAreCached()){
                // Fluent ->name() happens after addRoute(); late routes need fresh lookups.
                $routes=$this->app['router']->getRoutes();
                $routes->refreshNameLookups();$routes->refreshActionLookups();
            }
        });
        $this->loadRoutesFrom(base_path('routes/ksan-admin.php'));
        $this->loadViewsFrom(resource_path('views/ksan'),'ksan');
        if($this->app->runningInConsole()){
            // Не регистрируем DuskServiceProvider и его служебные HTTP-маршруты.
            if(class_exists(\Laravel\Dusk\Console\ChromeDriverCommand::class))$this->commands([\Laravel\Dusk\Console\ChromeDriverCommand::class]);
            $this->commands([
                \App\Ksan\Console\Captcha\CaptchaCheckCommand::class,
                \App\Ksan\Console\Parser\ParserProfileClearCommand::class,
                \App\Ksan\Console\Parser\ParserInspectCommand::class,
                \App\Ksan\Console\Parser\ParserObserveCommand::class,
                \App\Ksan\Console\Parser\ParserAccountsCommand::class,
                \App\Ksan\Console\Parser\ParserInstallCommand::class,
                \App\Ksan\Console\Parser\ParserModulesCommand::class,
                \App\Ksan\Console\Parser\ParserDoctorCommand::class,
                \App\Ksan\Console\Parser\ParserRunsCommand::class,
                \App\Ksan\Console\Parser\ParserRunCommand::class,
                \App\Ksan\Console\Parser\ParserSyncCommand::class,
                \App\Ksan\Console\Parser\ParserSyncAllCommand::class,
                \App\Ksan\Console\Parser\ParserQueueCheckCommand::class,
                \App\Ksan\Console\Parser\ParserSyncWorkCommand::class,
                \App\Ksan\Console\InstallCommand::class,
                \App\Ksan\Console\UpgradeCommand::class,
                \App\Ksan\Console\MediaCommand::class,
                \App\Ksan\Console\MediaWorkCommand::class,
                \App\Ksan\Console\MediaRepairCommand::class,
                \App\Ksan\Console\AdminInitCommand::class,
                \App\Ksan\Console\AdminRecoverCommand::class,
                \App\Ksan\Console\EditLockCommand::class,
                \App\Ksan\Console\AiResetCommand::class,
                \App\Ksan\Console\AiCheckCommand::class,
                \App\Ksan\Console\BalancesCheckCommand::class,
                \App\Ksan\Console\RatesRefreshCommand::class,\App\Ksan\Console\RatesStatusCommand::class,
                \App\Ksan\Console\AiProbeCommand::class,
                \App\Ksan\Console\DemoCommand::class,
                \App\Ksan\Console\DoctorCommand::class,
                \App\Ksan\Console\DomainsCheckCommand::class,
                \App\Ksan\Console\FeedCommand::class,
                \App\Ksan\Console\ImportLegacyCommand::class,
                \App\Ksan\Console\RefreshCommand::class,
                \App\Ksan\Console\BackupsWorkCommand::class,
                \App\Ksan\Console\AdminOperationsCommand::class,
                \App\Ksan\Console\AdminTwoFactorResetCommand::class,
                \App\Ksan\Console\MaintainCommand::class,
                \App\Ksan\Console\MergeSuggestCommand::class,
                \App\Ksan\Console\MergeCommand::class,
                \App\Ksan\Console\SeparateCommand::class,
                \App\Ksan\Console\MergeRejectCommand::class,
                \App\Ksan\Console\PlatformCommand::class,
                \App\Ksan\Console\VisibilityCommand::class,
            ]);
            $this->callAfterResolving(Schedule::class,function(Schedule $s){
                // The scheduler inherits these values from KSAN's managed cron entry.
                // Pin every child process to the exact PHP runtime that booted this scheduler.
                $phpBinary = getenv('KSAN_PHP_CLI_BINARY') ?: PHP_BINARY;
                $phpIni = getenv('KSAN_PHP_CLI_INI') ?: (php_ini_loaded_file() ?: '');
                $phpScanDir = getenv('KSAN_PHP_CLI_SCAN_DIR') ?: (getenv('PHP_INI_SCAN_DIR') ?: '');
                if ($phpIni === '') {
                    throw new \RuntimeException('KSAN_SCHEDULER_PHP_INI_MISSING');
                }
                if ($phpScanDir === '') {
                    $scanned = php_ini_scanned_files() ?: '';
                    $first = trim(explode(',', $scanned)[0] ?? '');
                    $phpScanDir = $first !== '' ? dirname($first) : dirname($phpIni).'/conf.d';
                }
                $ksanPhp = 'PHPRC='.escapeshellarg($phpIni)
                    .' PHP_INI_SCAN_DIR='.escapeshellarg($phpScanDir)
                    .' '.escapeshellarg($phpBinary)
                    .' -c '.escapeshellarg($phpIni)
                    .' '.escapeshellarg(base_path('artisan'));

                $s->exec($ksanPhp.' ksan:rates:refresh')
                    ->everyTenMinutes()->withoutOverlapping(5)->runInBackground()
                    ->appendOutputTo(storage_path('logs/schedule-rates.log'));
                $s->exec($ksanPhp.' ksan:balances:check')
                    ->everyThirtyMinutes()->withoutOverlapping(10)->runInBackground()
                    ->appendOutputTo(storage_path('logs/schedule-balances.log'));
                $s->exec($ksanPhp.' ksan:links:check')
                    ->everyMinute()->withoutOverlapping(5)->runInBackground()
                    ->appendOutputTo(storage_path('logs/schedule-links.log'));
                $s->exec($ksanPhp.' ksan:ai-probe --recovering')
                    ->everyMinute()->withoutOverlapping(5)->runInBackground()
                    ->appendOutputTo(storage_path('logs/schedule-ai-probe.log'));
                // ksan:admin:work is a persistent Supervisor daemon, not a second cron worker.
                $s->exec($ksanPhp.' ksan:backups:work')
                    ->everyMinute()->withoutOverlapping(250)->runInBackground()
                    ->appendOutputTo(storage_path('logs/schedule-backups.log'));
                $s->exec($ksanPhp.' ksan:refresh --limit=1000')
                    ->everyMinute()->withoutOverlapping(10)
                    ->appendOutputTo(storage_path('logs/schedule-refresh.log'));
                $s->exec($ksanPhp.' ksan:refresh --all')
                    ->dailyAt('03:20')->withoutOverlapping(120)
                    ->appendOutputTo(storage_path('logs/schedule-refresh-full.log'));
                $s->exec($ksanPhp.' ksan:maintain')
                    ->dailyAt('04:10')->withoutOverlapping(30)
                    ->appendOutputTo(storage_path('logs/schedule-maintain.log'));
            });
        }
    }
}
