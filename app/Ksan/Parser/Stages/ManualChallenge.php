<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Stages;
use App\Ksan\Parser\{Context,ParserException};
/** Заглушка для безопасного обновления v11. Ручной режим больше не используется. */
final class ManualChallenge
{
    public function __construct(PageInspector $inspector) {}
    public function wait(Context $c,PageState $state): PageState
    { throw new ParserException('MANUAL_MODE_REMOVED','Ручной этап удалён. Подключите автоматический ChallengeHandler в модуле площадки.'); }
}
