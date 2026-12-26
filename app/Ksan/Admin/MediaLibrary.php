<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,Media,Text};

/** A local original may have several owners. A local action never edits another owner. */
final class MediaLibrary
{
    public const GROUPS=['all'=>'Все изображения','sellers'=>'Продавцы','products'=>'Товары','platforms'=>'Маркетплейсы','other'=>'Без группы'];
    private const REFERENCES=['platforms'=>['logo_uid'],'sellers'=>['photo_uid_override'],'photos'=>['photo_uid','thumb_uid'],'platform_photos'=>['photo_uid'],'media_assets'=>['thumb_uid']];
    public function __construct(private Db $db,private Media $media) {}
    public function asset(string $uid): array
    { if(!Media::validUid($uid)||!($r=$this->db->one('SELECT * FROM media_assets WHERE uid=?',[$uid])))throw new \RuntimeException('MEDIA_NOT_FOUND');return $r; }
    public function usages(string $uid): array
    {
        $out=[];
        foreach(self::REFERENCES as $table=>$fields)foreach($fields as $field){
            foreach($this->db->all("SELECT * FROM $table WHERE $field=?",[$uid])as $row){
                $owner=$table;$id=(int)$row['id'];$group=match($table){'platforms','platform_photos'=>'platforms','sellers'=>'sellers',default=>'media'};
                if($table==='photos')foreach(['card_id'=>['seller_cards','sellers'],'offer_id'=>['offers','products'],'product_id'=>['products','products']]as $fk=>[$target,$domain])if($row[$fk]!==null){$owner=$target;$id=(int)$row[$fk];$group=$domain;break;}
                if($table==='platform_photos'){$owner='platforms';$id=(int)$row['platform_id'];}
                $parent=$owner===$table?$row:$this->db->one("SELECT * FROM $owner WHERE id=?",[$id]);
                if(!$parent)throw new \RuntimeException('MEDIA_OWNER_MISSING');
                $label=$parent['canonical_name']??$parent['title']??$parent['name']??$parent['display_name']??('№'.$id);
                if($owner==='seller_cards')$label.=' · '.($this->db->value('SELECT name FROM platforms WHERE id=?',[$parent['platform_id']])?:'');
                $enabledField=match($table){'platforms'=>'logo_enabled','sellers'=>'photo_enabled','photos','platform_photos'=>'enabled',default=>null};
                $out[]=['key'=>$table.':'.$row['id'].':'.$field,'table'=>$table,'id'=>(int)$row['id'],'field'=>$field,'row'=>$row,
                    'owner'=>$owner,'owner_id'=>$id,'owner_row'=>$parent,'group'=>$group,'label'=>$label,
                    'enabled_field'=>$enabledField,'enabled'=>$enabledField?(bool)$row[$enabledField]:true];
            }
        }
        return $out;
    }
    public function etag(string $uid): string {return Text::hash([$this->asset($uid),$this->usages($uid)]);}
    private function usageWhere(string $owner,int $id): array
    {
        return match($owner){
            'sellers'=>["EXISTS(SELECT 1 FROM sellers s WHERE s.id=? AND s.photo_uid_override=m.uid) OR EXISTS(SELECT 1 FROM photos f JOIN seller_cards c ON c.id=f.card_id WHERE c.seller_id=? AND (f.photo_uid=m.uid OR f.thumb_uid=m.uid))",[$id,$id]],
            'seller_cards'=>["EXISTS(SELECT 1 FROM photos f WHERE f.card_id=? AND (f.photo_uid=m.uid OR f.thumb_uid=m.uid))",[$id]],
            'products'=>["EXISTS(SELECT 1 FROM photos f WHERE f.product_id=? AND (f.photo_uid=m.uid OR f.thumb_uid=m.uid))",[$id]],
            'offers'=>["EXISTS(SELECT 1 FROM photos f WHERE f.offer_id=? AND (f.photo_uid=m.uid OR f.thumb_uid=m.uid))",[$id]],
            'platforms'=>["EXISTS(SELECT 1 FROM platforms p WHERE p.id=? AND p.logo_uid=m.uid) OR EXISTS(SELECT 1 FROM platform_photos f WHERE f.platform_id=? AND f.photo_uid=m.uid)",[$id,$id]],
            default=>throw new \RuntimeException('MEDIA_OWNER'),
        };
    }
    public function page(array $actor,array $filter): array
    {
        Accounts::require($actor,'media.view');$where=[];$args=[];$group=(string)($filter['group']??'all');
        if(!isset(self::GROUPS[$group]))$group='all';
        if($group!=='all'){
            $refs=match($group){
                'sellers'=>"EXISTS(SELECT 1 FROM photos f WHERE f.card_id IS NOT NULL AND (f.photo_uid=m.uid OR f.thumb_uid=m.uid)) OR EXISTS(SELECT 1 FROM sellers s WHERE s.photo_uid_override=m.uid)",
                'products'=>"EXISTS(SELECT 1 FROM photos f WHERE (f.offer_id IS NOT NULL OR f.product_id IS NOT NULL) AND (f.photo_uid=m.uid OR f.thumb_uid=m.uid))",
                'platforms'=>"EXISTS(SELECT 1 FROM platforms p WHERE p.logo_uid=m.uid) OR EXISTS(SELECT 1 FROM platform_photos f WHERE f.photo_uid=m.uid)",default=>'0=1'};
            if($group==='other')$where[]="m.group_name='other' AND NOT EXISTS(SELECT 1 FROM photos f WHERE f.photo_uid=m.uid OR f.thumb_uid=m.uid) AND NOT EXISTS(SELECT 1 FROM sellers s WHERE s.photo_uid_override=m.uid) AND NOT EXISTS(SELECT 1 FROM platforms p WHERE p.logo_uid=m.uid) AND NOT EXISTS(SELECT 1 FROM platform_photos f WHERE f.photo_uid=m.uid)";
            else{$where[]='(m.group_name=? OR '.$refs.')';$args[]=$group;}
        }
        $owner=(string)($filter['owner']??'');$ownerId=(int)($filter['owner_id']??0);
        if($owner!==''){Accounts::require($actor,Registry::get($owner)['group'].'.view');[$w,$a]=$this->usageWhere($owner,$ownerId);$where[]='('.$w.')';$args=[...$args,...$a];}
        $status=(string)($filter['status']??'active');
        $where[]=match($status){'pending'=>"m.deleted_at IS NULL AND m.moderation_status='pending'",'published'=>"m.deleted_at IS NULL AND m.moderation_status='published'",'rejected'=>"m.deleted_at IS NULL AND m.moderation_status='rejected'",'deleted'=>'m.deleted_at IS NOT NULL','disabled'=>'m.deleted_at IS NULL AND m.enabled=0',default=>'m.deleted_at IS NULL'};
        $q=Text::cut(trim((string)($filter['q']??'')),100);
        if($q!==''){$where[]='(m.display_name LIKE ? OR m.uid LIKE ?)';$args[]='%'.$q.'%';$args[]='%'.$q.'%';}
        $clause=' WHERE '.implode(' AND ',$where);
        $pagination=Pagination::make((int)$this->db->value('SELECT COUNT(*) FROM media_assets m'.$clause,$args),(int)($filter['page']??1),Pagination::size($filter['per_page']??24,24));
        $rows=$this->db->all('SELECT m.* FROM media_assets m'.$clause.' ORDER BY m.id DESC LIMIT '.$pagination['per_page'].' OFFSET '.$pagination['offset'],$args);
        $etags=[];if(Accounts::allowed($actor,'media.edit'))foreach($rows as $row)if(!$row['deleted_at']&&!$row['is_edit_locked'])$etags[$row['uid']]=$this->etag($row['uid']);
        return compact('rows','pagination','group','q','status','owner','ownerId','etags');
    }
    private function checkUsage(array $actor,array $u,array $visited=[]): void
    {
        Accounts::require($actor,$u['group'].'.edit');
        if(!empty($u['row']['is_edit_locked'])||!empty($u['owner_row']['is_edit_locked']))throw new \RuntimeException('RECORD_LOCKED');
        // Cascaded media operations respect the same parent locks as catalog editing.
        $parents=[];$r=$u['owner_row'];
        if($u['owner']==='media_assets'){
            $parentUid=$r['uid'];if(isset($visited[$parentUid]))return;$visited[$parentUid]=true;
            if(count($visited)>32)throw new \RuntimeException('MEDIA_DEPENDENCY_DEPTH');
            foreach($this->usages($parentUid)as $dependent)$this->checkUsage($actor,$dependent,$visited);
        }
        if($u['owner']==='seller_cards')$parents=[['sellers',$r['seller_id']],['platforms',$r['platform_id']]];
        if($u['owner']==='offers'){
            $parents=[['seller_cards',$r['card_id']],['products',$r['product_id']]];
            $card=$this->db->one('SELECT seller_id,platform_id FROM seller_cards WHERE id=?',[$r['card_id']]);
            if($card)$parents=[...$parents,['sellers',$card['seller_id']],['platforms',$card['platform_id']]];
        }
        foreach($parents as [$table,$id])if($this->db->value("SELECT is_edit_locked FROM $table WHERE id=?",[$id]))throw new \RuntimeException('RECORD_LOCKED');
    }
    /** Global disable/delete/replacement requires write access to EVERY affected catalog domain. */
    public function act(array $actor,string $uid,string $action,string $etag,?string $usage=null,?string $replacement=null,?string $group=null): array
    {
        Accounts::require($actor,'media.edit');
        if(!in_array($action,['enable','disable','delete','replace','detach','group','approve','pending','reject'],true))throw new \RuntimeException('MEDIA_ACTION');
        if($replacement!==null&&!Media::validUid($replacement))throw new \RuntimeException('MEDIA_UID');
        $result=$this->db->transaction(function()use($actor,$uid,$action,$etag,$usage,$replacement,$group){
            $asset=$this->asset($uid);$uses=$this->usages($uid);
            if(!hash_equals(Text::hash([$asset,$uses]),$etag))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
            if($asset['is_edit_locked'])throw new \RuntimeException('RECORD_LOCKED');
            if($asset['deleted_at']!==null)throw new \RuntimeException('MEDIA_DELETED');
            $selected=$usage!==null?array_values(array_filter($uses,fn($u)=>$u['key']===$usage)):$uses;
            if($usage!==null&&count($selected)!==1)throw new \RuntimeException('MEDIA_USAGE_CHANGED');
            foreach($selected as $u)$this->checkUsage($actor,$u);
            if(in_array($action,['approve','pending','reject'],true)){
                if($usage!==null)throw new \RuntimeException('MEDIA_ACTION');
                foreach($selected as $u)if($u['table']==='photos')$this->db->run('UPDATE photos SET parser_managed=0 WHERE id=?',[$u['id']]);
                $this->db->run('UPDATE media_assets SET moderation_status=?,enabled=? WHERE uid=?',[match($action){'approve'=>'published','pending'=>'pending','reject'=>'rejected'},$action==='approve'?1:0,$uid]);
                return ['changed'=>1,'uid'=>$uid];
            }
            if($action==='enable'&&$asset['moderation_status']!=='published')throw new \RuntimeException('MEDIA_NOT_APPROVED');
            if($action==='replace'){
                if($replacement===null||$replacement===$uid||!$this->media->file($replacement))throw new \RuntimeException('MEDIA_REPLACEMENT');
                $new=$this->asset($replacement);if($new['is_edit_locked'])throw new \RuntimeException('RECORD_LOCKED');
                foreach($selected as $u){$this->db->run('UPDATE '.$u['table'].' SET '.$u['field'].'=? WHERE id=?',[$replacement,$u['id']]);
                    // A custom thumbnail belongs to the old original, not to the replacement.
                    if($u['table']==='photos')$this->db->run('UPDATE photos SET parser_managed=0'.($u['field']==='photo_uid'?',thumb_uid=NULL':'').' WHERE id=?',[$u['id']]);
                }
                if($usage===null){$this->db->run('UPDATE media_assets SET enabled=0 WHERE uid=?',[$uid]);$this->db->run('UPDATE media_assets SET group_name=? WHERE uid=?',[$asset['group_name'],$replacement]);}
                return ['changed'=>count($selected),'uid'=>$replacement];
            }
            if($action==='group'){
                if($usage!==null||!in_array($group,['sellers','products','platforms','other'],true))throw new \RuntimeException('MEDIA_GROUP');
                $this->db->run('UPDATE media_assets SET group_name=? WHERE uid=?',[$group,$uid]);return ['changed'=>1,'uid'=>$uid];
            }
            if($usage!==null){
                $u=$selected[0];
                if($action==='delete')throw new \RuntimeException('MEDIA_ACTION');
                if($action==='detach'){
                    if(in_array($u['table'],['photos','platform_photos'],true)&&$u['field']==='photo_uid')$this->db->run('DELETE FROM '.$u['table'].' WHERE id=?',[$u['id']]);
                    else $this->db->run('UPDATE '.$u['table'].' SET '.$u['field'].'=NULL WHERE id=?',[$u['id']]);
                }else{
                    if(!$u['enabled_field'])throw new \RuntimeException('MEDIA_ACTION');
                    $this->db->run('UPDATE '.$u['table'].' SET '.$u['enabled_field'].'=? WHERE id=?',[$action==='enable'?1:0,$u['id']]);
                }
            }else{
                if($action==='detach')throw new \RuntimeException('MEDIA_ACTION');
                if($action==='delete')$this->db->run('UPDATE media_assets SET enabled=0,deleted_at=? WHERE uid=?',[gmdate('Y-m-d H:i:s'),$uid]);
                else $this->db->run('UPDATE media_assets SET enabled=? WHERE uid=?',[$action==='enable'?1:0,$uid]);
            }
            return ['changed'=>1,'uid'=>$uid,'erase'=>$action==='delete'?$asset:null];
        });
        // The tombstone commits first; a failed disk removal can never publish the file again.
        if(!empty($result['erase'])){try{$result['file_removed']=$this->media->erase($result['erase']);}catch(\Throwable){$result['file_removed']=false;}unset($result['erase']);}
        return $result;
    }
}
