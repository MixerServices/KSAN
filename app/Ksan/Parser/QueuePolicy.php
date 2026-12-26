<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

/** Runs at application boot, before Laravel constructs/caches a queue connection. */
final class QueuePolicy
{
    public const DEFAULT_RETRY_AFTER=43200;
    public const MARGIN=30;

    /** Do not replace database/Redis credentials, tables, prefixes or a larger existing timeout. */
    public static function connections(array $connections,string $selected,int $retryAfter=self::DEFAULT_RETRY_AFTER): array
    {
        if($selected==='ksan_parser'&&!isset($connections[$selected])){
            $base=$connections['database']??null;
            if(is_array($base)&&($base['driver']??null)==='database'){
                $connections[$selected]=$base;
                $connections[$selected]['queue']='ksan-parser';
            }
        }
        if(isset($connections[$selected])&&in_array($connections[$selected]['driver']??'', ['database','redis','beanstalkd'],true)){
            $connections[$selected]['retry_after']=max(self::DEFAULT_RETRY_AFTER,$retryAfter,(int)($connections[$selected]['retry_after']??0));
        }
        return $connections;
    }

    public static function install(object $config): void
    {
        $selected=(string)$config->get('ksan-parser.queue_connection','database');
        $all=self::connections((array)$config->get('queue.connections',[]),$selected,(int)$config->get('ksan-parser.queue_retry_after',self::DEFAULT_RETRY_AFTER));
        $config->set('queue.connections',$all);
    }

    public static function inspect(string $connection,mixed $settings,int $timeout): array
    {
        $q=is_array($settings)?$settings:[];
        $driver=(string)($q['driver']??'missing');
        $valid=in_array($driver,['database','redis','beanstalkd','sqs'],true);
        $retry=$driver==='sqs'?null:(int)($q['retry_after']??0);
        $required=$timeout+self::MARGIN+1;
        return ['connection'=>$connection,'driver'=>$driver,'retry_after'=>$retry,'job_timeout'=>$timeout,
            'required_minimum'=>$required,'suggested_retry_after'=>max(self::DEFAULT_RETRY_AFTER,(int)(ceil(($timeout+120)/600)*600)),
            'valid'=>$valid&&($driver==='sqs'||$retry>=$required),'external_visibility'=>$driver==='sqs'];
    }

    public static function assertSafe(string $connection,mixed $settings,int $timeout): array
    {
        $v=self::inspect($connection,$settings,$timeout);
        if(!in_array($v['driver'],['database','redis','beanstalkd','sqs'],true))
            throw new ParserException('QUEUE_DRIVER','Подключение '.$connection.': нужна асинхронная очередь database/redis/beanstalkd/sqs; получено '.$v['driver'].'.');
        if(!$v['valid'])throw new ParserException('QUEUE_RETRY_AFTER','Подключение '.$connection.' ('.$v['driver'].'): фактический retry_after='.$v['retry_after'].' с, timeout задания='.$timeout.' с. Нужно не менее '.$v['required_minimum'].' с. Укажите KSAN_PARSER_QUEUE_RETRY_AFTER='.$v['suggested_retry_after'].', выполните config:clear и перезапустите работников. Диагностика: php artisan ksan:parser:queue-check.');
        return $v;
    }
}
