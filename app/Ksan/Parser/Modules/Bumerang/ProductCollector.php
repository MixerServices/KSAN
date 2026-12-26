<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;
use App\Ksan\{DomainUrls,Text};
use App\Ksan\Parser\{Context,CollectionConfig,CollectionWriter,InventoryStore,InventoryValues,ParserException};
use App\Ksan\Parser\Contracts\CollectionSession;
use App\Ksan\Parser\Stages\{PageGate,OriginGuard};
use App\Ksan\Parser\Browser\BrowserFailure;

final class ProductCollector
{
    public function __construct(private PageGate $pages,private CollectionWriter $writer,private InventoryStore $inventory){}
    public function run(Context $ctx,array $task): array
    {
        if($task['kind']==='product_commit')return ['stage'=>'opened','authentication'=>'unknown','product_data'=>[]];
        if(!$ctx->browser instanceof CollectionSession)throw new ParserException('PRODUCT_BROWSER','Браузер не поддерживает чтение каталога.');
        $c=CollectionConfig::validate('bumerang',$ctx->settings['collection']??[]);$target=$this->inventory->target($task);
        $path=in_array($task['kind'],['product_store','product_page'],true)?str_replace('{id}',$target['store'],$c['seller_detail_path']):str_replace('{id}',$target['product'],$c['product_detail_path']);
        if($target['query'])$path.='?'.http_build_query($target['query'],'','&',PHP_QUERY_RFC3986);
        $url=DomainUrls::build($ctx->settings['domain_origin'],$path);if(!$url)throw new ParserException('PRODUCT_URL','Некорректный путь страницы товара.');
        OriginGuard::target($ctx,$url);
        $recovered=null;
        for($attempt=0;$attempt<=($ctx->settings['max_target_returns']??3);$attempt++){
            $origin=DomainUrls::origin($url);$report=$recovered??$this->pages->visit($ctx,$url);$recovered=null;$url=$this->pages->currentTarget($ctx,$url,$origin);
            if(($report['authentication']??'')!=='authenticated')return $report;
            try{
                $end=microtime(true)+$c['ready_timeout'];$stable=null;$stableAt=0.0;$data=[];$ready=false;
                do{
                    $ctx->checkStop();OriginGuard::current($ctx);
                    $data=$ctx->browser->extract(ProductExtractors::script($task['kind'],$c,$target));
                    if(($data['ready']??false)===true){
                        $signature=Text::hash($data);if($signature!==$stable){$stable=$signature;$stableAt=microtime(true);}
                        $empty=!empty($data['empty'])||($task['kind']==='product_detail'&&empty($data['cities'])&&empty($data['missing']));
                        if(microtime(true)-$stableAt>=0.35&&(!$empty||microtime(true)>=$end)){$ready=true;break;}
                    }else $stable=null;
                    $ctx->pause(200);
                }while(microtime(true)<$end);
                if(!$ready&&($data['ready']??false)===true&&$stable!==null&&microtime(true)-$stableAt>=0.35)$ready=true;
                if(!$ready){
                    $reason=(string)($data['error']??'PRODUCT_SELECTOR');if(!preg_match('/^PRODUCT_[A-Z_]{1,50}$/D',$reason))$reason='PRODUCT_SELECTOR';
                    throw new ParserException($reason,'Ожидаемая структура товарной страницы не подтверждена. Снимок магазина не применяется.');
                }
                $report=$this->pages->inspect($ctx);
                if(($report['authentication']??'')!=='authenticated'||!self::samePage($url,$ctx->browser->currentUrl()))continue;
                if($task['kind']==='product_detail'&&empty($data['missing'])){
                    $images=[];$paths=$data['images']??[];if(($target['thumbnail']??'')!=='')array_unshift($paths,$target['thumbnail']);
                    foreach($paths as $path){$i=InventoryValues::image($path,$target['product']);$images[$i['key']]=$path;}
                    if(count($images)>$c['product_max_images'])throw new ParserException('PRODUCT_IMAGE_LIMIT','Превышен настроенный предел фотографий. Галерея не обрезается автоматически.');
                    $local=[];
                    foreach($images as $path){
                        $ctx->checkStop();OriginGuard::current($ctx);
                        $image=$this->inventory->cachedImage($target['source_id'],$path,$target['product']);
                        if($image&&(!empty($image['skip'])||$this->writer->imageExists((string)($image['uid']??'')))){$local[]=$image;continue;}
                        try{$bytes=$ctx->browser->imageBytes(DomainUrls::build(DomainUrls::origin($url),$path),5242880);$uid=$this->writer->storeImage($bytes,$data['name'],'products');}
                        catch(ParserException $e){if(BrowserFailure::recoverable($e->reason)||$e->reason==='CANCELLED')throw $e;throw new ParserException('PRODUCT_IMAGE_FETCH','Не удалось сохранить фотографию товара. Старый снимок магазина сохранён.');}
                        catch(\Throwable){throw new ParserException('PRODUCT_IMAGE_WRITE','Не удалось записать локальную фотографию товара.');}
                        $local[]=InventoryValues::image($path,$target['product'])+['uid'=>$uid];
                        $ctx->emit('product_image_saved',['external_id'=>$target['product'],'count'=>count($local)]);
                    }
                    $data['local_images']=$local;
                    // Login recovery or origin replacement invalidates the pre-download DOM snapshot.
                    $report=$this->pages->inspect($ctx);if(($report['authentication']??'')!=='authenticated'||!self::samePage($url,$ctx->browser->currentUrl()))continue;
                }
                OriginGuard::current($ctx);$ctx->checkStop();
                $ctx->emit('product_page_read',['store_id'=>$target['store'],'product_id'=>$target['product']??null,'city_id'=>$target['city']??null,'kind'=>$task['kind']]);
                return ['stage'=>'authenticated','authentication'=>'authenticated','product_data'=>$data];
            }catch(ParserException $e){
                if(!BrowserFailure::recoverable($e->reason))throw $e;
                $report=$this->pages->afterReadFailure($ctx,$url,$e);if(($report['authentication']??'')!=='authenticated')return $report;
                $recovered=$report; // PageGate already revisited the target; re-read DOM, do not navigate twice.
            }
        }
        throw new ParserException('PRODUCT_PAGE_CHANGED','Страница менялась во время чтения. Старый снимок магазина сохранён.');
    }
    private static function samePage(string $a,string $b): bool
    {
        if(!OriginGuard::same($a,$b)||rtrim((string)parse_url($a,PHP_URL_PATH),'/')!==rtrim((string)parse_url($b,PHP_URL_PATH),'/'))return false;
        parse_str((string)parse_url($a,PHP_URL_QUERY),$x);parse_str((string)parse_url($b,PHP_URL_QUERY),$y);
        unset($x['page'],$y['page']); // Checked explicitly by the extractor; retained below through exact URL values.
        foreach(['category','subcategory','city','region']as $key)if(($x[$key]??null)!==($y[$key]??null))return false;
        parse_str((string)parse_url($a,PHP_URL_QUERY),$x);parse_str((string)parse_url($b,PHP_URL_QUERY),$y);
        return ($x['page']??'1')===($y['page']??'1');
    }
}
