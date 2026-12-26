<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\{Db,DomainUrls,MarketplaceDomains};
use App\Ksan\Parser\Contracts\{CollectionSession,ImageRequestSession};
use App\Ksan\Parser\Stages\OriginGuard;

/** Авторизованный контекст фонового файла. Пароль, cookies и профиль чужого аккаунта не подставляются. */
final class MediaSession
{
    public function __construct(private Runner $runner,private Settings $settings,private ?\Closure $events=null,private bool $headless=true){}

    /** Повторная проверка выполняется под блокировкой профиля, до открытия Chrome. */
    public static function settings(Db $db,array $settings,array $request): array
    {
        $platform=(int)$settings['platform_id'];$account=(int)$settings['account_id'];
        $identity=$request['identity']??[];
        if((int)($identity['platform_id']??$platform)!==$platform||(int)($identity['account_id']??$account)!==$account)
            throw new ParserException('IMAGE_ACCOUNT_CHANGED','Изображение относится к другому аккаунту или площадке. Повторите сбор.');
        if(isset($identity['credential_version'])&&(int)$identity['credential_version']!==(int)$settings['credential_version'])
            throw new ParserException('IMAGE_ACCOUNT_CHANGED','Реквизиты аккаунта изменились после постановки изображения. Повторите сбор.');
        if(isset($identity['module'])&&$identity['module']!==$settings['module'])
            throw new ParserException('IMAGE_MODULE_CHANGED','Модуль площадки изменился. Повторите сбор изображения.');
        $referer=(string)($request['referer']??'');$origin=DomainUrls::origin($referer);$selected=null;
        foreach(MarketplaceDomains::candidates($db,$platform)as $candidate)
            if($origin!==null&&DomainUrls::domain($candidate['url'])===$origin){$selected=$candidate;break;}
        if(!$selected)throw new ParserException('IMAGE_ORIGIN_DISABLED','Исходный домен изображения больше не разрешён для парсера этой площадки.');
        ImageDownload::url((string)($request['url']??''),$referer);
        $settings=MarketplaceDomains::apply($settings,$selected);$settings['url']=$referer;
        return $settings;
    }

    public function __invoke(array $job,array $payload,?\Closure $stop=null): string
    {
        $platform=(int)$job['platform_id'];$account=(int)($job['account_id']??0);
        if($platform<1||$account<1)throw new ParserException('IMAGE_ACCOUNT_REQUIRED','Фоновое изображение требует аккаунт своей площадки. Повторите сбор.');
        $request=$payload['request']??[];$request['identity']=$payload['identity']??[];
        $bytes=null;
        // Старые снимки cookies/proxy намеренно не используются: настройки и cookies берутся заново.
        $result=$this->runner->run((string)$platform,(string)$account,'open',0,['headless'=>$this->headless],
            $this->events,null,$stop,true,true,$request,
            function(Context $ctx,\Closure $refresh)use($request,&$bytes,$platform,$account):void{
                $ctx->checkStop();$ctx->credentials(); // Проверить enabled и credential_version прямо перед скачиванием.
                if(!$ctx->browser instanceof CollectionSession||!$ctx->browser instanceof ImageRequestSession)
                    throw new ParserException('IMAGE_AUTH_BROWSER','Браузер не поддерживает авторизованные изображения.');
                OriginGuard::current($ctx);
                // Внешнее зеркало той же площадки приводим к origin подтверждённого входа.
                $url=(string)$request['url'];$current=$ctx->browser->currentUrl();
                if(!OriginGuard::same($url,$current)){
                    foreach(MarketplaceDomains::candidates($this->settings->catalog(),$platform)as $candidate){
                        if(OriginGuard::same($candidate['url'],$url)){
                            $u=parse_url($url);$url=DomainUrls::build((string)DomainUrls::origin($current),($u['path']??'/').(isset($u['query'])?'?'.$u['query']:''))??'';break;
                        }
                    }
                }
                for($attempt=0;$attempt<2;$attempt++){
                $live=$ctx->browser->imageRequest($url);
                if(!OriginGuard::same((string)($live['referer']??''),$current))throw new ParserException('IMAGE_SESSION_CONTEXT','Сессия изображения изменилась.');
                // Нельзя тихо перейти к анонимному GET, в том числе на стороннем CDN.
                if(ImageDownload::cookieHeader($live['cookies']??[],$url)==='')
                    throw new ParserException('IMAGE_AUTH_COOKIES_REQUIRED','Для адреса изображения нет действующих cookies авторизованного профиля. Анонимная загрузка запрещена.');
                $ctx->emit('image_authenticated',['platform_id'=>$platform,'account_id'=>$account]);
                try{$bytes=$ctx->browser->imageBytes($url,5242880);break;}
                catch(ParserException $e){
                    if($attempt!==0||!in_array($e->reason,['IMAGE_HTTP_401','IMAGE_HTTP_403','IMAGE_CONTENT'],true))throw $e;
                    $ctx->emit('image_session_refresh',['platform_id'=>$platform,'account_id'=>$account]);
                    if(!$refresh())return;
                    $ctx->credentials();$current=$ctx->browser->currentUrl();OriginGuard::current($ctx);
                }
                }
                $ctx->checkStop();$ctx->credentials();
                // Повторно проверить разрешение домена/модуля перед привязкой полученных байтов.
                self::settings($this->settings->catalog(),$this->settings->resolve((string)$platform,(string)$account),$request);
            });
        if($result['status']!=='succeeded'||!is_string($bytes))
            throw new ParserException($result['error_code']??'IMAGE_AUTH_REQUIRED',$result['message']??'Вход на площадку не подтверждён; изображение не скачано.');
        return $bytes;
    }
}
