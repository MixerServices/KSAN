<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\ExchangeRates;
use Illuminate\Console\Command;
final class RatesRefreshCommand extends Command
{
    protected $signature='ksan:rates:refresh {--force : Обновить до наступления интервала}';
    protected $description='Обновить USD/RUB/BYN/EUR/UAH/KZT и BTC/USDT без запросов к ИИ';
    public function handle(ExchangeRates $rates): int
    {
        try{$s=$rates->refresh((bool)$this->option('force'));}catch(\Throwable){$this->error('RATES_STORAGE: обновление не сохранено или не читается. Выполните ksan:upgrade, проверьте права PHP/CLI и ksan:rates:status.');return 1;}if(!empty($s['disabled'])){$this->warn('Курсы отключены.');return 0;}
        if(!empty($s['busy'])){$this->info('Обновление уже выполняется.');return 0;}$failed=false;
        foreach(['fiat','crypto']as $kind){$g=$s['groups'][$kind]??[];$bad=!empty($g['error'])||empty($g['rates']);$failed=$failed||$bad;$this->line($kind.': '.($bad?(empty($g['rates'])?'недоступно; успешных данных ещё нет':'ошибка обновления; прежний курс сохранён'):'OK').' · '.($g['source']??'нет источника').(!empty($g['fallback'])?' · резерв':'').(!empty($g['source_at'])?' · котировка '.gmdate('d.m.Y H:i',(int)$g['source_at']).' UTC':(!empty($g['received_at'])?' · получено '.gmdate('d.m.Y H:i',(int)$g['received_at']).' UTC':'')));}
        foreach(ExchangeRates::CURRENCIES as $code)if($code!=='USD'&&!$rates->quote('USD',$code)){$failed=true;$this->error('USD/'.$code.': курс не читается после сохранения.');}
        $this->line('Хранилище: '.$rates->storage().'; проверка: php artisan ksan:rates:status');return $failed?1:0;
    }
}
