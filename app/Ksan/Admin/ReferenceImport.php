<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,Text};

/** One-time root bootstrap from a marketplace. Never overwrites a nonempty dictionary. */
final class ReferenceImport
{
    public const TYPES=['cities'=>'Города','districts'=>'Районы','categories'=>'Категории и подкатегории','units'=>'Единицы измерения и упаковки'];
    private const TARGET=['cities'=>'cities','districts'=>'districts','categories'=>'categories','units'=>'packaging_units'];
    public function __construct(private Db $db) {}
    private function root(array $actor):void{if(empty($actor['is_root']))throw new \RuntimeException('ADMIN_FORBIDDEN');}
    public function counts():array{$out=[];foreach(self::TARGET as $key=>$table)$out[$key]=(int)$this->db->value('SELECT COUNT(*) FROM '.$table);return $out;}
    private function source(string $kind,int $platform):array
    {
        $sql=match($kind){
            'cities'=>'SELECT * FROM platform_cities WHERE platform_id=? ORDER BY id LIMIT 50001',
            'districts'=>'SELECT d.*,c.city_id AS parent_city_id,c.confirmed AS parent_confirmed,c.name AS parent_name,local.id AS existing_city_id,local.is_edit_locked AS parent_locked FROM platform_districts d JOIN platform_cities c ON c.id=d.platform_city_id LEFT JOIN cities local ON local.id=c.city_id WHERE c.platform_id=? ORDER BY c.id,d.id LIMIT 50001',
            'categories'=>'SELECT * FROM platform_categories WHERE platform_id=? ORDER BY id LIMIT 50001',
            'units'=>'SELECT * FROM platform_packaging_units WHERE platform_id=? ORDER BY id LIMIT 50001',default=>throw new \RuntimeException('REFERENCE_TYPE')};
        $rows=$this->db->all($sql,[$platform]);
        if($kind==='units'){
            $known=array_fill_keys(array_map(fn($r)=>Text::key($r['symbol']),$rows),true);
            foreach($this->db->all("SELECT DISTINCT o.unit FROM offers o JOIN seller_cards c ON c.id=o.card_id WHERE c.platform_id=? AND trim(o.unit)<>'' ORDER BY o.unit LIMIT 50001",[$platform]) as $o){
                if(isset($known[Text::key($o['unit'])]))continue;$known[Text::key($o['unit'])]=true;
                $rows[]=['id'=>null,'external_id'=>'offer-'.substr(hash('sha256',$o['unit']),0,20),'name'=>$o['unit'],'symbol'=>$o['unit'],'dimension'=>'other','base_multiplier'=>1,'unit_id'=>null,'confirmed'=>0,'is_edit_locked'=>0,'inferred'=>true];
            }
        }
        if(count($rows)>50000)throw new \RuntimeException('REFERENCE_LIMIT');
        return $rows;
    }
    public function preview(array $actor,string $kind,int $platform,?string $country=null):array
    {
        $this->root($actor);if(!isset(self::TARGET[$kind]))throw new \RuntimeException('REFERENCE_TYPE');
        $p=$this->db->one('SELECT id,name,is_edit_locked FROM platforms WHERE id=?',[$platform]);if(!$p)throw new \RuntimeException('REFERENCE_PLATFORM');
        $rows=$this->source($kind,$platform);$count=(int)$this->db->value('SELECT COUNT(*) FROM '.self::TARGET[$kind]);$errors=[];
        if($count>0)$errors[]='Локальный справочник уже заполнен. Импорт допускается только в полностью пустой справочник.';
        if(!$rows)$errors[]='В базе нет исходных записей этой площадки. Сначала загрузите их сканером или добавьте в её справочник.';
        if($p['is_edit_locked'])$errors[]='Маркетплейс защищён от изменений.';
        if($kind==='cities'&&($country===null||!$this->db->value('SELECT 1 FROM countries WHERE code=?',[$country])))$errors[]='Выберите страну для городов. Страну не определяем по названию автоматически.';
        $seen=[];$byId=array_column($rows,null,'id');$ordered=[];
        foreach($rows as $row){
            if($row['is_edit_locked'])$errors[]='Одна из исходных записей защищена от изменений.';
            if(trim($row['name'])==='')$errors[]='У исходной записи нет названия.';
            if($kind==='districts'&&(!$row['parent_city_id']||!$row['parent_confirmed']||!$row['existing_city_id']||$row['parent_locked']))$errors[]='Сначала импортируйте или подтвердите соответствие всех родительских городов.';
            $key=match($kind){'categories'=>($row['parent_id']??'root').':'.Text::key($row['name']),'districts'=>($row['parent_city_id']??'missing').':'.Text::key($row['name']),'units'=>Text::key($row['symbol']),default=>Text::key($row['name'])};
            if(isset($seen[$key]))$errors[]='Есть одинаковые названия внутри одного родителя (или одинаковые единицы). Проверьте источник: автоматическое объединение отключено.';$seen[$key]=true;
        }
        if($kind==='categories'){
            // Linear topological order: parent may appear after child in the source.
            $children=[];$queue=[];
            foreach($byId as $id=>$row){if($row['parent_id']===null)$queue[]=$id;else $children[$row['parent_id']][]=$id;}
            for($i=0;$i<count($queue);$i++){$id=$queue[$i];$ordered[$id]=$byId[$id];foreach($children[$id]??[]as $child)$queue[]=$child;}
            $pending=array_diff_key($byId,$ordered);
            if($pending)$errors[]='Нарушена иерархия категорий: цикл или родитель с другой площадки.';
            $rows=array_values($ordered+$pending);
        }
        $errors=array_values(array_unique($errors));
        return ['kind'=>$kind,'platform'=>$p,'country'=>$country,'count'=>count($rows),'local_count'=>$count,'rows'=>$rows,'errors'=>$errors,
            'etag'=>Text::hash([$kind,$platform,$country,$count,$p,$rows]),'ready'=>!$errors];
    }
    public function apply(array $actor,string $kind,int $platform,?string $country,string $etag):array
    {
        $this->root($actor);
        return $this->db->transaction(function()use($actor,$kind,$platform,$country,$etag){
            $p=$this->preview($actor,$kind,$platform,$country);
            if(!hash_equals($p['etag'],$etag))throw new \RuntimeException('REFERENCE_CHANGED');
            if(!$p['ready'])throw new \RuntimeException('REFERENCE_BLOCKED');
            $map=[];$created=0;$now=gmdate('Y-m-d H:i:s');
            foreach($p['rows'] as $r){
                if($kind==='cities'){
                    $id=$this->db->insert('cities',['country_code'=>$country,'name'=>$r['name'],'region'=>'']);
                    $this->db->run('UPDATE platform_cities SET city_id=?,confirmed=1 WHERE id=?',[$id,$r['id']]);
                }elseif($kind==='districts'){
                    $id=$this->db->insert('districts',['city_id'=>(int)$r['parent_city_id'],'name'=>$r['name']]);
                    $this->db->run('UPDATE platform_districts SET district_id=?,confirmed=1 WHERE id=?',[$id,$r['id']]);
                }elseif($kind==='categories'){
                    $parent=$r['parent_id']!==null?($map[$r['parent_id']]??throw new \RuntimeException('REFERENCE_PARENT')):null;
                    $id=$this->db->insert('categories',['code'=>'mp-'.$platform.'-category-'.$r['id'],'name'=>$r['name'],'parent_id'=>$parent,'created_at'=>$now,'updated_at'=>$now]);$map[$r['id']]=$id;
                    $this->db->run('UPDATE platform_categories SET category_id=?,confirmed=1 WHERE id=?',[$id,$r['id']]);
                }else{
                    $id=$this->db->insert('packaging_units',['code'=>'mp-'.$platform.'-unit-'.substr(hash('sha256',$r['external_id']),0,16),'name'=>$r['name'],'symbol'=>$r['symbol'],'dimension'=>$r['dimension'],'base_multiplier'=>$r['base_multiplier'],'created_at'=>$now,'updated_at'=>$now]);
                    if($r['id']!==null)$this->db->run('UPDATE platform_packaging_units SET unit_id=?,confirmed=1 WHERE id=?',[$id,$r['id']]);
                    // Unit semantics are not inferred from an abbreviation; no product quantities change.
                }
                $created++;
            }
            return ['created'=>$created,'kind'=>$kind,'platform'=>$platform];
        });
    }
}
