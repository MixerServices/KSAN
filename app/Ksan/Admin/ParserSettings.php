<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\Text;
use App\Ksan\Parser\{AccountStore,Vault,Registry,Lease,Profiles,Proxy,ProxySettings,LoginConfig,ParserException};
/** Составная административная форма сохраняется в той же транзакции, что и площадка. */
final class ParserSettings
{
    private AccountStore $accounts;
    public function __construct(private CatalogEditor $editor,private Vault $vault,private Registry $modules,
        private Profiles $profiles,private string $root,private array $config,private ?\App\Ksan\Captcha\Manager $captcha=null,private ?\Closure $runStatistics=null)
    { ProxySettings::ensure($editor->db); $this->accounts=new AccountStore($editor->db,$vault); }
    public function etag(int $platform): string
    {
        $db=$this->editor->db;
        return Text::hash([$db->one('SELECT * FROM parser_platform_settings WHERE platform_id=?',[$platform]),
            $db->all('SELECT id,enabled,credential_version,updated_at,is_edit_locked FROM parser_accounts WHERE platform_id=? ORDER BY id',[$platform]),
            $this->endpoints($platform)]);
    }
    public function view(array $actor,?int $platform): array
    {
        Accounts::require($actor,'platforms.view');Accounts::require($actor,'parser.view');
        $row=$platform?$this->editor->db->one('SELECT * FROM parser_platform_settings WHERE platform_id=?',[$platform]):null;
        $collection=\App\Ksan\Parser\CollectionConfig::validate($row['module']??'bumerang',json_decode($row['collection_json']??'{}',true));
        return ['settings'=>$row??['module'=>'','enabled'=>0,'proxy'=>'','proxy_enabled'=>1,'login_json'=>'{}'],
            'login'=>json_decode($row['login_json']??'{}',true),
            'collection'=>$collection,
            'defaults'=>!empty($row['module'])?$this->modules->defaults($row['module']):[], 'modules'=>$this->modules->options(),
            'accounts'=>$platform?$this->accountSummaries($platform):[], 'etag'=>$this->etag($platform??0),
            'captcha'=>\App\Ksan\Parser\CaptchaBindings::validate(json_decode($row['login_json']??'{}',true)['_captcha']??[]),
            'captcha_options'=>$this->captchaOptions(),'captcha_endpoints'=>$this->endpoints($platform??0)];
    }
    private function accountSummaries(int $platform): array
    {
        $rows=$this->accounts->summaries($platform);$statistics=null;
        if($rows&&$this->runStatistics){
            try{$statistics=($this->runStatistics)($platform,array_column($rows,'id'));}
            catch(\Throwable $e){if(function_exists('report'))report($e);}
        }
        foreach($rows as &$row)$row['statistics']=is_array($statistics)?($statistics[$row['id']]??null):null;
        unset($row);return $rows;
    }
    /** Локи живут до коммита внешней Forms::save. Редактировать работающий аккаунт нельзя. */
    public function locks(array $actor,int $platform): array
    {
        Accounts::require($actor,'platforms.edit');Accounts::require($actor,'parser.edit');
        $leases=[Lease::configuration($this->root,$platform)];
        try {
            foreach($this->editor->db->all('SELECT id FROM parser_accounts WHERE platform_id=? ORDER BY id',[$platform])as $a)
                $leases[]=Lease::profile($this->root,'platform-'.$platform,'account-'.$a['id']);
            return $leases;
        }catch(\Throwable $e){foreach($leases as $lease)$lease->release();throw $e;}
    }
    public function save(array $actor,int $platform,#[\SensitiveParameter] array $data,#[\SensitiveParameter] string $text,string $etag): void
    {
        Accounts::require($actor,'platforms.edit');Accounts::require($actor,'parser.edit');
        if(!hash_equals($this->etag($platform),$etag))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
        $module=$data['module']??'';$enabled=$data['enabled']??'0';$saved=$this->editor->db->one('SELECT proxy,proxy_enabled FROM parser_platform_settings WHERE platform_id=?',[$platform]);
        $proxy=array_key_exists('proxy',$data)?($data['proxy']??''):($saved['proxy']??'');
        $proxyEnabled=array_key_exists('proxy_enabled',$data)?$data['proxy_enabled']:($saved['proxy_enabled']??1);
        if(!is_string($module)||!is_scalar($enabled)||!in_array((string)$enabled,['0','1'],true)||!in_array($proxyEnabled,[0,1,'0','1'],true)||!is_string($proxy)||strlen($proxy)>2048)
            throw new FieldError(['_parser'=>'Проверьте настройки парсера.']);
        if($module!=='')$this->modules->get($module);
        if((string)$enabled==='1'&&$module==='')throw new FieldError(['_parser'=>'Для включения выберите PHP-модуль.']);
        $proxy=trim($proxy);
        if((string)$proxyEnabled==='1'&&$proxy!=='')Proxy::parse($proxy,(bool)$this->config['allow_direct']);
        $login=LoginConfig::validate($data);
        $old=$this->editor->db->value('SELECT login_json FROM parser_platform_settings WHERE platform_id=?',[$platform]);
        $prior=is_string($old)?(json_decode($old,true,16,JSON_THROW_ON_ERROR)['_captcha']??[]):[];
        $binding=\App\Ksan\Parser\CaptchaBindings::validate($data['captcha']??$prior);
        \App\Ksan\Parser\CaptchaBindings::validateProviders($binding,$this->captchaOptions(),$this->endpoints($platform));
        $login['_captcha']=$binding;
        $oldCollection=$this->editor->db->value('SELECT collection_json FROM parser_platform_settings WHERE platform_id=?',[$platform]);
        $collection=\App\Ksan\Parser\CollectionConfig::validate($module,is_array($data['collection']??null)?$data['collection']:(is_string($oldCollection)?json_decode($oldCollection,true,16,JSON_THROW_ON_ERROR):[]));
        $parsed=AccountStore::parse($text);
        $now=gmdate('Y-m-d H:i:s');
        $this->editor->db->run('INSERT INTO parser_platform_settings(platform_id,module,enabled,proxy,proxy_enabled,login_json,updated_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(platform_id) DO UPDATE SET module=excluded.module,enabled=excluded.enabled,proxy=excluded.proxy,proxy_enabled=excluded.proxy_enabled,login_json=excluded.login_json,revision=parser_platform_settings.revision+1,updated_at=excluded.updated_at',[$platform,$module,(int)$enabled,$proxy,(int)$proxyEnabled,Text::json($login),$now]);
        $this->editor->db->run('UPDATE parser_platform_settings SET collection_json=? WHERE platform_id=?',[Text::json($collection),$platform]);
        $this->accounts->upsert($platform,$parsed);
    }
    private function captchaOptions(): array
    { return $this->captcha?->options(true)??['inherit'=>'Наследовать','none'=>'Не использовать сервис','rucaptcha'=>'RuCaptcha · API v2']; }
    private function endpoints(int $platform): array
    { return $this->editor->db->all("SELECT id,url,label,parser_role,visibility,status,availability_status,parser_enabled FROM platform_endpoints WHERE platform_id=? AND parser_enabled=1 ORDER BY id",[$platform]); }
    public function accountAction(array $actor,int $platform,int $account,string $action,string $etag): void
    {
        Accounts::require($actor,'platforms.edit');Accounts::require($actor,'parser.edit');
        if(!in_array($action,['clear','delete','enable','disable'],true))throw new FieldError(['_parser'=>'Неизвестное действие аккаунта.']);
        $locks=[Lease::configuration($this->root,$platform)];
        try {
            $locks[]=Lease::profile($this->root,'platform-'.$platform,'account-'.$account);
            $this->editor->db->transaction(function()use($platform,$account,$action,$etag){
                $db=$this->editor->db;
                $p=$db->one('SELECT is_edit_locked FROM platforms WHERE id=?',[$platform]);
                $a=$db->one('SELECT is_edit_locked FROM parser_accounts WHERE id=? AND platform_id=?',[$account,$platform]);
                if(!$p||!$a)throw new FieldError(['_parser'=>'Аккаунт не найден у этой площадки.']);
                if($p['is_edit_locked']||$a['is_edit_locked'])throw new \RuntimeException('RECORD_LOCKED');
                if(!hash_equals($this->etag($platform),$etag))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
                if($action==='clear'||$action==='delete')$this->profiles->clear($platform,$account);
                if($action==='delete')$db->run('DELETE FROM parser_accounts WHERE id=? AND platform_id=?',[$account,$platform]);
                elseif($action==='clear')$db->run("UPDATE parser_accounts SET credential_version=credential_version+1,authentication='unknown',last_auth_at=NULL,last_error_code=NULL WHERE id=? AND platform_id=?",[$account,$platform]);
                elseif($action==='enable')$db->run("UPDATE parser_accounts SET enabled=1,credential_version=credential_version+1,authentication='unknown',last_auth_at=NULL,last_error_code=NULL,updated_at=? WHERE id=? AND platform_id=?",[gmdate('Y-m-d H:i:s'),$account,$platform]);
                else $db->run('UPDATE parser_accounts SET enabled=0,updated_at=? WHERE id=? AND platform_id=?',[gmdate('Y-m-d H:i:s'),$account,$platform]);
                $db->run('UPDATE parser_platform_settings SET revision=revision+1 WHERE platform_id=?',[$platform]);
            });
        }finally {foreach(array_reverse($locks)as $l)$l->release();}
    }
}
