<?php
declare(strict_types=1);
namespace App\Ksan;
use Illuminate\Http\Request;
/** Per-address metrics, independent of entity-wide unique counters. Stored in state DB. */
final class LinkAnalytics
{
    public function __construct(private Db $db,private ?Analytics $analytics=null,private array $config=[],private ?FileCache $cache=null){}
    public static function owner(string $ref): ?array
    {
        if(preg_match('/^m:([1-9][0-9]*)$/D',$ref,$m))return ['endpoint',(int)$m[1]];
        if(preg_match('/^[soi]:[1-9][0-9]*:([1-9][0-9]*)$/D',$ref,$m))return ['endpoint',(int)$m[1]];
        if(preg_match('/^c:([1-9][0-9]*)$/D',$ref,$m))return ['seller_contact',(int)$m[1]];
        if(preg_match('/^l:([1-9][0-9]*)$/D',$ref,$m))return ['offer_link',(int)$m[1]];
        return null;
    }
    public function observe(Request $r,string $ref,string $event): bool
    {
        if(empty($this->config['enabled'])||!$this->analytics)return false;
        if(!empty($this->config['respect_dnt'])&&($r->header('DNT')==='1'||$r->header('Sec-GPC')==='1'))return false;
        if(preg_match('/bot|spider|crawler|headless|preview|facebookexternalhit/i',$r->userAgent()??'')||preg_match('/prefetch|prerender/i',$r->header('Purpose','').' '.$r->header('Sec-Purpose','')))return false;
        if(($this->config['count_admin']??true)===false&&$r->session()->has('ksan_admin'))return false;
        return $this->record($ref,$event,$this->analytics->identity($r)['visitor']);
    }
    public function record(string $ref,string $event,string $visitor,?int $now=null): bool
    {
        $owner=self::owner($ref);if(!$owner||!in_array($event,['view','click'],true)||!preg_match('/^[a-f0-9]{64}$/D',$visitor))throw new \InvalidArgumentException('LINK_EVENT');
        $now??=time();
        $recorded=$this->db->transaction(function()use($ref,$event,$visitor,$owner,$now){
            $previous=$this->db->one('SELECT last_seen FROM link_visitors WHERE ref=? AND event=? AND visitor_hash=?',[$ref,$event,$visitor]);
            // A double click / duplicate observer delivery in the same few seconds is one event.
            if($previous&&$now-(int)$previous['last_seen']<10)return false;
            $unique=$previous?0:1;
            $this->db->run('INSERT INTO link_visitors(ref,event,visitor_hash,first_seen,last_seen) VALUES(?,?,?,?,?) ON CONFLICT(ref,event,visitor_hash) DO UPDATE SET last_seen=excluded.last_seen',[$ref,$event,$visitor,$now,$now]);
            $views=$event==='view'?1:0;$clicks=$event==='click'?1:0;
            $this->db->run('INSERT INTO link_totals(ref,owner_kind,owner_id,views,clicks,unique_views,unique_clicks,updated_at) VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(ref) DO UPDATE SET views=views+excluded.views,clicks=clicks+excluded.clicks,unique_views=unique_views+excluded.unique_views,unique_clicks=unique_clicks+excluded.unique_clicks,updated_at=excluded.updated_at',[$ref,...$owner,$views,$clicks,$views*$unique,$clicks*$unique,$now]);
            return true;
        });
        if($recorded&&$this->cache)try{$this->cache->put('link-metrics:'.$ref,$this->db->one('SELECT views,clicks,unique_views,unique_clicks FROM link_totals WHERE ref=?',[$ref]),60);}catch(\Throwable){}
        return $recorded;
    }
    public static function zero():array{return ['views'=>0,'clicks'=>0,'unique_views'=>0,'unique_clicks'=>0];}
    public function batch(array $refs): array
    {
        $out=[];$missing=[];
        foreach(array_unique($refs)as $ref){if(!self::owner($ref))continue;$cached=null;try{$cached=$this->cache?->get('link-metrics:'.$ref);}catch(\Throwable){}if($cached!==null)$out[$ref]=$cached;else $missing[]=$ref;}
        foreach(array_chunk($missing,400)as $part){
            try{$rows=array_column($this->db->all('SELECT ref,views,clicks,unique_views,unique_clicks FROM link_totals WHERE ref IN('.Db::marks($part).')',$part),null,'ref');
                foreach($part as $ref){$out[$ref]=$rows[$ref]??self::zero();if($this->cache)try{$this->cache->put('link-metrics:'.$ref,$out[$ref],60);}catch(\Throwable){}}
            }catch(\Throwable){foreach($part as $ref)$out[$ref]=['views'=>null,'clicks'=>null,'unique_views'=>null,'unique_clicks'=>null];}
        }
        return $out;
    }
    public function admin(string $table,array $ids):array
    {
        $kind=match($table){'platform_endpoints'=>'endpoint','seller_contacts'=>'seller_contact','offer_links'=>'offer_link',default=>null};
        if(!$kind||!$ids)return [];$ids=array_values(array_unique(array_map('intval',$ids)));$out=[];
        foreach(array_chunk($ids,400)as $chunk){
            try{$rows=$this->db->all('SELECT owner_id,SUM(views) AS views,SUM(clicks) AS clicks,SUM(unique_views) AS unique_views,SUM(unique_clicks) AS unique_clicks FROM link_totals WHERE owner_kind=? AND owner_id IN('.Db::marks($chunk).') GROUP BY owner_id',[$kind,...$chunk]);$rows=array_column($rows,null,'owner_id');foreach($chunk as $id)$out[$id]=$rows[$id]??self::zero();}
            catch(\Throwable){foreach($chunk as $id)$out[$id]=['views'=>null,'clicks'=>null,'unique_views'=>null,'unique_clicks'=>null];}
        }
        return $out;
    }
}
