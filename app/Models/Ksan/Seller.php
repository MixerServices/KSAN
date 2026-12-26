<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы sellers. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class Seller extends CatalogModel
{
    // Для новых нативных записей работают штатные даты Eloquent. Импорт через Db сохраняет неизвестные даты NULL.
    public $timestamps=true;
    protected $table='sellers';
    public function cards(){return $this->hasMany(SellerCard::class,'seller_id');}
    public function contacts(){return $this->hasMany(SellerContact::class,'seller_id');}
}
