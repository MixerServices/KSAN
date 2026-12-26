<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Parser\{Settings,Registry,ParserException,LoginConfig,RunStore,AccountPool};
use App\Ksan\Parser\Browser\{DuskDriver,ChromeBinary};
use Symfony\Component\Console\Formatter\OutputFormatter;
final class ParserDoctorCommand extends Command
{
    protected $signature='ksan:parser:doctor {platform} {--account=} {--probe-proxy : Проверить TCP-порт прокси, не целевой сайт} {--probe-driver : Выполнить только ChromeDriver --version, без браузера и сайта}';
    protected $description='Проверить приватные настройки, Dusk, Chrome/ChromeDriver и окружение окна';
    public function handle(Settings $settings,Registry $registry): int
    {
        $stage='settings';
        try {
            $requested=AccountPool::requested((string)$this->option('account'));
            $s=$requested===null?$settings->platform((string)$this->argument('platform')):$settings->resolve((string)$this->argument('platform'),(string)$requested);
            $this->line($requested===null?'Аккаунт: случайный свободный при запуске; doctor его не резервирует.':'Аккаунт: #'.$requested);
            if(!function_exists('curl_init'))throw new ParserException('DOMAIN_CURL_REQUIRED','Включите PHP cURL для проверки доменов.');
            $this->line('Домены: разрешённые записи найдены; случайный выбор и проверка выполняются при запуске.');
            $this->line('Подключение сканера: '.($s['proxy_object']->server===null?'напрямую':'через прокси').'. Проверка доступности выполняется отдельно.');
            $stage='module';
            $this->line('Модуль: '.$registry->get($s['module'])->name());
            $this->line('Авторизация: '.(LoginConfig::ready(LoginConfig::effective($registry->defaults($s['module']),$s['login']))&&$s['login_url']?'селекторы настроены (PHP defaults + админка); вход/CAPTCHA требуют отдельной проверки':'не настроена; для observe селекторы не нужны'));
            $stage='run_store';
            app(RunStore::class)->check();
            $this->line('База запусков: проверена.');
            $this->line('Виртуальная рабочая область: '.implode(' × ',$s['window_size']).' CSS px.');
            $stage='chrome';
            $s['chrome_binary']=ChromeBinary::resolve((string)($s['chrome_binary']??''));
            $this->line(OutputFormatter::escape('Браузер: '.$s['chrome_binary']));
            $stage='requirements';
            DuskDriver::requirements($s);
            $this->line('Dusk/PHP и предварительные требования окружения: проверены.');
            $stage='providers';
            if(isset(app()->getLoadedProviders()[\Laravel\Dusk\DuskServiceProvider::class]))throw new ParserException('DUSK_PROVIDER_ENABLED','Отключите автоподключение DuskServiceProvider: ksan-parser-dependencies.php --apply и composer dump-autoload. Удалите его ручную регистрацию.');
            $stage='chromedriver';
            $this->line('ChromeDriver: проверка '.(trim((string)($s['chromedriver_binary']??''))===''?'штатного бинарника Laravel Dusk.':'пути из KSAN_PARSER_CHROMEDRIVER.'));
            DuskDriver::chromeDriverProcess($s);
            $this->line('ChromeDriver: процесс подготовлен, ещё не запущен.');
            if($this->option('probe-driver')){
                $stage='chromedriver_version';
                $this->line('ChromeDriver --version: '.DuskDriver::chromeDriverVersion($s));
            }
            if($this->option('probe-proxy')&&$s['proxy_object']->server){
                $stage='proxy_tcp';
                $p=parse_url($s['proxy_object']->server);$socket=@stream_socket_client('tcp://'.$p['host'].':'.$p['port'],$errno,$errstr,3);
                if(!$socket)throw new ParserException('PROXY_UNREACHABLE','TCP-порт прокси недоступен.');
                fclose($socket);$this->line('TCP-порт прокси доступен. Это не проверка SOCKS-рукопожатия и не доступности сайта.');
            }
            $this->info('Предварительные проверки завершены. Браузер и авторизация не запускались. Совместимость версий проверяется созданием Dusk-сессии.');return self::SUCCESS;
        }catch(\Throwable $e){
            $safe=$e instanceof ParserException?$e:new ParserException('DOCTOR_CHECK_FAILED','Проверка окружения не завершена. Повторите команду с -v и передайте код ошибки и этап. Базы и профили удалять не нужно.');
            $this->error($safe->reason.': '.$safe->getMessage());
            $this->line('Этап проверки: '.$stage);
            if($this->getOutput()->isVerbose()){
                // Имена анонимных классов могут включать путь; их не печатаем.
                $type=get_class($e);
                if(!preg_match('/\A[A-Za-z_\\\\][A-Za-z0-9_\\\\]*\z/',$type))$type='Throwable';
                $this->line('Тип исключения: '.$type.'. Сообщение и стек стороннего исключения не выводятся.');
            }
            return self::FAILURE;
        }
    }
}
