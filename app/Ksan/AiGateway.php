<?php
declare(strict_types=1);
namespace App\Ksan;
use Illuminate\Support\Facades\Http;

/** Only administrator-configured origin. Attachments never make the server fetch a visitor URL. */
final class AiGateway
{
    public static function base(array $a): string
    {
        $url=(string)($a['endpoint']??'');self::validate($a,$url);
        if(!preg_match('~/chat/completions/?$~',$url))throw new AiFailure('provider_configuration');
        return preg_replace('~/chat/completions/?$~','',$url);
    }
    private static function validate(array $a,string $url): void
    {
        $u=parse_url($url);
        if(!$u||empty($u['host'])||!in_array($u['scheme']??'',['https','http'],true)||isset($u['user'])||isset($u['pass'])||isset($u['fragment'])||isset($u['query']))throw new AiFailure('provider_configuration');
        if($u['scheme']!=='https'&&($a['provider']??'')!=='local'&&empty($a['allow_http']))throw new AiFailure('provider_configuration');
    }
    private static function http(array $a,int $timeout,int $maxBytes=26214400): mixed
    {
        $proxy=trim((string)($a['proxy']??''));
        if($proxy!==''&&(!preg_match('~^(https?|socks4a?|socks5h?)://~i',$proxy)||!function_exists('curl_init')))throw new AiFailure('proxy_configuration');
        $options=['allow_redirects'=>false,'verify'=>true,'proxy'=>$proxy,
            'on_headers'=>static function($r)use($maxBytes){if((int)$r->getHeaderLine('Content-Length')>$maxBytes)throw new AiFailure('response_too_large');},
            'progress'=>static function($total,$downloaded)use($maxBytes){if($total>$maxBytes||$downloaded>$maxBytes)throw new AiFailure('response_too_large');}];
        $h=Http::withOptions($options)->connectTimeout(min($timeout,max(1,min(120,(int)($a['connect_timeout']??25)))))->timeout($timeout);
        if(trim((string)($a['key']??''))!=='')$h=$h->withToken(trim($a['key']));return $h;
    }
    public static function chat(array $a,array $payload,int $timeout): array
    {
        self::validate($a,(string)$a['endpoint']);$r=self::http($a,$timeout,2097152)->acceptJson()->post($a['endpoint'],$payload);
        return ['status'=>$r->status(),'json'=>$r->json(),'retry_after'=>$r->header('Retry-After')];
    }
    public static function models(array $a,string $type='text'): array
    {
        if(!in_array($type,['text','inpaint'],true))throw new AiFailure('invalid_request');
        try {$r=self::http($a,min(60,(int)($a['timeout']??30)),4194304)->acceptJson()->get(self::base($a).'/models',($a['provider']??'')==='venice'?['type'=>$type]:[]);}
        catch(AiFailure $e){throw $e;}catch(\Throwable){throw new AiFailure('network');}
        $json=$r->json();if(!$r->successful())throw new AiFailure(Ai::failureReason($r->status(),is_array($json)?$json:[]),$r->status());
        if(!is_array($json)||!is_array($json['data']??null))throw new AiFailure('invalid_response');
        $out=[];
        foreach(array_slice($json['data'],0,1000)as $m){
            if(!is_array($m)||!is_string($m['id']??null))continue;
            $cap=$m['model_spec']['maxCompletionTokens']??$m['maxCompletionTokens']??null;
            $cap=is_numeric($cap)&&is_finite((float)$cap)&&(float)$cap>0&&(float)$cap<=2147483647?(int)$cap:null;
            $out[]=['id'=>Text::cut($m['id'],160),'type'=>$m['type']??$type,
                'vision'=>!empty($m['model_spec']['capabilities']['supportsVision']),
                'multiple_images'=>!empty($m['model_spec']['capabilities']['supportsMultipleImages']),
                'offline'=>!empty($m['model_spec']['offline']),'max_completion_tokens'=>$cap];
        }
        return $out;
    }
    /** Venice account balances; this is not an inference request. */
    public static function balances(array $a): array
    {
        if(($a['provider']??'')!=='venice')throw new AiFailure('provider_configuration');
        try{$r=self::http($a,20,262144)->acceptJson()->get(self::base($a).'/api_keys/rate_limits',[]);}
        catch(AiFailure $e){throw $e;}catch(\Throwable){throw new AiFailure('network');}
        $json=$r->json();if(!$r->successful())throw new AiFailure(Ai::failureReason($r->status(),is_array($json)?$json:[]),$r->status());
        $balances=is_array($json)?($json['data']['balances']??null):null;
        if(!is_array($balances))throw new AiFailure('invalid_response');
        $out=[];foreach(['USD','DIEM','BUNDLED_CREDITS']as $unit)if(array_key_exists($unit,$balances)){
            if(!is_numeric($balances[$unit])||!is_finite((float)$balances[$unit]))throw new AiFailure('invalid_response');
            $out[]=['unit'=>$unit,'amount'=>(float)$balances[$unit]];
        }
        if(!$out)throw new AiFailure('invalid_response');return $out;
    }
    public static function editImage(array $a,string $model,string $prompt,string $bytes,int $timeout): array
    {
        if(($a['provider']??'')!=='venice'||$model==='')throw new AiFailure('image_not_configured');
        if(strlen($bytes)>=26214400)throw new AiFailure('image_size');
        $size=@getimagesizefromstring($bytes);
        if(!$size||$size[0]<64||$size[1]<64||$size[0]*$size[1]<65536||$size[0]*$size[1]>33177600)throw new AiFailure('image_dimensions');
        try {$r=self::http($a,max(10,min(600,$timeout)))->post(self::base($a).'/image/edit',['model'=>$model,'prompt'=>$prompt,'image'=>base64_encode($bytes)]);}
        catch(AiFailure $e){throw $e;}catch(\Throwable){throw new AiFailure('network');} // No automatic paid resubmission.
        if(!$r->successful())throw new AiFailure(Ai::failureReason($r->status(),is_array($r->json())?$r->json():[]),$r->status());
        $body=$r->body();$info=@getimagesizefromstring($body);$mime=$info['mime']??'';
        if(strlen($body)>26214400||!in_array($mime,['image/png','image/jpeg','image/webp'],true))throw new AiFailure('invalid_response');
        return ['bytes'=>$body,'mime'=>$mime];
    }
}
