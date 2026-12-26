<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Parser\Contracts\{BrowserDriver,SessionModule};
use App\Ksan\Parser\Stages\PageState;

/** Один путь исполнения Artisan/jobs: один выбранный аккаунт на весь запуск. */
final class Runner
{
    public function __construct(private Settings $settings,private Registry $registry,private BrowserDriver $driver,private RunStore $store,private mixed $domainTransport=null) {}

    public function run(string $platform,string $account='',string $step='open',int $hold=0,array $overrides=[],
        ?callable $event=null,?callable $control=null,?callable $stop=null,bool $once=false,bool $strictAccount=false,?array $mediaRequest=null,?\Closure $afterAuthenticated=null,?int $syncRun=null): array
    {
        $deploymentLease=\App\Ksan\Setup\OperationLock::acquire(\App\Ksan\Setup\OperationLock::projectPath(),false);
        if ($hold<0 || $hold>86400) throw new ParserException('INVALID_HOLD','Недопустимое время наблюдения.');
        $once=$once || $hold===0; // Нулевой hold = завершить сценарий, а не ждать оператора бесконечно.
        $requested=AccountPool::requested($account);
        $s=$this->settings->platform($platform,$overrides); $platform=(string)$s['platform_id'];
        // Collection entry points join the same SyncStore campaign; no uncoordinated direct loops.
        $root=PrivateFiles::directory($s['root']); $id=bin2hex(random_bytes(16));
        $event??=static function(string $name,array $data): void {};
        $stop??=static fn(): bool=>false;
        $lease=null; $settingsLease=null; $browser=null; $started=false; $error=null; $stage=[];
        $status='failed'; $retired=false; $cancelled=false; $cleanup=null; $cleanupError=null; $selected=null; $protectionStop=false;
        $mask=umask(0077);
        $stopping=static function() use (&$cancelled,$stop): bool { return $cancelled || $stop(); };
        Cleanup::add($id,static function() use (&$browser,&$lease): void { $browser?->close(); $lease?->release(); });
        try {
            $settingsLease=Lease::configuration($root,(int)$platform,2000);
            $s=$this->settings->platform($platform,$overrides);
            $module=$this->registry->get($s['module']);
            if (!in_array($step,$module->capabilities(),true)) throw new ParserException('STEP_NOT_IMPLEMENTED','Этот сценарий модулем не реализован.');
            $selected=(new AccountPool($this->settings->catalog()))->acquire($s,$requested,$strictAccount);
            $lease=$selected['lease']; $accountId=$selected['account_id'];
            $s=$this->settings->resolve($platform,(string)$accountId,$overrides);
            // Только внутренний загрузчик: аккаунт не заменяется, origin закреплён за сохранённой карточкой.
            if($mediaRequest!==null){
                if(!$strictAccount||$requested!==$accountId||$step!=='open'||$afterAuthenticated===null)throw new ParserException('IMAGE_SESSION_CONTEXT','Неверный контекст авторизованной загрузки.');
                $s=MediaSession::settings($this->settings->catalog(),$s,$mediaRequest);
            }elseif($afterAuthenticated!==null)throw new ParserException('IMAGE_SESSION_CONTEXT','Действие требует контекста маркетплейса.');
            $profilePath=(new Profiles($root))->prepare((int)$platform,$accountId,$s['credential_version'],!in_array($step,['page.inspect','page.observe'],true));
            $settingsLease->release(); $settingsLease=null;
            $this->store->start($id,$s,$step); $started=true;
            $event('selected',['platform_id'=>(int)$platform,'account_id'=>$accountId,'selection'=>$selected['selection'],'requested_id'=>$requested,
                'module'=>$s['module'],'credential_version'=>$s['credential_version']]);
            $event('starting',['id'=>$id,'profile_path'=>$profilePath,'headless'=>$s['headless'],'window_size'=>$s['window_size']]);
            if ($stopping()) throw new ParserException('CANCELLED','Запуск остановлен.');
            $domains=new \App\Ksan\MarketplaceDomains($this->settings->catalog(),$s,$this->domainTransport);
            if($mediaRequest===null)$s=\App\Ksan\MarketplaceDomains::apply($s,$domains->select((int)$platform,$event,$stopping));
            // У media-задачи адрес уже проверен по parser_enabled; случайное зеркало здесь запрещено.
            $this->store->target($id,$s['domain_origin']);
            $s['sync_run_id']=$syncRun;
            $s['should_stop']=\Closure::fromCallable($stopping);$s['on_event']=\Closure::fromCallable($event);
            $browser=$this->driver->launch($s,$profilePath,$root.'/runs/'.$id);
            $accounts=$this->settings->accounts(); $lastHeartbeat=0.;
            $heartbeat=function() use ($id,&$lastHeartbeat): void {
                if (microtime(true)>=$lastHeartbeat) { $this->store->update($id,['heartbeat_at'=>time()]); $lastHeartbeat=microtime(true)+5; }
            };
            $restarts=0;
            $restart=function(Context $ctx,string $reason)use(&$browser,&$s,&$restarts,$profilePath,$root,$id,$domains,$platform,$event,$stopping,$mediaRequest):void{
                if($stopping())throw new ParserException('CANCELLED','Запуск остановлен.');
                $limit=max(0,min(10,(int)($s['browser_restarts']??3)));
                if($restarts>=$limit)throw new ParserException('BROWSER_RECOVERY_LIMIT','Исчерпан лимит восстановления браузера. Профиль сохранён; проверьте сеть, домены и Chrome.');
                $restarts++;$event('browser_restarting',['attempt'=>$restarts,'max'=>$limit,'reason'=>$reason]);
                $browser->close();
                $ctx->pause(max(1,min(30000,(int)($s['recovery_delay_ms']??2000))));
                if($reason==='DOMAIN_UNAVAILABLE'&&$mediaRequest===null){
                    $domains->browserUnavailable((int)$s['domain_endpoint_id']);
                    // Switch only between configured, checked origins, after closing the old document.
                    $s=\App\Ksan\MarketplaceDomains::apply($s,$domains->select((int)$platform,$event,$stopping));
                    $this->store->target($id,$s['domain_origin']);
                }
                $browser=$this->driver->launch($s,$profilePath,$root.'/runs/'.$id);
                $ctx->browser=$browser;$ctx->settings=$s;
                $event('browser_restarted',['attempt'=>$restarts,'account_id'=>$s['account_id'],'endpoint_id'=>$s['domain_endpoint_id']??null]);
            };
            $diagnostic=in_array($step,['page.inspect','page.observe'],true);
            $trackAuthentication=!$diagnostic;$lastAuthenticated=false;
            $sessionEvent=function(string $name,array $data)use($event,$accounts,$platform,$accountId,$s,$id,&$lastAuthenticated,&$trackAuthentication):void{
                if($trackAuthentication&&$name==='page'){
                    $confirmed=($data['authentication']??'')==='authenticated';
                    if($confirmed&&!$lastAuthenticated){
                        $safe=self::safeStage($data);
                        $accounts->authentication((int)$platform,$accountId,$s['credential_version'],'authenticated');
                        $this->store->update($id,['status'=>'watching','stage'=>$safe['stage'],'authentication'=>'authenticated','error_code'=>null]);
                    }
                    // Unknown during a loading document does not revoke the last confirmed login.
                    if($confirmed)$lastAuthenticated=true;
                    elseif(in_array($data['state']??'',['guest','prechallenge','challenge','login_challenge','rejected'],true))$lastAuthenticated=false;
                }
                $event($name,$data);
            };
            $context=new Context($browser,$s,fn()=>$accounts->credentials((int)$platform,$accountId,$s['credential_version']),
                \Closure::fromCallable($stopping),$sessionEvent,$control?\Closure::fromCallable($control):null,$heartbeat,$restart);
            $saveStage=function(array $next) use (&$stage,&$error,&$retired,&$protectionStop,$id,$diagnostic,$accounts,$platform,$accountId,$s,$event): void {
                $stage=self::safeStage($next);
                $terminal=in_array($stage['stage'],['account_review','account_blocked','account_deleted'],true) && ($stage['terminal_confirmed']??false);
                $code=$diagnostic ? null : match(true) {
                    $stage['stage']==='antibot_detected'=>'CLOUDFLARE_CHALLENGE',
                    $stage['stage']==='security_warning'=>'PHISHING_WARNING',
                    $terminal=>match($stage['stage']){'account_review'=>'AUTH_REVIEW_REQUIRED','account_blocked'=>'ACCOUNT_BLOCKED',default=>'ACCOUNT_DELETED'},
                    $stage['authentication']==='rejected' && !in_array($stage['stage'],['account_review','account_blocked','account_deleted'],true)=>'AUTH_REJECTED',
                    $stage['stage']==='challenge_required'=>'CHALLENGE_REQUIRED',
                    $stage['authentication']==='authenticated' || $stage['stage']==='opened'=>null,
                    default=>'AUTH_UNCONFIRMED',
                };
                $error=$code ? new ParserException($code,self::message($code)) : null;
                if (!$diagnostic) {
                    $protectionStop=in_array($stage['stage'],['antibot_detected','security_warning'],true);
                    // Проверка Cloudflare сама по себе не причина стирать cookies/профиль.
                    if ($protectionStop) $event('protection_stop',['reason'=>$code,'profile_reset'=>false]);
                    if ($terminal) {
                        // Отключаем ДО закрытия браузера. Никакого переключения на другой аккаунт после отказа сайта.
                        $accounts->retire((int)$platform,$accountId,$s['credential_version'],$code); $retired=true;
                        $event('account_retired',['account_id'=>$accountId,'reason'=>$code]);
                    } else {
                        $auth=in_array($stage['stage'],['account_review','account_blocked','account_deleted'],true)?'unknown':$stage['authentication'];
                        if($stage['stage']!=='opened')$accounts->authentication((int)$platform,$accountId,$s['credential_version'],$auth,$code);
                    }
                }
                $this->store->update($id,['status'=>'watching','stage'=>$stage['stage'],'authentication'=>$stage['authentication'],'error_code'=>$code]);
                $event('stage',$stage+['error_code'=>$code]);
            };
            $recordError=function(\Throwable $e) use (&$error,&$stage,&$cancelled,&$protectionStop,$id,$accounts,$platform,$accountId,$s,$diagnostic,$event,$context): void {
                $safe=ParserException::safe($e); $changed=$error?->reason!==$safe->reason; $error=$safe;
                if ($error->reason==='CANCELLED') $cancelled=true;
                if ($error->reason==='CLOUDFLARE_TIMEOUT') $protectionStop=true;
                $stage=['stage'=>'auth_unconfirmed','authentication'=>'unknown'];
                $last=$context->lastReport();
                if ((str_starts_with($safe->reason,'CHALLENGE_') || str_starts_with($safe->reason,'CAPTCHA_') || $safe->reason==='CLOUDFLARE_TIMEOUT') && in_array($last['state']??'', ['prechallenge','challenge','login_challenge','cloudflare'],true)) $stage=self::safeStage($last);
                $this->store->update($id,['status'=>'watching','stage'=>$stage['stage'],'authentication'=>'unknown','error_code'=>$error->reason]);
                if (!$diagnostic) $accounts->authentication((int)$platform,$accountId,$s['credential_version'],'unknown',$error->reason);
                if ($changed) $event('error',['reason'=>$error->reason,'message'=>$error->getMessage()]);
            };
            try {
                $saveStage($module->run($step,$context));
                if($afterAuthenticated!==null&&$error===null&&($stage['authentication']??'')==='authenticated')
                    $afterAuthenticated($context,function()use($module,$context,$saveStage,&$error,&$stage):bool{
                        $saveStage($module->run('open',$context));
                        return $error===null&&($stage['authentication']??'')==='authenticated';
                    });
            }
            catch (\Throwable $e) { $recordError($e); }
            $trackAuthentication=false; // Passive hold/inspection never updates account authentication.
            $until=microtime(true)+$hold; $poll=0.; $alive=0.; $closed=false;
            $lastObserved=self::fingerprint($stage);
            while (!$once && !$retired && !$protectionStop && !$stopping() && microtime(true)<$until) {
                if (microtime(true)>=$alive) {
                    if (!$browser->isAlive()) { $closed=true; break; }
                    $alive=microtime(true)+2;
                }
                $action=$control?$control():null;
                if ($action==='quit') break;
                $now=microtime(true);
                if ($step!=='page.observe' && $module instanceof SessionModule && ($now>=$poll || $action==='inspect')) {
                    $poll=$now+2;
                    try {
                        // KSAN_LOCAL_DEMO: read only the dedicated local test page.
                        if ($step==='page.inspect' && in_array($s['domain_origin']??'', ['http://127.0.0.1:18172'],true)) {
                            $url=$context->browser->currentUrl();
                            $prefix=$s['domain_origin'].'/challenge?ksan_demo=';
                            if (str_starts_with($url,$prefix)
                                && preg_match('/^[0-6]#(ksan-fixture-(retry|limit|ok)-([0-5]))$/D',substr($url,strlen($prefix)),$fixture)
                                && $url!==($lastDemoUrl??null) && $context->browser->present('#'.$fixture[1])) {
                                $lastDemoUrl=$url;
                                $event('fixture_'.$fixture[2],['attempt'=>(int)$fixture[3],'max'=>5]);
                                if ($fixture[2]==='limit') {
                                    $recordError(new ParserException('FIXTURE_RELOAD_LIMIT','Тестовый стенд: ошибка осталась после пяти перезагрузок.'));
                                    break;
                                }
                            } elseif (!str_starts_with($url,$prefix)) $lastDemoUrl=null;
                        }
                        $observed=self::safeStage($module->inspect($context));
                        $context->report($observed);
                        $changed=self::fingerprint($observed)!==$lastObserved;
                        $lastObserved=self::fingerprint($observed);
                        if ($action==='inspect') $event('diagnostic',$observed);
                        elseif ($diagnostic && $changed) $saveStage($observed);
                        // hold только наблюдает: не вызывает resume/login/очистку повторно.
                    } catch (\Throwable $e) { $recordError($e); }
                }
                $heartbeat(); usleep(100000);
            }
            $status=$stopping()?'cancelled':($error?'failed':($closed?'closed':'succeeded'));
        } catch (\Throwable $e) {
            $error=ParserException::safe($e); $status=$stopping() || $error->reason==='CANCELLED'?'cancelled':'failed';
        } finally {
            $closeFailed=false;
            try { $browser?->close(); }
            catch (\Throwable) { $closeFailed=true; }
            try {
                if (($retired) && $selected!==null) {
                    try {
                        if ($closeFailed) throw new ParserException('BROWSER_CLOSE_FAILED','Браузер не подтвердил завершение.');
                        (new Profiles($root))->clear((int)$platform,$selected['account_id']);
                        $cleanup='cleared'; $event('profile_cleared',['account_id'=>$selected['account_id']]);
                    } catch (\Throwable $e) {
                        $cleanup='deferred'; $cleanupError=ParserException::safe($e)->reason;
                        $event('profile_clear_deferred',['account_id'=>$selected['account_id'],'reason'=>$cleanupError]);
                    }
                } elseif ($closeFailed) {
                    $error=new ParserException('BROWSER_CLOSE_FAILED','Не удалось подтвердить закрытие браузера; профиль не удалялся.'); $status='failed';
                }
            } finally {
                $settingsLease?->release(); $lease?->release(); Cleanup::remove($id); umask($mask);
                if ($started) $this->store->update($id,['status'=>$status,'error_code'=>$cleanup==='deferred'?'PROFILE_CLEAR_DEFERRED':$error?->reason,'finished_at'=>time()]);
            }
        }
        $result=['id'=>$id,'platform_id'=>(int)$platform,'account_id'=>$selected['account_id']??null,
            'status'=>$status,'error_code'=>$error?->reason,'message'=>$error?->getMessage(),'stage'=>$stage,
            'profile_cleanup'=>$cleanup,'cleanup_error_code'=>$cleanupError];
        $event('finished',$result);
        return $result;
    }

