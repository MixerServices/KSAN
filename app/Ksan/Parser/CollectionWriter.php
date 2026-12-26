<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\{Db,Media,Text};

/** Единый слой записи: адаптеры знают DOM площадки, а не схему публикации KSAN. */
final class CollectionWriter
{
    public function __construct(private Db $db,private string $mediaRoot,private int $maxBytes=5242880){}
    private ?\Closure $fence=null;
    public function fenced(\Closure $guard): self {$copy=clone $this;$copy->fence=$guard;return $copy;}
    private function platform(int $id): void
    {
        if($this->fence)($this->fence)($this->db);
        $p=$this->db->one('SELECT is_edit_locked,status FROM platforms WHERE id=?',[$id]);
        if(!$p||$p['is_edit_locked'])throw new ParserException('COLLECTION_LOCKED','Площадка удалена или защищена от изменений.');
    }
    private static function text(mixed $v,int $length=300): string
    {
        if(!is_string($v)||trim($v)===''||strlen($v)>$length*4||preg_match('/[\x00-\x1f\x7f]/',$v))throw new ParserException('COLLECTION_DATA','Некорректное имя или внешний идентификатор.');
        return Text::cut(trim($v),$length);
    }
    public function delivery(int $platform,array $rows): array
    {
        $this->platform($platform);
        return $this->db->transaction(function()use($platform,$rows){
            $this->platform($platform);$out=['seen'=>0,'changed'=>0,'locked'=>0];$seen=[];
            foreach($rows as $row){
                $id=InventoryValues::id($row['external_id']??null);$name=InventoryValues::text($row['name']??null,200);
                if($name===''||(isset($seen[$id])&&$seen[$id]!==$name))throw new ParserException('DELIVERY_DATA','Пустое или противоречивое название типа получения.');
                if(isset($seen[$id]))continue;$seen[$id]=$name;$out['seen']++;
                $old=$this->db->one('SELECT * FROM platform_delivery_types WHERE platform_id=? AND external_id=?',[$platform,$id]);
                if(!empty($old['is_edit_locked'])){$out['locked']++;continue;}
                $kind=match(true){preg_match('/достав|курьер/iu',$name)===1=>'delivery',preg_match('/склад|самовывоз|пункт выдачи/iu',$name)===1=>'pickup',preg_match('/онлайн|online/iu',$name)===1=>'online',default=>null};
                $now=gmdate('Y-m-d H:i:s');
                if($old)$this->db->run('UPDATE platform_delivery_types SET name=?,source_name=?,fulfillment=?,checked_at=? WHERE id=?',[$name,$name,$kind,$now,$old['id']]);
                else $this->db->insert('platform_delivery_types',['platform_id'=>$platform,'external_id'=>$id,'name'=>$name,'source_name'=>$name,'fulfillment'=>$kind,'checked_at'=>$now]);
                $out['changed']++;
            }
            if($out['changed'])$this->db->run('UPDATE meta SET revision=revision+1 WHERE id=1');
            return $out;
        });
    }
    public function cities(int $platform,array $rows): array
    {
        return $this->db->transaction(function()use($platform,$rows){
            $this->platform($platform);$n=0;$locked=0;$seen=[];
            foreach($rows as $r){
                $id=self::text($r['external_id']??null,120);$name=self::text($r['name']??null);
                if(isset($seen[$id])&&$seen[$id]!==$name)throw new ParserException('CITY_CONFLICT','Один внешний ID имеет разные названия городов.');$seen[$id]=$name;
                $old=$this->db->one('SELECT * FROM platform_cities WHERE platform_id=? AND external_id=?',[$platform,$id]);
                if($old&&$old['is_edit_locked']){$locked++;continue;}
                if(!$old){$this->db->insert('platform_cities',['platform_id'=>$platform,'external_id'=>$id,'name'=>$name]);$n++;}
                elseif($old['name']!==$name){$this->db->run('UPDATE platform_cities SET name=? WHERE id=?',[$name,$old['id']]);$n++;}
            }
            return ['changed'=>$n,'locked'=>$locked,'seen'=>count($seen)];
        });
    }
    /** A district ID is scoped to the source city, which is scoped to the marketplace. */
    public function districts(int $platform,string $cityExternal,array $rows): array
    {
        if(!preg_match('/^[0-9]{1,18}$/D',$cityExternal)||count($rows)>20000)
            throw new ParserException('DISTRICT_DATA','Некорректный город или слишком много районов.');
        return $this->db->transaction(function()use($platform,$cityExternal,$rows){
            $this->platform($platform); // Ownership fence and write use this same transaction/PDO.
            $city=$this->db->one('SELECT * FROM platform_cities WHERE platform_id=? AND external_id=?',[$platform,$cityExternal]);
            if(!$city)throw new ParserException('DISTRICT_CITY_MISSING','Город удалён или принадлежит другой площадке. Районы не записаны.');
            if($city['is_edit_locked'])return ['seen'=>count($rows),'changed'=>0,'locked'=>1];
            $seen=[];$changed=0;$locked=0;
            foreach($rows as $row){
                if(!is_array($row))throw new ParserException('DISTRICT_DATA','Неверная строка района.');
                $id=self::text($row['external_id']??null,18);$name=self::text($row['name']??null);
                if(!preg_match('/^[0-9]{1,18}$/D',$id))throw new ParserException('DISTRICT_DATA','Некорректный ID района.');
                if(isset($seen[$id])){
                    if($seen[$id]!==$name)throw new ParserException('DISTRICT_CONFLICT','Один ID района имеет разные названия в одном городе.');
                    continue;
                }
                $seen[$id]=$name;
                $old=$this->db->one('SELECT * FROM platform_districts WHERE platform_city_id=? AND external_id=?',[(int)$city['id'],$id]);
                if($old&&$old['is_edit_locked']){$locked++;continue;}
                if(!$old){$this->db->insert('platform_districts',['platform_city_id'=>(int)$city['id'],'external_id'=>$id,'name'=>$name]);$changed++;}
                elseif($old['name']!==$name){$this->db->run('UPDATE platform_districts SET name=? WHERE id=?',[$name,$old['id']]);$changed++;}
            }
            // Missing options never delete old rows, their canonical mappings or offer coverage.
            return ['seen'=>count($seen),'changed'=>$changed,'locked'=>$locked];
        });
    }
    public function categories(int $platform,array $rows): array
    {
        return $this->db->transaction(function()use($platform,$rows){
            $this->platform($platform);$n=0;$locked=0;$seen=[];$parents=[];
            foreach($rows as $r){
                $cid=self::text($r['category_id']??null,120);$sid=self::text($r['subcategory_id']??null,120);
                $name=self::text($r['name']??null);$parentName=self::text($r['category_name']??null);
                if(isset($parents[$cid])&&$parents[$cid]!==$parentName)throw new ParserException('CATEGORY_CONFLICT','Один ID категории имеет разные заголовки.');$parents[$cid]=$parentName;
                $key='category:'.rawurlencode($cid);$child=$key.'/subcategory:'.rawurlencode($sid);
                if(isset($seen[$child])&&$seen[$child]!==$name)throw new ParserException('CATEGORY_CONFLICT','Один ID подкатегории имеет разные названия.');$seen[$child]=$name;
                $parent=$this->category($platform,$key,$parentName,null,$cid,null,$n,$locked);
                if(!$parent)continue;
                $this->category($platform,$child,$name,$parent,$cid,$sid,$n,$locked);
            }
            return ['changed'=>$n,'locked'=>$locked,'seen'=>count($seen)+count($parents)];
        });
    }
    private function category(int $platform,string $external,string $name,?int $parent,string $cid,?string $sid,int &$n,int &$locked): ?int
    {
        $old=$this->db->one('SELECT * FROM platform_categories WHERE platform_id=? AND external_id=?',[$platform,$external]);
        if($old&&$old['is_edit_locked']){$locked++;return null;} // Блокировка родителя распространяется на импорт его детей.
        if(!$old){$n++;return $this->db->insert('platform_categories',['platform_id'=>$platform,'external_id'=>$external,'name'=>$name,'parent_id'=>$parent,'external_category_id'=>$cid,'external_subcategory_id'=>$sid]);}
        if($old['name']!==$name||$old['parent_id']!=$parent||$old['external_category_id']!==$cid||$old['external_subcategory_id']!==$sid){
            $this->db->run('UPDATE platform_categories SET name=?,parent_id=?,external_category_id=?,external_subcategory_id=? WHERE id=?',[$name,$parent,$cid,$sid,$old['id']]);$n++;
        }
        return (int)$old['id'];
    }
    public function seller(int $platform,array $r,?string $bytes): array
    {
        $id=self::text($r['external_id']??null,120);$name=self::text($r['name']??null);
        $path=self::text($r['seller_path']??null,250);
        if(!\App\Ksan\Urls::relative($path))throw new ParserException('COLLECTION_DATA','Некорректный путь продавца.');
        // Бинарный файл проверяется отдельно; неудачная загрузка не удаляет прежнее фото.
        return $this->db->transaction(function()use($platform,$id,$name,$path,$bytes){
            $this->platform($platform);
            $old=$this->db->one('SELECT c.*,s.is_edit_locked AS seller_locked FROM seller_cards c JOIN sellers s ON s.id=c.seller_id WHERE c.platform_id=? AND c.external_id=?',[$platform,$id]);
            if($old&&($old['is_edit_locked']||$old['seller_locked']))return ['changed'=>0,'locked'=>1,'created'=>0,'image_saved'=>0];
            $created=0;$changed=0;$imageSaved=0;$now=gmdate('Y-m-d H:i:s');
            if(!$old){
                $seller=$this->db->insert('sellers',['canonical_name'=>$name,'status'=>'pending','creation_source'=>'system','merge_origin'=>'import','created_at'=>$now,'updated_at'=>$now]);
                $card=$this->db->insert('seller_cards',['seller_id'=>$seller,'platform_id'=>$platform,'external_id'=>$id,'name'=>$name,'seller_path'=>$path,'status'=>'pending','creation_source'=>'system','created_at'=>$now,'updated_at'=>$now]);
                $created=1;$changed=1;
            }else {
                $card=(int)$old['id'];$seller=(int)$old['seller_id'];
                // Refresh source fields on EVERY scan, including pending/hidden storefronts.
                // Never change moderation, grouping, reviews, sales or operator locks here.
                if($old['name']!==$name||$old['seller_path']!==$path){
                    $this->db->run('UPDATE seller_cards SET name=?,seller_path=?,updated_at=? WHERE id=?',[$name,$path,$now,$card]);
                    $changed=1;
                }
                // Follow the source name only for an untouched single-source imported profile.
                // A manually named or merged common profile is an independent editorial object.
                if($old['name']!==$name)$this->db->run("UPDATE sellers SET canonical_name=?,updated_at=? WHERE id=? AND creation_source='system' AND canonical_name=? AND is_edit_locked=0 AND NOT EXISTS(SELECT 1 FROM seller_cards WHERE seller_id=? AND id<>?)",[$name,$now,$seller,$old['name'],$seller,$card]);
            }
            $uid=null;$profileLinked=0;
            if($bytes!==null){
                $photo=$this->db->one('SELECT * FROM photos WHERE card_id=? AND position=0',[$card]);
                $assetState=$photo?$this->db->one('SELECT enabled,deleted_at FROM media_assets WHERE uid=?',[$photo['photo_uid']]):null;
                if(!$photo||(!$photo['is_edit_locked']&&($photo['parser_managed']??1)&&($photo['enabled']??1)&&(!$assetState||($assetState['enabled']&&$assetState['deleted_at']===null)))){
                    $uid=$this->storeImage($bytes,$name);$imageSaved=1;
                    if(!$photo){$this->db->insert('photos',['card_id'=>$card,'position'=>0,'photo_uid'=>$uid,'alt'=>$name]);$changed=1;}
                    elseif($photo['photo_uid']!==$uid){$this->db->run('UPDATE photos SET photo_uid=?,thumb_uid=NULL WHERE id=?',[$uid,$photo['id']]);$changed=1;}
                }
            }
            if($imageSaved){
                // The storefront photo and the common profile link commit together. Never
                // replace an operator's chosen photo source or custom KSAN portrait.
                $profileLinked=$this->db->run('UPDATE sellers SET photo_card_id=?,updated_at=? WHERE id=? AND photo_card_id IS NULL AND photo_uid_override IS NULL AND is_edit_locked=0',[$card,$now,$seller]);
                if($profileLinked)$changed=1;
            }
            // Название и путь источника обновлены; модерация, отзывы и продажи не затронуты.
            return ['changed'=>$changed,'locked'=>0,'created'=>$created,'image_saved'=>$imageSaved,
                'seller_id'=>$seller,'card_id'=>$card,'photo_uid'=>$uid,'profile_linked'=>$profileLinked];
        });
    }
    public function imageExists(string $uid): bool{return (new Media($this->db,$this->mediaRoot,$this->maxBytes))->file($uid,true)!==null;}
    public function storeImage(string $bytes,string $name,string $group='sellers'): string
    {
        if($bytes===''||strlen($bytes)>$this->maxBytes)throw new ParserException('IMAGE_SIZE','Логотип превышает допустимый размер.');
        $sha=hash('sha256',$bytes);$media=new Media($this->db,$this->mediaRoot,$this->maxBytes);
        foreach($this->db->all('SELECT uid FROM media_assets WHERE sha256=?',[$sha])as $r)if(($file=$media->file($r['uid'],true))&&hash_file('sha256',$file['path'])===$sha)return $r['uid'];
        $tmp=tmpfile();if(!$tmp)throw new ParserException('IMAGE_TEMP','Недоступен временный файл для логотипа.');
        try{fwrite($tmp,$bytes);$asset=$media->import(stream_get_meta_data($tmp)['uri'],null,null,($group==='products'?'Товар · ':'Логотип · ').$name);$this->db->run('UPDATE media_assets SET group_name=? WHERE uid=?',[$group==='products'?'products':'sellers',$asset['uid']]);return $asset['uid'];}
        finally{fclose($tmp);}
    }

