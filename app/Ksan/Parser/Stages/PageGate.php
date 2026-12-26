<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Stages;
use App\Ksan\Parser\{Context,ParserException};
use App\Ksan\Parser\Contracts\{ChallengeHandler,PageResourcesSession};

/** Все подмодули открывают страницы через этот шлюз, сохраняя аккаунт/профиль/целевой URL. */
final class PageGate
{
    private AutomaticChallenge $challenge;
    private Authenticator $auth;
    public function __construct(private PageInspector $inspector,?ChallengeHandler $handler=null)
    { $this->challenge=new AutomaticChallenge($inspector,$handler);$this->auth=new Authenticator($inspector); }
    public function inspect(Context $c): array { return $this->inspector->inspect($c)->report(); }
    public function check(Context $c): array
    {
        $state=$this->inspector->inspect($c);
        if($state->terminal())return $this->confirmTerminal($c,$state);
        return $state->report(); // Диагностика не выполняет проверку/вход и не удаляет профиль.
    }
    public function visit(Context $c,string $url,bool $authorize=true,bool $needsImages=false): array
    { return $this->access($c,$url,$authorize,$needsImages,true); }
    /** Восстановить уже открытую проверку, не перезагружая её сначала целевым URL. */
    public function recover(Context $c,string $url,bool $needsImages=false): array
    { return $this->access($c,$url,true,$needsImages,false); }
    public function afterReadFailure(Context $c,string &$url,ParserException $failure): array
    {
        $origin=\App\Ksan\DomainUrls::origin($url);
        $result=$this->access($c,$url,true,false,false,$failure);
        $url=$this->currentTarget($c,$url,$origin);
        return $result;
    }
    /** Rebase a previously validated target only after this worker selected a new trusted origin. */
    public function currentTarget(Context $c,string $url,?string $oldOrigin): string
    {
        $origin=(string)($c->settings['domain_origin']??$oldOrigin??'');
        return $oldOrigin&&$origin!==$oldOrigin&&str_starts_with($url,$oldOrigin.'/')?$origin.substr($url,strlen($oldOrigin)):$url;
    }
    private function access(Context $c,string $url,bool $authorize,bool $needsImages,bool $navigate,?ParserException $initialFailure=null): array
    {
        $outer=$c->pageDeadline;$c->pageDeadline=$c->remainingDeadline(microtime(true)+($c->settings['page_timeout']??18000));
        try{
            while(true){
                try{if($initialFailure){$failure=$initialFailure;$initialFailure=null;throw $failure;}return $this->attemptAccess($c,$url,$authorize,$needsImages,$navigate);}
                catch(ParserException $e){
                    if(!$authorize||!\App\Ksan\Parser\Browser\BrowserFailure::recoverable($e->reason))throw $e;
                    $oldOrigin=(string)($c->settings['domain_origin']??'');
                    if(microtime(true)>=$c->pageDeadline||!$c->restartBrowser($e->reason))throw $e;
                    $newOrigin=(string)($c->settings['domain_origin']??'');
                    if($oldOrigin!==''&&$oldOrigin!==$newOrigin&&str_starts_with($url,$oldOrigin.'/'))$url=$newOrigin.substr($url,strlen($oldOrigin));
                    OriginGuard::target($c,$url);$navigate=true;
                }
            }
        }finally{$c->pageDeadline=$outer;}
    }
    private function attemptAccess(Context $c,string $url,bool $authorize,bool $needsImages,bool $navigate): array
    {
        OriginGuard::target($c,$url);
        if(!$authorize){$c->browser->navigate($url,$c->settings['navigation_timeout']);return $this->check($c);}
        $previousDeadline=$c->pageDeadline;
        $c->pageDeadline=$c->remainingDeadline(microtime(true)+($c->settings['page_timeout']??3600));
        $returns=0;
        try {
            do {
                // Новая попытка входа только после успеха на предыдущем запросе.
                if($c->authenticatedOnce){$c->loginAttempted=false;$c->loginNavigated=false;}
                $c->authenticatedOnce=false;
                $before=$navigate?$c->recoveryGeneration:-1;
                $loadImages=$needsImages||$url===($c->settings['login_url']??null)||!($c->settings['html_without_images']??true);
                if($c->browser instanceof PageResourcesSession&&!$c->browser->setImageLoading($loadImages))$c->emit('images_policy_fallback');
                if($navigate)$c->browser->navigate($url,$c->settings['navigation_timeout']);
                $navigate=true;
                $result=$this->ensure($c);
                if($result['authentication']!=='authenticated')return $result;
                if($needsImages&&$c->browser instanceof PageResourcesSession){
                    $imageRestarts=0;
                    do {
                        try {
                            $c->browser->waitForImages($c->remainingDeadline(microtime(true)+($c->settings['image_timeout']??30)),function()use($c){
                                $c->checkStop();OriginGuard::current($c);
                                if($this->inspector->inspect($c)->state!=='authenticated')throw new ParserException('PAGE_CHANGED','Страница изменилась во время загрузки изображений.');
                            });
                            break;
                        }catch(ParserException $e){
                            if($e->reason!=='PAGE_CHANGED')throw $e;
                            if(++$imageRestarts>($c->settings['max_target_returns']??3))throw new ParserException('TARGET_RETURN_LIMIT','Страница многократно меняется во время загрузки изображений.');
                            if($c->authenticatedOnce){$c->loginAttempted=false;$c->loginNavigated=false;}
                            $c->authenticatedOnce=false;$c->recoveryGeneration++;
                            $result=$this->ensure($c);
                            if($result['authentication']!=='authenticated')return $result;
                        }
                    }while(true);
                }
                $interrupted=$c->recoveryGeneration!==$before;
                if(!$interrupted||$url===($c->settings['login_url']??null)||$this->samePage($url,$c->browser->currentUrl()))break;
                if(++$returns>($c->settings['max_target_returns']??3))throw new ParserException('TARGET_RETURN_LIMIT','Проверка снова перенаправляет запрос. Достигнут лимит возвратов к исходной странице.');
                $c->emit('return_to_target',['attempt'=>$returns]);
            } while(true);
            if(!$needsImages&&($c->settings['html_without_images']??true)&&$url!==($c->settings['login_url']??null)&&$c->browser instanceof PageResourcesSession)
                if(!$c->browser->setImageLoading(false))$c->emit('images_policy_fallback');
            return $result;
        } catch(\Throwable $e){$c->authenticatedOnce=false;throw $e;}
        finally {$c->pageDeadline=$previousDeadline;}
    }
    private function samePage(string $a,string $b): bool { return explode('#',$a,2)[0]===explode('#',$b,2)[0]; }
    public function ensure(Context $c): array
    {
        $localDeadline=microtime(true)+($c->settings['page_timeout']??3600);
        $deadline=$c->remainingDeadline(microtime(true)+$c->settings['auth_timeout']);
        do {
            $c->checkStop();
            if(microtime(true)>=min($localDeadline,$c->pageDeadline??$localDeadline))throw new ParserException('PAGE_RECOVERY_TIMEOUT','Истекло общее время восстановления страницы. Профиль сохранён.');
            $state=$this->inspector->inspect($c);$c->report($state->report());
            if($state->state==='phishing'){
                if($this->waitPhishingClear($c,min($localDeadline,$c->pageDeadline??$localDeadline))){
                    $deadline=$c->remainingDeadline(microtime(true)+$c->settings['auth_timeout']);
                    continue;
                }
                return $state->report();
            }
            if(in_array($state->state,['guest','prechallenge','challenge','login_challenge','cloudflare'],true))$c->beginRecovery();
            if($state->state==='cloudflare'){
                $this->waitProtection($c,min($localDeadline,$c->pageDeadline??$localDeadline));
                $deadline=$c->remainingDeadline(microtime(true)+$c->settings['auth_timeout']);continue;
            }
            if($state->terminal()){
                $report=$this->confirmTerminal($c,$state);if($report['terminal_confirmed'])return $report;
                $c->pause($c->settings['state_poll_ms']??250);continue;
            }
            if($state->requiresChallenge()){
                if(($state->signals['captcha_rejected']??false)&&$c->consumeCaptchaRejection()){
                    $c->loginAttempted=false;$c->emit('captcha_rejected',['message'=>$c->safeSiteMessage()]);
                }
                $this->challenge->resolve($c,$state);
                $deadline=$c->remainingDeadline(microtime(true)+$c->settings['auth_timeout']);continue;
            }
            if($state->state==='authenticated'){$c->authenticated();return $state->report();}
            if($state->state==='rejected')return $state->report();
            $selectors=$this->inspector->selectors($c);
            if($selectors['success_selector']==='')throw new ParserException('AUTH_NOT_CONFIGURED','Не задан проверенный селектор успешного входа. Вход не подтверждён.');
            if($state->state==='guest'&&!$c->loginAttempted){
                if($c->browser instanceof PageResourcesSession)$c->browser->setImageLoading(true);
                if($state->signals['login']&&$state->signals['password']&&$state->signals['submit']){
                    try{$this->auth->submit($c);}catch(ParserException $e){if($e->reason!=='AUTH_PAGE_CHANGED')throw $e;$c->pause($c->settings['state_poll_ms']??250);continue;}
                    $deadline=$c->remainingDeadline(microtime(true)+$c->settings['auth_timeout']);continue;
                }
                if(!$c->loginNavigated){
                    $url=$c->settings['login_url']??null;if(!$url)throw new ParserException('LOGIN_URL_REQUIRED','Заполните «Базовая страница авторизации» в настройках сканера маркетплейса.');
                    OriginGuard::target($c,$url);$c->loginNavigated=true;$c->recoveryGeneration++;
                    $c->browser->navigate($url,$c->settings['navigation_timeout']);
                    $deadline=$c->remainingDeadline(microtime(true)+$c->settings['auth_timeout']);continue;
                }
            }
            $c->pause($c->settings['state_poll_ms']??250);
        } while(microtime(true)<$deadline);
        return $state->report();
    }
    /** Read-only checks; an operator can clear the warning in the visible browser. */
    private function waitPhishingClear(Context $c,float $totalDeadline): bool
    {
        $c->emit('phishing_warning_waiting');
        $checks=max(1,min(10,(int)($c->settings['phishing_checks']??5)));
        $interval=max(100,min(30000,(int)($c->settings['phishing_poll_ms']??3000)));
        $cleared=\App\Ksan\Parser\Browser\CloudflareProtectionWait::untilCleared(
            function()use($c):bool {
                $state=$this->inspector->inspect($c);
                $c->report($state->report());
                return $state->state==='phishing';
            },
            function(int $ms)use($c,$totalDeadline):void {
                $remaining=$totalDeadline-microtime(true);
                if($remaining<=0)return;
                $c->pause(min($ms,max(1,(int)($remaining*1000))));
            },
            function()use($c,$totalDeadline):void {
                $c->checkStop();
                if(microtime(true)>=$totalDeadline)throw new ParserException('PAGE_RECOVERY_TIMEOUT','Истекло время ожидания страницы. Профиль сохранён.');
            },$checks,$interval,$c->browser
        );
        $c->emit($cleared?'phishing_warning_cleared':'phishing_warning_persisted',['checks'=>$checks]);
        return $cleared;
    }
    private function waitProtection(Context $c,float $totalDeadline): void
    {
        $c->recoveryGeneration++;$c->emit('protection_waiting');
        if($c->browser instanceof PageResourcesSession)$c->browser->setImageLoading(true);

        $progressSeen=false;
        $progressComplete=false;
        $progressDeadline=null;
        $normalDeadline=null;

        do {
            $c->checkStop();
            $state=$this->inspector->inspect($c);
            $c->report($state->report());

            if($state->state!=='cloudflare'){
                $c->emit('protection_cleared');
                return;
            }

            $signals=$state->signals;
            if(!$progressSeen && !empty($signals['cf_analysis_page'])){
                $progressSeen=true;
                $progressDeadline=min(
                    $totalDeadline,
                    microtime(true)+max(10,min(120,(int)($c->settings['cloudflare_progress_timeout']??120)))
                );
                $c->emit('cloudflare_progress_waiting',[
                    'timeout_seconds'=>max(10,min(120,(int)($c->settings['cloudflare_progress_timeout']??120)))
                ]);
            }

            if($progressSeen && !$progressComplete && !empty($signals['cf_verifying_100'])){
                $progressComplete=true;
                $normalDeadline=min(
                    $totalDeadline,
                    microtime(true)+max(1,min(600,(int)($c->settings['cloudflare_timeout']??90)))
                );
                $c->emit('cloudflare_progress_complete',['next_timeout_seconds'=>max(1,min(600,(int)($c->settings['cloudflare_timeout']??90)))]);
            }

            if($progressSeen && !$progressComplete){
                if(microtime(true)>=$progressDeadline){
                    throw new ParserException(
                        'CLOUDFLARE_PROGRESS_TIMEOUT',
                        'Cloudflare не показал «Verifying… 100%» за отведённое время. Профиль и аккаунт сохранены; проверка не обходилась и страница автоматически не перезагружалась.'
                    );
                }
                $poll=max(250,min(5000,(int)($c->settings['cloudflare_progress_poll_ms']??1000)));
                $c->pause(min($poll,max(1,(int)(($progressDeadline-microtime(true))*1000))));
                continue;
            }

            if(!$progressSeen && $normalDeadline===null){
                $normalDeadline=min(
                    $totalDeadline,
                    microtime(true)+max(1,min(600,(int)($c->settings['cloudflare_timeout']??90)))
                );
            }
            $deadline=$normalDeadline??$totalDeadline;
            if(microtime(true)>=$deadline){
                throw new ParserException(
                    'CLOUDFLARE_TIMEOUT',
                    'Cloudflare не завершил проверку автоматически. Профиль и аккаунт сохранены; требуется ручная проверка.'
                );
            }
            $poll=max(250,min(5000,(int)($c->settings['state_poll_ms']??250)));
            $c->pause(min($poll,max(1,(int)(($deadline-microtime(true))*1000))));
        } while(true);
    }
    private function confirmTerminal(Context $c,PageState $first): array
    {
        $c->emit('terminal_pending',['state'=>$first->state]);$c->pause($c->settings['terminal_confirm_ms']??500);
        $notice=$c->siteNoticeId();$second=$this->inspector->inspect($c);
        $confirmed=$second->state===$first->state&&($second->state!=='account_review'||$notice===$c->siteNoticeId());
        if($confirmed&&$second->state==='account_review')$c->emit('site_auth_error',['message'=>$c->safeSiteMessage()]);
        return $second->report($confirmed);
    }
}
