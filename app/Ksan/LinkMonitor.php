<?php
declare(strict_types=1);
namespace App\Ksan;
use App\Ksan\Parser\{ConcurrentLinkProbe,ParserException,PrivateFiles};

/** Общая очередь всех сохранённых ссылок маркетплейсов, независимо от parser_enabled. */
final class LinkMonitor
{
    private \Closure $transport;
    private \Closure $clock;
    public function __construct(private Db $db,private array $config,?callable $transport=null,?callable $clock=null)
    {$this->transport=\Closure::fromCallable($transport??[new ConcurrentLinkProbe,'both']);$this->clock=\Closure::fromCallable($clock??'time');}
    public function fingerprint(array $e): string
    {return hash('sha256',$e['url']."\0dual-v1\0".implode(':',ConcurrentLinkProbe::options($this->config)));}
    public function health(array $e): ?array
    {
        $h=$this->db->one('SELECT * FROM platform_endpoint_health WHERE endpoint_id=?',[$e['id']]);
        return $h&&hash_equals($h['fingerprint'],$this->fingerprint($e))?$h:null;
    }
    public function fresh(?array $h): bool
    {return $h!==null&&!(int)$h['requested_at']&&(int)$h['retry_after']>($this->clock)()&&($h['status']!=='available'||(int)$h['valid_until']>($this->clock)());}
    public function due(?int $platform=null,bool $force=false,int $limit=0): array
    {
        $args=[];$where='';
        if($platform!==null){$where=' AND e.platform_id=?';$args[]=$platform;}
        // Возвращаем все включённые ссылки. Никакой скрытой границы 20/200 из v20.
        $rows=$this->db->all('SELECT e.* FROM platform_endpoints e WHERE e.check_enabled=1'.$where.' ORDER BY e.id',$args);
        $health=[];
        if(!$force)foreach($this->db->all('SELECT h.* FROM platform_endpoint_health h JOIN platform_endpoints e ON e.id=h.endpoint_id WHERE e.check_enabled=1'.$where,$args) as $h)$health[(int)$h['endpoint_id']]=$h;
        $out=[];
        foreach($rows as $e){
            $h=$health[(int)$e['id']]??null;
            if($h&&!hash_equals($h['fingerprint'],$this->fingerprint($e)))$h=null;
            if($force||!$this->fresh($h))$out[]=$e;
            if($limit>0&&count($out)>=$limit)break;
        }
        return $out;
    }
    public function request(int $id): void
    {
        $e=$this->db->one('SELECT * FROM platform_endpoints WHERE id=? AND check_enabled=1',[$id]);
        if(!$e)throw new ParserException('LINK_CHECK_DISABLED','Включите «Проверять доступность» в карточке ссылки.');
        if(DomainUrls::origin($e['url'])===null)throw new ParserException('DOMAIN_URL_INVALID','Проверяются только HTTP/HTTPS-ссылки.');
        $this->db->run("INSERT INTO platform_endpoint_health(endpoint_id,origin,fingerprint,status,requested_at) VALUES(?,?,?,'unknown',?) ON CONFLICT(endpoint_id) DO UPDATE SET requested_at=MAX(excluded.requested_at,platform_endpoint_health.requested_at+1)",[$id,DomainUrls::origin($e['url']),$this->fingerprint($e),($this->clock)()]);
    }
    public function checkOne(array $e,?callable $stop=null): array
    {
        $result=['status'=>'unknown','reason'=>'check_in_progress'];
        $this->run([$e],function($endpoint,$r)use(&$result){$result=$r;},$stop);
        return $result;
    }
    /** Результаты сохраняются по готовности, не после окончания всего списка. */
    public function run(array $endpoints,?callable $event=null,?callable $stop=null): array
    {
        $dir=PrivateFiles::directory(($this->config['root']??storage_path('app/private/ksan/parser')).'/domain-locks');
        $path=$dir.'/links-monitor.lock';if(is_link($path))throw new ParserException('DOMAIN_LOCK','Недопустимая блокировка проверки ссылок.');
        $lock=@fopen($path,'c');if(!$lock)throw new ParserException('DOMAIN_LOCK','Нет доступа к блокировке проверки ссылок.');@chmod($path,0600);
        if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new ParserException('LINK_CHECK_BUSY','Проверка ссылок уже выполняется. Готовые результаты доступны из кеша.');}
        $counts=['links'=>0,'requests'=>0,'available'=>0,'protected'=>0,'offline'=>0,'unknown'=>0,'dead'=>0];
        try{
            $urls=[];$groups=[];$requested=[];
            // Пакетное чтение, а не отдельный SELECT для каждой из тысяч ссылок.
            foreach(array_chunk(array_column($endpoints,'id'),400) as $ids)
                foreach($this->db->all('SELECT endpoint_id,requested_at FROM platform_endpoint_health WHERE endpoint_id IN ('.Db::marks($ids).')',$ids) as $h)$requested[(int)$h['endpoint_id']]=(int)$h['requested_at'];
            foreach($endpoints as $e){
                if(empty($e['check_enabled']))continue;
                $e['_requested_at']=$requested[(int)$e['id']]??0;
                $url=DomainUrls::canonicalUrl($e['url'])??$e['url'];$key=hash('sha256',$url);
                $urls[$key]=$url;$groups[$key][]=$e;
            }
            $counts['requests']=count($urls);
            ($this->transport)($urls,$this->config,function($key,$r)use(&$counts,$groups,$event){
                foreach($groups[$key] as $e){
                    $saved=$this->save($e,$r);$counts['links']++;$counts[$saved['status']]++;
                    if(!empty($saved['dead_at']))$counts['dead']++;
                    if($event)$event($e,$saved);
                }
            },$stop);
            return $counts;
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function save(array $e,array $result): array
    {
        if(!in_array($result['status']??'', ['available','protected','offline','unknown'],true)||!preg_match('/^[a-z_]{1,40}$/D',$result['reason']??''))
            throw new ParserException('DOMAIN_PROBE_INVALID','Некорректный результат проверки ссылки.');
        return $this->db->transaction(function()use($e,$result){
            $current=$this->db->one('SELECT * FROM platform_endpoints WHERE id=?',[$e['id']]);
            if(!$current||!$current['check_enabled']||$current['url']!==$e['url']||(int)$current['platform_id']!==(int)$e['platform_id'])return ['status'=>'unknown','reason'=>'settings_changed'];
            $old=$this->db->one('SELECT * FROM platform_endpoint_health WHERE endpoint_id=?',[$e['id']]);
            $now=($this->clock)();$interval=max(60,(int)($this->config['link_interval']??600));
            $deadInterval=max(60,(int)($this->config['link_dead_interval']??1800));$deadAfter=max(0,(int)($this->config['link_dead_after']??1800));
            $offline=$result['status']==='offline';$up=in_array($result['status'],['available','protected'],true);
            $since=$offline?($old['unavailable_since']??$now):null;
            $dead=$up?null:($old['dead_at']??null);
            if($offline&&$dead===null&&$now-(int)$since>=$deadAfter)$dead=$now;
            $next=$now+($dead!==null?$deadInterval:$interval);
            $row=['origin'=>DomainUrls::origin($e['url'])??'','fingerprint'=>$this->fingerprint($e),
                'status'=>$result['status'],'checked_at'=>$now,'available_at'=>$result['status']==='available'?$now:($old['available_at']??null),
                'valid_until'=>$result['status']==='available'?$now+max($interval+60,(int)($this->config['link_ttl']??900)):$next,
                'retry_after'=>$next,'http_code'=>$result['http_code']??null,'latency_ms'=>max(0,(int)($result['latency_ms']??0)),
                'reason'=>$result['reason'],'failures'=>$offline?1+(int)($old['failures']??0):0,
                'requested_at'=>($old['requested_at']??0)>(int)($e['_requested_at']??$now)?$old['requested_at']:0,
                'unavailable_since'=>$since,'dead_at'=>$dead,'proxy_port'=>$result['proxy_port']??null,
                'probe_attempts'=>max(0,(int)($result['probe_attempts']??0)),'check_url'=>$e['url'],'routes_json'=>$result['routes_json']??'{}'];
            $keys=array_keys($row);
            $this->db->run('INSERT INTO platform_endpoint_health(endpoint_id,'.implode(',',$keys).') VALUES('.Db::marks([$e['id'],...array_values($row)]).') ON CONFLICT(endpoint_id) DO UPDATE SET '.implode(',',array_map(fn($k)=>$k.'=excluded.'.$k,$keys)),[$e['id'],...array_values($row)]);
            if(($old['status']??'unknown')!==$row['status']||($old['dead_at']??null)!==$dead||($row['status']==='available'&&($old['valid_until']??0)<=$now))$this->db->run('UPDATE meta SET revision=revision+1 WHERE id=1');
            return ['endpoint_id'=>$e['id']]+$row;
        });
    }
}