    public function description(int $platform,string $external,array $data): array
    {
        if(!preg_match('/^[0-9]{1,18}$/D',$external)||!is_string($data['description']??null)||strlen($data['description'])>80000)throw new ParserException('DESCRIPTION_DATA','Некорректные данные магазина.');
        $text=Text::cut(trim(preg_replace('~(?:https?://|www\.)[^\s<>]+~iu','[внешняя ссылка скрыта]',strip_tags($data['description']))??''),20000);
        $found=($data['sales_found']??false)===true;$count=$data['sales_count']??null;
        if($found&&(!is_int($count)||$count<0))throw new ParserException('SALES_INVALID','Неверное число продаж.');
        return $this->db->transaction(function()use($platform,$external,$text,$found,$count){
            $this->platform($platform);
            $c=$this->db->one('SELECT c.*,s.is_edit_locked AS seller_locked FROM seller_cards c JOIN sellers s ON s.id=c.seller_id WHERE c.platform_id=? AND c.external_id=?',[$platform,$external]);
            if(!$c)throw new ParserException('DESCRIPTION_CARD_MISSING','Карточка удалена; описание не записано.');
            if($c['is_edit_locked']||$c['seller_locked'])return ['changed'=>0,'locked'=>1];
            $now=gmdate('Y-m-d H:i:s');
            $this->db->run('UPDATE seller_cards SET description=?,updated_at=?'.($found?',sales_count=?,sales_checked_at=?':'').' WHERE id=?',array_merge([$text,$now],$found?[$count,$now]:[],[(int)$c['id']]));
            return ['changed'=>1,'locked'=>0];
        });
    }
    /** Контракт для следующего сборщика подробной карточки. Список магазинов его НЕ вызывает. */
    public function sales(int $platform,string $external,?int $count,?string $checkedAt): void
    {
        if($count!==null&&$count<0)throw new ParserException('SALES_INVALID','Продажи не могут быть отрицательными.');
        if($checkedAt!==null&&(($time=strtotime($checkedAt.' UTC'))===false||$time>time()+60))throw new ParserException('SALES_INVALID','Некорректная дата проверки продаж.');
        $this->db->transaction(function()use($platform,$external,$count,$checkedAt){
            $this->platform($platform);
            $this->db->run('UPDATE seller_cards SET sales_count=?,sales_checked_at=? WHERE platform_id=? AND external_id=? AND is_edit_locked=0 AND seller_id IN (SELECT id FROM sellers WHERE is_edit_locked=0)',[$count,$checkedAt,$platform,$external]);
        });
    }
}
