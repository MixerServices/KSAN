<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

/** Приватные локальные файлы. Имена площадок/профилей не превращаются в произвольные пути. */
final class PrivateFiles
{
    public static function key(string $value): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $value)) {
            throw new ParserException('INVALID_KEY', 'Имя площадки/профиля: 1–64 символа a-z, 0-9, _ или -.');
        }
        return $value;
    }
    public static function directory(string $path,bool $shared=true): string
    {
        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1f\x7f]/', $path) || str_contains($path, '\\')) {
            throw new ParserException('INVALID_PATH', 'Нужен абсолютный локальный POSIX-путь приватного каталога.');
        }
        $current = '';
        foreach (explode('/', trim($path, '/')) as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') throw new ParserException('INVALID_PATH', 'Переходы .. в путях парсера запрещены.');
            $current .= '/'.$part;
            if (is_link($current)) throw new ParserException('SYMLINK_PATH', 'Путь парсера не должен содержать символические ссылки.');
            if(!is_dir($current)){
                $created=@mkdir($current,$shared?0775:0700);
                if(!$created&&!is_dir($current))throw new ParserException('DIRECTORY_WRITE','Не удалось создать папку парсера: '.$current.'. Проверьте доступ на запись или ACL.');
                if($created)@chmod($current,$shared?0775:0700); // Best effort; actual writes decide.
            }
        }
        // Ownership and chmod are not prerequisites: ACLs and shared volumes may grant writes.
        $probe=$current.'/.ksan-write-'.bin2hex(random_bytes(8));
        $handle=@fopen($probe,'xb');
        if(!$handle)throw new ParserException('DIRECTORY_WRITE','Не удалось записать пробный файл в '.$current.'. Нужна запись для текущего пользователя или общей группы.');
        try{if(fwrite($handle,'1')!==1)throw new ParserException('DIRECTORY_WRITE','Не удалось записать данные в '.$current.'.');}
        finally{fclose($handle);@unlink($probe);}
        return $current;
    }
    public static function write(string $path, string $data,bool $shared=true): void
    {
        self::directory(dirname($path),$shared);
        if (is_link($path)) throw new ParserException('SYMLINK_PATH', 'Нельзя записывать файл парсера через символическую ссылку.');
        $tmp = $path.'.tmp-'.bin2hex(random_bytes(8));
        $fp = @fopen($tmp, 'xb');
        if (!$fp) throw new ParserException('FILE_WRITE', 'Не удалось создать приватный файл парсера.');
        try {
            @chmod($tmp, $shared?0660:0600); // Shared service group; failure is harmless when the real write works.
            $offset = 0;
            while ($offset < strlen($data)) {
                $n = fwrite($fp, substr($data, $offset));
                if ($n === false || $n === 0) throw new ParserException('FILE_WRITE', 'Ошибка записи файла парсера.');
                $offset += $n;
            }
            fflush($fp);
            fclose($fp); $fp = null;
            if (!rename($tmp, $path)) throw new ParserException('FILE_WRITE', 'Не удалось сохранить файл парсера.');
        } finally {
            if (is_resource($fp)) fclose($fp);
            if (is_file($tmp)) @unlink($tmp);
        }
    }
    /** В журнале хранится только origin, не путь, query, fragment или данные авторизации. */
    public static function origin(string $url): string
    {
        $p = parse_url($url);
        if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http','https'], true) || empty($p['host'])) return '[internal page]';
        return strtolower($p['scheme']).'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
    }
}
