<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\{Db,Media,Text};
use Illuminate\Console\Command;
/** Безопасный импорт локального изображения с назначением UID; URL источника не принимается. */
final class MediaCommand extends Command
{
    protected $signature='ksan:media-import {file} {--uid= : Необязательное уникальное имя PNG/JPEG/WebP}';
    protected $description='Скопировать локальное изображение в хранилище Ksan и вывести UID';
    public function handle(): int
    {
        try{
            $media=new Media(Db::open(config('ksan.database')),config('ksan.media_path'),(int)config('ksan.media_max_bytes'));
            $result=$media->import((string)$this->argument('file'),null,$this->option('uid')?:null);
            $this->line(Text::json($result));return self::SUCCESS;
        }catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
