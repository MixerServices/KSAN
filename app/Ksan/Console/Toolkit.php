<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\{Db,Demo,Feed,Indexer,LegacyImport,Merger,State,Ai,FileCache,Text};
use Illuminate\Console\Command;
use RuntimeException;

/** Общая реализация административных команд. Доступна только из CLI, не через публичные HTTP-маршруты. */
final class Toolkit
{
    public function __construct(private Command $cmd){}
    private function db(bool $ro=false): Db{return Db::open(config('ksan.database'),$ro);}
    private function state(): State{return new State(Db::open(config('ksan.state_database')));}
    public static function installFile(string $path,string $schema): Db
    {
        $db=Db::open($path,false,true);
        $db->pdo->exec(file_get_contents(database_path('ksan/'.$schema.'.sql')));
        if($schema==='catalog')\App\Ksan\Schema::upgrade($db);
        return $db;
    }
    public function install(): void
    {
        $path=config('ksan.database');
        if(is_file($path)&&filesize($path)>0){
            $db=Db::open($path,true);
            $hasMeta=(bool)$db->value("SELECT 1 FROM sqlite_master WHERE type='table' AND name='meta'");
            if($hasMeta){
                foreach(['media_assets','promotion_rules','seller_cards'] as $table)if(!$db->value("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?",[$table]))throw new RuntimeException('Файл не относится к текущей схеме Ksan. Укажите новую базу; автоматически старая схема не изменяется.');
                if(!in_array((int)$db->value('SELECT schema_version FROM meta WHERE id=1'),\App\Ksan\Schema::SUPPORTED,true))throw new RuntimeException('Выбран файл другой схемы. Укажите НОВЫЙ KSAN_DATABASE, старый файл не меняйте.');
            }else{
                $tables=(int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
                if($tables>0)throw new RuntimeException('CATALOG_PARTIAL: в файле есть таблицы, но отсутствует meta. Автоматическая перезапись запрещена; требуется восстановление.');
            }
        }
        self::installFile($path,'catalog');self::installFile(config('ksan.state_database'),'state');
        $this->cmd->info('Каталог KSAN и отдельное состояние подготовлены без пересоздания существующих данных.');
        if($this->cmd->call('ksan:admin-init')!==0)throw new RuntimeException('Не удалось подготовить главного администратора. Повторите установку.');
    }
    public function demo(): void
    {
        $path=$this->cmd->option('path')?:storage_path('app/private/ksan-demo/catalog.sqlite');
        if(is_file($path))throw new RuntimeException('Демо не перезаписывает существующие файлы. Укажите новый --path.');
        $db=self::installFile($path,'catalog');$counts=(new Demo($db))->seed();
        $state=dirname($path).'/state.sqlite';if(!is_file($state))self::installFile($state,'state');
        $this->cmd->line(Text::json($counts));
        $this->cmd->info('Данные вымышленные. Для тестового поддомена укажите в .env:');
        $this->cmd->line('KSAN_DATABASE='.$path);$this->cmd->line('KSAN_STATE_DATABASE='.$state);
        $this->cmd->line('Затем: php artisan optimize:clear');
    }
    public function doctor(): void
    {
        $db=$this->db(true);$m=$db->one('SELECT * FROM meta WHERE id=1');
        $this->cmd->line('PHP: '.PHP_VERSION.'; PDO SQLite: '.($db->value('SELECT sqlite_version()')));
        $db->value("SELECT COUNT(*) FROM search_fts WHERE search_fts MATCH 'тест'");
        $foreign=$db->all('PRAGMA foreign_key_check');if($foreign)throw new RuntimeException('Нарушены связи каталога: '.Text::json(array_slice($foreign,0,10)));
        $this->cmd->line('Каталог: '.($m['demo']?'УЧЕБНЫЙ':'рабочий').'; revision='.$m['revision']);
        $this->cmd->line('Необновлённых документов: '.$db->value('SELECT COUNT(*) FROM dirty'));
        try{$db->run('UPDATE meta SET revision=revision WHERE id=1');throw new RuntimeException('READONLY_TEST_FAILED');}
        catch(\PDOException $e){$this->cmd->line('Публичное подключение: запись запрещена.');}
        $cache=new FileCache(config('ksan.cache_path'),(int)config('ksan.cache_max_bytes'));
        $cache->put('doctor',['ok'=>true],2);if(!$cache->get('doctor'))throw new RuntimeException('CACHE_TEST_FAILED');
        $this->state()->db->value('SELECT COUNT(*) FROM threads');
        $this->cmd->line('Миниатюры: '.(function_exists('imagecreatetruecolor')?'GD доступен':'GD отсутствует: используются оригиналы, установите расширение для миниатюр'));
        $this->cmd->line('Провайдер: '.config('ksan.ai.provider').'; модель: '.config('ksan.ai.model'));
        $this->cmd->line('Ключ API: '.(config('ksan.ai.key')?'задан':'не задан').'. Сетевой вызов не выполнялся.');
        $ai=new Ai(config('ksan'),$this->state(),'cli:doctor');
        $this->cmd->line('Локальная причина offline: '.($ai->reason()??'нет; сеть ещё не проверялась'));
        $this->cmd->line('Административных пользователей: '.$this->state()->db->value('SELECT COUNT(*) FROM admin_users'));
        $this->cmd->info('Проверки локального каталога и служебных файлов завершены.');
    }
    public function feed(): void
    {
        $n=(new Feed($this->db()))->file($this->cmd->argument('file'));$this->cmd->info('Обработано строк: '.$n);
    }
    public function importLegacy(): void
    {
        $file=$this->cmd->argument('file');
        if(realpath($file)===realpath(config('ksan.database')))throw new RuntimeException('Источник и назначение совпадают.');
        $source=Db::open($file,true);$fingerprint=hash_file('sha256',$file);
        $result=(new LegacyImport($this->db()))->run($source,$fingerprint,(bool)$this->cmd->option('dry-run'));
        $this->cmd->line(Text::json($result));
    }
    public function refresh(): void
    {
        $result=(new Indexer($this->db()))->refresh((bool)$this->cmd->option('all'),(int)$this->cmd->option('limit'));$this->cmd->line(Text::json($result));
    }
    public function maintain(): void
    {
        $cache=new FileCache(config('ksan.cache_path'),(int)config('ksan.cache_max_bytes'));
        $this->cmd->line(Text::json($cache->prune((bool)$this->cmd->option('clear-cache'))));
        $this->state()->db->run('DELETE FROM ai_events WHERE created_at<?',[time()-7*86400]);
        $this->cmd->line('Удалено устаревших диалогов: '.$this->state()->prune((int)config('ksan.history_days')));
        $this->cmd->line('Удалено диагностических событий: '.(new \App\Ksan\Analytics($this->state()->db,config('ksan.analytics')))->prune());
    }
    public function mergeSuggest(): void
    {
        if($this->cmd->option('apply-similar')&&!$this->cmd->option('ai'))throw new RuntimeException('--apply-similar требует --ai и создаёт только предположительное объединение.');
        $ai=$this->cmd->option('ai')?new Ai(config('ksan'),$this->state(),'admin:merge'):null;
        $rows=(new Merger($this->db(),$ai))->suggest((int)$this->cmd->option('limit'),(bool)$this->cmd->option('ai'),(bool)$this->cmd->option('apply-verified'),(bool)$this->cmd->option('apply-similar'));
        foreach($rows as $r)$this->cmd->line(Text::json($r));
        $this->cmd->info('Предложений: '.count($rows).'. Без --apply-similar сходство текста остаётся предложением на проверку.');
    }
    public function merge(): void
    {
        $cards=array_filter(array_map('intval',explode(',',(string)$this->cmd->option('cards'))));$seller=(int)$this->cmd->option('seller');
        $id=(new Merger($this->db()))->merge($cards,$seller);$this->cmd->info('Связь записана. ID аудита: '.$id);
    }
    public function separate(): void
    {
        $id=(new Merger($this->db()))->separate((int)$this->cmd->argument('card'),$this->cmd->argument('name'));$this->cmd->info('Новый продавец: '.$id);
    }
    public function mergeReject(): void
    {
        $db=$this->db();$n=$db->run("UPDATE merge_suggestions SET status='rejected',updated_at=? WHERE id=?",[gmdate('Y-m-d H:i:s'),(int)$this->cmd->argument('id')]);$this->cmd->info('Отклонено предложений: '.$n);
    }
    public function platform(): void
    {
        $db=$this->db();$seller=(int)$this->cmd->argument('seller');$code=(string)$this->cmd->argument('code');
        $platform=(int)$db->value('SELECT id FROM platforms WHERE code=?',[$code]);
        if(!$platform||!$db->value('SELECT 1 FROM sellers WHERE id=?',[$seller]))throw new RuntimeException('Продавец или площадка не найдены.');
        $flags=['disable','enable','prefer','exclusive','clear-exclusive'];$chosen=array_values(array_filter($flags,fn($f)=>(bool)$this->cmd->option($f)));
        if(count($chosen)!==1)throw new RuntimeException('Укажите одно действие: --disable, --enable, --prefer, --exclusive или --clear-exclusive.');
        $action=$chosen[0];
        if($action==='disable'||$action==='enable')$db->run('INSERT INTO seller_platform_rules(seller_id,platform_id,enabled,updated_at) VALUES(?,?,?,?) ON CONFLICT(seller_id,platform_id) DO UPDATE SET enabled=excluded.enabled,updated_at=excluded.updated_at',[$seller,$platform,$action==='enable'?1:0,gmdate('Y-m-d H:i:s')]);
        else{
            $col=$action==='prefer'?'preferred_platform_id':'exclusive_platform_id';
            $db->run('UPDATE sellers SET '.$col.'=?,updated_at=? WHERE id=?',[$action==='clear-exclusive'?null:$platform,gmdate('Y-m-d H:i:s'),$seller]);
        }
        $this->cmd->info('Правило сохранено. Версия кеша автоматически изменена.');
    }
    public function visibility(): void
    {
        $table=match($this->cmd->argument('type')){'seller'=>'sellers','card'=>'seller_cards','offer'=>'offers','product'=>'products','platform'=>'platforms',default=>throw new RuntimeException('Неизвестный тип.')};
        $status=$this->cmd->argument('status');if(!in_array($status,['published','pending','hidden'],true))throw new RuntimeException('Неизвестный статус.');
        $n=$this->db()->run('UPDATE '.$table.' SET status=? WHERE id=?',[$status,(int)$this->cmd->argument('id')]);$this->cmd->info('Изменено записей: '.$n);
    }
}
