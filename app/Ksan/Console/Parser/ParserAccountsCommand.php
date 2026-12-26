<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Parser\{Settings,Profiles,ParserException};
final class ParserAccountsCommand extends Command
{
    protected $signature='ksan:parser:accounts {platform} {--json}';
    protected $description='Данные пула из БД без запуска Chrome и без расшифровки логинов/паролей';
    public function handle(Settings $settings): int
    {
        try {
            $p=(string)$this->argument('platform');
            if (!ctype_digit($p) || strlen(ltrim($p,'0'))>18 || (int)$p<1) throw new ParserException('IDS_REQUIRED','Укажите положительный ID площадки.');
            $db=$settings->catalog();
            if (!$db->value('SELECT 1 FROM platforms WHERE id=?',[(int)$p])) throw new ParserException('PLATFORM_MISSING','Маркетплейс не найден.');
            $profiles=new Profiles($settings->config['root']);
            $rows=$db->all('SELECT id,enabled,credential_version,authentication,last_error_code FROM parser_accounts WHERE platform_id=? ORDER BY id',[(int)$p]);
            foreach ($rows as &$row) {
                $row['profile_path']=$profiles->path((int)$p,(int)$row['id']);
                $row['profile_exists']=is_dir($row['profile_path']);
            }
            unset($row);
            if ($this->option('json')) $this->output->writeln(json_encode(['platform_id'=>(int)$p,'accounts'=>$rows],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),\Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
            else {
                $this->table(['ID','Enabled','Version','Auth','Last code','Profile','Path'],array_map(static fn($r)=>[$r['id'],$r['enabled'],$r['credential_version'],$r['authentication'],$r['last_error_code'],$r['profile_exists']?'exists':'not created',$r['profile_path']],$rows));
                $this->line('Это список, не резервирование. Свободный аккаунт выбирается под блокировкой при запуске.');
            }
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $safe=ParserException::safe($e);
            if ($this->option('json')) $this->line(json_encode(['error_code'=>$safe->reason,'message'=>$safe->getMessage()],JSON_UNESCAPED_UNICODE));
            else $this->error($safe->reason.': '.$safe->getMessage());
            return self::FAILURE;
        }
    }
}
