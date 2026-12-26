<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,State,Text};
use RuntimeException;

/** Отдельная администрация не подменяет users/guard уже установленного Laravel-приложения. */
final class Accounts
{
    public function __construct(public readonly Db $db,private array $config=[]) {}
    public static function permissions(): array
    {
        $p=[];foreach(['sellers','platforms','products','reviews','geography','search','media','advertising','statistics','parser','support','inventory']as $group)foreach(['view','edit']as $act)$p[]=$group.'.'.$act;
        return $p;
    }
    public static function allowed(array $user,string $permission): bool
    {
        if(!empty($user['blocked']))return false;
        if(!empty($user['is_root']))return true;
        $permissions=json_decode($user['permissions_json']??'[]',true)?:[];
        return in_array($permission,$permissions,true);
    }
    public static function require(array $user,string $permission): void
    {
        if(!self::allowed($user,$permission))throw new RuntimeException('ADMIN_FORBIDDEN');
    }
    /** Fresh installation: no shared default password and no activation-code field. */
    public function initialize(?string $password=null): ?string
    {
        return $this->db->transaction(function()use($password){
            if($this->db->value('SELECT 1 FROM admin_users WHERE is_root=1 LIMIT 1'))return null;
            $password??=bin2hex(random_bytes(10));$hash=$this->password($password);$now=gmdate('Y-m-d H:i:s');
            $this->db->insert('admin_users',['login'=>'root','password_hash'=>$hash,
                'name'=>'Главный администратор','is_root'=>1,'permissions_json'=>'[]','must_change_password'=>0,
                'bootstrap_hash'=>null,'created_at'=>$now,'updated_at'=>$now]);
            $this->audit(null,'root_initialized');return $password;
        });
    }
    public function audit(?int $actor,string $action,?string $table=null,?string $key=null,array $details=[]): void
    {
        // Пароли, ключ API и код активации в аудит не записываются.
        $this->db->insert('admin_audit',['actor_id'=>$actor,'action'=>$action,'table_name'=>$table,'record_key'=>$key,
            'details_json'=>Text::json($details),'created_at'=>gmdate('Y-m-d H:i:s')]);
    }
    public function login(string $login,string $password,string $bootstrap,string $sessionId): ?array
    {
        $login=Text::key(trim($login));
        (new State($this->db))->charge([
            ['admin-login:name:'.hash('sha256',$login),(int)($this->config['login_attempts']??5),600],
            ['admin-login:session:'.hash('sha256',$sessionId),10,600],['admin-login:global',200,60],
        ]);
        $u=$this->db->one('SELECT * FROM admin_users WHERE login=?',[$login]);
        // Одинаковый ответ для неизвестного логина, блокировки и неправильного пароля.
        $hash=$u['password_hash']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $valid=password_verify($password,$hash);
        if(!$u||!empty($u['blocked'])||!$valid)return null;
        $this->audit((int)$u['id'],'password_verified');
        return $u;
    }
    public function current(int $id,int $version): ?array
    {
        $u=$this->db->one('SELECT * FROM admin_users WHERE id=? AND blocked=0 AND auth_version=?',[$id,$version]);
        return $u?:null;
    }
    public static function validPassword(string $password): bool
    {
        $length=preg_match_all('/./us',$password);
        return $length!==false&&$length>=6&&$length<=24&&!preg_match('/[\x00-\x1f\x7f]/',$password);
    }
    private function password(#[\SensitiveParameter] string $password): string
    {
        if(!self::validPassword($password))throw new RuntimeException('ADMIN_PASSWORD_LENGTH');
        // Argon2id accepts multibyte passwords without BCrypt's 72-byte truncation.
        if(!defined('PASSWORD_ARGON2ID'))throw new RuntimeException('ADMIN_ARGON2_REQUIRED');
        return password_hash($password,PASSWORD_ARGON2ID);
    }
    public function changeOwnPassword(array $user,string $old,string $new): array
    {
        return $this->db->transaction(function()use($user,$old,$new){
            $current=$this->current((int)$user['id'],(int)$user['auth_version']);
            if(!$current||!password_verify($old,$current['password_hash']))throw new RuntimeException('ADMIN_BAD_PASSWORD');
            if(!empty($current['is_edit_locked']))throw new RuntimeException('RECORD_LOCKED');
            if(password_verify($new,$current['password_hash']))throw new RuntimeException('ADMIN_SAME_PASSWORD');
            $hash=$this->password($new);
            $this->db->run('UPDATE admin_users SET password_hash=?,bootstrap_hash=NULL,must_change_password=0,auth_version=auth_version+1,updated_at=? WHERE id=?',[$hash,gmdate('Y-m-d H:i:s'),$user['id']]);
            $this->audit((int)$user['id'],'password_changed','admin_users',(string)$user['id']);
            return $this->db->one('SELECT * FROM admin_users WHERE id=?',[$user['id']]);
        });
    }
    public function saveUser(array $actor,?int $id,array $input): int
    {
        if(empty($actor['is_root']))throw new RuntimeException('ADMIN_FORBIDDEN');
        return $this->db->transaction(function()use($actor,$id,$input){
            $old=$id?$this->db->one('SELECT * FROM admin_users WHERE id=?',[$id]):null;
            if($id&&!$old)throw new RuntimeException('ADMIN_NOT_FOUND');
            if(!empty($old['is_root']))throw new RuntimeException('ROOT_ACCOUNT_USE_OWN_PASSWORD_FORM');
            if(!empty($old['is_edit_locked']))throw new RuntimeException('RECORD_LOCKED');
            $login=Text::key(trim((string)($input['login']??'')));
            if(!preg_match('/^[a-z0-9_.-]{3,48}$/D',$login)||$login==='root')throw new RuntimeException('ADMIN_LOGIN_FORMAT');
            $name=Text::cut(trim((string)($input['name']??'')),100);if($name==='')throw new RuntimeException('ADMIN_NAME_REQUIRED');
            $permissions=$input['permissions']??[];
            if(!is_array($permissions)||array_diff($permissions,self::permissions()))throw new RuntimeException('ADMIN_INVALID_PERMISSION');
            // Право редактирования включает просмотр своего раздела, но не соседних разделов.
            foreach($permissions as $p)if(str_ends_with($p,'.edit'))$permissions[]=substr($p,0,-5).'.view';
            $data=['login'=>$login,'name'=>$name,'permissions_json'=>Text::json(array_values(array_unique($permissions))),
                'blocked'=>!empty($input['blocked'])?1:0,'updated_at'=>gmdate('Y-m-d H:i:s')];
            $pw=(string)($input['password']??'');
            if(!$old||$pw!==''){$data['password_hash']=$this->password($pw);$data['must_change_password']=1;}
            if($old){
                $data['auth_version']=(int)$old['auth_version']+1;
                $this->db->run('UPDATE admin_users SET '.implode(',',array_map(fn($c)=>$c.'=?',array_keys($data))).' WHERE id=?',[...array_values($data),$id]);
            }else{$data['created_at']=$data['updated_at'];$id=$this->db->insert('admin_users',$data);}
            $this->audit((int)$actor['id'],$old?'administrator_updated':'administrator_created','admin_users',(string)$id,
                ['permissions'=>json_decode($data['permissions_json'],true),'blocked'=>$data['blocked'],'password_changed'=>$pw!=='']);
            return $id;
        });
    }
    /** Server-shell access is the recovery authority. Password and MFA resets are separate. */
    public function recoverRoot(#[\SensitiveParameter] string $password): void
    {
        $hash=$this->password($password);
        $this->db->transaction(function()use($hash){
            $id=(int)$this->db->value('SELECT id FROM admin_users WHERE is_root=1');
            if(!$id)throw new RuntimeException('ADMIN_NOT_FOUND');
            $this->db->run('UPDATE admin_users SET password_hash=?,bootstrap_hash=NULL,must_change_password=0,blocked=0,auth_version=auth_version+1,updated_at=? WHERE id=?',[$hash,gmdate('Y-m-d H:i:s'),$id]);
            $this->audit($id,'root_password_cli_reset');
        });
    }
}
