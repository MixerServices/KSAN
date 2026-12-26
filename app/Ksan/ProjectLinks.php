<?php
declare(strict_types=1);
namespace App\Ksan;

/** Explicitly approved KSAN addresses only. Never inferred from marketplace/parser hosts. */
final class ProjectLinks
{
    public function __construct(private Db $db) {}
    public function detects(string $message): bool
    {
        $s=Text::key($message);
        if(preg_match('/(?:зеркал|адрес|ссылк|домен|телеграм|onion|mirror|address|link|domain|telegram).*(?:ksan|ксан)|(?:ksan|ксан).*(?:зеркал|адрес|ссылк|домен|телеграм|onion|mirror|address|link|domain|telegram)/iu',$s))return true;
        if(preg_match('/^(?:(?:векса|vexa)[ ,:]+)?(?:покажи (?:твои|свои) (?:зеркала|адреса|ссылки)|show your (?:mirrors|links|addresses))[?! .]*$/iu',$s))return true;
        if(preg_match('/^(?:где (?:ты|вы) жив[её](?:шь|те)|твой адрес|where do you live)[?! .]*$/iu',$s))return true;
        foreach(preg_split('/\R/u',(new VexaContent($this->db))->settings()['mirror_triggers'])as $trigger)if(Text::key($trigger)!==''&&$s===Text::key($trigger))return true;
        return false;
    }
    public function available(): array
    {
        try {$rows=$this->db->all('SELECT uid,label_ru,label_en,kind,url,verified_at,valid_until FROM project_links WHERE enabled=1 AND available=1 AND (valid_until IS NULL OR valid_until>?) ORDER BY position,id',[time()]);}catch(\Throwable){return [];}
        return array_values(array_filter($rows,fn($r)=>Urls::http($r['url'])!==null));
    }
    public function result(string $message,int $variant=0): array
    {
        $links=$this->available();
        $texts=['Я живу здесь — сохраните удобный адрес, чтобы не потеряться. Ниже адреса KSAN.AI, разрешённые администрацией.',
            'У меня несколько адресов, а Векса одна. Вот доступные ссылки KSAN.AI из списка администрации.',
            'Переезжаем только по своим адресам. Здесь мои зеркала и проекты, которые администрация оставила доступными.'];
        $text=$links?L::t($texts[abs($variant)%count($texts)]):L::t('Сейчас у меня нет опубликованных дополнительных адресов. Не буду придумывать зеркала — остаёмся здесь.');
        return ['paragraphs'=>[['text'=>$text,'sources'=>[]]],'cards'=>[],'notices'=>[],'project_links'=>$links,
            'project_variant'=>abs($variant)%3,'mode'=>'offline','mode_reason'=>'local_service','response_source'=>'project_links','locale'=>L::locale(),'cache'=>['hit'=>false,'scope'=>'private','ai_calls'=>0]];
    }
    public function redirect(string $uid): ?string
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$uid))return null;
        $row=$this->db->one('SELECT url FROM project_links WHERE uid=? AND enabled=1 AND available=1 AND (valid_until IS NULL OR valid_until>?)',[$uid,time()]);
        return $row&&Urls::http($row['url'])?Urls::tracked($row['url']):null;
    }
    public function save(array $input,int $actor): int
    {
        $id=(int)($input['id']??0);$url=trim((string)($input['url']??''));
        if(!Urls::http($url))throw new \RuntimeException('PROJECT_URL');
        $kind=(string)($input['kind']??'');if(!in_array($kind,['web','onion','telegram','project','other'],true))throw new \RuntimeException('PROJECT_KIND');
        $label=trim((string)($input['label_ru']??''));$en=trim((string)($input['label_en']??''));
        if($label===''||strlen($label)>240||strlen($en)>240)throw new \RuntimeException('PROJECT_LABEL');
        return $this->db->transaction(function()use($id,$input,$actor,$url,$kind,$label,$en){
            $old=$id?$this->db->one('SELECT * FROM project_links WHERE id=?',[$id]):null;
            if($id&&(!$old||!hash_equals(Text::hash($old),(string)($input['etag']??''))))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
            $available=!empty($input['available'])?1:0;$hours=(int)($input['ttl_hours']??0);
            if($hours<0||$hours>8760)throw new \RuntimeException('PROJECT_TTL');
            $row=['label_ru'=>$label,'label_en'=>$en?:$label,'kind'=>$kind,'url'=>$url,'enabled'=>!empty($input['enabled'])?1:0,'available'=>$available,
                'verified_at'=>$available?time():null,'valid_until'=>$available&&$hours?time()+$hours*3600:null,
                'position'=>max(0,min(10000,(int)($input['position']??0))),'updated_by'=>$actor,'updated_at'=>time()];
            if($old){$sql=[];foreach(array_keys($row)as $k)$sql[]=$k.'=?';$this->db->run('UPDATE project_links SET '.implode(',',$sql).' WHERE id=?',[...array_values($row),$id]);return $id;}
            return $this->db->insert('project_links',['uid'=>bin2hex(random_bytes(16)),...$row]);
        });
    }
}
