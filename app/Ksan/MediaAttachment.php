<?php
declare(strict_types=1);
namespace App\Ksan;
use App\Ksan\Parser\{CollectionWriter,ParserException};
/** Re-check owner and manual image state immediately before binding a queued result. */
final class MediaAttachment
{
    public function __construct(private Db $db,private CollectionWriter $writer){}
    public function snapshot(string $kind,int $id): ?array
    {
        if(!in_array($kind,['card','offer'],true)||$id<1)throw new \InvalidArgumentException('MEDIA_TARGET');
        if($kind==='card')$row=$this->db->one("SELECT c.*,s.is_edit_locked AS seller_locked,p.is_edit_locked AS platform_locked,p.status AS platform_status FROM seller_cards c JOIN sellers s ON s.id=c.seller_id JOIN platforms p ON p.id=c.platform_id WHERE c.id=?",[$id]);
        else $row=$this->db->one("SELECT o.*,c.platform_id,c.seller_id,c.external_id AS card_external_id,c.is_edit_locked AS card_locked,c.status AS card_status,s.is_edit_locked AS seller_locked,p.is_edit_locked AS platform_locked,p.status AS platform_status,m.is_edit_locked AS product_locked FROM offers o JOIN seller_cards c ON c.id=o.card_id JOIN sellers s ON s.id=c.seller_id JOIN platforms p ON p.id=c.platform_id JOIN products m ON m.id=o.product_id WHERE o.id=?",[$id]);
        // Publication is not an import switch. Locks and parser-managed photo flags still apply.
        if(!$row)return null;
        foreach(['is_edit_locked','seller_locked','platform_locked','card_locked','product_locked']as $key)if(!empty($row[$key]))return null;
        $column=$kind==='card'?'card_id':'offer_id';
        $photo=$this->db->one('SELECT f.*,m.enabled AS asset_enabled,m.deleted_at FROM photos f LEFT JOIN media_assets m ON m.uid=f.photo_uid WHERE f.'.$column.'=? AND f.position=0',[$id]);
        if($photo&&(!$photo['enabled']||!$photo['parser_managed']||$photo['is_edit_locked']||$photo['deleted_at']!==null||$photo['asset_enabled']===0))return null;
        $key=['kind'=>$kind,'id'=>$id,'platform'=>(int)$row['platform_id'],'seller'=>(int)$row['seller_id'],
            'external'=>(string)($row['external_id']??$row['sku']??''),'product'=>$row['product_id']??null,
            'photo'=>$photo?array_intersect_key($photo,array_flip(['id','photo_uid','thumb_uid','enabled','parser_managed','is_edit_locked','asset_enabled','deleted_at'])):null];
        return ['row'=>$row,'fingerprint'=>Text::hash($key),'photo'=>$photo];
    }
    public function apply(string $kind,int $id,string $expected,string $bytes): array
    {
        return $this->db->transaction(function()use($kind,$id,$expected,$bytes){
            $s=$this->snapshot($kind,$id);if(!$s||!hash_equals($s['fingerprint'],$expected))return ['status'=>'skipped','reason'=>'owner_or_image_changed'];
            $row=$s['row'];
            if($kind==='card'){
                $result=$this->writer->seller((int)$row['platform_id'],['external_id'=>$row['external_id'],'name'=>$row['name'],'seller_path'=>$row['seller_path']],$bytes);
                return ['status'=>!empty($result['image_saved'])?'done':'skipped','uid'=>$result['photo_uid']??null,'seller_id'=>$row['seller_id'],'card_id'=>$id];
            }
            $uid=$this->writer->storeImage($bytes,(string)$row['title'],'products');
            if(!$s['photo'])$this->db->insert('photos',['offer_id'=>$id,'position'=>0,'photo_uid'=>$uid,'alt'=>$row['title']]);
            else $this->db->run('UPDATE photos SET photo_uid=?,thumb_uid=NULL WHERE id=?',[$uid,$s['photo']['id']]);
            return ['status'=>'done','uid'=>$uid,'offer_id'=>$id];
        });
    }
}
