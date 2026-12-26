<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
use App\Ksan\Parser\{ParserException,PrivateFiles,Proxy};
use App\Ksan\Parser\Contracts\{BrowserDriver,BrowserSession};
use Laravel\Dusk\{Browser,Chrome\ChromeProcess};
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\{DesiredCapabilities,RemoteWebDriver};
/** Реальный Laravel Dusk + ChromeDriver. Самописного CDP-транспорта больше нет. */
final class DuskDriver implements BrowserDriver
{
    public static function arguments(array $s,string $profile): array
    {
        $args=['--user-data-dir='.$profile,'--window-size='.implode(',',$s['window_size']),
            '--disable-gpu','--disable-dev-shm-usage','--disable-quic','--no-first-run','--no-default-browser-check',
            '--disable-background-networking','--disable-sync','--disable-extensions','--disable-breakpad',
            // HTTP-only Onion support is scoped to KSAN's isolated Chrome profile; TLS validation remains enabled.
            '--disable-features=HttpsUpgrades',
            '--disable-crash-reporter','--disable-logging'];
        if($s['headless'])$args[]='--headless=new';
        $userAgent=trim((string)($s['user_agent']??''));
        if($userAgent!==''){
            if(preg_match('/[\x00-\x1f\x7f]/',$userAgent))throw new ParserException('INVALID_USER_AGENT','KSAN_PARSER_USER_AGENT содержит недопустимые управляющие символы.');
            $args[]='--user-agent='.$userAgent;
        }
        if($s['no_sandbox'])$args[]='--no-sandbox';
        $proxy=$s['proxy_object']??Proxy::parse($s['proxy']??null,(bool)($s['allow_direct']??false));
        return array_merge($args,$proxy->flags());
    }
    public static function viewport(array $s): array
    {
        $size=$s['window_size']??[];
        if(!is_array($size)||array_keys($size)!==[0,1]||!is_int($size[0])||!is_int($size[1])||$size[0]<320||$size[0]>3840||$size[1]<240||$size[1]>2160)
            throw new ParserException('INVALID_WINDOW','Размер рабочей области: ширина 320–3840, высота 240–2160 пикселей.');
        return ['width'=>$size[0],'height'=>$size[1],'deviceScaleFactor'=>1,'mobile'=>false,'screenWidth'=>$size[0],'screenHeight'=>$size[1]];
    }
    public static function requirements(array $s): void
    {
        if(!class_exists(Browser::class)||!class_exists(RemoteWebDriver::class)||!class_exists(ChromeProcess::class)||!class_exists(Process::class))throw new ParserException('DUSK_MISSING','Установите laravel/dusk: инструкции в docs/PARSER.md.');
        if(!extension_loaded('curl')||!function_exists('proc_open'))throw new ParserException('PHP_REQUIREMENTS','Для Dusk нужны PHP cURL и proc_open.');
        if(PHP_OS_FAMILY==='Windows')throw new ParserException('OS_UNSUPPORTED','Эта поставка рассчитана на Linux/macOS и локальный POSIX-диск.');
        ChromeBinary::resolve((string)($s['chrome_binary']??''));
        if(!$s['headless']&&PHP_OS_FAMILY==='Linux'&&!getenv('DISPLAY'))throw new ParserException('DISPLAY_MISSING','Для видимого Chrome запустите Artisan в графическом сеансе X11/XWayland/VNC с DISPLAY.');
        if(function_exists('posix_geteuid')&&posix_geteuid()===0&&!$s['no_sandbox'])throw new ParserException('CHROME_ROOT','Запускайте браузер обычным пользователем. NO_SANDBOX предназначен только для изолированного тестового окружения.');
    }
    /**
     * Стандартный ChromeProcess Dusk выбирает свой бинарник при пустом пути.
     * Ничего не скачивает и не запускает. Сообщения сторонних исключений не выводятся:
     * в них может оказаться произвольное значение из ошибочной конфигурации.
     */
    public static function chromeDriverProcess(array $settings,array $arguments=[]): Process
    {
        if(!class_exists(ChromeProcess::class)||!class_exists(Process::class))
            throw new ParserException('DUSK_MISSING','Не найдены ChromeProcess Dusk / Symfony Process. Установите зависимости проекта по docs/PARSER.md.');
        $binary=trim((string)($settings['chromedriver_binary']??''));
        if($binary!=='' && ($binary[0]!=='/' || preg_match('/[\x00-\x1f\x7f]/',$binary)))
            throw new ParserException('CHROMEDRIVER_PATH_INVALID','KSAN_PARSER_CHROMEDRIVER должен быть пустым для штатного Dusk либо содержать абсолютный путь к файлу, без аргументов команды.');
        if($binary!=='' && !is_file($binary))
            throw new ParserException('CHROMEDRIVER_MISSING','Файл из KSAN_PARSER_CHROMEDRIVER не найден. Исправьте путь либо очистите значение и установите штатный драйвер через dusk:chrome-driver.');
        if($binary!=='' && !is_executable($binary))
            throw new ParserException('CHROMEDRIVER_NOT_EXECUTABLE','Файл из KSAN_PARSER_CHROMEDRIVER нельзя выполнить. Проверьте права на файл и каталоги, а также параметр noexec файловой системы.');
        try {
            return (new ChromeProcess($binary!==''?$binary:null))->toProcess($arguments);
        }catch(\Throwable $e){
            // Известный RuntimeException штатного Dusk при realpath($driver) === false.
            // Используем текст только для классификации, не раскрываем его в CLI/БД.
            if($e instanceof \RuntimeException && str_starts_with($e->getMessage(),'Invalid path to Chromedriver ['))
                throw new ParserException('CHROMEDRIVER_MISSING','ChromeDriver Dusk не найден или путь недоступен. Выполните php artisan dusk:chrome-driver --detect с нужным --proxy. При штатной установке оставьте KSAN_PARSER_CHROMEDRIVER пустым.');
            throw new ParserException('CHROMEDRIVER_PREPARE_FAILED','Не удалось подготовить ChromeProcess Dusk. Проверьте установку Composer-зависимостей и путь к ChromeDriver. Сообщение стороннего исключения скрыто.');
        }
    }

