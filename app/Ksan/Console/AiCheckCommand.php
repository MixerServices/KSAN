<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\{Ai,AiFailure,AiDiagnostics,State,Db};
use Illuminate\Console\Command;

/** Сеть только по явному --request. Пробный вызов расходует обычный лимит API. */
final class AiCheckCommand extends Command
{
    protected $signature='ksan:ai-check {--request : Выполнить небольшой платный API-запрос}';
    protected $description='Показать причины offline и при необходимости проверить реальное подключение';
    public function handle(): int
    {
        try {
            $cfg=config('ksan');$state=new State(Db::open($cfg['state_database']));$d=AiDiagnostics::snapshot($cfg,$state);
            $this->line('Провайдер: '.$d['provider'].'; модель: '.$d['model']);
            $this->line('Ключ: '.($d['key_present']?'задан':'отсутствует').'; прокси: '.($d['proxy_present']?'настроен':'не задан'));
            $this->line('Причина: '.$d['description']);$this->line('Формат: '.$d['format'].'; ожидание: '.$d['timeout'].' сек.');
            if(!$this->option('request')){$this->info('Сеть не проверялась. Для проверки: php artisan ksan:ai-check --request');return self::SUCCESS;}
            $this->line('Запускается минимальная проверка модели. Она учитывается в бюджете API.');
            $answer=(new Ai($cfg,$state,'cli:diagnostic'))->complete('verifier',['facts'=>[['ref'=>'test','name'=>'Тестовый товар']],'answer'=>['text'=>'Название: Тестовый товар']],['type'=>'object','properties'=>['supported'=>['type'=>'boolean']],'required'=>['supported'],'additionalProperties'=>false]);
            if(!array_key_exists('supported',$answer)||!is_bool($answer['supported']))throw new \RuntimeException('Модель вернула JSON, но не ожидаемый формат.');
            $this->info('API ответил корректным JSON. Сетевой тест выполнен.');return self::SUCCESS;
        } catch(AiFailure $e){$this->error(AiDiagnostics::describe($e->reason).' ['.$e->reason.']');return self::FAILURE;}
        catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
