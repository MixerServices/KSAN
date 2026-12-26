<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\{Db,Urls};

final class Settings
{
    public function __construct(public readonly array $config, private ?string $catalogPath=null, private ?Vault $vault=null, private ?Db $db=null) {}
    public function catalog(): Db
    {
        if ($this->db) return $this->db;
        if (!$this->catalogPath || !is_file($this->catalogPath)) throw new ParserException('CATALOG_REQUIRED', 'Выполните ksan:install и добавьте площадку в админке.');
        return $this->db=Db::open($this->catalogPath);
    }
    public function accounts(): AccountStore
    {
        if (!$this->vault) throw new ParserException('ENCRYPTION_REQUIRED', 'Не настроено Laravel encryption / APP_KEY.');
        return new AccountStore($this->catalog(), $this->vault);
    }

    /** Общие настройки без выбора аккаунта: особенно важно при постановке job в очередь. */
    public function platform(string $platform, array $overrides=[]): array
    {
        $platform=trim($platform); $db=$this->catalog(); ProxySettings::ensure($db);
        if (ctype_digit($platform)) {
            if (strlen(ltrim($platform,'0'))>18 || (int)$platform<1) throw new ParserException('IDS_REQUIRED','Укажите положительный ID маркетплейса.');
            $id=(int)$platform;
        } else {
            if ($platform==='' || strlen($platform)>160 || preg_match('/[\x00-\x1f\x7f]/',$platform)) throw new ParserException('IDS_REQUIRED','Укажите ID или точный code маркетплейса из админки.');
            $found=$db->one('SELECT id FROM platforms WHERE code=?',[$platform]);
            if (!$found) throw new ParserException('PLATFORM_NOT_FOUND','Маркетплейс с таким code не найден. Используйте его числовой ID из админки; имя PHP-модуля не является ID площадки.');
            $id=(int)$found['id'];
        }
        $row=$db->one('SELECT p.status,s.* FROM platforms p JOIN parser_platform_settings s ON s.platform_id=p.id WHERE p.id=?', [$id]);
        if (!$row || !$row['enabled'] || $row['module']==='') throw new ParserException('PARSER_DISABLED', 'Парсер площадки не включён или не настроен в админке. Статус публикации не ограничивает сбор.');
        $collection=CollectionConfig::validate($row['module'],json_decode($row['collection_json']??'{}',true,16,JSON_THROW_ON_ERROR));
        $endpoints=\App\Ksan\MarketplaceDomains::candidates($db,$id);
        $domains=array_values(array_filter($endpoints,fn($e)=>\App\Ksan\DomainUrls::domain($e['url'])!==null));
        if(!$domains)throw new ParserException('PARSER_DOMAIN_REQUIRED','Добавьте домен в ссылках маркетплейса и включите «Использовать для парсера». Выполните ksan:upgrade для переноса старых адресов.');
        if(empty($collection['login_url']))throw new ParserException('LOGIN_PATH_REQUIRED','Заполните путь авторизации, например /login.');
        $rawLogin=json_decode($row['login_json'],true,16,JSON_THROW_ON_ERROR);
        $captcha=CaptchaBindings::validate($rawLogin['_captcha']??[]);
        $s=$this->config + ['challenge_timeout'=>300, 'max_challenge_attempts'=>50, 'state_poll_ms'=>250, 'terminal_confirm_ms'=>500,'image_timeout'=>30,'logo_connect_timeout'=>10,'logo_timeout'=>45,'cloudflare_timeout'=>90,'cloudflare_progress_timeout'=>120,'cloudflare_progress_poll_ms'=>1000,'tor_navigation_timeout'=>300,'tor_command_timeout'=>90,'tor_read_retry_timeout'=>180,'phishing_checks'=>5,'phishing_poll_ms'=>3000,'page_timeout'=>18000,'max_target_returns'=>3,'max_login_attempts'=>50,'max_challenge_total_attempts'=>500,'click_timeout'=>20,'html_without_images'=>true];
        foreach ($overrides as $k=>$v) {
            if ($k!=='headless') throw new ParserException('INVALID_OVERRIDE', 'URL и прокси изменяются только в административной карточке.');
            $s[$k]=(bool) $v;
        }
        $s['proxy_enabled']=(int)($row['proxy_enabled']??1)===1;
        $s['proxy_object']=ProxySettings::resolve($row,$s);
        foreach (['startup_timeout'=>120,'navigation_timeout'=>600,'command_timeout'=>120,'auth_timeout'=>600,'challenge_timeout'=>1500,'max_challenge_attempts'=>100,'state_poll_ms'=>5000,'terminal_confirm_ms'=>5000,'max_browsers_per_marketplace'=>32,'image_timeout'=>120,'logo_connect_timeout'=>60,'logo_timeout'=>180,'cloudflare_timeout'=>600,'cloudflare_progress_timeout'=>120,'cloudflare_progress_poll_ms'=>5000,'tor_navigation_timeout'=>1800,'tor_command_timeout'=>300,'tor_read_retry_timeout'=>300,'phishing_checks'=>10,'phishing_poll_ms'=>30000,'page_timeout'=>86400,'max_target_returns'=>10,'max_login_attempts'=>100,'max_challenge_total_attempts'=>1000,'click_timeout'=>120] as $k=>$max) {
            if (!isset($s[$k]) || !is_int($s[$k]) || $s[$k]<1 || $s[$k]>$max) throw new ParserException('INVALID_SETTING', 'Некорректная настройка '.$k.'.');
        }
        $s['max_browsers_per_marketplace']=min(5,$s['max_browsers_per_marketplace']);
        $size=$s['window_size']??[];
        if (!is_array($size) || array_keys($size)!==[0,1] || !is_int($size[0]) || !is_int($size[1]) || $size[0]<320 || $size[1]<240 || $size[0]>3840 || $size[1]>2160) throw new ParserException('INVALID_WINDOW', 'Некорректный размер окна.');
        return \App\Ksan\MarketplaceDomains::apply(array_replace($s, [
            'platform_id'=>$id, 'module'=>$row['module'], 'marketplace'=>'platform-'.$id,
            'login'=>LoginConfig::validate($rawLogin),'captcha'=>$captcha,'captcha_endpoints'=>$endpoints,
            'settings_revision'=>(int) $row['revision'],
            'collection'=>$collection,
        ]),$domains[0]);
    }

    /** Только явный аккаунт. Случайный выбор с захватом профиля выполняет AccountPool. */
    public function resolve(string $platform, string $account, array $overrides=[]): array
    {
        $id=AccountPool::requested($account);
        if ($id===null) throw new ParserException('IDS_REQUIRED', 'Для resolve нужен ID; случайный аккаунт выбирает Runner под блокировкой.');
        $s=$this->platform($platform, $overrides);
        $a=$this->catalog()->one('SELECT id,credential_version FROM parser_accounts WHERE platform_id=? AND id=? AND enabled=1', [$s['platform_id'],$id]);
        if (!$a) throw new ParserException('ACCOUNT_UNAVAILABLE', 'Аккаунт не найден, отключён или относится к другой площадке.');
        return array_replace($s, ['account_id'=>$id, 'credential_version'=>(int) $a['credential_version'], 'profile'=>'account-'.$id]);
    }
}
