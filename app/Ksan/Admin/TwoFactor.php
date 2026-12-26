<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{State,Text};
use App\Ksan\Parser\Vault;
/** Секрет приложения-аутентификатора зашифрован; резервные коды только в виде хешей. */
final class TwoFactor
{
    public function __construct(private Accounts $accounts,private Vault $vault,private ?\Closure $clock=null) {$this->clock??=static fn()=>time();}
    public function enabled(int $id): bool { return (bool)$this->accounts->db->value('SELECT 1 FROM admin_two_factor WHERE admin_id=?',[$id]); }
    public function recoveryCount(int $id): int
    {
        $raw=$this->accounts->db->value('SELECT recovery_json FROM admin_two_factor WHERE admin_id=?',[$id]);return $raw?count(json_decode($raw,true,16,JSON_THROW_ON_ERROR)):0;
    }
    private function root(int $id): array
    {
        $user=$this->accounts->db->one('SELECT * FROM admin_users WHERE id=? AND blocked=0',[$id]);
        if(!$user)throw new \RuntimeException('ADMIN_FORBIDDEN');if($user['is_edit_locked'])throw new \RuntimeException('RECORD_LOCKED');return $user;
    }
    private static function recovery(): array
    {
        $codes=[];for($i=0;$i<10;$i++)$codes[]=implode('-',str_split(strtoupper(bin2hex(random_bytes(10))),5));return $codes;
    }
    private static function hashes(array $codes): string {return Text::json(array_map(fn($v)=>hash('sha256',str_replace('-','',$v)),$codes));}
    public function enable(int $id,#[\SensitiveParameter] string $secret,#[\SensitiveParameter] string $code): array
    {
        $counter=Totp::match($secret,$code,($this->clock)());if($counter===null)throw new \RuntimeException('TOTP_INVALID');
        return $this->accounts->db->transaction(function()use($id,$secret,$counter){
            $this->root($id);if($this->enabled($id))throw new \RuntimeException('TOTP_ALREADY_ENABLED');
            $codes=self::recovery();$now=gmdate('Y-m-d H:i:s');
            $this->accounts->db->insert('admin_two_factor',['admin_id'=>$id,'secret_enc'=>$this->vault->encrypt($secret),'recovery_json'=>self::hashes($codes),'last_counter'=>$counter,'created_at'=>$now,'updated_at'=>$now]);
            $this->accounts->db->run('UPDATE admin_users SET auth_version=auth_version+1 WHERE id=?',[$id]);
            $this->accounts->audit($id,'two_factor_enabled');return $codes;
        });
    }
    public function verify(int $id,#[\SensitiveParameter] string $code,string $session): bool
    {
        (new State($this->accounts->db))->charge([['admin-mfa:'.$id,5,300],['admin-mfa-session:'.hash('sha256',$session),10,300],['admin-mfa-global',100,60]]);
        return $this->accounts->db->transaction(function()use($id,$code){
            $this->root($id);$row=$this->accounts->db->one('SELECT * FROM admin_two_factor WHERE admin_id=?',[$id]);if(!$row)return false;
            $code=strtoupper(trim($code));$now=gmdate('Y-m-d H:i:s');
            if(preg_match('/^\d{6}$/D',$code)){
                $counter=Totp::match($this->vault->decrypt($row['secret_enc']),$code,($this->clock)(),(int)$row['last_counter']);
                if($counter===null)return false;
                $this->accounts->db->run('UPDATE admin_two_factor SET last_counter=?,updated_at=? WHERE admin_id=?',[$counter,$now,$id]);return true;
            }
            $compact=str_replace('-','',$code);if(!preg_match('/^[A-F0-9]{20}$/D',$compact))return false;
            $hashes=json_decode($row['recovery_json'],true,16,JSON_THROW_ON_ERROR);$needle=hash('sha256',$compact);
            foreach($hashes as $key=>$hash)if(hash_equals($hash,$needle)){
                unset($hashes[$key]);$this->accounts->db->run('UPDATE admin_two_factor SET recovery_json=?,updated_at=? WHERE admin_id=?',[Text::json(array_values($hashes)),$now,$id]);
                $this->accounts->audit($id,'two_factor_recovery_used');return true;
            }
            return false;
        });
    }
    /** Вызывается после подтверждения паролем и текущим вторым фактором. */
    public function disable(int $id,bool $serverRecovery=false): void
    {
        $this->accounts->db->transaction(function()use($id,$serverRecovery){$user=$this->root($id);if(!$serverRecovery&&empty($user['is_root']))throw new \RuntimeException('TOTP_REQUIRED');$this->accounts->db->run('DELETE FROM admin_two_factor WHERE admin_id=?',[$id]);$this->accounts->db->run('UPDATE admin_users SET auth_version=auth_version+1 WHERE id=?',[$id]);$this->accounts->audit($id,'two_factor_disabled');});
    }
    public function regenerateRecovery(int $id): array
    {
        return $this->accounts->db->transaction(function()use($id){$this->root($id);if(!$this->enabled($id))throw new \RuntimeException('TOTP_NOT_ENABLED');$codes=self::recovery();$this->accounts->db->run('UPDATE admin_two_factor SET recovery_json=?,updated_at=? WHERE admin_id=?',[self::hashes($codes),gmdate('Y-m-d H:i:s'),$id]);$this->accounts->audit($id,'two_factor_recovery_replaced');return $codes;});
    }
}
