<?php
declare(strict_types=1);
namespace App\Ksan;

/** Local seller pictures shared by public cards and administrative previews.
 * Public callers must pass only eligible cards (visible_cards), never all storefronts.
 * Admin lists load pictures for the current page in batches, not once per row.
 */
final class SellerImages
{
    private string $root;
    public function __construct(private Db $db,?string $mediaRoot=null)
    {
        $this->root=$mediaRoot??(function_exists('config')?(string)config('ksan.media_path'):storage_path('app/private/ksan/media'));
    }
    private function local(?string $uid): bool
    {
        if(!Media::validUid($uid))return false;
        clearstatcache(true,$this->root.'/'.$uid);
        $root=realpath($this->root);$path=$root?realpath($root.'/'.$uid):false;
        return $path!==false&&dirname($path)===$root&&is_file($path)&&is_readable($path)&&filesize($path)>0;
    }
    /** @return array<int,array{photos:array,missing:bool}> */
    public function galleries(array $cardIds): array
    {
        $ids=array_values(array_unique(array_filter(array_map('intval',$cardIds),fn($id)=>$id>0)));$out=[];
        foreach(array_chunk($ids,400) as $chunk){
            foreach($chunk as $id)$out[$id]=['photos'=>[],'missing'=>false];
            $rows=$this->db->all('SELECT f.*,CASE WHEN m.enabled=1 AND m.deleted_at IS NULL THEN m.uid END AS asset_uid,CASE WHEN t.enabled=1 AND t.deleted_at IS NULL THEN t.uid END AS thumb_asset_uid FROM photos f LEFT JOIN media_assets m ON m.uid=f.photo_uid LEFT JOIN media_assets t ON t.uid=f.thumb_uid WHERE f.enabled=1 AND f.card_id IN('.Db::marks($chunk).') ORDER BY f.card_id,f.position,f.id',$chunk);
            foreach($rows as $row){
                $id=(int)$row['card_id'];
                if(!$row['asset_uid']||!$this->local($row['asset_uid'])){$out[$id]['missing']=true;continue;}
                $thumb=$row['thumb_asset_uid']&&$this->local($row['thumb_asset_uid'])?$row['thumb_asset_uid']:null;
                $out[$id]['photos'][]=Media::picture($row['photo_uid'],$thumb,$row['alt'])+['uid'=>$row['photo_uid']];
            }
        }
        return $out;
    }
    private function overrides(array $profiles): array
    {
        $uids=array_values(array_unique(array_filter(array_column($profiles,'photo_uid_override'),fn($uid)=>Media::validUid($uid))));$out=[];
        foreach(array_chunk($uids,400)as $chunk)foreach($this->db->all('SELECT uid FROM media_assets WHERE enabled=1 AND deleted_at IS NULL AND uid IN('.Db::marks($chunk).')',$chunk)as $r){
            if($this->local($r['uid']))$out[$r['uid']]=Media::picture($r['uid'])+['uid'=>$r['uid']];
        }
        return $out;
    }
    private static function result(array $photos=[],?array $card=null,string $source='none',bool $missing=false): array
    {
        return ['photo'=>$photos[0]??Media::picture(),'photos'=>$photos,'available'=>$photos!==[],
            'source'=>$source,'source_card_id'=>isset($card['id'])?(int)$card['id']:null,
            'source_platform'=>$card['platform_name']??null,'missing'=>$missing];
    }
    /** A manually chosen source is authoritative; otherwise find an image in this seller's eligible cards. */
    private function select(array $profile,array $cards,array $galleries,array $overrides): array
    {
        if(isset($profile['photo_enabled'])&&!(int)$profile['photo_enabled'])return self::result([],null,'disabled');
        $cards=array_values(array_filter($cards,fn($c)=>(int)$c['seller_id']===(int)$profile['id']));
        if(!empty($profile['photo_uid_override'])){
            $photo=$overrides[$profile['photo_uid_override']]??null;
            return self::result($photo?[$photo]:[],null,'override',$photo===null);
        }
        if(!$cards)return self::result();
        if(!empty($profile['photo_card_id']))foreach($cards as $card)if((int)$card['id']===(int)$profile['photo_card_id']){
            $g=$galleries[$card['id']]??['photos'=>[],'missing'=>false];
            return self::result($g['photos'],$card,'card',$g['missing']);
        }
        // Description and photographs may have different sources. Prefer the description's
        // card only if it actually has a local photo; never borrow another seller's logo.
        if(!empty($profile['profile_card_id']))foreach($cards as $i=>$card)if((int)$card['id']===(int)$profile['profile_card_id']){
            array_unshift($cards,...array_splice($cards,$i,1));break;
        }
        $missing=false;
        foreach($cards as $card){$g=$galleries[$card['id']]??['photos'=>[],'missing'=>false];$missing=$missing||$g['missing'];if($g['photos'])return self::result($g['photos'],$card,'card');}
        return self::result([],null,'none',$missing);
    }
    /** $cards must already be ordered and filtered for the current public search. */
    public function seller(array $profile,array $cards): array
    {
        return $this->select($profile,$cards,$this->galleries(array_column($cards,'id')),$this->overrides([$profile]));
    }
    /** Only sellers / seller_cards are supported. Other tables do not trigger queries. */
    public function admin(string $table,array $rows): array
    {
        if(!$rows||!in_array($table,['sellers','seller_cards'],true))return [];
        $ids=array_values(array_unique(array_map('intval',array_column($rows,'id'))));
        if($table==='seller_cards'){
            $galleries=$this->galleries($ids);$out=[];
            // Names and ownership are fetched once for the page, including unpublished cards.
            $cards=$this->db->all('SELECT c.*,s.canonical_name,p.name AS platform_name FROM seller_cards c JOIN sellers s ON s.id=c.seller_id JOIN platforms p ON p.id=c.platform_id WHERE c.id IN('.Db::marks($ids).')',$ids);
            foreach($cards as $c){$g=$galleries[$c['id']];$out[$c['id']]=self::result($g['photos'],$c,'card',$g['missing'])+['seller_name'=>$c['canonical_name'],'platform_name'=>$c['platform_name']];}
            return $out;
        }
        $cards=$this->db->all('SELECT c.*,p.name AS platform_name,p.code AS platform_code,p.priority_override AS platform_priority,s.preferred_platform_id,r.priority_override AS manual_priority,CASE WHEN v.id IS NOT NULL THEN 0 ELSE 1 END AS not_public FROM seller_cards c JOIN sellers s ON s.id=c.seller_id JOIN platforms p ON p.id=c.platform_id LEFT JOIN seller_platform_rules r ON r.seller_id=c.seller_id AND r.platform_id=c.platform_id LEFT JOIN visible_cards v ON v.id=c.id WHERE c.seller_id IN('.Db::marks($ids).')',$ids);
        $catalog=new Catalog($this->db,function_exists('config')?(array)config('ksan'):[]);
        usort($cards,fn($a,$b)=>($a['not_public']<=>$b['not_public'])?:($catalog->priority($b)<=>$catalog->priority($a))?:($a['id']<=>$b['id']));
        $groups=[];foreach($cards as $c)$groups[$c['seller_id']][]=$c;
        $galleries=$this->galleries(array_column($cards,'id'));$overrides=$this->overrides($rows);$out=[];
        foreach($rows as $profile)$out[$profile['id']]=$this->select($profile,$groups[$profile['id']]??[],$galleries,$overrides);
        return $out;
    }
}
