<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\{Db,Text};

/** Durable fan-out. All mutations are called under SyncStore's transaction and fencing token. */
final class InventoryStore
{
    public const KINDS=['product_store','product_page','product_detail','product_stock','product_commit'];
    public function __construct(private Db $db){}
    public function seed(SyncStore $tasks,int $run,int $platform,?string $store=null,bool $strict=true): void
    {
        $filter=$store!==null?' AND c.external_id=?':'';$args=[$platform];if($store!==null)$args[]=InventoryValues::id($store);
        $cards=$this->db->all("SELECT c.id,c.external_id FROM seller_cards c JOIN sellers s ON s.id=c.seller_id WHERE c.platform_id=? AND c.is_edit_locked=0 AND s.is_edit_locked=0 AND c.external_id<>'' AND c.external_id NOT GLOB '*[^0-9]*' AND length(c.external_id)<=18".$filter.' ORDER BY c.id',$args);
        if($strict&&$store!==null&&!$cards)throw new ParserException('PRODUCT_STORE_MISSING','Магазин не найден в базе этой площадки либо заблокирован для изменений.');
        foreach($cards as $card){
            $this->db->run('INSERT OR IGNORE INTO inventory_scans(run_id,platform_id,card_id,store_external_id,started_at) VALUES(?,?,?,?,?)',[$run,$platform,$card['id'],$card['external_id'],gmdate('Y-m-d H:i:s')]);
            $scan=$this->db->one('SELECT * FROM inventory_scans WHERE run_id=? AND card_id=?',[$run,$card['id']]);
            $this->enqueue($tasks,$scan,'product_store',(int)$scan['id']);
        }
    }
    private function enqueue(SyncStore $tasks,array $scan,string $kind,int $target): void
    {
        $tasks->enqueue((int)$scan['run_id'],$kind,(string)$target);
        $id=$this->db->value('SELECT id FROM parser_sync_tasks WHERE run_id=? AND kind=? AND target=?',[$scan['run_id'],$kind,(string)$target]);
        if(!$id)throw new ParserException('CANCELLED','Синхронизация остановлена.');
        $this->db->run('INSERT OR IGNORE INTO inventory_scan_tasks(task_id,scan_id) VALUES(?,?)',[(int)$id,(int)$scan['id']]);
    }
    public function scanFor(array $task): array
    {
        $scan=$this->db->one('SELECT s.* FROM inventory_scans s JOIN inventory_scan_tasks x ON x.scan_id=s.id WHERE x.task_id=? AND s.run_id=?',[$task['id'],$task['run_id']]);
        if(!$scan)throw new ParserException('PRODUCT_TASK_CONTEXT','Задание не связано с магазином этой синхронизации.');
        return $scan;
    }
    public function target(array $task): array
    {
        $scan=$this->scanFor($task);$base=['scan_id'=>(int)$scan['id'],'store'=>$scan['store_external_id'],'query'=>[]];
        if(in_array($task['kind'],['product_store','product_commit'],true))return $base;
        if($task['kind']==='product_page'){
            $row=$this->db->one('SELECT * FROM inventory_pages WHERE id=? AND scan_id=?',[$task['target'],$scan['id']]);
            if(!$row)throw new ParserException('PRODUCT_TASK_CONTEXT','Страница категории не относится к магазину.');
            return array_replace($base,['category'=>$row['category_id'],'subcategory'=>$row['subcategory_id'],'page'=>(int)$row['page'],'query'=>['category'=>$row['category_id'],'subcategory'=>$row['subcategory_id'],'page'=>(string)$row['page']]]);
        }
        if($task['kind']==='product_detail')$row=$this->db->one('SELECT * FROM inventory_products WHERE id=? AND scan_id=?',[$task['target'],$scan['id']]);
        else $row=$this->db->one('SELECT p.*,c.city_external_id FROM inventory_stock_pages c JOIN inventory_products p ON p.id=c.scan_product_id WHERE c.id=? AND p.scan_id=?',[$task['target'],$scan['id']]);
        if(!$row)throw new ParserException('PRODUCT_TASK_CONTEXT','Товар не относится к магазину.');
        return array_replace($base,['product'=>$row['external_id'],'source_id'=>(int)$row['source_id'],'thumbnail'=>$row['thumbnail_path'],'city'=>$row['city_external_id']??null,'query'=>isset($row['city_external_id'])?['city'=>$row['city_external_id']]:[]]);
    }
    /** Stable across campaigns/cancellation: an old worker and a new scan cannot read one resource together. */
    public function lockKey(array $task): string
    {
        $t=$this->target($task);
        if($task['kind']==='product_store')return 'descriptions-'.$t['store'];
        $parts=match($task['kind']){
            'product_page'=>['listing',$t['store'],$t['category'],$t['subcategory'],$t['page']],
            'product_detail'=>['detail',$t['product']], 'product_stock'=>['stock',$t['product'],$t['city']],
            'product_commit'=>['commit',$t['store']],default=>['store',$t['store']],
        };
        return 'inventory-'.substr(Text::hash($parts),0,48);
    }
    public function cachedImage(int $source,string $path,string $product): ?array
    {
        $image=InventoryValues::image($path,$product);
        $row=$this->db->one('SELECT f.photo_uid,f.enabled,f.parser_managed,f.is_edit_locked,m.enabled AS media_enabled,m.deleted_at,m.moderation_status FROM inventory_image_sources x LEFT JOIN photos f ON f.id=x.photo_id LEFT JOIN media_assets m ON m.uid=f.photo_uid WHERE x.source_id=? AND x.source_key=?',[$source,$image['key']]);
        if(!$row||!$row['photo_uid'])return null;
        if(!$row['enabled']||!$row['parser_managed']||$row['is_edit_locked']||!$row['media_enabled']||$row['deleted_at']!==null||$row['moderation_status']!=='published')return $image+['skip'=>true];
        return $image+['uid'=>$row['photo_uid']];
    }
    public function record(array $task,array $result,SyncStore $tasks): void
    {
        $scan=$this->scanFor($task);
        if($scan['status']!=='staging')throw new ParserException('PRODUCT_SCAN_CLOSED','Снимок магазина уже закрыт.');
        $data=$result['product_data']??[];
        if($task['kind']==='product_commit'){
            (new InventoryPublisher($this->db))->publish($scan);return;
        }
        if(!is_array($data)||($data['ready']??false)!==true)throw new ParserException('PRODUCT_DATA','Нельзя записать неподтверждённую товарную страницу.');
        match($task['kind']){
            'product_store'=>$this->store($scan,$data,$tasks),
            'product_page'=>$this->page($scan,$task,$data,$tasks),
            'product_detail'=>$this->detail($scan,$task,$data,$tasks),
            'product_stock'=>$this->stock($scan,$task,$data),
            default=>throw new ParserException('PRODUCT_STAGE','Неизвестный этап товарного сборщика.'),
        };
    }
    private function category(int $platform,string $category,string $subcategory): int
    {
        InventoryValues::id($category);InventoryValues::id($subcategory);
        $rows=$this->db->all('SELECT id FROM platform_categories WHERE platform_id=? AND external_category_id=? AND external_subcategory_id=?',[$platform,$category,$subcategory]);
        if(count($rows)!==1)throw new ParserException('PRODUCT_CATEGORY_MISSING','Категория/подкатегория отсутствует или неоднозначна. Сначала синхронизируйте наименования товаров.');
        return (int)$rows[0]['id'];
    }
    private function store(array $scan,array $data,SyncStore $tasks): void
    {
        if(!empty($data['missing'])){$this->db->run('UPDATE inventory_scans SET store_missing=1 WHERE id=?',[$scan['id']]);return;}
        $categories=$data['categories']??null;
        if(!is_array($categories)||count($categories)>20000||(!$categories&&empty($data['empty'])))throw new ParserException('PRODUCT_STORE_STRUCTURE','Не подтверждены категории или пустой каталог магазина.');
        foreach($categories as $pair){
            $c=InventoryValues::id($pair['category_id']??null);$s=InventoryValues::id($pair['subcategory_id']??null);$this->category((int)$scan['platform_id'],$c,$s);
            $this->pageTask($tasks,$scan,$c,$s,1);
        }
    }
    private function pageTask(SyncStore $tasks,array $scan,string $c,string $s,int $page): void
    {
        $this->db->run('INSERT OR IGNORE INTO inventory_pages(scan_id,category_id,subcategory_id,page) VALUES(?,?,?,?)',[$scan['id'],$c,$s,$page]);
        $id=(int)$this->db->value('SELECT id FROM inventory_pages WHERE scan_id=? AND category_id=? AND subcategory_id=? AND page=?',[$scan['id'],$c,$s,$page]);
        $this->enqueue($tasks,$scan,'product_page',$id);
    }
    private function page(array $scan,array $task,array $data,SyncStore $tasks): void
    {
        if(!empty($data['missing']))throw new ParserException('PRODUCT_STORE_CHANGED','Магазин исчез во время обхода. Частичный снимок не применяется.');
        $target=$this->target($task);$rows=$data['rows']??null;$last=$data['last_page']??null;
        if(!is_array($rows)||count($rows)>20000||!is_int($last)||$last<$target['page']||$last>10000||(!$rows&&empty($data['empty'])))throw new ParserException('PRODUCT_PAGE_DATA','Неполная страница товаров.');
        if(!$rows&&$target['page']>1)throw new ParserException('PRODUCT_PAGINATION_CHANGED','Ранее найденная страница стала пустой. Повторите снимок магазина.');
        $cat=$this->category((int)$scan['platform_id'],$target['category'],$target['subcategory']);
        $ids=[];foreach($rows as $row)$ids[]=InventoryValues::id($row['external_id']??null);$ids=array_values(array_unique($ids));sort($ids,SORT_STRING);
        if($ids){
            $hash=Text::hash($ids);
            if($this->db->value('SELECT id FROM inventory_pages WHERE scan_id=? AND category_id=? AND subcategory_id=? AND fingerprint=? AND id<>?',[$scan['id'],$target['category'],$target['subcategory'],$hash,$task['target']]))throw new ParserException('PRODUCT_PAGE_REPEAT','Другой номер страницы вернул тот же набор товаров.');
            $this->db->run('UPDATE inventory_pages SET fingerprint=? WHERE id=?',[$hash,$task['target']]);
        }
        foreach($rows as $row){
            $external=InventoryValues::id($row['external_id']);$source=$this->db->one('SELECT * FROM platform_products WHERE platform_id=? AND external_id=?',[$scan['platform_id'],$external]);
            if($source&&(int)$source['card_id']!==(int)$scan['card_id'])throw new ParserException('PRODUCT_OWNER_CONFLICT','Один внешний товар обнаружен у разных магазинов. Автоматическое переприсвоение запрещено.');
            if(!$source){
                $now=gmdate('Y-m-d H:i:s');$product=$this->db->insert('products',['external_key'=>'bumerang:'.$scan['platform_id'].':'.$external,'name'=>'Товар #'.$external,'creation_source'=>'system','status'=>'pending','created_at'=>$now,'updated_at'=>$now]);
                $sourceId=$this->db->insert('platform_products',['platform_id'=>(int)$scan['platform_id'],'card_id'=>(int)$scan['card_id'],'external_id'=>$external,'product_id'=>$product]);
                $source=$this->db->one('SELECT * FROM platform_products WHERE id=?',[$sourceId]);
            }
            $thumbnail=(string)($row['image_path']??'');if($thumbnail!=='')InventoryValues::image($thumbnail,$external);
            $this->db->run('INSERT OR IGNORE INTO inventory_products(scan_id,source_id,external_id,thumbnail_path) VALUES(?,?,?,?)',[$scan['id'],$source['id'],$external,$thumbnail]);
            $id=(int)$this->db->value('SELECT id FROM inventory_products WHERE scan_id=? AND external_id=?',[$scan['id'],$external]);
            if($thumbnail!=='')$this->db->run("UPDATE inventory_products SET thumbnail_path=? WHERE id=? AND thumbnail_path=''",[$thumbnail,$id]);
            $this->db->run('INSERT OR IGNORE INTO inventory_product_categories(scan_product_id,platform_category_id) VALUES(?,?)',[$id,$cat]);
            if(!$source['initialized'])$this->db->run('INSERT OR IGNORE INTO platform_product_categories(platform_product_id,platform_category_id) VALUES(?,?)',[$source['id'],$cat]);
            $this->enqueue($tasks,$scan,'product_detail',$id);
        }
        for($page=1;$page<=$last;$page++)$this->pageTask($tasks,$scan,$target['category'],$target['subcategory'],$page);
        if((int)$this->db->value('SELECT COUNT(*) FROM inventory_scan_tasks WHERE scan_id=?',[$scan['id']])>100000)throw new ParserException('PRODUCT_TASK_LIMIT','Снимок магазина превышает 100000 заданий. Неполные данные не публикуются.');
    }
    private function detail(array $scan,array $task,array $data,SyncStore $tasks): void
    {
        $target=$this->target($task);
        if(!empty($data['missing'])){$this->db->run('UPDATE inventory_products SET detail_json=? WHERE id=?',[Text::json(['missing'=>true]),$task['target']]);return;}
        $name=InventoryValues::text($data['name']??null,1000);if($name==='')throw new ParserException('PRODUCT_TITLE','Нет названия товара.');
        $description=InventoryValues::description($data['description']??null);$cities=$data['cities']??null;$images=$data['local_images']??null;
        if(!is_array($cities)||count($cities)>20000||!is_array($images)||count($images)>1000)throw new ParserException('PRODUCT_DETAIL','Неполные города или фотографии товара.');
        foreach(array_unique($cities)as $city){
            InventoryValues::id($city);
            if(!$this->db->value('SELECT id FROM platform_cities WHERE platform_id=? AND external_id=?',[$scan['platform_id'],$city]))throw new ParserException('PRODUCT_CITY_MISSING','Город товара не найден в справочнике этой площадки. Сначала обновите города и районы.');
            $this->db->run('INSERT OR IGNORE INTO inventory_stock_pages(scan_product_id,city_external_id) VALUES(?,?)',[$task['target'],$city]);
            $id=(int)$this->db->value('SELECT id FROM inventory_stock_pages WHERE scan_product_id=? AND city_external_id=?',[$task['target'],$city]);
            $this->enqueue($tasks,$scan,'product_stock',$id);
        }
        if((int)$this->db->value('SELECT COUNT(*) FROM inventory_scan_tasks WHERE scan_id=?',[$scan['id']])>100000)throw new ParserException('PRODUCT_TASK_LIMIT','Снимок магазина превышает 100000 заданий. Неполные данные не публикуются.');
        $clean=[];
        foreach($images as $image){
            $source=InventoryValues::image($image['path']??'',$target['product']);
            if(!empty($image['skip'])){$clean[$source['key']]=$source+['skip'=>true];continue;}
            if(!is_string($image['uid']??null)||!$this->db->value('SELECT 1 FROM media_assets WHERE uid=? AND deleted_at IS NULL',[$image['uid']]))throw new ParserException('PRODUCT_IMAGE_MISSING','Локальное изображение товара отсутствует.');
            $clean[$source['key']]=$source+['uid'=>$image['uid']];
        }
        $this->db->run('UPDATE inventory_products SET detail_json=? WHERE id=?',[Text::json(['name'=>$name,'description'=>$description,'images'=>array_values($clean),'cities'=>array_values(array_unique($cities))]),$task['target']]);
    }
    private function stock(array $scan,array $task,array $data): void
    {
        if(!empty($data['missing']))throw new ParserException('PRODUCT_STOCK_CHANGED','Карточка товара исчезла после чтения её городов. Старый снимок сохранён.');
        $target=$this->target($task);$city=$this->db->one('SELECT * FROM platform_cities WHERE platform_id=? AND external_id=?',[$scan['platform_id'],$target['city']]);
        if(!$city)throw new ParserException('PRODUCT_CITY_MISSING','Город товара удалён из справочника.');
        $rows=$data['rows']??null;if(!is_array($rows)||count($rows)>20000||(!$rows&&empty($data['empty'])))throw new ParserException('PRODUCT_STOCK_STRUCTURE','Не подтверждены строки наличия либо явное сообщение «Ничего не найдено».');
        $districts=$this->db->all('SELECT * FROM platform_districts WHERE platform_city_id=?',[$city['id']]);$normalized=[];
        $deliveryRows=$this->db->all('SELECT * FROM platform_delivery_types WHERE platform_id=?',[$scan['platform_id']]);
        foreach($rows as $row){
            if(InventoryValues::placeKey(InventoryValues::text($row['city_name']??null))!==InventoryValues::placeKey($city['name']))throw new ParserException('PRODUCT_CITY_MISMATCH','В таблице показан другой город.');
            $district=InventoryValues::text($row['district_name']??null);$districtId=null;$districtExternal=null;
            if($district!==''){
                $matches=array_values(array_filter($districts,fn($r)=>InventoryValues::placeKey($r['name'])===InventoryValues::placeKey($district)));
                if(!$matches)$matches=array_values(array_filter($districts,fn($r)=>InventoryValues::districtKey($r['name'])===InventoryValues::districtKey($district)));
                if(count($matches)!==1)throw new ParserException('PRODUCT_DISTRICT_UNKNOWN','Район не найден однозначно в этом городе. Обновите районы; снимок магазина не применяется.');
                $districtId=(int)$matches[0]['id'];$districtExternal=$matches[0]['external_id'];
            }
            $package=InventoryValues::package(InventoryValues::text($row['package']??null));$price=InventoryValues::price(InventoryValues::text($row['price']??null));
            $note=InventoryValues::description($row['note']??'');if(strlen($note)>16000)throw new ParserException('PRODUCT_NOTE','Слишком длинное примечание позиции.');
            $type=InventoryValues::text($row['fulfillment']??null);
            $delivery=array_values(array_filter($deliveryRows,fn($d)=>in_array(Text::key($type),[Text::key($d['name']),Text::key($d['source_name'])],true)));
            if(count($delivery)!==1)throw new ParserException('PRODUCT_DELIVERY_REFERENCE','Тип получения не найден однозначно в справочнике площадки. Сначала синхронизируйте типы доставки.');
            $delivery=$delivery[0];$fulfillment=$delivery['fulfillment']??'unknown';
            $identity=Text::hash([$target['city'],$districtExternal,$package['quantity'],$package['symbol'],Text::key($type),Text::key($note)]);
            $clean=$package+['identity'=>$identity,'platform_city_id'=>(int)$city['id'],'city_external'=>$target['city'],'platform_district_id'=>$districtId,'district_external'=>$districtExternal,'city_name'=>$city['name'],'district_name'=>$district,'note'=>$note,'fulfillment'=>$fulfillment,'fulfillment_label'=>$type,'platform_delivery_type_id'=>(int)$delivery['id'],'price_minor'=>$price['minor'],'currency'=>$price['currency']];
            if(isset($normalized[$identity])&&$normalized[$identity]!==$clean)throw new ParserException('PRODUCT_STOCK_CONFLICT','Одинаковая позиция имеет противоречащие цены. Неполный снимок не применяется.');
            $normalized[$identity]=$clean;
        }
        $this->db->run('UPDATE inventory_stock_pages SET rows_json=?,checked_at=? WHERE id=?',[Text::json(array_values($normalized)),gmdate('Y-m-d H:i:s'),$task['target']]);
    }
    public function advance(SyncStore $tasks,int $run): void
    {
        foreach($this->db->all("SELECT s.* FROM inventory_scans s WHERE s.run_id=? AND s.status='staging' AND NOT EXISTS(SELECT 1 FROM inventory_scan_tasks x JOIN parser_sync_tasks t ON t.id=x.task_id WHERE x.scan_id=s.id AND t.status IN('pending','running'))",[$run])as $scan){
            $counts=array_column($this->db->all('SELECT t.status,COUNT(*) AS n FROM parser_sync_tasks t JOIN inventory_scan_tasks x ON x.task_id=t.id WHERE x.scan_id=? GROUP BY t.status',[$scan['id']]),'n','status');
            if(($counts['pending']??0)+($counts['running']??0)>0)continue;
            if(($counts['failed']??0)+($counts['cancelled']??0)>0){
                $error=$this->db->value("SELECT t.error_code FROM parser_sync_tasks t JOIN inventory_scan_tasks x ON x.task_id=t.id WHERE x.scan_id=? AND t.status IN('failed','cancelled') ORDER BY t.id LIMIT 1",[$scan['id']]);
                $this->db->run("UPDATE inventory_scans SET status='failed',error_code=?,completed_at=? WHERE id=?",[$error?:'PRODUCT_SCAN_FAILED',gmdate('Y-m-d H:i:s'),$scan['id']]);continue;
            }
            $this->enqueue($tasks,$scan,'product_commit',(int)$scan['id']);
        }
    }
}
