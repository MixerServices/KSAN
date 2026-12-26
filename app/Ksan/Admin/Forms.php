<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,Text,Feed,Indexer,Media};

/** Предметные формы: идентификаторы и связи собирает сервер, оператор выбирает названия. */
final class Forms
{
    public readonly Relations $relations;
    public function __construct(private CatalogEditor $editor,private ?ParserSettings $parser=null) {$this->relations=new Relations($editor->db);}
    public function defaults(string $table,array $context): array
    {
        $out=[];
        foreach(Hierarchy::filterFields($table)as $field)if(isset($context[$field])&&is_scalar($context[$field]))$out[$field]=$context[$field];
        if($table==='seller_contacts'&&!empty($out['card_id'])){
            $c=$this->editor->db->one('SELECT seller_id,platform_id FROM seller_cards WHERE id=?',[(int)$out['card_id']]);
            if($c)$out+=$c;
        }
        if(in_array($table,['offers','product_reviews'],true)&&!empty($out['variant_id'])){
            $out['product_id']=$this->editor->db->value('SELECT product_id FROM product_variants WHERE id=?',[(int)$out['variant_id']]);
        }
        if($table==='product_reviews'&&!empty($out['offer_id'])){
            $r=$this->editor->db->one('SELECT o.product_id,c.platform_id FROM offers o JOIN seller_cards c ON c.id=o.card_id WHERE o.id=?',[(int)$out['offer_id']]);
            if($r)$out+=$r;
        }
        if($table==='platform_categories'&&!empty($out['parent_id']))$out['platform_id']=$this->editor->db->value('SELECT platform_id FROM platform_categories WHERE id=?',[(int)$out['parent_id']]);
        return $out;
    }
    private function categoriesSpec(string $table): ?array
    {
        return match($table){'products'=>['product_categories','product_id'],'seller_cards'=>['seller_card_categories','card_id'],'offers'=>['offer_categories','offer_id'],default=>null};
    }
    public function selectedCategories(string $table,?array $row): array
    {
        if(!$row||!$spec=$this->categoriesSpec($table))return [];
        return array_column($this->editor->db->all('SELECT category_id FROM '.$spec[0].' WHERE '.$spec[1].'=?',[$row['id']]),'category_id');
    }
    public function selectedPlatformCategories(?array $row): array
    {
        return !$row?[]:array_column($this->editor->db->all('SELECT platform_category_id FROM offer_platform_categories WHERE offer_id=?',[$row['id']]),'platform_category_id');
    }
    public function save(array $actor,string $table,?string $key,#[\SensitiveParameter] array $input,string $etag=''): string
    {
        Accounts::require($actor,Registry::get($table)['group'].'.edit');
        $db=$this->editor->db;$old=$key?$this->editor->row($table,$key):null;
        if($key&&!$old)throw new FieldError(['admin'=>'Запись не найдена.']);
        foreach(['creation_source','created_by_admin_id','is_edit_locked','id']as $system)
            if(array_key_exists($system,$input))throw new FieldError(['admin'=>'Системные поля назначаются сервером.']);
        $parserData=$input['_parser']??null;$parserText=$input['_parser_accounts']??'';$parserEtag=$input['_parser_etag']??'';
        if(array_key_exists('_parser',$input)||array_key_exists('_parser_accounts',$input)||array_key_exists('_parser_etag',$input)){
            Accounts::require($actor,'parser.edit');
            if($table!=='platforms'||!$this->parser||!is_array($parserData)||!is_string($parserText)||!is_string($parserEtag))throw new FieldError(['_parser'=>'Некорректные данные парсера.']);
        }
        unset($input['_parser'],$input['_parser_accounts'],$input['_parser_etag']);
        if(array_key_exists('_categories',$input))throw new FieldError(['admin'=>'Используйте категории маркетплейса.']);
        $categories=array_key_exists('_categories',$input)?$this->ids($input['_categories'],'_categories'):null;
        $pcategories=array_key_exists('_platform_categories',$input)?$this->ids($input['_platform_categories'],'_platform_categories'):null;
        $gallery=$input['_gallery_uids']??[];$newName=trim((string)($input['_new_product_name']??''));
        unset($input['_categories'],$input['_platform_categories'],$input['_gallery_uids'],$input['_new_product_name']);
        // Пустые строки с DEFAULT очищаются корректно, обязательные названия проверяются отдельно.
        foreach(['name','canonical_name','label','symbol']as $f) {
            $has=in_array($f,array_column($this->editor->columns($table),'name'),true);
            if($has&&array_key_exists($f,$input)&&trim((string)$input[$f])==='')throw new FieldError([$f=>'Введите '.Registry::label($f).'.']);
        }
        
        $leases=($parserData!==null&&$old)?$this->parser->locks($actor,(int)$old['id']):[];
        try {
        $result=$db->transaction(function()use($actor,$table,$key,$input,$etag,$db,$old,$categories,$pcategories,$gallery,$newName,$parserData,$parserText,$parserEtag){
            $data=$input;
            if($table==='packaging_units'&&$old&&((isset($data['symbol'])&&$data['symbol']!==$old['symbol'])||(isset($data['dimension'])&&$data['dimension']!==$old['dimension'])||(isset($data['base_multiplier'])&&(float)$data['base_multiplier']!==(float)$old['base_multiplier']))) {
                foreach(['products','product_variants','offers']as $owner)if($db->value('SELECT 1 FROM '.$owner.' WHERE unit_id=? LIMIT 1',[$old['id']]))throw new FieldError(['symbol'=>'Единица уже используется. Создайте новую и переназначьте товары; название можно изменить.']);
            }

            if(!$old&&in_array($table,['platforms','categories','packaging_units'],true))$data['code']=$table.'-'.bin2hex(random_bytes(6));
            if(!$old&&$table==='countries') {
                $file=dirname(__DIR__,3).'/resources/ksan/countries.json';$known=json_decode(file_get_contents($file),true)?:[];
                $data['code']=$known[Text::key((string)($data['name']??''))]??('COUNTRY-'.bin2hex(random_bytes(4)));
            }
            if(!$old&&in_array($table,['platform_cities','platform_districts','platform_categories'],true)&&empty($data['external_id']))$data['external_id']='manual:'.bin2hex(random_bytes(12));
            if($table==='seller_cards'&&empty($data['seller_id'])&&!$old) {
                Accounts::require($actor,'sellers.edit');
                $data['seller_id']=(new Feed($db))->row('sellers',['canonical_name'=>$data['name']??'','status'=>$data['status']??'pending','creation_source'=>'admin','created_by_admin_id'=>$actor['id']]);
            }
            if($table==='offers') {
                if(empty($data['product_id'])&&$old)$data['product_id']=$old['product_id'];
                if(empty($data['product_id'])) {
                    $name=$newName?:trim((string)($data['title']??''));
                    if($name==='')throw new FieldError(['title'=>'Введите название товара или выберите общую модель.']);
                    $data['product_id']=(new Feed($db))->row('products',['name'=>$name,'status'=>$data['status']??'pending','creation_source'=>'admin','created_by_admin_id'=>$actor['id']]);
                }
                if(empty($data['title']))$data['title']=$db->value('SELECT name FROM products WHERE id=?',[(int)$data['product_id']]);
                if(empty($data['card_id']))throw new FieldError(['card_id'=>'Выберите продавца на маркетплейсе.']);
            }
            if(in_array($table,['products','product_variants','offers'],true)&&!empty($data['unit_id'])) {
                $unit=$db->one('SELECT symbol FROM packaging_units WHERE id=?',[(int)$data['unit_id']]);
                if(!$unit)throw new FieldError(['unit_id'=>'Единица измерения не найдена.']);
                $data['unit']=$unit['symbol'];
            }
            if($table==='seller_contacts'&&!empty($data['card_id'])){
                $c=$db->one('SELECT seller_id,platform_id FROM seller_cards WHERE id=?',[(int)$data['card_id']]);if($c)$data=array_replace($data,$c);
            }
            if($table==='product_reviews'&&!empty($data['offer_id'])){
                $c=$db->one('SELECT o.product_id,c.platform_id FROM offers o JOIN seller_cards c ON c.id=o.card_id WHERE o.id=?',[(int)$data['offer_id']]);if($c)$data=array_replace($data,$c);
            }
            if($table==='offer_coverage') {
                $scope=$data['scope']??$old['scope']??'';
                if($scope==='country'||$scope==='online'){$data['platform_city_id']=null;$data['platform_district_id']=null;}
                elseif($scope==='city')$data['platform_district_id']=null;
                if($scope==='online'){$data['country_code']=null;$data['fulfillment']='online';}
            }
            // Нельзя выбрать район другого города, фасовку другой модели или категорию другой площадки.
            foreach($data as $field=>$value)if($value!==null&&$value!==''&&$rel=$this->relations->relation($table,$field,$data+($old??[]))) {
                if($rel['table']==='@site_users'){Accounts::require($actor,'advertising.edit');if(!SiteUsers::exists($value))throw new FieldError([$field=>'Выберите существующего пользователя сайта.']);continue;}
                Accounts::require($actor,Registry::get($rel['table'])['group'].'.view');
                [$where,$args]=$this->relations->constraints($table,$field,$data+($old??[]));
                $where[]='r.'.$rel['key'].'=?';$args[]=$value;
                if(!$db->value('SELECT 1 FROM '.$rel['table'].' r WHERE '.implode(' AND ',$where).' LIMIT 1',$args))throw new FieldError([$field=>'Выберите подходящую запись: '.Registry::label($field).'.']);
            }
            if(in_array($table,['categories','platform_categories'],true)&&!empty($data['parent_id'])&&$old) {
                $ancestors=$db->all('WITH RECURSIVE parents(id,parent_id) AS (SELECT id,parent_id FROM '.$table.' WHERE id=? UNION SELECT c.id,c.parent_id FROM '.$table.' c JOIN parents p ON p.parent_id=c.id) SELECT id FROM parents',[(int)$data['parent_id']]);
                if(in_array((int)$old['id'],array_map('intval',array_column($ancestors,'id')),true))throw new FieldError(['parent_id'=>'Нельзя создать цикл вложенных категорий.']);
            }
            $saved=$this->editor->save($actor,$table,$key,$data,$etag,false,false);
            $row=$this->editor->row($table,$saved);$id=(int)($row['id']??0);
            if($categories!==null&&$spec=$this->categoriesSpec($table)) {
                Accounts::require($actor,'products.view');
                $this->sync($spec[0],$spec[1],$id,'category_id','categories',$categories);
            }
            if($pcategories!==null&&$table==='offers') {
                Accounts::require($actor,'platforms.view');
                $platform=$db->value('SELECT platform_id FROM seller_cards WHERE id=?',[$row['card_id']]);
                foreach($pcategories as $cid)if(!$db->value('SELECT 1 FROM platform_categories WHERE id=? AND platform_id=?',[$cid,$platform]))throw new FieldError(['_platform_categories'=>'Категория относится к другому маркетплейсу.']);
                $this->sync('offer_platform_categories','offer_id',$id,'platform_category_id','platform_categories',$pcategories);
            }
            if($gallery) {
                Accounts::require($actor,'media.edit');
                $photoTable=$table==='platforms'?'platform_photos':'photos';
                $field=match($table){'platforms'=>'platform_id','seller_cards'=>'card_id','products'=>'product_id','offers'=>'offer_id',default=>throw new FieldError(['_gallery'=>'В этом разделе нет галереи.'])};
                $used=array_map('intval',array_column($db->all('SELECT position FROM '.$photoTable.' WHERE '.$field.'=?',[$id]),'position'));
                $free=array_values(array_diff(range(0,$table==='products'?999:4),$used));
                if(count($gallery)>count($free))throw new FieldError(['_gallery'=>$table==='products'?'В галерее товара не более 1000 фотографий.':'В галерее может быть не более пяти фотографий.']);
                foreach($gallery as $i=>$uid){if(!Media::validUid($uid))throw new FieldError(['_gallery'=>'Некорректное изображение.']);(new Feed($db))->row($photoTable,[$field=>$id,'position'=>$free[$i],'photo_uid'=>$uid,'alt'=>$row['name']??$row['title']??'']);}
            }
            if($parserData!==null)$this->parser->save($actor,$id,$parserData,$parserText,$parserEtag);
            return $saved;
        });
        }finally{foreach(array_reverse($leases)as $lease)$lease->release();}
        $this->editor->auditSaved($actor,$table,$result,$old!==null,array_keys($input));
        (new Indexer($db))->refresh(false,200);
        return $result;
    }
    private function ids(mixed $value,string $field): array
    {
        if($value===null||$value==='')return [];
        if(!is_array($value)||count($value)>100)throw new FieldError([$field=>'Выберите не более 100 записей.']);
        foreach($value as $id)if(!is_scalar($id)||!ctype_digit((string)$id)||(int)$id<1)throw new FieldError([$field=>'Некорректный выбор.']);
        return array_values(array_unique(array_map('intval',$value)));
    }
    private function sync(string $table,string $owner,int $id,string $foreign,string $target,array $values): void
    {
        $db=$this->editor->db;
        if($values&&(int)$db->value('SELECT COUNT(*) FROM '.$target.' WHERE id IN('.Db::marks($values).')',$values)!==count($values))throw new FieldError([$foreign=>'Некоторые записи справочника удалены.']);
        $previous=array_map('intval',array_column($db->all('SELECT '.$foreign.' FROM '.$table.' WHERE '.$owner.'=?',[$id]),$foreign));
        foreach(array_diff($previous,$values)as $v)$db->run('DELETE FROM '.$table.' WHERE '.$owner.'=? AND '.$foreign.'=?',[$id,$v]);
        foreach(array_diff($values,$previous)as $v)$db->insert($table,[$owner=>$id,$foreign=>$v]);
    }
}
