<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Parser\Contracts\BrowserSession;

/** Состояние только одного запуска. Реквизиты не сериализуются и не попадают в события. */
final class Context
{
    public bool $loginAttempted=false;
    public bool $loginNavigated=false;
    /** Счётчик текущего этапа. Общий защитный лимит не сбрасывается. */
    public int $challengeAttempts=0;
    public int $challengeTotalAttempts=0;
    public ?string $challengePhase=null;
    public bool $recovering=false;
    public function beginRecovery(): void
    {
        if($this->recovering)return;
        $this->recovering=true;
        $this->challengeAttempts=0;$this->challengePhase=null;$this->challengeChanged=null;
        $this->loginAttempts=0;$this->loginAttempted=false;$this->loginNavigated=false;$this->consumedRejection=null;
        $this->emit('session_recovering');
    }
    public function challengePhase(string $phase): void
    {
        if($this->challengePhase===$phase)return;
        $previous=$this->challengePhase;
        $this->challengePhase=$phase;$this->challengeAttempts=0;$this->challengeChanged=null;
        if($previous!==null)$this->emit('challenge_phase_reset',['previous'=>$previous,'phase'=>$phase]);
    }
    public function authenticated(): void
    {
        $wasRecovering=$this->recovering;
        $this->authenticatedOnce=true;$this->recovering=false;
        $this->challengeAttempts=0;$this->challengePhase=null;$this->challengeChanged=null;
        $this->loginAttempts=0;$this->loginAttempted=false;$this->loginNavigated=false;$this->consumedRejection=null;
        if($wasRecovering)$this->emit('session_restored');
    }
    private string $siteMessage='';
    private string $siteMessageId='';
    private ?string $consumedRejection=null;
    public function siteNotice(string $message,string $id): void {$this->siteMessage=$message;$this->siteMessageId=hash('sha256',$id."\0".$message);}
    public function siteNoticeId(): string {return $this->siteMessageId;}
    public function consumeCaptchaRejection(): bool
    {
        if($this->consumedRejection===$this->siteMessageId)return false;
        $this->consumedRejection=$this->siteMessageId;return true;
    }
    public function safeSiteMessage(): string
    {
        $text=$this->siteMessage;
        try{
            $credentials=$this->credentials();
            foreach([$credentials->login(),$credentials->password()]as $secret)
                if($secret!=='')$text=str_replace(array_unique([$secret,rawurlencode($secret),urlencode($secret)]),'[скрыто]',$text);
        }catch(\Throwable){return 'Текст уведомления скрыт: не удалось проверить его на реквизиты аккаунта.';}
        // Сохраняем строки сообщения, исключаем управляющие последовательности терминала.
        return preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/','',$text)??'';
    }
    public ?\Closure $challengeChanged=null;
    public int $loginAttempts=0;
    public int $recoveryGeneration=0;
    public bool $authenticatedOnce=false;
    public ?float $pageDeadline=null;
    public function remainingDeadline(float $deadline): float { return min($deadline,$this->pageDeadline??$deadline); }
    private ?string $lastSignals=null;
    private ?array $lastReport=null;
    public function lastReport(): ?array { return $this->lastReport; }
    public function __construct(
        public BrowserSession $browser,
        public array $settings,
        private \Closure $credentials,
        private \Closure $stop,
        private ?\Closure $events=null,
        private ?\Closure $controls=null,
        private ?\Closure $heartbeat=null,
        public ?\Closure $restart=null,
    ) {}
    public function restartBrowser(string $reason): bool
    {
        $this->checkStop();if(!$this->restart)return false;
        ($this->restart)($this,$reason);
        // A new document cannot reuse a pending CAPTCHA answer. Keep paid-attempt totals.
        $this->loginAttempted=false;$this->loginNavigated=false;$this->authenticatedOnce=false;
        $this->challengeChanged=null;$this->recovering=true;$this->recoveryGeneration++;
        return true;
    }
    /** Run a task in this same session; do not reset auth/CAPTCHA state per queue page. */
    public function withHeartbeat(\Closure $pulse,\Closure $work): mixed
    {
        $previous=$this->heartbeat;
        $this->heartbeat=static function()use($previous,$pulse):void{if($previous)$previous();$pulse();};
        try{return $work();}finally{$this->heartbeat=$previous;}
    }
    public function credentials(): Credentials { $this->checkStop(); return ($this->credentials)(); }
    public function stopped(): bool { return ($this->stop)(); }
    public function checkStop(): void
    {
        if ($this->stopped()) throw new ParserException('CANCELLED','Запуск остановлен оператором.');
        if ($this->heartbeat) ($this->heartbeat)();
    }
    public function interactive(): bool { return $this->controls!==null && !($this->settings['headless']??false); }
    public function control(): ?string { return $this->controls ? ($this->controls)() : null; }
    private ?array $lastCaptchaBinding=null;
    public function emit(string $name,array $data=[]): void
    {
        if (!$this->events) return;
        // Report the binding once per state, including a return to a previous phase.
        if ($name==='captcha_binding') {
            if ($data===$this->lastCaptchaBinding) return;
            $this->lastCaptchaBinding=$data;
        }
        ($this->events)($name,$data);
    }
    public function report(array $report): void
    {
        $this->lastReport=$report;
        $signature=json_encode(array_intersect_key($report,array_flip(['state','stage','authentication','terminal_confirmed','protection_confirmed'])),JSON_THROW_ON_ERROR);
        if ($signature!==$this->lastSignals) { $this->lastSignals=$signature; $this->emit('page',$report); }
    }
    public function pause(int $milliseconds): void
    {
        $until=microtime(true)+$milliseconds/1000;
        do { $this->checkStop(); usleep((int) min(100000,max(1,($until-microtime(true))*1000000))); } while (microtime(true)<$until);
    }
}
