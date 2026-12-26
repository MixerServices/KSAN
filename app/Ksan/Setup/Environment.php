<?php
declare(strict_types=1);
namespace App\Ksan\Setup;
/** Подготовка .env и окружения CLI-установщика. Существующий .env не пересоздаётся. */
final class Environment
{
    /** Explicit CLI option > KSAN_INSTALL_PROXY > inherited proxy variables.
     * The override exists only in this process and its children, never in .env.
     */
    public static function applySetupProxy(#[\SensitiveParameter] ?string $proxy=null): bool
    {
        $proxy??=(getenv('KSAN_INSTALL_PROXY')?:null);
        if($proxy===null)return false;
        $proxy=trim($proxy);
        if(preg_match('~^socks://~i',$proxy))$proxy='socks5h://'.substr($proxy,8);
        $parts=@parse_url($proxy);
        if($proxy===''||strlen($proxy)>2048||preg_match('/[\x00-\x20\x7f]/',$proxy)||!$parts||empty($parts['host'])
            ||!in_array(strtolower($parts['scheme']??''),['http','https','socks4','socks4a','socks5','socks5h'],true)
            ||isset($parts['query'])||isset($parts['fragment'])||!in_array($parts['path']??'',['','/'],true)
            ||(isset($parts['port'])&&($parts['port']<1||$parts['port']>65535))
            ||(str_starts_with(strtolower($parts['scheme']??''),'socks')&&!isset($parts['port'])))
            throw new \RuntimeException('Некорректный --proxy. Пример: socks5h://127.0.0.1:9050 или http://host:port.');
        $proxy=strtolower($parts['scheme']).substr($proxy,strlen($parts['scheme']));
        foreach(['KSAN_INSTALL_PROXY','http_proxy','https_proxy','all_proxy','HTTP_PROXY','HTTPS_PROXY','ALL_PROXY'] as $key){
            if(!putenv($key.'='.$proxy))throw new \RuntimeException('Не удалось задать прокси установки.');
            $_ENV[$key]=$_SERVER[$key]=$proxy;
        }
        // An explicit proxy must not silently be bypassed by an inherited NO_PROXY=*.
        // Keep local ChromeDriver / local services outside the proxy.
        foreach(['no_proxy','NO_PROXY'] as $key){putenv($key.'=localhost,127.0.0.1,::1');$_ENV[$key]=$_SERVER[$key]='localhost,127.0.0.1,::1';}
        return true;
    }

    /**
     * Some desktop environments export socks://, but Guzzle accepts explicit
     * SOCKS versions only. KSAN uses SOCKS5 with proxy-side DNS resolution.
     * Normalize only that alias, never disable a proxy or change its authority.
     * No file or parent-shell environment is modified. Return names, not secrets.
     *
     * @return list<string>
     */
    public static function normalizeSetupProxies(): array
    {
        $changed=[];
        foreach (['http_proxy','https_proxy','all_proxy','HTTP_PROXY','HTTPS_PROXY','ALL_PROXY'] as $name) {
            $value=getenv($name);
            if (is_string($value) && preg_match('~^socks://~i', $value)) {
                if (!putenv($name.'=socks5h://'.substr($value,8))) {
                    throw new \RuntimeException('Не удалось исправить схему прокси в '.$name.'. Укажите socks5h:// вместо socks:// и повторите команду.');
                }
                $changed[$name]=true;
            }
            // Laravel's dotenv and Symfony Process also use these arrays.
            // Preserve their independent values and their existing precedence.
            if (isset($_ENV[$name]) && is_string($_ENV[$name]) && preg_match('~^socks://~i', $_ENV[$name])) {
                $_ENV[$name]='socks5h://'.substr($_ENV[$name],8);
                $changed[$name]=true;
            }
            if (isset($_SERVER[$name]) && is_string($_SERVER[$name]) && preg_match('~^socks://~i', $_SERVER[$name])) {
                $_SERVER[$name]='socks5h://'.substr($_SERVER[$name],8);
                $changed[$name]=true;
            }
        }
        return array_keys($changed);
    }

    /** Names are drawn only from the fixed allowlist above; proxy URLs stay private. */
    public static function setupProxyNotice(array $names): string
    {
        return 'Прокси установки: socks:// → socks5h:// (SOCKS5, DNS через прокси): '.implode(', ', $names)
            .'. Адрес, порт и реквизиты сохранены; файлы настроек не изменялись.';
    }

    public static function prepare(string $root): bool
    {
        $file=$root.'/.env';
        if(is_link($file))throw new \RuntimeException('.env не должен быть символической ссылкой при автоматической установке.');
        if(is_file($file))return false;
        $source=$root.'/.env.example';
        if(!is_file($source))throw new \RuntimeException('Не найден .env.example Laravel. Установите через php ksan-install.php.');
        $text=file_get_contents($source);
        if(!is_string($text))throw new \RuntimeException('Не удалось прочитать .env.example.');
        foreach(['APP_NAME'=>'KSAN','APP_ENV'=>'production','APP_DEBUG'=>'false','APP_KEY'=>'','SESSION_DRIVER'=>'file','CACHE_STORE'=>'file','QUEUE_CONNECTION'=>'database'] as $k=>$v)$text=self::replace($text,$k,$v);
        $handle=fopen($file,'xb');if(!$handle)throw new \RuntimeException('Не удалось создать .env.');
        try{chmod($file,0600);if(fwrite($handle,$text)!==strlen($text))throw new \RuntimeException('Не удалось полностью записать .env.');}finally{fclose($handle);}
        return true;
    }
    public static function replace(string $text,string $key,string $value): string
    {
        if(!preg_match('/^[A-Z_][A-Z0-9_]*$/D',$key)||str_contains($value,"\n")||str_contains($value,"\r"))throw new \InvalidArgumentException('ENV_VALUE');
        $pattern='/^'.preg_quote($key,'/').'\s*=.*$/m';
        return preg_match($pattern,$text)?preg_replace_callback($pattern,fn()=>$key.'='.$value,$text):rtrim($text)."\n".$key.'='.$value."\n";
    }
    public static function assertKeyMayBeCreated(array $dataPaths): void
    {
        foreach($dataPaths as $path)if(is_string($path)&&is_file($path)&&filesize($path)>0)
            throw new \RuntimeException('APP_KEY отсутствует, но уже есть данные KSAN. Восстановите исходный .env/ключ из резервной копии. Новый ключ автоматически не создаётся.');
    }
}
