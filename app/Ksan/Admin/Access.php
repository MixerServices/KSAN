<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use Closure;
use Illuminate\Http\Request;

/** Сеанс проверяется по auth_version на каждом запросе; блокировка отзывает уже открытые сеансы. */
final class Access
{
    public function __construct(private Accounts $accounts,private TwoFactor $mfa) {}
    public function handle(Request $request,Closure $next)
    {
        $login=$request->session()->get('ksan_admin',[]);
        $user=$this->accounts->current((int)($login['id']??0),(int)($login['version']??0));
        $idle=max(5,(int)config('ksan.admin.idle_minutes',30))*60;
        if(!$user||time()-(int)($login['seen']??0)>$idle||($this->mfa->enabled((int)$user['id'])&&($login['mfa']??false)!==true)){
            $request->session()->forget('ksan_admin');
            return redirect()->route('ksan.admin.login');
        }
        $request->attributes->set('ksan_admin',$user);
        $request->session()->put('ksan_admin',['id'=>(int)$user['id'],'version'=>(int)$user['auth_version'],'seen'=>time(),'mfa'=>($login['mfa']??false)===true]);
        if(!empty($user['must_change_password'])&&!in_array($request->route()->getName(),['ksan.admin.password','ksan.admin.password.save','ksan.admin.logout'],true))return redirect()->route('ksan.admin.password');
        if(empty($user['is_root'])&&!$this->mfa->enabled((int)$user['id'])&&!in_array($request->route()->getName(),[
            'ksan.admin.security','ksan.admin.security.setup','ksan.admin.security.enable','ksan.admin.password','ksan.admin.password.save','ksan.admin.logout'],true))
            return redirect()->route('ksan.admin.security')->with('status','Перед работой подключите 2FA и подтвердите первый код. Это обязательно для всех администраторов, кроме root.');
        return $next($request);
    }
}
