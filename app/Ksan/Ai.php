<?php
declare(strict_types=1);
namespace App\Ksan;
use Illuminate\Support\Facades\Http;

/** Провайдер из конфигурации. Ограниченная совместимость формата не выключает ИИ для всех пользователей. */
class Ai
{
    public int $calls=0;
    private ?string $lastFailure=null;
    private float $started;
    public function __construct(private array $config,private State $state,private string $owner,private mixed $transport=null) {$this->started=microtime(true);}
    public function identity(): string
    {
        $a=$this->config['ai'];return Text::hash([$a['provider']??'venice',$a['endpoint'],$a['model'],$a['key']??'',$a['proxy']??'',$a['json_mode']??'auto',$a['token_field']??'',$a['timeout']??240,$a['connect_timeout']??25,$a['total_timeout']??600]);
    }
    public function reason(): ?string
    {
        $a=$this->config['ai'];
        if(!empty($this->config['offline'])||empty($a['enabled']))return 'forced_offline';
        if(!in_array($a['provider']??'venice',['venice','compatible','local'],true))return 'provider_configuration';
        if(($a['provider']??'venice')!=='local'&&trim((string)($a['key']??''))==='')return 'missing_key';
        if(trim((string)($a['model']??''))==='')return 'missing_model';
        if($this->lastFailure!==null)return $this->lastFailure;
        $r=$this->state->db->one('SELECT reason,open_until FROM ai_circuits WHERE key=?',[$this->identity()]);
        return $r&&(int)$r['open_until']>time()?$r['reason']:null;
    }
    public function enabled(): bool {return $this->reason()===null;}
    public static function failureReason(int $status,array $json=[]): string
    {
        $e=$json['error']??null;$code=strtolower(is_array($e)?(string)($e['code']??$e['type']??''):(string)($json['code']??''));
        if(in_array($code,['insufficient_quota','insufficient_balance','billing_hard_limit_reached','api_key_usd_spend_limit_exceeded','api_key_diem_spend_limit_exceeded'],true))return 'balance';
        if(in_array($code,['context_length_exceeded','too_many_tokens'],true))return 'context_length';
        if(in_array($code,['invalid_model','model_not_found'],true))return 'missing_model';
        return match(true){$status===401=>'authentication',$status===402=>'balance',$status===403=>'access_denied',$status===429=>'rate_limit',$status===408||$status===504=>'timeout',$status>=500=>'provider_unavailable',in_array($status,[400,404,422],true)=>'invalid_request',default=>'provider_error'};
    }
    /** Записываем только собственные коды, не ответ провайдера с возможными секретами. */
    public function record(string $task,string $reason,int $status=0,int $ms=0,array $details=[]): void
    {
        if(!preg_match('/^[a-z_]{1,60}$/D',$task))$task='search';
        if(!preg_match('/^[a-z_]{1,60}$/D',$reason))$reason='internal_validation';
        try {$eventId=$this->state->db->insert('ai_events',['provider'=>$this->config['ai']['provider']??'venice','model'=>$this->config['ai']['model']??'','task'=>$task,'reason'=>$reason,'http_status'=>$status,'elapsed_ms'=>$ms,'created_at'=>time()]);
            if($details){
                $safe=array_intersect_key($details,array_flip(['schema','attempt','format','finish_reason','output_limit','completion_tokens','reasoning_tokens','content_bytes','errors','next_output_limit','visible_tokens','model_output_limit']));
                $this->state->db->run('INSERT INTO ai_event_details(event_id,details_json) VALUES(?,?)',[$eventId,Text::json($safe)]);
            }
        }
        catch(\Throwable){/* Диагностика не должна останавливать поиск до обновления схемы. */}
        if($reason==='success'||in_array($reason,['network','timeout','authentication','access_denied','balance','rate_limit','provider_unavailable','invalid_request','invalid_response','response_truncated','internal_validation','retry_structure','retry_truncated'],true)) {
            try {AiHealth::observe($this->state->db,$this->identity(),$reason,$status,$this->config);}catch(\Throwable){}
        }
    }
    public function cooldown(string $reason,int $status=0,int $retryAfter=0): void
    {
        $this->lastFailure=$reason;
        // Ошибка конкретного JSON/проверки фактов не означает недоступность всего провайдера.
        if(in_array($reason,['invalid_response','response_truncated','context_length','unsupported_facts','internal_validation','local_budget','busy'],true))return;
        $seconds=match($reason){'authentication','balance','access_denied','provider_configuration','missing_model'=>300,'rate_limit'=>max(15,min(300,$retryAfter?:30)),'invalid_request'=>30,default=>max(1,min(120,(int)($this->config['ai']['cooldown']??15)))};
        $now=time();$this->state->db->run('INSERT INTO ai_circuits(key,reason,open_until,last_status,failures,updated_at) VALUES(?,?,?,?,1,?) ON CONFLICT(key) DO UPDATE SET reason=excluded.reason,open_until=excluded.open_until,last_status=excluded.last_status,failures=ai_circuits.failures+1,updated_at=excluded.updated_at',[$this->identity(),$reason,$now+$seconds,$status,$now]);
    }
    /** Общий транспорт для генерации и диагностики; авторедиректы и прямой обход прокси запрещены. */
    private function request(array $payload): array
    {
        $a=$this->config['ai'];$url=parse_url((string)$a['endpoint']);
        if(!$url||empty($url['host'])||!in_array($url['scheme']??'',['http','https'],true)||isset($url['user'])||isset($url['pass'])||isset($url['fragment']))throw new AiFailure('provider_configuration');
        if($url['scheme']!=='https'&&($a['provider']??'venice')!=='local'&&empty($a['allow_http']))throw new AiFailure('provider_configuration');
        $proxy=trim((string)($a['proxy']??''));
        if($proxy!==''&&(!preg_match('~^(https?|socks4a?|socks5h?)://~i',$proxy)||!function_exists('curl_init')))throw new AiFailure('proxy_configuration');
        $remaining=max(0,(int)($a['total_timeout']??600)-(int)(microtime(true)-$this->started));
        if($remaining<3)throw new AiFailure('timeout');
        try {$this->state->charge([['ai:user:'.$this->owner,(int)$this->config['ai_calls_per_user_day'],86400],['ai:global',(int)$this->config['ai_calls_global_day'],86400]]);}
        catch(\RuntimeException $e){if(!str_starts_with($e->getMessage(),'RATE_LIMIT:'))throw $e;throw new AiFailure('local_budget');}
        $this->calls++;
        if($this->transport)return ($this->transport)($a,$payload);
        $options=['allow_redirects'=>false,'proxy'=>$proxy,'verify'=>true];
        $http=Http::acceptJson()->withOptions($options)->connectTimeout(min($remaining,max(1,min(120,(int)($a['connect_timeout']??25)))))->timeout(min($remaining,max(3,min(600,(int)($a['timeout']??240)))));
        if(trim((string)($a['key']??''))!=='')$http=$http->withToken(trim($a['key']));
        $r=$http->post($a['endpoint'],$payload);
        return ['status'=>$r->status(),'json'=>$r->json(),'retry_after'=>$r->header('Retry-After')];
    }
    private static function transportReason(\Throwable $e): string
    {
        // Error text is inspected locally only, never saved or sent to a visitor (it may include a proxy).
        return preg_match('/(?:cURL error 28|timed? out|timeout)/i',$e->getMessage())?'timeout':'network';
    }
    private function requestWithRetries(array $payload,string $task): array
    {
        $a=$this->config['ai'];$attempts=max(1,min(4,(int)($a['attempts']??2)));
        for($i=1;$i<=$attempts;$i++){
            $started=microtime(true);$error=null;$response=null;
            try {$response=$this->request($payload);}
            catch(\Throwable $e){$error=$e instanceof AiFailure?$e:new AiFailure(self::transportReason($e));}
            $status=(int)($response['status']??0);
            $reason=$error?->reason??self::failureReason($status,is_array($response['json']??null)?$response['json']:[]);
            if(!$error&&$status>=200&&$status<300)return $response;
            $retryable=in_array($reason,['network','timeout','provider_unavailable','rate_limit'],true);
            $delay=max(0,min(10000,(int)($a['retry_delay_ms']??800)))/1000;
            $after=$response['retry_after']??0;
            if($after)$delay=max($delay,is_numeric($after)?(float)$after:max(0,(strtotime((string)$after)?:time())-time()));
            $remaining=(int)($a['total_timeout']??600)-(microtime(true)-$this->started);
            if(!$retryable||$i===$attempts||$delay+3>=$remaining||$delay>30){
                if($error)throw $error;return $response;
            }
            $this->record($task,'retry_'.$reason,$status,max(1,(int)((microtime(true)-$started)*1000)));
            if($delay>0)usleep((int)($delay*1000000));
        }
        throw new AiFailure('network');
    }
    /** A separate unrestricted subject conversation. No PromptStore, catalogue, SQL tools or project rules. */
    public function talk(array $messages,int $tokens=4096,string $task='admin_chat'): string
    {
        if(($reason=$this->reason())!==null)throw new AiFailure($reason);
        if(!$messages||count($messages)>100)throw new AiFailure('invalid_request');
        foreach($messages as $m)if(!in_array($m['role']??null,['user','assistant','system'],true)||!isset($m['content']))throw new AiFailure('invalid_request');
        $a=$this->config['ai'];$field=in_array($a['token_field']??'',['max_tokens','max_completion_tokens'],true)?$a['token_field']:'max_completion_tokens';
        $payload=['model'=>$a['model'],'messages'=>$messages,'stream'=>false,$field=>max(16,min(16384,$tokens))];
        if(($a['provider']??'')==='venice')$payload['venice_parameters']=['include_venice_system_prompt'=>false,'enable_web_search'=>'off','enable_web_scraping'=>false,'enable_x_search'=>false,'strip_thinking_response'=>true];
        if($task==='health_probe'&&($a['provider']??'')==='venice'){$payload['reasoning']=['enabled'=>false];$payload['venice_parameters']['disable_thinking']=true;}
        $started=microtime(true);
        try {
            $r=$this->requestWithRetries($payload,$task);$status=(int)($r['status']??0);$j=is_array($r['json']??null)?$r['json']:[];
            if($status<200||$status>=300)throw new AiFailure(self::failureReason($status,$j),$status);
            $text=$j['choices'][0]['message']['content']??null;
            if(!is_string($text)||trim($text)===''||strlen($text)>262144)throw new AiFailure('invalid_response',$status);
            // A truncated answer remains downloadable but is explicitly labelled, not silently complete.
            if(($j['choices'][0]['finish_reason']??'')==='length')$text.="\n\n[Ответ остановлен по лимиту токенов. Можно попросить продолжить.]";
            $this->state->db->run('DELETE FROM ai_circuits WHERE key=?',[$this->identity()]);$this->lastFailure=null;
            $this->record($task,'success',$status,max(1,(int)((microtime(true)-$started)*1000)));return $text;
        }catch(\Throwable $e){
            $reason=$e instanceof AiFailure?$e->reason:self::transportReason($e);$status=$e instanceof AiFailure?$e->httpStatus:0;
            $this->cooldown($reason,$status);$this->record($task,$reason,$status,max(1,(int)((microtime(true)-$started)*1000)));throw new AiFailure($reason,$status);
        }
    }
    public function complete(string $task,array $data,array $schema): array
    {
        if(($reason=$this->reason())!==null)throw new AiFailure($reason);
        $a=$this->config['ai'];
        $prompt=(new PromptStore($this->state->db))->get($task);
        $prompt.="\nOUTPUT LANGUAGE: ".L::languageName((string)($data['language']??L::locale())).". Keep names and JSON keys unchanged.";
        $mode=$a['json_mode']??'auto';$format=$mode==='object'?'object':'schema';
        if($mode==='auto')try {$cached=$this->state->db->one('SELECT format FROM ai_formats WHERE key=? AND expires_at>?',[$this->identity(),time()]);if($cached)$format=$cached['format'];}catch(\Throwable){}
        $retries=max(0,min(2,(int)($a['structured_retries']??1)));$repairs=0;$formatRetried=false;$feedback='';
        $limit=AiBudget::initial($task,$a);
        // Maximum: first request + one format fallback + configured structure retries.
        for($attempt=1;$attempt<=2+$retries;$attempt++) {
            $started=microtime(true);
            $system=$prompt."\nReturn exactly one JSON object. Required structure: ".Text::json($schema).$feedback;
            $payload=['model'=>$a['model'],'messages'=>[['role'=>'system','content'=>$system],['role'=>'user','content'=>Text::json($data)]],'stream'=>false,
                'response_format'=>$format==='object'?['type'=>'json_object']:['type'=>'json_schema','json_schema'=>['name'=>'ksan_'.$task,'strict'=>true,'schema'=>$schema]]];
            $field=in_array($a['token_field']??'',['max_tokens','max_completion_tokens'],true)?$a['token_field']:'max_completion_tokens';
            $payload[$field]=$limit;
            if(($a['provider']??'venice')==='venice'){
                $payload['venice_parameters']=['include_venice_system_prompt'=>false,'enable_web_search'=>'off','enable_web_scraping'=>false,'enable_x_search'=>false,'strip_thinking_response'=>true];
                if($a['disable_thinking']??true){$payload['reasoning']=['enabled'=>false];$payload['venice_parameters']['disable_thinking']=true;}
            }
            $meta=['schema'=>'v24/'.$task,'attempt'=>$attempt,'format'=>$format,'output_limit'=>$limit,'model_output_limit'=>(int)($a['model_output_limit']??0)];
            try {$response=$this->requestWithRetries($payload,$task);}
            catch(\Throwable $e){$reason=$e instanceof AiFailure?$e->reason:self::transportReason($e);$this->cooldown($reason);$this->record($task,$reason,0,max(1,(int)((microtime(true)-$started)*1000)),$meta);throw new AiFailure($reason);}
            $status=(int)($response['status']??0);$json=is_array($response['json']??null)?$response['json']:[];
            if($status<200||$status>=300) {
                $errorText=strtolower(Text::json($json));
                if($mode==='auto'&&$format==='schema'&&!$formatRetried&&in_array($status,[400,422],true)&&preg_match('/response_format|json_schema|structured output|response schema/',$errorText)) {
                    $this->record($task,'schema_fallback',$status,max(1,(int)((microtime(true)-$started)*1000)),$meta);$format='object';$formatRetried=true;continue;
                }
                $reason=self::failureReason($status,$json);$retry=$response['retry_after']??0;
                $retry=is_numeric($retry)?(int)$retry:max(0,(strtotime((string)$retry)?:time())-time());
                $this->cooldown($reason,$status,$retry);$this->record($task,$reason,$status,max(1,(int)((microtime(true)-$started)*1000)),$meta);throw new AiFailure($reason,$status);
            }
            $finish=$json['choices'][0]['finish_reason']??'';
            $meta['finish_reason']=in_array($finish,['stop','length','content_filter','tool_calls'],true)?$finish:'other';
            foreach(['completion_tokens'=>$json['usage']['completion_tokens']??null,'reasoning_tokens'=>$json['usage']['completion_tokens_details']['reasoning_tokens']??null]as $k=>$v)if(is_numeric($v))$meta[$k]=max(0,(int)$v);
            $content=$json['choices'][0]['message']['content']??null;
            $meta['content_bytes']=is_string($content)?strlen($content):0;
            if(isset($meta['completion_tokens'],$meta['reasoning_tokens']))$meta['visible_tokens']=max(0,$meta['completion_tokens']-$meta['reasoning_tokens']);
            try {
                if($finish==='length')throw new AiFailure('response_truncated',$status);
                $text=$json['choices'][0]['message']['content']??null;
                if(!is_string($text)||strlen($text)>131072)throw new AiFailure('invalid_response',$status);
                $meta['content_bytes']=strlen($text);$text=trim($text);
                if(preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i',$text,$m))$text=trim($m[1]);
                $result=json_decode($text,true,64,JSON_THROW_ON_ERROR);
                if(!is_array($result)||!str_starts_with($text,'{'))throw new AiFailure('invalid_response',$status);
                $errors=JsonContract::errors($result,$schema);
                if($errors){$meta['errors']=$errors;throw new AiFailure('internal_validation',$status);}
                if($task==='planner'){
                    try {$result=Plan::validate($result);}catch(\Throwable){$meta['errors']=['$:plan_semantics'];throw new AiFailure('internal_validation',$status);}
                }
            }catch(\Throwable $e){
                $reason=$e instanceof AiFailure?$e->reason:'invalid_response';
                $remaining=(int)($a['total_timeout']??600)-(microtime(true)-$this->started);
                $canRetry=$repairs<$retries&&$remaining>=5;
                $nextLimit=$reason==='response_truncated'?AiBudget::truncated($task,$limit,$a):$limit;
                if($canRetry)$meta['next_output_limit']=$nextLimit;
                $this->record($task,$canRetry?($reason==='response_truncated'?'retry_truncated':'retry_structure'):$reason,$status,max(1,(int)((microtime(true)-$started)*1000)),$meta);
                if($canRetry){
                    $limit=$nextLimit;$repairs++;$feedback="\nPrevious attempt was rejected: ".$reason.'. '.implode('; ',$meta['errors']??[]).". Start again. Use only the schema keys and enums. Return a compact complete object, no commentary. Do not repeat the entire history or seen list.";
                    continue;
                }
                $this->cooldown($reason,$status);throw new AiFailure($reason,$status);
            }
            if($mode==='auto')try {$this->state->db->run('INSERT INTO ai_formats(key,format,expires_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET format=excluded.format,expires_at=excluded.expires_at',[$this->identity(),$format,time()+21600]);}catch(\Throwable){}
            $this->state->db->run('DELETE FROM ai_circuits WHERE key=?',[$this->identity()]);$this->lastFailure=null;
            $this->record($task,'success',$status,max(1,(int)((microtime(true)-$started)*1000)),$meta);return $result;
        }
        throw new AiFailure('invalid_response');
    }
}
