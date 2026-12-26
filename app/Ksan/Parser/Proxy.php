<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

final class Proxy
{
    public function __construct(public readonly ?string $server, public readonly ?string $host) {}
    public static function parse(?string $input, bool $allowDirect = false): self
    {
        $input = trim((string) $input);
        if ($input === '') {
            if (!$allowDirect) throw new ParserException('PROXY_REQUIRED', 'Прокси не задан. DIRECT разрешается только через KSAN_PARSER_ALLOW_DIRECT=true.');
            return new self(null, null);
        }
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $input)) throw new ParserException('INVALID_PROXY', 'Некорректный адрес прокси.');
        $p = parse_url($input);
        if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['socks5','socks5h','http','https'], true)
            || empty($p['host']) || !isset($p['port']) || $p['port'] < 1 || $p['port'] > 65535
            || isset($p['path']) || isset($p['query']) || isset($p['fragment'])
            || !preg_match('/^(?:[a-z0-9.-]+|\[[a-f0-9:]+\])$/iD', $p['host'])) {
            throw new ParserException('INVALID_PROXY', 'Прокси задаётся как socks5h://host:port (также socks5/http/https), без пути.');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            throw new ParserException('PROXY_AUTH_UNSUPPORTED',
                'Chrome не принимает SOCKS5 login/password. Настройте локальный прокси-мост с авторизацией upstream и укажите его адрес без credentials.');
        }
        $scheme = strtolower($p['scheme']);
        if ($scheme === 'socks5h') $scheme = 'socks5';
        return new self($scheme.'://'.$p['host'].':'.$p['port'], $p['host']);
    }
    public function flags(): array
    {
        if ($this->server === null) return ['--no-proxy-server'];
        return [
            '--proxy-server='.$this->server,
            // Убираем встроенный обход прокси для loopback-URL; соединение PHP→ChromeDriver отдельное.
            '--proxy-bypass-list=<-loopback>',
            '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
        ];
    }
}
