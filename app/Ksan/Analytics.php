<?php
declare(strict_types=1);
namespace App\Ksan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/** Счётчики живут в state.sqlite: просмотры НЕ изменяют revision каталога и ключи ответов ИИ. */
final class Analytics
{
    private array $memo=[];
    public function __construct(private Db $db, private array $config=[],private ?FileCache $cache=null) {}

    public function identity(Request $request): array
    {
        $id=$request->session()->get('ksan_visitor') ?: $request->cookie('ksan_visitor');
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))$id=bin2hex(random_bytes(16));
        $request->session()->put('ksan_visitor',$id);
        Cookie::queue(cookie('ksan_visitor',$id,60*24*max(1,(int)($this->config['cookie_days']??365)),'/',null,$request->isSecure(),true,false,'lax'));
        $secret=(string)config('app.key');
        // IP — вспомогательный дневной HMAC. Он никогда не является единственным ключом посетителя.
        return [
            'visitor'=>hash_hmac('sha256','visitor:'.$id,$secret),
            'session'=>hash_hmac('sha256','session:'.$request->session()->getId(),$secret),
            'ip'=>hash_hmac('sha256','ip:'.gmdate('Y-m-d').':'.(string)$request->ip(),$secret),
        ];
    }
    public static function entity(array $card): ?array
    {
        return match($card['kind']??''){
            'platform'=>['platform',(int)$card['id']],
            'seller'=>['seller',(int)$card['id']],
            // Просмотры разных продавцов/фасовок одной модели считаются для общей модели.
            'offer'=>['product',(int)$card['product_id']],
            'product'=>['product',(int)$card['id']],
            default=>null,
        };
    }
    public function observe(Request $request,array $entity,string $event,?string $routeUid=null): bool
    {
        if(empty($this->config['enabled'])||!$request->isMethod('GET'))return false;
        if(!empty($this->config['respect_dnt'])&&($request->header('DNT')==='1'||$request->header('Sec-GPC')==='1'))return false;
        if(preg_match('/bot|spider|crawler|headless|preview|facebookexternalhit/i',$request->userAgent()??''))return false;
        if(preg_match('/prefetch|prerender/i',$request->header('Purpose','').' '.$request->header('Sec-Purpose','')))return false;
        // Public search visits count by default, even if the same browser is signed into admin.
        if(($this->config['count_admin']??true)===false&&$request->session()->has('ksan_admin'))return false;
        return $this->record($entity[0],$entity[1],$event,$this->identity($request),$routeUid);
    }
    public function record(string $type,int $id,string $event,array $identity,?string $routeUid=null): bool
    {
        if(!in_array($type,['platform','seller','product'],true)||$id<1||!in_array($event,['view','click'],true))throw new \InvalidArgumentException('ANALYTICS_EVENT');
        foreach(['visitor','session','ip'] as $key)if(!preg_match('/^[a-f0-9]{64}$/D',(string)($identity[$key]??'')))throw new \InvalidArgumentException('ANALYTICS_IDENTITY');
        $args=[$type,$id,$event,$identity['visitor']];
        // Повторный просмотр — только индексное чтение; не держим SQLite на записи.
        if($this->db->value('SELECT 1 FROM analytics_uniques WHERE entity_type=? AND entity_id=? AND event_type=? AND visitor_hash=?',$args))return false;
        $recorded=$this->db->transaction(function()use($type,$id,$event,$identity,$routeUid,$args){
            $now=time();
            $inserted=$this->db->run('INSERT OR IGNORE INTO analytics_uniques(entity_type,entity_id,event_type,visitor_hash,first_seen,last_seen) VALUES(?,?,?,?,?,?)',[...$args,$now,$now]);
            if(!$inserted)return false;
            $views=$event==='view'?1:0;$clicks=$event==='click'?1:0;
            $this->db->run('INSERT INTO analytics_totals(entity_type,entity_id,unique_views,unique_clicks,updated_at) VALUES(?,?,?,?,?) ON CONFLICT(entity_type,entity_id) DO UPDATE SET unique_views=unique_views+excluded.unique_views,unique_clicks=unique_clicks+excluded.unique_clicks,updated_at=excluded.updated_at',[$type,$id,$views,$clicks,$now]);
            $this->db->run('INSERT INTO analytics_observations(entity_type,entity_id,event_type,visitor_hash,session_hash,ip_day_hash,route_uid,created_at) VALUES(?,?,?,?,?,?,?,?)',[$type,$id,$event,$identity['visitor'],$identity['session'],$identity['ip'],$routeUid,$now]);
            return true;
        });
        if($recorded){$key=$type.':'.$id;unset($this->memo[$key]);$counts=$this->db->one('SELECT unique_views,unique_clicks FROM analytics_totals WHERE entity_type=? AND entity_id=?',[$type,$id]);if($counts){$this->memo[$key]=$counts;try{$this->cache?->put('metrics:'.$key,$counts,max(1,(int)($this->config['cache_ttl']??60)));}catch(\Throwable){}}}
        return $recorded;
    }
    public function summary(array $card): array
    {
        $entity=self::entity($card);if(!$entity)return ['unique_views'=>0,'unique_clicks'=>0];
        return $this->batch([$card])[$entity[0].':'.$entity[1]];
    }
    /** Один SELECT на пакет промахов, затем короткий файловый кеш по сущности. */
    public function batch(array $cards): array
    {
        $out=[];$missing=[];$ttl=max(0,min(3600,(int)($this->config['cache_ttl']??60)));
        foreach($cards as $card){
            $e=self::entity($card);if(!$e)continue;$key=$e[0].':'.$e[1];
            $counts=$this->memo[$key]??($ttl?$this->cache?->get('metrics:'.$key):null);
            if($counts!==null){$out[$key]=$counts;$this->memo[$key]=$counts;}else $missing[$key]=$e;
        }
        foreach(array_chunk($missing,200,true)as $chunk){
            $conditions=[];$bindings=[];foreach($chunk as [$type,$id]){$conditions[]='(entity_type=? AND entity_id=?)';array_push($bindings,$type,$id);}
            $found=[];
            foreach($this->db->all('SELECT entity_type,entity_id,unique_views,unique_clicks FROM analytics_totals WHERE '.implode(' OR ',$conditions),$bindings)as $r)$found[$r['entity_type'].':'.$r['entity_id']]=['unique_views'=>(int)$r['unique_views'],'unique_clicks'=>(int)$r['unique_clicks']];
            foreach($chunk as $key=>$e){$counts=$found[$key]??['unique_views'=>0,'unique_clicks'=>0];$out[$key]=$this->memo[$key]=$counts;
                if($ttl)try{$this->cache?->put('metrics:'.$key,$counts,$ttl);}catch(\Throwable){}
            }
        }
        return $out;
    }
    /** Presentation remains usable when statistics storage is temporarily unavailable. */
    public function display(array $card): array
    {
        try{return $this->summary($card);}
        catch(\Throwable $e){
            if(function_exists('report'))report($e);
            // An unavailable counter is not a zero counter.
            return ['unique_views'=>null,'unique_clicks'=>null];
        }
    }
    public static function key(array $card): string
    {
        // A stable presentation key lets all offers of one model refresh together.
        return substr(hash('sha256',Text::json(self::entity($card))),0,24);
    }
    public function prune(): int
    {
        return $this->db->run('DELETE FROM analytics_observations WHERE created_at<?',[time()-86400*max(1,(int)($this->config['observation_days']??30))]);
    }
}
