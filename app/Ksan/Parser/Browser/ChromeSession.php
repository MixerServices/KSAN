<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
/** Старый механизм отключён. Используйте DuskDriver; полные страницы не сохраняются. */
final class ChromeSession
{
    public function __construct(...$unused){throw new \App\Ksan\Parser\ParserException('LEGACY_PARSER_DISABLED','Старый CDP/snapshot API отключён. Используйте Laravel Dusk.');}
}
