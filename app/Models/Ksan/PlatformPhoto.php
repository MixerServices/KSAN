<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Справочник platform_photos; системные идентификаторы создаёт база/предметная форма. */
final class PlatformPhoto extends CatalogModel
{
    public $timestamps=true;
    protected $table='platform_photos';
}
