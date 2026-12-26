<?php
declare(strict_types=1);
namespace App\Ksan;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Контроллер не доверяет владельцу, роли, модели и истории, присланным браузером. */
final class Controller extends BaseController
{
    public function __construct(private Catalog $catalog,private State $state,private Search $search,private Analytics $analytics,private Outbound $outbound){}
    private function owner(Request $r): string
    {
        $this->analytics->identity($r);
        if($r->user())$value='user:'.get_class($r->user()).':'.$r->user()->getAuthIdentifier();
        else{
            $id=$r->session()->get('ksan_guest') ?: $r->cookie('ksan_identity');
            if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)){$id=bin2hex(random_bytes(16));$r->session()->put('ksan_guest',$id);}
            $r->session()->put('ksan_guest',$id);
            // Cookie шифруется EncryptCookies Laravel; не исключать его из этого middleware.
            $minutes=max(1,(int)config('ksan.history_cookie_days',30))*1440;
            \Illuminate\Support\Facades\Cookie::queue(cookie('ksan_identity',$id,$minutes,'/',null,$r->isSecure(),true,false,'lax'));
            $value='guest:'.$id;
        }
        $owner=hash_hmac('sha256',$value,(string)config('app.key'));
        if($r->session()->get('ksan_owner')!==$owner){$r->session()->forget('ksan_thread');$r->session()->put('ksan_owner',$owner);}
        return $owner;
    }
    public function legacyIndex(Request $r)
    {
        // No arbitrary redirect URL and no sensitive query parameters forwarded.
        $query=[];
        if(in_array($r->query('lang'),['ru','en'],true))$query['lang']=$r->query('lang');
        $thread=$r->query('thread');if(is_string($thread)&&preg_match('/^[a-f0-9]{32}$/D',$thread))$query['thread']=$thread;
        return redirect()->route('ksan.index',$query,302)->header('Cache-Control','private, no-store');
    }
    public function index(Request $r)
    {
        $owner=$this->owner($r);$id=$r->query('thread')?:$r->session()->get('ksan_thread');
        $thread=$this->state->pageThread($owner,is_string($id)?$id:null);
        if($r->query('thread')&&$r->query('thread')!==$thread['id']){
            $r->session()->put('ksan_thread',$thread['id']);
            return redirect()->route('ksan.index')->header('Cache-Control','private, no-store');
        }
        $r->session()->put('ksan_thread',$thread['id']);$page=$this->prepareHistory($owner,$thread['id'],null);
        return response()->view('ksan::search',['thread'=>$thread,'page'=>$page,'site'=>(new VexaContent($this->state->db))->settings(),
            'autoQuestion'=>$r->query('ask')==='mirrors'?L::t('Покажи зеркала KSAN.AI'):'',
            'mirrorPreview'=>$r->query('ask')==='mirrors'?(new ProjectLinks($this->state->db))->result(''):null])->header('Cache-Control','private, no-store');
    }
    private function prepareHistory(string $owner,string $thread,?int $before): array
    {
        $page=$this->state->history($owner,$thread,$before,10);
        foreach($page['turns']as &$t){
            $result=$t['result_json']?json_decode($t['result_json'],true):null;
            $t['result']=$result&&!isset($result['error'])?$this->catalog->sanitize($result):['paragraphs'=>[['text'=>$t['state']==='pending'?\App\Ksan\L::t('Этот запрос ещё обрабатывается или был прерван.'):\App\Ksan\L::t('Не удалось завершить этот запрос. Можно отправить новый.'),'sources'=>[]]],'cards'=>[],'notices'=>[]];
        }
        return $page;
    }
    public function aiStatus(Request $r)
    {
        return response()->json((new AiHealth(config('ksan'),$this->state))->snapshot())->header('Cache-Control','private, no-store');
    }
    public function aiProbe(Request $r)
    {
        $owner=$this->owner($r);$this->state->charge([['health-poll:'.$owner,12,60]]);$r->session()->save();
        @set_time_limit((int)config('ksan.ai.probe_timeout',45)+15);
        return response()->json((new AiHealth(config('ksan'),$this->state))->probe())->header('Cache-Control','private, no-store');
    }
    public function history(Request $r)
    {
        $r->validate(['thread'=>'required|string|regex:/^[a-f0-9]{32}$/','before'=>'nullable|integer|min:1']);
        try{$page=$this->prepareHistory($this->owner($r),$r->query('thread'),$r->filled('before')?(int)$r->query('before'):null);}catch(\RuntimeException $e){abort(404);}
        $html='';foreach($page['turns']as $turn)$html.=view('ksan::turn',['turn'=>$turn])->render();
        return response()->json(['html'=>$html,'before'=>$page['before']])->header('Cache-Control','private, no-store');
    }
    public function newThread(Request $r)
    {
        $owner=$this->owner($r);$this->state->charge([['new-thread:'.$owner,15,60]]);
        if(!$r->boolean('confirm'))return response()->view('ksan::reset-confirm')->header('Cache-Control','private, no-store');
        $cache=app(FileCache::class);$lock=$cache->lock('actor:'.$owner);
        if(!$lock)return response()->view('ksan::reset-confirm',['busy'=>true],409)->header('Cache-Control','private, no-store');
        try {
            $thread=$this->state->resetHistory($owner);$r->session()->put('ksan_thread',$thread['id']);
        } finally {$cache->unlock($lock);}
        return redirect()->route('ksan.index')->header('Cache-Control','private, no-store');
    }
    public function message(Request $r)
    {
        if(array_diff(array_keys($r->all()),['message','thread','request_id','_token','report_ref','marketplace_ref']))abort(422,\App\Ksan\L::t('Не получилось отправить сообщение. Обновите страницу и попробуйте ещё раз.'));
        $data=$r->validate(MessageInput::rules((int)config('ksan.max_message_chars')));
        $owner=$this->owner($r);try{$this->state->thread($owner,$data['thread']);}catch(\RuntimeException $e){
            if($e->getMessage()!=='THREAD_NOT_FOUND')throw $e;
            $fresh=$this->state->pageThread($owner);$r->session()->put('ksan_thread',$fresh['id']);
            return response()->json(['code'=>'THREAD_EXPIRED','thread'=>$fresh['id'],'message'=>L::t('Диалог уже закрыт. Новый диалог готов — отправьте сообщение ещё раз.')],409)->header('Cache-Control','private, no-store');
        }
        // Сессия сохранена до сетевого ожидания. Кеш результатов не содержит сессионных cookie или CSRF.
        $r->session()->save();
        $language=(string)$r->attributes->get('ksan_response_language','en');
        $userId=$r->user()?(string)$r->user()->getAuthIdentifier():null;
        @set_time_limit(max(180,(int)config('ksan.ai.total_timeout',300)+60));
        if(!str_contains($r->header('Accept',''),'text/event-stream')){
            try{$this->search->run($owner,$data['thread'],$data['request_id'],$data['message'],static fn()=>null,$language,$userId,$data['report_ref']??null,$data['marketplace_ref']??null);}
            catch(\Throwable $e){report($e);}
            return redirect()->route('ksan.index',['thread'=>$data['thread']]);
        }
        return new StreamedResponse(function()use($owner,$data,$language,$userId){
            app()->setLocale($language);
            @set_time_limit(max(180,(int)config('ksan.ai.total_timeout',300)+60));ini_set('display_errors','0');ini_set('zlib.output_compression','0');
            while(ob_get_level()>0)@ob_end_flush();
            $emit=static function(string $event,array $value){
                echo 'event: '.$event."\n".'data: '.Text::json($value)."\n\n";flush();
            };
            try{
                $emit('status',['text'=>\App\Ksan\L::t('Векса получила запрос')]);
                $result=$this->search->run($owner,$data['thread'],$data['request_id'],$data['message'],$emit,$language,$userId,$data['report_ref']??null,$data['marketplace_ref']??null);
                $turn=['id'=>$result['turn_id']??0,'message'=>$data['message'],'result'=>$result];
                $html=view('ksan::turn',['turn'=>$turn])->render();
                $emit('result',['html'=>$html,'turn_id'=>$turn['id'],'locale'=>$language,'ui'=>L::client($language)]);
            }catch(\Throwable $e){
                $code=$e->getMessage();
                if(!preg_match('/^[A-Z0-9_:]+$/D',$code))$code='SEARCH_ERROR';
                $text=match(true){
                    str_starts_with($code,'RATE_LIMIT:')=>\App\Ksan\L::t('Давайте сделаем небольшую паузу. Попробуйте отправить запрос чуть позже.'),
                    in_array($code,['CACHE_IN_PROGRESS','ACTOR_BUSY','REQUEST_PENDING'],true)=>\App\Ksan\L::t('Я уже подбираю ответ на этот запрос. Попробуйте вернуться к нему чуть позже.'),
                    $code==='SEARCH_CAPACITY'=>\App\Ksan\L::t('Сейчас не успеваю обработать запрос. Попробуйте ещё раз чуть позже.'),
                    $code==='CATALOG_CHANGED'=>\App\Ksan\L::t('Сведения обновились, пока я искала. Повторите запрос, пожалуйста.'),
                    default=>\App\Ksan\L::t('Не получилось завершить поиск. Попробуйте ещё раз чуть позже.')
                };
                logger()->warning('KSAN request failed',['code'=>$code,'exception'=>get_class($e)]);
                $emit('error',['message'=>$text]);
            }
            $emit('done',[]);
        },200,['Content-Type'=>'text/event-stream; charset=utf-8','Cache-Control'=>'private, no-store','X-Accel-Buffering'=>'no','X-Content-Type-Options'=>'nosniff']);
    }
    public function detail(Request $r,string $ref)
    {
        $card=$this->catalog->details($ref);if(!$card)abort(404);
        if($card['kind']==='seller'&&$r->filled('primary'))$card=$this->catalog->seller((int)$card['id'],null,false,(int)$r->query('primary'))??$card;
        if($card['kind']==='seller'&&$r->filled('turn')){
            $r->validate(['turn'=>'required|integer|min:1']);
            $saved=$this->state->savedResult($this->owner($r),(int)$r->query('turn'));
            if(!$saved)abort(404);
            $found=null;foreach($saved['cards']??[]as $item)if($item['ref']===$ref){$found=$item;break;}
            if(!$found)abort(404);
            if(isset($found['_match_plan'])){
                // Не заменять подборку случайным ассортиментом, даже если сведения изменились.
                $card['matching_products']=$this->catalog->matchingProducts($found);$card['products']=[];
                $card['matching_city']=$found['matching_city']??null;$card['matching_requested']=$found['preview_limit']??3;
            }
        }
        if($card['kind']==='offer'&&$r->query('locality')==='city'){
            $page=$this->catalog->linksPage($ref,0,20,null,'city');$card['links']=$page['links'];$card['links_next']=$page['next'];$card['link_scope']='city';
        }
        try{$this->analytics->observe($r,Analytics::entity($card),'view');}catch(\Throwable $e){report($e);}
        $card['_metrics']=$this->analytics->display($card);
        $fragment=$r->header('X-Ksan-Fragment')==='1';
        return response()->view($fragment?'ksan::detail':'ksan::item',['card'=>$card,'embedded'=>$fragment,'collapseDescription'=>$fragment&&$r->query('description')==='collapsed'])->header('Cache-Control','private, no-store');
    }

    /** Reading counters never records a view or click. Hidden/private cards remain inaccessible. */
    public function activity(Request $r,string $ref)
    {
        $card=$this->catalog->details($ref,true);if(!$card)abort(404);
        $counts=$this->analytics->display($card);
        return response()->json(['views'=>$counts['unique_views'],'clicks'=>$counts['unique_clicks']])
            ->header('Cache-Control','private, no-store');
    }

    public function links(Request $r,string $ref)
    {
        if(!$this->catalog->details($ref,true))abort(404);
        $offset=max(0,min(1000000,(int)$r->query('offset',0)));
        $page=$this->catalog->linksPage($ref,$offset,20,null,$r->query('locality')==='city'?'city':'district');
        return response()->view('ksan::links',['ref'=>$ref,'page'=>$page,'locality'=>$r->query('locality')==='city'?'city':'district'])->header('Cache-Control','private, no-store');
    }
    public function projectGo(Request $r,string $uid)
    {
        $url=(new ProjectLinks($this->state->db))->redirect($uid);if(!$url)abort(404);
        return redirect()->away($url,302,['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer']);
    }
    public function information(Request $r)
    {
        $methods=[];
        foreach([
            ['GET','ksan.ai.status',[],'Состояние связи с ИИ без сетевой проверки.'],
            ['POST','ksan.ai.probe',[],'Ограниченная проба восстановления подключения; может расходовать API-бюджет проекта.'],
            ['POST','ksan.message',[],'Отправка сообщения своего диалога; SSE или обычный POST-переход.'],
            ['GET','ksan.history',[],'История своего диалога: thread и необязательный before.'],
            ['POST','ksan.new',[],'Удаление собственной истории только при confirm=1.'],
            ['GET','ksan.detail',['ref'=>'offer:1'],'Карточка опубликованной записи; ref вида offer:ID, seller:ID или platform:ID.'],
            ['GET','ksan.links',['ref'=>'platform:1'],'Список разрешённых ссылок карточки; offset задаёт начало страницы.'],
            ['GET','ksan.activity',['ref'=>'offer:1'],'Чтение просмотров и переходов без записи нового события.'],
            ['GET','ksan.reviews',['ref'=>'offer:1'],'Опубликованные отзывы карточки; offset — постраничный просмотр.'],
            ['GET','ksan.go',['uid'=>str_repeat('0',32)],'Переход по выданному сервером UID: проверка доступности, учёт события и utm_source.'],
        ]as [$verb,$name,$args,$description])$methods[]=['verb'=>$verb,'path'=>parse_url(route($name,$args),PHP_URL_PATH),'description'=>$description];
        $owner=$this->owner($r);$id=$r->session()->get('ksan_thread');
        $thread=$this->state->pageThread($owner,is_string($id)?$id:null);$r->session()->put('ksan_thread',$thread['id']);
        return response()->view('ksan::search',['thread'=>$thread,'page'=>$this->prepareHistory($owner,$thread['id'],null),
            'information'=>['title'=>L::t('API KSAN.AI'),'methods'=>$methods],
            'site'=>(new VexaContent($this->state->db))->settings()])
            ->header('Cache-Control','private, no-store');
    }
    public function linkViews(Request $r)
    {
        $r->validate(['uids'=>'required|array|max:30','uids.*'=>'required|string|regex:/^[a-f0-9]{32}$/D']);
        $this->state->charge([['link-views:'.$this->owner($r),60,60]]);
        $metrics=app(LinkAnalytics::class);$refs=[];$uids=[];
        foreach(array_unique($r->input('uids'))as $uid){
            $target=$this->outbound->resolve($uid);if(!$target)continue;
            try{$metrics->observe($r,$target['ref'],'view');}catch(\Throwable $e){report($e);}
            $refs[]=$target['ref'];$uids[$uid]=$target['ref'];
        }
        $counts=$metrics->batch($refs);$out=[];foreach($uids as $uid=>$ref)$out[$uid]=$counts[$ref]??null;
        return response()->json(['links'=>$out])->header('Cache-Control','private, no-store');
    }
    public function go(Request $r,string $uid)
    {
        $target=$this->outbound->resolve($uid);if(!$target)abort(404);
        // Ошибка статистики не должна блокировать корректный переход.
        try{$this->analytics->observe($r,$target['entity'],'click',$uid);}catch(\Throwable $e){report($e);}
        try{app(LinkAnalytics::class)->observe($r,$target['ref'],'click');}catch(\Throwable $e){report($e);}
        return redirect()->away($target['url'],302,['Cache-Control'=>'no-store','Referrer-Policy'=>'no-referrer']);
    }
    public function reviewPage(Request $r,string $ref)
    {
        $card=$this->catalog->details($ref);if(!$card)abort(404);
        $offset=max(0,min(100000,(int)$r->query('offset',0)));
        if($card['kind']==='offer')$reviews=$this->catalog->reviews('product',(int)$card['product_id'],$offset,20,(int)$card['platform_id']);
        elseif($card['kind']==='seller'){
            $id=(int)$r->query('card',0);$valid=false;foreach($card['platforms']as $p)if($p['card_id']===$id)$valid=true;
            if(!$valid)abort(404);$reviews=$this->catalog->reviews('seller',$id,$offset,20);
        }else abort(404);
        return response()->view('ksan::reviews',['card'=>$card,'reviews'=>$reviews,'offset'=>$offset])->header('Cache-Control','private, no-store');
    }
}
