<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** Административный JSONL. Таблицы, поля и схемы URL проверяются; HTTP-импорта из браузера нет. */
final class Feed
{
    public const TABLES=['platforms','platform_aliases','platform_endpoints','sellers','seller_cards','seller_platform_rules','seller_contacts',
        'products','product_variants','offers','offer_links','photos','countries','cities','city_aliases','districts','district_aliases','platform_cities','platform_districts','offer_coverage','seller_reviews','product_reviews','search_aliases','promotion_rules','packaging_units','categories','platform_categories','product_categories','seller_card_categories','offer_categories','offer_platform_categories','platform_photos','platform_packaging_units','platform_delivery_types'];
    public function __construct(private Db $db){}
    public function file(string $path): int
    {
        if(!is_file($path)||!is_readable($path))throw new RuntimeException('FEED_FILE');
        $fp=fopen($path,'r');if(!$fp)throw new RuntimeException('FEED_FILE');
        try{
            $n=$this->db->transaction(function()use($fp){
                $n=0;while(($line=fgets($fp,1048577))!==false){
                    if(strlen($line)>=1048576)throw new RuntimeException('FEED_LINE_TOO_LONG');
                    if(trim($line)==='')continue;$n++;
                    try{$row=json_decode($line,true,64,JSON_THROW_ON_ERROR);$this->row($row['table']??'', $row['data']??[]);}
                    catch(\Throwable $e){throw new RuntimeException('Строка JSONL '.$n.': '.$e->getMessage(),0,$e);}
                }
                return $n;
            });
        }finally{fclose($fp);}
        (new Indexer($this->db))->refresh(true);return $n;
    }
    public function row(string $table,array $data): int
    {
        if(!in_array($table,self::TABLES,true)||!$data)throw new RuntimeException('FEED_TABLE');
        $columns=array_column($this->db->all('PRAGMA table_info('.$table.')'),'name');
        if(array_diff(array_keys($data),$columns))throw new RuntimeException('FEED_UNKNOWN_COLUMN');
        foreach(['external_id','legacy_id','identity_key']as $key)if(isset($data[$key]))$data[$key]=(string)$data[$key];
        foreach(['alias','phrase']as $key)if(isset($data[$key]))$data[$key]=Text::key($data[$key]);
        $existing=isset($data['id'])&&in_array('id',$columns,true)?($this->db->one('SELECT * FROM '.$table.' WHERE id=?',[$data['id']])??[]):[];
        if($existing){unset($data['creation_source'],$data['created_by_admin_id']);}
        $effective=$data+$existing;
        // Принимаем исходную опечатку только на входе импорта; в базе одно каноническое значение.
        if(($data['availability_status']??'')==='aviabable')$data['availability_status']='available';
        if($table==='platform_endpoints'){
            if(isset($data['url']))$data['url']=DomainUrls::canonicalUrl((string)$data['url'])??$data['url'];
            $effective=$data+$existing;
            if(!empty($effective['parser_enabled'])){
                $origin=DomainUrls::domain((string)($effective['url']??''));
                if($origin===null)throw new RuntimeException('PARSER_DOMAIN_ONLY');
                $data['url']=$origin;$effective=$data+$existing;
            }
            if(($effective['visibility']??'public')==='parser'){$data['build_seller']=0;$data['build_offer']=0;$data['show_platform']=0;$effective=$data+$existing;}
            if(!Urls::http($effective['url']??''))throw new RuntimeException('INVALID_ENDPOINT_URL');
            if((!empty($effective['build_seller'])||!empty($effective['build_offer']))&&preg_match('/[?#]/',$effective['url']))throw new RuntimeException('ENDPOINT_BASE_WITH_QUERY');
        }
        foreach(['seller_path','offer_path']as $key)if(!empty($data[$key])&&!Urls::relative($data[$key]))throw new RuntimeException('INVALID_RELATIVE_PATH');
        if(in_array($table,['seller_contacts','offer_links'],true)&&isset($effective['value'])&&!Urls::contact($effective['value'],$effective['kind']??'web'))throw new RuntimeException('INVALID_CONTACT');
        foreach(['photo_uid','thumb_uid','logo_uid']as $key)if(!empty($data[$key])&&!Media::validUid($data[$key]))throw new RuntimeException('INVALID_IMAGE_UID');
        foreach(['created_at','updated_at','checked_at','verified_at','sales_checked_at']as $key)if(!empty($data[$key])){
            $time=strtotime($data[$key].(preg_match('/(?:Z|[+-]\d{2}:\d{2})$/',$data[$key])?'':' UTC'));
            if($time===false||$time>time()+60)throw new RuntimeException('INVALID_DATE');$data[$key]=gmdate('Y-m-d H:i:s',$time);
        }
        // Сроки кампании могут быть в будущем; публикационные даты — нет.
        foreach(['starts_at','ends_at'] as $key)if(!empty($data[$key])){
            if(!is_string($data[$key])||!preg_match('/^\d{4}-\d{2}-\d{2}/',$data[$key]))throw new RuntimeException('INVALID_DATE');
            $time=strtotime($data[$key].(preg_match('/(?:Z|[+-]\d{2}:\d{2})$/',$data[$key])?'':' UTC'));
            if($time===false)throw new RuntimeException('INVALID_DATE');$data[$key]=gmdate('Y-m-d H:i:s',$time);
        }
        if(isset($data['id'])&&$this->db->value('SELECT 1 FROM '.$table.' WHERE id=?',[$data['id']])){
            $id=(int)$data['id'];unset($data['id']);if($data){$set=implode(',',array_map(fn($k)=>$k.'=?',array_keys($data)));$this->db->run('UPDATE '.$table.' SET '.$set.' WHERE id=?',array_merge(array_values($data),[$id]));}
        }else{
            // Составной ключ правил позволяет безопасно повторять настройку площадки у продавца.
            if($table==='seller_platform_rules'){
                $this->db->run('INSERT INTO seller_platform_rules(seller_id,platform_id,enabled,priority_override,updated_at,is_edit_locked) VALUES(?,?,?,?,?,?) ON CONFLICT(seller_id,platform_id) DO UPDATE SET enabled=excluded.enabled,priority_override=excluded.priority_override,updated_at=excluded.updated_at,is_edit_locked=excluded.is_edit_locked',[$data['seller_id'],$data['platform_id'],$data['enabled']??1,$data['priority_override']??null,$data['updated_at']??gmdate('Y-m-d H:i:s'),$data['is_edit_locked']??0]);return 0;
            }
            $id=$this->db->insert($table,$data);
        }
        // Имя и код автоматически становятся поисковыми псевдонимами. Дополнительные формы задаются в базе.
        $aliasTable=match($table){'platforms'=>'platform_aliases','cities'=>'city_aliases','districts'=>'district_aliases',default=>null};
        if($aliasTable){
            $foreign=match($table){'platforms'=>'platform_id','cities'=>'city_id','districts'=>'district_id'};
            foreach(array_filter([$data['name']??null,$data['code']??null])as $alias)$this->db->run("INSERT OR IGNORE INTO $aliasTable($foreign,alias) VALUES(?,?)",[$id,Text::key($alias)]);
        }
        return $id;
    }
}
