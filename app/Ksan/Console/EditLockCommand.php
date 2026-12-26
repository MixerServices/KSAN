<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\{Db,Text};
use App\Ksan\Admin\{Registry,Accounts};
use Illuminate\Console\Command;
/** Только CLI: ключ — число ID или JSON объекта составного первичного ключа. */
final class EditLockCommand extends Command
{
    protected $signature='ksan:edit-lock {table} {key} {--lock} {--unlock} {--state}';
    protected $description='Задать запрет веб-правок записи; снять запрет может только серверная команда';
    public function handle(): int
    {
        try {
            if((bool)$this->option('lock')===(bool)$this->option('unlock'))throw new \RuntimeException('Укажите ровно одно действие: --lock либо --unlock.');
            $table=(string)$this->argument('table');
            if($this->option('state')){if(!in_array($table,['admin_users','admin_prompts','admin_two_factor'],true))throw new \RuntimeException('Из state доступны только admin_users, admin_prompts и admin_two_factor.');}
            else Registry::get($table);
            $db=Db::open(config($this->option('state')?'ksan.state_database':'ksan.database'));
            $columns=$db->all('PRAGMA table_info('.$table.')');$keys=[];foreach($columns as $c)if($c['pk'])$keys[]=$c['name'];
            $raw=(string)$this->argument('key');$data=str_starts_with($raw,'{')?json_decode($raw,true,32,JSON_THROW_ON_ERROR):(count($keys)===1?[$keys[0]=>$raw]:[]);
            if(!is_array($data)||array_diff($keys,array_keys($data))||array_diff(array_keys($data),$keys))throw new \RuntimeException('Нужен полный ключ: '.implode(', ',$keys));
            $params=[];$parts=[];foreach($keys as $key){if(!is_scalar($data[$key]))throw new \RuntimeException('Ключ должен быть скалярным.');$parts[]=$key.'=?';$params[]=$data[$key];}
            $lock=$this->option('lock')?1:0;$n=$db->run('UPDATE '.$table.' SET is_edit_locked=? WHERE '.implode(' AND ',$parts),[$lock,...$params]);
            (new Accounts(Db::open(config('ksan.state_database'))))->audit(null,'cli_edit_lock',$table,Text::json($data),['locked'=>$lock]);
            $this->info('Изменено записей: '.$n.'. Запрет веб-редактирования: '.($lock?'да':'нет'));return self::SUCCESS;
        }catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
