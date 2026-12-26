<?php
declare(strict_types=1);
/** cURL API doubles exercise the actual transport. They are not remote network tests. */
namespace App\Ksan\Parser {
    function function_exists(string $name):bool {return $name==='curl_init'||\function_exists($name);}
    function curl_init(string $url):object {return (object)['url'=>$url,'options'=>[],'code'=>0,'errno'=>0];}
    function curl_setopt_array(object $ch,array $options):bool {$ch->options=$options;$GLOBALS['requests20'][]=$ch;return true;}
    function curl_exec(object $ch):bool {
        $r=array_shift($GLOBALS['responses20']);if(!$r)throw new \LogicException('Unexpected network request in cURL double');
        $ch->code=$r['code']??0;$ch->errno=$r['errno']??0;
        $header=$ch->options[CURLOPT_HEADERFUNCTION];$header($ch,'HTTP/1.1 '.$ch->code." Fixture\r\n");
        if(isset($r['location']))$header($ch,'Location: '.$r['location']."\r\n");
        if(isset($r['body'])){$ch->options[CURLOPT_WRITEFUNCTION]($ch,$r['body']);$ch->errno=CURLE_WRITE_ERROR;}
        return !$ch->errno;
    }
    function curl_errno(object $ch):int {return $ch->errno;}
    function curl_getinfo(object $ch,int $field):int {return $ch->code;}
    function curl_close(object $ch):void {}
}
namespace {
    require __DIR__.'/bootstrap.php';
    use App\Ksan\Parser\{DomainProbe,Proxy};
    $constants=['CURLOPT_PROXY','CURLOPT_NOPROXY','CURLOPT_FOLLOWLOCATION','CURLOPT_PROTOCOLS','CURLPROTO_HTTP','CURLPROTO_HTTPS','CURLOPT_CONNECTTIMEOUT_MS','CURLOPT_TIMEOUT_MS','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_USERAGENT','CURLOPT_NOSIGNAL','CURLOPT_HTTPHEADER','CURLOPT_HEADERFUNCTION','CURLOPT_WRITEFUNCTION','CURLINFO_RESPONSE_CODE','CURLE_WRITE_ERROR','CURLE_OPERATION_TIMEDOUT','CURLE_COULDNT_RESOLVE_HOST','CURLE_COULDNT_CONNECT','CURLE_PEER_FAILED_VERIFICATION'];
    foreach($constants as $i=>$name)if(!defined($name))define($name,10000+$i);
    $checks=[];function ct20(bool $ok,string $name):void {global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)echo "FAIL $name\n";}
    function probe20(array $responses,?string $proxy='socks5h://127.0.0.1:9050'):array {
        $GLOBALS['responses20']=$responses;$GLOBALS['requests20']=[];
        return (new DomainProbe)('https://fixture.test/login',Proxy::parse($proxy??'',true),15,30);
    }
    $r=probe20([['code'=>200,'body'=>'<html>fixture</html>']]);$options=$GLOBALS['requests20'][0]->options;
    ct20($r['status']==='available'&&$r['http_code']===200,'intentional body cutoff preserves real HTTP 200');
    ct20($options[CURLOPT_PROXY]==='socks5h://127.0.0.1:9050','curl uses proxy DNS, not local DNS for socks5');
    ct20($options[CURLOPT_NOPROXY]===''&&$options[CURLOPT_FOLLOWLOCATION]===false,'environment bypass and automatic foreign redirects disabled');
    ct20($options[CURLOPT_SSL_VERIFYPEER]===true&&$options[CURLOPT_SSL_VERIFYHOST]===2,'TLS checks are not disabled');
    ct20($options[CURLOPT_CONNECTTIMEOUT_MS]===15000&&$options[CURLOPT_TIMEOUT_MS]<=30000&&$options[CURLOPT_TIMEOUT_MS]>0,'per request bounded connect and total time');
    ct20(!str_contains(json_encode($options[CURLOPT_HTTPHEADER]),'Authorization')&&!str_contains(json_encode($options[CURLOPT_HTTPHEADER]),'Cookie'),'no account secrets or browser cookies sent');
    $r=probe20([['code'=>302,'location'=>'/challenge'],['code'=>200]]);ct20($r['status']==='available'&&count($GLOBALS['requests20'])===2&&$GLOBALS['requests20'][1]->url==='https://fixture.test/challenge','same-origin redirect followed manually');
    foreach(['https://other.test/login','http://fixture.test/login','//other.test/','javascript:alert(1)']as $to){$r=probe20([['code'=>302,'location'=>$to]]);ct20($r['status']==='offline'&&$r['reason']==='foreign_redirect'&&count($GLOBALS['requests20'])===1,'foreign/scheme redirect never requested '.$to);}
    $r=probe20([['code'=>302,'location'=>'/login']]);ct20($r['reason']==='redirect_loop'&&count($GLOBALS['requests20'])===1,'same URL loop bounded');
    $r=probe20([['code'=>302,'location'=>'/a'],['code'=>302,'location'=>'/b'],['code'=>302,'location'=>'/c'],['code'=>302,'location'=>'/d']]);ct20($r['reason']==='redirect_limit'&&count($GLOBALS['requests20'])===4,'at most three redirects within timeout');
    foreach([CURLE_OPERATION_TIMEDOUT=>'timeout',CURLE_COULDNT_RESOLVE_HOST=>'dns',CURLE_COULDNT_CONNECT=>'connect',CURLE_PEER_FAILED_VERIFICATION=>'tls']as $errno=>$reason){$r=probe20([['code'=>0,'errno'=>$errno]]);ct20($r['status']==='offline'&&$r['reason']===$reason&&$r['http_code']===null,'transport failure has no invented HTTP success '.$reason);}
    $r=probe20([['code'=>200,'errno'=>CURLE_WRITE_ERROR]]);ct20($r['status']==='offline','unintentional write error not misclassified successful');
    foreach([401,403,429]as $code){$r=probe20([['code'=>$code,'body'=>'challenge']]);ct20($r['status']==='protected','access check body is not public success '.$code);}
    $r=probe20([['code'=>200]],null);ct20($GLOBALS['requests20'][0]->options[CURLOPT_PROXY]==='','explicitly allowed direct mode does not inherit environment proxy');
    $r=probe20([['code'=>200]],'http://127.0.0.1:3128');ct20($GLOBALS['requests20'][0]->options[CURLOPT_PROXY]==='http://127.0.0.1:3128','HTTP proxy supported without fallback');
    $report=['suite'=>'Domain cURL contract v20','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'scope'=>'Namespaced PHP cURL doubles, actual DomainProbe implementation; no native extension/socket or remote proxy'];
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
}
