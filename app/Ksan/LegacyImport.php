<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** Одноразовый перенос в отдельный пустой каталог. Источник открывается только для чтения. */
final class LegacyImport
{
    public function __construct(private Db $target){}
    private function date(mixed $v): ?string
    {
        if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2}/',$v))return null;
        $t=strtotime($v.(preg_match('/(?:Z|[+-]\d{2}:\d{2})$/',$v)?'':' UTC'));
        return $t!==false&&$t<=time()?gmdate('Y-m-d H:i:s',$t):null;
    }
    public function run(Db $source,string $fingerprint,bool $dry=false): array
    {
        $tables=array_column($source->all("SELECT name FROM sqlite_master WHERE type='table'"),'name');
        if(array_diff(['cards_list','category','cards_comments'],$tables))throw new RuntimeException('EXPECTED_ORIGINAL_LEGACY_SCHEMA');
        $report=['cards'=>(int)$source->value('SELECT COUNT(*) FROM cards_list'),'comments'=>(int)$source->value('SELECT COUNT(*) FROM cards_comments'),'source_changed'=>false];
        if($dry)return $report;
        $old=$this->target->value("SELECT fingerprint FROM imports WHERE source_key='legacy'");
        if($old===$fingerprint)return $report+['skipped'=>true];
        if((int)$this->target->value('SELECT COUNT(*) FROM sellers')>0)throw new RuntimeException('IMPORT_REQUIRES_EMPTY_TARGET');
        $source->transaction(function()use($source,$fingerprint,&$report){
            $this->target->transaction(function()use($source,$fingerprint,&$report){
                $now=gmdate('Y-m-d H:i:s');
                $platform=$this->target->insert('platforms',['creation_source'=>'legacy','code'=>'legacy','name'=>'Импортированный каталог','description'=>'Исходная площадка отзывов не указана. Адреса продавцов перенесены как самостоятельные контакты.','status'=>'published']);
                $this->target->insert('platform_aliases',['platform_id'=>$platform,'alias'=>'импортированный каталог']);
                $categories=[];$canonicalCategories=[];
                foreach($source->all('SELECT name,url FROM category')as $x){
                    $categories[$x['url']]=$x['name'];$code='legacy-'.substr(hash('sha256',(string)$x['url']),0,20);
                    $this->target->run('INSERT OR IGNORE INTO categories(code,name) VALUES(?,?)',[$code,$x['name']]);
                    $canonicalCategories[$x['url']]=(int)$this->target->value('SELECT id FROM categories WHERE code=?',[$code]);
                    $this->target->run('INSERT OR IGNORE INTO platform_categories(platform_id,external_id,name,category_id,confirmed) VALUES(?,?,?,?,1)',[$platform,(string)$x['url'],$x['name'],$canonicalCategories[$x['url']]]);
                }
                $map=[];$last=-1;
                while($rows=$source->all('SELECT * FROM cards_list WHERE id>? ORDER BY id LIMIT 500',[$last])){
                    foreach($rows as $row){
                        $last=(int)$row['id'];$status=$row['status']==='active'?'published':'hidden';
                        $seller=$this->target->insert('sellers',['creation_source'=>'legacy','canonical_name'=>(string)$row['name'],'status'=>$status,'merge_origin'=>'import','created_at'=>$this->date($row['created_at']??null),'updated_at'=>$this->date($row['updated_at']??null)]);
                        $cats=json_decode($row['cats']??'[]',true);$catNames=[];foreach(is_array($cats)?$cats:[]as $cat)$catNames[]=$categories[$cat]??$cat;
                        $card=$this->target->insert('seller_cards',['creation_source'=>'legacy','seller_id'=>$seller,'platform_id'=>$platform,'external_id'=>(string)$last,'legacy_source'=>'legacy','legacy_id'=>(string)$last,'name'=>(string)$row['name'],'description'=>(string)($row['description']??''),'categories_text'=>implode(' ',$catNames),'status'=>$status,'recommendation_count'=>max(0,(int)($row['recommendation']??0)),'views'=>max(0,(int)($row['views']??0)),'created_at'=>$this->date($row['created_at']??null),'updated_at'=>$this->date($row['updated_at']??null)]);$map[$last]=$card;
                        foreach(is_array($cats)?$cats:[]as $cat)if(is_scalar($cat)&&isset($canonicalCategories[$cat]))$this->target->run('INSERT OR IGNORE INTO seller_card_categories(card_id,category_id) VALUES(?,?)',[$card,$canonicalCategories[$cat]]);
                        $links=json_decode($row['links']??'{}',true);
                        foreach(is_array($links)?$links:[]as $url=>$info){
                            if(!is_string($url))continue;
                            if(!preg_match('~^[a-z][a-z0-9+.-]*:~i',$url))$url='https://'.$url;
                            if(!Urls::http($url))continue;
                            $this->target->insert('seller_contacts',['seller_id'=>$seller,'card_id'=>$card,'platform_id'=>$platform,'kind'=>'web','label'=>is_array($info)?($info['name']??parse_url($url,PHP_URL_HOST)):'Сайт продавца','value'=>$url,'status'=>'published','verified_at'=>null]);
                        }
                        // Старые URL фото не скачиваются: импортируйте файлы отдельно через ksan:media-import.
                    }
                }
                $last=0;$orphans=0;
                // В первоначальной схеме ID комментария необязателен; rowid нужен только для миграционного ключа.
                while($rows=$source->all('SELECT rowid AS source_rowid,* FROM cards_comments WHERE rowid>? ORDER BY rowid LIMIT 500',[$last])){
                    foreach($rows as $x){
                        $last=(int)$x['source_rowid'];if(!isset($map[$x['card_id']])){$orphans++;continue;}
                        $rating=is_numeric($x['stars']??null)&&$x['stars']>=1&&$x['stars']<=5?(float)$x['stars']:null;
                        $this->target->insert('seller_reviews',['card_id'=>$map[$x['card_id']],'external_id'=>'legacy:'.$last,'rating'=>$rating,'summary'=>$x['impression']??'','body'=>$x['review']??'','positive'=>$x['positive']??'','negative'=>$x['negative']??'','recommended'=>match($x['recommendation']??null){'yes'=>1,'no'=>0,default=>null},'status'=>($x['moderate']??'')==='yes'?'published':'pending','created_at'=>$this->date($x['created_at']??null),'updated_at'=>$this->date($x['updated_at']??null),'imported_at'=>$now]);
                    }
                }
                $report['orphan_comments']=$orphans;
                $this->target->insert('imports',['source_key'=>'legacy','fingerprint'=>$fingerprint,'created_at'=>$now]);
            });
        },false);
        (new Indexer($this->target))->refresh(true);return $report;
    }
}