    /** Только ChromeDriver --version: без браузера, сайта, аккаунта и профиля. */
    public static function chromeDriverVersion(array $settings): string
    {
        $process=self::chromeDriverProcess($settings,['--version']);
        $process->setTimeout(5);
        try {
            $process->run();
        }catch(ProcessTimedOutException){
            throw new ParserException('CHROMEDRIVER_PROBE_TIMEOUT','ChromeDriver --version не завершился за 5 секунд. Проверьте исполняемый файл.');
        }catch(\Throwable){
            throw new ParserException('CHROMEDRIVER_EXEC_FAILED','Не удалось выполнить ChromeDriver --version. Проверьте права, noexec, архитектуру и системные библиотеки. Вывод процесса не публикуется.');
        }
        if(!$process->isSuccessful())
            throw new ParserException('CHROMEDRIVER_EXEC_FAILED','ChromeDriver --version завершился с ошибкой. Проверьте права, noexec, архитектуру и системные библиотеки. Вывод процесса не публикуется.');
        if(!preg_match('/\AChromeDriver ([0-9]+(?:\.[0-9]+){3})(?=\s|$)/',trim($process->getOutput()),$match))
            throw new ParserException('CHROMEDRIVER_VERSION_UNKNOWN','Файл запустился, но ожидаемый номер версии ChromeDriver не получен. Проверьте выбранный бинарник.');
        return $match[1];
    }

