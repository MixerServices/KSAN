<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы districts. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class District extends CatalogModel
{
    protected $table='districts';
    
}
