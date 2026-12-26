<?php
declare(strict_types=1);
namespace App\Ksan\Captcha;
use App\Ksan\Captcha\Contracts\{Provider,Transport};
/** RuCaptcha JSON API v2. No secrets or vendor response text in exceptions. */
final class RuCaptcha implements Provider
{
    public function __construct(private Transport $http,#[\SensitiveParameter] private string $key,private string $language='en') {}
    public function __debugInfo(): array { return ['provider'=>'rucaptcha','configured'=>$this->configured()]; }
    public function __serialize(): array { throw new CaptchaException('CAPTCHA_SECRET_SERIALIZATION','Не сериализуйте API-клиент; получите его из контейнера Laravel внутри job.'); }
    public function configured(): bool { return trim($this->key)!==''; }
    private function request(string $method,#[\SensitiveParameter] array $data=[],float $timeout=20): array
    {
        if (!$this->configured()) throw new CaptchaException('CAPTCHA_KEY_MISSING','Задайте KSAN_RUCAPTCHA_KEY в окружении сервера.');
        if (!in_array($this->language,['en','ru'],true)) throw new CaptchaException('CAPTCHA_CONFIG_INVALID','languagePool должен быть en или ru.');
        $data=['clientKey'=>$this->key]+$data;
        try { $r=$this->http->post('https://api.rucaptcha.com/'.$method,$data,$timeout); }
        catch(CaptchaException $e) { throw $e; }
        catch(\Throwable) { throw new CaptchaException('CAPTCHA_TRANSPORT_ERROR','Временная ошибка транспорта CAPTCHA.'); }
        if (!isset($r['errorId'])||!is_int($r['errorId'])||$r['errorId']<0) throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','В ответе API нет допустимого errorId.');
        if ($r['errorId']!==0) {
            // errorDescription may echo input. Only known codes may appear in diagnostics.
            $codes=['ERROR_KEY_DOES_NOT_EXIST','ERROR_ZERO_BALANCE','ERROR_NO_SLOT_AVAILABLE','ERROR_CAPTCHA_UNSOLVABLE','ERROR_TASK_NOT_SUPPORTED','ERROR_TASK_ABSENT','ERROR_NO_SUCH_CAPCHA_ID','ERROR_IP_NOT_ALLOWED','ERROR_ACCOUNT_SUSPENDED','ERROR_BAD_PARAMETERS','ERROR_BAD_IMGINSTRUCTIONS','ERROR_ZERO_CAPTCHA_FILESIZE','ERROR_TOO_BIG_CAPTCHA_FILESIZE','ERROR_IMAGE_TYPE_NOT_SUPPORTED','ERROR_IP_BLOCKED'];
            $code=is_string($r['errorCode']??null)&&in_array($r['errorCode'],$codes,true)?$r['errorCode']:'PROVIDER_ERROR';
            throw new CaptchaException('CAPTCHA_'.$code,'RuCaptcha отклонил запрос: '.$code.'.');
        }
        return $r;
    }
    private function id(int $id): int { if($id<1)throw new CaptchaException('CAPTCHA_TASK_ID','taskId должен быть положительным целым.');return $id; }
    public function createTask(#[\SensitiveParameter] array $task,float $timeout=20): int
    {
        $r=$this->request('createTask',['task'=>Tasks::validate($task),'languagePool'=>$this->language],$timeout);
        if (!isset($r['taskId'])||!is_int($r['taskId'])||$r['taskId']<1) throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','В ответе создания нет допустимого taskId; автоматического повтора нет.');
        return $r['taskId'];
    }
    public function getTaskResult(int $taskId,float $timeout=20): Result
    {
        $r=$this->request('getTaskResult',['taskId'=>$this->id($taskId)],$timeout);
        if (($r['status']??'')==='processing') return new Result($taskId,'processing');
        if (($r['status']??'')!=='ready'||!is_array($r['solution']??null)) throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','Неизвестный статус ответа CAPTCHA.',$taskId);
        $cost=$r['cost']??null;
        if($cost!==null&&(!is_string($cost)||!preg_match('/^\d{1,10}(?:\.\d{1,12})?$/D',$cost)))throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','Некорректная стоимость результата.',$taskId);
        return new Result($taskId,'ready',$r['solution'],$cost);
    }
    public function getBalance(): float
    {
        $r=$this->request('getBalance');$b=$r['balance']??null;
        if((!is_int($b)&&!is_float($b))||!is_finite((float)$b)||$b<0)throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','Некорректный баланс в ответе API.');
        return (float)$b;
    }
    public function reportCorrect(int $taskId): void { $this->report('reportCorrect',$taskId); }
    public function reportIncorrect(int $taskId): void { $this->report('reportIncorrect',$taskId); }
    private function report(string $method,int $taskId): void
    {
        $r=$this->request($method,['taskId'=>$this->id($taskId)]);
        if(($r['status']??'')!=='success')throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','Сервис не подтвердил отчёт о результате.',$taskId);
    }
}
