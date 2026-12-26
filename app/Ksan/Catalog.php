<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** Доступ только к опубликованному каталогу. Правила действуют одинаково для поиска, истории и ссылок. */
final class Catalog
{
    private array $statsMemo=[];
    private ?Promotions $promotions=null;
    public function preparePromotions(string $message,?string $userId=null): void { $this->promotions=new Promotions($this->db);$this->promotions->prepare($message,$userId); }
    public function promotionFingerprint(): string { return $this->promotions?->fingerprint()??Text::hash([]); }
    public function __construct(public readonly Db $db,private array $config,private ?Analytics $analytics=null,private ?FileCache $cache=null){}
    public function revision(): string
    {
        $m=$this->db->one('SELECT instance_id,revision FROM meta WHERE id=1');
        return $m['instance_id'].':'.$m['revision'].':'.gmdate('Y-m-d');
    }
    /** Небольшой словарь только по словам текущего сообщения, а не выгрузка всех городов в ИИ. */
    public function dictionary(string $message): array
    {
        $tokens=array_slice(Text::tokens($message),0,80);$phrases=[];
        for($i=0;$i<count($tokens);$i++)for($n=1;$n<=12 && $i+$n<=count($tokens);$n++)$phrases[]=implode(' ',array_slice($tokens,$i,$n));
        // Keep punctuation-bearing names such as «Мастерская | 2017» indexed too.
        $raw=array_slice(preg_split('/\s+/u',Text::key($message),-1,PREG_SPLIT_NO_EMPTY),0,80);
        $raw=array_map(fn($v)=>preg_replace('/^[\"\'«»“”.,?!()\[\]]+|[\"\'«»“”.,?!()\[\]]+$/u','',$v)??$v,$raw);
        $named=[];for($i=0;$i<count($raw);$i++)for($n=1;$n<=12&&$i+$n<=count($raw);$n++)$named[]=implode(' ',array_slice($raw,$i,$n));
        // Bounded parameter count: raw names take precedence, then tokenized matching.
        $phrases=array_slice(array_values(array_unique([...$named,...$phrases])),0,800);
        if(!$phrases)return ['platforms'=>[],'cities'=>[],'districts'=>[],'terms'=>[],'sellers'=>[]];
        $marks=Db::marks($phrases);
        $platforms=$this->db->all("SELECT DISTINCT p.id,p.code,p.name,a.alias FROM platform_aliases a JOIN platforms p ON p.id=a.platform_id WHERE a.alias IN($marks) AND p.status='published'",$phrases);
        $cities=[];
        $districts=[];
        $terms=$this->db->all("SELECT phrase,terms FROM search_aliases WHERE phrase IN($marks)",$phrases);
        $sellers=[];
        $exact=$this->db->all("SELECT DISTINCT c.seller_id,c.id AS card_id,c.name,c.canonical_name FROM seller_name_lookup n JOIN visible_cards c ON c.id=n.card_id WHERE n.name_key IN($marks) LIMIT 80",$phrases);
        foreach($exact as $row)$sellers[$row['seller_id']]=$row;
        $fts=Text::fts([implode(' ',array_slice($tokens,0,12))]);
        // Для определения названий проверяем словарные фразы через полнотекстовый индекс, не LIKE по всему каталогу.
        $nameParts=array_values(array_filter($tokens,fn($x)=>strlen($x)>1));
        if($nameParts){
            $q='title : ('.Text::fts($nameParts).')';
            $found=$this->db->all("SELECT c.seller_id,c.id AS card_id,c.name,c.canonical_name FROM search_fts f JOIN search_documents d ON d.id=f.rowid JOIN visible_cards c ON d.entity_id=c.id AND d.kind='card' WHERE search_fts MATCH ? ORDER BY bm25(search_fts,8,0.2) LIMIT 40",[$q]);
            foreach($found as $x){
                foreach([$x['name'],$x['canonical_name']]as $name){
                    if(in_array(implode(' ',Text::tokens($name)),$phrases,true)){$sellers[$x['seller_id']]=$x;break;}
                }
            }
        }
        $dictionary=(new SearchLexicon($this->db,$this->cache))->extend($message,['platforms'=>$platforms,'cities'=>$cities,'districts'=>$districts,'terms'=>$terms,'sellers'=>$this->uncoveredNames($message,array_values($sellers))],$this->revision());
        $dictionary=(new InventoryGeography($this->db,$this->cache))->extend($message,$dictionary,$this->revision());$dictionary['delivery_types']=(new DeliveryTypes($this->db))->dictionary($message);return $dictionary;
    }
    /** A shorter shop name inside a longer matched name is not a second shop.
     * A separate occurrence ("Север и Север Тест") still keeps both choices. */
    private function uncoveredNames(string $message,array $rows): array
    {
        $hay=Text::key($message);$spans=[];$seen=[];
        foreach($rows as $row)foreach(array_unique([$row['name'],$row['canonical_name']])as $name){
            $name=Text::key($name);if($name==='')continue;
            preg_match_all('/(?<![\p{L}\p{N}])'.preg_quote($name,'/').'(?![\p{L}\p{N}])/u',$hay,$matches,PREG_OFFSET_CAPTURE);
            foreach($matches[0]as [$text,$offset]){if(count($spans)>=400)return $rows;$spans[]=['id'=>(int)$row['seller_id'],'start'=>$offset,'end'=>$offset+strlen($text)];$seen[$row['seller_id']]=true;}
        }
        $keep=[];foreach($spans as $span){$covered=false;foreach($spans as $other){
            if($other['id']!==$span['id']&&$other['start']<=$span['start']&&$other['end']>=$span['end']&&($other['end']-$other['start'])>($span['end']-$span['start'])){$covered=true;break;}
        }if(!$covered)$keep[$span['id']]=true;}
        return array_values(array_filter($rows,fn($r)=>isset($keep[$r['seller_id']])||!isset($seen[$r['seller_id']])));
    }
    public function priority(array $card): float
    {
        if(($card['preferred_platform_id']??null)!==null&&(int)$card['preferred_platform_id']===(int)$card['platform_id'])return 2000;
        if(($card['manual_priority']??null)!==null)return 1000+(float)$card['manual_priority'];
        if(($card['platform_priority']??null)!==null)return (float)$card['platform_priority'];
        $p=$this->config['platform_priorities'][$card['platform_code']??'']??0;
        return (float)(is_array($p)?($p['priority']??0):$p);
    }
    public function sponsored(array $card): bool
    {
        if(($card['kind']??'')!=='platform')return false;
        if(!empty($card['platform_sponsored']))return true;
        $p=$this->config['platform_priorities'][$card['platform_code']??'']??[];
        return is_array($p)&&!empty($p['sponsored']);
    }
    private function platformPartner(array $row): bool
    {
        $card=['kind'=>'platform','id'=>(int)($row['platform_id']??$row['id']??0),
            'platform_id'=>(int)($row['platform_id']??$row['id']??0),
            'platform_code'=>$row['platform_code']??$row['code']??'',
            'platform_sponsored'=>$row['platform_sponsored']??$row['sponsored']??false];
        return $this->sponsored($card)||($this->promotions?->paid($card)??false);
    }
    public function visibleSeller(int $id): bool{return (bool)$this->db->value('SELECT 1 FROM visible_cards WHERE seller_id=? LIMIT 1',[$id]);}
    /** Канонический город не угадывается из чужого ID; неоднозначный справочник требует уточнения. */
    public function resolve(array $plan): array
    {
        $p=Plan::validate($plan);
        if($p['groups']){$p['groups']=array_map(fn($g)=>$this->resolve($g),$p['groups']);return $p;}
        $geo=new InventoryGeography($this->db,$this->cache);$p['_inventory_city_ids']=[];$p['_inventory_district_ids']=[];
        $platform=$p['platform'];$p['platform_id']=null;
        if($platform!==''){$key=Text::key($platform);$rows=$this->db->all("SELECT DISTINCT p.id FROM platforms p LEFT JOIN platform_aliases a ON a.platform_id=p.id WHERE p.status='published' AND (p.code=? OR a.alias=? OR ksan_fold(p.name)=?)",[$key,$key,$key]);if(count($rows)!==1)throw new RuntimeException('CLARIFY_PLATFORM');$p['platform_id']=(int)$rows[0]['id'];}
        if($p['city']===''&&$p['district']!==''){
            $ds=$geo->districts($p['district'],[],$p['platform_id']);$names=array_unique(array_map(fn($r)=>\App\Ksan\Parser\InventoryValues::placeKey($r['city_name']),$ds));
            if(count($names)===1)$p['city']=$ds[0]['city_name'];
        }
        $p['city_id']=null;$p['district_id']=null;$p['country_code']=null;$p['origin_lat']=null;$p['origin_lon']=null;
        if($p['city']!==''){
            $source=$geo->cities($p['city'],$p['platform_id']);if(!$geo->unambiguous($source))throw new RuntimeException('CLARIFY_CITY');
            $p['_inventory_city_ids']=array_map('intval',array_column($source,'id'));$p['city_id']=-$p['_inventory_city_ids'][0];$p['city']=$source[0]['name'];
            if($p['nearby'])throw new RuntimeException('NO_COORDINATES');
        }
        if($p['district']!==''){
            if($p['city_id']===null)throw new RuntimeException('CLARIFY_CITY');
            $source=$geo->districts($p['district'],$p['_inventory_city_ids'],$p['platform_id']);if(!$geo->unambiguous($source,true))throw new RuntimeException('CLARIFY_DISTRICT');
            $p['_inventory_district_ids']=array_map('intval',array_column($source,'id'));$p['district_id']=-$p['_inventory_district_ids'][0];$p['district']=$source[0]['name'];
        }
        $p['_delivery_type_ids']=$p['delivery_type']!==''?(new DeliveryTypes($this->db))->resolve($p['delivery_type'],$p['platform_id']):[];
        if($p['_delivery_type_ids'])$p['fulfillment']=''; // Exact source type has priority over a broad language guess.
        if($p['platform_id'])$p['platform']=$this->db->value('SELECT code FROM platforms WHERE id=?',[$p['platform_id']]);
        $p['seller_ids']=[];
        foreach($p['seller_names']as $name){
            $matched=$this->db->all('SELECT DISTINCT c.seller_id FROM seller_name_lookup n JOIN visible_cards c ON c.id=n.card_id WHERE n.name_key=?',[Text::key($name)]);
            $ids=array_column($matched,'seller_id');
            if(!$ids){$d=$this->dictionary($name);$ids=array_unique(array_column($d['sellers'],'seller_id'));}
            if(!$ids||count($ids)>20)throw new RuntimeException('CLARIFY_SELLER');
            foreach($ids as $id)$p['seller_ids'][]=(int)$id;
        }
        $p['seller_ids']=array_values(array_unique($p['seller_ids']));
        if(count($p['seller_names'])>1&&count($p['seller_ids'])<2)throw new RuntimeException('SAME_SELLER');
        return $p;
    }
    /** WHERE применяется до LIMIT, включая географию, блокировки площадок и количество. */
    public function search(array $p): array
    {
        if(!empty($p['groups']))return $this->sectionSearch($p);
        if($p['target']==='platforms')return $this->platformSearch($p);
        $take=$this->resultLimit($p);
        $b=[];$where=[];
        if($p['platform_id']){$where[]='v.platform_id=:platform';$b['platform']=$p['platform_id'];}
        if($p['seller_ids']){
            $slots=[];foreach($p['seller_ids']as $i=>$id){$slots[]=':seller'.$i;$b['seller'.$i]=$id;}
            $where[]='v.seller_id IN('.implode(',',$slots).')';
        }
        $offers=$p['target']==='offers'||$p['require_product']||$p['city_id']!==null;
        $kind=$offers?'offer':'card';$view=$offers?'visible_offers':'visible_cards';
        // Вопрос о ранее показанном результате заново проверяет его доступность и условия.
        if(!empty($p['focus_refs'])){
            $ids=[];
            foreach($p['focus_refs']as $ref)if(preg_match('/^(offer|seller):([1-9]\d*)$/D',$ref,$m)){
                if(($p['target']==='sellers'&&$m[1]==='seller')||($p['target']==='offers'&&$m[1]==='offer'))$ids[]=(int)$m[2];
            }
            if(!$ids)return ['cards'=>[],'notices'=>[],'plan'=>$p];
            $slots=[];foreach($ids as $i=>$id){$slots[]=':focus'.$i;$b['focus'.$i]=$id;}
            $where[]=($p['target']==='sellers'?'v.seller_id':'v.id').' IN('.implode(',',$slots).')';
        }
        // Исключения применяются до LIMIT и до группировки. Альтернативы той же модели у
        // того же продавца не возникают повторно под новым ID предложения.
        $excludeS=[];$excludeO=[];
        foreach($p['exclude_refs']??[]as $ref)if(preg_match('/^(seller|offer):([1-9]\d{0,17})$/D',$ref,$m)){
            if($m[1]==='seller')$excludeS[]=(int)$m[2];else $excludeO[]=(int)$m[2];
        }
        if($p['target']==='sellers'&&$excludeS)$where[]='v.seller_id NOT IN('.implode(',',$excludeS).')';
        if($p['target']==='offers'&&$excludeO)$where[]='NOT EXISTS(SELECT 1 FROM offers eo JOIN seller_cards ec ON ec.id=eo.card_id WHERE eo.id IN('.implode(',',$excludeO).') AND ec.seller_id=v.seller_id AND eo.product_id=v.product_id AND COALESCE(eo.variant_id,0)=COALESCE(v.variant_id,0) AND (NOT EXISTS(SELECT 1 FROM inventory_positions ip WHERE ip.offer_id=v.id) OR eo.id=v.id))';
        $fts=Text::fts($p['terms']);$join='';$order='v.id';
        if($fts!==''){
            $join=" JOIN search_documents d ON d.entity_id=v.id AND d.kind='$kind' JOIN search_fts ON search_fts.rowid=d.id";
            $where[]='search_fts MATCH :match';$b['match']=$fts;$order='bm25(search_fts,6.0,1.0)';
        }
        if($offers){
            if($p['price_max_minor']!==null&&$p['city_id']===null){$where[]='v.price_minor<=:price AND v.currency=:currency';$b['price']=$p['price_max_minor'];$b['currency']=$p['currency'];}
            if($p['weight_max_grams']!==null){$where[]='COALESCE(v.variant_weight_grams,v.weight_grams,v.model_weight_grams)<=CAST(:weight AS REAL)';$b['weight']=$p['weight_max_grams'];}
            if(($p['weight_min_grams']??null)!==null){$where[]='COALESCE(v.variant_weight_grams,v.weight_grams,v.model_weight_grams)>=CAST(:weight_min AS REAL)';$b['weight_min']=$p['weight_min_grams'];}
            if(($p['pack_quantity']??null)!==null){$where[]='COALESCE(v.variant_pack_quantity,v.pack_quantity,v.model_pack_quantity)=CAST(:package_size AS REAL)';$b['package_size']=$p['pack_quantity'];}
            if($p['unit']!==''){$where[]='COALESCE(v.variant_unit,v.unit)=:unit';$b['unit']=\App\Ksan\Parser\InventoryValues::symbol($p['unit']);}
            if($p['city_id']!==null||$p['availability']!==''||$p['quantity']!==null||($p['fulfillment']!==''||$p['delivery_type']!=='')){
                $where[]=$this->coverageCondition($p,$b);
            }
        }
        $limit=max($take+1,min(2000,(int)($this->config['candidate_limit']??500)));
        $seed=(int)($p['seed']??1);$shuffle='((id * '.$seed.' + 12345) % 2147483647)';
        $rankProduct=$offers&&($p['target']==='offers'||($p['require_product']&&$p['sort']==='rating'));
        $ratingEntity=$rankProduct?'v.product_id':($offers?'v.card_id':'v.id');
        $ratingKind=$rankProduct?'product':'card';
        $quality="COALESCE((SELECT (COALESCE(rs.weighted_mean,rs.mean,4)*rs.count+40.0)/(rs.count+10.0) FROM rating_stats rs WHERE rs.kind='$ratingKind' AND rs.entity_id=$ratingEntity AND rs.platform_id=v.platform_id),4.0)";
        $sort=match($p['sort']){'random'=>$shuffle,'rating'=>'quality DESC,relevance,id','price'=>$offers?'(price_minor IS NULL),price_minor,id':'id',default=>'relevance,quality DESC,id'};
        $partition=$p['target']==='sellers'?'seller_id':'seller_id,product_id,COALESCE(variant_id,0),inventory_position_id';
        // Materialized CTE фиксирует bm25 до оконной группировки. Один продавец с тысячей
        // товаров больше не вытесняет все остальные магазины из окна кандидатов.
        $weights=[];$i=0;
        foreach($this->config['platform_priorities']??[]as $code=>$rule){$b['sourceCode'.$i]=$code;$b['sourceWeight'.$i]=is_array($rule)?(float)($rule['priority']??0):(float)$rule;$weights[]='WHEN v.platform_code=:sourceCode'.$i.' THEN :sourceWeight'.$i;$i++;}
        $fallback=$weights?'CASE '.implode(' ',$weights).' ELSE 0 END':'0';
        $priority="CASE WHEN v.preferred_platform_id=v.platform_id THEN 2000 WHEN v.manual_priority IS NOT NULL THEN 1000+v.manual_priority ELSE COALESCE(v.platform_priority,$fallback) END";
        $groupSort=match($p['sort']){'rating'=>'quality DESC,source_priority DESC,relevance,id','price'=>$sort,default=>'source_priority DESC,'.$sort};
        $raw="SELECT v.*,".($offers?"(SELECT ip.offer_id FROM inventory_positions ip WHERE ip.offer_id=v.id)":"NULL")." AS inventory_position_id,".($join!==''?$order:'0.0')." AS relevance,$quality AS quality,$priority AS source_priority FROM $view v$join".($where?' WHERE '.implode(' AND ',$where):'');
        $sql="WITH matched AS MATERIALIZED ($raw), unique_rows AS (SELECT matched.*,ROW_NUMBER() OVER(PARTITION BY $partition ORDER BY $groupSort) AS group_pos FROM matched) SELECT * FROM unique_rows WHERE group_pos=1 ORDER BY $sort LIMIT $limit";
        $rows=$this->db->all($sql,$b);
        $metricCards=array_map(fn($r)=>$p['target']==='sellers'?['kind'=>'seller','id'=>(int)$r['seller_id']]:['kind'=>'offer','product_id'=>(int)$r['product_id']],$rows);
        try{$metrics=$this->analytics?->batch($metricCards)??[];}catch(\Throwable){$metrics=[];}
        $this->preloadStats($rows,$offers);
        $groups=[];
        foreach($rows as $row){
            // Разные модели не склеиваются по похожему названию. product_id задаёт известное соответствие модели.
            $key=$p['target']==='sellers'?'s:'.$row['seller_id']:'o:'.$row['seller_id'].':'.$row['product_id'].':'.($row['variant_id']??'standard').':'.($row['inventory_position_id']??'shared');
            if(!isset($groups[$key]))$groups[$key]=[];$groups[$key][]=$row;
        }
        $candidates=[];
        foreach($groups as $rows){
            usort($rows,function($a,$b)use($p){
                if($p['sort']==='price'&&isset($a['price_minor'],$b['price_minor']))return $a['price_minor']<=>$b['price_minor'];
                if($p['sort']==='rating'){
                    $sa=$this->stats('card',(int)($a['card_id']??$a['id']),(int)$a['platform_id']);
                    $sb=$this->stats('card',(int)($b['card_id']??$b['id']),(int)$b['platform_id']);
                    return ($sb['weighted_mean']??$sb['mean']??0)<=>($sa['weighted_mean']??$sa['mean']??0);
                }
                return ($this->priority($b)<=>$this->priority($a))?:($a['relevance']<=>$b['relevance']);
            });
            $first=$rows[0];
            // Ранжируем лёгкие строки. Фото, все витрины и покрытия загружаем только
            // для итоговой страницы, а не для каждого из сотен кандидатов.
            $isSeller=$p['target']==='sellers';$id=(int)($isSeller?$first['seller_id']:$first['id']);
            $card=['ref'=>($isSeller?'seller:':'offer:').$id,'kind'=>$isSeller?'seller':'offer','id'=>$id,
                'seller_id'=>(int)$first['seller_id'],'platform_id'=>(int)$first['platform_id'],
                'category'=>$first['model_category']??'','categories_text'=>$first['categories_text']??'',
                'sponsored'=>$this->sponsored($first),'_primary_card'=>(int)($first['card_id']??$first['id'])];
            $card[$isSeller?'rating':'seller_rating']=$this->stats('card',$card['_primary_card'],(int)$first['platform_id']);
            if($offers){$card['product_id']=(int)$first['product_id'];$card['product_rating']=$this->stats('product',(int)$first['product_id'],(int)$first['platform_id']);}
            if(!$isSeller)$card['price_minor']=$first['price_minor'];
            // Превью отражает найденное локальное условие, а не противоречащий ему общий остаток.
            if($offers&&$p['target']==='offers'&&($p['city_id']!==null||$p['availability']!==''||$p['quantity']!==null||($p['fulfillment']!==''||$p['delivery_type']!==''))){
                $bindings=[];$sql=$this->coverageCondition($p,$bindings,true);$bindings['matched_offer_id']=(int)$first['id'];
                $local=$this->db->one($sql,$bindings);
                if($local){
                    $card['price_minor']=$local['effective_price'];$card['availability']=$local['effective_availability'];$card['stock_quantity']=$local['effective_stock'];
                    $card['checked_at']=$local['effective_checked'];$card['fresh']=$this->fresh($local['effective_checked']);
                    $card['matched_fulfillment']=$local['fulfillment'];$card['matched_scope']=$local['scope'];
                }
            }
            $card['matched_offer_ids']=$offers?array_map('intval',array_column($rows,'id')):[];
            if($p['target']==='sellers'&&$offers){$card['_match_plan']=array_replace($p,['exclude_refs'=>[],'focus_refs'=>[]]);$card['preview_limit']=max(1,min(50,(int)($p['preview_limit']??$this->config['seller_preview_size']??3)));}
            $entity=Analytics::entity($card);$card['_metrics']=$metrics[$entity[0].':'.$entity[1]]??['unique_views'=>null,'unique_clicks'=>null];
            $card['link_scope']=$p['city_id']!==null&&$p['district_id']===null?'city':'district';$card['matching_city']=$p['city']?:null;$card['matching_district']=$p['district']?:null;
            $card['alternatives']=array_map(fn($x)=>['ref'=>($p['target']==='sellers'?'seller:'.$x['seller_id']:'offer:'.$x['id']),'platform'=>$x['platform_name'],'platform_id'=>(int)$x['platform_id']],$rows);
            $stats=$card['seller_rating']??$card['rating']??[];
            $mean=(float)($stats['weighted_mean']??$stats['mean']??4);$n=(int)($stats['count']??0);
            $smoothed=($mean*$n+40)/($n+10);
            $bonus=$p['sort']==='relevance'&&$p['intent']!=='compare'?min(0.2,max(0,$this->priority($first)/500)):0;
            $allowPromo=$p['sort']==='relevance'&&$p['intent']!=='compare';
            if($this->promotions){if($allowPromo)$bonus+=$this->promotions->bonus($card);$card['sponsored']=!empty($card['sponsored'])||$this->promotions->paid($card);}
            $product=$card['product_rating']??[];
            $productMean=(float)($product['weighted_mean']??$product['mean']??4);$productN=(int)($product['count']??0);
            $productScore=($productMean*$productN+40)/($productN+10);
            $activity=log1p((int)($card['_metrics']['unique_views']??0))*(float)($this->config['rank_views_weight']??0.02)
                +log1p((int)($card['_metrics']['unique_clicks']??0))*(float)($this->config['rank_clicks_weight']??0.06);
            $card['_rating_score']=$rankProduct?$productScore:$smoothed;
            $card['_score']=$card['_rating_score']+($p['target']==='offers'?$smoothed*0.2:0)+min(0.5,$activity)+$bonus;
            // В случайной подборке предпочтения мягкие: качественный/популярный вариант
            // вероятнее, но не фиксируется в начале каждой страницы.
            $u=(hexdec(substr(hash('sha256',$seed.':'.$card['ref']),0,8))+1)/4294967297;
            $card['_random']=-log($u)/max(0.1,$card['_score']);
            $card['_price']=$card['price_minor']??$first['price_minor']??null;
            if($p['nearby'])$card['_distance']=$this->minimumDistance((int)$first['id'],$p);
            $candidates[]=$card;
        }
        usort($candidates,function($a,$b)use($p){
            if($p['sort']==='random')return ($a['_random']<=>$b['_random'])?:strcmp($a['ref'],$b['ref']);
            if($p['sort']==='rating')return ($b['_rating_score']<=>$a['_rating_score'])?:($b['_score']<=>$a['_score'])?:strcmp($a['ref'],$b['ref']);
            if($p['sort']==='price')return (($a['_price']??PHP_INT_MAX)<=>($b['_price']??PHP_INT_MAX))?:($b['_score']<=>$a['_score']);
            if($p['sort']==='distance')return ($a['_distance']??INF)<=>($b['_distance']??INF);
            return ($b['_score']<=>$a['_score'])?:strcmp($a['ref'],$b['ref']);
        });
        // Для прямого сравнения не отбрасываем второго продавца из-за рейтинга первого.
        if(!empty($p['diverse_sellers'])){
            $first=[];$rest=[];$seen=[];
            foreach($candidates as $c){$id=$c['seller_id']??$c['id'];if(isset($seen[$id]))$rest[]=$c;else{$first[]=$c;$seen[$id]=true;}}
            $candidates=array_merge($first,$rest);
        }
        $hasMore=count($candidates)>$take;$chosen=array_slice($candidates,0,$take);$candidates=[];
        foreach($chosen as $score){
            $card=$score['kind']==='seller'?$this->seller($score['id'],$p['platform_id'],true,$score['_primary_card']):$this->offer($score['id'],true);
            if(!$card)continue;
            // Служебные поля подбора не подменяют исходное описание или рейтинг магазина.
            foreach($score as $key=>$value)if(str_starts_with($key,'_')||in_array($key,['price_minor','availability','stock_quantity','checked_at','fresh','matched_fulfillment','matched_scope','matched_offer_ids','matching_city','matching_district','alternatives','preview_limit','link_scope'],true))$card[$key]=$value;
            $card['sponsored']=!empty($card['sponsored'])||!empty($score['sponsored']);unset($card['_primary_card']);$candidates[]=$card;
        }
        return ['cards'=>$candidates,'has_more'=>$hasMore,'notices'=>$p['city_id']?[\App\Ksan\L::t('Доставка в город не означает наличие местного склада.')]:[],'plan'=>$p];
    }
    public function overview(): array
    {
        $key='catalog-overview:'.$this->revision();
        if($cached=$this->cache?->get($key))return $cached;
        $counts=[
            'platforms'=>(int)$this->db->value("SELECT COUNT(*) FROM platforms WHERE status='published'"),
            'sellers'=>(int)$this->db->value('SELECT COUNT(DISTINCT seller_id) FROM visible_cards'),
            'offers'=>(int)$this->db->value('SELECT COUNT(*) FROM (SELECT seller_id,product_id,COALESCE(variant_id,0) FROM visible_offers GROUP BY seller_id,product_id,COALESCE(variant_id,0))'),
        ];
        try{$this->cache?->put($key,$counts,60);}catch(\Throwable){}
        return $counts;
    }
    public function resultLimit(array $p): int
    {
        return max(1,min(50,(int)($p['result_limit']??$this->config['page_size']??10)));
    }
    private function preloadStats(array $rows,bool $offers): void
    {
        $revision=$this->revision();$keys=[];
        foreach($rows as $r){$keys['card:'.($r['card_id']??$r['id']).':'.$r['platform_id']]=['card',(int)($r['card_id']??$r['id']),(int)$r['platform_id']];if($offers)$keys['product:'.$r['product_id'].':'.$r['platform_id']]=['product',(int)$r['product_id'],(int)$r['platform_id']];}
        foreach(array_chunk($keys,150,true)as $chunk){
            $where=[];$args=[];foreach($chunk as [$kind,$id,$platform]){$where[]='(r.kind=? AND r.entity_id=? AND r.platform_id=?)';array_push($args,$kind,$id,$platform);}
            $found=[];
            foreach($this->db->all("SELECT r.*,EXISTS(SELECT 1 FROM dirty d WHERE d.kind=r.kind||'_stats' AND d.entity_id=r.entity_id) AS pending FROM rating_stats r WHERE ".implode(' OR ',$where),$args)as $s){
                $key=$s['kind'].':'.$s['entity_id'].':'.$s['platform_id'];$this->statsMemo[$revision.':'.$key]=$s['pending']?['count'=>null,'mean'=>null,'updating'=>true]:$s;
            }
        }
    }
    private function sectionSearch(array $p): array
    {
        $limit=$this->resultLimit($p);$queues=[];$notices=[];$sections=[];$hasMore=false;
        foreach($p['groups']as $i=>$group){
            // Ошибка одного фильтра не превращается в поиск без этого фильтра.
            if(in_array($group['intent'],['clarify','off_topic','greeting'],true)){$sections[]=['id'=>$i,'label'=>L::t('Уточните условия этой подборки'),'count'=>0];continue;}
            $group['result_limit']=min($limit,(int)($group['result_limit']??$limit));
            $group['exclude_refs']=array_values(array_unique(array_merge($group['exclude_refs']??[],$p['exclude_refs']??[])));
            $bundle=$this->search($group);$queues[$i]=$bundle['cards'];$hasMore=$hasMore||($bundle['has_more']??false);
            $label=($group['target']==='sellers'?L::t('Магазины'):($group['target']==='platforms'?L::t('Площадки'):L::t('Товары')));
            if($group['terms'])$label.=' · '.Text::cut($group['terms'][0],80);
            foreach($queues[$i]as &$c){$c['_group']=$i;$c['_group_label']=$label;}unset($c);
            $sections[]=['id'=>$i,'label'=>$label,'count'=>0];$notices=array_merge($notices,$bundle['notices']??[]);
        }
        // Чередование предотвращает вытеснение дополнительной подборки первым запросом.
        $cards=[];$seen=[];
        do{$added=false;foreach($queues as $i=>&$queue){while($queue&&count($cards)<$limit){$c=array_shift($queue);if(isset($seen[$c['ref']]))continue;$seen[$c['ref']]=true;$cards[]=$c;$added=true;break;}}unset($queue);}while($added&&count($cards)<$limit);
        foreach($queues as $queue)if($queue)$hasMore=true;
        usort($cards,fn($a,$b)=>$a['_group']<=>$b['_group']);
        foreach($sections as &$section)$section['count']=count(array_filter($cards,fn($c)=>$c['_group']===$section['id']));unset($section);
        return ['cards'=>$cards,'notices'=>array_values(array_unique($notices)),'has_more'=>$hasMore,'sections'=>$sections,'plan'=>$p];
    }
    /** Повторно применяем все фильтры из серверной истории при раскрытии магазина. */
    public function matchingProducts(array $saved): array
    {
        if(empty($saved['_match_plan']))return [];
        $p=$saved['_match_plan'];$p['groups']=[];$p['target']='offers';$p['require_product']=false;$p['seller_ids']=[(int)$saved['id']];
        $p['focus_refs']=[];$p['exclude_refs']=[];$p['diverse_sellers']=false;
        $p['result_limit']=max(1,min(50,(int)($saved['preview_limit']??$this->config['seller_preview_size']??3)));
        if(!in_array($p['sort'],['rating','price','distance'],true))$p['sort']='random';
        return $this->search($p)['cards'];
    }
    private function coverageCondition(array $p,array &$b,bool $materialize=false): string
    {
        $conditions=['oc.allowed=1'];if(!empty($p['local_only']))$conditions[]="oc.scope IN ('city','district')";
        $joins=' LEFT JOIN platform_cities pc ON pc.id=oc.platform_city_id LEFT JOIN platform_districts pd ON pd.id=oc.platform_district_id';
        if($p['city_id']!==null){
            $cities=array_values(array_filter(array_map('intval',$p['_inventory_city_ids']??[]),fn($v)=>$v>0));$districts=array_values(array_filter(array_map('intval',$p['_inventory_district_ids']??[]),fn($v)=>$v>0));
            if(!$cities||$p['nearby'])$conditions[]='0=1';else{$conditions[]="oc.scope IN('city','district') AND pc.id IN(".implode(',',$cities).')';if($p['district_id']!==null)$conditions[]=$districts?'pd.id IN('.implode(',',$districts).')':'0=1';}
        }
        if($p['fulfillment']!==''){$b['fulfillment']=$p['fulfillment'];$conditions[]='oc.fulfillment=:fulfillment';}
        if($p['delivery_type']!==''){$types=array_map('intval',$p['_delivery_type_ids']??[]);$conditions[]=$types?'EXISTS(SELECT 1 FROM inventory_positions ip JOIN platform_delivery_types dt ON dt.id=ip.platform_delivery_type_id WHERE ip.offer_id=v.id AND dt.enabled=1 AND dt.id IN('.implode(',',$types).'))':'0=1';}
        if($p['availability']!==''){
            $b['availability']=$p['availability'];$conditions[]='COALESCE(oc.availability,v.availability)=:availability';
            if($p['availability']==='in_stock'){
                $b['fresh']=gmdate('Y-m-d H:i:s',time()-(int)$this->config['stock_fresh_hours']*3600);
                $conditions[]="COALESCE(oc.checked_at,v.checked_at)>=:fresh AND COALESCE(oc.checked_at,v.checked_at)<=datetime('now') AND (COALESCE(oc.stock_quantity,v.stock_quantity) IS NULL OR COALESCE(oc.stock_quantity,v.stock_quantity)>0)";
            }
        }
        if($p['price_max_minor']!==null&&$p['city_id']!==null){$b['local_price']=$p['price_max_minor'];$b['local_currency']=$p['currency'];$conditions[]='COALESCE(oc.price_minor,v.price_minor)<=:local_price AND v.currency=:local_currency';}
        if($p['quantity']!==null){$b['qty']=$p['quantity'];$conditions[]='COALESCE(oc.stock_quantity,v.stock_quantity)>=CAST(:qty AS REAL) AND v.min_quantity<=CAST(:qty AS REAL)';}
        $where=implode(' AND ',$conditions);
        if($materialize)return 'SELECT oc.*,COALESCE(oc.price_minor,v.price_minor) AS effective_price,COALESCE(oc.availability,v.availability) AS effective_availability,COALESCE(oc.stock_quantity,v.stock_quantity) AS effective_stock,COALESCE(oc.checked_at,v.checked_at) AS effective_checked FROM visible_offers v JOIN offer_coverage oc ON oc.offer_id=v.id'.$joins.' WHERE v.id=:matched_offer_id AND '.$where." ORDER BY CASE oc.scope WHEN 'district' THEN 3 WHEN 'city' THEN 2 WHEN 'country' THEN 1 ELSE 0 END DESC,COALESCE(oc.price_minor,v.price_minor,9223372036854775807),oc.id LIMIT 1";
        return 'EXISTS(SELECT 1 FROM offer_coverage oc'.$joins.' WHERE oc.offer_id=v.id AND '.$where.')';
    }
    private function minimumDistance(int $offerId,array $p): ?float
    {
        $d=$this->db->value("SELECT MIN(ksan_distance(?,?,c.latitude,c.longitude)) FROM offer_coverage oc JOIN platform_cities pc ON pc.id=oc.platform_city_id JOIN cities c ON c.id=pc.city_id WHERE oc.offer_id=? AND oc.allowed=1 AND pc.confirmed=1",[$p['origin_lat'],$p['origin_lon'],$offerId]);
        return $d!==false&&$d!==null?round((float)$d,1):null;
    }
    private function platformSearch(array $p): array
    {
        $take=$this->resultLimit($p);$excluded=[];foreach($p['exclude_refs']??[]as $ref)if(preg_match('/^platform:([1-9]\d{0,17})$/D',$ref,$m))$excluded[]=(int)$m[1];$exclude=$excluded?' AND p.id NOT IN('.implode(',',$excluded).')':'';
        if($p['platform_id'])$rows=$this->db->all("SELECT * FROM platforms WHERE id=? AND status='published'",[$p['platform_id']]);
        else{
            $q=Text::fts($p['terms']);
            $rows=$q?$this->db->all("SELECT p.* FROM search_fts f JOIN search_documents d ON d.id=f.rowid AND d.kind='platform' JOIN platforms p ON p.id=d.entity_id WHERE search_fts MATCH ? AND p.status='published'$exclude ORDER BY bm25(search_fts) LIMIT ".($take+1),[$q]):$this->db->all("SELECT p.* FROM platforms p WHERE p.status='published'$exclude ORDER BY p.id LIMIT ".($take+1));
        }
        $cards=array_values(array_filter(array_map(fn($r)=>$this->platform((int)$r['id'],true),$rows)));
        foreach($cards as &$card){$card['_promo']=min(0.2,max(0,$this->priority($card)/500))+($this->promotions?->bonus($card)??0);$card['sponsored']=$this->sponsored($card)||($this->promotions?->paid($card)??false);}unset($card);
        if($p['sort']==='relevance'&&$p['intent']!=='compare')usort($cards,fn($a,$b)=>$b['_promo']<=>$a['_promo']);
        return ['cards'=>array_slice($cards,0,$take),'has_more'=>count($cards)>$take,'notices'=>[],'plan'=>$p];
    }
    public function stats(string $kind,int $id,int $platform): array
    {
        $key=$this->revision().':'.$kind.':'.$id.':'.$platform;
        if(isset($this->statsMemo[$key])&&empty($this->statsMemo[$key]['updating']))return $this->statsMemo[$key];
        $dirty=$this->db->value('SELECT 1 FROM dirty WHERE kind=? AND entity_id=?',[$kind.'_stats',$id]);
        if($dirty)return ['count'=>null,'mean'=>null,'updating'=>true];
        $s=$this->db->one('SELECT * FROM rating_stats WHERE kind=? AND entity_id=? AND platform_id=?',[$kind,$id,$platform]);
        return $this->statsMemo[$key]=$s??['count'=>0,'mean'=>null,'recent_count'=>0,'recent_mean'=>null];
    }
    public function photos(string $type,int $id): array
    {
        $col=match($type){'card'=>'card_id','product'=>'product_id','offer'=>'offer_id',default=>throw new RuntimeException('PHOTO_TYPE')};
        $out=[];
        foreach($this->db->all("SELECT f.*,CASE WHEN tm.enabled=1 AND tm.deleted_at IS NULL THEN tm.uid ELSE NULL END AS valid_thumb_uid FROM photos f JOIN media_assets m ON m.uid=f.photo_uid LEFT JOIN media_assets tm ON tm.uid=f.thumb_uid WHERE m.enabled=1 AND m.deleted_at IS NULL AND f.enabled=1 AND f.$col=? ORDER BY f.position LIMIT ".($type==='product'?1000:5),[$id])as $photo){
            $out[]=Media::picture($photo['photo_uid'],$photo['valid_thumb_uid']??null,$photo['alt']);
        }
        return $out;
    }
    public function seller(int $id,?int $platformId=null,bool $mini=false,?int $primaryCard=null): ?array
    {
        $rows=$this->db->all('SELECT * FROM visible_cards WHERE seller_id=?'.($platformId?' AND platform_id=?':''),$platformId?[$id,$platformId]:[$id]);
        if(!$rows)return null;
        usort($rows,fn($a,$b)=>($this->priority($b)<=>$this->priority($a))?:($a['id']<=>$b['id']));
        // При товарном поиске описание берётся только из карточек, где найдено подходящее предложение.
        if($primaryCard)foreach($rows as $i=>$row)if((int)$row['id']===$primaryCard){$selected=array_splice($rows,$i,1);array_unshift($rows,$selected[0]);break;}
        $c=$rows[0];$profile=$this->db->one('SELECT * FROM sellers WHERE id=?',[$id]);$display=$c;
        if(!empty($profile['profile_card_id']))foreach($rows as $row)if((int)$row['id']===(int)$profile['profile_card_id']){$display=$row;break;}
        $description=$profile['description_override']??$display['description'];
        $descriptionSource=($profile['description_override']??null)!==null?'Редакция KSAN':$display['platform_name'];
        $images=(new SellerImages($this->db,$this->config['media_path']??null))->seller($profile,$rows);
        $photos=$images['photos'];
        $out=['ref'=>'seller:'.$id,'kind'=>'seller','id'=>$id,'name'=>$c['canonical_name'],'source_name'=>$c['name'],
            'description'=>$mini?Text::cut($description,220):$description,'description_source'=>$descriptionSource,'source_card_id'=>(int)$c['id'],'merge_origin'=>$this->db->value('SELECT merge_origin FROM sellers WHERE id=?',[$id]),
            'platform_id'=>(int)$c['platform_id'],'platform'=>$c['platform_name'],'platform_code'=>$c['platform_code'],
            'photo'=>$images['photo'],'photo_source_card_id'=>$images['source_card_id'],'photo_source_platform'=>$images['source_platform'],'photos'=>$mini?[]:$photos,'rating'=>$this->stats('card',(int)$c['id'],(int)$c['platform_id']),
            'sales_count'=>$c['sales_count']??null,'sales_checked_at'=>$c['sales_checked_at']??null,
            'categories_text'=>$c['categories_text'],'sponsored'=>false,'links'=>[],'review_groups'=>[],'platforms'=>[]];
        foreach($rows as $card){
            $group=['sales_count'=>$card['sales_count']??null,'sales_checked_at'=>$card['sales_checked_at']??null,'card_id'=>(int)$card['id'],'platform_id'=>(int)$card['platform_id'],'platform'=>$card['platform_name'],'name'=>$card['name'],'logo'=>Media::url($card['logo_uid']??null),'rating'=>$this->stats('card',(int)$card['id'],(int)$card['platform_id'])];
            $group['sponsored']=$this->platformPartner($card);
            $out['platforms'][]=$group;
            if(!$mini){
                // Адреса запрашиваются общей пагинацией ниже.
                $group['reviews']=$this->reviews('seller',(int)$card['id'],0,10);$out['review_groups'][]=$group;
            }
        }
        if(!$mini){
            $page=$this->linksPage('seller:'.$id,0,20,$primaryCard?(int)$c['platform_id']:null);$out['links']=$page['links'];$out['links_next']=$page['next'];
            // No arbitrary assortment when the visitor asked only for a shop.
            $out['products']=[];
        }
        $sourceIds=array_map('intval',array_column($rows,'id'));
        $verified=(int)$this->db->value("SELECT COUNT(DISTINCT card_id) FROM inventory_scans WHERE status='committed' AND card_id IN(".implode(',',$sourceIds).')');
        $available=(int)$this->db->value("SELECT COUNT(*) FROM visible_offers WHERE card_id IN(".implode(',',$sourceIds).") AND availability IN('in_stock','preorder','online')");
        $unknownManual=(bool)$this->db->value("SELECT 1 FROM visible_offers WHERE card_id IN(".implode(',',$sourceIds).") AND availability='unknown' LIMIT 1");
        // A hidden/pending product may still be in stock at the source. Do not call the
        // shop empty merely because its positions are withheld from public search.
        $withheld=(bool)$this->db->value("SELECT 1 FROM inventory_positions ip JOIN offers o ON o.id=ip.offer_id WHERE o.card_id IN(".implode(',',$sourceIds).") AND o.availability='in_stock' LIMIT 1");
        $out['inventory_status']=$available?'available':($verified===count($sourceIds)&&!$unknownManual&&!$withheld?'empty':'unknown');
        $out['sponsored']=$this->promotions?->paid($out)??false;
        return $out;
    }
    public function offer(int $id,bool $mini=false): ?array
    {
        $o=$this->db->one('SELECT * FROM visible_offers WHERE id=?',[$id]);if(!$o)return null;
        $photos=$this->photos('offer',$id);$photoSource='offer';
        if(!$photos){$photos=$this->photos('product',(int)$o['product_id']);$photoSource='model';}
        $inventory=$this->db->one('SELECT i.*,pc.name AS city_name,pd.name AS district_name FROM inventory_positions i JOIN platform_cities pc ON pc.id=i.platform_city_id LEFT JOIN platform_districts pd ON pd.id=i.platform_district_id WHERE i.offer_id=?',[$id]);
        if($inventory&&$photoSource==='model')$photoSource='source_product';
        $fresh=$this->fresh($o['checked_at']);
        $modelAttrs=json_decode($o['model_attributes_json']??'{}',true);$offerAttrs=json_decode($o['attributes_json']??'{}',true);$variantAttrs=json_decode($o['variant_attributes_json']??'{}',true);
        $attributes=array_slice(array_replace(is_array($modelAttrs)?$modelAttrs:[],is_array($variantAttrs)?$variantAttrs:[],is_array($offerAttrs)?$offerAttrs:[]),0,20,true);
        $out=['ref'=>'offer:'.$id,'kind'=>'offer','id'=>$id,'product_id'=>(int)$o['product_id'],'variant_id'=>$o['variant_id'],'variant_name'=>$o['variant_name'],'seller_id'=>(int)$o['seller_id'],
            'category'=>$o['model_category']??$o['category']??'','name'=>$o['title'],'description'=>$mini?Text::cut($o['description'],220):$o['description'],
            'seller'=>$o['canonical_name'],'merge_origin'=>$this->db->value('SELECT merge_origin FROM sellers WHERE id=?',[$o['seller_id']]),'platform_id'=>(int)$o['platform_id'],'platform'=>$o['platform_name'],'platform_code'=>$o['platform_code'],
            'logo'=>Media::url($o['logo_uid']??null),'photo'=>$photos[0]??Media::picture(),'photos'=>$mini?[]:$photos,'photo_source'=>$photoSource,
            'price_minor'=>$o['price_minor'],'currency'=>$o['currency'],'availability'=>$o['availability'],'stock_quantity'=>$o['stock_quantity'],
            'inventory'=>$inventory?['note'=>$inventory['note_override']??$inventory['note'],'city'=>$inventory['city_name'],'district'=>$inventory['district_name'],'package'=>$inventory['quantity_text'].' '.$o['unit'],'fulfillment'=>$inventory['fulfillment_label']]:null,
            'checked_at'=>$o['checked_at'],'fresh'=>$fresh,'weight_grams'=>$o['variant_weight_grams']??$o['weight_grams']??$o['model_weight_grams'],
            'attributes'=>$mini?[]:$attributes,'pack_quantity'=>$o['variant_pack_quantity']??$o['pack_quantity']??$o['model_pack_quantity'],'min_quantity'=>$o['min_quantity'],'unit'=>$o['variant_unit']??$o['unit'],
            'seller_rating'=>$this->stats('card',(int)$o['card_id'],(int)$o['platform_id']),
            'product_rating'=>$this->stats('product',(int)$o['product_id'],(int)$o['platform_id']),
            'sponsored'=>false,'links'=>[],'coverage'=>$this->coverage($id),'reviews'=>[]];
        if(!$mini){
            $page=$this->linksPage('offer:'.$id);$out['links']=$page['links'];$out['links_next']=$page['next'];
            $out['reviews']=$this->reviews('product',(int)$o['product_id'],0,10,(int)$o['platform_id']);
            $out['seller_reviews']=$this->reviews('seller',(int)$o['card_id'],0,5);
            $seller=$this->seller((int)$o['seller_id'],null,true);
            $out['other_platforms']=$seller['platforms']??[];
            $out['same_product']=$this->db->all('SELECT id,title,platform_name FROM visible_offers WHERE seller_id=? AND product_id=? AND id<>? ORDER BY id LIMIT 20',[$o['seller_id'],$o['product_id'],$id]);
        }
        $out['sponsored']=$this->promotions?->paid($out)??false;
        $out['platform_partner']=$this->platformPartner($o);
        $out['seller_partner']=$this->promotions?->paid(['kind'=>'seller','id'=>(int)$o['seller_id'],'platform_id'=>(int)$o['platform_id']])??false;
        return $out;
    }
    public function platform(int $id,bool $mini=false): ?array
    {
        $p=$this->db->one("SELECT * FROM platforms WHERE id=? AND status='published'",[$id]);if(!$p)return null;
        $out=['ref'=>'platform:'.$id,'kind'=>'platform','id'=>$id,'name'=>$p['name'],'platform_code'=>$p['code'],'platform_priority'=>$p['priority_override'],'platform_sponsored'=>$p['sponsored'],'description'=>$mini?Text::cut($p['description'],220):$p['description'],'photo'=>Media::picture(($p['logo_enabled']??1)?$p['logo_uid']:null),'logo'=>Media::url(($p['logo_enabled']??1)?$p['logo_uid']:null),'links'=>[]];
        if(!$mini){$out['photos']=array_map(fn($r)=>Media::picture($r['photo_uid'],null,$r['alt']),$this->db->all('SELECT f.photo_uid,f.alt FROM platform_photos f JOIN media_assets m ON m.uid=f.photo_uid AND m.enabled=1 AND m.deleted_at IS NULL WHERE f.enabled=1 AND f.platform_id=? ORDER BY f.position,f.id LIMIT 5',[$id]));$page=$this->linksPage('platform:'.$id);$out['links']=$page['links'];$out['links_next']=$page['next'];}
        $out['sponsored']=$this->platformPartner($p);
        return $out;
    }
    private function cardLinks(array $card): array
    {
        $out=[];
        foreach($this->db->all("SELECT * FROM platform_endpoints e WHERE visibility='public' AND availability_status='available' AND ".MarketplaceDomains::publicSql('e')." AND platform_id=? AND status='published' AND build_seller=1 ORDER BY priority DESC,id",[$card['platform_id']])as $ep){
            $url=Urls::build($ep['url'],$card['seller_path']??'');if($url)$out[]=$this->link('s:'.$card['id'].':'.$ep['id'],$ep['label'],$url,$ep['verified_at'],$card['platform_id']);
        }
        return $out;
    }
    private function link(string $ref,string $label,string $url,?string $verifiedAt,?int $platform): array
    {
        // В ответе не хранится внешний href: контролируемый переход повторно проверяет правила в базе.
        return ['ref'=>$ref,'label'=>$label,'host'=>parse_url($url,PHP_URL_HOST)?:explode(':',$url,2)[0],
            'platform_id'=>$platform,'verified_at'=>$verifiedAt,'recently_checked'=>$this->fresh($verifiedAt,(int)$this->config['link_fresh_hours'])];
    }
    private function contactAllowed(array $x): bool
    {
        if(!$this->visibleSeller((int)$x['seller_id']))return false;
        if($x['card_id']!==null&&!$this->db->value('SELECT 1 FROM visible_cards WHERE id=?',[$x['card_id']]))return false;
        if($x['platform_id']!==null&&!$this->db->value('SELECT 1 FROM visible_cards WHERE seller_id=? AND platform_id=? LIMIT 1',[$x['seller_id'],$x['platform_id']]))return false;
        // При эксклюзивной площадке глобальные контакты не используются для обхода ограничения.
        $exclusive=$this->db->value('SELECT exclusive_platform_id FROM sellers WHERE id=?',[$x['seller_id']]);
        if($exclusive!==false&&$exclusive!==null&&(int)$exclusive!==(int)($x['platform_id']??0))return false;
        return true;
    }
    /** Никогда не принимаем URL от браузера для редиректа. Только ID опубликованного адреса. */
    public function redirect(string $ref): ?string
    {
        if(!preg_match('/^([msocli]):([1-9]\d*)(?::([1-9]\d*))?$/D',$ref,$m))return null;
        $id=(int)$m[2];$second=(int)($m[3]??0);
        if($m[1]==='m'){
            $e=$this->db->one("SELECT e.* FROM platform_endpoints e JOIN platforms p ON p.id=e.platform_id WHERE e.id=? AND e.visibility='public' AND e.status='published' AND e.availability_status='available' AND ".MarketplaceDomains::publicSql('e')." AND p.status='published' AND e.show_platform=1",[$id]);
            return $e?Urls::http($e['url']):null;
        }
        if(in_array($m[1],['s','o','i'],true)){
            $seller=$m[1]==='s';$view=$seller?'visible_cards':'visible_offers';
            $row=$this->db->one("SELECT * FROM $view WHERE id=?",[$id]);if(!$row)return null;
            $flag=$seller?'build_seller':'build_offer';
            $e=$this->db->one("SELECT * FROM platform_endpoints e WHERE visibility='public' AND availability_status='available' AND ".MarketplaceDomains::publicSql('e')." AND id=? AND platform_id=? AND status='published' AND $flag=1",[$second,$row['platform_id']]);
            $path=$row[$seller?'seller_path':'offer_path']??'';
            if($m[1]==='i'){
                $position=$this->db->one('SELECT pc.external_id AS city FROM inventory_positions ip JOIN platform_cities pc ON pc.id=ip.platform_city_id WHERE ip.offer_id=?',[$id]);
                if(!$position)return null;
                $query=[];parse_str((string)parse_url($path,PHP_URL_QUERY),$query);unset($query['region']);$query['city']=$position['city'];
                $path=(string)parse_url($path,PHP_URL_PATH).'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
            }
            return $e?Urls::build($e['url'],$path):null;
        }
        if($m[1]==='c'){
            $x=$this->db->one("SELECT * FROM seller_contacts WHERE availability_status='available' AND id=? AND status='published'",[$id]);
            return $x&&$this->contactAllowed($x)&&$this->addressAllowed($x['value'],$x['platform_id']!==null?(int)$x['platform_id']:null)?Urls::contact($x['value'],$x['kind']):null;
        }
        $x=$this->db->one("SELECT l.*,o.platform_id FROM offer_links l JOIN visible_offers o ON o.id=l.offer_id WHERE l.id=? AND l.status='published' AND l.availability_status='available'",[$id]);
        return $x&&$this->addressAllowed($x['value'],(int)$x['platform_id'])?Urls::contact($x['value'],$x['kind']):null;
    }
    /** Запрещает обход приватности/доступности зеркала через ручную ссылку контакта или товара. */
    private function addressAllowed(string $url,?int $platform): bool
    {
        $origin=DomainUrls::origin($url);if($origin===null)return true;
        $rows=$platform===null?$this->db->all('SELECT * FROM platform_endpoints'):$this->db->all('SELECT * FROM platform_endpoints WHERE platform_id=?',[$platform]);
        $matches=array_filter($rows,fn($e)=>DomainUrls::origin($e['url'])===$origin);
        if(!$matches)return true; // Независимый Telegram/контакт не является зеркалом площадки.
        foreach($matches as $e){
            if($e['visibility']!=='public'||$e['status']!=='published'||$e['availability_status']!=='available')continue;
            if($this->db->value("SELECT 1 FROM platform_endpoints e JOIN platforms p ON p.id=e.platform_id WHERE e.id=? AND p.status='published' AND ".MarketplaceDomains::publicSql('e'),[$e['id']]))return true;
        }
        return false;
    }
    private function sanitizeLinks(array $node): array
    {
        foreach($node as $key=>$value){
            if($key==='links'&&is_array($value))$node[$key]=array_values(array_filter($value,fn($link)=>is_array($link)&&isset($link['ref'])&&$this->redirect($link['ref'])!==null));
            elseif(is_array($value))$node[$key]=$this->sanitizeLinks($value);
        }
        return $node;
    }
    public function coverage(int $id): array
    {
        return $this->db->all("SELECT oc.id,oc.scope,oc.allowed,oc.fulfillment,oc.availability,oc.stock_quantity,oc.price_minor,oc.checked_at,oc.country_code,
            pc.id AS city_id,pc.name AS city,pd.id AS district_id,pd.name AS district,1 AS city_confirmed,1 AS district_confirmed
            FROM offer_coverage oc LEFT JOIN platform_cities pc ON pc.id=oc.platform_city_id LEFT JOIN cities c ON c.id=pc.city_id
            LEFT JOIN platform_districts pd ON pd.id=oc.platform_district_id LEFT JOIN districts d ON d.id=pd.district_id WHERE oc.offer_id=? ORDER BY oc.scope,oc.id LIMIT 30",[$id]);
    }
    public function reviews(string $kind,int $id,int $offset=0,int $limit=10,?int $platform=null): array
    {
        $limit=max(1,min(20,$limit));$offset=max(0,$offset);$b=[$id];
        if($kind==='seller'){
            $from='seller_reviews r JOIN visible_cards c ON c.id=r.card_id';$where='r.card_id=?';$select='c.platform_name AS source,c.platform_id';
        }else{
            $from='product_reviews r JOIN products pr ON pr.id=r.product_id LEFT JOIN platforms p ON p.id=r.platform_id';
            $where="r.product_id=? AND pr.status='published' AND (p.id IS NULL OR p.status='published')";$select="COALESCE(p.name,'Источник не указан') AS source,r.platform_id";
            if($platform!==null){$where.=' AND r.platform_id=?';$b[]=$platform;}
        }
        $rows=$this->db->all("SELECT r.id,r.author,r.rating,r.summary,r.body,r.positive,r.negative,r.created_at,r.updated_at,$select FROM $from WHERE $where AND r.status='published' ORDER BY (r.created_at IS NULL),r.created_at DESC,r.id DESC LIMIT $limit OFFSET $offset",$b);
        foreach($rows as &$r){$r['ref']=($kind==='seller'?'sr:':'pr:').$r['id'];unset($r['id']);}
        return $rows;
    }
    public function details(string $ref,bool $mini=false): ?array
    {
        if(!preg_match('/^(seller|offer|platform):([1-9]\d*)$/D',$ref,$m))return null;
        return match($m[1]){'seller'=>$this->seller((int)$m[2],null,$mini),'offer'=>$this->offer((int)$m[2],$mini),'platform'=>$this->platform((int)$m[2],$mini)};
    }

    private function clipEvidence(array $node): array
    {
        foreach($node as $k=>$v){
            if(is_array($v))$node[$k]=$this->clipEvidence($v);
            elseif(is_string($v))$node[$k]=Text::cut($v,$k==='description'?2200:($k==='body'?650:($k==='positive'||$k==='negative'?350:300)));
        }
        return $node;
    }
    /** В базе число адресов не ограничено; клиент получает небольшие страницы, без выкачивания всей коллекции. */
    public function linksPage(string $ref,int $offset=0,int $limit=20,?int $firstPlatform=null,string $scope='district'): array
    {
        $offset=max(0,min(1000000,$offset));$limit=max(1,min(30,$limit));
        if(!preg_match('/^(seller|offer|platform):([1-9]\d*)$/D',$ref,$m))return ['links'=>[],'next'=>null];
        $id=(int)$m[2];$b=['entity'=>$id];
        $select="e.label,e.url AS value,COALESCE((SELECT datetime(dh.checked_at,'unixepoch') FROM platform_endpoint_health dh WHERE dh.endpoint_id=e.id AND dh.status='available'),e.verified_at) AS verified_at,e.priority,e.sort_position,e.platform_id,p.code AS platform_code";
        if($m[1]==='platform'){
            $sql="SELECT 'm:'||e.id AS ref,$select,NULL AS manual_priority,NULL AS preferred_platform_id
                FROM platform_endpoints e JOIN platforms p ON p.id=e.platform_id WHERE e.platform_id=:entity AND e.show_platform=1 AND e.visibility='public' AND e.status='published' AND e.availability_status='available' AND ".MarketplaceDomains::publicSql('e')." AND p.status='published'";
        }elseif($m[1]==='offer'){
            $sql="SELECT 'o:'||o.id||':'||e.id AS ref,$select,o.manual_priority,o.preferred_platform_id
                FROM visible_offers o JOIN platform_endpoints e ON e.platform_id=o.platform_id JOIN platforms p ON p.id=e.platform_id
                WHERE o.id=:entity AND e.build_offer=1 AND e.visibility='public' AND e.status='published' AND e.availability_status='available' AND ".MarketplaceDomains::publicSql('e')."
                UNION ALL SELECT 'l:'||l.id,l.label,l.value,l.verified_at,l.priority,l.sort_position,o.platform_id,o.platform_code,o.manual_priority,o.preferred_platform_id
                FROM offer_links l JOIN visible_offers o ON o.id=l.offer_id WHERE o.id=:entity AND l.status='published' AND l.availability_status='available'";
        }else{
            $sql="SELECT 's:'||c.id||':'||e.id AS ref,$select,c.manual_priority,c.preferred_platform_id
                FROM visible_cards c JOIN platform_endpoints e ON e.platform_id=c.platform_id JOIN platforms p ON p.id=e.platform_id
                WHERE c.seller_id=:entity AND e.build_seller=1 AND e.visibility='public' AND e.status='published' AND e.availability_status='available' AND ".MarketplaceDomains::publicSql('e')."
                UNION ALL SELECT 'c:'||x.id,x.label,x.value,x.verified_at,x.priority,x.sort_position,x.platform_id,COALESCE(p.code,''),r.priority_override,s.preferred_platform_id
                FROM seller_contacts x JOIN sellers s ON s.id=x.seller_id LEFT JOIN platforms p ON p.id=x.platform_id
                LEFT JOIN seller_platform_rules r ON r.seller_id=s.id AND r.platform_id=x.platform_id
                WHERE x.seller_id=:entity AND x.status='published' AND x.availability_status='available' AND s.status='published'
                AND EXISTS(SELECT 1 FROM visible_cards vc WHERE vc.seller_id=x.seller_id)
                AND (x.card_id IS NULL OR EXISTS(SELECT 1 FROM visible_cards vc WHERE vc.id=x.card_id))
                AND (x.platform_id IS NULL OR EXISTS(SELECT 1 FROM visible_cards vc WHERE vc.seller_id=x.seller_id AND vc.platform_id=x.platform_id))
                AND (s.exclusive_platform_id IS NULL OR s.exclusive_platform_id=x.platform_id)";
        }
        $weights=[];$i=0;
        foreach($this->config['platform_priorities']as $code=>$rule){$b['code'.$i]=$code;$b['weight'.$i]=is_array($rule)?(float)($rule['priority']??0):(float)$rule;$weights[]='WHEN platform_code=:code'.$i.' THEN :weight'.$i;$i++;}
        $weight=$weights?'CASE '.implode(' ',$weights).' ELSE 0 END':'0';
        $force='';if($firstPlatform!==null){$b['first_platform']=$firstPlatform;$force='WHEN platform_id=:first_platform THEN 3000 ';}
        $order="CASE $force WHEN platform_id=preferred_platform_id THEN 2000 WHEN manual_priority IS NOT NULL THEN 1000+manual_priority ELSE COALESCE((SELECT p.priority_override FROM platforms p WHERE p.id=addresses.platform_id),$weight) END";
        $rows=$this->db->all("SELECT * FROM ($sql) addresses ORDER BY (sort_position IS NULL),sort_position ASC,$order DESC,priority DESC,ref LIMIT ".($limit+1)." OFFSET $offset",$b);
        $more=count($rows)>$limit;$rows=array_slice($rows,0,$limit);$out=[];$platformMeta=[];
        foreach($rows as $row){
            if($scope==='city'&&str_starts_with($row['ref'],'o:')&&$this->db->value('SELECT 1 FROM inventory_positions WHERE offer_id=?',[$id]))$row['ref']='i:'.substr($row['ref'],2);
            $url=$this->redirect($row['ref']);
            if($url){
                $link=$this->link($row['ref'],$row['label'],$url,$row['verified_at'],$row['platform_id']!==null?(int)$row['platform_id']:null);
                $pid=(int)($row['platform_id']??0);
                if(!isset($platformMeta[$pid]))$platformMeta[$pid]=$pid?($this->db->one('SELECT name,CASE WHEN logo_enabled=1 THEN logo_uid ELSE NULL END AS logo_uid FROM platforms WHERE id=?',[$pid])??[]):[];
                $link['platform_name']=$platformMeta[$pid]['name']??\App\Ksan\L::t('Другие контакты');$link['logo']=Media::url($platformMeta[$pid]['logo_uid']??null);$out[]=$link;
            }
        }
        return ['links'=>$out,'next'=>$more?$offset+$limit:null];
    }

    public function fresh(?string $at,?int $hours=null): bool
    {
        if(!$at)return false;$t=strtotime($at.' UTC');
        return $t!==false&&$t<=time()&&$t>=time()-($hours??(int)$this->config['stock_fresh_hours'])*3600;
    }
    public function evidence(array $cards): array
    {
        $facts=[];
        foreach(array_slice($cards,0,10)as $c){
            $detail=$c['kind']==='seller'?$this->seller((int)$c['id'],null,false,$c['source_card_id']??null):$this->details($c['ref']);if(!$detail)continue;
            if($c['kind']==='seller'&&isset($c['_match_plan'])){$detail['products']=$this->matchingProducts($c);$detail['matching_city']=$c['matching_city']??null;}
            unset($detail['photos'],$detail['photo']);
            $detail=array_replace($detail,array_intersect_key($c,array_flip(['availability','stock_quantity','checked_at','fresh','matched_fulfillment','matched_scope','matching_city','matching_district'])));
            // В контекст модели попадают короткие выдержки, а не все ссылки и тексты раскрытой карточки.
            if(isset($detail['links']))$detail['links']=array_slice($detail['links'],0,4);
            if(isset($detail['coverage']))$detail['coverage']=array_slice($detail['coverage'],0,8);
            if(isset($detail['seller_reviews']))$detail['seller_reviews']=array_slice($detail['seller_reviews'],0,2);
            if(isset($detail['products']))$detail['products']=array_slice($detail['products'],0,3);
            if(isset($detail['same_product']))$detail['same_product']=array_slice($detail['same_product'],0,3);
            if(isset($detail['review_groups']))foreach($detail['review_groups'] as &$g)$g['reviews']=array_slice($g['reviews'],0,3);
            if(isset($detail['reviews']))$detail['reviews']=array_slice($detail['reviews'],0,4);
            $facts[]=$this->clipEvidence($detail);
        }
        return $facts;
    }
    /** Старые тексты не возвращаются после смены каталога: в них могут упоминаться отключённые площадки. */
    public function sanitize(array $result): array
    {
        if(($result['response_source']??'')==='project_links'){
            try {$fresh=(new ProjectLinks(app(State::class)->db))->result('',(int)($result['project_variant']??0));return array_replace($result,$fresh);}catch(\Throwable){$result['project_links']=[];return $result;}
        }
        if(($result['response_source']??'')==='currency'){$result['cards']=[];return $result;}
        if(($result['response_source']??'')==='service'){$result['cards']=[];return PublicText::result($result);}
        // Feedback receipts do not contain catalogue facts and must survive a later catalogue revision.
        if(($result['response_source']??'')==='support'){$result['cards']=[];return PublicText::result($result);}
        if(($result['revision']??'')!==$this->revision())return ['paragraphs'=>[['text'=>\App\Ksan\L::t('Сведения обновились. Повторите запрос — я посмотрю актуальные варианты.'),'sources'=>[]]],'cards'=>[],'notices'=>[],'revision'=>$this->revision(),'stale'=>true,'_vexa_signature'=>$result['_vexa_signature']??null,'mode'=>'offline','response_source'=>'local','turn_id'=>$result['turn_id']??0];
        $out=[];foreach(array_slice($result['cards']??[],0,50)as $card){
            $now=$this->details($card['ref'],true);if(!$now)continue;
            // Сохранённый выбор первичной площадки безопасен только в рамках неизменной revision.
            unset($card['_metrics']);$out[]=$card;
        }
        $result['cards']=$out;$result['shop_pairs']=SellerPairs::validate($result['shop_pairs']??[],(new SellerPairs($this->db,$this))->candidates($out),$out);return PublicText::result($this->sanitizeLinks($result));
    }
}
