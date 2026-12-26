<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,Text};

/** Справочники формы: только белый список, ограниченная выборка, названия вместо ID. */
final class Relations
{
    private array $columns=[];
    private array $foreign=[];
    public function __construct(private Db $db) {}
    public function columns(string $table): array
    {
        Registry::get($table);
        return $this->columns[$table]??=$this->db->all('PRAGMA table_info('.$table.')');
    }
    public function relation(string $table,string $field,array $context=[]): ?array
    {
        Registry::get($table);
        foreach($this->foreign[$table]??=$this->db->all('PRAGMA foreign_key_list('.$table.')') as $fk)
            if($fk['from']===$field&&isset(Registry::tables()[$fk['table']]))return ['table'=>$fk['table'],'key'=>$fk['to']];
        if($table==='promotion_rules'&&$field==='audience_user_id')return ['table'=>'@site_users','key'=>'id'];
        if($field==='_cards')return ['table'=>'seller_cards','key'=>'id'];
        if($field==='_categories')return ['table'=>'categories','key'=>'id'];
        if($field==='_platform_categories'&&$table==='offers')return ['table'=>'platform_categories','key'=>'id'];
        if($field==='unit')return ['table'=>'packaging_units','key'=>'symbol'];
        if($table==='promotion_rules'&&$field==='target_id') {
            $target=match($context['target_type']??''){ 'seller'=>'sellers','platform'=>'platforms','product'=>'products','offer'=>'offers',default=>null};
            if($target)return ['table'=>$target,'key'=>'id'];
        }
        // Promotion categories are source text, not an internal canonical dictionary.
        return null;
    }
    public function labelExpression(string $table,string $a='r'): string
    {
        return match($table) {
            'seller_cards'=>"$a.name || ' · ' || COALESCE((SELECT name FROM platforms WHERE id=$a.platform_id),'')",
            'offers'=>"$a.title || ' · ' || COALESCE((SELECT c.name || ' / ' || p.name FROM seller_cards c JOIN platforms p ON p.id=c.platform_id WHERE c.id=$a.card_id),'')",
            'product_variants'=>"COALESCE((SELECT name FROM products WHERE id=$a.product_id),'') || ' · ' || $a.name",
            'cities'=>"$a.name || CASE WHEN $a.region<>'' THEN ' · ' || $a.region ELSE '' END || ' · ' || COALESCE((SELECT name FROM countries WHERE code=$a.country_code),'')",
            'districts'=>"$a.name || ' · ' || COALESCE((SELECT name FROM cities WHERE id=$a.city_id),'')",
            'platform_cities'=>"$a.name || ' · ' || COALESCE((SELECT name FROM platforms WHERE id=$a.platform_id),'')",
            'platform_districts'=>"$a.name || ' · ' || COALESCE((SELECT name FROM platform_cities WHERE id=$a.platform_city_id),'')",
            'platform_categories'=>"$a.name || ' · ' || COALESCE((SELECT name FROM platforms WHERE id=$a.platform_id),'')",
            'platform_packaging_units'=>"$a.name || ' (' || $a.symbol || ') · ' || COALESCE((SELECT name FROM platforms WHERE id=$a.platform_id),'')",
            'platform_products'=>"COALESCE((SELECT name FROM products WHERE id=$a.product_id),'Товар') || ' · ID ' || $a.external_id",
            'inventory_scans'=>"'Снимок ' || $a.id || ' · ' || COALESCE((SELECT name FROM seller_cards WHERE id=$a.card_id),'')",
            'parser_sync_runs'=>"'Синхронизация ' || $a.id || ' · ' || $a.mode || ' · ' || $a.status",
            'platform_delivery_types'=>"$a.name || ' · ' || COALESCE((SELECT name FROM platforms WHERE id=$a.platform_id),'')",
            'packaging_units'=>"$a.name || ' (' || $a.symbol || ')'",
            'media_assets'=>"COALESCE(NULLIF($a.display_name,''),'Изображение') || ' · ' || $a.width || ' × ' || $a.height",
            'sellers'=>"$a.canonical_name",
            default=>$this->genericLabel($table,$a),
        };
    }
    private function genericLabel(string $table,string $a): string
    {
        $names=array_column($this->columns($table),'name');
        foreach(['name','title','label','alias','summary','author','phrase','code','value']as $name)if(in_array($name,$names,true))return "$a.$name";
        return "'Запись'";
    }
    /** Зависимые справочники не смешивают города/районы разных площадок. */
    public function constraints(string $source,string $field,array $c): array
    {
        $r=$this->relation($source,$field,$c);if(!$r)return [[],[]];
        $target=$r['table'];$clauses=[];$args=[];
        $add=function($sql,$value)use(&$clauses,&$args){if($value!==null&&$value!==''){$clauses[]=$sql;$args[]=$value;}};
        if($target==='media_assets')$clauses[]='r.enabled=1 AND r.deleted_at IS NULL';
        if($target==='cities')$add('r.country_code=?',$c['country_code']??null);
        if($target==='districts') {
            $city=$c['city_id']??null;
            if($source==='platform_districts'&&!empty($c['platform_city_id']))$city=$this->db->value('SELECT city_id FROM platform_cities WHERE id=?',[(int)$c['platform_city_id']]);
            if($source==='platform_districts'&&!$city)$clauses[]='0=1';
            $add('r.city_id=?',$city);
        }
        if(in_array($target,['platform_cities','platform_categories','platform_delivery_types','platform_packaging_units'],true)) {
            $platform=$c['platform_id']??null;
            if(!$platform&&!empty($c['card_id']))$platform=$this->db->value('SELECT platform_id FROM seller_cards WHERE id=?',[(int)$c['card_id']]);
            if(!$platform&&!empty($c['offer_id']))$platform=$this->db->value('SELECT c.platform_id FROM offers o JOIN seller_cards c ON c.id=o.card_id WHERE o.id=?',[(int)$c['offer_id']]);
            $add('r.platform_id=?',$platform);
        }
        if($target==='platform_districts')$add('r.platform_city_id=?',$c['platform_city_id']??null);
        if($target==='seller_cards'){$add('r.platform_id=?',$c['platform_id']??null);$add('r.seller_id=?',$c['seller_id']??null);
            if($source==='sellers'&&in_array($field,['profile_card_id','photo_card_id'],true)){if(empty($c['id']))$clauses[]='0=1';else $add('r.seller_id=?',(int)$c['id']);}}
        if($target==='product_variants')$add('r.product_id=?',$c['product_id']??null);
        if($target==='offers'){$add('r.card_id=?',$c['card_id']??null);$add('r.product_id=?',$c['product_id']??null);}
        if(in_array($source,['categories','platform_categories'],true)&&$field==='parent_id'&&!empty($c['id']))$add('r.id<>?',(int)$c['id']);
        return [$clauses,$args];
    }
    public function options(array $actor,string $source,string $field,string $q='',array $context=[],array $selected=[],int $page=1): array
    {
        Accounts::require($actor,Registry::get($source)['group'].'.view');
        $r=$this->relation($source,$field,$context);if(!$r)return ['items'=>[],'more'=>false];
        if($r['table']==='@site_users')return SiteUsers::options($actor,$q,$selected,$page);
        Accounts::require($actor,Registry::get($r['table'])['group'].'.view');
        [$where,$args]=$this->constraints($source,$field,$context);
        $expr=$this->labelExpression($r['table']);
        if(trim($q)!==''){$where[]='ksan_fold('.$expr.') LIKE ?';$args[]='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],Text::key(Text::cut($q,100))).'%';$where[count($where)-1].=" ESCAPE '\\'";}
        $base=' FROM '.$r['table'].' r';$filter=$where?' WHERE '.implode(' AND ',$where):'';
        $limit=30;$offset=(max(1,min(10000,$page))-1)*$limit;
        $items=$this->db->all('SELECT r.'.$r['key'].' AS value,'.$expr.' AS label'.$base.$filter.' ORDER BY '.$expr.',r.'.$r['key'].' LIMIT 31 OFFSET '.$offset,$args);
        $more=count($items)>$limit;$items=array_slice($items,0,$limit);
        if($selected&&$q==='') {
            $selected=array_slice(array_values(array_filter($selected,fn($v)=>is_scalar($v)&&$v!==''&&$v!==null)),0,100);
            if($selected){
                $extra=$this->db->all('SELECT r.'.$r['key'].' AS value,'.$expr.' AS label'.$base.' WHERE r.'.$r['key'].' IN('.Db::marks($selected).')', $selected);
                foreach($extra as $item)if(!in_array((string)$item['value'],array_map('strval',array_column($items,'value')),true))$items[]=$item;
            }
        }
        return compact('items','more');
    }
    public function labels(string $table,array $rows,array $actor): array
    {
        if(!$rows)return [];$out=[];
        foreach(array_column($this->columns($table),'name')as $field) {
            if(!$r=$this->relation($table,$field))continue;
            if($r['table']==='@site_users')continue;
            if(!Accounts::allowed($actor,Registry::get($r['table'])['group'].'.view'))continue;
            $values=array_values(array_unique(array_filter(array_column($rows,$field),fn($v)=>$v!==null&&$v!=='')));
            if(!$values)continue;
            $items=$this->db->all('SELECT r.'.$r['key'].' AS value,'.$this->labelExpression($r['table']).' AS label FROM '.$r['table'].' r WHERE r.'.$r['key'].' IN('.Db::marks($values).')',$values);
            $out[$field]=array_column($items,'label','value');
        }
        return $out;
    }
}
