<?php
declare(strict_types=1);
/**
 * Offline regression tests for v12.1. Framework/Dusk/Process doubles are isolated
 * to this process. No browser, site, credentials, real Laravel DB or network proxy.
 * The CLI proxy check below uses a temporary loopback TCP listening socket only.
 */
namespace Symfony\Component\Process\Exception {
    class ProcessTimedOutException extends \RuntimeException {}
}
namespace Symfony\Component\Process {
    class Process {
        public static int $runs=0;
        public static string $mode='ok';
        public static string $output="ChromeDriver 142.0.7444.59 (fixture-sensitive-tail)\n";
        public static ?self $last=null;
        public ?float $timeout=null;
        public function __construct(public array $arguments=[]) { self::$last=$this; }
        public function setTimeout(?float $timeout): static {$this->timeout=$timeout;return $this;}
        public function run(): int {
            self::$runs++;
            if(self::$mode==='timeout')throw new Exception\ProcessTimedOutException('fixture-sensitive-timeout');
            if(self::$mode==='throw')throw new \RuntimeException('fixture-sensitive-start');
            return self::$mode==='nonzero'?126:0;
        }
        public function isSuccessful(): bool {return self::$mode!=='nonzero';}
        public function getOutput(): string {return self::$output;}
    }
}
namespace Laravel\Dusk {
    class Browser {}
    class DuskServiceProvider {}
}
namespace Laravel\Dusk\Chrome {
    class ChromeProcess {
        public static string $mode='ok';
        public static int $calls=0;
        public static ?string $lastDriver=null;
        public function __construct(private ?string $driver=null) {self::$lastDriver=$driver;}
        public function toProcess(array $arguments=[]): \Symfony\Component\Process\Process {
            self::$calls++;
            if(self::$mode==='missing')throw new \RuntimeException('Invalid path to Chromedriver [/fixture-sensitive-path]. Make sure to install the Chromedriver first by running the dusk:chrome-driver command.');
            if(self::$mode==='error')throw new \RuntimeException('fixture-sensitive-vendor-response');
            if(self::$mode==='type-error')throw new \TypeError('fixture-sensitive-vendor-type');
            return new \Symfony\Component\Process\Process([$this->driver??'/fixture/chromedriver',...$arguments]);
        }
    }
}
namespace Facebook\WebDriver\Remote {class RemoteWebDriver {}}
namespace Symfony\Component\Console\Formatter {
    class OutputFormatter { public static function escape(string $text): string {return $text;} }
}
namespace Illuminate\Console {
    class Command {
        public const SUCCESS=0,FAILURE=1;
        public array $options=[], $arguments=['platform'=>'1'], $messages=[];
        public bool $verbose=false;
        public function option(string $name): mixed {return $this->options[$name]??null;}
        public function argument(string $name): mixed {return $this->arguments[$name]??null;}
        public function line(string $message): void {$this->messages[]=$message;}
        public function info(string $message): void {$this->line($message);}
        public function error(string $message): void {$this->line($message);}
        public function getOutput(): static {return $this;}
        public function isVerbose(): bool {return $this->verbose;}
    }
}
namespace App\Ksan\Parser {
    class Settings {
        public int $platformReads=0,$accountReads=0;
        public function __construct(public array $data) {}
        public function platform(string $platform): array {$this->platformReads++;return $this->data;}
        public function resolve(string $platform,string $account): array {$this->accountReads++;return $this->data;}
    }
    class Registry {
        public function defaults(string $module): array {return \App\Ksan\Parser\Modules\Bumerang\Selectors::defaults();}
        public function get(string $module): object {
            return new class {public function name(): string {return 'Bumerang · Laravel Dusk';}};
        }
    }
    class RunStore {
        public bool $fail=false; public int $checks=0;
        public function check(): void {$this->checks++;if($this->fail)throw new \RuntimeException('fixture-sensitive-db');}
    }
}
namespace App\Ksan\Parser\Browser {
    // Test-only: this environment does not provide PHP cURL. No curl call is made.
    function extension_loaded(string $name): bool {return $name==='curl'||\extension_loaded($name);}
}
namespace {
    if(!function_exists('curl_init')){function curl_init(){throw new \LogicException('Test fixture: transport must not run');}}
    $root=dirname(__DIR__,2);
    spl_autoload_register(static function(string $class)use($root):void{
        if(str_starts_with($class,'App\\Ksan\\')){
            $path=$root.'/app/Ksan/'.str_replace('\\','/',substr($class,9)).'.php';
            if(is_file($path))require_once $path;
        }
    });
    final class DiagnosticTestApp {
        public array $providers=[];public bool $failProviders=false;
        public function __construct(public \App\Ksan\Parser\RunStore $store) {}
        public function getLoadedProviders(): array {
            if($this->failProviders)throw new \RuntimeException('fixture-sensitive-provider');
            return $this->providers;
        }
    }
    $testApp=new DiagnosticTestApp(new \App\Ksan\Parser\RunStore);
    function app(?string $class=null): mixed {
        global $testApp;return $class===null?$testApp:$testApp->store;
    }
    use App\Ksan\Parser\Browser\DuskDriver;
    use App\Ksan\Parser\ParserException;
    use App\Ksan\Console\Parser\ParserDoctorCommand;
    use Symfony\Component\Process\Process;
    use Laravel\Dusk\Chrome\ChromeProcess;
    $checks=[];
    function ck(bool $ok,string $name): void {
        global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $name\n");
    }
    function raises(callable $f,string $reason,string $name): void {
        try{$f();ck(false,$name);}catch(\Throwable $e){
            ck($e instanceof ParserException&&$e->reason===$reason,$name);
            ck(!str_contains($e->getMessage(),'fixture-sensitive'),$name.' redacts raw details');
        }
    }
    function resetDoubles(): void {
        global $testApp;
        ChromeProcess::$mode='ok';ChromeProcess::$calls=0;ChromeProcess::$lastDriver=null;
        Process::$runs=0;Process::$mode='ok';Process::$output="ChromeDriver 142.0.7444.59 (fixture-sensitive-tail)\n";
        $testApp=new DiagnosticTestApp(new \App\Ksan\Parser\RunStore);
    }
    function doctor(array $data,array $options=[],bool $verbose=false): array {
        $cmd=new ParserDoctorCommand;$cmd->options=$options;$cmd->verbose=$verbose;
        $settings=new \App\Ksan\Parser\Settings($data);
        $code=$cmd->handle($settings,new \App\Ksan\Parser\Registry);
        return [$code,implode("\n",$cmd->messages),$settings];
    }
    $dir=sys_get_temp_dir().'/ksan-diagnostics-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
    $file=$dir.'/driver with space';file_put_contents($file,"#!/bin/sh\nexit 0\n");chmod($file,0700);
    $settings=['module'=>'bumerang','login'=>[],'login_url'=>null,'chrome_binary'=>PHP_BINARY,
        'chromedriver_binary'=>'','window_size'=>[800,600],'headless'=>true,'no_sandbox'=>true,'proxy_object'=>(object)['server'=>null]];
    try {
        ChromeProcess::$mode='missing';
        try{(new ChromeProcess)->toProcess();ck(false,'v12 reproduction');}catch(\Throwable $e){
            ck(ParserException::safe($e)->reason==='INTERNAL_ERROR','v12 masks missing driver as INTERNAL_ERROR');
        }
        raises(fn()=>DuskDriver::chromeDriverProcess($settings),'CHROMEDRIVER_MISSING','default missing driver');
        resetDoubles();
        $process=DuskDriver::chromeDriverProcess($settings,['--port=9123']);
        ck(ChromeProcess::$lastDriver===null,'blank path delegates binary choice to standard Dusk');
        ck($process->arguments===['/fixture/chromedriver','--port=9123'],'arguments passed as array');
        ck(Process::$runs===0,'process construction does not start driver');
        DuskDriver::chromeDriverProcess(array_replace($settings,['chromedriver_binary'=>'  ']));
        ck(ChromeProcess::$lastDriver===null,'whitespace-only path selects Dusk binary');
        DuskDriver::chromeDriverProcess(array_replace($settings,['chromedriver_binary'=>$file]),['--version']);
        ck(ChromeProcess::$lastDriver===$file,'absolute custom path preserved including internal space');
        raises(fn()=>DuskDriver::chromeDriverProcess(['chromedriver_binary'=>'driver']),'CHROMEDRIVER_PATH_INVALID','relative path rejected');
        raises(fn()=>DuskDriver::chromeDriverProcess(['chromedriver_binary'=>"/bad\0path"]),'CHROMEDRIVER_PATH_INVALID','NUL path rejected');
        raises(fn()=>DuskDriver::chromeDriverProcess(['chromedriver_binary'=>$dir.'/fixture-sensitive-missing']),'CHROMEDRIVER_MISSING','custom missing driver');
        chmod($file,0600);clearstatcache(true,$file);
        raises(fn()=>DuskDriver::chromeDriverProcess(['chromedriver_binary'=>$file]),'CHROMEDRIVER_NOT_EXECUTABLE','non-executable custom file');
        chmod($file,0700);clearstatcache(true,$file);
        ChromeProcess::$mode='error';raises(fn()=>DuskDriver::chromeDriverProcess($settings),'CHROMEDRIVER_PREPARE_FAILED','unclassified runtime error');
        ChromeProcess::$mode='type-error';raises(fn()=>DuskDriver::chromeDriverProcess($settings),'CHROMEDRIVER_PREPARE_FAILED','unclassified type error');
        resetDoubles();
        ck(DuskDriver::chromeDriverVersion($settings)==='142.0.7444.59','version exposes number only');
        ck(Process::$last->timeout===5.0&&Process::$last->arguments===['/fixture/chromedriver','--version'],'probe bounded and uses version argument only');
        Process::$mode='nonzero';raises(fn()=>DuskDriver::chromeDriverVersion($settings),'CHROMEDRIVER_EXEC_FAILED','probe nonzero exit');
        Process::$mode='throw';raises(fn()=>DuskDriver::chromeDriverVersion($settings),'CHROMEDRIVER_EXEC_FAILED','probe start error');
        Process::$mode='timeout';raises(fn()=>DuskDriver::chromeDriverVersion($settings),'CHROMEDRIVER_PROBE_TIMEOUT','probe timeout');
        resetDoubles();Process::$output='fixture-sensitive-wrong-binary';raises(fn()=>DuskDriver::chromeDriverVersion($settings),'CHROMEDRIVER_VERSION_UNKNOWN','wrong version format');
        resetDoubles();
        [$code,$text,$resolved]=doctor($settings);
        ck($code===0,'doctor baseline success');
        ck(str_contains($text,'для observe селекторы не нужны'),'unset auth selectors do not block observe');
        ck(str_contains($text,'База запусков: проверена.'),'database success explicit');
        ck(Process::$runs===0,'doctor does not execute driver without probe');
        ck($resolved->platformReads===1&&$resolved->accountReads===0,'random doctor does not resolve account');
        ck(!str_contains($text,'fixture-sensitive'),'normal doctor contains no fixture secret');
        resetDoubles();ChromeProcess::$mode='missing';
        [$code,$text]=doctor($settings,[],true);
        ck($code===1&&str_contains($text,'CHROMEDRIVER_MISSING'),'doctor classifies missing default driver');
        ck(str_contains($text,'Этап проверки: chromedriver'),'doctor reports driver stage');
        ck(!str_contains($text,'INTERNAL_ERROR')&&!str_contains($text,'схему parser.sqlite'),'driver failure no longer blames database');
        ck(!str_contains($text,'fixture-sensitive'),'verbose doctor redacts raw driver message');
        resetDoubles();
        [$code,$text]=doctor($settings,['probe-driver'=>true]);
        ck($code===0&&str_contains($text,'ChromeDriver --version: 142.0.7444.59'),'doctor version probe output');
        ck(Process::$runs===1&&!str_contains($text,'fixture-sensitive'),'doctor runs version once, no raw output');
        resetDoubles();Process::$mode='nonzero';
        [$code,$text]=doctor($settings,['probe-driver'=>true]);
        ck($code===1&&str_contains($text,'Этап проверки: chromedriver_version')&&str_contains($text,'CHROMEDRIVER_EXEC_FAILED'),'version execution error identifies stage');
        resetDoubles();$testApp->providers=[\Laravel\Dusk\DuskServiceProvider::class=>true];
        [$code,$text]=doctor($settings);
        ck($code===1&&str_contains($text,'DUSK_PROVIDER_ENABLED')&&ChromeProcess::$calls===0,'unsafe provider still rejected before driver');
        resetDoubles();$testApp->failProviders=true;
        [$code,$text]=doctor($settings,[],true);
        ck($code===1&&str_contains($text,'DOCTOR_CHECK_FAILED')&&str_contains($text,'Этап проверки: providers'),'unexpected error identifies actual stage');
        ck(str_contains($text,'Тип исключения: RuntimeException')&&!str_contains($text,'fixture-sensitive'),'verbose prints class without raw exception');
        [$code,$text]=doctor($settings);
        ck(!str_contains($text,'Тип исключения:'),'exception class optional in normal output');
        resetDoubles();$testApp->store->fail=true;
        [$code,$text]=doctor($settings);
        ck($code===1&&str_contains($text,'Этап проверки: run_store')&&!str_contains($text,'Браузер:'),'DB failure remains before browser check');
        resetDoubles();
        [$code,$text,$resolved]=doctor($settings,['account'=>'34']);
        ck($code===0&&$resolved->accountReads===1&&str_contains($text,'Аккаунт: #34'),'explicit account metadata supported');
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);
        if(!$socket)throw new \RuntimeException('Loopback fixture unavailable');
        try {
            $s=$settings;$s['proxy_object']=(object)['server'=>'socks5://'.stream_socket_get_name($socket,false)];
            [$code,$text]=doctor($s,['probe-proxy'=>true]);
            ck($code===0&&str_contains($text,'TCP-порт прокси доступен.'),'TCP probe uses loopback fixture');
            ck(str_contains($text,'не проверка SOCKS-рукопожатия'),'TCP probe not misrepresented as working proxy');
        }finally{fclose($socket);}
        resetDoubles();
        $source=file_get_contents($root.'/app/Ksan/Parser/Browser/DuskDriver.php');
        ck(str_contains($source,'$process=self::chromeDriverProcess($settings,['),'live launch shares driver preparation error mapping');
        ck(!str_contains(file_get_contents($root.'/app/Ksan/Console/Parser/ParserDoctorCommand.php'),'getTraceAsString'),'doctor does not print unsafe stack');
    }finally{unlink($file);rmdir($dir);}
    $report=['suite'=>'parser diagnostics v12.1','checks'=>count($checks),
        'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,
        'scope'=>'Offline framework/Dusk/Process doubles; no real Laravel or Dusk session; loopback TCP fixture only.'];
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
}