    public function launch(array $settings,string $profilePath,string $runPath): BrowserSession
    {
        $settings['chrome_binary']=ChromeBinary::resolve((string)($settings['chrome_binary']??''));
        self::requirements($settings);PrivateFiles::directory($profilePath);
        ProfileLock::removeStale($profilePath);
        if(is_link($profilePath.'/SingletonLock')||file_exists($profilePath.'/SingletonLock'))
            throw new ParserException('EXTERNAL_PROFILE_LOCK','Профиль уже открыт либо оставлен SingletonLock после сбоя. Не удаляйте lock работающего Chrome.');
        $socket=@stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);
        if(!$socket)throw new ParserException('DRIVER_PORT','Не удалось зарезервировать локальный порт ChromeDriver.');
        $address=stream_socket_get_name($socket,false);$port=(int)substr($address,strrpos($address,':')+1);
        $process=null;$driver=null;
        // PHP→ChromeDriver всегда loopback, независимо от HTTP_PROXY окружения worker.
        $env=['no_proxy'=>getenv('no_proxy'),'NO_PROXY'=>getenv('NO_PROXY')];
        foreach($env as $k=>$v)putenv($k.'=127.0.0.1,localhost,::1'.($v!==false&&$v!==''?','.$v:''));
        $restore=static function()use($env):void{foreach($env as $k=>$v)putenv($v===false?$k:$k.'='.$v);};
        try {
            $process=self::chromeDriverProcess($settings,[
                '--port='.$port,'--allowed-ips=127.0.0.1','--log-level=OFF','--log-path=/dev/null']);
            $process->setEnv(['DISPLAY'=>getenv('DISPLAY')?:':0','CHROME_LOG_FILE'=>'/dev/null']);
            $process->setTimeout(null);$process->disableOutput();fclose($socket);$socket=null;$process->start();
            $url='http://127.0.0.1:'.$port;$deadline=microtime(true)+$settings['startup_timeout'];$ready=false;
            do {
                if(($settings['should_stop']??static fn()=>false)())throw new ParserException('CANCELLED','Запуск остановлен.');
                if(!$process->isRunning())throw new ParserException('CHROMEDRIVER_EXIT','ChromeDriver завершился. Проверьте исполняемый файл, версию браузера и свободные порты.');
                $ch=curl_init($url.'/status');
                curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',CURLOPT_CONNECTTIMEOUT_MS=>300,CURLOPT_TIMEOUT_MS=>500]);
                $raw=curl_exec($ch);unset($ch);
                if(is_string($raw)){ $status=json_decode($raw,true);$ready=($status['value']['ready']??false)===true; }
                if($ready)break;
                usleep(100000);
            }while(microtime(true)<$deadline);
            if(!$ready||!$process->isRunning())throw new ParserException('CHROMEDRIVER_TIMEOUT','ChromeDriver не стал готов к работе.');
            $options=(new ChromeOptions())->setBinary($settings['chrome_binary'])->addArguments(self::arguments($settings,$profilePath));
            $prefs=['credentials_enable_service'=>false,'profile.password_manager_enabled'=>false];
            if((bool)($settings['allow_http_onion']??true))$prefs['https_only_mode_enabled']=false;
            $options->setExperimentalOption('prefs',$prefs);
            $caps=DesiredCapabilities::chrome();$caps->setCapability(ChromeOptions::CAPABILITY,$options);
            $caps->setCapability('pageLoadStrategy','eager');
            $caps->setCapability('goog:loggingPrefs',['browser'=>'OFF','performance'=>'OFF','driver'=>'OFF']);
            $driver=RemoteWebDriver::create($url,$caps,5000,$settings['startup_timeout']*1000);
            $driver->manage()->timeouts()->implicitlyWait(0);
            $driver->getCommandExecutor()->setRequestTimeout($settings['command_timeout']*1000);
            // A saved Chrome profile/window manager must not silently change the parser viewport.
            try {
                $driver->manage()->window()->setSize(new \Facebook\WebDriver\WebDriverDimension(...$settings['window_size']));
                (new \Facebook\WebDriver\Chrome\ChromeDevToolsDriver($driver))->execute('Emulation.setDeviceMetricsOverride',self::viewport($settings));
                $actual=$driver->executeScript('return [window.innerWidth, window.innerHeight]');
                if(array_map('intval',(array)$actual)!==$settings['window_size'])throw new \RuntimeException('Viewport mismatch');
            } catch(\Throwable) {
                throw new ParserException('BROWSER_VIEWPORT_FAILED','Не удалось установить виртуальное разрешение браузера. Проверьте размеры в настройках, версии Chrome/ChromeDriver и поддержку DevTools.');
            }
            return new DuskSession(new Browser($driver),$process,$restore,(int)$settings['command_timeout'],$settings);
        }catch(\Throwable $e){
            try{if($driver)$driver->quit();}catch(\Throwable){}
            if($process){try{$process->stop(3);}catch(\Throwable){}}
            $restore();
            if($e instanceof ParserException)throw $e;
            throw new ParserException('DUSK_START_FAILED','Dusk не смог создать сессию. Проверьте версии Chrome/ChromeDriver, DISPLAY, sandbox и права профиля. Содержимое исключения драйвера не журналируется.');
        }finally{if(is_resource($socket))fclose($socket);}
    }
}
