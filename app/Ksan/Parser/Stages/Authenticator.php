<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Stages;
use App\Ksan\Parser\{Context,LoginConfig,ParserException};
use App\Ksan\Parser\Contracts\GuardedClickSession;
final class Authenticator
{
    public function __construct(private PageInspector $inspector) {}
    private function assertLoginPage(Context $c,bool $withCaptcha=false): void
    {
        $state=$this->inspector->inspect($c);$c->report($state->report());
        if($state->state!==($withCaptcha?'login_challenge':'guest')||!$state->signals['login']||!$state->signals['password']||!$state->signals['submit'])
            throw new ParserException('AUTH_PAGE_CHANGED','Состояние страницы изменилось. Ввод/отправка формы остановлены; повторного нажатия нет.');
    }
    public function submit(Context $c): void { $this->perform($c); }
    public function submitWithCaptcha(Context $c,string $input,#[\SensitiveParameter] string $answer,\Closure $guard): void
    { $this->perform($c,$input,$answer,$guard); }
    private function perform(Context $c,?string $input=null,#[\SensitiveParameter] ?string $answer=null,?\Closure $guard=null): void
    {
        $s=$this->inspector->selectors($c);$withCaptcha=$input!==null;
        if(!LoginConfig::ready($s))throw new ParserException('AUTH_NOT_CONFIGURED','Задайте четыре обязательных CSS-селектора авторизации.');
        if(empty($c->settings['login_url']))throw new ParserException('LOGIN_URL_REQUIRED','Заполните «Базовая страница авторизации» в настройках сканера маркетплейса.');
        if($c->loginAttempted)throw new ParserException('AUTH_ALREADY_ATTEMPTED','Ожидается результат уже отправленной формы. Повторное нажатие не выполняется.');
        if($withCaptcha&&($answer===null||$answer===''||!$guard))throw new ParserException('CAPTCHA_RESULT_INVALID','Нет проверенного ответа CAPTCHA.');
        $this->assertLoginPage($c,$withCaptcha);OriginGuard::form($c,$s);if($guard)$guard();
        if($c->loginAttempts>=($c->settings['max_login_attempts']??50))throw new ParserException('AUTH_ATTEMPT_LIMIT','Достигнут лимит попыток текущего этапа входа.');
        
        $credentials=$c->credentials();$c->checkStop();
        $c->emit('browser_input_started',['field'=>'login']);
        $c->browser->type($s['login_selector'],$credentials->login());
        $c->emit('browser_input_completed',['field'=>'login']);
        OriginGuard::current($c);$this->assertLoginPage($c,$withCaptcha);OriginGuard::form($c,$s);
        $c->emit('browser_input_started',['field'=>'password']);
        $c->browser->type($s['password_selector'],$credentials->password());
        $c->emit('browser_input_completed',['field'=>'password']);
        unset($credentials);
        if($withCaptcha){$c->checkStop();$this->assertLoginPage($c,true);$guard();$c->emit('browser_input_started',['field'=>'captcha']);$c->browser->type($input,$answer);$c->emit('browser_input_completed',['field'=>'captcha']);unset($answer);}
        $c->checkStop();$this->assertLoginPage($c,$withCaptcha);OriginGuard::form($c,$s);if($guard)$guard();
        $c->loginAttempted=true;$c->loginAttempts++;$c->recoveryGeneration++;
        $c->emit('auth_submit',['account_id'=>$c->settings['account_id']??null]);
        try {
            if($c->browser instanceof GuardedClickSession)$c->browser->clickGuarded($s['submit_selector'],$c->remainingDeadline(microtime(true)+($c->settings['click_timeout']??20)),function()use($c,$s,$withCaptcha,$guard){
                $c->checkStop();$this->assertLoginPage($c,$withCaptcha);OriginGuard::form($c,$s);if($guard)$guard();
            });
            else $c->browser->click($s['submit_selector']);
        }catch(ParserException $e){
            if(in_array($e->reason,['AUTH_PAGE_CHANGED','CAPTCHA_PAGE_CHANGED'],true))$c->loginAttempted=false;
            if($e->reason!=='AUTH_SUBMIT_UNCONFIRMED')throw $e;
            $c->emit('auth_submit_unconfirmed');
        }
    }
}
