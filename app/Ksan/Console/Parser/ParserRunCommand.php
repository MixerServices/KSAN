<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use App\Ksan\Parser\{Settings,Registry,Runner,ParserException,AccountPool};
use App\Ksan\Parser\Jobs\RunParserJob;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class ParserRunCommand extends Command
{
    protected $signature='ksan:parser:run {platform : ID или точный code маркетплейса} {step=open : open, login, auth.check, auth.verify, cities.sync, districts.sync, categories.sync, sellers.sync, descriptions.sync, page.inspect, page.observe}
        {--account= : Предпочтительный ID; занятый профиль заменяется свободным}
        {--strict-account : Не заменять указанный аккаунт, если он занят}
        {--headless : Скрыть окно} {--headed : Показать окно}
        {--hold= : Секунды пассивного наблюдения; по умолчанию 0 — закрыть после сценария}
        {--once : Завершить после одного сценария, без наблюдения}
        {--log : Подробный безопасный журнал событий} {--trace : Показать булевы признаки страницы в PHP}
        {--json : NDJSON: одно безопасное событие на строку}
        {--queue : Отправить конечную задачу в очередь} {--connection= : Подключение очереди}';
    protected $aliases=['ksan:parser:open'];
    protected $description='Dusk: автоматический сценарий без STDIN; случайный свободный аккаунт';

    public function handle(Settings $settings,Registry $registry): int
    {
        try {
            $platform=(string)$this->argument('platform'); $account=(string)$this->option('account');
            $requested=AccountPool::requested($account); $strict=(bool)$this->option('strict-account');
            if($strict&&$requested===null)throw new ParserException('IDS_REQUIRED','--strict-account требует конкретный --account.');
            $step=(string)$this->argument('step');
            $queued=(bool)$this->option('queue'); $once=(bool)$this->option('once');
            if ($this->option('headless') && $this->option('headed')) throw new ParserException('MODE_CONFLICT','Укажите только один режим окна.');
            if ($queued && ($once || ($this->option('trace')||$this->option('log')))) throw new ParserException('QUEUE_OPTION','--once, --trace и --log используются в непосредственном консольном запуске.');
            if ($once && $this->option('hold')!==null) throw new ParserException('MODE_CONFLICT','Выберите --once либо --hold.');
            $overrides=[];
            if ($this->option('headless')) $overrides['headless']=true;
            if ($this->option('headed')) $overrides['headless']=false;
            $hold=filter_var($this->option('hold')??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>$queued?600:86400]]);
            if ($hold===false) throw new ParserException('INVALID_HOLD','--hold: 0…86400 секунд, для очереди 0…600.');
            // Здесь аккаунт не выбирается. Job получит аккаунт только в момент исполнения.
            $s=$requested===null ? $settings->platform($platform,$overrides) : $settings->resolve($platform,(string)$requested,$overrides);
            $platform=(string)$s['platform_id'];
            if (!in_array($step,$registry->get($s['module'])->capabilities(),true)) throw new ParserException('STEP_NOT_IMPLEMENTED','Шаг ещё не реализован. Посмотрите ksan:parser:modules.');
            if ($queued) {
                $connection=(string)($this->option('connection')??config('ksan-parser.queue_connection'));
                $q=config('queue.connections.'.$connection);
                $timeout=RunParserJob::timeoutFor($s,$hold,$step);
                \App\Ksan\Parser\QueuePolicy::assertSafe($connection,$q,$timeout);
                if ($q['driver']==='sqs') $this->outputEvent('notice',['message'=>'SQS Visibility Timeout должен быть больше '.($timeout+30).' секунд.']);
                $job=new RunParserJob((int)$platform,$requested??0,$step,$hold,$overrides['headless']??null,$timeout,$strict);
                $job->onConnection($connection)->onQueue((string)config('ksan-parser.queue'));
                app(Dispatcher::class)->dispatch($job);
                $this->outputEvent('queued',['platform_id'=>(int)$platform,'account_id'=>$requested]);
                return self::SUCCESS;
            }
            if ($this->option('connection')!==null) throw new ParserException('QUEUE_OPTION','--connection используется только с --queue.');
            $cancelled=false;
            if (function_exists('pcntl_signal')) $this->trap([SIGINT,SIGTERM],function() use (&$cancelled): void { $cancelled=true; });
            if ($hold>0) $this->outputEvent('notice',['message'=>'Наблюдение '.$hold.' сек. без ожидания клавиатуры; раннее завершение — Ctrl+C или закрытие окна.']);
            $result=app(Runner::class)->run($platform,$account,$step,$hold,$overrides,
                fn(string $name,array $data)=>$this->outputEvent($name,$data),null,
                static function() use (&$cancelled): bool { return $cancelled; },$once,$strict);
            return $result['status']==='cancelled'?130:(in_array($result['status'],['succeeded','closed'],true)?self::SUCCESS:self::FAILURE);
        } catch (\Throwable $e) {
            $safe=ParserException::safe($e); $this->outputEvent('error',['reason'=>$safe->reason,'message'=>$safe->getMessage()]);
            return self::FAILURE;
        } finally {
            $this->untrap();
        }
    }

    private function outputEvent(string $name,array $data): void
    {
        \App\Ksan\Parser\BrowserEventLogger::write($name,$data);
        if($this->option('log')||in_array($name,['browser_read_wait','browser_restarting','browser_restarted','captcha_retry','sync_progress','sync_task_error'],true)){ConsoleEvents::output($this,$name,$data,(bool)$this->option('log'),(bool)$this->option('json'));return;}
        if ($this->option('json')) {
            $this->output->writeln(json_encode(['event'=>$name,'data'=>$data],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),\Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
            return;
        }
        $text=match($name) {
            'collection_image_queued'=>'Логотип в очереди #'.$data['job_id'].': продавец #'.$data['seller_id'].' · витрина #'.$data['card_id'].'; скачивает ksan:media:work.',
            'collection_image_saved'=>'Логотип сохранён локально: продавец #'.$data['seller_id'].' · витрина #'.$data['card_id'].' · '.$data['photo_uid'].($data['profile_linked']?' · привязан к общему профилю':''),
            'collection_image_error'=>'Логотип продавца #'.$data['external_id'].': '.$data['reason'].' · '.$data['message'],
            'domain_check'=>'Проверка домена #'.$data['endpoint_id'].': '.$data['origin'],
            'domain_status'=>'Домен #'.$data['endpoint_id'].': '.$data['status'].' ('.$data['reason'].')'.($data['cached']?' · кеш':''),
            'domain_selected'=>'Выбран домен #'.$data['endpoint_id'].': '.$data['origin'].'; закреплён на этот запуск.',
            'verification_failed'=>'/challenge · '.$data['reason'],
            'selected'=>'Маркетплейс #'.$data['platform_id'].' → аккаунт #'.$data['account_id'].' ('.($data['selection']==='fallback'?'замена занятого #'.($data['requested_id']??''):$data['selection']).'); модуль '.$data['module'],
            'starting'=>'Run '.$data['id']."\nПрофиль: ".$data['profile_path']."\nРежим: ".($data['headless']?'headless':'видимое окно')."\nВиртуальная рабочая область: ".implode(' × ',$data['window_size']??[800,600]).' CSS px.',
            'collection_progress','collection_complete'=>'Каталог: страниц '.$data['pages'].'; записей '.$data['seen'].'; изменено '.$data['changed'].'; новых магазинов '.$data['created'].'; защищено '.$data['locked'].'; локальных фото '.($data['images_saved']??0).'; фото в очереди '.($data['images_queued']??0).'; ошибок фото '.$data['image_errors'].'; расхождений категорий '.$data['category_conflicts'],
            'collection_limit'=>'Найдено страниц: '.$data['pages_found'].'; защитный предел: '.$data['max_pages'],
            'stage'=>$this->option('trace')?ConsoleEvents::authLabel($data):'',
            'page','diagnostic'=>$name==='diagnostic' || $this->option('trace') ? "PHP page state:\n".json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : '',
            'navigation_started'=>'Переходим по приватной ссылке из БД через настроенный прокси.',
            'page_opened'=>'Страница открыта. CAPTCHA и авторизация не определяются; реквизиты не вводятся.',
            'captcha_selected','captcha_binding'=>($name==='captcha_selected'||$this->option('trace'))?'CAPTCHA: '.$data['provider'].'; источник '.$data['source'].'; состояние '.$data['phase']:'',
            'captcha_waiting_image'=>'CAPTCHA: ожидаю загрузку изображения и готовность формы.',
            'protection_waiting'=>'Cloudflare: ожидаю завершения проверки; профиль сохраняется.',
            'protection_cleared'=>'Cloudflare: проверка исчезла, продолжаю сценарий.',
            'images_policy_fallback'=>'Блокировка изображений недоступна; продолжаю с изображениями.',
            'captcha_api_retry'=>'CAPTCHA API: повтор '.($data['phase']==='create'?'создания':'опроса').' '.$data['attempt'].'/'.$data['max_attempts'].(!empty($data['task_id'])?'; прежняя задача #'.$data['task_id']:'; возможно повторное списание после потери ответа'),
            'site_auth_error'=>"Сообщение Bumerang при входе:\n".$data['message'],
            'captcha_rejected'=>"Bumerang отклонил CAPTCHA; повторяем в пределах лимита:\n".$data['message'],
            'captcha_replaced'=>'CAPTCHA действительно обновилась: ожидаем новую картинку; счётчик попыток не сбрасывается.',
            'captcha_task_created'=>'CAPTCHA: задача #'.$data['task_id'].' создана в '.$data['provider'],
            'captcha_task_ready'=>'CAPTCHA: ответ задачи #'.$data['task_id'].' готов; подтверждение сайта ещё не проверено.',
            'captcha_submit'=>'Отправка ответа CAPTCHA; задача #'.$data['task_id'],
            'challenge_started'=>'Автоматический этап проверки: '.$data['phase'].'; попытка '.$data['attempt'],
            'challenge_cleared'=>'Признак проверки исчез. Авторизация проверяется отдельно.',
            'challenge_phase_reset'=>'Новый этап '.$data['phase'].': счётчик CAPTCHA начинается заново; общий защитный лимит сохранён.',
            'session_recovering'=>'Сбор приостановлен для текущего профиля: восстанавливаем доступ.',
            'session_restored'=>'Вход подтверждён. Счётчики этапов обнулены; продолжаем работу текущего профиля.',
            'auth_submit_unconfirmed'=>'Ответ на команду клика не получен. Наблюдаем страницу, повторно кнопку не нажимаем.',
            'auth_submit'=>'Одна отправка формы входа. Значения реквизитов в журнал не выводятся.',
            'protection_pending'=>'Обнаружен антибот Cloudflare; подтверждаем признак повторным чтением страницы.',
            'protection_stop'=>$data['reason'].': запуск остановлен; '.($data['profile_reset']?'профиль будет очищен после закрытия Chrome.':'профиль сохраняется.'),
            'terminal_pending'=>'Обнаружен признак '.$data['state'].'; выполняется повторная проверка.',
            'account_retired'=>'Аккаунт #'.$data['account_id'].' отключён: '.$data['reason'].'. Переключения на другой аккаунт не будет.',
            'profile_cleared'=>'Chrome закрыт; профиль аккаунта #'.$data['account_id'].' удалён.',
            'profile_clear_deferred'=>'Очистка профиля отложена (закрытие/права/блокировка): '.$data['reason'],
            'return_to_target'=>'Возвращаемся к запрошенной странице после входа или проверки.',
            'notice'=>$data['message'],
            'queued'=>'Задание отправлено. '.($data['account_id']===null?'Случайный аккаунт выберет worker.':'Выбран явный ID аккаунта.'),
            'error'=>$data['reason'].': '.$data['message'],
            'finished'=>'Запуск '.$data['id'].': '.$data['status'].($data['error_code']?' ['.$data['error_code'].'] '.$data['message']:''),
            default=>'',
        };
        if ($text!=='') $this->line(OutputFormatter::escape($text));
    }
}
