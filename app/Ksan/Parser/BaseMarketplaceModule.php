<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Parser\Contracts\MarketplaceModule;
abstract class BaseMarketplaceModule implements MarketplaceModule
{
    abstract public function name(): string;
    public function capabilities(): array{return ['open'];}
    public function run(string $step,Context $context): array
    {
        $context->checkStop();
        if(!in_array($step,$this->capabilities(),true))throw new ParserException('STEP_NOT_IMPLEMENTED','Этот шаг модулем ещё не реализован.');
        if($step==='open'){
            $context->browser->navigate($context->settings['url'],$context->settings['navigation_timeout']);
            return ['stage'=>'opened','authentication'=>'unknown','http_status'=>null];
        }
        return $this->execute($step,$context);
    }
    protected function execute(string $step,Context $context): array
    {throw new ParserException('STEP_NOT_IMPLEMENTED','Нет реализации шага.');}
}
