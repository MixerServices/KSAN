<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use App\Ksan\State;
final class SecurityController extends Controller
{
    public function __construct(private Accounts $accounts,private TwoFactor $mfa,private RootAction $guard) {}
    private function page(Request $r,string $view,array $data=[])
    { $admin=$r->attributes->get('ksan_admin');return response()->view('ksan::admin.'.$view,['admin'=>$admin,'navigation'=>$admin?Registry::forUser($admin):[],...$data]); }
    private function pending(Request $r): ?array
    {
        $pending=$r->session()->get('ksan_mfa_pending',[]);
        if(!is_array($pending)||($pending['expires']??0)<time())return null;
        $user=$this->accounts->current((int)($pending['id']??0),(int)($pending['version']??0));
        return $user&&$this->mfa->enabled((int)$user['id'])?$user:null;
    }
    public function challenge(Request $r)
    {
        if(!$this->pending($r)){$r->session()->forget('ksan_mfa_pending');return redirect()->route('ksan.admin.login');}
        return $this->page($r,'two-factor-challenge');
    }
    public function verifyLogin(Request $r)
    {
        $user=$this->pending($r);if(!$user){$r->session()->forget('ksan_mfa_pending');return redirect()->route('ksan.admin.login');}
        try{
            $code=$r->input('code');
            if(!is_string($code)||strlen($code)>30||!$this->mfa->verify((int)$user['id'],$code,$r->session()->getId()))throw new \RuntimeException('TOTP_INVALID');
        }catch(\Throwable $e){return back()->withErrors(['security'=>RootAction::error($e)]);}
        $r->session()->forget('ksan_mfa_pending');$r->session()->regenerate();
        $r->session()->put('ksan_admin',['id'=>(int)$user['id'],'version'=>(int)$user['auth_version'],'seen'=>time(),'mfa'=>true]);
        $this->accounts->audit((int)$user['id'],'login',null,null,['two_factor'=>true]);
        return redirect()->route($user['must_change_password']?'ksan.admin.password':'ksan.admin.home');
    }
    public function index(Request $r)
    {
        $user=$this->guard->personalActor($r);$setup=$r->session()->get('ksan_mfa_setup');
        if(!is_array($setup)||($setup['expires']??0)<time()||($setup['id']??0)!==(int)$user['id']){$r->session()->forget('ksan_mfa_setup');$setup=null;}
        // Сессионное шифрование секретов использует APP_KEY независимо от режима хранения API-ключей.
        if($setup){try{$setup['secret']=app(\App\Ksan\Parser\Vault::class)->decrypt($setup['encrypted']);unset($setup['encrypted']);}catch(\Throwable){$setup=null;$r->session()->forget('ksan_mfa_setup');}}
        return $this->page($r,'security',['enabled'=>$this->mfa->enabled((int)$user['id']),'setup'=>$setup,'remaining'=>$this->mfa->recoveryCount((int)$user['id']),'recovery'=>$r->session()->pull('ksan_mfa_recovery',[])]);
    }
    public function setup(Request $r)
    {
        $this->guard->personalActor($r); // Не превращать запрет доступа в ошибку формы.
        try{
            $user=$this->guard->confirmPersonal($r);if($this->mfa->enabled((int)$user['id']))throw new \RuntimeException('TOTP_ALREADY_ENABLED');
            $secret=Totp::secret();$r->session()->put('ksan_mfa_setup',['id'=>(int)$user['id'],'version'=>(int)$user['auth_version'],'expires'=>time()+600,'encrypted'=>app(\App\Ksan\Parser\Vault::class)->encrypt($secret)]);
        }catch(\Throwable $e){return back()->withErrors(['security'=>RootAction::error($e)]);}
        return redirect()->route('ksan.admin.security');
    }
    public function enable(Request $r)
    {
        $this->guard->personalActor($r); // Не превращать запрет доступа в ошибку формы.
        try{
            $user=$this->guard->personalActor($r);(new State($this->accounts->db))->charge([['admin-mfa-setup:'.$user['id'],5,300]]);
            $setup=$r->session()->get('ksan_mfa_setup',[]);
            if(($setup['expires']??0)<time()||($setup['id']??0)!==(int)$user['id']||($setup['version']??0)!==(int)$user['auth_version'])throw new \RuntimeException('TOTP_EXPIRED');
            $code=$r->input('code');if(!is_string($code)||strlen($code)!==6)throw new \RuntimeException('TOTP_INVALID');
            $secret=app(\App\Ksan\Parser\Vault::class)->decrypt($setup['encrypted']);
            $codes=$this->mfa->enable((int)$user['id'],$secret,$code);$r->session()->forget('ksan_mfa_setup');$r->session()->put('ksan_mfa_recovery',$codes);
            $this->renew($r,(int)$user['id'],true);
        }catch(\Throwable $e){return back()->withErrors(['security'=>RootAction::error($e)]);}
        return redirect()->route('ksan.admin.security')->with('status','2FA включена. Сохраните резервные коды; повторно они не показываются. Другие сеансы завершены.');
    }
    public function disable(Request $r)
    {
        $this->guard->personalActor($r); // Не превращать запрет доступа в ошибку формы.
        try{$user=$this->guard->confirmPersonal($r);$this->mfa->disable((int)$user['id']);$this->renew($r,(int)$user['id'],false);$r->session()->forget(['ksan_mfa_setup','ksan_mfa_recovery']);}
        catch(\Throwable $e){return back()->withErrors(['security'=>RootAction::error($e)]);}
        return redirect()->route('ksan.admin.security')->with('status','2FA отключена; остальные административные сеансы завершены.');
    }
    public function recovery(Request $r)
    {
        $this->guard->personalActor($r); // Не превращать запрет доступа в ошибку формы.
        try{$user=$this->guard->confirmPersonal($r);$r->session()->put('ksan_mfa_recovery',$this->mfa->regenerateRecovery((int)$user['id']));}
        catch(\Throwable $e){return back()->withErrors(['security'=>RootAction::error($e)]);}
        return redirect()->route('ksan.admin.security')->with('status','Созданы новые резервные коды. Прежние больше не работают.');
    }
    private function renew(Request $r,int $id,bool $verified): void
    {
        $version=(int)$this->accounts->db->value('SELECT auth_version FROM admin_users WHERE id=?',[$id]);$r->session()->regenerate();
        $r->session()->put('ksan_admin',['id'=>$id,'version'=>$version,'seen'=>time(),'mfa'=>$verified]);
    }
}
