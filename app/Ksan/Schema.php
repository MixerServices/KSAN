<?php
declare(strict_types=1);
namespace App\Ksan;
/** Только добавочные изменения поддерживаемой схемы каталога. */
final class Schema
{
    public const CURRENT=14;
    public const SUPPORTED=[14];
    public static function upgrade(Db $db): void
    {
        $version=(int)$db->value('SELECT schema_version FROM meta WHERE id=1');
        if($version!==self::CURRENT)throw new \RuntimeException('FRESH_INSTALL_REQUIRED: v37 использует новую базу. Выберите пустой путь KSAN_DATABASE; старую базу сохраните отдельно. Данные не изменены.');
        $db->transaction(static function()use($db){
            Parser\ProxySettings::ensure($db);
            if(!in_array('routes_json',array_column($db->all('PRAGMA table_info(platform_endpoint_health)'),'name'),true))
                $db->run("ALTER TABLE platform_endpoint_health ADD COLUMN routes_json TEXT NOT NULL DEFAULT '{}'");
            $db->run("CREATE TRIGGER IF NOT EXISTS endpoint_health_proxy_mode AFTER UPDATE OF proxy_enabled ON parser_platform_settings
WHEN OLD.proxy_enabled<>NEW.proxy_enabled
BEGIN DELETE FROM platform_endpoint_health WHERE endpoint_id IN(SELECT id FROM platform_endpoints WHERE platform_id=NEW.platform_id); END;");
        });
    }
}
