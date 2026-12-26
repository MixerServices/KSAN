<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Вариант общей модели: упаковка и вес. Цена и территория принадлежат предложению продавца. */
final class ProductVariant extends CatalogModel
{
    protected $connection='ksan';
    protected $table='product_variants';
    protected $guarded=['id'];
    protected function casts(): array{return ['attributes_json'=>'array','weight_grams'=>'float','pack_quantity'=>'float','is_edit_locked'=>'boolean'];}
}
