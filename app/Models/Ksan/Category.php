<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Справочник categories; системные идентификаторы создаёт база/предметная форма. */
final class Category extends CatalogModel
{
    public $timestamps=true;
    protected $table='categories';
}
