<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы seller_cards. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class SellerCard extends CatalogModel
{
    // Для новых нативных записей работают штатные даты Eloquent. Импорт через Db сохраняет неизвестные даты NULL.
    public $timestamps=true;
    protected $table='seller_cards';
    public function seller(){return $this->belongsTo(Seller::class,'seller_id');}
    public function platform(){return $this->belongsTo(Platform::class,'platform_id');}
    public function offers(){return $this->hasMany(Offer::class,'card_id');}
    public function reviews(){return $this->hasMany(SellerReview::class,'card_id');}
    public function categories(){return $this->belongsToMany(Category::class,'seller_card_categories','card_id','category_id');}
}
