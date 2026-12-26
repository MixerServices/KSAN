<?php
declare(strict_types=1);
namespace App\Ksan\Captcha;
use App\Ksan\Captcha\Contracts\Provider;
/** Project-wide API. Parser modules do not depend on a particular provider. */
final class Manager
{
    private array $instances=[];
    public function __construct(private array $definitions,private \Closure $factory,private ?\Closure $clock=null,private ?\Closure $sleep=null,private array $policy=[])
    { $this->clock??=static fn():float=>microtime(true);$this->sleep??=static fn(int $ms)=>usleep($ms*1000); }
    public function __debugInfo(): array { return ['providers'=>array_keys($this->definitions)]; }
    public function __serialize(): array { throw new CaptchaException('CAPTCHA_SECRET_SERIALIZATION','Не сериализуйте менеджер CAPTCHA.'); }
    public function options(bool $inherit=false): array
    {
        $out=$inherit?['inherit'=>'Наследовать']:[];$out['none']='Не использовать сервис';
        foreach($this->definitions as $id=>$definition){self::validId((string)$id);$out[$id]=(string)($definition['label']??$id);}
        return $out;
    }
    public static function validId(string $id): void
    { if(!preg_match('/^[a-z][a-z0-9_-]{0,47}$/D',$id)||in_array($id,['inherit','none'],true))throw new CaptchaException('CAPTCHA_PROVIDER_INVALID','Недопустимый идентификатор сервиса CAPTCHA.'); }
    public function provider(string $id): Provider
    {
        self::validId($id);
        if(!isset($this->definitions[$id]))throw new CaptchaException('CAPTCHA_PROVIDER_UNKNOWN','Сервис CAPTCHA не зарегистрирован.');
        if(!isset($this->instances[$id])) {
            $p=($this->factory)($id,$this->definitions[$id]);
            if(!$p instanceof Provider)throw new CaptchaException('CAPTCHA_PROVIDER_INVALID','Адаптер не реализует контракт Provider.');
            $this->instances[$id]=$p;
        }
        return $this->instances[$id];
    }
    public function solveTimeout(): int { return max(10,min(600,(int)($this->policy['solve_timeout']??180))); }
    public function solve(string $provider,#[\SensitiveParameter] array $task,int $timeout=120,?callable $check=null,?callable $event=null): Result
    {
        if($timeout<1||$timeout>600)throw new CaptchaException('CAPTCHA_TIMEOUT_INVALID','Время ожидания должно быть 1…600 секунд.');
        $deadline=($this->clock)()+$timeout;$check??=static function():void{};$event??=static function(string $name,array $data):void{};
        $check();$p=$this->provider($provider);
        $remaining=$deadline-($this->clock)();
        if($remaining<=0)throw new CaptchaException('CAPTCHA_TIMEOUT','Срок создания задачи истёк.');
        $id=$this->attempt(fn(float $left)=>$p->createTask($task,$left),'create',$provider,null,$deadline,$check,$event);unset($task);
        $event('captcha_task_created',['provider'=>$provider,'task_id'=>$id]);
        return $this->wait($p,$provider,$id,$deadline,$check,$event);
    }
    /** Continue an existing task without creating/charging for another one. */
    public function await(string $provider,int $taskId,int $timeout=120,?callable $check=null,?callable $event=null): Result
    {
        if($taskId<1||$timeout<1||$timeout>600)throw new CaptchaException('CAPTCHA_TIMEOUT_INVALID','Некорректный taskId или timeout.');
        return $this->wait($this->provider($provider),$provider,$taskId,($this->clock)()+$timeout,$check??static function():void{},$event??static function(string $name,array $data):void{});
    }
    private function wait(Provider $p,string $provider,int $id,float $deadline,callable $check,callable $event): Result
    {
        while(true) {
            // 5 seconds between every result query; cancellation/heartbeat every <=100ms.
            $next=($this->clock)()+max(5,min(30,(int)($this->policy['poll_interval']??5)));
            while(($this->clock)()<$next) {
                $check();$remaining=$deadline-($this->clock)();
                if($remaining<=0)throw new CaptchaException('CAPTCHA_TIMEOUT','Время ожидания результата истекло. Сохраните taskId; новая задача автоматически не создаётся.',$id);
                ($this->sleep)((int)max(1,min(100,ceil(min($next-($this->clock)(),$remaining)*1000))));
            }
            $check();$remaining=$deadline-($this->clock)();
            if($remaining<=0)throw new CaptchaException('CAPTCHA_TIMEOUT','Время ожидания результата истекло.',$id);
            $r=$this->attempt(fn(float $left)=>$p->getTaskResult($id,$left),'poll',$provider,$id,$deadline,$check,$event);$check();
            if(($this->clock)()>=$deadline)throw new CaptchaException('CAPTCHA_TIMEOUT','Сервис ответил после истечения срока.',$id);
            if($r->status==='ready'){$r->text();$event('captcha_task_ready',['provider'=>$provider,'task_id'=>$id,'cost'=>$r->cost]);return $r;}
        }
    }
    /** Повторяем только сетевые/временные ошибки. Известный ID никогда не заменяем новой задачей. */
    private function attempt(callable $request,string $phase,string $provider,?int $id,float $deadline,callable $check,callable $event): mixed
    {
        $max=max(1,min(10,(int)($this->policy[$phase.'_attempts']??3)));
        for($attempt=1;$attempt<=$max;$attempt++){
            $check();$left=$deadline-($this->clock)();
            if($left<=0)throw new CaptchaException('CAPTCHA_TIMEOUT','Истекло общее время CAPTCHA. Новая задача не создана.',$id);
            try{return $request($left);}
            catch(CaptchaException $e){
                if(!in_array($e->reason,['CAPTCHA_TRANSPORT_ERROR','CAPTCHA_HTTP_RETRYABLE','CAPTCHA_ERROR_NO_SLOT_AVAILABLE'],true)||$attempt===$max)
                    throw new CaptchaException($e->reason,$phase==='poll'
                        ? 'Опрос задачи #'.$id.' остановлен: '.$e->reason.'. ID сохранён; новая платная задача не создавалась.'
                        : 'Создание задачи остановлено: '.$e->reason.'. При потере ответа ранее отправленная задача могла быть оплачена.',$id??$e->taskId);
                $event('captcha_api_retry',['phase'=>$phase,'provider'=>$provider,'task_id'=>$id,'attempt'=>$attempt+1,'max_attempts'=>$max,'reason'=>$e->reason,'duplicate_charge_possible'=>$phase==='create']);
                $delay=max($phase==='poll'?5000:1000,min(30000,(int)($this->policy['retry_delay_ms']??5000)));
                $until=($this->clock)()+$delay/1000;
                while(($this->clock)()<$until){
                    $check();$left=$deadline-($this->clock)();
                    if($left<=0)throw new CaptchaException('CAPTCHA_TIMEOUT','Время повторных запросов истекло.',$id);
                    ($this->sleep)((int)max(1,min(100,ceil(min($until-($this->clock)(),$left)*1000))));
                }
            }
        }
        throw new \LogicException('CAPTCHA_ATTEMPTS_INVALID');
    }

}
