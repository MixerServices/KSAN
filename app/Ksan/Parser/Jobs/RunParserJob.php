<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Jobs;
use App\Ksan\Parser\{Runner,Settings,ParserException};
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue,SerializesModels};
final class RunParserJob implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;
    public int $tries=0;
    public int $maxExceptions=1;
    public int $waitUntil;
    public bool $failOnTimeout=true;
    /** account=0 означает случайный свободный аккаунт во время исполнения, не dispatch. Секретов в payload нет. */
    public function __construct(public int $platform,public int $account,public string $step,public int $hold,public ?bool $headless,public int $timeout,public bool $strictAccount=false)
    {if($platform<1||$account<0||$hold<0||$hold>600)throw new ParserException('QUEUE_ARGUMENTS','Некорректные параметры задания парсера.');$this->waitUntil=time()+1800;}
    public function retryUntil(): \DateTimeInterface {return (new \DateTimeImmutable())->setTimestamp(($this->waitUntil??time())+$this->timeout);}
    public static function timeoutFor(array $s,int $hold,string $step='open'): int
    {return 2*(int)$s['startup_timeout']+4*(int)$s['navigation_timeout']+6*(int)$s['auth_timeout']+30*(int)$s['command_timeout']+(int)($s['max_challenge_attempts']??50)*(int)($s['challenge_timeout']??300)+(int)($s['page_timeout']??3600)+(int)($s['cloudflare_timeout']??60)+$hold+180+(int)($s['domain_attempts']??5)*(int)($s['domain_timeout']??30)+(int)($s['browser_restarts']??3)*((int)$s['startup_timeout']+(int)($s['read_retry_timeout']??90)+(int)($s['domain_timeout']??30))+(str_ends_with($step,'.sync')?(int)($s['collection']['run_timeout']??3600):0);}
    public function handle(Runner $runner,Settings $settings): void
    {
        if(!isset($this->platform,$this->account))throw new ParserException('LEGACY_JOB','Задание v9 несовместимо. Создайте новое с ID маркетплейса/аккаунта.');
        $overrides=$this->headless===null?[]:['headless'=>$this->headless];
        $account=$this->account===0?'':(string)$this->account;
        $s=$this->account===0?$settings->platform((string)$this->platform,$overrides):$settings->resolve((string)$this->platform,$account,$overrides);
        if($this->timeout<self::timeoutFor($s,$this->hold,$this->step))throw new ParserException('QUEUE_TIMEOUT_CHANGED','Настройки тайм-аутов изменились. Отправьте задание заново.');
        $event=static fn(string $name,array $data)=>\App\Ksan\Parser\BrowserEventLogger::write($name,$data+['platform_id'=>$this->platform,'headless'=>$overrides['headless']??(bool)config('ksan-parser.headless',true)]);
        $result=$runner->run((string)$this->platform,$account,$this->step,$this->hold,$overrides,
            event:$event,stop:static fn():bool=>app()->bound('queue.worker')&&app('queue.worker')->shouldQuit,strictAccount:$this->strictAccount??false);
        // Отложить только ожидание свободного профиля. Уже начатый сценарий/CAPTCHA не повторяется.
        if(in_array($result['error_code']??'',['NO_FREE_ACCOUNTS','MARKETPLACE_BUSY','SETTINGS_BUSY','PROFILE_BUSY','EXTERNAL_PROFILE_LOCK'],true)&&empty($result['account_id'])){
            if(!isset($this->waitUntil))throw new ParserException('QUEUE_REDISPATCH_REQUIRED','Старое задание ожидает занятый профиль. Отправьте его заново после обновления.');
            if(time()<$this->waitUntil){$this->release(15);return;}
            throw new ParserException('ACCOUNT_WAIT_TIMEOUT','За 30 минут свободный профиль не появился. Проверьте аккаунты и очередь.');
        }
        if(!in_array($result['status'],['succeeded','closed'],true))throw new ParserException($result['error_code']??'JOB_STOPPED',$result['message']??'Задание парсера остановлено.');
    }
}
