<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\{Db,LinkMonitor};
use App\Ksan\Parser\{ParserException,ProbeRoutes};
use Illuminate\Console\Command;

final class DomainsCheckCommand extends Command
{
    protected $signature='ksan:links:check {platform? : ID или точный код маркетплейса; без аргумента — все} {--force : Перепроверить сейчас, включая мёртвые} {--limit=0 : 0 — все ожидающие ссылки, иначе ограничение партии}';
    protected $aliases=['ksan:domains:check'];
    protected $description='Проверить ссылки напрямую и через прокси. Для .onion используется только прокси.';
    public function handle(): int
    {
        $lease=null;$cancelled=false;
        try{
            $lease=\App\Ksan\Setup\OperationLock::acquire(\App\Ksan\Setup\OperationLock::projectPath(),false);
            $db=Db::open(config('ksan.database'));$config=config('ksan-parser');$service=new LinkMonitor($db,$config);
            $input=(string)$this->argument('platform');$id=null;
            if($input!==''){
                $row=$db->one(ctype_digit($input)?'SELECT id FROM platforms WHERE id=?':'SELECT id FROM platforms WHERE code=?',[ctype_digit($input)?(int)$input:$input]);
                if(!$row)throw new ParserException('PLATFORM_NOT_FOUND','Маркетплейс не найден.');$id=(int)$row['id'];
            }
            $limit=filter_var($this->option('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1000000]]);
            if($limit===false)throw new ParserException('DOMAIN_LIMIT','Размер партии — от 0 до 1000000; 0 означает все ожидающие ссылки.');
            if(function_exists('pcntl_signal'))$this->trap([SIGINT,SIGTERM],function()use(&$cancelled){$cancelled=true;});
            $rows=$service->due($id,(bool)$this->option('force'),$limit);
            $this->line('К проверке: '.count($rows).'. Одновременных соединений: '.($config['link_concurrency']??5).'. Проверяем напрямую и через SOCKS5h (.onion только через прокси). Порты: '.($config['link_proxy_first']??9050).'–'.($config['link_proxy_last']??9060).'.');
            $result=$service->run($rows,function($e,$r){
                $label=!empty($r['dead_at'])?'мёртвая':match($r['status']){'available'=>'доступна','protected'=>'сайт отвечает, доступ ограничен','offline'=>'недоступна',default=>'не подтверждена'};
                $this->line('Маркетплейс #'.$e['platform_id'].' · ссылка #'.$e['id'].' · '.$label.' · '.$r['reason'].' · HTTP '.($r['http_code']??'—'));
                foreach(ProbeRoutes::labels($r) as $line)$this->line('  '.$line);
            },static function()use(&$cancelled){return $cancelled;});
            $this->info('Ссылок: '.$result['links'].'; уникальных адресов: '.$result['requests'].'; доступны: '.$result['available'].'; требуют входа/защиты: '.$result['protected'].'; недоступны: '.$result['offline'].'; мёртвые: '.$result['dead'].'; не подтверждены: '.$result['unknown'].'.');
            return ($result['offline']||$result['unknown'])?self::FAILURE:self::SUCCESS;
        }catch(\Throwable $e){
            $safe=ParserException::safe($e);$this->error($safe->reason.': '.$safe->getMessage());
            return $safe->reason==='CANCELLED'?130:($safe->reason==='LINK_CHECK_BUSY'?self::SUCCESS:self::FAILURE);
        }finally{$lease?->release();$this->untrap();}
    }
}
