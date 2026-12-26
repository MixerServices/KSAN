<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы platforms. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class Platform extends CatalogModel
{
    // Для новых нативных записей работают штатные даты Eloquent. Импорт через Db сохраняет неизвестные даты NULL.
    public $timestamps=true;
    protected $table='platforms';
    public function endpoints(){return $this->hasMany(PlatformEndpoint::class,'platform_id');}
    public function cards(){return $this->hasMany(SellerCard::class,'platform_id');}
}
