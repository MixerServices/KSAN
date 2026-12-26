<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Метаданные локального файла. Создание через Media, чтобы запись не отрывалась от реального изображения. */
final class MediaAsset extends CatalogModel
{
    protected $table='media_assets';
    public function thumbnail(){return $this->belongsTo(self::class,'thumb_uid','uid');}
}
