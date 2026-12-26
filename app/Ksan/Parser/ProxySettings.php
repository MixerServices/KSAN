<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

use App\Ksan\Db;

final class ProxySettings
{
    public static function ensure(Db $db): void
    {
        $present=static fn()=>in_array('proxy_enabled',array_column($db->all('PRAGMA table_info(parser_platform_settings)'),'name'),true);
        if($present())return;
        // Повторная проверка под BEGIN IMMEDIATE для двух одновременно запущенных процессов.
        $db->transaction(static function()use($db,$present){
            if(!$present())$db->run('ALTER TABLE parser_platform_settings ADD COLUMN proxy_enabled INTEGER NOT NULL DEFAULT 1 CHECK(proxy_enabled IN (0,1))');
        });
    }

    public static function resolve(array $row,array $config): Proxy
    {
        if(in_array($row['proxy_enabled']??1,[0,'0'],true))return Proxy::parse(null,true);
        $proxy=($row['proxy']??'')!==''?$row['proxy']:($config['proxy']??'');
        return Proxy::parse($proxy,(bool)($config['allow_direct']??false));
    }
}
