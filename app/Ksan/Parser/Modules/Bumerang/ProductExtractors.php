<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;
use App\Ksan\Parser\CollectionConfig;

/** Read-only DOM snapshots. Never click filters, pagination, images or order controls. */
final class ProductExtractors
{
    public static function script(string $kind,array $config,array $target): string
    {
        $cfg=json_encode($config+CollectionConfig::defaults('bumerang'),JSON_THROW_ON_ERROR);
        $target=json_encode($target,JSON_THROW_ON_ERROR);
        $kind=json_encode($kind,JSON_THROW_ON_ERROR);
        return "const cfg=$cfg,target=$target,kind=$kind;".file_get_contents(resource_path('ksan/parser/bumerang-products.js'));
    }
}
