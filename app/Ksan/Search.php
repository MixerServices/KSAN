<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** API — улучшение поиска, а не обязательная зависимость. Публичный кеш не содержит личную историю. */
final class Search
{
    public function __construct(private Catalog $catalog,private State $state,private FileCache $cache,private array $config,private mixed $aiFactory=null) {}
    private string $language='en';
    public function run(string $owner,string $thread,string $requestId,string $message,callable $event,?string $language=null,?string $userId=null,?string $reportRef=null,?string $marketplaceRef=null): array
    {
        $marketplaceRef=$marketplaceRef?:null;
        if($marketplaceRef&&($reportRef||!preg_match('/^platform:[1-9][0-9]{0,17}$/D',$marketplaceRef)))throw new RuntimeException('MARKETPLACE_REF');
        $this->language=$language??L::locale();
        $fallbackReason=null;
        $this->catalog->preparePromotions($message,$userId);
        $actor=$this->cache->lock('actor:'.$owner);
        if(!$actor)throw new RuntimeException('ACTOR_BUSY');
        $turn=null;$lease=null;$queryLock=null;$answerLock=null;
        try {
            $this->state->thread($owner,$thread);
            if($old=$this->state->existing($owner,$requestId)){
                if($old['thread_id']!==$thread||Text::key($old['message'])!==Text::key($message))throw new RuntimeException('REQUEST_ID_CONFLICT');
                if($old['state']!=='done')throw new RuntimeException($old['state']==='pending'?'REQUEST_PENDING':'REQUEST_FAILED');
                $saved=json_decode($old['result_json'],true,64,JSON_THROW_ON_ERROR);
                if(($saved['_marketplace_ref']??null)!==$marketplaceRef)throw new RuntimeException('REQUEST_ID_CONFLICT');
                $result=$this->catalog->sanitize($saved);
                $result['cache']=['hit'=>true,'scope'=>'history','ai_calls'=>0];
                return $result;
            }
            $this->state->charge([['request:'.$owner,(int)$this->config['requests_per_minute'],60]]);
            $context=$this->state->context($owner,$thread);
            $turn=$this->state->start($owner,$thread,$requestId,$message);
            $revision=$this->catalog->revision();$policy=$this->policyHash();
            $private=Text::privateQuery($message)||!empty($context['private'])||empty($this->config['shared_public_cache']);
            $scope=$private?'private:'.$owner:'public';
            $selectedMarketplace=$marketplaceRef;
            if(!$selectedMarketplace&&!$reportRef&&!(new Support($this->state,$this->catalog,$this->config))->active($owner,$thread))
                $selectedMarketplace=MarketplaceIntent::namedReference($this->catalog,$message);
            if($selectedMarketplace){
                $selection=MarketplaceIntent::resolve($this->catalog,$selectedMarketplace);
                // Idempotency binds the submitted hint, not a later dictionary interpretation.
                $selection['result']['_marketplace_ref']=$marketplaceRef;
                $result=$selection['result']+['turn_id'=>$turn,'revision'=>$revision,'data_at'=>gmdate('Y-m-d H:i:s')];
                if($this->catalog->revision()!==$revision)throw new RuntimeException('CATALOG_CHANGED');
                $refs=array_column($result['cards'],'ref');$next=['selected'=>$refs,'seen'=>$refs,'private'=>$private];
                if($selection['plan'])$next['plan']=$selection['plan'];
                $result=$this->state->finish($turn,$result,$next);return $result;
            }
            $currency=new CurrencyIntent(new ExchangeRates($this->cache,$this->config['currency']??[],store:new RateSnapshot($this->state->db)),$this->config['currency']??[]);
            if(($this->config['currency']['enabled']??false)&&($intent=$currency->resolve($message,$context['currency']??[]))){
                $result=$currency->result($intent);$result['turn_id']=$turn;$result['revision']=$revision;
                $context['currency']=$intent;$result=$this->state->finish($turn,$result,$context);return $result;
            }
            unset($context['currency']);
            $ai=$this->aiFactory?($this->aiFactory)($owner):new Ai($this->config,$this->state,$owner);
            $support=new Support($this->state,$this->catalog,$this->config);
            if($support->active($owner,$thread)||$reportRef||Support::detects($message)){
                $result=$support->handle($owner,$thread,$requestId,$message,$context,$reportRef,false,$ai);
                $result['turn_id']=$turn;$result['revision']=$revision;$result['cache']['ai_calls']=$ai->calls;
                $result=$this->state->finish($turn,$result,$context);return $result;
            }
            $project=new ProjectLinks($this->state->db);
            if($project->detects($message)){
                $result=$project->result($message,$turn);$result['turn_id']=$turn;$result['revision']=$revision;
                $result=$this->state->finish($turn,$result,$context);return $result;
            }
            $dictionary=$this->catalog->dictionary($message);
            [$local,$certain]=QueryPlanner::plan($message,$this->catalog,$context,$this->config);
            $continuation=QueryPlanner::more($message);
            // Структурированный контекст учитывается лишь для продолжения/неоднозначной реплики.
            $ctx=($certain&&$local['new_search'])?[]:$context;
            if($ctx)$ctx['history_signature']=Text::hash($this->state->conversation($owner,$thread,(int)($this->config['history_context_turns']??4)));
            $queryKey='query:'.Text::hash([$scope,Text::key($message),$ctx,$revision,$policy]);
            $event('status',['text'=>\App\Ksan\L::t('Смотрю, что подходит под ваш запрос')]);
            $queryLock=$this->cache->lock($queryKey,(int)$this->config['cache_wait_seconds'],fn()=>$event('status',['text'=>\App\Ksan\L::t('Подбираю варианты, ещё немного…')]));
            $useAi=!$continuation&&$queryLock!==null&&$queryLock!==false&&$ai->enabled();
            if(!$useAi){$fallbackReason=$ai->reason()??'busy';/* A skipped request is not a second failed HTTP attempt. */}
            $permitOnlineCache=$useAi||!empty($this->config['allow_ai_cache_when_offline']);
            if($this->config['cache_ttl']>0){
                $cached=$permitOnlineCache?$this->cache->get($queryKey.':online'):null;
                if(!$cached&&!$useAi)$cached=$this->cache->get($queryKey.':offline');
                if($cached&&($cached['valid_until']??0)>time())return $this->cached($cached,$turn,$private,$ai->calls);
            }
            $plan=$local;$aiFailure=false;$plannerAi=false;$narrativeAi=false;
            $planCached=$this->config['cache_ttl']>0?$this->cache->get($queryKey.':plan'):null;
            if($planCached){$plan=Plan::validate($planCached['plan']);}
            elseif(!$certain&&$useAi){
                try {
                    $lease=$this->state->lease((int)$this->config['max_concurrent_ai_searches'],(int)($this->config['ai']['total_timeout']??600)+60);
                    $event('status',['text'=>\App\Ksan\L::t('Разбираю смысл запроса')]);
                    $plan=Plan::validate($ai->complete('planner',['language'=>$this->language,'message'=>$message,'context'=>$this->plannerContext($context),
                        'history'=>$this->state->conversation($owner,$thread,(int)($this->config['history_context_turns']??4)),
                        'dictionary'=>$dictionary,'plan_defaults'=>Plan::defaults(),'catalog_sections'=>array_keys(array_filter($this->catalog->overview()))],Plan::schema()));
                    $plannerAi=true;
                } catch(\Throwable $e) {
                    $fallbackReason=$e instanceof AiFailure?$e->reason:'internal_validation';if(!$e instanceof AiFailure)$ai->record('planner',$fallbackReason);
                    $aiFailure=true;$useAi=false;$plan=$local;
                }
            }
            if($plan['intent']==='support'){
                $result=$support->handle($owner,$thread,$requestId,$message,$context,null,true,$ai);
                $result['turn_id']=$turn;$result['revision']=$revision;$result['cache']['ai_calls']=$ai->calls;
                $result=$this->state->finish($turn,$result,$context);return $result;
            }
            if(!$plan['new_search']&&$context){
                $allowed=array_values(array_unique(array_merge($context['selected']??[],$context['seen']??[])));
                if(array_diff($plan['focus_refs'],$allowed)||array_diff($plan['exclude_refs'],$allowed)){
                    $plan=$local;$aiFailure=true;$useAi=false;
                }
            }
            if(in_array($plan['intent'],['greeting','off_topic','clarify'],true)){
                $result=$this->service($plan['intent'],$revision,$turn,$ai->calls,$plannerAi&&!$aiFailure?'online':'offline',$useAi?$ai:null,$message,$owner,$thread,$lease);
                $result=$this->state->finish($turn,$result,$context);return $result;
            }
            // Сид и история исключений принадлежат серверу. Платный планировщик их не выбирает.
            if($plan['new_search']){
                $window=max(1,(int)($this->config['ranking_cache_ttl']??60));
                $seed=(int)(hexdec(substr(hash('sha256',$queryKey.':'.intdiv(time(),$window)),0,7))%2147483645)+1;
                $plan=QueryPlanner::seed($plan,$seed);
            }elseif(isset($context['plan']['seed']))$plan=QueryPlanner::seed($plan,(int)$context['plan']['seed']);
            try {$resolved=$this->catalog->resolve($plan);}
            catch(RuntimeException $e){
                if(!str_starts_with($e->getMessage(),'CLARIFY_')&&!in_array($e->getMessage(),['SAME_SELLER','NO_COORDINATES'],true))throw $e;
                $result=$this->service($e->getMessage(),$revision,$turn,$ai->calls,$plannerAi&&!$aiFailure?'online':'offline',$useAi?$ai:null,$message,$owner,$thread,$lease);
                $result=$this->state->finish($turn,$result,$context);return $result;
            }
            if($queryLock&&!$aiFailure&&$this->config['cache_ttl']>0)$this->cache->put($queryKey.':plan',['plan'=>$plan],(int)$this->config['cache_ttl']);
            $cachePlan=$resolved;unset($cachePlan['new_search']);
            $answerKey='answer:'.Text::hash([$scope,$cachePlan,$revision,$policy,Text::hash($message)]);
            $answerLock=$this->cache->lock($answerKey,$queryLock?(int)$this->config['cache_wait_seconds']:0,
                fn()=>$event('status',['text'=>\App\Ksan\L::t('Подбор ещё готовится…')]));
            if(!$answerLock)$useAi=false;
            if($this->config['cache_ttl']>0){
                $cached=$permitOnlineCache?$this->cache->get($answerKey.':online'):null;
                if(!$cached&&!$useAi)$cached=$this->cache->get($answerKey.':offline');
                if($cached&&($cached['valid_until']??0)>time()){
                    if($queryLock)$this->cache->put($queryKey.':'.$cached['result']['mode'],$cached,max(1,$cached['valid_until']-time()));
                    return $this->cached($cached,$turn,$private,$ai->calls);
                }
            }
            $event('status',['text'=>$useAi?\App\Ksan\L::t('Ищу подходящие варианты'):\App\Ksan\L::t('Ищу подходящие варианты')]);
            $bundle=$this->catalog->search($resolved);
            $bundle['cards']=array_values(array_filter($bundle['cards'],fn($c)=>!in_array($c['ref'],$resolved['exclude_refs'],true)));
            $facts=$this->catalog->evidence($bundle['cards']);
            $pairCandidates=(new SellerPairs($this->catalog->db,$this->catalog))->candidates($bundle['cards']);
            $answer=Answer::offline($bundle['cards'],$resolved,$facts);$verified=false;
            $browsing=$plan['intent']==='browse';
            if($browsing)$answer=CatalogBrowse::answer($plan,$this->catalog->overview(),$bundle['cards'],!$plan['new_search']);
            // An unrecognised empty phrase is a clarification, not an empty catalogue or a new search context.
            $unresolved=!$bundle['cards']&&!$certain&&!$plannerAi;
            if($unresolved)$answer=['selected'=>[],'paragraphs'=>[['text'=>L::t('Не поняла, что именно найти. Напишите название товара, магазина или попросите «покажи каталог».'),'sources'=>[]]]];
            if($facts&&$useAi&&!$browsing&&$ai->enabled()){
                try {
                    if(!$lease)$lease=$this->state->lease((int)$this->config['max_concurrent_ai_searches'],(int)($this->config['ai']['total_timeout']??600)+60);
                    $event('status',['text'=>\App\Ksan\L::t('Сопоставляю факты о найденных вариантах')]);
                    $answer=Answer::validate($ai->complete('writer',['language'=>$this->language,'message'=>Text::cut($message,2000),'plan'=>$resolved,'facts'=>$facts,'pair_candidates'=>$pairCandidates],Answer::schema()),$facts);
                    if(!empty($this->config['ai']['verify'])){
                        $check=$ai->complete('verifier',['language'=>$this->language,'plan'=>$resolved,'facts'=>$facts,'answer'=>$answer],['type'=>'object','properties'=>['supported'=>['type'=>'boolean']],'required'=>['supported'],'additionalProperties'=>false]);
                        if(($check['supported']??false)!==true)throw new RuntimeException('NOT_SUPPORTED');
                        $verified=true;
                    }
                    $narrativeAi=true;
                } catch(\Throwable $e) {
                    $fallbackReason=$e instanceof AiFailure?$e->reason:($e->getMessage()==='NOT_SUPPORTED'?'unsupported_facts':'internal_validation');if(!$e instanceof AiFailure)$ai->record('writer',$fallbackReason);
                    $aiFailure=true;$answer=Answer::offline($bundle['cards'],$resolved,$facts);
                }
            }
            // Модель пишет пояснение, но не сокращает заданное пользователем число карточек.
            $selected=$bundle['cards'];
            $mode=$narrativeAi||($plannerAi&&!$aiFailure)?'online':'offline';
            if($this->catalog->revision()!==$revision)throw new RuntimeException('CATALOG_CHANGED');
            $result=['shop_pairs'=>SellerPairs::validate($answer['shop_pairs']??[],$pairCandidates,$selected),'paragraphs'=>$answer['paragraphs'],'cards'=>array_slice($selected,0,50),'has_more'=>(bool)($bundle['has_more']??false),'sections'=>$bundle['sections']??[],'notices'=>$bundle['notices']??[],
                'revision'=>$revision,'turn_id'=>$turn,'data_at'=>gmdate('Y-m-d H:i:s'),'mode'=>$mode,
                'mode_reason'=>$mode==='online'?'success':($fallbackReason??(!$facts?'no_results':'local_service')),
                'locale'=>$this->language,'response_source'=>$mode==='online'?'api':'local','verified'=>$verified,
                'cache'=>['hit'=>false,'scope'=>$private?'private':'shared','ai_calls'=>$ai->calls],
                'demo'=>(bool)$this->catalog->db->value('SELECT demo FROM meta WHERE id=1')];
            $result=PublicText::result($result);
            $selectedRefs=array_column($result['cards'],'ref');
            $seen=array_values(array_unique(array_merge($plan['new_search']?[]:($context['seen']??$context['selected']??[]),$selectedRefs)));
            if(count($seen)>=5000){$seen=array_slice($seen,0,5000);$result['has_more']=false;$result['notices'][]=L::t('Для дальнейшего поиска уточните категорию или город.');}
            if($continuation&&!$selectedRefs&&!$browsing)$result['paragraphs']=[['text'=>L::t('Других подходящих вариантов пока нет. Можно уточнить условия поиска.'),'sources'=>[]]];
            $next=$unresolved?$context:['plan'=>$plan,'selected'=>$selectedRefs,'seen'=>$seen,'private'=>$private];
            $next['private']=$private;
            $result=$this->state->finish($turn,$result,$next);
            // Автономный ответ не отравляет шестичасовой кеш ИИ: отдельный ключ и короткий TTL.
            if($queryLock&&$answerLock&&$this->config['cache_ttl']>0){
                $ttl=$mode==='online'?($selected?(int)$this->config['cache_ttl']:(int)$this->config['empty_cache_ttl']):(int)($this->config['offline_cache_ttl']??180);
                $ttl=min($ttl,max(1,(int)($this->config['ranking_cache_ttl']??60)));
                $ttl=$this->freshnessTtl($facts,$ttl);$ttl=$this->freshnessTtl($result['cards'],$ttl);
                $public=$result;unset($public['turn_id']);$public['cache']['ai_calls']=0;
                $entry=['result'=>$public,'context'=>array_diff_key($next,['private'=>true]),'valid_until'=>time()+$ttl];
                $this->cache->put($answerKey.':'.$mode,$entry,$ttl);$this->cache->put($queryKey.':'.$mode,$entry,$ttl);
            }
            return $result;
        } catch(\Throwable $e) {
            if($turn!==null)$this->state->finish($turn,['error'=>'SEARCH_ERROR','revision'=>$this->catalog->revision()],[],false);
            throw $e;
        } finally {
            if($lease)$this->state->release($lease);
            $this->cache->unlock($answerLock);$this->cache->unlock($queryLock);$this->cache->unlock($actor);
        }
    }
    private function cached(array $entry,int $turn,bool $private,int $calls): array
    {
        $result=PublicText::result($this->catalog->sanitize($entry['result']));$result['turn_id']=$turn;
        $result['response_source']='cache';$result['cache']=['hit'=>true,'scope'=>$private?'private':'shared','ai_calls'=>$calls];
        $next=$entry['context'];$next['private']=$private;$result=$this->state->finish($turn,$result,$next);
        return $result;
    }
    private function policyHash(): string
    {
        $a=$this->config['ai'];
        return Text::hash([Assets::fingerprint(),$this->language,$this->catalog->promotionFingerprint(),$this->config['platform_priorities'],$this->config['stock_fresh_hours'],
            array_intersect_key($this->config,array_flip(['page_size','catalog_page_size','seller_preview_size','suggestion_count','candidate_limit','ranking_cache_ttl','rank_views_weight','rank_clicks_weight'])),
            $a['provider']??'venice',$a['endpoint'],$a['model'],$a['verify']??true,
            (new VexaContent($this->state->db))->fingerprint(),'v28',$a['planner_tokens']??16384,$a['planner_retry_tokens']??32768,$a['model_output_limit']??0,$a['writer_tokens']??2200,$a['dialogue']??true,$a['structured_retries']??1,$a['disable_thinking']??true,
            (new PromptStore($this->state->db))->fingerprint()]);
    }
    private function freshnessTtl(array $node,int $ttl): int
    {
        foreach($node as $key=>$value){
            if(is_array($value))$ttl=$this->freshnessTtl($value,$ttl);
            elseif(in_array($key,['checked_at','verified_at'],true)&&is_string($value)){
                $time=strtotime($value.' UTC');$hours=$key==='checked_at'?$this->config['stock_fresh_hours']:$this->config['link_fresh_hours'];
                if($time&&$time+(int)$hours*3600>time())$ttl=min($ttl,max(1,$time+(int)$hours*3600-time()));
            }
        }
        return max(1,$ttl);
    }
    private function plannerContext(array $context): array
    {
        foreach(['selected','seen']as $k)if(isset($context[$k]))$context[$k]=array_slice($context[$k],0,50);
        if(isset($context['plan'])){
            $context['plan']['exclude_refs']=array_slice($context['plan']['exclude_refs']??[],0,50);
            foreach($context['plan']['groups']??[]as $i=>$g)$context['plan']['groups'][$i]['exclude_refs']=[];
        }
        return $context;
    }
    private function service(string $intent,string $revision,int $turn,int $calls,string $mode,?Ai $ai=null,string $message='',string $owner='',string $thread='',?string &$lease=null): array
    {
        $text=Answer::service($intent);
        if($ai&&($this->config['ai']['dialogue']??true)&&$ai->enabled()&&!L::customized($text)){
            try {
                if(!$lease)$lease=$this->state->lease((int)$this->config['max_concurrent_ai_searches'],(int)($this->config['ai']['total_timeout']??600)+60);
                $reply=$ai->complete('dialogue',['language'=>$this->language,'message'=>$message,'intent'=>$intent,'server_fallback'=>$text,
                    'history'=>$this->state->conversation($owner,$thread,4),'catalog_sections'=>array_keys(array_filter($this->catalog->overview()))],
                    ['type'=>'object','properties'=>['text'=>['type'=>'string','maxLength'=>400]],'required'=>['text'],'additionalProperties'=>false]);
                if(is_string($reply['text']??null)&&trim($reply['text'])!==''&&!preg_match('~https?://|www\.|[<>]|\]\(~iu',$reply['text'])){$text=$reply['text'];$mode='online';}
            }catch(\Throwable){ /* Plain local wording is always available; never a guessed search result. */ }
            $calls=$ai->calls;
        }
        return PublicText::result(['paragraphs'=>[['text'=>$text,'sources'=>[]]],'cards'=>[],'notices'=>[],'revision'=>$revision,'turn_id'=>$turn,
            'mode'=>$mode,'mode_reason'=>$mode==='online'?'success':'local_service','locale'=>$this->language,'response_source'=>'service','cache'=>['hit'=>false,'scope'=>'private','ai_calls'=>$calls]]);
    }
}
