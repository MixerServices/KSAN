<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;
use App\Ksan\Parser\{Context,ParserException,CollectionConfig,CollectionWriter};
use App\Ksan\Parser\Contracts\CollectionSession;
use App\Ksan\Parser\Stages\{PageGate,OriginGuard};

final class Collector
{
    public function __construct(private PageGate $pages,private CollectionWriter $writer,private ?\App\Ksan\MediaJobs $imageJobs=null){}
    public function run(string $step,Context $ctx,?array $task=null,?\App\Ksan\Parser\SyncStore $tasks=null): array
    {
        if(!$ctx->browser instanceof CollectionSession)throw new ParserException('COLLECTION_BROWSER','Нужен браузер с поддержкой извлечения каталога.');
        $config=CollectionConfig::validate('bumerang',$ctx->settings['collection']??[]);
        $kind=explode('.',$step)[0];$path=$config[$kind.'_url']??'';
        $origin=$ctx->settings['domain_origin']??\App\Ksan\DomainUrls::origin($ctx->settings['login_url']??$ctx->settings['url']);
        $url=$path!==''&&$origin!==null?(\App\Ksan\DomainUrls::build($origin,$path)??''):'';
        if($url==='')throw new ParserException('COLLECTION_URL_REQUIRED','Заполните исходную страницу сборщика в настройках маркетплейса.');
        $city=null;
        if($kind==='districts'){
            $city=$task['target']??null;
            if(!is_string($city)||!preg_match('/^[0-9]{1,18}$/D',$city))throw new ParserException('SYNC_TARGET','Районы собираются отдельным заданием для каждого города.');
            $url=self::cityUrl($url,$city);
        }
        OriginGuard::target($ctx,$url);
        $total=['pages'=>0,'seen'=>0,'changed'=>0,'created'=>0,'locked'=>0,'image_errors'=>0,'images_saved'=>0,'images_queued'=>0,'category_conflicts'=>0];$fingerprints=[];
        $first=$task&&$kind==='sellers'?(int)$task['target']:1;$last=$first;$discovered=[];$lastFound=$first;$base=$url;$end=microtime(true)+$config['run_timeout'];
        $budget=static function()use($ctx,&$end):void{$ctx->checkStop();if(microtime(true)>$end)throw new ParserException('COLLECTION_TIMEOUT','Достигнут предел времени сбора. Уже собранные записи сохранены; повторите запуск.');};
        for($page=$first;$page<=$last;$page++){
            $budget();
            if($page>$config['max_pages'])throw new ParserException('COLLECTION_PAGE_LIMIT','Достигнут защитный предел страниц. Уже собранные записи сохранены; увеличьте предел и повторите запуск.');
            $base=$this->pages->currentTarget($ctx,$base,$origin);$origin=\App\Ksan\DomainUrls::origin($base);
            $url=$kind==='sellers'?self::pageUrl($base,$page):$base;
            $before=microtime(true);$stage=$this->pages->visit($ctx,$url);$end+=microtime(true)-$before;
            $url=$this->pages->currentTarget($ctx,$url,$origin);
            if(($stage['authentication']??'')!=='authenticated')return $stage;
            $script=$kind==='districts'?Extractors::districts($config,$city):Extractors::$kind($config);$recoveries=0;$completed=[];$signature=null;
            do {
                $refresh=false;$deadline=microtime(true)+$config['ready_timeout'];$data=[];$stable=null;$stableAt=0.;
                do {
                    $budget();
                    $check=$this->checkpoint($ctx,$url,$recoveries,$end);
                    if($check['report']['authentication']!=='authenticated')return $check['report'];
                    if($check['changed']){$deadline=microtime(true)+$config['ready_timeout'];$stable=null;}
                    try{$data=$ctx->browser->extract($script);}
                    catch(ParserException $e){
                        if(!\App\Ksan\Parser\Browser\BrowserFailure::recoverable($e->reason))throw $e;
                        $before=microtime(true);$report=$this->pages->afterReadFailure($ctx,$url,$e);$end+=microtime(true)-$before;
                        if(($report['authentication']??'')!=='authenticated')return $report;
                        $data=[];$stable=null;$deadline=microtime(true)+$config['ready_timeout'];continue;
                    }
                    $check=$this->checkpoint($ctx,$url,$recoveries,$end);
                    if($check['report']['authentication']!=='authenticated')return $check['report'];
                    if($check['changed']){$data=[];$stable=null;$deadline=microtime(true)+$config['ready_timeout'];continue;}
                    if(($data['ready']??false)===true){
                        if($kind!=='districts')break;
                        $hash=hash('sha256',json_encode($data['rows']??[],JSON_THROW_ON_ERROR));
                        if($stable!==$hash){$stable=$hash;$stableAt=microtime(true);}
                        // Let asynchronous replacement settle; an empty select waits the whole readiness budget.
                        if(($data['rows']??[])!==[]&&microtime(true)-$stableAt>=0.35)break;
                    }else $stable=null;
                    $ctx->pause(200);
                }while(microtime(true)<$deadline);
                if($kind==='districts'&&($data['ready']??false)===true&&($stable===null||microtime(true)-$stableAt<0.35))
                    throw new ParserException('DISTRICT_SELECTOR','Список районов ещё меняется. Данные не записаны; проверьте время ожидания структуры страницы.');
                if($kind==='districts'&&($data['ready']??false)!==true)throw new ParserException(
                    ($data['context_ok']??true)?'DISTRICT_SELECTOR':'DISTRICT_CITY_MISMATCH',
                    'Не подтверждён список районов нужного города. Прежние районы сохранены; проверьте страницу и CSS-селектор.');
                if(($data['ready']??false)!==true)throw new ParserException('COLLECTION_EMPTY','Не найдена ожидаемая структура каталога. Данные не удалены. Проверьте адрес страницы.');
                $rows=$data['rows']??[];
                if(!is_array($rows)||count($rows)>20000)throw new ParserException('COLLECTION_SIZE','Превышен предел записей одной страницы.');
                $platform=(int)$ctx->settings['platform_id'];
                if($kind==='sellers'){
                    $lastFound=max($lastFound,(int)($data['last_page']??1));
                    if($task&&$lastFound>$config['max_pages'])throw new ParserException('COLLECTION_PAGE_LIMIT','Пагинация превышает заданный предел страниц.');
                    if(!$task)$last=max($last,$lastFound);
                    if($last>$config['max_pages'])$ctx->emit('collection_limit',['pages_found'=>$last,'max_pages'=>$config['max_pages']]);
                    $ids=array_column($rows,'external_id');sort($ids,SORT_STRING);$signature=hash('sha256',json_encode($ids,JSON_THROW_ON_ERROR));
                    if($task&&$tasks)$tasks->fingerprint($task,$signature);
                    if(isset($fingerprints[$signature]))throw new ParserException('COLLECTION_PAGE_REPEAT','Сайт вернул тот же набор магазинов для другой страницы. Импорт остановлен, чтобы не зациклиться.');
                    foreach($rows as $row){
                        $budget();$key=(string)($row['external_id']??'');
                        if(isset($completed[$key]))continue;
                        $check=$this->checkpoint($ctx,$url,$recoveries,$end);
                        if($check['report']['authentication']!=='authenticated')return $check['report'];
                        if($check['changed']){$refresh=true;break;}
                        $bytes=null;$imageError=null;$imageRequest=null;
                        $async=(bool)($ctx->settings['media_async']??false);
                        if(!empty($row['logo_url']))try{
                            if($async){
                                if(!$this->imageJobs||!$ctx->browser instanceof \App\Ksan\Parser\Contracts\ImageRequestSession)throw new ParserException('IMAGE_QUEUE_UNAVAILABLE','Браузер или очередь не поддерживает отдельную загрузку.');
                                $imageRequest=$ctx->browser->imageRequest($row['logo_url']);
                            }else $bytes=$ctx->browser->imageBytes($row['logo_url'],5242880);
                        }catch(ParserException $e){if($e->reason==='CANCELLED')throw $e;$imageError=$e;}
                        else $imageError=new ParserException('IMAGE_SOURCE_MISSING','В карточке не найден адрес логотипа.');
                        // Проверка также после загрузки картинки и непосредственно перед записью.
                        $check=$this->checkpoint($ctx,$url,$recoveries,$end);
                        if($check['report']['authentication']!=='authenticated')return $check['report'];
                        if($check['changed']){$refresh=true;break;}
                        if($imageError){$total['image_errors']++;$ctx->emit('collection_image_error',['external_id'=>$key,'reason'=>$imageError->reason,'message'=>$imageError->getMessage()]);}
                        try{$result=$this->writer->seller($platform,$row,$bytes);}
                        catch(\RuntimeException $e){
                            if(!str_starts_with($e->getMessage(),'MEDIA_'))throw $e;
                            $total['image_errors']++;$ctx->emit('collection_image_error',['external_id'=>$key,'reason'=>$e->getMessage(),'message'=>'Файл логотипа не прошёл локальную проверку или не записался на диск. Прежнее фото сохранено.']);$result=$this->writer->seller($platform,$row,null);
                        }
                        if($imageRequest&&!empty($result['card_id'])&&empty($result['locked']))try{
                            $job=$this->imageJobs->enqueue('card',(int)$result['card_id'],$platform,$imageRequest,isset($ctx->settings['account_id'])?(int)$ctx->settings['account_id']:null,array_intersect_key($ctx->settings,array_flip(['platform_id','account_id','credential_version','module'])));
                            $total['images_queued']++;$ctx->emit('collection_image_queued',['job_id'=>$job,'card_id'=>$result['card_id'],'seller_id'=>$result['seller_id']]);
                        }catch(\Throwable $e){$total['image_errors']++;$ctx->emit('collection_image_error',['external_id'=>$key,'reason'=>$e instanceof ParserException?$e->reason:'IMAGE_QUEUE_WRITE','message'=>'Задание изображения не сохранено. Карточка магазина сохранена; проверьте очередь/защиту фото.']);}
                        foreach(['changed','created','locked']as $key2)$total[$key2]+=$result[$key2];
                        $total['images_saved']+=(int)($result['image_saved']??0);
                        if(!empty($result['image_saved']))$ctx->emit('collection_image_saved',[
                            'external_id'=>$key,'seller_id'=>$result['seller_id'],'card_id'=>$result['card_id'],
                            'photo_uid'=>$result['photo_uid'],'profile_linked'=>(bool)$result['profile_linked']]);
                        $total['seen']++;$completed[$key]=true;$discovered[]=$key;
                    }
                }else{
                    $check=$this->checkpoint($ctx,$url,$recoveries,$end);
                    if($check['report']['authentication']!=='authenticated')return $check['report'];
                    if($check['changed']){$refresh=true;continue;}
                    $result=$kind==='districts'?$this->writer->districts($platform,$city,$rows):$this->writer->$kind($platform,$rows);
                    foreach(['seen','changed','locked']as $key)$total[$key]+=$result[$key];
                    $total['category_conflicts']+=(int)($data['conflicts']??0);
                }
                // После восстановления читаем свежую страницу; уже сохранённые строки не считаем повторно.
            }while($refresh);
            if($signature!==null)$fingerprints[$signature]=true;
            $total['pages']++;$ctx->emit('collection_progress',$total+['step'=>$step]+($city!==null?['city_id'=>$city]:[]));
            if($kind!=='sellers')break;
            if($page<$last)$ctx->pause($config['pause_ms']);
        }
        $ctx->emit('collection_complete',$total+['step'=>$step]+($city!==null?['city_id'=>$city]:[]));
        return ['stage'=>'authenticated','authentication'=>'authenticated','collection'=>$total,'last_page'=>$lastFound,'discovered_ids'=>array_values(array_unique($discovered))];
    }
    /** Контрольная точка не записывает DOM страницы CAPTCHA/login в каталог. */
    private function checkpoint(Context $ctx,string &$url,int &$recoveries,float &$end): array
    {
        $ctx->checkStop();
        try{
            OriginGuard::current($ctx);$report=$this->pages->inspect($ctx);
            if(($report['authentication']??'')==='authenticated'&&self::samePage($url,$ctx->browser->currentUrl()))return ['changed'=>false,'report'=>$report];
        }catch(ParserException $e){
            if(!\App\Ksan\Parser\Browser\BrowserFailure::recoverable($e->reason))throw $e;
            $before=microtime(true);$report=$this->pages->afterReadFailure($ctx,$url,$e);$end+=microtime(true)-$before;
            return ['changed'=>true,'report'=>$report];
        }
        if(++$recoveries>($ctx->settings['max_target_returns']??3))throw new ParserException('COLLECTION_PAGE_CHANGED','Страница неоднократно менялась во время чтения. Достигнут лимит восстановления; уже сохранённые данные не удалены.');
        $origin=\App\Ksan\DomainUrls::origin($url);$before=microtime(true);
        $report=$this->pages->recover($ctx,$url);$end+=microtime(true)-$before;
        $url=$this->pages->currentTarget($ctx,$url,$origin);
        return ['changed'=>true,'report'=>$report];
    }
    public static function cityUrl(string $url,string $city): string
    {
        if(!preg_match('/^[0-9]{1,18}$/D',$city))throw new ParserException('SYNC_TARGET','Недопустимый ID города.');
        $parts=parse_url($url);$query=[];parse_str($parts['query']??'',$query);
        // A stale region/page filter must not make this a different city's partial listing.
        unset($query['city'],$query['region'],$query['page']);$query['city']=$city;
        return preg_replace('/[?#].*$/','',$url).'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    }
    public static function pageUrl(string $url,int $page): string
    {
        $parts=parse_url($url);$query=[];parse_str($parts['query']??'',$query);$query['page']=$page;
        $base=preg_replace('/[?#].*$/','',$url);return $base.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    }
    private static function samePage(string $a,string $b): bool
    {
        if(!OriginGuard::same($a,$b)||rtrim((string)parse_url($a,PHP_URL_PATH),'/')!==rtrim((string)parse_url($b,PHP_URL_PATH),'/'))return false;
        parse_str((string)parse_url($a,PHP_URL_QUERY),$x);parse_str((string)parse_url($b,PHP_URL_QUERY),$y);
        foreach($x as $k=>$v){$actual=$y[$k]??($k==='page'?'1':'');if(is_array($v)||is_array($actual)){if($actual!==$v)return false;}elseif((string)$actual!==(string)$v)return false;}
        return true;
    }
}
