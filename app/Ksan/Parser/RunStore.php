<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Db;

final class RunStore
{
    public function __construct(public readonly Db $db) {}
    public static function install(Db $db, string $schemaFile): void
    {
        $tables = $db->all("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
        if ($tables && !in_array('parser_meta', array_column($tables, 'name'), true)) {
            throw new ParserException('WRONG_DATABASE', 'Выбранная база не является parser.sqlite. Каталог и основную БД использовать нельзя.');
        }
        if ($tables && (int) $db->value('SELECT schema_version FROM parser_meta WHERE id=1') !== 1) {
            throw new ParserException('PARSER_SCHEMA', 'Неподдерживаемая версия схемы парсера.');
        }
        $sql = @file_get_contents($schemaFile);
        if ($sql === false) throw new ParserException('PARSER_SCHEMA', 'Не найден database/ksan/parser.sql.');
        $db->transaction(fn() => $db->pdo->exec($sql));
    }
    public function check(): void
    {
        if (!$this->db->value("SELECT 1 FROM sqlite_master WHERE type='table' AND name='parser_meta'")
            || (int) $this->db->value('SELECT schema_version FROM parser_meta WHERE id=1') !== 1) {
            throw new ParserException('PARSER_NOT_INSTALLED', 'Сначала выполните php artisan ksan:parser:install.');
        }
    }
    public function start(string $id, array $s, string $step): void
    {
        $this->check();
        $this->db->insert('parser_runs', [
            'id'=>$id, 'marketplace'=>$s['marketplace'], 'profile'=>$s['profile'], 'module'=>$s['module'], 'step'=>$step,
            'status'=>'starting', 'target_origin'=>PrivateFiles::origin($s['url']), 'headless'=>$s['headless'] ? 1 : 0,
            'pid'=>getmypid(), 'started_at'=>time(), 'heartbeat_at'=>time(),
        ]);
    }
    public function target(string $id,string $origin): void
    {
        $url=\App\Ksan\DomainUrls::domain($origin);
        if($url===null)throw new ParserException('DOMAIN_URL_INVALID','Некорректный домен запуска.');
        $this->db->run('UPDATE parser_runs SET target_origin=?,heartbeat_at=? WHERE id=?',[$url,time(),$id]);
    }
    public function update(string $id, array $data): void
    {
        $allowed = ['status','http_status','stage','authentication','error_code','finished_at','heartbeat_at'];
        if (!$data || array_diff(array_keys($data), $allowed)) throw new ParserException('RUN_FIELDS', 'Неизвестные поля состояния запуска.');
        $data['heartbeat_at'] = time();
        $set = implode(',', array_map(fn($key) => $key.'=?', array_keys($data)));
        $this->db->run('UPDATE parser_runs SET '.$set.' WHERE id=?', [...array_values($data), $id]);
    }
    public function recent(int $limit = 20): array
    {
        return $this->db->all('SELECT * FROM parser_runs ORDER BY started_at DESC,id DESC LIMIT ?', [max(1, min(100, $limit))]);
    }
    /** One grouped read per bounded batch; no credentials, page text or origin returned. */
    public function accountStatistics(int $platform,array $accountIds): array
    {
        $this->check();$out=[];
        $ids=array_values(array_unique(array_filter(array_map('intval',$accountIds),fn($id)=>$id>0)));
        foreach($ids as $id)$out[$id]=['runs'=>0,'succeeded'=>0,'failed'=>0,'last_started_at'=>null];
        foreach(array_chunk($ids,200)as $chunk){
            $profiles=array_map(fn($id)=>'account-'.$id,$chunk);
            $rows=$this->db->all("SELECT profile,COUNT(*) AS runs,SUM(CASE WHEN status='succeeded' THEN 1 ELSE 0 END) AS succeeded,SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END) AS failed,MAX(started_at) AS last_started_at FROM parser_runs WHERE marketplace=? AND profile IN(".Db::marks($profiles).") GROUP BY profile",['platform-'.$platform,...$profiles]);
            foreach($rows as $row){$id=(int)substr($row['profile'],8);$out[$id]=['runs'=>(int)$row['runs'],'succeeded'=>(int)$row['succeeded'],'failed'=>(int)$row['failed'],'last_started_at'=>(int)$row['last_started_at']];}
        }
        return $out;
    }
    // Полные страницы и снимки не сохраняются. В старой БД parser_pages может остаться как архив v9.
}
