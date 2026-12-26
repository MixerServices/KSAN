<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** Только учебные сведения. Не запускается на непустом каталоге и не делает сетевых запросов. */
final class Demo
{
    public function __construct(private Db $db){}
    public function seed(): array
    {
        if((int)$this->db->value('SELECT COUNT(*) FROM sellers')>0||(int)$this->db->value('SELECT COUNT(*) FROM products')>0||(int)$this->db->value('SELECT COUNT(*) FROM platforms')>0)throw new RuntimeException('DEMO_REQUIRES_EMPTY_DATABASE');
        $this->db->transaction(function(){
            $this->seedMedia();
            $this->db->run('UPDATE meta SET demo=1 WHERE id=1');
            $now=gmdate('Y-m-d H:i:s');
            $platforms=[['atlas','Атлас Demo',['атлас','атласе','atlas']],['spectrum','Спектр Demo',['спектр','спектре','spectrum']],['relay','Связь Demo',['связь','relay']]];
            foreach($platforms as $i=>[$code,$name,$aliases]){
                $pid=$this->db->insert('platforms',['creation_source'=>'demo','code'=>$code,'name'=>$name,'description'=>'Вымышленная площадка для проверки поиска Вексы. Здесь нет реальных магазинов и заказов.','logo_uid'=>'demo-'.$code.'.png','status'=>'published','created_at'=>$now,'updated_at'=>$now]);
                foreach(array_merge($aliases,[Text::key($name)])as $a)$this->db->insert('platform_aliases',['platform_id'=>$pid,'alias'=>$a]);
                $this->db->insert('platform_endpoints',['check_enabled'=>0,'platform_id'=>$pid,'label'=>$name.' · основной сайт','url'=>'https://'.$code.'.example','channel'=>'web','build_seller'=>1,'build_offer'=>1,'show_platform'=>1,'priority'=>100,'status'=>'published','verified_at'=>null]);
                $this->db->insert('platform_endpoints',['check_enabled'=>0,'platform_id'=>$pid,'label'=>$name.' · канал площадки','url'=>'https://messages.example/'.$code,'channel'=>'messenger','build_seller'=>0,'build_offer'=>0,'show_platform'=>1,'priority'=>10,'status'=>'published']);
                if($i===0)$this->db->insert('platform_endpoints',['check_enabled'=>0,'platform_id'=>$pid,'label'=>'Атлас Demo · Tor (учебный адрес)','url'=>'http://'.str_repeat('a',56).'.onion','channel'=>'tor','build_seller'=>1,'build_offer'=>1,'show_platform'=>1,'priority'=>50,'status'=>'published']);
            }
            $this->db->insert('countries',['code'=>'RU','name'=>'Россия — учебное правило доставки']);
            $cities=[['Евпатория',['евпатория','евпатории']],['Тобольск',['тобольск','тобольске','тобольска']],['Шахты',['шахты','шахтах']]];
            $cityIds=[];$districtIds=[];$map=[];$districtMap=[];
            foreach($cities as $n=>[$name,$aliases]){
                // Координаты не выдумываются. Эти записи проверяют имена и привязки, а не маршруты.
                $cid=$this->db->insert('cities',['country_code'=>'RU','region'=>'Учебный справочник','name'=>$name]);$cityIds[]=$cid;
                foreach($aliases as $a)$this->db->insert('city_aliases',['city_id'=>$cid,'alias'=>$a]);
                foreach([['Центр',['центр','центре']],['Северный',['северный','северном']]]as $d=>[$dn,$da]){
                    $did=$this->db->insert('districts',['city_id'=>$cid,'name'=>$dn]);$districtIds[$cid][$d]=$did;
                    foreach($da as $a)$this->db->insert('district_aliases',['district_id'=>$did,'alias'=>$a]);
                }
                foreach([1,2]as $pid){
                    $mid=$this->db->insert('platform_cities',['platform_id'=>$pid,'external_id'=>$pid===1?'CITY/A-'.($n+1):'000'.($n+71),'name'=>$name,'city_id'=>$cid,'confirmed'=>1]);$map[$pid][$cid]=$mid;
                    foreach($districtIds[$cid]as $d=>$did)$districtMap[$pid][$cid][$d]=$this->db->insert('platform_districts',['platform_city_id'=>$mid,'external_id'=>$pid===1?'area-'.$d:'D~'.(90+$d),'name'=>$d===0?'Центр':'Северный','district_id'=>$did,'confirmed'=>1]);
                }
            }
            $items=[
                ['Холодильник','Холодильник Nord', 'бытовая техника холодильники',65000,1,8,3599000,'in_stock'],
                ['Утюг','Утюг Steam','бытовая техника утюги',1400,1,25,329900,'in_stock'],
                ['Носки','Носки хлопковые','одежда носки',80,3,150,45000,'in_stock'],
                ['Карандаш','Карандаши графитные','канцелярия карандаши',100,12,240,18000,'in_stock'],
                ['Автомобиль','Автомобиль City','транспорт автомобили',1280000,1,2,149000000,'preorder'],
                ['Велосипед','Велосипед Trail','спорт велосипеды',13000,1,10,2450000,'in_stock'],
                ['Куртка','Куртка демисезонная','одежда куртки',750,1,30,650000,'in_stock'],
                ['Курс','Онлайн-курс рисунка','образование онлайн курсы',null,1,null,199000,'online'],
                ['Растение','Растение в горшке','сад растения',1200,1,15,120000,'in_stock'],
                ['Колбаса','Колбаса Demo','продукты колбаса',300,1,18,17900,'in_stock'],
            ];
            $aliases=['холодильник'=>'холодильник','холодильники'=>'холодильник','холодильниками'=>'холодильник','утюг'=>'утюг','утюги'=>'утюг','носки'=>'носк','карандаш'=>'карандаш','карандаши'=>'карандаш','автомобиль'=>'автомобил','автомобили'=>'автомобил','велосипед'=>'велосипед','велосипеды'=>'велосипед','куртка'=>'куртк','куртки'=>'куртк','курс'=>'курс','онлайн-курс'=>'курс','растение'=>'растени','растения'=>'растени','колбаса'=>'колбас','колбасу'=>'колбас','колбасы'=>'колбас','бытовая техника'=>'бытовая техника','бытовой техникой'=>'бытовая техника'];
            foreach($aliases as $phrase=>$terms)$this->db->insert('search_aliases',compact('phrase','terms'));
            $names=['Север Тест','Лист Тест','Компас Тест','Ручей Тест','Вектор Тест','Сфера Тест','Точка Тест','Радуга Тест','Лад Тест','Парус Тест'];
            foreach($names as $i=>$name){
                $sid=$this->db->insert('sellers',['creation_source'=>'demo','canonical_name'=>$name,'status'=>'published','merge_origin'=>'import','created_at'=>$now]);$cards=[];
                foreach([1,2]as $pid){
                    $card=$this->db->insert('seller_cards',['creation_source'=>'demo','seller_id'=>$sid,'platform_id'=>$pid,'external_id'=>'seller-'.$sid,
                        'name'=>$name.($pid===2?' · витрина':''),'description'=>'Учебный продавец '.$name.'. Ассортимент для теста: техника, одежда, канцтовары и транспорт. '.($pid===1?'Описание основного каталога.':'Отдельная витрина с собственными условиями и фотографиями.'),
                        'categories_text'=>'бытовая техника одежда транспорт канцелярия','seller_path'=>'/seller/'.$sid,'status'=>'published','identity_key'=>'demo-seller-'.$sid,'identity_verified'=>1,'created_at'=>$now]);
                    $cards[$pid]=$card;
                    for($ph=0;$ph<2;$ph++)$this->db->insert('photos',['card_id'=>$card,'position'=>$ph,'photo_uid'=>'demo-seller-'.$pid.'.png','alt'=>'Учебная иллюстрация продавца '.$name]);
                    for($rev=0;$rev<6;$rev++){
                        $rating=[5,4,5,3,5,2][($rev+$i+$pid)%6];$at=gmdate('Y-m-d H:i:s',time()-(($rev*37+$i*3+$pid)%460)*86400);
                        $this->db->insert('seller_reviews',['card_id'=>$card,'external_id'=>'seller-'.$sid.'-'.$pid.'-r'.$rev,'author'=>'Тестовый автор '.$sid.'-'.$pid.'-'.$rev,
                            'rating'=>$rating,'summary'=>'Опыт заказа №'.$sid.'-'.$pid.'-'.$rev,
                            'body'=>'Это вымышленный отзыв о '.$name.' на площадке '.$pid.'. Заказ '.($rev+1).' проверяет отдельный источник отзывов и дату публикации.',
                            'positive'=>['Ответили на вопрос о комплектации.','Упаковка без повреждений.','Документы выдали вместе с заказом.'][$rev%3],
                            'negative'=>$rating<=3?['Доставка сдвинулась на один день.','Для возврата потребовалось повторное обращение.','Ответ поддержки пришёл не сразу.'][$rev%3]:'Существенных замечаний в этом учебном отзыве нет.',
                            'recommended'=>$rating>=4?1:0,'status'=>'published','created_at'=>$rev===5?null:$at,'updated_at'=>$at,'imported_at'=>$now]);
                    }
                }
                $this->db->insert('seller_contacts',['seller_id'=>$sid,'card_id'=>$cards[1],'platform_id'=>1,'kind'=>'email','label'=>'Учебная почта продавца','value'=>'seller'.$sid.'@example.test','status'=>'published']);
                foreach($items as $j=>[$short,$title,$category,$weight,$pack,$qty,$price,$available]){
                    $product=$this->db->insert('products',['creation_source'=>'demo','external_key'=>'demo-p-'.$sid.'-'.$j,'name'=>$title.' D'.$sid,'description'=>'Учебный товар '.$short.' модели D'.$sid.'. Не является реальным предложением.','category'=>$category,'weight_grams'=>$weight,'pack_quantity'=>$pack,'unit'=>'шт','status'=>'published','created_at'=>$now]);
                    $this->db->insert('photos',['product_id'=>$product,'position'=>0,'photo_uid'=>'demo-product-'.$j.'.png','alt'=>'Учебная иллюстрация: '.$short]);
                    $offers=[];
                    $variant=$this->db->insert('product_variants',['creation_source'=>'demo','product_id'=>$product,'sku'=>'base-'.$product,
                        'name'=>$j===9?'Упаковка 300 г':'Стандартная комплектация','weight_grams'=>$weight,'pack_quantity'=>$pack,'unit'=>'шт','status'=>'published','created_at'=>$now]);
                    // На второй площадке лишь пять из десяти товаров. Наличие на остальных не домысливается.
                    foreach($j<5?[1,2]:[1]as $pid){
                        $offer=$this->db->insert('offers',['creation_source'=>'demo','card_id'=>$cards[$pid],'product_id'=>$product,'variant_id'=>$variant,'external_id'=>'offer-'.$sid.'-'.$j,
                            'title'=>$title.' D'.$sid,'description'=>'Учебное предложение '.$name.' на '.($pid===1?'Атласе':'Спектре').'. Комплектация '.($j+1).', условия доступны в карточке.',
                            'offer_path'=>'/ace/catalog/'.$sid.'/'.($j+1),'price_minor'=>$price+$i*1700+($pid-1)*900,'currency'=>'RUB','availability'=>$available,'stock_quantity'=>$qty,'pack_quantity'=>$pack,'weight_grams'=>$weight,'unit'=>'шт','status'=>'published','checked_at'=>$now,'created_at'=>$now]);$offers[$pid]=$offer;
                        $this->db->insert('photos',['offer_id'=>$offer,'position'=>0,'photo_uid'=>'demo-product-'.$j.'.png','alt'=>$short.' — учебное фото площадки '.$pid]);
                        if($j===7){$this->db->insert('offer_coverage',['offer_id'=>$offer,'scope'=>'online','allowed'=>1,'fulfillment'=>'online','availability'=>'online','checked_at'=>$now]);}
                        elseif($sid%3===0){$this->db->insert('offer_coverage',['offer_id'=>$offer,'scope'=>'country','country_code'=>'RU','allowed'=>1,'fulfillment'=>'delivery','availability'=>$available,'stock_quantity'=>$qty,'checked_at'=>$now]);}
                        else{
                            $city=$cityIds[($i+($pid===2?1:0))%3];$center=$sid%2===1;
                            $this->db->insert('offer_coverage',['offer_id'=>$offer,'scope'=>$center?'district':'city','platform_city_id'=>$map[$pid][$city],
                                'platform_district_id'=>$center?$districtMap[$pid][$city][0]:null,'allowed'=>1,'fulfillment'=>$sid%2===0?'delivery':'pickup','availability'=>$available,'stock_quantity'=>$qty,'checked_at'=>$now]);
                        }
                    }
                    if($j===9){
                        // Один и тот же вес в разных районах имеет свои покрытия и цену. Другие площадки не наследуют наличие.
                        foreach([500=>27900,1000=>49900] as $grams=>$variantPrice){
                            $vid=$this->db->insert('product_variants',['creation_source'=>'demo','product_id'=>$product,'sku'=>'weight-'.$grams,
                                'name'=>'Упаковка '.($grams===1000?'1 кг':$grams.' г'),'weight_grams'=>$grams,'pack_quantity'=>1,'unit'=>'шт','status'=>'published','created_at'=>$now]);
                            $oid=$this->db->insert('offers',['creation_source'=>'demo','card_id'=>$cards[1],'product_id'=>$product,'variant_id'=>$vid,
                                'external_id'=>'variant-'.$sid.'-'.$grams,'title'=>$title.' D'.$sid,'description'=>'Учебная колбаса. Отдельный вес, цена и территория продажи.',
                                'offer_path'=>'/catalog/'.$product.'/weight/'.$grams,'price_minor'=>$variantPrice,'currency'=>'RUB',
                                'availability'=>'in_stock','stock_quantity'=>20,'pack_quantity'=>1,'weight_grams'=>$grams,'unit'=>'шт','status'=>'published','checked_at'=>$now,'created_at'=>$now]);
                            if($grams===500){
                                foreach([0,1] as $area)$this->db->insert('offer_coverage',['offer_id'=>$oid,'scope'=>'district',
                                    'platform_city_id'=>$map[1][$cityIds[1]],'platform_district_id'=>$districtMap[1][$cityIds[1]][$area],
                                    'allowed'=>1,'fulfillment'=>'pickup','availability'=>'in_stock','stock_quantity'=>20,'price_minor'=>27900+$area*1000,'checked_at'=>$now]);
                                $this->db->insert('offer_coverage',['offer_id'=>$oid,'scope'=>'city','platform_city_id'=>$map[1][$cityIds[2]],
                                    'allowed'=>1,'fulfillment'=>'delivery','availability'=>'in_stock','stock_quantity'=>30,'price_minor'=>25900,'checked_at'=>$now]);
                            }else{$this->db->insert('offer_coverage',['offer_id'=>$oid,'scope'=>'city','platform_city_id'=>$map[1][$cityIds[0]],
                                'allowed'=>1,'fulfillment'=>'pickup','availability'=>'in_stock','stock_quantity'=>10,'checked_at'=>$now]);}
                        }
                    }
                    for($rev=0;$rev<5;$rev++){
                        $pid=isset($offers[2])&&$rev>=3?2:1;$rating=[5,4,5,2,4][($rev+$i+$j)%5];
                        $at=gmdate('Y-m-d H:i:s',time()-($rev*65+$i+$j)*86400);
                        $this->db->insert('product_reviews',['product_id'=>$product,'offer_id'=>$offers[$pid],'platform_id'=>$pid,'external_id'=>'demo-r-'.$sid.'-'.$j.'-'.$rev,
                            'author'=>'Покупатель-тест '.$sid.'-'.$j.'-'.$rev,'rating'=>$rating,'summary'=>$short.' D'.$sid.': сценарий '.($rev+1),
                            'body'=>'Вымышленный отзыв №'.$sid.'-'.$j.'-'.$rev.' о товаре «'.$title.' D'.$sid.'». Проверяется отличие оценки товара от репутации продавца.',
                            'positive'=>['Комплектация соответствует учебному описанию.','Для моего тестового сценария подошло.','Характеристики читаются в карточке.'][$rev%3],
                            'negative'=>$rating<=2?'В этом сценарии не подошёл размер или набор функций.':'Критичных замечаний не указано.',
                            'status'=>'published','created_at'=>$rev===4?null:$at,'updated_at'=>$at,'imported_at'=>$now]);
                    }
                }
            }
        });
        foreach(['евпатория'=>['yevpatoria','evpatoria'],'тобольск'=>['tobolsk'],'шахты'=>['shakhty']] as $ru=>$aliases){
            $city=$this->db->value('SELECT city_id FROM city_aliases WHERE alias=?',[$ru]);
            if($city)foreach($aliases as $alias)$this->db->run('INSERT OR IGNORE INTO city_aliases(city_id,alias) VALUES(?,?)',[$city,$alias]);
        }
        foreach(['refrigerator'=>'холодильник|холодильники','fridge'=>'холодильник|холодильники','iron'=>'утюг|утюги','socks'=>'носки','pencil'=>'карандаш','sausage'=>'колбаса'] as $phrase=>$terms)$this->db->run('INSERT OR IGNORE INTO search_aliases(phrase,terms) VALUES(?,?)',[$phrase,$terms]);
        Schema::upgrade($this->db);
        // В демо справочники заполнены: названия площадок могут отличаться от канонических.
        foreach($this->db->all('SELECT * FROM categories')as $category)foreach([1,2]as $platform){
            $this->db->run('INSERT OR IGNORE INTO platform_categories(platform_id,external_id,name,category_id,confirmed) VALUES(?,?,?,?,1)',[$platform,'demo-category-'.$category['id'],($platform===1?'Каталог: ':'Раздел: ').$category['name'],$category['id']]);
            $mapped=$this->db->value('SELECT id FROM platform_categories WHERE platform_id=? AND external_id=?',[$platform,'demo-category-'.$category['id']]);
            $this->db->run('INSERT OR IGNORE INTO offer_platform_categories(offer_id,platform_category_id) SELECT o.id,? FROM offers o JOIN seller_cards c ON c.id=o.card_id JOIN product_categories pc ON pc.product_id=o.product_id WHERE c.platform_id=? AND pc.category_id=?',[$mapped,$platform,$category['id']]);
        }
        (new Indexer($this->db))->refresh(true);
        $counts=[];foreach(['sellers','seller_cards','products','product_variants','offers','seller_reviews','product_reviews','platforms']as $t)$counts[$t]=(int)$this->db->value('SELECT COUNT(*) FROM '.$t);
        return $counts;
    }
    /** Копируем только поставляемые PNG; ни один учебный URL не скачивается. */
    private function seedMedia(): void
    {
        $root=function_exists('config')?config('ksan.media_path'):storage_path('app/private/ksan/media');
        if(!is_dir($root)&&!mkdir($root,0700,true)&&!is_dir($root))throw new \RuntimeException('MEDIA_DIRECTORY');
        foreach(glob(resource_path('ksan/demo-media/*.png'))?:[] as $file){
            $uid=basename($file);$dest=$root.'/'.$uid;$hash=hash_file('sha256',$file);
            if(is_file($dest)&&hash_file('sha256',$dest)!==$hash)throw new \RuntimeException('DEMO_MEDIA_CONFLICT');
            if(!is_file($dest)&&!copy($file,$dest))throw new \RuntimeException('MEDIA_WRITE');
            @chmod($dest,0640);[$w,$h]=getimagesize($file);
            $this->db->run('INSERT OR IGNORE INTO media_assets(uid,mime,bytes,width,height,sha256,created_at,display_name) VALUES(?,?,?,?,?,?,?,?)',[$uid,'image/png',filesize($file),$w,$h,$hash,gmdate('Y-m-d H:i:s'),pathinfo($uid,PATHINFO_FILENAME)]);
        }
    }

}
