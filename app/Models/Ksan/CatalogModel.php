<?php
declare(strict_types=1);
namespace App\Models\Ksan;
use Illuminate\Database\Eloquent\Model;
/** Базовая модель только для доверенного административного кода. Не вызывайте forceFill с запросом посетителя. */
abstract class CatalogModel extends Model
{
    protected $connection='ksan';
    protected $guarded=['*'];
    // Даты в исходных отзывах могут быть неизвестны: импорт сохраняет NULL, а не придумывает created_at.
    public $timestamps=false;
}
