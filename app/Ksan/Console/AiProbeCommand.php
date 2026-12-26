<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\{AiHealth,State};
use Illuminate\Console\Command;
final class AiProbeCommand extends Command
{
    protected $signature='ksan:ai-probe {--recovering : Проверять только ранее недоступный API}';
    protected $description='Ограниченная проба восстановления API; расходует небольшой бюджет провайдера';
    public function handle(): int
    {
        try{$s=(new AiHealth(config('ksan'),app(State::class)))->probe((bool)$this->option('recovering'));$this->line($s['label']);return self::SUCCESS;}
        catch(\Throwable){$this->error('Проба недоступна. Проверьте установку схемы и настройки.');return self::FAILURE;}
    }
}