    private static function fingerprint(array $stage): string
    { return json_encode([$stage['state']??$stage['stage']??null,$stage['signals']??[],$stage['configured']??[]],JSON_THROW_ON_ERROR); }

    /** Контракт защищает вывод от случайного return ['password'=>...] в добавленном вручную модуле. */
    private static function safeStage(array $next): array
    {
        if (!in_array($next['stage']??'', ['opened','authenticated','auth_unconfirmed','auth_rejected','challenge_required','account_review','account_blocked','account_deleted','antibot_detected','security_warning'],true)
            || !in_array($next['authentication']??'', ['unknown','authenticated','rejected'],true)) throw new ParserException('INVALID_RESULT','Модуль вернул неизвестное состояние.');
        $safe=['stage'=>$next['stage'],'authentication'=>$next['authentication']];
        if (isset($next['state'])) {
            $page=new PageState($next['state'],$next['signals']??[],$next['configured']??[]);
            $safe=$page->report(($next['terminal_confirmed']??false)===true || ($next['protection_confirmed']??false)===true);
        }
        if(isset($next['collection'])&&is_array($next['collection']))foreach(['pages','seen','changed','created','locked','image_errors','images_saved','category_conflicts']as $key){
            $n=$next['collection'][$key]??0;if(!is_int($n)||$n<0)throw new ParserException('INVALID_RESULT','Некорректные итоги сборщика.');$safe['collection'][$key]=$n;
        }
        return $safe;
    }
    private static function message(string $code): string
    {
        return match($code) {
            'CLOUDFLARE_CHALLENGE'=>'Обнаружена проверка Cloudflare. В диагностическом сценарии запуск остановлен; профиль и аккаунт сохранены.',
            'PHISHING_WARNING'=>'Обнаружено предупреждение Suspected Phishing. Запуск остановлен без ввода реквизитов и без Ignore & Proceed; профиль сохранён.',
            'AUTH_REVIEW_REQUIRED'=>'Bumerang сообщил об ошибке входа. Аккаунт отключён до ручной проверки; профиль удаляется после закрытия браузера.',
            'ACCOUNT_BLOCKED'=>'Подтверждён признак блокировки аккаунта. Аккаунт отключён; запуск остановлен.',
            'ACCOUNT_DELETED'=>'Подтверждён признак удалённого аккаунта. Аккаунт отключён; запуск остановлен.',
            'AUTH_REJECTED'=>'Сайт показал ошибку входа. Повторная отправка не выполняется.',
            'CHALLENGE_REQUIRED'=>'На странице обнаружена проверка; авторизация ещё не подтверждена.',
            default=>'Не удалось подтвердить вход. Проверьте страницу и селектор успешной авторизации; аккаунт и профиль сохранены.',
        };
    }
}
