<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
/** Удаление никогда не следует по symlink; блокировку вызывающая сторона держит до завершения. */
final class Profiles
{
    public function __construct(private string $root) {}
    public function path(int $platform,int $account): string
    {
        if($platform<1||$account<1)throw new ParserException('INVALID_ACCOUNT','Неверный ID площадки/аккаунта.');
        return rtrim($this->root,'/').'/profiles/platform-'.$platform.'/account-'.$account;
    }
    public function prepare(int $platform,int $account,int $version,bool $allowReset=true): string
    {
        $path=$this->path($platform,$account);
        if(is_dir($path)||is_link($path)){
            if(is_link($path))throw new ParserException('SYMLINK_PATH','Профиль не должен быть symlink.');
            $old=@file_get_contents($path.'/.ksan-credential-version');
            if($old!==(string)$version){
                if(!$allowReset)throw new ParserException('PROFILE_RESET_REQUIRED','Версия профиля устарела. Диагностика не удаляет его; выполните явную очистку или обычный запуск.');
                $this->clear($platform,$account);
            }
        }
        PrivateFiles::directory($path);PrivateFiles::write($path.'/.ksan-credential-version',(string)$version);
        return $path;
    }
    public function clear(int $platform,int $account): void
    {
        $path=$this->path($platform,$account);
        // Проверяем родителей до рекурсивного удаления; mkdir создаёт только приватный родитель.
        PrivateFiles::directory(dirname($path));
        if(is_link($path))throw new ParserException('SYMLINK_PATH','Профиль не должен быть symlink.');
        if(!is_dir($path))return;
        // Чужой Chrome, запущенный не через KSAN, не должен лишиться живого профиля.
        $lock=$path.'/SingletonLock';
        if(is_link($lock)||file_exists($lock))throw new ParserException('EXTERNAL_PROFILE_LOCK','Chrome оставил SingletonLock. Закройте браузер; после проверки процесса удалите устаревший lock вручную.');
        self::removeTree($path);
    }
    private static function removeTree(string $path): void
    {
        foreach(new \FilesystemIterator($path,\FilesystemIterator::SKIP_DOTS)as $entry){
            $p=$entry->getPathname();
            if($entry->isLink()||!$entry->isDir()){if(!@unlink($p))throw new ParserException('PROFILE_DELETE','Нет прав удаления файла профиля.');}
            else self::removeTree($p);
        }
        if(!@rmdir($path))throw new ParserException('PROFILE_DELETE','Не удалось удалить каталог профиля.');
    }
}
