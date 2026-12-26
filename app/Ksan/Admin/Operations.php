<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,Text,SecretFiles};
/** A small durable queue, separate from hours-long parser jobs. No executable user payloads. */
final class Operations
{
    public const TYPES=['balances'=>'Обновить балансы','rates'=>'Обновить курсы валют','index'=>'Обновить поисковый индекс','ai'=>'Проверить подключение ИИ','models'=>'Обновить список моделей ИИ'];
    public function __construct(private Db $db,private Accounts $accounts,private string $lockPath) {}
    public function enqueue(string $type,array $payload,array $actor): array
    {
        if(empty($actor['is_root'])||!empty($actor['blocked'])||!isset(self::TYPES[$type]))throw new \RuntimeException('ADMIN_FORBIDDEN');
        $data=[];if($type==='balances'){
            $provider=$payload['provider']??null;if($provider!==null&&(!is_string($provider)||!preg_match('/^(ai|captcha-[a-z0-9_-]{1,48})$/D',$provider)))throw new \RuntimeException('OPERATION_PAYLOAD');
            $data=['provider'=>$provider,'force'=>!empty($payload['force'])];
        }
        $key=hash('sha256',$type.Text::json($data));
        return $this->db->transaction(function()use($type,$data,$actor,$key){
            $old=$this->db->one("SELECT * FROM admin_operations WHERE dedupe_key=? AND status IN ('queued','running')",[$key]);if($old)return $old;
            if((int)$this->db->value("SELECT COUNT(*) FROM admin_operations WHERE status IN ('queued','running')")>=30)throw new \RuntimeException('OPERATION_QUEUE_FULL');
            $id=bin2hex(random_bytes(16));$this->db->run('INSERT INTO admin_operations(id,type,payload_json,dedupe_key,actor_id,status,created_at) VALUES(?,?,?,?,?,?,?)',[$id,$type,Text::json($data),$key,(int)$actor['id'],'queued',time()]);
            $this->accounts->audit((int)$actor['id'],'operation_queued',null,$id);return $this->get($id);
        });
    }
    public function get(string $id): array
    {if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \RuntimeException('OPERATION_NOT_FOUND');return $this->db->one('SELECT * FROM admin_operations WHERE id=?',[$id])??throw new \RuntimeException('OPERATION_NOT_FOUND');}
    public function all(int $limit=80): array
    {return $this->db->all('SELECT id,type,status,actor_id,created_at,started_at,finished_at,result,error FROM admin_operations ORDER BY created_at DESC,id DESC LIMIT '.max(1,min(100,$limit)));}
    public function cancel(string $id,array $actor): void
    {
        if(empty($actor['is_root'])||!empty($actor['blocked']))throw new \RuntimeException('ADMIN_FORBIDDEN');$this->get($id);
        if($this->db->run("UPDATE admin_operations SET status='cancelled',finished_at=? WHERE id=? AND status='queued'",[time(),$id])!==1)throw new \RuntimeException('OPERATION_ALREADY_STARTED');
        $this->accounts->audit((int)$actor['id'],'operation_cancelled',null,$id);
    }
    /** Global OS lock is held through execution; expiry alone never steals live work. */
    public function work(\Closure $execute): ?array
    {
        SecretFiles::directory(dirname($this->lockPath));if(is_link($this->lockPath))throw new \RuntimeException('OPERATION_LOCK');$old=umask(0077);$fp=fopen($this->lockPath,'c');umask($old);
        if(!$fp)throw new \RuntimeException('OPERATION_LOCK');if(!flock($fp,LOCK_EX|LOCK_NB)){fclose($fp);return null;}
        try{
            $this->db->run("UPDATE admin_operations SET status='failed',error='OPERATION_INTERRUPTED',finished_at=? WHERE status='running'",[time()]);
            $job=$this->db->transaction(function(){
                $row=$this->db->one("SELECT * FROM admin_operations WHERE status='queued' ORDER BY created_at,id LIMIT 1");if(!$row)return null;
                $this->db->run("UPDATE admin_operations SET status='running',started_at=? WHERE id=? AND status='queued'",[time(),$row['id']]);return $row;
            });if(!$job)return null;
            try{
                $actor=$this->accounts->db->one('SELECT * FROM admin_users WHERE id=?',[(int)$job['actor_id']]);
                if(!$actor||empty($actor['is_root'])||!empty($actor['blocked']))throw new \RuntimeException('OPERATION_ACCESS_REVOKED');
                if(!isset(self::TYPES[$job['type']]))throw new \RuntimeException('OPERATION_TYPE');
                $result=(string)$execute($job['type'],json_decode($job['payload_json'],true,16,JSON_THROW_ON_ERROR));
                $this->db->run("UPDATE admin_operations SET status='done',result=?,finished_at=? WHERE id=? AND status='running'",[Text::cut($result,500),time(),$job['id']]);
            }catch(\Throwable $e){$error=preg_match('/^(OPERATION|RATES|AI)_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'OPERATION_FAILED';$this->db->run("UPDATE admin_operations SET status='failed',error=?,finished_at=? WHERE id=?",[$error,time(),$job['id']]);}
            return $this->get($job['id']);
        }finally{flock($fp,LOCK_UN);fclose($fp);}
    }
}
