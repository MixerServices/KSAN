<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Admin\FieldError;
/** Private configuration inside parser_platform_settings.login_json._captcha. No keys here. */
final class CaptchaBindings
{
    public const STATES=['prechallenge'=>'Предварительная CAPTCHA','login_challenge'=>'CAPTCHA в форме входа','challenge'=>'Другая CAPTCHA'];
    public static function validate(mixed $input): array
    {
        if(!is_array($input)||array_diff(array_keys($input),['default','states','endpoints']))self::bad();
        $default=self::choice($input['default']??'none',false);$states=$input['states']??[];$endpoints=$input['endpoints']??[];
        if(!is_array($states)||!is_array($endpoints)||count($endpoints)>250||array_diff(array_keys($states),array_keys(self::STATES)))self::bad();
        $out=['default'=>$default,'states'=>[],'endpoints'=>[]];
        foreach(self::STATES as $state=>$_)$out['states'][$state]=self::choice($states[$state]??'inherit',true);
        foreach($endpoints as $id=>$value){if(!preg_match('/^[1-9][0-9]{0,17}$/D',(string)$id))self::bad();$out['endpoints'][(string)$id]=self::choice($value,true);}
        return $out;
    }
    private static function choice(mixed $value,bool $inherit): string
    {
        if(!is_string($value)||!preg_match('/^[a-z][a-z0-9_-]{0,47}$/D',$value)||(!$inherit&&$value==='inherit'))self::bad();
        return $value;
    }
    private static function bad(): never {throw new FieldError(['_parser'=>'Проверьте привязки сервисов CAPTCHA.']);}
    public static function validateProviders(array $config,array $options,array $endpoints): void
    {
        foreach([$config['default'],...array_values($config['states']),...array_values($config['endpoints'])]as $value)
            if(!isset($options[$value]))throw new FieldError(['_parser'=>'Выбран незарегистрированный сервис CAPTCHA.']);
        $ids=array_map(static fn(array $row):string=>(string)$row['id'],$endpoints);
        foreach(array_keys($config['endpoints'])as $id)if(!in_array((string)$id,$ids,true))throw new FieldError(['_parser'=>'Привязка CAPTCHA относится не к разрешённому домену сканера этой площадки. Обновите форму.']);
    }
    private static function page(string $url): ?string
    {
        if(!\App\Ksan\Urls::http($url))return null;
        $p=parse_url($url);$scheme=strtolower($p['scheme']);
        // Ignore session/captcha query tokens; path remains case sensitive.
        return $scheme.'://'.strtolower($p['host']).':'.($p['port']??($scheme==='https'?443:80)).($p['path']??'/');
    }
    public static function resolve(array $config,string $url,string $state,array $endpoints=[]): array
    {
        // Security interstitials never invoke a solver, regardless of all selections.
        if(in_array($state,['phishing','cloudflare','blocked','deleted'],true))return ['provider'=>'none','source'=>'security_stop'];
        $config=self::validate($config);$matches=[];$page=self::page($url);
        foreach($endpoints as $row) {
            if(!(isset($row['parser_enabled'])?(bool)$row['parser_enabled']:(($row['visibility']??'parser')==='parser'))||($row['availability_status']??'available')!=='available'||!in_array($row['status']??'pending',['pending','published'],true))continue;
            $provider=$config['endpoints'][(string)$row['id']]??'inherit';
            if($page!==null&&$provider!=='inherit'&&(isset($row['parser_enabled'])?\App\Ksan\DomainUrls::origin((string)$row['url'])===\App\Ksan\DomainUrls::origin($url):self::page((string)$row['url'])===$page))$matches[$provider]=true;
        }
        if(count($matches)>1)throw new ParserException('CAPTCHA_BINDING_AMBIGUOUS','У записей одного домена разные сервисы CAPTCHA. Устраните конфликт.');
        if($matches)return ['provider'=>array_key_first($matches),'source'=>'page'];
        $choice=$config['states'][$state]??'inherit';
        return $choice!=='inherit'?['provider'=>$choice,'source'=>'state']:['provider'=>$config['default'],'source'=>'marketplace'];
    }
}
