<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use Illuminate\Http\Request;
use App\Ksan\State;
/** Повторное подтверждение для выгрузки секретов и изменений безопасности. */
final class RootAction
{
    public function __construct(private Accounts $accounts,private TwoFactor $mfa) {}
    public function actor(Request $r): array
    {
        $user=$r->attributes->get('ksan_admin');
        if(!is_array($user)||empty($user['is_root'])||!empty($user['blocked'])||!empty($user['must_change_password']))abort(403);
        return $user;
    }
    public function personalActor(Request $r): array
    {
        $user=$r->attributes->get('ksan_admin');
        if(!is_array($user)||!empty($user['blocked'])||!empty($user['must_change_password']))abort(403);
        return $user;
    }
    public function confirmPersonal(Request $r): array
    {return $this->check($r,$this->personalActor($r));}
    public function confirm(Request $r): array
    {
        return $this->check($r,$this->actor($r));
    }
    private function check(Request $r,array $user): array
    {
        (new State($this->accounts->db))->charge([['admin-sensitive:'.$user['id'],10,600]]);
        $password=$r->input('current_password');
        if(!is_string($password)||strlen($password)>128||!password_verify($password,$user['password_hash']))throw new \RuntimeException('ADMIN_BAD_PASSWORD');
        if($this->mfa->enabled((int)$user['id'])){
            $code=$r->input('second_factor');if(!is_string($code)||strlen($code)>30||!$this->mfa->verify((int)$user['id'],$code,$r->session()->getId()))throw new \RuntimeException('TOTP_INVALID');
        }
        return $user;
    }
    public static function error(\Throwable $e): string
    {
        return match($e->getMessage()){
            'ADMIN_BAD_PASSWORD'=>'Текущий пароль не подтверждён.',
            'TOTP_INVALID'=>'Код не подходит или уже использован. Дождитесь нового кода либо используйте резервный.',
            'TOTP_EXPIRED'=>'Настройка 2FA устарела. Начните подключение заново.',
            default=>str_starts_with($e->getMessage(),'RATE_LIMIT:')?'Слишком много попыток. Повторите через несколько минут.':'Действие не выполнено. Проверьте права, параметры и состояние системы.',
        };
    }
}
