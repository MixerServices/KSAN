<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;
use App\Ksan\Parser\{Context,ParserException,CaptchaBindings};
use App\Ksan\Parser\Contracts\{ChallengeHandler,ImageChallengeSession,PageResourcesSession,PreparedChallengeSession};
use App\Ksan\Parser\Stages\{PageState,PageInspector,Authenticator,OriginGuard};
use App\Ksan\Captcha\{Manager,Tasks,CaptchaException};
/** Only the ordinary IMG forms described by this module. No iframe/Turnstile/phishing actions. */
final class Challenge implements ChallengeHandler
{
    private PageInspector $inspector;
    public function __construct(?PageInspector $inspector=null,private ?Manager $captcha=null)
    { $this->inspector=$inspector??new PageInspector(Selectors::defaults(),true,true); }
    public function handle(Context $context,PageState $state,float $deadline): void
    {
        $context->checkStop();OriginGuard::current($context);
        $current=$this->inspector->inspect($context);$context->report($current->report());
        if($current->state!==$state->state||!in_array($current->state,['prechallenge','login_challenge'],true))
            throw new ParserException('CHALLENGE_NOT_CONFIGURED','Для этого состояния нет обработчика обычной CAPTCHA-картинки.');
        if($state->state==='login_challenge'&&$context->loginAttempted)throw new ParserException('AUTH_ALREADY_ATTEMPTED','Повторная отправка той же неподтверждённой формы входа запрещена.');
        $binding=CaptchaBindings::resolve($context->settings['captcha']??[],$context->browser->currentUrl(),$state->state,$context->settings['captcha_endpoints']??[]);
        $context->emit('captcha_selected',$binding+['phase'=>$state->state]);
        if($binding['provider']==='none')throw new ParserException('CHALLENGE_NOT_CONFIGURED','Для этой страницы отправка CAPTCHA в сервис выключена. Выберите сервис в приватной карточке маркетплейса.');
        if(!$context->browser instanceof ImageChallengeSession)throw new ParserException('CAPTCHA_CAPTURE_UNAVAILABLE','Браузерный драйвер не поддерживает снимок отдельного элемента.');
        $api=$this->captcha??app(Manager::class);
        if(!$api->provider($binding['provider'])->configured())throw new CaptchaException('CAPTCHA_KEY_MISSING','Задайте API-ключ выбранного сервиса в настройках системы.');
        $s=$this->inspector->selectors($context);$pre=$state->state==='prechallenge';
        $image=$s[$pre?'prechallenge_image_selector':'captcha_image_selector'];
        $input=$s[$pre?'prechallenge_input_selector':'captcha_input_selector'];
        $button=$s[$pre?'prechallenge_submit_selector':'submit_selector'];
        if($image===''||$input===''||$button==='')throw new ParserException('CAPTCHA_SELECTORS_REQUIRED','Нужны проверенные селекторы картинки, поля ответа и кнопки.');
        if(!$pre){
            if(empty($context->settings['login_url']))throw new ParserException('LOGIN_URL_REQUIRED','Заполните «Базовая страница авторизации» в настройках сканера маркетплейса.');
            OriginGuard::form($context,$s);
        }
        if($context->browser instanceof PageResourcesSession){
            $context->emit('captcha_waiting_image',['phase'=>$state->state]);
            $context->browser->waitForChallenge($image,$input,$button,min($deadline,microtime(true)+($context->settings['image_timeout']??30)),function()use($context,$state){
                $context->checkStop();OriginGuard::current($context);
                $now=$this->inspector->inspect($context);$context->report($now->report());
                if($now->state!==$state->state)throw new ParserException('CAPTCHA_PAGE_CHANGED','Страница изменилась во время ожидания изображения; платная задача не создана.');
            });
        }
        if($context->browser instanceof PreparedChallengeSession){
            $context->browser->prepareChallenge($image,$input,$button,min($deadline,microtime(true)+($context->settings['image_timeout']??30)),function()use($context,$state){$context->checkStop();OriginGuard::current($context);if($this->inspector->inspect($context)->state!==$state->state)throw new ParserException('CAPTCHA_PAGE_CHANGED','Страница изменилась до снимка CAPTCHA.');});
        }
        $capture=$context->browser->captureChallenge($image,$input,$button);
        $context->checkStop();OriginGuard::current($context);
        $before=$this->inspector->inspect($context);$context->report($before->report());
        if($before->state!==$state->state)throw new ParserException('CAPTCHA_PAGE_CHANGED','Страница изменилась до отправки изображения; запрос отменён.');
        $context->browser->assertChallenge($capture,$image,$input,$button);
        $seconds=min($api->solveTimeout(),(int)floor($deadline-microtime(true)-5));
        if($seconds<5)throw new ParserException('CHALLENGE_TIMEOUT','Недостаточно времени для запроса и проверки результата.');
        $result=$api->solve($binding['provider'],Tasks::image($capture->bytes()),$seconds,
            fn()=>$context->checkStop(),fn(string $event,array $data)=>$context->emit($event,$data));
        $guard=function()use($context,$state,$capture,$image,$input,$button,$deadline):void{
            $context->checkStop();if(microtime(true)>=$deadline)throw new ParserException('CHALLENGE_TIMEOUT','Срок ответа CAPTCHA истёк.');
            OriginGuard::current($context);$now=$this->inspector->inspect($context);$context->report($now->report());
            if($now->state!==$state->state)throw new ParserException('CAPTCHA_PAGE_CHANGED','Страница изменилась, ответ CAPTCHA не применяется.');
            if($context->browser instanceof PageResourcesSession)$context->browser->waitForChallenge($image,$input,$button,min($deadline,microtime(true)+($context->settings['image_timeout']??30)),fn()=>$context->checkStop());
            $context->browser->assertChallenge($capture,$image,$input,$button);
        };
        $guard();
        $context->challengeChanged=function()use($context,$capture,$image,$input,$button):bool{
            try{$context->browser->assertChallenge($capture,$image,$input,$button);return false;}
            catch(ParserException $e){
                if($e->reason==='CAPTCHA_PAGE_CHANGED')return true;
                // При AJAX-отправке элементы могут кратко исчезать/быть disabled.
                // Ждём общий deadline, не повторяем POST и не создаём новую задачу по одному исчезновению.
                if(in_array($e->reason,['CAPTCHA_FORM_INVALID','CAPTCHA_IMAGE_UNAVAILABLE','CAPTCHA_CAPTURE_FAILED'],true))return false;
                throw $e;
            }
        };
        if(!$pre)(new Authenticator($this->inspector))->submitWithCaptcha($context,$input,$result->text(),$guard);
        else {
            $context->browser->type($input,$result->text());$guard();
            $context->emit('captcha_submit',['phase'=>$state->state,'task_id'=>$result->taskId]);
            try {
                if($context->browser instanceof \App\Ksan\Parser\Contracts\GuardedClickSession)$context->browser->clickGuarded($button,$deadline,$guard);
                else $context->browser->click($button);
            }catch(ParserException $e){
                if($e->reason!=='AUTH_SUBMIT_UNCONFIRMED')throw $e;
                $context->emit('auth_submit_unconfirmed');
            }
        }
        // API ready is not server acceptance. AutomaticChallenge/PageGate must inspect the next page.
        // No reportCorrect/Incorrect here: we have no unambiguous acceptance/rejection selector yet.
    }
}
