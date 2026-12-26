<?php
declare(strict_types=1);
namespace App\Ksan\Captcha;
use App\Ksan\Captcha\Contracts\Transport;
use Illuminate\Support\Facades\Http;
final class LaravelTransport implements Transport
{
    public function __construct(private string $proxy='',private bool $allowDirect=false,private float $connectTimeout=10,private float $requestTimeout=30) {}
    public function __debugInfo(): array { return ['transport'=>'Laravel HTTP','proxy_configured'=>$this->proxy!=='']; }
    public function post(string $url,#[\SensitiveParameter] array $body,float $timeout): array
    {
        // The endpoint is fixed: neither site HTML nor an admin can redirect the API key.
        if (!preg_match('~^https://api\.rucaptcha\.com/(createTask|getTaskResult|getBalance|reportCorrect|reportIncorrect)$~D',$url))
            throw new CaptchaException('CAPTCHA_ENDPOINT_INVALID','API endpoint не разрешён.');
        if ($timeout<0.05) throw new CaptchaException('CAPTCHA_TIMEOUT','Истёк срок ожидания CAPTCHA.');
        if ($this->proxy==='') {
            if (!$this->allowDirect) throw new CaptchaException('CAPTCHA_PROXY_REQUIRED','Задайте KSAN_CAPTCHA_PROXY либо явно разрешите прямое API-соединение.');
        } else {
            $p=parse_url($this->proxy);
            if (!$p||!isset($p['host'])||!in_array($p['scheme']??'',['http','https','socks4','socks4a','socks5','socks5h'],true)||preg_match('/[\x00-\x20\x7f]/',$this->proxy))
                throw new CaptchaException('CAPTCHA_PROXY_INVALID','Неподдерживаемый адрес прокси API; socks:// замените на socks5h://.');
        }
        try {
            // Explicit proxy='' disables accidental use of HTTP(S)_PROXY from the shell.
            // Повторы выполняет Manager с единым deadline, здесь ровно один запрос.
            $response=Http::asJson()->acceptJson()->withOptions(['allow_redirects'=>false,'verify'=>true,'proxy'=>$this->proxy,'cookies'=>false,'debug'=>false,'http_errors'=>false])
                ->connectTimeout(min($this->connectTimeout,$this->requestTimeout,$timeout))->timeout(min($this->requestTimeout,$timeout))->post($url,$body);
            if (!$response->successful()) {
                $status=$response->status();$retry=$status===408||$status===429||$status>=500;
                throw new CaptchaException($retry?'CAPTCHA_HTTP_RETRYABLE':'CAPTCHA_HTTP_ERROR','API CAPTCHA вернул HTTP '.$status.'.');
            }
            $raw=$response->body();
            if (strlen($raw)>65536) throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','Слишком большой ответ API CAPTCHA.');
            $data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            if (!is_array($data)||array_is_list($data)) throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','API CAPTCHA вернул не JSON-объект.');
            return $data;
        } catch (CaptchaException $e) { throw $e; }
        catch (\JsonException) { throw new CaptchaException('CAPTCHA_RESPONSE_INVALID','API CAPTCHA вернул некорректный JSON.'); }
        catch (\Throwable) { throw new CaptchaException('CAPTCHA_TRANSPORT_ERROR','Ошибка соединения с API CAPTCHA. Решение о повторе принимает менеджер; результат отправки может быть неизвестен.'); }
    }
}
