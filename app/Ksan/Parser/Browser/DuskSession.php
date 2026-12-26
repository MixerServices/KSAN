<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
use App\Ksan\Parser\ParserException;
use App\Ksan\Parser\Contracts\{BrowserSession,ProtectionSignalsSession,ImageChallengeSession,PageResourcesSession,CollectionSession,PreparedChallengeSession,GuardedClickSession};
use Laravel\Dusk\Browser;
use Symfony\Component\Process\Process;
use Facebook\WebDriver\Exception\{InvalidSelectorException,StaleElementReferenceException};
final class DuskSession implements \App\Ksan\Parser\Contracts\PageSignalsSession,\App\Ksan\Parser\Contracts\BrowserHealthSession,\App\Ksan\Parser\Contracts\ImageRequestSession,\App\Ksan\Parser\Contracts\BumerangSignalsSession,BrowserSession,ProtectionSignalsSession,ImageChallengeSession,PageResourcesSession,CollectionSession,PreparedChallengeSession,GuardedClickSession
{
    private bool $closed=false;
    private bool $imagesBlocked=false;
    private bool $torOrigin=false;
    public function __construct(private Browser $browser,private Process $process,private \Closure $restore,private int $commandTimeout,private array $imageSettings=[],private ?\Closure $imageTransfer=null) {}
    private function effectiveCommandTimeout(): int
    {
        return $this->torOrigin
            ? max($this->commandTimeout,min(300,(int)($this->imageSettings['tor_command_timeout']??90)))
            : $this->commandTimeout;
    }
    public function navigate(string $url,int $timeout): array
    {
        if(!\App\Ksan\Urls::http($url))throw new ParserException('INVALID_URL','Разрешены только HTTP/HTTPS-страницы.');
        $host=strtolower((string)(parse_url($url,PHP_URL_HOST)??''));
        $this->torOrigin=str_ends_with($host,'.onion');
        $navigationTimeout=$this->torOrigin
            ? max($timeout,min(1800,(int)($this->imageSettings['tor_navigation_timeout']??300)))
            : $timeout;
        $commandTimeout=$this->effectiveCommandTimeout();
        try {
            $this->browser->driver->getCommandExecutor()->setRequestTimeout(($navigationTimeout+5)*1000);
            $this->browser->driver->manage()->timeouts()->pageLoadTimeout($navigationTimeout);
            try{$this->browser->visit($url);}
            catch(\Throwable $e){
                $failure=BrowserFailure::classify($e,'NAVIGATION_FAILED');
                if($failure->reason!=='NAVIGATION_FAILED'||!BrowserFailure::transient($e))throw $failure;
                // A slow load is not failed authentication. Inspect a committed document first.
                $this->browser->driver->getCommandExecutor()->setRequestTimeout($commandTimeout*1000);
                $probe=$this->readOnly(fn()=>$this->browser->script(BrowserFailure::healthScript())[0]??null);
                BrowserFailure::checkHealth($probe);
                if(!is_array($probe)||!\App\Ksan\Urls::http((string)($probe['url']??'')))throw $failure;
            }
            $this->checkPageHealth();return ['http_status'=>null];
        }catch(ParserException $e){throw $e;}
        catch(\Throwable $e){throw BrowserFailure::classify($e,'NAVIGATION_FAILED');}
        finally{try{$this->browser->driver->getCommandExecutor()->setRequestTimeout($commandTimeout*1000);}catch(\Throwable){}}
    }
    /** Retry only reads. Never replay click/type/POST after a transport failure. */
    private function readOnly(callable $read): mixed
    {
        $readTimeout=$this->torOrigin
            ? max((int)($this->imageSettings['read_retry_timeout']??90),min(300,(int)($this->imageSettings['tor_read_retry_timeout']??180)))
            : max(0,min(300,(int)($this->imageSettings['read_retry_timeout']??90)));
        $deadline=microtime(true)+max(0,min(300,$readTimeout));$attempt=0;
        do{
            if(isset($this->imageSettings['should_stop'])&&($this->imageSettings['should_stop'])())throw new ParserException('CANCELLED','Запуск остановлен оператором.');
            try{return $read();}catch(\Throwable $e){
                $failure=BrowserFailure::classify($e);
                if(!BrowserFailure::transient($e)||$failure->reason!=='BROWSER_COMMAND'||microtime(true)>=$deadline)throw $failure;
                if(++$attempt===1&&isset($this->imageSettings['on_event']))($this->imageSettings['on_event'])('browser_read_wait',['seconds'=>(int)($this->imageSettings['read_retry_timeout']??90)]);
                usleep((int)min(500000,max(1,($deadline-microtime(true))*1000000)));
            }
        }while(true);
    }
    public function currentUrl(): string
    {
        return $this->readOnly(function():string{
            try{$url=$this->browser->driver->getCurrentURL();}
            catch(\Throwable $e){
                $failure=BrowserFailure::classify($e);
                if($failure->reason!=='BROWSER_COMMAND')throw $failure;
                // CDP reads the committed frame even while WebDriver waits for a slow load.
                try{
                    $tree=(new \Facebook\WebDriver\Chrome\ChromeDevToolsDriver($this->browser->driver))->execute('Page.getFrameTree',[]);
                    $frame=$tree['frameTree']['frame']??[];
                    if(!empty($frame['unreachableUrl'])){
                        BrowserFailure::checkHealth($this->browser->script(BrowserFailure::healthScript())[0]??null);
                        throw new ParserException('DOMAIN_UNAVAILABLE','Домен недоступен из браузера.');
                    }
                    $url=$frame['url']??'';if(!\App\Ksan\Urls::http($url))throw $e;
                }catch(ParserException $safe){throw $safe;}catch(\Throwable){throw $e;}
            }
            if(str_starts_with($url,'chrome-error://')){BrowserFailure::checkHealth($this->browser->script(BrowserFailure::healthScript())[0]??null);throw new ParserException('DOMAIN_UNAVAILABLE','Браузер открыл страницу сетевой ошибки.');}
            return $url;
        });
    }
    public function checkPageHealth(): void
    {BrowserFailure::checkHealth($this->readOnly(fn()=>$this->browser->script(BrowserFailure::healthScript())[0]??null));}
    public function present(string $selector): bool
    {
        if($selector==='')return false;
        try {
            foreach ($this->browser->elements($selector) as $element) {
                try { if ($element->isDisplayed()) return true; }
                catch (StaleElementReferenceException) { continue; }
            }
            return false;
        }
        catch(StaleElementReferenceException){return false;}
        catch(InvalidSelectorException){throw new ParserException('SELECTOR_INVALID','Проверьте CSS-селекторы в административной карточке.');}
        catch(\Throwable $e){throw BrowserFailure::classify($e);}
    }
    public function pageSignals(array $selectors,bool $protection,bool $bumerang): array
    {
        $raw=$this->readOnly(fn()=>$this->browser->script(PageProbe::script($selectors,$protection,$bumerang,$this->imageSettings['collection']??[]))[0]??null);
        return PageProbe::validate($raw,$protection,$bumerang);
    }
    public function bumerangSignals(): array
    {
        try {return BumerangProbe::validate($this->readOnly(fn()=>$this->browser->script(BumerangProbe::script($this->imageSettings['collection']??[]))[0]??null));}
        catch(ParserException $e){throw $e;}
        catch(\Throwable){throw new ParserException('PAGE_PROBE_FAILED','Не удалось проверить страницу Bumerang. Профиль сохранён.');}
    }
    public function protectionSignals(): array
    {
        try {
            $result=$this->readOnly(fn()=>$this->browser->script(ProtectionProbe::script()));
            return ProtectionProbe::validate($result[0]??null);
        } catch (ParserException $e) { throw $e; }
        catch (\Throwable) { throw new ParserException('PAGE_PROBE_FAILED','Не удалось прочитать признаки защиты. Реквизиты не вводились; профиль не очищается.'); }
    }
    public function type(string $selector,#[\SensitiveParameter] string $value): void
    {
        try{$this->browser->type($selector,$value);}
        catch(\Throwable){throw new ParserException('AUTH_FIELD','Dusk не смог заполнить поле. Проверьте селекторы формы.');}
    }
    public function click(string $selector): void
    {
        $this->clickGuarded($selector,microtime(true)+($this->imageSettings['click_timeout']??20),static function():void{});
    }
    private function clickMetadata(string $selector): array
    {
        try {
            $encoded=json_encode($selector,JSON_THROW_ON_ERROR);
            $raw=$this->browser->script("const e=document.querySelector($encoded);if(!e)return null;return {tag:(e.tagName||'').toLowerCase(),role:e.getAttribute('role')||'',type:e.getAttribute('type')||'',name:e.getAttribute('name')||''};")[0]??null;
            if(!is_array($raw))return [];
            $safe=[];
            foreach(['tag','role','type','name'] as $key)if(isset($raw[$key])&&is_string($raw[$key]))$safe[$key]=substr(preg_replace('/[^a-zA-Z0-9_.:-]/','',$raw[$key])??'',0,64);
            return $safe;
        }catch(\Throwable){return [];}
    }
    private function emitBrowserEvent(string $name,array $data=[]): void
    {
        $callback=$this->imageSettings['on_event']??null;
        if($callback instanceof \Closure){try{$callback($name,$data);}catch(\Throwable){}}
    }
    public function clickGuarded(string $selector,float $deadline,\Closure $checkpoint): void
    {
        $meta=$this->clickMetadata($selector);
        $this->emitBrowserEvent('browser_click_started',$meta);
        MouseClick::perform($this->browser,$selector,min($deadline,microtime(true)+($this->imageSettings['click_timeout']??20)),$checkpoint);
        $this->emitBrowserEvent('browser_click_completed',$meta);
    }
    public function formTarget(string $passwordSelector,string $submitSelector): ?array
    {
        // Из DOM берём только action/method. HTML, введённые значения и body не извлекаются.
        $p=json_encode($passwordSelector,JSON_THROW_ON_ERROR);$s=json_encode($submitSelector,JSON_THROW_ON_ERROR);
        try {
            $result=$this->browser->script("const p=document.querySelector($p),b=document.querySelector($s);if(!p||!b||!p.form)return null;const f=p.form;if(b.form!==f)return null;return {url:b.hasAttribute('formaction')?b.formAction:f.action,method:b.hasAttribute('formmethod')?b.formMethod:f.method};");
            return is_array($result[0]??null)?$result[0]:null;
        }catch(\Throwable){throw new ParserException('AUTH_FORM','Не удалось проверить форму авторизации.');}
    }
    private function challengeData(string $image,string $input,string $button): array
    {
        try {
            // Токены, значения формы и идентификаторы DOM не определяют идентичность CAPTCHA.
            $js=ChallengeProbe::script($image,$input,$button);
            $raw=$this->browser->script($js)[0]??null;
            if(!is_array($raw)||strtolower((string)($raw['method']??''))!=='post'||!\App\Ksan\Parser\Stages\OriginGuard::same((string)($raw['url']??''),(string)($raw['action']??'')))
                throw new ParserException('CAPTCHA_FORM_INVALID','Нужна загруженная IMG и однозначная POST-форма на текущем origin.');
            $element=$this->browser->element($image);
            if(!$element||!$element->isDisplayed()||!$this->present($input)||!$this->present($button))throw new ParserException('CAPTCHA_IMAGE_UNAVAILABLE','Элементы CAPTCHA не видимы.');
            // Native WebDriver W3C element screenshot; no Dusk::screenshot() and no disk path.
            $bytes=$element->takeElementScreenshot();
            if(!is_string($bytes)||strlen($bytes)>100000)throw new ParserException('CAPTCHA_IMAGE_SIZE','Картинка CAPTCHA превышает лимит 100 000 байт.');
            $pixels=is_string($raw['pixels']??null)&&strlen($raw['pixels'])<=2000000?$raw['pixels']:$bytes;
            // Новая страница обнуляет прежний ответ; правки CSRF/action/name/DOM — нет.
            $stamp=hash('sha256',(string)($raw['document_id']??$raw['url'])."\0".$pixels);
            return [$bytes,$stamp];
        } catch(ParserException $e){throw $e;}
        catch(\Throwable){throw new ParserException('CAPTCHA_CAPTURE_FAILED','Не удалось получить снимок отдельного IMG. Проверьте ChromeDriver и селекторы.');}
    }
    public function captureChallenge(string $image,string $input,string $button): ChallengeImage
    {
        [$bytes,$stamp]=$this->challengeData($image,$input,$button);
        $padding=max(0,min(30,(int)($this->imageSettings['captcha_padding']??5)));
        if($padding>0)$bytes=$this->paddedScreenshot($image,$padding);
        return new ChallengeImage($bytes,$stamp);
    }
    /** Снимаем только прямоугольник CAPTCHA, без кликов и полного снимка страницы. */
    private function paddedScreenshot(string $image,int $padding): string
    {
        try{
            $rect=$this->browser->script(CaptchaClip::script($image,$padding))[0]??null;
            if(!is_array($rect)||!isset($rect['width'],$rect['height'])||$rect['width']>600||$rect['height']>600)throw new \RuntimeException;
            $devtools=new \Facebook\WebDriver\Chrome\ChromeDevToolsDriver($this->browser->driver);
            $shot=$devtools->execute('Page.captureScreenshot',['format'=>'png','clip'=>$rect,'captureBeyondViewport'=>true]);
            $bytes=is_array($shot)&&is_string($shot['data']??null)?base64_decode($shot['data'],true):false;
            if(!is_string($bytes)||strlen($bytes)>100000||!@getimagesizefromstring($bytes))throw new \RuntimeException;
            return $bytes;
        }catch(\Throwable){
            throw new ParserException('CAPTCHA_PADDING_UNAVAILABLE','Не удалось получить снимок области CAPTCHA с полями через Chrome DevTools. Платная задача не создана; скачивание IMG и искусственные поля не используются.');
        }
    }

    public function prepareChallenge(string $image,string $input,string $button,float $deadline,\Closure $checkpoint): void
    {
        $this->waitForChallenge($image,$input,$button,$deadline,$checkpoint);$checkpoint();
        // No preliminary mouse click, including on the answer field. Keep the displayed challenge unchanged.
        $last=null;$since=microtime(true);$stable=max(100,min(5000,(int)($this->imageSettings['captcha_stable_ms']??800)))/1000;
        do{
            $this->waitForChallenge($image,$input,$button,$deadline,$checkpoint);$checkpoint();
            [, $stamp]=$this->challengeData($image,$input,$button);
            if($stamp!==$last){$last=$stamp;$since=microtime(true);}
            if(microtime(true)-$since>=$stable)return;
            if(microtime(true)>=$deadline)throw new ParserException('CAPTCHA_IMAGE_TIMEOUT','Картинка не стабилизировалась перед снимком. Платная задача не создана.');
            usleep(100000);
        }while(true);
    }
    public function assertChallenge(ChallengeImage $capture,string $image,string $input,string $button): void
    {
        [, $stamp]=$this->challengeData($image,$input,$button);
        if(!$capture->matches($stamp))throw new ParserException('CAPTCHA_PAGE_CHANGED','Изменилась картинка CAPTCHA или загружен новый документ. Старый ответ не отправлен; возможна новая попытка в пределах общего лимита.');
    }

    public function challengePresent(string $selector): bool
    {
        if($selector==='')return false;
        $s=json_encode($selector,JSON_THROW_ON_ERROR);
        try {
            return ($this->browser->script('return Array.from(document.querySelectorAll('.$s.')).some(e=>{
                for(let n=e;n;n=n.parentElement){const s=getComputedStyle(n);if(s.display==="none"||s.visibility==="hidden")return false;}
                return !!e.getClientRects().length||(e.tagName==="IMG"&&(!e.complete||!e.naturalWidth));
            });')[0]??false)===true;
        }catch(InvalidSelectorException){throw new ParserException('SELECTOR_INVALID','Проверьте CSS-селектор CAPTCHA.');}
        catch(\Throwable){throw new ParserException('CAPTCHA_PROBE_FAILED','Не удалось обнаружить элементы CAPTCHA.');}
    }
    public function setImageLoading(bool $enabled): bool
    {
        return $this->imagePolicy($enabled,true);
    }
    private function imagePolicy(bool $enabled,bool $reloadImages): bool
    {
        if($enabled&&!$this->imagesBlocked)return true;
        try {
            // Через штатный ChromeDriver, без собственного CDP-сервера и без блокировки JS/CSS.
            $devtools=new \Facebook\WebDriver\Chrome\ChromeDevToolsDriver($this->browser->driver);
            $patterns=[];
            if(!$enabled)foreach(['png','jpg','jpeg','gif','webp','avif','svg','ico'] as $ext){$patterns[]='*.'.$ext;$patterns[]='*.'.$ext.'?*';}
            $devtools->execute('Network.setBlockedURLs',['urls'=>$patterns]);
            $wasBlocked=$this->imagesBlocked;$this->imagesBlocked=!$enabled;
            if($enabled&&$wasBlocked&&$reloadImages){
                // Только незагруженные IMG, без reload страницы и повторной отправки POST.
                $this->browser->script('for(const i of document.images){i.loading="eager";if(!i.complete||!i.naturalWidth){const s=i.currentSrc||i.src;if(s)i.src=s;}}');
            }
            return true;
        } catch(\Throwable) {
            if($enabled&&$this->imagesBlocked)throw new ParserException('IMAGE_POLICY_FAILED','Не удалось вернуть загрузку изображений. CAPTCHA не отправляется.');
            return false; // Расширения без CDP продолжают работать с картинками.
        }
    }
    public function waitForChallenge(string $image,string $input,string $button,float $deadline,\Closure $checkpoint): void
    {
        $this->setImageLoading(true);$state='missing';
        do {
            $checkpoint();
            try {$state=$this->browser->script(ChallengeProbe::readinessScript($image,$input,$button))[0]??'missing';}
            catch(InvalidSelectorException){throw new ParserException('SELECTOR_INVALID','Проверьте селекторы картинки, поля и кнопки CAPTCHA.');}
            catch(\Throwable){throw new ParserException('CAPTCHA_PROBE_FAILED','Не удалось проверить готовность CAPTCHA; платная задача не создана.');}
            if($state==='ready')return;
            if($state==='unsafe'||(microtime(true)>=$deadline&&in_array($state,['ambiguous','invalid'],true)))throw new ParserException('CAPTCHA_FORM_INVALID',match($state){
                'unsafe'=>'CAPTCHA не отправлена: нужна POST-форма на том же сайте.',
                'ambiguous'=>'Селекторы CAPTCHA находят несколько элементов. Уточните форму в настройках площадки.',
                default=>'Картинка, поле ответа и кнопка CAPTCHA должны принадлежать одной проверенной форме.',
            });
            if(microtime(true)>=$deadline)break;
            usleep((int)min(200000,max(1,($deadline-microtime(true))*1000000)));
        } while(true);
        throw new ParserException($state==='missing'?'CAPTCHA_ELEMENTS_TIMEOUT':'CAPTCHA_IMAGE_TIMEOUT',
            $state==='missing'?'Форма CAPTCHA не появилась вовремя. Проверьте селекторы в настройках площадки.':'Изображение CAPTCHA не загрузилось вовремя. Проверьте сеть, прокси и доступность картинки. Платная задача не создана.');
    }
    public function waitForImages(float $deadline,\Closure $checkpoint): void
    {
        $this->setImageLoading(true);
        do {
            $checkpoint();
            try {$ready=$this->browser->script('for(const i of document.images)i.loading="eager";return Array.from(document.images).every(i=>i.complete&&i.naturalWidth>0);')[0]??false;}
            catch(\Throwable){throw new ParserException('IMAGE_PROBE_FAILED','Не удалось проверить загрузку изображений.');}
            if($ready===true)return;
            if(microtime(true)>=$deadline)throw new ParserException('IMAGES_TIMEOUT','Не все изображения загрузились. Визуальная обработка страницы отменена.');
            usleep((int)min(200000,max(1,($deadline-microtime(true))*1000000)));
        } while(true);
    }
    public function extract(string $script): array
    {
        try {
            $data=$this->readOnly(fn()=>$this->browser->script($script)[0]??null);
            if(!is_array($data)||strlen(json_encode($data,JSON_THROW_ON_ERROR))>2097152)throw new ParserException('COLLECTION_SIZE','Слишком много данных на одной странице. Уточните селектор.');
            return $data;
        }catch(ParserException $e){throw $e;}
        catch(\Throwable){throw new ParserException('COLLECTION_DOM','Не удалось прочитать структуру страницы. Проверьте селекторы.');}
    }
    public function imageRequest(string $url): array
    {
        $referer=$this->currentUrl();$url=\App\Ksan\Parser\ImageDownload::url($url,$referer);
        try{
            $cookies=$this->browser->driver->manage()->getCookies();
            $agent=$this->browser->script('return navigator.userAgent;')[0]??'KSAN-Parser';
            if(!is_array($cookies)||!is_string($agent))throw new \RuntimeException;
            $proxy=$this->imageSettings['proxy_object']??\App\Ksan\Parser\Proxy::parse($this->imageSettings['proxy']??null,(bool)($this->imageSettings['allow_direct']??false));
            $cookies=array_values(array_filter($cookies,fn($cookie)=>is_array($cookie)&&\App\Ksan\Parser\ImageDownload::cookieHeader([$cookie],$url)!==''));
            return ['url'=>$url,'referer'=>$referer,'cookies'=>$cookies,'user_agent'=>$agent,'proxy'=>$proxy->server,'allow_direct'=>$proxy->server===null];
        }catch(ParserException $e){throw $e;}catch(\Throwable){throw new ParserException('IMAGE_SESSION','Не удалось получить сессию для отдельной загрузки изображения.');}
    }
    public function imageBytes(string $url,int $maxBytes): string
    {
        $referer=$this->currentUrl();$url=\App\Ksan\Parser\ImageDownload::url($url,$referer);
        try {
            // Читаем только cookies браузерной сессии, не профиль с диска. В журнал они не попадают.
            $cookies=$this->browser->driver->manage()->getCookies();
            $agent=$this->browser->script('return navigator.userAgent;')[0]??'KSAN-Parser';
            if(!is_array($cookies)||!is_string($agent))throw new \RuntimeException;
            $proxy=$this->imageSettings['proxy_object']??\App\Ksan\Parser\Proxy::parse($this->imageSettings['proxy']??null,(bool)($this->imageSettings['allow_direct']??false));
            $transfer=$this->imageTransfer??(new \App\Ksan\Parser\ImageDownload())->fetch(...);
            // Отдельный cURL с тем же SOCKS5h и Referer. Блокировка IMG в Chrome остаётся включённой.
            return $transfer($url,$referer,$cookies,$agent,$proxy,$maxBytes,
                (int)($this->imageSettings['logo_connect_timeout']??10),(int)($this->imageSettings['logo_timeout']??45),$this->imageSettings['should_stop']??null);
        }catch(ParserException $e){throw $e;}
        catch(\Throwable){throw new ParserException('IMAGE_SESSION','Не удалось подготовить загрузку логотипа с cookies и Referer текущей страницы.');}
    }
    public function isAlive(): bool
    {
        if($this->closed||!$this->process->isRunning())return false;
        try{return count($this->browser->driver->getWindowHandles())>0;}catch(\Throwable){return false;}
    }
    public function close(): void
    {
        if($this->closed)return;$this->closed=true;$failed=false;
        try{$this->browser->driver->getCommandExecutor()->setRequestTimeout(5000);$this->browser->quit();}catch(\Throwable $e){$failed=BrowserFailure::classify($e)->reason!=='BROWSER_CRASHED';}
        finally{
            try{$this->process->stop(3);if($this->process->isRunning())$failed=true;}catch(\Throwable){$failed=true;}
            try{($this->restore)();}catch(\Throwable){$failed=true;}
        }
        if($failed)throw new ParserException('BROWSER_CLOSE_FAILED','Завершение браузера не подтверждено; профиль не удаляется.');
    }
    public function __destruct(){try{$this->close();}catch(\Throwable){}}

}
