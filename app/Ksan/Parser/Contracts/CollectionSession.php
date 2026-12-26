<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
/** Только доверенный PHP-адаптер задаёт JS; данные страницы никогда не исполняются. */
interface CollectionSession
{
    public function extract(string $script): array;
    /** Загрузка из карточки с cookies (строго по домену), Referer страницы и прокси браузера. Возвращает полные байты, без отрисовки IMG. */
    public function imageBytes(string $url,int $maxBytes): string;
}
