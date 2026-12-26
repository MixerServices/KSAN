<?php
declare(strict_types=1);
namespace App\Ksan;
use App\Ksan\Parser\{Vault,ImageDownload,Proxy,ParserException};
/** Durable state DB queue. Only ciphertext contains URLs, cookies or proxy details. */
final class MediaJobs
{
    public function __construct(private Db $db,private MediaAttachment $attachment,private Vault $vault,private array $config=[],private ?\Closure $fetch=null,private ?\Closure $clock=null,private ?\Closure $authenticatedFetch=null){}
    public function configure(array $config):void{$this->config=$config;}
    private function now():int{return $this->clock?(int)($this->clock)():time();}
    public function enqueue(string $kind,int $target,int $platform,array $request,?int $account=null,array $identity=[]): int
    {
        $snapshot=$this->attachment->snapshot($kind,$target);
        if(!$snapshot||(int)$snapshot['row']['platform_id']!==$platform)throw new ParserException('IMAGE_TARGET_CHANGED','Карточка или её фотография защищена либо уже изменена.');
        $url=ImageDownload::url((string)($request['url']??''),(string)($request['referer']??''));
        Proxy::parse($request['proxy']??null,(bool)($request['allow_direct']??false));
        if(!is_array($request['cookies']??null)||count($request['cookies'])>100)throw new ParserException('IMAGE_SESSION','Слишком много cookies изображения.');
        $payload=Text::json(['request'=>['url'=>$url,'referer'=>$request['referer'],'cookies'=>$request['cookies'],'user_agent'=>Text::cut((string)($request['user_agent']??'KSAN-Parser'),512),'proxy'=>$request['proxy']??null,'allow_direct'=>(bool)($request['allow_direct']??false)],'expected'=>$snapshot['fingerprint'],'identity'=>$identity]);
        if(strlen($payload)>65536)throw new ParserException('IMAGE_SESSION','Снимок сессии изображения превышает 64 КБ.');
        $payload=$this->vault->encrypt($payload);$now=$this->now();$ttl=max(300,min(86400,(int)($this->config['media_job_ttl']??21600)));
        return $this->db->transaction(function()use($kind,$target,$platform,$payload,$account,$now,$ttl){
            $this->db->run("INSERT INTO media_download_jobs(target_kind,target_id,platform_id,account_id,payload,available_at,expires_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?) ON CONFLICT(target_kind,target_id) DO UPDATE SET platform_id=excluded.platform_id,account_id=excluded.account_id,payload=excluded.payload,version=version+1,status='pending',attempts=0,available_at=excluded.available_at,expires_at=excluded.expires_at,lease_token=NULL,lease_until=NULL,last_error=NULL,result_uid=NULL,updated_at=excluded.updated_at",[$kind,$target,$platform,$account,$payload,$now,$now+$ttl,$now,$now]);
            return (int)$this->db->value('SELECT id FROM media_download_jobs WHERE target_kind=? AND target_id=?',[$kind,$target]);
        });
    }
    public function claim(?int $platform=null): ?array
    {
        $now=$this->now();$max=max(1,min(10,(int)($this->config['media_job_attempts']??3)));
        return $this->db->transaction(function()use($now,$platform,$max){
            $this->db->run("UPDATE media_download_jobs SET status='expired',payload=NULL,lease_token=NULL,lease_until=NULL,last_error='session_expired',updated_at=? WHERE status IN('pending','running') AND expires_at<=?",[$now,$now]);
            $this->db->run("UPDATE media_download_jobs SET status='failed',payload=NULL,lease_token=NULL,lease_until=NULL,last_error='worker_attempts_exhausted',updated_at=? WHERE status='running' AND lease_until<=? AND attempts>=?",[$now,$now,$max]);
            $filter=$platform?' AND platform_id=?':'';$args=[$now,$now,$max];if($platform)$args[]=$platform;
            $row=$this->db->one("SELECT * FROM media_download_jobs WHERE ((status='pending' AND available_at<=?) OR (status='running' AND lease_until<=?)) AND attempts<?".$filter.' ORDER BY available_at,id LIMIT 1',$args);
            if(!$row)return null;$token=bin2hex(random_bytes(16));
            $this->db->run("UPDATE media_download_jobs SET status='running',attempts=attempts+1,lease_token=?,lease_until=?,updated_at=? WHERE id=?",[$token,$now+($this->authenticatedFetch?900:300),$now,$row['id']]);
            $row['lease_token']=$token;$row['attempts']++;return $row;
        });
    }
    private function current(array $job): bool
    {
        return (bool)$this->db->value("SELECT 1 FROM media_download_jobs WHERE id=? AND version=? AND lease_token=? AND status='running' AND expires_at>?",[$job['id'],$job['version'],$job['lease_token'],$this->now()]);
    }
    private function finish(array $job,string $status,?string $reason=null,?string $uid=null): void
    {
        $this->db->run('UPDATE media_download_jobs SET status=?,last_error=?,result_uid=?,payload=NULL,lease_token=NULL,lease_until=NULL,updated_at=? WHERE id=? AND version=? AND lease_token=?',[$status,$reason,$uid,$this->now(),$job['id'],$job['version'],$job['lease_token']]);
    }
    public function work(?int $platform=null,?\Closure $stop=null): ?array
    {
        $job=$this->claim($platform);if(!$job)return null;
        $summary=['id'=>(int)$job['id'],'kind'=>$job['target_kind'],'target'=>(int)$job['target_id'],'platform_id'=>(int)$job['platform_id'],'account_id'=>$job['account_id']===null?null:(int)$job['account_id']];
        $lastHeartbeat=0;
        $checkpoint=function()use($job,$stop,&$lastHeartbeat):bool{
            if($stop&&$stop())return true;
            $now=$this->now();
            if($now-$lastHeartbeat>=5){
                if(!$this->current($job))return true;
                $this->db->run("UPDATE media_download_jobs SET lease_until=?,updated_at=? WHERE id=? AND version=? AND lease_token=? AND status='running'",[$now+900,$now,$job['id'],$job['version'],$job['lease_token']]);$lastHeartbeat=$now;
            }
            return false;
        };
        try{
            $payload=json_decode($this->vault->decrypt((string)$job['payload']),true,32,JSON_THROW_ON_ERROR);$request=$payload['request'];
            $snapshot=$this->attachment->snapshot($job['target_kind'],(int)$job['target_id']);
            if(!$snapshot||!hash_equals($snapshot['fingerprint'],$payload['expected'])){$this->finish($job,'skipped','owner_or_image_changed');return $summary+['status'=>'skipped'];}
            if($this->authenticatedFetch){
                $bytes=($this->authenticatedFetch)($job,$payload,$checkpoint);
            }elseif($this->fetch){
                // Только явно внедрённый транспорт теста; production-контейнер всегда задаёт MediaSession.
                $proxy=Proxy::parse($request['proxy'],(bool)$request['allow_direct']);
                $bytes=($this->fetch)($request['url'],$request['referer'],$request['cookies'],$request['user_agent'],$proxy,5242880,(int)($this->config['logo_connect_timeout']??10),(int)($this->config['logo_timeout']??45),$stop);
            }else throw new ParserException('IMAGE_AUTH_REQUIRED','Авторизованный загрузчик не подключён. Прямая загрузка без входа запрещена.');
            return $this->db->transaction(function()use($job,$summary,$payload,$bytes){
                // A rescanned page supersedes this job; old responses never overwrite the new image.
                if(!$this->current($job))return $summary+['status'=>'superseded'];
                $result=$this->attachment->apply($job['target_kind'],(int)$job['target_id'],$payload['expected'],$bytes);
                $this->finish($job,$result['status'],$result['reason']??null,$result['uid']??null);return $summary+$result;
            });
        }catch(\Throwable $e){
            $code=$e instanceof ParserException?$e->reason:(preg_match('/^MEDIA_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'IMAGE_WORKER_ERROR');
            $code=$e instanceof \PDOException&&preg_match('/locked|busy/i',$e->getMessage())?'IMAGE_DATABASE_BUSY':$code;
            if(in_array($code,['PROFILE_BUSY','EXTERNAL_PROFILE_LOCK','MARKETPLACE_BUSY','BROWSER_LIMIT','NO_FREE_ACCOUNTS','CONFIGURATION_BUSY','CONFIG_BUSY','SETTINGS_BUSY'],true)){
                // Ожидание профиля не расходует попытки входа/скачивания и не открывает соседний аккаунт.
                $this->db->run("UPDATE media_download_jobs SET status='pending',attempts=MAX(0,attempts-1),last_error=?,lease_token=NULL,lease_until=NULL,available_at=?,updated_at=? WHERE id=? AND version=? AND lease_token=?",[$code,$this->now()+15,$this->now(),$job['id'],$job['version'],$job['lease_token']]);
                return $summary+['status'=>'waiting_profile','reason'=>$code];
            }
            $temporary=in_array($code,['NAVIGATION_FAILED','BROWSER_START_FAILED','CLOUDFLARE_TIMEOUT','PAGE_RECOVERY_TIMEOUT','IMAGE_DATABASE_BUSY','IMAGE_TIMEOUT','IMAGE_TRANSPORT','IMAGE_HTTP_402','IMAGE_HTTP_408','IMAGE_HTTP_429','IMAGE_HTTP_500','IMAGE_HTTP_502','IMAGE_HTTP_503','IMAGE_HTTP_504','IMAGE_HTTP_522','MEDIA_WRITE','MEDIA_DIRECTORY','CANCELLED'],true);
            $max=max(1,min(10,(int)($this->config['media_job_attempts']??3)));$now=$this->now();
            if($temporary&&(int)$job['attempts']<$max&&$job['expires_at']>$now+30){
                $delay=min(600,30*(2**max(0,(int)$job['attempts']-1)));
                $this->db->run("UPDATE media_download_jobs SET status='pending',last_error=?,lease_token=NULL,lease_until=NULL,available_at=?,updated_at=? WHERE id=? AND version=? AND lease_token=?",[$code,$now+$delay,$now,$job['id'],$job['version'],$job['lease_token']]);$status='retry';
            }else{$this->finish($job,'failed',$code);$status='failed';}
            return $summary+['status'=>$status,'reason'=>$code];
        }
    }
    public function statistics(): array
    {
        return $this->db->all('SELECT status,COUNT(*) AS count FROM media_download_jobs GROUP BY status');
    }
    public function recent(int $limit=20): array
    {
        return $this->db->all('SELECT id,target_kind,target_id,platform_id,status,attempts,last_error,result_uid,updated_at FROM media_download_jobs ORDER BY updated_at DESC,id DESC LIMIT '.max(1,min(100,$limit)));
    }
}
