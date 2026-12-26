<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Stages;
use App\Ksan\Parser\{Context,ParserException};
use App\Ksan\Parser\Contracts\ChallengeHandler;

/** Один автоматический обработчик и проверка результата. Отображение окна не влияет на алгоритм. */
final class AutomaticChallenge
{
    public function __construct(private PageInspector $inspector,private ?ChallengeHandler $handler=null) {}
    public function resolve(Context $c,PageState $state): PageState
    {
        $c->checkStop();
        if (!$this->handler) throw new ParserException('CHALLENGE_NOT_CONFIGURED','Автоматический обработчик проверки страницы не подключён.');
        $c->challengePhase($state->state);
        if($c->challengeTotalAttempts>=($c->settings['max_challenge_total_attempts']??500))throw new ParserException('CHALLENGE_TOTAL_LIMIT','Достигнут общий защитный лимит CAPTCHA за запуск. Смена этапов его не сбрасывает.');
        if ($c->challengeAttempts>=($c->settings['max_challenge_attempts']??50)) throw new ParserException('CHALLENGE_LIMIT','Достигнут лимит CAPTCHA текущего этапа. Переход к другому этапу начинает отдельный счётчик.');
        $c->challengeAttempts++;$c->challengeTotalAttempts++;
        $deadline=$c->remainingDeadline(microtime(true)+($c->settings['challenge_timeout']??300));
        $c->recoveryGeneration++;
        $c->emit('challenge_started',['phase'=>$state->state,'attempt'=>$c->challengeAttempts,'total'=>$c->challengeTotalAttempts,'account_id'=>$c->settings['account_id']??null]);
        $previousUrl=$c->browser->currentUrl();
        try {$this->handler->handle($c,$state,$deadline);}
        catch(\App\Ksan\Captcha\CaptchaException $e){
            if(!in_array($e->reason,['CAPTCHA_TIMEOUT','CAPTCHA_ERROR_CAPTCHA_UNSOLVABLE','CAPTCHA_TRANSPORT_ERROR','CAPTCHA_HTTP_RETRYABLE','CAPTCHA_ERROR_NO_SLOT_AVAILABLE'],true))throw $e;
            $c->emit('captcha_retry',['reason'=>$e->reason,'attempt'=>$c->challengeAttempts,'max'=>(int)($c->settings['max_challenge_attempts']??50),'task_id'=>$e->taskId,'previous_task_may_be_charged'=>$e->taskId!==null]);
            // The provider failed BEFORE any answer was submitted; no browser POST is replayed.
            $c->pause(1000);$next=$this->inspector->inspect($c);$c->report($next->report());return $next;
        }
        catch(ParserException $e){
            if(!in_array($e->reason,['CAPTCHA_PAGE_CHANGED','AUTH_PAGE_CHANGED'],true))throw $e;
            $next=$this->inspector->inspect($c);$c->report($next->report());
            if($next->state===$state->state){
                $c->loginAttempted=false;$c->challengeChanged=null;
                $c->emit('captcha_replaced',['attempt'=>$c->challengeAttempts]);
                $c->pause($c->settings['state_poll_ms']??250);
            }
            return $next;
        }
        do {
            $c->checkStop();
            if (microtime(true)>=$deadline) throw new ParserException('CHALLENGE_TIMEOUT','Автоматическая проверка не подтверждена в отведённое время.');
            $next=$this->inspector->inspect($c); $c->report($next->report());
            if(($next->signals['captcha_rejected']??false)&&$next->requiresChallenge()&&$c->consumeCaptchaRejection()){
                $c->loginAttempted=false;$c->emit('captcha_rejected',['message'=>$c->safeSiteMessage()]);return $next;
            }
            if (!$next->requiresChallenge()) {
                $c->emit('challenge_cleared',['account_id'=>$c->settings['account_id']??null]);
                return $next; // Авторизацию отдельно проверит PageGate; unknown не становится authenticated.
            }
            if ($next->state!==$state->state || $c->browser->currentUrl()!==$previousUrl) {$c->loginAttempted=false;return $next;}
            // Повтор входа допускается только при действительно новой CAPTCHA/документе.
            if($c->challengeChanged&&($c->challengeChanged)()){
                $c->loginAttempted=false;$c->challengeChanged=null;
                $c->emit('captcha_replaced',['attempt'=>$c->challengeAttempts]);return $next;
            } // Новый этап получит собственный счётчик; общий предохранитель сохраняется.
            $c->pause($c->settings['state_poll_ms']??250);
        } while (true);
    }
}
