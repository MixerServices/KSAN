<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы cities. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class City extends CatalogModel
{
    protected $table='cities';
    
}
