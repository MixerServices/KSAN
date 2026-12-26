<?php
declare(strict_types=1);
namespace App\Ksan;
/** Бюджет служебного JSON не равен объёму каталога. SQL-фильтры всегда выполняет сервер. */
final class AiBudget
{
    public static function cap(array $ai): int
    { $configured=(int)($ai['model_output_limit']??0);return $configured>0?max(512,min(131072,$configured)):131072; }
    public static function initial(string $task,array $ai): int
    {
        $limit=match($task){'planner'=>max(512,min(65536,(int)($ai['planner_tokens']??16384))),
            'writer'=>max(512,min(16384,(int)($ai['writer_tokens']??2200))),'dialogue'=>800,'verifier'=>1000,default=>4000};
        return min($limit,self::cap($ai));
    }
    public static function truncated(string $task,int $current,array $ai): int
    {
        if($task!=='planner')return $current;
        $ceiling=max($current,min(131072,(int)($ai['planner_retry_tokens']??32768)));
        return min(self::cap($ai),$ceiling);
    }
}
