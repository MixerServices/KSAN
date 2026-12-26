<?php
declare(strict_types=1);
namespace App\Ksan\Setup;
use App\Ksan\Parser\{PrivateFiles,ParserException};
/** Общая блокировка обновления: парсер держит shared, installer/upgrade — exclusive. */
final class OperationLock
{
    private mixed $handle=null;
    public static function projectPath(): string {return storage_path('app/private/ksan/deployment/operation.lock');}
    public static function acquire(string $path,bool $exclusive,int $wait=0): self
    {
        PrivateFiles::directory(dirname($path));
        if(is_link($path))throw new \RuntimeException('Нельзя использовать символическую ссылку вместо блокировки обновления.');
        $self=new self;$self->handle=@fopen($path,'c+b');
        if(!$self->handle)throw new \RuntimeException('Нет доступа к блокировке обновления.');
        @chmod($path,0660);$end=microtime(true)+max(0,$wait);
        do {
            if(flock($self->handle,($exclusive?LOCK_EX:LOCK_SH)|LOCK_NB))return $self;
            if(microtime(true)>=$end)break;
            usleep(100000);
        }while(true);
        $self->release();
        throw new ParserException('PROJECT_BUSY',$exclusive?'Есть активный парсер или другое обновление. Данные не изменены; дождитесь завершения и повторите ту же команду.':'Проект обновляется. Новый запуск сканера пока запрещён.');
    }
    public function release(): void {if(is_resource($this->handle)){flock($this->handle,LOCK_UN);fclose($this->handle);}$this->handle=null;}
    public function __destruct(){$this->release();}
}
