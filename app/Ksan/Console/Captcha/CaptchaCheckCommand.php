<?php
declare(strict_types=1);
namespace App\Ksan\Console\Captcha;
use App\Ksan\Captcha\{Manager,CaptchaException};
use App\Ksan\Parser\{Settings,CaptchaBindings};
use Illuminate\Console\Command;
final class CaptchaCheckCommand extends Command
{
    protected $signature='ksan:captcha:check {provider=rucaptcha} {--balance : Реальный getBalance, без задачи} {--platform= : ID или code маркетплейса} {--json}';
    protected $description='Проверить настройки API и привязки CAPTCHA; без браузера и решения капчи';
    public function handle(Manager $captcha,Settings $settings): int
    {
        try {
            $id=(string)$this->argument('provider');$provider=$captcha->provider($id);
            $data=['provider'=>$id,'configured'=>$provider->configured(),'network_request'=>false,'task_created'=>false];
            if($this->option('platform')!==null){
                $s=$settings->platform((string)$this->option('platform'));
                $data['platform_id']=$s['platform_id'];$data['bindings']=$s['captcha'];$data['pages']=[];
                foreach($s['captcha_endpoints']as $row){$choices=[];foreach(CaptchaBindings::STATES as $state=>$_)$choices[$state]=CaptchaBindings::resolve($s['captcha'],$row['url'],$state,$s['captcha_endpoints']);
                    $data['pages'][]=['endpoint_id'=>(int)$row['id'],'role'=>$row['parser_role'],'choices'=>$choices];}
            }
            if($this->option('balance')){$data['network_request']=true;$data['balance']=$provider->getBalance();}
            $this->output->writeln(json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),\Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch(\Throwable $e) {
            $safe=$e instanceof CaptchaException?$e:\App\Ksan\Parser\ParserException::safe($e);
            $this->output->writeln(json_encode(['error'=>$safe->reason,'message'=>$safe->getMessage()],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),\Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }
}
