<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы product_reviews. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class ProductReview extends CatalogModel
{
    // Для новых нативных записей работают штатные даты Eloquent. Импорт через Db сохраняет неизвестные даты NULL.
    public $timestamps=true;
    protected $table='product_reviews';
    
}
