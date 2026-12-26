<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы seller_contacts. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class SellerContact extends CatalogModel
{
    // Для новых нативных записей работают штатные даты Eloquent. Импорт через Db сохраняет неизвестные даты NULL.
    public $timestamps=true;
    protected $table='seller_contacts';
    
}
