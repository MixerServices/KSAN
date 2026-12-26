<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Справочник packaging_units; системные идентификаторы создаёт база/предметная форма. */
final class PackagingUnit extends CatalogModel
{
    public $timestamps=true;
    protected $table='packaging_units';
}
