<?php
declare(strict_types=1);
namespace App\Ksan;
/** Кеш браузера обновляется по содержимому файлов, без номера приложения в коде. */
final class Assets
{
    public static function url(string $name): string
    {
        if(!in_array($name,['search.css','search.js','links.js','admin.css','admin.js','theme.css','workspace.css','vexa-avatar.webp'],true))throw new \InvalidArgumentException('ASSET_NAME');
        $file=dirname(__DIR__,2).'/public/ksan/'.$name;
        return '/ksan/'.$name.'?h='.substr(hash_file('sha256',$file)?:'missing',0,12);
    }
    public static function fingerprint(): string
    {
        $parts=[];
        foreach(['Search','Ai','Catalog','Answer','OfflinePlanner','QueryPlanner','CatalogBrowse','Plan','L','Promotions','Media','SellerImages','SellerPairs','DeliveryTypes','InventoryGeography','PublicText']as $class)$parts[]=hash_file('sha256',__DIR__.'/'.$class.'.php');
        $parts[]=hash_file('sha256',resource_path('lang/ksan/en.json'));
        return Text::hash($parts);
    }
}
