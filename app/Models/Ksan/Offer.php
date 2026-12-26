<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы offers. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class Offer extends CatalogModel
{
    // Для новых нативных записей работают штатные даты Eloquent. Импорт через Db сохраняет неизвестные даты NULL.
    public $timestamps=true;
    protected $table='offers';
    public function card(){return $this->belongsTo(SellerCard::class,'card_id');}
    public function variant(){return $this->belongsTo(ProductVariant::class,'variant_id');}
    public function product(){return $this->belongsTo(Product::class,'product_id');}
    public function coverage(){return $this->hasMany(OfferCoverage::class,'offer_id');}
    public function categories(){return $this->belongsToMany(Category::class,'offer_categories','offer_id','category_id');}
}
