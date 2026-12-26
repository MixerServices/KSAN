<?php
declare(strict_types=1);
namespace App\Ksan;
use App\Ksan\Parser\{DomainProbe,ParserException,PrivateFiles,ProxySettings,ProbeRoutes};

/** Выбор домена и общий кеш проверок для CLI/очереди. Публичный HTTP читает только результаты. */
final class MarketplaceDomains
{
    private \Closure $transport;
    private \Closure $clock;
    private ?\Closure $shuffle;
    public function __construct(private Db $db,private array $config,?callable $transport=null,?callable $clock=null,?callable $shuffle=null)
    {
        $this->transport=\Closure::fromCallable($transport??[new DomainProbe,'both']);$this->clock=\Closure::fromCallable($clock??'time');
        $this->shuffle=$shuffle===null?null:\Closure::fromCallable($shuffle);
    }
    /** Публичность и разрешение сканера независимы. Неизвестный/устаревший результат не считается доступностью. */
    public static function publicSql(string $alias='e'): string
    {
        if(!preg_match('/^[a-z_]+$/D',$alias))throw new \InvalidArgumentException('SQL_ALIAS');
        $legacy="(NOT EXISTS(SELECT 1 FROM platform_endpoints dm WHERE dm.platform_id=$alias.platform_id AND dm.parser_enabled=1 AND (lower(substr($alias.url,1,length(dm.url)))=dm.url AND (length($alias.url)=length(dm.url) OR substr($alias.url,length(dm.url)+1,1) IN ('/','?','#')))) OR EXISTS(SELECT 1 FROM platform_endpoint_health dh JOIN platform_endpoints dm ON dm.id=dh.endpoint_id WHERE dm.platform_id=$alias.platform_id AND dm.parser_enabled=1 AND dm.availability_status='available' AND dm.status IN ('pending','published') AND (lower(substr($alias.url,1,length(dm.url)))=dm.url AND (length($alias.url)=length(dm.url) OR substr($alias.url,length(dm.url)+1,1) IN ('/','?','#'))) AND dh.origin=dm.url AND dh.status='available' AND dh.valid_until>CAST(strftime('%s','now') AS INTEGER)))";
        return "($legacy) AND ($alias.check_enabled=0 OR EXISTS(SELECT 1 FROM platform_endpoint_health lm WHERE lm.endpoint_id=$alias.id AND lm.status='available' AND lm.dead_at IS NULL AND lm.valid_until>CAST(strftime('%s','now') AS INTEGER) AND (lm.check_url=$alias.url OR (lm.check_url='' AND $alias.parser_enabled=1))))";
    }
    public static function candidates(Db $db,int $platform): array
    {
        return $db->all("SELECT e.* FROM platform_endpoints e JOIN platforms p ON p.id=e.platform_id WHERE e.platform_id=? AND e.parser_enabled=1 AND e.availability_status='available' AND e.status IN ('pending','published') ORDER BY e.id",[$platform]);
    }
    private function context(array $endpoint): array
    {
        $row=$this->db->one('SELECT * FROM parser_platform_settings WHERE platform_id=?',[$endpoint['platform_id']]);
        if(!$row)throw new ParserException('PARSER_SETTINGS_REQUIRED','Сначала сохраните настройки сканера маркетплейса.');
        $collection=\App\Ksan\Parser\CollectionConfig::validate($row['module'],json_decode($row['collection_json'],true,16,JSON_THROW_ON_ERROR));
        $path=$collection['login_url']??'/';if($path==='')$path='/';
        $origin=DomainUrls::domain($endpoint['url']);$url=$origin!==null?DomainUrls::build($origin,$path):null;
        if($url===null)throw new ParserException('DOMAIN_URL_INVALID','Для сканера нужен домен без пути, а страницы задаются путями, начиная с /. Выполните ksan:upgrade.');
        $proxy=ProxySettings::resolve($row,$this->config);
        $route=$proxy->server??'DIRECT:'.($this->config['link_proxy_first']??9050);
        return [$origin,$url,$proxy,hash('sha256',"dual-v1\0".$url."\0".$route)];
    }
    public function check(array $endpoint,bool $force=false): array
    {
        if(!$this->eligible($endpoint))return ['status'=>'unknown','reason'=>'settings_changed'];
        [$origin,$url,$proxy,$fingerprint]=$this->context($endpoint);$now=($this->clock)();
        $prior=$this->health((int)$endpoint['id']);
        if(!$force&&$this->fresh($prior,$fingerprint,$now))return $prior+['cached'=>true];
        $dir=PrivateFiles::directory(($this->config['root']??storage_path('app/private/ksan/parser')).'/domain-locks');
        $lock=$dir.'/'.hash('sha256',$endpoint['platform_id'].'|'.$origin).'.lock';
        if(is_link($lock))throw new ParserException('DOMAIN_LOCK','Недопустимый файл блокировки домена.');
        $fp=@fopen($lock,'c');if(!$fp)throw new ParserException('DOMAIN_LOCK','Не удалось создать блокировку проверки домена.');@chmod($lock,0600);
        if(!flock($fp,LOCK_EX|LOCK_NB)){fclose($fp);return ['status'=>'unknown','reason'=>'check_in_progress','cached'=>true];}
        try{
            if(!$this->eligible($endpoint))return ['status'=>'unknown','reason'=>'settings_changed'];
            [$origin,$url,$proxy,$fingerprint]=$this->context($endpoint);
            $prior=$this->health((int)$endpoint['id']);$now=($this->clock)();
            if(!$force&&$this->fresh($prior,$fingerprint,$now))return $prior+['cached'=>true];
            $result=($this->transport)($url,$proxy,max(1,(int)($this->config['domain_connect_timeout']??15)),max(1,(int)($this->config['domain_timeout']??30)),(int)($this->config['link_proxy_first']??9050));
            if(!is_array($result)||!in_array($result['status']??'', ['available','protected','offline','unknown'],true)||!preg_match('/^[a-z_]{1,40}$/D',$result['reason']??''))throw new ParserException('DOMAIN_PROBE_INVALID','Проверка домена вернула некорректный результат.');
            $now=($this->clock)();$ttl=$result['status']==='available'?(int)($this->config['domain_ttl']??900):(int)($this->config['domain_retry']??60);
            $row=['origin'=>$origin,'fingerprint'=>$fingerprint,'status'=>$result['status'],'checked_at'=>$now,
                'available_at'=>$result['status']==='available'?$now:($prior['available_at']??null),'valid_until'=>$now+max(1,$ttl),
                'retry_after'=>$now+max(1,$result['status']==='available'?(int)($this->config['domain_recheck']??300):$ttl),
                'http_code'=>isset($result['http_code'])?max(100,min(599,(int)$result['http_code'])):null,'latency_ms'=>max(0,min(3600000,(int)($result['latency_ms']??0))),
                'reason'=>$result['reason'],'failures'=>$result['status']==='offline'?1+(int)($prior['failures']??0):0,'requested_at'=>0];
            $up=in_array($result['status'],['available','protected'],true);
            $since=$result['status']==='offline'?($prior['unavailable_since']??$now):null;
            $dead=$up?null:($prior['dead_at']??null);
            if($result['status']==='offline'&&$dead===null&&$now-(int)$since>=max(0,(int)($this->config['link_dead_after']??1800)))$dead=$now;
            $row+=['unavailable_since'=>$since,'dead_at'=>$dead,'proxy_port'=>$result['proxy_port']??null,
                'probe_attempts'=>$result['probe_attempts']??1,'check_url'=>'','routes_json'=>$result['routes_json']??'{}'];
            if($dead!==null)$row['retry_after']=$now+max(60,(int)($this->config['link_dead_interval']??1800));
            return $this->store($endpoint,$row,$fingerprint)+['cached'=>false];
        }finally{flock($fp,LOCK_UN);fclose($fp);}
    }
    private function eligible(array $endpoint): bool
    {
        $row=$this->db->one("SELECT e.* FROM platform_endpoints e JOIN platforms p ON p.id=e.platform_id WHERE e.id=? AND e.parser_enabled=1 AND e.availability_status='available' AND e.status IN ('pending','published')",[$endpoint['id']]);
        return $row!==null&&$row['url']===$endpoint['url']&&(int)$row['platform_id']===(int)$endpoint['platform_id'];
    }
    private function fresh(?array $row,string $fingerprint,int $now): bool
    {
        return $row!==null&&hash_equals($row['fingerprint'],$fingerprint)&&(int)$row['requested_at']===0&&
            ($row['status']==='available'?(int)$row['valid_until']>$now:(int)$row['retry_after']>$now);
    }
    public function health(int $id): ?array {return $this->db->one('SELECT * FROM platform_endpoint_health WHERE endpoint_id=?',[$id]);}
    private function store(array $endpoint,array $row,string $fingerprint): array
    {
        return $this->db->transaction(function()use($endpoint,$row,$fingerprint){
            if(!$this->eligible($endpoint))return ['status'=>'unknown','reason'=>'settings_changed'];
            $current=$this->db->one('SELECT * FROM platform_endpoints WHERE id=?',[$endpoint['id']]);
            if(!$current||$current['url']!==$endpoint['url']||(int)$current['platform_id']!==(int)$endpoint['platform_id']||!$current['parser_enabled']||$current['availability_status']!=='available'||!in_array($current['status'],['pending','published'],true))return ['status'=>'unknown','reason'=>'settings_changed'];
            if(!hash_equals($this->context($current)[3],$fingerprint))return ['status'=>'unknown','reason'=>'settings_changed'];
            $changed=false;
            // Дубли домена не повышают вероятность выбора и получают одно сетевое измерение.
            foreach(self::candidates($this->db,(int)$current['platform_id'])as $same){
                if(DomainUrls::domain($same['url'])!==$row['origin'])continue;
                $old=$this->health((int)$same['id']);
                if(($old['status']??'unknown')!==$row['status'])$changed=true;
                $fields=array_keys($row);$this->db->run('INSERT INTO platform_endpoint_health(endpoint_id,'.implode(',',$fields).') VALUES('.Db::marks(array_fill(0,count($fields)+1,1)).') ON CONFLICT(endpoint_id) DO UPDATE SET '.implode(',',array_map(fn($f)=>$f.'=excluded.'.$f,$fields)),[(int)$same['id'],...array_values($row)]);
            }
            if($changed)$this->db->run('UPDATE meta SET revision=revision+1 WHERE id=1');
            return ['endpoint_id'=>(int)$current['id']]+$row;
        });
    }
    /** Вызывается один раз до запуска браузера; не меняет аккаунт и не переотправляет формы. */
    public function select(int $platform,?callable $event=null,?callable $stop=null): array
    {
        $unique=[];foreach(self::candidates($this->db,$platform)as $e){$origin=DomainUrls::domain($e['url']);if($origin!==null&&!isset($unique[$origin]))$unique[$origin]=$e;}
        $rows=array_values($unique);if(!$rows)throw new ParserException('PARSER_DOMAIN_REQUIRED','Добавьте в ссылках маркетплейса домен и включите «Использовать для парсера». Скрытые и вручную отключённые адреса не используются.');
        if($this->shuffle)$rows=($this->shuffle)($rows);else shuffle($rows);
        $needProxy=false;$monitor=new LinkMonitor($this->db,$this->config);
        $limit=max(1,(int)($this->config['domain_attempts']??5));$probes=0;$busy=false;
        foreach($rows as $e){
            if($stop&&$stop())throw new ParserException('CANCELLED','Запуск остановлен.');
            [,,$proxy,$fingerprint]=$this->context($e);$now=($this->clock)();$h=$this->health((int)$e['id']);
            if($proxy->server===null&&ProbeRoutes::onion($e['url'])){$needProxy=true;continue;}
            // Неудача общей проверки корня не исключает работающий путь входа через прокси площадки.
            $poolFresh=$h&&($h['check_url']??'')===$e['url']&&in_array($h['status'],['available','protected'],true)
                &&hash_equals($monitor->fingerprint($e),$h['fingerprint'])&&(int)$h['requested_at']===0
                &&(int)$h['retry_after']>$now&&($h['status']!=='available'||(int)$h['valid_until']>$now);
            if(!$poolFresh&&!$this->fresh($h,$fingerprint,$now)){
                if($probes>=$limit)continue;$probes++;
                if($event)$event('domain_check',['endpoint_id'=>(int)$e['id'],'origin'=>$e['url']]);
                $h=$this->check($e);
            }
            if($event)$event('domain_status',['endpoint_id'=>(int)$e['id'],'status'=>$h['status']??'unknown','reason'=>$h['reason']??'unknown','cached'=>(bool)($h['cached']??true)]);
            if(($h['reason']??'')==='check_in_progress')$busy=true;
            if(!in_array($h['status']??'', ['available','protected'],true))continue;
            if($event)$event('domain_selected',['endpoint_id'=>(int)$e['id'],'origin'=>$e['url'],'status'=>$h['status']]);
            return $e;
        }
        if($needProxy&&!$busy&&!$probes)throw new ParserException('PROXY_REQUIRED','Для открытия .onion включите прокси площадки.');
        throw new ParserException($busy?'DOMAIN_CHECK_BUSY':'NO_AVAILABLE_DOMAIN',$busy?'Проверка доменов уже выполняется другим процессом. Повторите запуск.':'Нет доступного домена в проверенной выборке. Причины и время проверки находятся в ссылках маркетплейса; проверьте прокси и пути страниц.');
    }
    public function browserUnavailable(int $endpointId): void
    {
        $e=$this->db->one('SELECT * FROM platform_endpoints WHERE id=?',[$endpointId]);if(!$e||!$this->eligible($e))return;
        [$origin,,,$fingerprint]=$this->context($e);$prior=$this->health($endpointId);
        // Browser navigation failure is not an HTTP/Tor reachability measurement.
        // Preserve the last network verdict and its TTL; only annotate the diagnostic reason.
        if(!$prior||($prior['origin']??'')!==$origin||!hash_equals((string)($prior['fingerprint']??''),$fingerprint))return;
        $row=[];
        foreach(['origin','fingerprint','status','checked_at','available_at','valid_until','retry_after','http_code','latency_ms',
            'failures','requested_at','unavailable_since','dead_at','proxy_port','probe_attempts','check_url','routes_json'] as $field){
            $row[$field]=$prior[$field]??null;
        }
        $row['reason']='browser_unreachable';
        $this->store($e,$row,$fingerprint);
    }
    public static function apply(array $settings,array $endpoint): array
    {
        $origin=DomainUrls::domain($endpoint['url']);$path=$settings['collection']['login_url']??'';
        $login=$origin===null?null:DomainUrls::build($origin,$path);
        if($login===null)throw new ParserException('LOGIN_PATH_REQUIRED','Укажите путь авторизации, например /login. Домен выбирается отдельно из ссылок маркетплейса.');
        return array_replace($settings,['domain_origin'=>$origin,'domain_endpoint_id'=>(int)$endpoint['id'],'url'=>$login,'login_url'=>$login]);
    }
    /** Очередь ручной перепроверки: POST лишь ставит запрос, сеть исполняет scheduler/CLI. */
    public function request(int $id): void
    {
        $e=$this->db->one("SELECT * FROM platform_endpoints WHERE id=? AND parser_enabled=1 AND availability_status='available' AND status IN ('pending','published')",[$id]);
        if(!$e)throw new ParserException('DOMAIN_NOT_ENABLED','Сначала включите домен для парсера и разрешите его использование.');
        [$origin,,,$fingerprint]=$this->context($e);$now=($this->clock)();
        $this->db->run("INSERT INTO platform_endpoint_health(endpoint_id,origin,fingerprint,status,requested_at) VALUES(?,?,?,'unknown',?) ON CONFLICT(endpoint_id) DO UPDATE SET requested_at=excluded.requested_at",[$id,$origin,$fingerprint,$now]);
    }
    public function due(?int $platform=null,int $limit=20,bool $force=false): array
    {
        $b=[];$where='';if($platform!==null){$where=' AND e.platform_id=?';$b[]=$platform;}
        if(!$force){$where.=' AND (h.endpoint_id IS NULL OR h.requested_at>0 OR h.retry_after<=?)';$b[]=($this->clock)();}
        return $this->db->all("SELECT e.* FROM platform_endpoints e JOIN platforms p ON p.id=e.platform_id JOIN parser_platform_settings s ON s.platform_id=p.id LEFT JOIN platform_endpoint_health h ON h.endpoint_id=e.id WHERE e.parser_enabled=1 AND e.availability_status='available' AND e.status IN ('pending','published') $where ORDER BY CASE WHEN h.requested_at>0 THEN 0 ELSE 1 END,COALESCE(h.checked_at,0),e.id LIMIT ".max(1,min(200,$limit)),$b);
    }
    public static function statusText(?array $health): string
    {
        if(!empty($health['dead_at']))return 'Мёртвая — редкая перепроверка';
        if(($health['reason']??'')==='proxy_pool_unavailable')return 'Нет связи с прокси-пулом';
        if(!$health||($health['status']??'unknown')==='unknown')return 'Ещё не проверен';
        if((int)($health['valid_until']??0)<=time())return 'Проверка устарела';
        return match($health['status']){'available'=>'Доступен','protected'=>'Сайт отвечает, доступ ограничен',default=>'Недоступен'};
    }
}
