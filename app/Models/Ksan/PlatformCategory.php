<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Справочник platform_categories; системные идентификаторы создаёт база/предметная форма. */
final class PlatformCategory extends CatalogModel
{
    public $timestamps=true;
    protected $table='platform_categories';
}
