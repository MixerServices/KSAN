<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\{Db,MediaMaintenance,Text};
use Illuminate\Console\Command;
final class MediaRepairCommand extends Command
{
    protected $signature='ksan:media:repair {--permissions : Разрешить чтение медиа и проход к каталогу; chmod только по возможности}';
    protected $description='Проверить локальные изображения, восстановить пустые связи профилей и показать проблемы доступа';
    public function handle(): int
    {
        try{
            $report=(new MediaMaintenance(Db::open(config('ksan.database')),config('ksan.media_path'),storage_path('app')))->run((bool)$this->option('permissions'));
            $this->line(Text::json($report));
            $this->line('Проверка выполнена от пользователя CLI. Проверяйте доступ PHP-FPM отдельно; произвольные права ОС обойти нельзя.');
            if(!$report['watermark_gd'])$this->warn('PHP GD отсутствует: картинки доступны, но водяной знак не наносится.');
            return $report['missing']||$report['unreadable']?self::FAILURE:self::SUCCESS;
        }catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
