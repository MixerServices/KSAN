<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
use App\Ksan\Parser\ParserException;
/** Classify locally, never log raw WebDriver errors (may contain credentials/URLs). */
final class BrowserFailure
{
    public static function classify(\Throwable $e,string $fallback='BROWSER_COMMAND'): ParserException
    {
        if($e instanceof ParserException)return $e;
        $m=strtolower($e->getMessage().' '.get_class($e));
        if(preg_match('/err_(?:proxy_connection_failed|socks_connection_failed|tunnel_connection_failed)/',$m))
            return new ParserException('PROXY_UNAVAILABLE','Браузер не смог подключиться к прокси. Домен и аккаунт не помечены заблокированными.');
        if(str_contains($m,'err_network_changed'))return new ParserException('NETWORK_CHANGED','Сеть браузера изменилась. Повторяем загрузку в том же профиле; домен и аккаунт не отключены.');
        if(str_contains($m,'err_internet_disconnected'))return new ParserException('NETWORK_UNAVAILABLE','У браузера отсутствует сетевое соединение. Домен и аккаунт не отключены.');
        if(preg_match('/err_(?:name_not_resolved|connection_timed_out|connection_refused|address_unreachable|timed_out|connection_reset)/',$m))
            return new ParserException('DOMAIN_UNAVAILABLE','Домен недоступен из браузера: DNS, соединение или время ожидания. Это не ошибка авторизации.');
        if(preg_match('/invalid session|invalidsession|session deleted|no such window|nosuchwindow|tab crashed|target crashed|disconnected|not connected to devtools|chrome not reachable|target closed/',$m))
            return new ParserException('BROWSER_CRASHED','Сессия браузера потеряна. Профиль аккаунта сохранён.');
        return new ParserException($fallback,$fallback==='NAVIGATION_FAILED'?'Страница не завершила загрузку в отведённое время.':'Браузер временно не отвечает на чтение страницы.');
    }
    public static function transient(\Throwable $e): bool
    {return (bool)preg_match('/timeout|timed out|loading|execution context|context.*destroyed|frame.*detached|stale|unable to receive message/i',$e->getMessage().' '.get_class($e));}
    public static function recoverable(string $reason): bool
    {return in_array($reason,['BROWSER_CRASHED','BROWSER_COMMAND','NAVIGATION_FAILED','DOMAIN_UNAVAILABLE','PROXY_UNAVAILABLE','NETWORK_UNAVAILABLE','NETWORK_CHANGED','PAGE_PROBE_FAILED'],true);}
    public static function healthScript(): string
    {return 'return {url:location.href,uri:document.documentURI,code:(document.querySelector("#main-frame-error .error-code,.neterror .error-code")?.textContent||"").trim()};';}
    public static function checkHealth(mixed $data): void
    {
        if(!is_array($data))return;
        $uri=(string)($data['uri']??'');$code=(string)($data['code']??'');
        if(str_starts_with($uri,'chrome-error://')||preg_match('/^ERR_[A-Z_]+$/D',$code)){
            $e=self::classify(new \RuntimeException($code),'DOMAIN_UNAVAILABLE');throw $e;
        }
    }
}
