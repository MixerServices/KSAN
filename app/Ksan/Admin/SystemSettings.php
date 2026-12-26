<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\Parser\Vault;
use App\Ksan\SecretFiles as PrivateFiles;

/** Открытые JSON overrides вне .env; доступ root и права 0600. Один атомарный файл; стабильная блокировка + проверка версии. */
final class SystemSettings
{
    public function __construct(private string $path,private Vault $vault,private array $base,private ?string $legacyPath=null) {}
    public function __debugInfo(): array { return ['settings'=>'[redacted]']; }
    public function __serialize(): array { throw new \LogicException('SETTINGS_NOT_SERIALIZABLE'); }
    private function read(): array
    {
        if(is_link($this->path))throw new \RuntimeException('SETTINGS_UNSAFE_PATH');
        $path=$this->path;
        if(!is_file($path)){
            if(!$this->legacyPath||!is_file($this->legacyPath))return ['revision'=>0,'values'=>[]];
            $path=$this->legacyPath;
        }
        if(is_link($path))throw new \RuntimeException('SETTINGS_UNSAFE_PATH');
        $bytes=file_get_contents($path);
        if(!is_string($bytes)||strlen($bytes)>131072)throw new \RuntimeException('SETTINGS_READ_FAILED');
        try {$data=json_decode(str_starts_with(ltrim($bytes),'{')?$bytes:$this->vault->decrypt($bytes),true,16,JSON_THROW_ON_ERROR);}
        catch(\Throwable){throw new \RuntimeException('SETTINGS_DECRYPT_FAILED');}
        if(!is_array($data)||!is_int($data['revision']??null)||!is_array($data['values']??null))throw new \RuntimeException('SETTINGS_INVALID');
        // v23: прежнее разрешённое значение 6–32 не должно блокировать запуск после обновления.
        $oldLimit=$data['values']['KSAN_PARSER_BROWSERS']??null;
        if(is_int($oldLimit)&&$oldLimit>5&&$oldLimit<=32)$data['values']['KSAN_PARSER_BROWSERS']=5;
        foreach($data['values'] as $id=>$v)SystemSettingsSchema::validate($id,$v);
        return $data;
    }
    private function baseValue(string $path): mixed
    {
        $v=$this->base;foreach(explode('.',$path) as $part){if(!is_array($v)||!array_key_exists($part,$v))return null;$v=$v[$part];}return $v;
    }
    private function effective(array $overrides,string $id): mixed
    {
        if($id==='KSAN_CAPTCHA_PROXY'&&!array_key_exists($id,$overrides)&&$this->baseValue('ksan-captcha.proxy_inherit'))return $this->effective($overrides,'KSAN_PARSER_PROXY');
        $value=array_key_exists($id,$overrides)?$overrides[$id]:$this->baseValue(SystemSettingsSchema::fields()[$id]['path']);
        return $id==='KSAN_PARSER_BROWSERS'&&is_int($value)&&$value>5&&$value<=32?5:$value;
    }
    public function snapshot(bool $reveal=false): array
    {
        $data=$this->read();$fields=[];
        foreach(SystemSettingsSchema::fields() as $id=>$f){
            $value=$this->effective($data['values'],$id);$secret=SystemSettingsSchema::secret($f);
            $fields[$id]=$f+['value'=>$secret&&!$reveal?'':$value,'configured'=>$value!==''&&$value!==null,'overridden'=>array_key_exists($id,$data['values']),'secret'=>$secret];
        }
        return ['revision'=>$data['revision'],'fields'=>$fields,'groups'=>SystemSettingsSchema::GROUPS];
    }
    /** Только доверенный bootstrap вызывает apply; HTTP-страница получает лишь snapshot(). */
    public function apply(): void
    {
        $data=$this->read();config($this->base);
        foreach($data['values'] as $id=>$value)config([SystemSettingsSchema::fields()[$id]['path']=>$value]);
        config(['ksan-captcha.proxy'=>$this->effective($data['values'],'KSAN_CAPTCHA_PROXY'),'ksan-parser.max_browsers_per_marketplace'=>$this->effective($data['values'],'KSAN_PARSER_BROWSERS')]);
        config(['queue.connections'=>\App\Ksan\Parser\QueuePolicy::connections((array)config('queue.connections'),(string)config('ksan-parser.queue_connection'),(int)config('ksan-parser.queue_retry_after'))]);
    }
    public function migrateLegacy(): bool
    {
        if(is_file($this->path)||!$this->legacyPath||!is_file($this->legacyPath))return false;
        PrivateFiles::directory(dirname($this->path));$lock=$this->path.'.lock';
        if(is_link($lock))throw new \RuntimeException('SETTINGS_UNSAFE_PATH');
        $fp=fopen($lock,'c');if(!$fp)throw new \RuntimeException('SETTINGS_WRITE_FAILED');chmod($lock,0600);
        try{
            if(!flock($fp,LOCK_EX))throw new \RuntimeException('SETTINGS_LOCK_FAILED');
            if(is_file($this->path))return false;
            $data=$this->read();$data['format']='ksan-settings-v17';
            PrivateFiles::write($this->path,json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));return true;
        }finally{flock($fp,LOCK_UN);fclose($fp);}
    }
    public function save(array $actor,#[\SensitiveParameter] array $changes,int $revision): array
    {
        if(empty($actor['is_root'])||!empty($actor['blocked']))throw new \RuntimeException('ADMIN_FORBIDDEN');
        if(count($changes)>count(SystemSettingsSchema::fields()))throw new FieldError(['settings'=>'Слишком много параметров.']);
        PrivateFiles::directory(dirname($this->path));$lock=$this->path.'.lock';
        if(is_link($lock))throw new \RuntimeException('SETTINGS_UNSAFE_PATH');
        $mask=umask(0077);$fp=fopen($lock,'c');umask($mask);
        if(!$fp)throw new \RuntimeException('SETTINGS_WRITE_FAILED');
        try {
            if(!chmod($lock,0600)||!flock($fp,LOCK_EX))throw new \RuntimeException('SETTINGS_LOCK_FAILED');
            $data=$this->read();if($revision!==$data['revision'])throw new \RuntimeException('ADMIN_RECORD_CHANGED');
            $values=$data['values'];$changed=[];
            foreach($changes as $id=>$change){
                $field=SystemSettingsSchema::fields()[$id]??throw new FieldError(['settings'=>'Неизвестный параметр.']);
                if(!is_array($change)||array_diff(array_keys($change),['action','value']))throw new FieldError(['settings'=>'Некорректное изменение настройки.']);
                $action=$change['action']??'keep';
                if($action==='keep')continue;
                if($action==='reset')unset($values[$id]);
                elseif($action==='set'){
                    $value=$change['value']??'';
                    if(!is_scalar($value))throw new FieldError(['settings'=>'Неверный формат значения.']);
                    // Пустой secret input никогда случайно не стирает ключ.
                    if(SystemSettingsSchema::secret($field)&&trim((string)$value)==='')continue;
                    $values[$id]=SystemSettingsSchema::validate($id,$value);
                }elseif($action==='clear'&&SystemSettingsSchema::secret($field))$values[$id]='';
                else throw new FieldError(['settings'=>'Неизвестное действие настройки.']);
                if(($data['values'][$id]??null)!==($values[$id]??null)||array_key_exists($id,$data['values'])!==array_key_exists($id,$values))$changed[]=$id;
            }
            $first=(int)($this->effective($values,'KSAN_LINK_PROXY_FIRST')??9050);$last=(int)($this->effective($values,'KSAN_LINK_PROXY_LAST')??9060);
            if($last<$first||$last-$first>31)throw new FieldError(['settings'=>'Для проверки ссылок нужен возрастающий диапазон не более 32 SOCKS5h-портов.']);
            $destinationChanged=$this->effective($values,'AI_PROVIDER')!==$this->effective($data['values'],'AI_PROVIDER')||$this->effective($values,'AI_ENDPOINT')!==$this->effective($data['values'],'AI_ENDPOINT');
            if($destinationChanged&&$this->effective($values,'AI_API_KEY')!==''&&(!in_array($changes['AI_API_KEY']['action']??'keep',['set','clear'],true)||trim((string)($changes['AI_API_KEY']['value']??''))===''))
                throw new FieldError(['settings'=>'При смене сервиса или адреса ИИ введите подходящий ключ заново либо явно очистите его. Старый ключ не отправляется новому сервису.']);
            if(str_starts_with((string)$this->effective($values,'AI_ENDPOINT'),'http://')&&!$this->effective($values,'AI_ALLOW_HTTP'))throw new FieldError(['settings'=>'Для HTTP-адреса локальной модели явно разрешите HTTP либо используйте HTTPS.']);
            if($changed)PrivateFiles::write($this->path,json_encode(['format'=>'ksan-settings-v17','revision'=>$revision+1,'values'=>$values],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
            return $changed;
        } finally {flock($fp,LOCK_UN);fclose($fp);}
    }
}
