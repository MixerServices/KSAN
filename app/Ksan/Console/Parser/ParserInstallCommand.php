<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Db;
use App\Ksan\Parser\{PrivateFiles, RunStore, ParserException};
final class ParserInstallCommand extends Command
{
    protected $signature = 'ksan:parser:install';
    protected $description = 'Создать отдельную приватную базу браузерного парсера, не меняя каталог';
    public function handle(): int
    {
        $mask = umask(0077);
        try {
            $path = (string) config('ksan-parser.database');
            foreach ([config('ksan.database'), config('ksan.state_database'), config('database.connections.sqlite.database')] as $protected) {
                if ($protected && ($path === $protected || (is_file($path) && realpath($path) === realpath($protected)))) {
                    throw new ParserException('WRONG_DATABASE', 'KSAN_PARSER_DATABASE должен быть отдельным файлом, не каталогом и не БД Laravel.');
                }
            }
            PrivateFiles::directory((string) config('ksan-parser.root'));
            PrivateFiles::directory(dirname($path));
            if (is_link($path)) throw new ParserException('SYMLINK_PATH', 'База парсера не должна быть символической ссылкой.');
            $db = Db::open($path, false, true);
            RunStore::install($db, database_path('ksan/parser.sql'));
            if (!chmod($path, 0600)) throw new ParserException('FILE_MODE', 'Не удалось установить права 0600 для parser.sqlite.');
            $this->info('База parser.sqlite готова. Каталог, state.sqlite, .env и таблицы очереди не изменялись.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $safe = ParserException::safe($e); $this->error($safe->reason.': '.$safe->getMessage()); return self::FAILURE;
        } finally { umask($mask); }
    }
}
