<?php
declare(strict_types=1);
namespace App\Ksan\Parser {
    function function_exists(string $n):bool{return in_array($n,['curl_init','curl_multi_init'],true)||\function_exists($n);}
    function curl_init(string $url):object{return (object)['url'=>$url,'options'=>[],'code'=>0,'errno'=>0,'response'=>null];}
    function curl_setopt_array(object $ch,array $options):bool{$ch->options=$options;$GLOBALS['calls21'][]=$ch;return true;}
    function curl_getinfo(object $ch,int $type):int{return defined('CURLINFO_PROXY_ERROR')&&$type===CURLINFO_PROXY_ERROR?($ch->response['proxy_error']??0):$ch->code;}
    function curl_close(object $ch):void{$ch->closed=true;}
    function curl_multi_init():object{return (object)['active'=>[],'messages'=>[]];}
    function curl_multi_add_handle(object $m,object $ch):int{$m->active[spl_object_id($ch)]=$ch;$GLOBALS['peak21']=max($GLOBALS['peak21'],count($m->active));return CURLM_OK;}
    function curl_multi_remove_handle(object $m,object $ch):int{unset($m->active[spl_object_id($ch)]);return CURLM_OK;}
    function curl_multi_close(object $m):void{$GLOBALS['remaining21']=count($m->active);}
    function curl_multi_select(object $m,float $timeout):int{return 1;}
    function curl_multi_exec(object $m,&$running):int{
        foreach($m->active as $ch){
            if($ch->response!==null)continue;
            $port=(int)parse_url($ch->options[CURLOPT_PROXY],PHP_URL_PORT);$r=($GLOBALS['reply21'])($ch->url,$port);
            $ch->response=$r;$ch->code=$r['code']??0;$ch->errno=$r['errno']??0;
            $header=$ch->options[CURLOPT_HEADERFUNCTION];$header($ch,'HTTP/1.1 '.$ch->code." Fixture\r\n");
            if(isset($r['location']))$header($ch,'Location: '.$r['location']."\r\n");
            if(isset($r['body'])){$ch->options[CURLOPT_WRITEFUNCTION]($ch,$r['body']);$ch->errno=CURLE_WRITE_ERROR;}
            $m->messages[]=['handle'=>$ch,'result'=>$ch->errno];
        }
        $running=count($m->active);return CURLM_OK;
    }
    function curl_multi_info_read(object $m):array|false{return array_shift($m->messages)??false;}
}
namespace {
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\{ConcurrentLinkProbe,ParserException};
$constants=['CURLOPT_PROXY','CURLOPT_NOPROXY','CURLOPT_FOLLOWLOCATION','CURLOPT_PROTOCOLS','CURLPROTO_HTTP','CURLPROTO_HTTPS','CURLOPT_CONNECTTIMEOUT_MS','CURLOPT_TIMEOUT_MS','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_NOSIGNAL','CURLOPT_USERAGENT','CURLOPT_HTTPHEADER','CURLOPT_HEADERFUNCTION','CURLOPT_WRITEFUNCTION','CURLINFO_RESPONSE_CODE','CURLE_WRITE_ERROR','CURLE_COULDNT_CONNECT','CURLE_COULDNT_RESOLVE_PROXY','CURLE_OPERATION_TIMEDOUT','CURLE_COULDNT_RESOLVE_HOST','CURLE_PEER_FAILED_VERIFICATION','CURLM_OK','CURLM_CALL_MULTI_PERFORM','CURLINFO_PROXY_ERROR','CURLE_PROXY','CURLPX_BAD_VERSION','CURLPX_REPLY_GENERAL_SERVER_FAILURE','CURLPX_REPLY_HOST_UNREACHABLE','CURLPX_REPLY_CONNECTION_REFUSED','CURLPX_RESOLVE_HOST'];
foreach($constants as $i=>$name)if(!defined($name))define($name,10000+$i);
$checks=[];function t21(bool $ok,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $n\n");}
function execute21(array $urls,callable $reply,array $config=[]):array{
    $GLOBALS['calls21']=[];$GLOBALS['peak21']=0;$GLOBALS['remaining21']=-1;$GLOBALS['reply21']=$reply;$out=[];
    (new ConcurrentLinkProbe)($urls,$config,function($k,$r)use(&$out){$out[$k]=$r;});return $out;
}
$urls=[];for($i=0;$i<17;$i++)$urls[$i]='https://m'.$i.'.test/path';
$out=execute21($urls,fn($url,$port)=>$port===9050?['errno'=>CURLE_COULDNT_CONNECT]:['code'=>200,'body'=>'hello']);
t21(count($out)===17&&count($GLOBALS['calls21'])===34,'all seventeen links finish after per-link proxy retry');
t21($GLOBALS['peak21']===5,'actual curl_multi scheduling never exceeds five active handles');
t21($GLOBALS['remaining21']===0,'all handles removed before multi close');
foreach($out as $k=>$r)t21($r['status']==='available'&&$r['proxy_port']===9051&&$r['probe_attempts']===2,'retry on next port retains original link '.$k);
$opts=$GLOBALS['calls21'][0]->options;
t21($opts[CURLOPT_PROXY]==='socks5h://127.0.0.1:9050'&&$opts[CURLOPT_NOPROXY]==='','remote DNS SOCKS5h; no NO_PROXY environment bypass');
t21($opts[CURLOPT_SSL_VERIFYPEER]&&$opts[CURLOPT_SSL_VERIFYHOST]===2&&!$opts[CURLOPT_FOLLOWLOCATION],'TLS validation and manual redirect control');
t21($opts[CURLOPT_CONNECTTIMEOUT_MS]===10000&&$opts[CURLOPT_TIMEOUT_MS]<=30000,'bounded attempt connect/total timeouts');
t21(!preg_match('/Cookie|Authorization/i',implode(' ',$opts[CURLOPT_HTTPHEADER])),'no account cookies or authorization headers');
foreach([402,502,522,404]as $code){$r=execute21(['x'=>'https://fail.test'],fn()=>['code'=>$code])['x'];t21($r['status']==='offline'&&$r['http_code']===$code&&$r['probe_attempts']===11&&$r['proxy_port']===9060,'HTTP '.$code.' tries all ports and is unavailable');}
$r=execute21(['x'=>'https://fail.test'],fn()=>['errno'=>CURLE_COULDNT_CONNECT])['x'];t21($r['status']==='unknown'&&$r['reason']==='proxy_pool_unavailable'&&$r['probe_attempts']===11,'entire local pool refusing connections is unknown, not offline site');
$r=execute21(['x'=>'https://fail.test'],fn($u,$p)=>$p===9050?['code'=>522]:['errno'=>CURLE_COULDNT_CONNECT])['x'];t21($r['status']==='offline'&&$r['http_code']===522,'definitive server failure not erased by later refused proxy ports');
foreach([401,403,429]as $code){$r=execute21(['x'=>'https://guard.test'],fn()=>['code'=>$code,'body'=>'guard'])['x'];t21($r['status']==='protected'&&$r['probe_attempts']===1,'access check '.$code.' neither dead nor success');}
$r=execute21(['x'=>'https://a.test'],fn($url)=>str_ends_with($url,'/login')?['code'=>200]:['code'=>302,'location'=>'/login'])['x'];t21($r['status']==='available'&&count($GLOBALS['calls21'])===2&&$r['probe_attempts']===1,'same-origin redirect within same proxy attempt');
$r=execute21(['x'=>'https://a.test'],fn()=>['code'=>302,'location'=>'https://foreign.test'])['x'];t21($r['status']==='offline'&&$r['reason']==='foreign_redirect'&&!array_filter($GLOBALS['calls21'],fn($ch)=>str_contains($ch->url,'foreign')),'foreign redirect never fetched');
$r=execute21(['x'=>'https://a.test/login'],fn()=>['code'=>302,'location'=>'/login'])['x'];t21($r['reason']==='redirect_loop'&&count($GLOBALS['calls21'])===11,'redirect loop bounded once per port');
$r=execute21(['x'=>'https://a.test'],fn()=>['code'=>200],['link_concurrency'=>2,'link_proxy_first'=>9100,'link_proxy_last'=>9102])['x'];t21($r['proxy_port']===9100,'admin-configured port range used');
$r=execute21(['x'=>'https://a.test'],fn()=>['errno'=>CURLE_COULDNT_RESOLVE_HOST])['x'];t21($r['status']==='offline'&&$r['reason']==='dns','failed target DNS through pool is offline');
$r=execute21(['x'=>'javascript:bad'],fn()=>throw new \LogicException('must not call'))['x'];t21($r['status']==='unknown'&&$r['reason']==='invalid_url'&&!$GLOBALS['calls21'],'invalid URL never enters network');
$r=execute21(['x'=>'https://a.test'],fn()=>['errno'=>CURLE_PROXY,'proxy_error'=>CURLPX_BAD_VERSION])['x'];t21($r['status']==='unknown'&&$r['reason']==='proxy_pool_unavailable','non-SOCKS/control ports do not make target dead');
foreach([CURLPX_REPLY_GENERAL_SERVER_FAILURE,CURLPX_REPLY_HOST_UNREACHABLE,CURLPX_REPLY_CONNECTION_REFUSED,CURLPX_RESOLVE_HOST]as $detail){$r=execute21(['x'=>'https://a.test'],fn()=>['errno'=>CURLE_PROXY,'proxy_error'=>$detail])['x'];t21($r['status']==='offline'&&$r['reason']==='proxy_target','SOCKS detailed target failure is offline: '.$detail);}
// Анонимный монитор запрашивает оба маршрута, оставляя .onion внутри прокси.
$GLOBALS['calls21']=[];$GLOBALS['peak21']=0;$dual=[];
$GLOBALS['reply21']=fn($url,$port)=>['code'=>$port===0?200:503];
(new ConcurrentLinkProbe)->both(['ip'=>'https://[::1]:8888','name'=>'https://server.example','onion'=>'http://example.ONION.:8080'],
    ['link_proxy_first'=>9050,'link_proxy_last'=>9050,'link_concurrency'=>1],
    function($key,$result)use(&$dual){$dual[$key]=$result;});
t21(count($GLOBALS['calls21'])===5&&$GLOBALS['peak21']===1,'dual checks share concurrency limit');
t21($dual['ip']['status']==='available'&&$dual['name']['status']==='available','direct success wins against proxy failure');
t21(array_keys(json_decode($dual['onion']['routes_json'],true))===['proxy'],'onion never uses direct DNS');
foreach($GLOBALS['calls21'] as $ch){
    $opts=$ch->options;
    $ip=str_contains($ch->url,'[::1]');
    t21($opts[CURLOPT_SSL_VERIFYPEER]===!$ip&&$opts[CURLOPT_SSL_VERIFYHOST]===($ip?0:2),'scoped TLS exception per handle');
    if($opts[CURLOPT_PROXY]==='')t21($opts[CURLOPT_NOPROXY]==='*'&&!str_contains($ch->url,'ONION'),'explicit direct route');
}
$report=['suite'=>'Concurrent link transport v21','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($v)=>!$v['passed'])),'tests'=>$checks,'scope'=>'Production curl_multi algorithm with namespaced cURL doubles; no native sockets/proxies'];echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
}
