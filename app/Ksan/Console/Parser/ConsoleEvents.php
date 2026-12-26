<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
final class ConsoleEvents
{
    public static function output(object $command,string $name,array $data,bool $verbose=false,bool $json=false): void
    {
        if($json){$command->getOutput()->writeln(json_encode(['time'=>gmdate('c'),'event'=>$name,'data'=>$data],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),\Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);return;}
        $text=match($name){
            'verification_failed'=>'/challenge · '.$data['reason'],
            'selected'=>'Аккаунт #'.($data['account_id']??'').' · площадка #'.($data['platform_id']??''),
            'browser_read_wait'=>'Страница ещё загружается: ожидаем чтение браузера до '.$data['seconds'].' с.',
            'browser_restarting'=>'Перезапуск браузера '.$data['attempt'].'/'.$data['max'].' · '.$data['reason'],
            'browser_restarted'=>'Браузер восстановлен · прежний аккаунт #'.$data['account_id'],
            'account_check_started'=>'Проверяем авторизацию аккаунта #'.$data['account_id'],
            'account_check_busy'=>'Аккаунт #'.$data['account_id'].' занят. Проверка отложена, это не отказ входа.',
            'account_check_finished'=>'Аккаунт #'.$data['account_id'].': '.($data['ok']?'вход подтверждён':$data['reason']),
            'sync_progress'=>'Задача #'.$data['task_id'].' · '.$data['kind'].(isset($data['target'])?' #'.$data['target']:'').' · выполнено этим процессом '.$data['processed'],
            'sync_task_error'=>'Задача #'.$data['task_id'].(isset($data['kind'],$data['target'])?' · '.$data['kind'].' #'.$data['target']:'').' · '.$data['reason'],
            'challenge_started'=>'CAPTCHA · '.$data['phase'].' · попытка '.$data['attempt'],
            'captcha_retry'=>'Повтор CAPTCHA '.$data['attempt'].'/'.$data['max'].' · '.$data['reason'],
            'captcha_task_created'=>'RuCaptcha: задача #'.$data['task_id'].' отправлена',
            'captcha_task_ready'=>'RuCaptcha: ответ задачи #'.$data['task_id'].' получен',
            'stage'=>'', // Final result is printed separately; do not repeat the last page state.
            'page'=>$verbose?self::authLabel($data):'',
            'error'=>$data['reason'].': '.$data['message'],
            'finished'=>'Запуск '.$data['id'].': '.$data['status'].(!empty($data['error_code'])?' · '.$data['error_code']:''),
            default=>$verbose?$name.' · '.json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):'',
        };
        if($text!=='')$command->line(\Symfony\Component\Console\Formatter\OutputFormatter::escape('['.date('H:i:s').'] '.$text));
    }
    public static function authLabel(array $data): string
    {
        return match($data['authentication']??'unknown'){
            'authenticated'=>'Вход подтверждён.',
            'rejected'=>'Сайт отклонил вход.',
            default=>match($data['state']??$data['stage']??''){
                'challenge','prechallenge','login_challenge','challenge_required'=>'Ожидаем прохождения CAPTCHA.',
                'guest'=>'Открыта форма входа.',
                'unknown'=>'Ожидаем готовности страницы.',
                'opened'=>'Сценарий завершён без проверки входа.',
                default=>'Вход пока не подтверждён.',
            },
        };
    }
}
