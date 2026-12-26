<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
use App\Ksan\ApiBalances;
final class BalancesCheckCommand extends Command
{
    protected $signature='ksan:balances:check';
    protected $description='Обновить истёкший 30-минутный кеш балансов поддерживаемых API';
    public function handle(ApiBalances $balances):int
    {
        $failed=false;
        foreach($balances->refresh()as $row){$this->line($row['label'].' · '.$row['status']);if($row['status']==='error')$failed=true;}
        return $failed?self::FAILURE:self::SUCCESS;
    }
}
