<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Parser\{RunStore, ParserException};
final class ParserRunsCommand extends Command
{
    protected $signature = 'ksan:parser:runs {--limit=20 : От 1 до 100}';
    protected $description = 'Последние запуски парсера без cookies, query-параметров и содержимого страниц';
    public function handle(): int
    {
        try {
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100]]);
            if ($limit === false) throw new ParserException('INVALID_LIMIT', '--limit должен быть от 1 до 100.');
            $rows = [];
            foreach (app(RunStore::class)->recent($limit) as $r) {
                $rows[] = [$r['id'], $r['marketplace'].'/'.$r['profile'], $r['step'], $r['status'], $r['error_code'] ?? '-',
                    gmdate('Y-m-d H:i:s', $r['started_at']), time() - $r['heartbeat_at']];
            }
            $this->table(['Run ID','Профиль','Шаг','Статус','Код','Начало UTC','Heartbeat, с'], $rows);
            $this->line('После SIGKILL/сбоя ОС running-состояние может остаться устаревшим; проверяйте PID/Chrome. Не удаляйте SingletonLock вслепую.');
            return self::SUCCESS;
        } catch (\Throwable $e) { $this->error(ParserException::safe($e)->getMessage()); return self::FAILURE; }
    }
}
