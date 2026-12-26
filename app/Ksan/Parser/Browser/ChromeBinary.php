<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
use App\Ksan\Parser\ParserException;

/** Ищет установленный браузер. Не скачивает программы и не выполняет shell-команды. */
final class ChromeBinary
{
    public static function resolve(string $configured='',?string $path=null,?array $fallbacks=null): string
    {
        $configured=trim($configured);
        if ($configured!=='') {
            if (!self::executable($configured)) throw new ParserException('CHROME_MISSING',
                'KSAN_PARSER_CHROME указывает на отсутствующий или неисполняемый файл. Укажите действительный абсолютный путь либо оставьте значение пустым для поиска установленного Chrome/Chromium.');
            return $configured;
        }
        $names=['google-chrome','google-chrome-stable','chromium','chromium-browser'];
        foreach (explode(PATH_SEPARATOR,$path??(getenv('PATH')?:'')) as $dir) {
            // Относительные пути и текущая папка не участвуют в автоматическом поиске исполняемых файлов.
            if ($dir==='' || $dir[0]!=='/') continue;
            foreach ($names as $name) {
                $candidate=rtrim($dir,'/').'/'.$name;
                if (self::executable($candidate)) return $candidate;
            }
        }
        $fallbacks??=[
            '/usr/bin/google-chrome','/usr/bin/google-chrome-stable','/usr/bin/chromium',
            '/usr/bin/chromium-browser','/opt/google/chrome/chrome','/snap/bin/chromium',
            '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
            '/Applications/Chromium.app/Contents/MacOS/Chromium',
        ];
        foreach ($fallbacks as $candidate) if (is_string($candidate) && self::executable($candidate)) return $candidate;
        throw new ParserException('CHROME_MISSING',
            'Chrome/Chromium не найден. Установите сам браузер отдельно: Dusk устанавливает ChromeDriver, не Chrome. Затем оставьте KSAN_PARSER_CHROME пустым или укажите абсолютный путь.');
    }
    private static function executable(string $file): bool
    { return $file!=='' && $file[0]==='/' && !str_contains($file,"\0") && is_file($file) && is_executable($file); }
}
