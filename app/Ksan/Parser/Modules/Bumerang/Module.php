<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;
use App\Ksan\Parser\{BaseMarketplaceModule,Context,ParserException};
use App\Ksan\Parser\Contracts\{SessionModule,SelectorDefaults};
use App\Ksan\Parser\Stages\{PageGate,PageInspector,OriginGuard};

/** Адаптер Bumerang. Селекторы и разбор DOM специфичны площадке; запись каталога унифицирована. */
final class Module extends BaseMarketplaceModule implements SessionModule,SelectorDefaults
{
    private PageGate $pages;
    public function __construct() { $inspector=new PageInspector(Selectors::defaults(),true,true);$this->pages=new PageGate($inspector,new Challenge($inspector)); }
    public function selectorDefaults(): array { return Selectors::defaults(); }
    public function name(): string { return 'Bumerang · Laravel Dusk'; }
    public function capabilities(): array { return ['open','login','auth.check','auth.verify','page.inspect','page.observe','cities.sync','districts.sync','categories.sync','delivery.sync','sellers.sync','descriptions.sync','products.sync','sync.work']; }
    public function run(string $step,Context $context): array
    {
        $context->checkStop();
        if(in_array($step,['sync.work','cities.sync','districts.sync','categories.sync','delivery.sync','sellers.sync','descriptions.sync','products.sync'],true)){
            $tasks=app(\App\Ksan\Parser\SyncStore::class);
            $run=$step==='sync.work'?($context->settings['sync_run_id']??null):$tasks->start((int)$context->settings['platform_id'],explode('.',$step)[0],1)['id'];
            if(!$run)throw new ParserException('SYNC_CONTEXT','Запускайте sync.work через ksan:parser:sync или ksan:parser:work.');
            return (new SyncWorker($this->pages,$tasks,app(\App\Ksan\Parser\CollectionWriter::class),app(\App\Ksan\MediaJobs::class)))->run($context,(int)$run);
        }
        return match ($step) {
            'open'=>$this->pages->visit($context,$context->settings['url']),
            'login'=>$this->pages->visit($context,$context->settings['login_url']??throw new ParserException('LOGIN_URL_REQUIRED','Заполните «Базовая страница авторизации» в настройках сканера маркетплейса.')),
            'auth.check'=>$this->pages->visit($context,$context->settings['url'],false),
            'auth.verify'=>$this->pages->visit($context,$context->settings['url'],true),
            'page.inspect'=>$this->inspectPage($context),
            'page.observe'=>$this->observePage($context),
            default=>throw new ParserException('STEP_NOT_IMPLEMENTED','Подмодуль пока не реализован.'),
        };
    }
    public function inspect(Context $context): array
    {
        $report=$this->pages->inspect($context);
        $binding=\App\Ksan\Parser\CaptchaBindings::resolve($context->settings['captcha']??[],$context->browser->currentUrl(),$report['state'],$context->settings['captcha_endpoints']??[]);
        $context->emit('captcha_binding',$binding+['phase'=>$report['state']]);
        return $report;
    }
    public function check(Context $context): array { return $this->pages->check($context); }
    public function resume(Context $context): array { return $this->pages->ensure($context); }
    private function observePage(Context $context): array
    {
        OriginGuard::target($context,$context->settings['url']);
        $context->emit('navigation_started');
        $context->browser->navigate($context->settings['url'],$context->settings['navigation_timeout']);
        // Не читаем DOM и не делаем выводов о CAPTCHA/login/block. Только отображаем страницу.
        $context->emit('page_opened',['authentication'=>'unknown']);
        return ['stage'=>'opened','authentication'=>'unknown'];
    }
    private function inspectPage(Context $context): array
    {
        OriginGuard::target($context,$context->settings['url']);
        $context->browser->navigate($context->settings['url'],$context->settings['navigation_timeout']);
        // Никакого login, подтверждения блокировки, отключения аккаунта или удаления профиля.
        return $this->inspect($context);
    }
}
