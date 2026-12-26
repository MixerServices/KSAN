<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Stages;
use App\Ksan\Parser\{Context,ParserException};
use App\Ksan\Urls;
final class OriginGuard
{
    public static function same(string $a,string $b): bool
    {
        $origin=static function(string $url): ?array {
            if (!Urls::http($url)) return null;
            $p=parse_url($url); $scheme=strtolower($p['scheme']);
            return [$scheme,strtolower($p['host']),$p['port']??($scheme==='https'?443:80)];
        };
        return ($x=$origin($a))!==null && $x===$origin($b);
    }
    public static function current(Context $c): void { self::target($c,$c->browser->currentUrl()); }
    public static function target(Context $c,string $url): void
    {
        if (!self::same($url,$c->settings['login_url']??$c->settings['url'])) {
            throw new ParserException('AUTH_ORIGIN_CHANGED','Другой origin: ввод реквизитов, признание входа и очистка профиля запрещены.');
        }
    }
    public static function form(Context $c,array $selectors): void
    {
        self::current($c);
        $target=$c->browser->formTarget($selectors['password_selector'],$selectors['submit_selector']);
        if (!$target || strtolower((string)($target['method']??''))!=='post' || !self::same((string)($target['url']??''),$c->settings['login_url']??'')) {
            throw new ParserException('AUTH_UNSAFE_FORM','Пароль не отправлен: нужна POST-форма на том же origin. Для другого сценария требуется адаптер.');
        }
    }
}
