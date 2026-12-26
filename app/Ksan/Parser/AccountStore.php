<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Db;
use App\Ksan\Admin\FieldError;
final class AccountStore
{
    public function __construct(public readonly Db $db, private Vault $vault) {}
    /** Разделяем только по первому двоеточию. Пробелы в пароле не отбрасываются. */
    public static function parse(#[\SensitiveParameter] string $text): array
    {
        if(strlen($text)>65536)throw new FieldError(['_parser_accounts'=>'Список аккаунтов не должен превышать 64 КБ.']);
        $out=[];
        foreach(explode("\n",str_replace(["\r\n","\r"],"\n",$text))as $i=>$line){
            if(trim($line)==='')continue;
            if(count($out)>=100)throw new FieldError(['_parser_accounts'=>'За один раз можно добавить до 100 аккаунтов.']);
            $parts=explode(':',$line,2);
            if(count($parts)!==2||$parts[0]===''||$parts[1]===''||strlen($parts[0])>200||strlen($parts[1])>2048
                ||trim($parts[0])!==$parts[0]||preg_match('/[\x00-\x1f\x7f]/',$line))
                throw new FieldError(['_parser_accounts'=>'Строка '.($i+1).': требуется непустой login:password; логин без крайних пробелов.']);
            if(isset($out[$parts[0]]))throw new FieldError(['_parser_accounts'=>'Строка '.($i+1).': этот логин уже есть в списке.']);
            $out[$parts[0]]=$parts[1];
        }
        return $out;
    }
    /** Возвращаем только безопасные для приватной формы поля, без password/ciphertext/hash. */
    public function summaries(int $platform): array
    {
        $out=[];
        foreach($this->db->all('SELECT id,login_encrypted,enabled,authentication,last_auth_at,last_error_code,is_edit_locked FROM parser_accounts WHERE platform_id=? ORDER BY id',[$platform])as $r){
            $r['login']=$this->vault->decrypt($r['login_encrypted']);unset($r['login_encrypted']);$out[]=$r;
        }
        return $out;
    }
    public function upsert(int $platform, #[\SensitiveParameter] array $credentials): void
    {
        foreach($credentials as $login=>$password){
            $login=(string)$login;$hash=$this->vault->fingerprint($login);$now=gmdate('Y-m-d H:i:s');
            $old=$this->db->one('SELECT id FROM parser_accounts WHERE platform_id=? AND login_hash=?',[$platform,$hash]);
            if($old)$this->db->run("UPDATE parser_accounts SET login_encrypted=?,password_encrypted=?,credential_version=credential_version+1,authentication='unknown',last_auth_at=NULL,last_error_code=NULL,updated_at=? WHERE id=?",[$this->vault->encrypt($login),$this->vault->encrypt($password),$now,$old['id']]);
            else $this->db->insert('parser_accounts',['platform_id'=>$platform,'login_hash'=>$hash,'login_encrypted'=>$this->vault->encrypt($login),'password_encrypted'=>$this->vault->encrypt($password),'created_at'=>$now,'updated_at'=>$now]);
        }
    }
    public function credentials(int $platform,int $id,int $version): Credentials
    {
        $r=$this->db->one('SELECT login_encrypted,password_encrypted FROM parser_accounts WHERE id=? AND platform_id=? AND enabled=1 AND credential_version=?',[$id,$platform,$version]);
        if(!$r)throw new ParserException('ACCOUNT_CHANGED','Аккаунт изменился или отключён. Запустите задачу заново.');
        return new Credentials($this->vault->decrypt($r['login_encrypted']),$this->vault->decrypt($r['password_encrypted']));
    }
    public function authentication(int $platform,int $id,int $version,string $status,?string $code=null): void
    {
        // manual_required: подтверждённое уведомление Bumerang требует ручного решения администратора.
        if(!in_array($status,['unknown','authenticated','rejected','manual_required'],true))throw new ParserException('AUTH_STATE','Неизвестный статус авторизации.');
        $this->db->run('UPDATE parser_accounts SET authentication=?,last_auth_at=?,last_error_code=? WHERE id=? AND platform_id=? AND credential_version=?',[$status,time(),$code,$id,$platform,$version]);
    }
    /** Инвалидируем только локальную сессию; аккаунт и зашифрованный пароль сохраняются. */
    public function invalidateSession(int $platform,int $id,int $version,string $code): void
    {
        if ($code!=='CLOUDFLARE_CHALLENGE') throw new ParserException('AUTH_STATE','Неизвестная причина сброса сессии.');
        $this->db->run("UPDATE parser_accounts SET credential_version=credential_version+1,authentication='unknown',last_auth_at=NULL,last_error_code=?,updated_at=? WHERE id=? AND platform_id=? AND credential_version=?",
            [$code,gmdate('Y-m-d H:i:s'),$id,$platform,$version]);
    }
    /** Прекращаем работу аккаунта ДО удаления профиля, сохраняя ID и зашифрованные реквизиты. */
    public function retire(int $platform,int $id,int $version,string $code): void
    {
        if (!in_array($code,['ACCOUNT_BLOCKED','ACCOUNT_DELETED','AUTH_REVIEW_REQUIRED'],true)) throw new ParserException('AUTH_STATE','Неизвестная причина отключения аккаунта.');
        $this->db->run("UPDATE parser_accounts SET enabled=0,credential_version=credential_version+1,authentication=?,last_auth_at=?,last_error_code=?,updated_at=? WHERE id=? AND platform_id=? AND credential_version=?",[$code==='AUTH_REVIEW_REQUIRED'?'manual_required':'rejected',time(),$code,gmdate('Y-m-d H:i:s'),$id,$platform,$version]);
    }

}
