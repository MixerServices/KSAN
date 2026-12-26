<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\{Db,Text,Indexer};

/** Promote ONE complete storefront snapshot atomically; never delete disappeared positions. */
final class InventoryPublisher
{
    public function __construct(private Db $db){}
    public function publish(array $scan): void
    {
        $card=$this->db->one('SELECT c.*,s.is_edit_locked AS seller_locked,s.status AS seller_status,p.is_edit_locked AS platform_locked,p.status AS platform_status FROM seller_cards c JOIN sellers s ON s.id=c.seller_id JOIN platforms p ON p.id=c.platform_id WHERE c.id=?',[$scan['card_id']]);
        if(!$card||(int)$card['platform_id']!==(int)$scan['platform_id']||$card['external_id']!==$scan['store_external_id'])throw new ParserException('PRODUCT_OWNER_CHANGED','Магазин изменён или удалён во время обхода.');
        if($card['is_edit_locked']||$card['seller_locked']||$card['platform_locked'])throw new ParserException('PRODUCT_LOCKED','Магазин/продавец/площадка защищены от изменений.');
        $unfinished=(int)$this->db->value("SELECT COUNT(*) FROM inventory_scan_tasks x JOIN parser_sync_tasks t ON t.id=x.task_id WHERE x.scan_id=? AND t.kind<>'product_commit' AND t.status<>'done'",[$scan['id']]);
        if($unfinished)throw new ParserException('PRODUCT_SNAPSHOT_INCOMPLETE','Не все страницы магазина завершены успешно.');
        if($this->db->value('SELECT 1 FROM platform_products x JOIN products p ON p.id=x.product_id WHERE x.card_id=? AND p.is_edit_locked=1 LIMIT 1',[$card['id']])||
           $this->db->value('SELECT 1 FROM inventory_positions i JOIN offers o ON o.id=i.offer_id WHERE o.card_id=? AND o.is_edit_locked=1 LIMIT 1',[$card['id']])||
           $this->db->value('SELECT 1 FROM offer_coverage c JOIN inventory_positions i ON i.offer_id=c.offer_id JOIN offers o ON o.id=i.offer_id WHERE o.card_id=? AND c.is_edit_locked=1 LIMIT 1',[$card['id']]))throw new ParserException('PRODUCT_LOCKED','Товар или позиция защищены от изменений. Полный снимок магазина не применён.');
        $saved=json_decode((string)$this->db->value('SELECT collection_json FROM parser_platform_settings WHERE platform_id=?',[$scan['platform_id']]),true)?:[];$productPath=CollectionConfig::validate('bumerang',$saved)['product_detail_path'];
        $now=gmdate('Y-m-d H:i:s');$newStatus=$card['status']==='published'&&$card['seller_status']==='published'&&$card['platform_status']==='published'?'published':'pending';
        $affected=array_map('intval',array_column($this->db->all('SELECT i.offer_id FROM inventory_positions i JOIN offers o ON o.id=i.offer_id WHERE o.card_id=?',[$card['id']]),'offer_id'));
        // Availability and moderation are independent. Hidden/pending status is never reset.
        $this->db->run("UPDATE offers SET availability='out_of_stock',stock_quantity=NULL,checked_at=?,updated_at=? WHERE card_id=? AND id IN(SELECT offer_id FROM inventory_positions)",[$now,$now,$card['id']]);
        $this->db->run("UPDATE offer_coverage SET availability='out_of_stock',stock_quantity=NULL,checked_at=? WHERE offer_id IN(SELECT i.offer_id FROM inventory_positions i JOIN offers o ON o.id=i.offer_id WHERE o.card_id=?)",[$now,$card['id']]);
        $this->db->run("UPDATE platform_products SET availability='out_of_stock',checked_at=?,last_scan_id=? WHERE card_id=?",[$now,$scan['id'],$card['id']]);
        $products=0;$positions=0;$photos=0;
        foreach($this->db->all('SELECT p.*,x.product_id,x.initialized FROM inventory_products p JOIN platform_products x ON x.id=p.source_id WHERE p.scan_id=? ORDER BY p.id',[$scan['id']])as $item){
            if($item['detail_json']===null)throw new ParserException('PRODUCT_SNAPSHOT_INCOMPLETE','Не сохранены подробности одного из товаров.');
            $detail=json_decode($item['detail_json'],true,64,JSON_THROW_ON_ERROR);if(!empty($detail['missing']))continue;
            $products++;
            $this->db->run('UPDATE products SET name=?,description=?,updated_at=? WHERE id=?',[$detail['name'],$detail['description'],$now,$item['product_id']]);
            if(!$item['initialized'])$this->db->run("UPDATE products SET status=? WHERE id=? AND status='pending' AND creation_source='system'",[$newStatus,$item['product_id']]);
            $productStatus=(string)$this->db->value('SELECT status FROM products WHERE id=?',[$item['product_id']]);
            $this->db->run('DELETE FROM platform_product_categories WHERE platform_product_id=?',[$item['source_id']]);
            $this->db->run('INSERT INTO platform_product_categories(platform_product_id,platform_category_id) SELECT ?,platform_category_id FROM inventory_product_categories WHERE scan_product_id=?',[$item['source_id'],$item['id']]);
            $this->db->run('INSERT OR IGNORE INTO product_categories(product_id,category_id) SELECT ?,c.category_id FROM inventory_product_categories x JOIN platform_categories c ON c.id=x.platform_category_id WHERE x.scan_product_id=? AND c.confirmed=1 AND c.category_id IS NOT NULL',[$item['product_id'],$item['id']]);
            $available=0;
            foreach($this->db->all('SELECT * FROM inventory_stock_pages WHERE scan_product_id=? ORDER BY id',[$item['id']])as $city){
                if($city['rows_json']===null)throw new ParserException('PRODUCT_SNAPSHOT_INCOMPLETE','Наличие в одном из городов не проверено.');
                foreach(json_decode($city['rows_json'],true,64,JSON_THROW_ON_ERROR)as $row){
                    // Resolve the original source references again, inside this commit.
                    $this->validateLocation($scan,$row);$unit=$this->unit((int)$scan['platform_id'],$row);
                    $old=$this->db->one('SELECT i.offer_id FROM inventory_positions i WHERE i.source_id=? AND i.identity_key=?',[$item['source_id'],$row['identity']]);
                    $path=str_replace('{id}',$item['external_id'],$productPath).'?' .http_build_query(array_filter(['city'=>$row['city_external'],'region'=>$row['district_external']],fn($v)=>$v!==null),'','&',PHP_QUERY_RFC3986);
                    $attributes=['Город'=>$row['city_name'],'Район'=>$row['district_name'],'Примечание'=>$row['note'],'Получение'=>$row['fulfillment_label']];
                    $data=['card_id'=>(int)$card['id'],'product_id'=>(int)$item['product_id'],'external_id'=>'inventory:'.$item['source_id'].':'.$row['identity'],
                        'title'=>$detail['name'],'description'=>$detail['description'],'offer_path'=>$path,'price_minor'=>(int)$row['price_minor'],'currency'=>$row['currency'],
                        'availability'=>'in_stock','stock_quantity'=>null,'pack_quantity'=>$row['quantity'],'unit'=>$row['symbol'],'unit_id'=>$unit['unit_id'],
                        'weight_grams'=>$row['weight_grams'],'attributes_json'=>Text::json($attributes),'checked_at'=>$city['checked_at'],'updated_at'=>$now];
                    if(!$old){
                        $id=$this->db->insert('offers',$data+['status'=>$productStatus==='published'?$newStatus:'pending','creation_source'=>'system','created_at'=>$now]);
                        $this->db->insert('inventory_positions',['offer_id'=>$id,'source_id'=>(int)$item['source_id'],'identity_key'=>$row['identity'],
                            'platform_city_id'=>$row['platform_city_id'],'platform_district_id'=>$row['platform_district_id'],'platform_unit_id'=>$unit['id'],'platform_delivery_type_id'=>$row['platform_delivery_type_id'],
                            'quantity_text'=>$row['quantity'],'note'=>$row['note'],'fulfillment_label'=>$row['fulfillment_label'],'last_seen_scan_id'=>(int)$scan['id']]);
                    }else{
                        $id=(int)$old['offer_id'];$assign=implode(',',array_map(fn($k)=>$k.'=?',array_keys($data)));
                        $this->db->run('UPDATE offers SET '.$assign.' WHERE id=?',[...array_values($data),$id]);
                        $this->db->run('UPDATE inventory_positions SET platform_unit_id=?,quantity_text=?,note=?,fulfillment_label=?,last_seen_scan_id=?,platform_delivery_type_id=? WHERE offer_id=?',[$unit['id'],$row['quantity'],$row['note'],$row['fulfillment_label'],$scan['id'],$row['platform_delivery_type_id'],$id]);
                    }
                    $coverage=$this->db->one('SELECT id FROM offer_coverage WHERE offer_id=?',[$id]);
                    $c=['scope'=>$row['platform_district_id']===null?'city':'district','platform_city_id'=>$row['platform_city_id'],'platform_district_id'=>$row['platform_district_id'],
                        'allowed'=>1,'fulfillment'=>$row['fulfillment'],'availability'=>'in_stock','stock_quantity'=>null,'price_minor'=>(int)$row['price_minor'],'checked_at'=>$city['checked_at']];
                    if(!$coverage)$this->db->insert('offer_coverage',['offer_id'=>$id]+$c);
                    else $this->db->run('UPDATE offer_coverage SET '.implode(',',array_map(fn($k)=>$k.'=?',array_keys($c))).' WHERE id=?',[...array_values($c),$coverage['id']]);
                    $this->db->run('DELETE FROM offer_platform_categories WHERE offer_id=?',[$id]);
                    $this->db->run('INSERT INTO offer_platform_categories(offer_id,platform_category_id) SELECT ?,platform_category_id FROM inventory_product_categories WHERE scan_product_id=?',[$id,$item['id']]);
                    $affected[]=$id;$positions++;$available++;
                }
            }
            $photos+=$this->images($item,$detail);
            $this->db->run('UPDATE platform_products SET initialized=1,availability=?,last_scan_id=?,checked_at=? WHERE id=?',[$available?'in_stock':'out_of_stock',$scan['id'],$now,$item['source_id']]);
        }
        $this->db->run("INSERT INTO inventory_history(scan_id,offer_id,available,price_minor,currency,quantity_text,platform_unit_id,note,checked_at)
            SELECT ?,o.id,CASE WHEN o.availability='in_stock' THEN 1 ELSE 0 END,o.price_minor,o.currency,i.quantity_text,i.platform_unit_id,i.note,?
            FROM inventory_positions i JOIN offers o ON o.id=i.offer_id WHERE o.card_id=?",[$scan['id'],$now,$card['id']]);
        // Index before the same commit: a successful first import is searchable without waiting for cron.
        (new Indexer($this->db))->refreshOffers(array_values(array_unique($affected)));
        $this->db->run("UPDATE inventory_scans SET status='committed',completed_at=?,error_code=NULL,summary_json=? WHERE id=?",[$now,Text::json(['products'=>$products,'positions'=>$positions,'new_photos'=>$photos,'store_missing'=>(bool)$scan['store_missing']]),$scan['id']]);
        $this->db->run('UPDATE meta SET revision=revision+1 WHERE id=1');
    }
    private function validateLocation(array $scan,array $row): void
    {
        if(!$this->db->value('SELECT 1 FROM platform_delivery_types WHERE id=? AND platform_id=?',[$row['platform_delivery_type_id']??0,$scan['platform_id']]))throw new ParserException('PRODUCT_DELIVERY_CHANGED','Тип получения изменён во время сбора.');
        $city=$this->db->one('SELECT * FROM platform_cities WHERE id=? AND platform_id=? AND external_id=?',[$row['platform_city_id'],$scan['platform_id'],$row['city_external']]);
        if(!$city)throw new ParserException('PRODUCT_CITY_CHANGED','Привязка города изменилась во время сбора.');
        if($row['platform_district_id']!==null&&!$this->db->value('SELECT 1 FROM platform_districts WHERE id=? AND platform_city_id=? AND external_id=?',[$row['platform_district_id'],$row['platform_city_id'],$row['district_external']]))throw new ParserException('PRODUCT_DISTRICT_CHANGED','Привязка района изменилась во время сбора.');
    }
    private function unit(int $platform,array $row): array
    {
        $key='symbol:'.$row['symbol'];$unit=$this->db->one('SELECT * FROM platform_packaging_units WHERE platform_id=? AND external_id=?',[$platform,$key]);
        if(!$unit){$matches=array_values(array_filter($this->db->all('SELECT * FROM platform_packaging_units WHERE platform_id=?',[$platform]),fn($u)=>InventoryValues::symbol($u['symbol'])===$row['symbol']));if(count($matches)>1)throw new ParserException('PRODUCT_UNIT_AMBIGUOUS','У площадки несколько одинаковых единиц фасовки. Уточните справочник.');$unit=$matches[0]??null;}
        if($unit&&($unit['dimension']!==$row['dimension']||(float)$unit['base_multiplier']!==(float)$row['base_multiplier']))throw new ParserException('PRODUCT_UNIT_CONFLICT','Размерность существующей единицы не соответствует фасовке.');
        if(!$unit){
            $canonical=$this->db->one('SELECT * FROM packaging_units WHERE symbol=?',[$row['symbol']]);
            if(!$canonical){
                $id=$this->db->insert('packaging_units',['code'=>'source-'.substr(hash('sha256',$row['symbol']),0,20),'name'=>$row['symbol'],'symbol'=>$row['symbol'],'dimension'=>$row['dimension'],'base_multiplier'=>$row['base_multiplier']]);
                $canonical=['id'=>$id];
            }
            $id=$this->db->insert('platform_packaging_units',['platform_id'=>$platform,'external_id'=>$key,'name'=>$row['symbol'],'symbol'=>$row['symbol'],'dimension'=>$row['dimension'],'base_multiplier'=>$row['base_multiplier'],'unit_id'=>(int)$canonical['id'],'confirmed'=>1]);
            $unit=$this->db->one('SELECT * FROM platform_packaging_units WHERE id=?',[$id]);
        }
        return $unit;
    }
    private function images(array $item,array $detail): int
    {
        $added=0;
        foreach($detail['images']??[]as $image){
            if(!empty($image['skip']))continue;
            $old=$this->db->one('SELECT x.photo_id,f.* FROM inventory_image_sources x LEFT JOIN photos f ON f.id=x.photo_id WHERE x.source_id=? AND x.source_key=?',[$item['source_id'],$image['key']]);
            if($old&&$old['photo_id']!==null){
                if(!$old['enabled']||!$old['parser_managed']||$old['is_edit_locked'])continue;
                // Hash-bearing source keys are immutable; do not reset operator photo choices.
                if($old['photo_uid']!==$image['uid'])$this->db->run('UPDATE photos SET photo_uid=?,thumb_uid=NULL WHERE id=?',[$image['uid'],$old['photo_id']]);
                continue;
            }
            $photo=$this->db->value('SELECT id FROM photos WHERE product_id=? AND photo_uid=?',[$item['product_id'],$image['uid']]);
            if(!$photo){
                $position=(int)$this->db->value('SELECT COALESCE(MAX(position),-1)+1 FROM photos WHERE product_id=?',[$item['product_id']]);
                if($position>999)throw new ParserException('PRODUCT_IMAGE_LIMIT','Галерея превышает 1000 изображений. Ничего не обрезано автоматически.');
                $photo=$this->db->insert('photos',['product_id'=>(int)$item['product_id'],'position'=>$position,'photo_uid'=>$image['uid'],'alt'=>$detail['name']]);$added++;
            }
            $this->db->run('INSERT INTO inventory_image_sources(source_id,source_key,photo_id) VALUES(?,?,?) ON CONFLICT(source_id,source_key) DO UPDATE SET photo_id=excluded.photo_id',[$item['source_id'],$image['key'],(int)$photo]);
        }
        return $added;
    }
}
