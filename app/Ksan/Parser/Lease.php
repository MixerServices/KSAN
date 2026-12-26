<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

/** flock держится весь срок жизни Chrome. Файлы lock намеренно НЕ удаляются. */
final class Lease
{
    private array $handles = [];
    public static function acquire(string $root, string $marketplace, string $profile, int $limit): self
    {
        PrivateFiles::key($marketplace); PrivateFiles::key($profile);
        if ($limit < 1 || $limit > 32) throw new ParserException('INVALID_LIMIT', 'Лимит браузеров должен быть от 1 до 32.');
        $lease = new self();
        try {
            $profilePath = PrivateFiles::directory($root.'/locks/profiles/'.$marketplace).'/'.$profile.'.lock';
            if (!$lease->lock($profilePath)) throw new ParserException('PROFILE_BUSY', 'Этот профиль уже занят другим парсером. Выберите другой --account.');
            $slots = PrivateFiles::directory($root.'/locks/slots/'.$marketplace);
            for ($i = 1; $i <= $limit; $i++) {
                if ($lease->lock($slots.'/'.$i.'.lock')) return $lease;
            }
            throw new ParserException('MARKETPLACE_BUSY', 'Достигнут лимит параллельных браузеров площадки.');
        } catch (\Throwable $e) { $lease->release(); throw $e; }
    }

    public static function configuration(string $root, int $platform,int $waitMilliseconds=0): self
    {
        if($platform<1)throw new ParserException('INVALID_PLATFORM','Неверный ID площадки.');
        $lease=new self();
        if($waitMilliseconds<0||$waitMilliseconds>10000)throw new ParserException('INVALID_SETTING','Недопустимое ожидание блокировки.');
        $path=PrivateFiles::directory($root.'/locks/settings').'/platform-'.$platform.'.lock';
        $until=microtime(true)+$waitMilliseconds/1000;
        do {
            if($lease->lock($path))return $lease;
            if(microtime(true)>=$until)break;
            usleep(20000);
        }while(true);
        throw new ParserException('SETTINGS_BUSY','Настройки площадки сейчас меняются. Повторите действие.');
    }
    public static function profile(string $root,string $marketplace,string $profile): self
    {
        PrivateFiles::key($marketplace);PrivateFiles::key($profile);$lease=new self();
        if(!$lease->lock(PrivateFiles::directory($root.'/locks/profiles/'.$marketplace).'/'.$profile.'.lock'))
            throw new ParserException('PROFILE_BUSY','Аккаунт занят парсером. Сначала остановите его запуск.');
        return $lease;
    }
    private function lock(string $path): bool
    {
        if (is_link($path)) throw new ParserException('SYMLINK_PATH', 'Недопустимая ссылка вместо lock-файла.');
        $fp = @fopen($path, 'c+b');
        if (!$fp) throw new ParserException('LOCK_WRITE', 'Не удалось открыть lock-файл.');
        @chmod($path, 0660);
        if (!flock($fp, LOCK_EX | LOCK_NB)) { fclose($fp); return false; }
        ftruncate($fp, 0); fwrite($fp, (string) getmypid()); fflush($fp);
        $this->handles[] = $fp;
        return true;
    }
    public function release(): void
    {
        foreach (array_reverse($this->handles) as $fp) { flock($fp, LOCK_UN); fclose($fp); }
        $this->handles = [];
    }
    public function __destruct() { $this->release(); }
}
