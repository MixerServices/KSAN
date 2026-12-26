<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Правило продвижения; административный редактор проверяет аудиторию, цель и интервалы времени. */
final class PromotionRule extends CatalogModel
{
    protected $table='promotion_rules';
    public $timestamps=true;
}
