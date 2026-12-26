<?php
declare(strict_types=1);
namespace App\Ksan;

/** Plain public text, never executable templates. Stored separately from AI instructions. */
final class VexaContent
{
    public function __construct(private Db $db) {}
    public static function definitions(): array
    {
        static $items;
        return $items??=json_decode((string)file_get_contents(resource_path('ksan/vexa-texts.json')),true,64,JSON_THROW_ON_ERROR);
    }
    public static function placeholders(string $text): array
    {
        preg_match_all('/(?<![\pL\pN]):([a-z][a-z0-9_]*)/u',$text,$m);$out=array_values(array_unique($m[1]));sort($out);return $out;
    }
    public function overrides(): array
    {
        $out=['ru'=>[],'en'=>[]];$defs=self::definitions();
        try {$rows=$this->db->all('SELECT text_key,locale,content FROM vexa_texts');}catch(\Throwable){return $out;}
        foreach($rows as $r)if(isset($defs[$r['text_key']],$out[$r['locale']]))$out[$r['locale']][$defs[$r['text_key']]['source']]=$r['content'];
        return $out;
    }
    public function entries(string $query='',string $section=''): array
    {
        $values=[];foreach($this->db->all('SELECT * FROM vexa_texts')as $r)$values[$r['text_key']][$r['locale']]=$r['content'];
        $out=[];$q=Text::key($query);
        foreach(self::definitions()as $id=>$d){
            if($section!==''&&($d['section']??'chat')!==$section)continue;
            $d['id']=$id;$d['values']=$values[$id]??[];ksort($d['values']);$d['etag']=Text::hash($d['values']);
            if($q!==''&&!str_contains(Text::key(Text::json($d)),$q))continue;
            $out[]=$d;
        }
        return $out;
    }
    /** Save only submitted rows, with optimistic locking and exact placeholder sets. */
    public function save(array $rows,int $actor): int
    {
        if(count($rows)>30)throw new \RuntimeException('TEXT_LIMIT');$defs=self::definitions();
        return $this->db->transaction(function()use($rows,$defs,$actor){
            foreach($rows as $id=>$row){
                if(!isset($defs[$id])||!is_array($row))throw new \RuntimeException('TEXT_KEY');
                $current=[];foreach($this->db->all('SELECT locale,content FROM vexa_texts WHERE text_key=?',[$id])as $r)$current[$r['locale']]=$r['content'];
                ksort($current);if(!hash_equals(Text::hash($current),(string)($row['etag']??'')))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
                foreach(['ru','en']as $locale){
                    $content=$row[$locale]??'';if(!is_string($content)||preg_match_all('/./us',$content)>400||strlen($content)>1600||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$content))throw new \RuntimeException('TEXT_VALUE');
                    // Empty resets a single language, not the whole row. Whitespace around phrase fragments is meaningful.
                    if(trim($content)===''){$this->db->run('DELETE FROM vexa_texts WHERE text_key=? AND locale=?',[$id,$locale]);continue;}
                    $default=(string)($defs[$id][$locale]??$defs[$id]['source']);
                    if(preg_match('/^\s/u',$default))$content=' '.ltrim($content);
                    if(preg_match('/\s$/u',$default))$content=rtrim($content).' ';
                    if(self::placeholders($content)!==self::placeholders($defs[$id]['source']))throw new \RuntimeException('TEXT_PLACEHOLDERS');
                    $this->db->run('INSERT INTO vexa_texts(text_key,locale,content,updated_by,updated_at) VALUES(?,?,?,?,?) ON CONFLICT(text_key,locale) DO UPDATE SET content=excluded.content,updated_by=excluded.updated_by,updated_at=excluded.updated_at',[$id,$locale,$content,$actor,time()]);
                }
            }
            return count($rows);
        });
    }
    public function settings(): array
    {
        $out=['extra_label_ru'=>'','extra_label_en'=>'','extra_url'=>'','mirror_triggers'=>"покажи зеркала ксана\nгде живет векса\nадреса ksan\nshow ksan mirrors\nwhere does vexa live"];
        try {foreach($this->db->all('SELECT key,value FROM vexa_site_settings')as $r)if(array_key_exists($r['key'],$out))$out[$r['key']]=$r['value'];}catch(\Throwable){}
        // /about was the old bundled page, not an operator-defined external destination.
        if(in_array($out['extra_url'],['/about','/about/'],true))$out['extra_url']='';
        return $out;
    }
    public function saveSettings(array $input,int $actor,string $etag): void
    {
        $this->db->transaction(function()use($input,$actor,$etag){
            if(!hash_equals(Text::hash($this->settings()),$etag))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
            foreach(array_keys($this->settings())as $key){
                $v=$input[$key]??'';if(!is_string($v)||strlen($v)>($key==='mirror_triggers'?4000:500))throw new \RuntimeException('TEXT_VALUE');
                $v=trim($v);if($key==='extra_url'&&$v!==''&&!Urls::http($v)&&!Urls::relative($v))throw new \RuntimeException('PROJECT_URL');
                $this->db->run('INSERT INTO vexa_site_settings(key,value,updated_by,updated_at) VALUES(?,?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_by=excluded.updated_by,updated_at=excluded.updated_at',[$key,$v,$actor,time()]);
            }
        });
    }
    public function fingerprint(): string {return Text::hash([$this->overrides(),$this->settings()]);}
}
