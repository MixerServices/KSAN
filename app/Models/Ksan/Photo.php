<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы photos. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class Photo extends CatalogModel
{
    protected $table='photos';
    
}
