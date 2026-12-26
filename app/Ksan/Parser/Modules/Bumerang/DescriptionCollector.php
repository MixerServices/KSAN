<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;
use App\Ksan\Parser\{Context,CollectionConfig,CollectionWriter,ParserException};
use App\Ksan\Parser\Contracts\CollectionSession;
use App\Ksan\Parser\Stages\{PageGate,OriginGuard};
final class DescriptionCollector
{
    public function __construct(private PageGate $pages,private CollectionWriter $writer){}
    public function run(Context $ctx,string $external): array
    {
        if(!$ctx->browser instanceof CollectionSession||!preg_match('/^[0-9]{1,18}$/D',$external))throw new ParserException('DESCRIPTION_ARGUMENT','Нужен числовой ID магазина и Dusk.');
        $c=CollectionConfig::validate('bumerang',$ctx->settings['collection']??[]);
        $url=\App\Ksan\DomainUrls::build($ctx->settings['domain_origin'],str_replace('{id}',$external,$c['seller_detail_path']));
        if(!$url)throw new ParserException('DESCRIPTION_URL','Некорректный путь магазина.');OriginGuard::target($ctx,$url);
        for($attempt=0;$attempt<=($ctx->settings['max_target_returns']??3);$attempt++){
            $origin=\App\Ksan\DomainUrls::origin($url);$report=$this->pages->visit($ctx,$url);
            $url=$this->pages->currentTarget($ctx,$url,$origin);if(($report['authentication']??'')!=='authenticated')return $report;
            try{
            $deadline=microtime(true)+$c['ready_timeout'];$data=[];
            do{$ctx->checkStop();OriginGuard::current($ctx);$data=$ctx->browser->extract(Extractors::descriptions($c));if(($data['ready']??false)===true)break;$ctx->pause(200);}while(microtime(true)<$deadline);
            $report=$this->pages->inspect($ctx);
            if(($report['authentication']??'')!=='authenticated'||parse_url($ctx->browser->currentUrl(),PHP_URL_PATH)!==parse_url($url,PHP_URL_PATH))continue;
            OriginGuard::current($ctx);$ctx->checkStop();
            }catch(ParserException $e){
                if(!\App\Ksan\Parser\Browser\BrowserFailure::recoverable($e->reason))throw $e;
                $report=$this->pages->afterReadFailure($ctx,$url,$e);if(($report['authentication']??'')!=='authenticated')return $report;
                continue;
            }
            if(($data['ready']??false)!==true)throw new ParserException('DESCRIPTION_SELECTOR','Блок описания не найден. Прежние данные сохранены; проверьте CSS.');
            $result=$this->writer->description((int)$ctx->settings['platform_id'],$external,$data);
            $ctx->emit('description_saved',['external_id'=>$external]+$result);
            return ['stage'=>'authenticated','authentication'=>'authenticated','collection'=>$result];
        }
        throw new ParserException('DESCRIPTION_PAGE_CHANGED','Не удалось вернуть авторизованную страницу магазина.');
    }
}
