<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы products. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class Product extends CatalogModel
{
    // Для новых нативных записей работают штатные даты Eloquent. Импорт через Db сохраняет неизвестные даты NULL.
    public $timestamps=true;
    protected $table='products';
    public function offers(){return $this->hasMany(Offer::class,'product_id');}
    public function reviews(){return $this->hasMany(ProductReview::class,'product_id');}
    public function categories(){return $this->belongsToMany(Category::class,'product_categories','product_id','category_id');}
}
