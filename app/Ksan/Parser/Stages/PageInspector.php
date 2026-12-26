<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Stages;
use App\Ksan\Parser\{Context,LoginConfig,ParserException};
use App\Ksan\Parser\Contracts\ProtectionSignalsSession;
use App\Ksan\Parser\Browser\ProtectionProbe;

final class PageInspector
{
    public function __construct(private array $defaults=[],private bool $protection=false,private bool $bumerang=false) {}
    public function selectors(Context $c): array { return LoginConfig::effective($this->defaults,$c->settings['login']??[]); }
    public function inspect(Context $c): PageState
    {
        $c->checkStop();$s=$this->selectors($c);$snapshot=null;
        if($c->browser instanceof \App\Ksan\Parser\Contracts\PageSignalsSession){
            $snapshot=\App\Ksan\Parser\Browser\PageProbe::validate($c->browser->pageSignals($s,$this->protection,$this->bumerang),$this->protection,$this->bumerang);
            OriginGuard::target($c,$snapshot['url']);
            // Display a fixed notice once per occurrence. Do not retain any page text.
            static $shown = null;
            $shown ??= new \WeakMap();
            if (($snapshot['verificationNotice'] ?? false) === true) {
                if (!isset($shown[$c])) {
                    $shown[$c] = true;
                    $c->emit('verification_failed',['reason'=>'Verification failed. Please reload the page and try again.']);
                }
            } else {
                unset($shown[$c]);
            }
        }else{
            if($c->browser instanceof \App\Ksan\Parser\Contracts\BrowserHealthSession)$c->browser->checkPageHealth();
            OriginGuard::current($c);
        }
        $fields=\App\Ksan\Parser\Browser\PageProbe::FIELDS;
        $signals=[]; $configured=[];
        foreach ($fields as $name=>$field) {
            $configured[$name]=$s[$field]!=='';
            $structural=in_array($name,['prechallenge','challenge'],true)&&$c->browser instanceof \App\Ksan\Parser\Contracts\PageResourcesSession;
            $signals[$name]=$snapshot!==null?$snapshot['signals'][$name]:$configured[$name] && ($structural?$c->browser->challengePresent($s[$field]):$c->browser->present($s[$field]));
        }
        $signals['cloudflare']=$signals['phishing']=false;
        $configured['cloudflare']=$configured['phishing']=$this->protection;
        if ($this->protection) {
            if ($snapshot===null&&!$c->browser instanceof ProtectionSignalsSession)
                throw new ParserException('PROTECTION_PROBE_UNAVAILABLE','Для этого модуля нужен драйвер с read-only проверкой защиты. Обновите драйвер Dusk.');
            $e=$snapshot['protection']??ProtectionProbe::validate($c->browser->protectionSignals());
            foreach ($e as $key=>$value) { $signals[$key]=$value; $configured[$key]=true; }
            // Просто /cdn-cgi/, cf-ray, Turnstile или title недостаточно для удаления профиля.
            $signals['cloudflare']=($e['cf_options'] && ($e['cf_orchestrate'] || ($e['cf_interstitial_title'] && $e['cf_wrapper'])))
                || ($e['cf_orchestrate'] && $e['cf_interstitial_title'] && $e['cf_wrapper'])
                || ($e['cf_analysis_page'] ?? false);
            $signals['phishing']=$e['cf_phishing_form'] && ($e['cf_phishing_title'] || $e['cf_phishing_heading']);
        }
        if($this->bumerang){
            if($snapshot===null&&!$c->browser instanceof \App\Ksan\Parser\Contracts\BumerangSignalsSession)
                throw new ParserException('BUMERANG_PROBE_REQUIRED','Для Bumerang нужен обновлённый драйвер с проверкой текста страницы.');
            $b=$snapshot['bumerang']??\App\Ksan\Parser\Browser\BumerangProbe::validate($c->browser->bumerangSignals());
            $c->siteNotice($b['message'],$b['notice_id']);
            foreach(['bumerang_ready'=>'ready','bumerang_currency'=>'currency','bumerang_logout'=>'logout','captcha_rejected'=>'captcha_error','site_notice'=>'notice'] as $k=>$v){$signals[$k]=$b[$v];$configured[$k]=true;}
            // The default empty currency container is not proof. An explicit admin override is.
            $custom=trim((string)($c->settings['login']['success_selector']??''));
            $explicit=$custom!==''&&$custom!==($this->defaults['success_selector']??'');
            $formVisible=$signals['login']&&$signals['password']&&$signals['submit'];
            $signals['authenticated']=$b['currency']||$b['logout']||($explicit&&$signals['authenticated']&&!$formVisible&&!$signals['guest']);$configured['authenticated']=true;
        }
        if($snapshot===null)OriginGuard::current($c);
        $currentUrl=$snapshot['url']??null;
        $form=$signals['login'] && $signals['password'] && $signals['submit'];
        $state=match(true) {
            $signals['phishing']=>'phishing',
            // Не уничтожаем профиль при противоречивом DOM/остатках CF-скрипта в SPA.
            !$this->bumerang && $signals['cloudflare'] && ($form || $signals['authenticated'])=>'unknown',
            $signals['cloudflare']=>'cloudflare',
            $this->bumerang && !$signals['bumerang_ready']=>'unknown',
            $signals['deleted']=>'deleted', $signals['blocked']=>'blocked',
            $signals['prechallenge']=>'prechallenge',
            $this->bumerang && $signals['site_notice'] && !$signals['captcha_rejected'] && ($form||$c->loginAttempted||parse_url($currentUrl??$c->browser->currentUrl(),PHP_URL_PATH)===parse_url($c->settings['login_url']??'',PHP_URL_PATH))=>'account_review',
            $this->bumerang && $signals['captcha_rejected'] && $form=>'login_challenge',
            $signals['challenge'] && $form=>'login_challenge', $signals['challenge']=>'challenge',
            $signals['error']=>'rejected',
            !$this->bumerang && $signals['authenticated'] && ($signals['guest'] || $form)=>'unknown',
            $signals['authenticated']=>'authenticated', $signals['guest'] || $form=>'guest', default=>'unknown',
        };
        return new PageState($state,$signals,$configured);
    }
}
