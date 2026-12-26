<?php
declare(strict_types=1);
namespace App\Models\Ksan;
/** Модель таблицы platform_endpoints. Публичный поиск читает отфильтрованные представления, а не эту административную модель. */
final class PlatformEndpoint extends CatalogModel
{
    // Для новых нативных записей работают штатные даты Eloquent. Импорт через Db сохраняет неизвестные даты NULL.
    public $timestamps=true;
    protected $table='platform_endpoints';
    
}
