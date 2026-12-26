<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\ExchangeRates;
use Illuminate\Console\Command;
final class RatesStatusCommand extends Command
{
    protected $signature='ksan:rates:status {--json : Вывести JSON диагностики}';
    protected $description='Проверить сохранённые курсы тем же способом, что Векса; без сети и ИИ';
    public function handle(ExchangeRates $rates): int
    {
        try{
            $snapshot=$rates->snapshot();$rows=[];$missing=false;
            foreach(ExchangeRates::CURRENCIES as $code){if($code==='USD')continue;$q=$rates->quote('USD',$code);$missing=$missing||$q===null;$rows[]=['pair'=>'USD/'.$code,'value'=>$q['value']??null,'source'=>$q['source']??null,'stale'=>$q['stale']??null,'updated'=>$q['updated']??null];}
            $data=['storage'=>$rates->storage(),'state_database'=>(string)config('ksan.state_database'),'enabled'=>(bool)config('ksan.currency.enabled',true),'checked_at'=>$snapshot['checked_at']??null,'quotes'=>$rows];
            if($this->option('json'))$this->line(json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
            else{$this->line('Хранилище: '.$data['storage'].' · '.$data['state_database']);$this->table(['Пара','Курс','Источник','Состояние'],array_map(fn($r)=>[$r['pair'],$r['value']??'—',$r['source']??'—',$r['value']===null?'нет данных':($r['stale']?'устарел':'доступен')],$rows));}
            return $missing?1:0;
        }catch(\Throwable){$this->error('RATES_STORAGE: не удалось прочитать общую БД. Выполните ksan:upgrade; проверьте KSAN_STATE_DATABASE и права пользователя PHP/CLI.');return 1;}
    }
}
