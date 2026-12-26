<?php
declare(strict_types=1);
namespace App\Ksan\Parser {
 function function_exists(string $name):bool{return $name==='curl_init'||\function_exists($name);}
 function curl_init(string $url):object{return (object)['url'=>$url,'options'=>[],'code'=>0,'errno'=>0];}
 function curl_setopt_array(object $ch,array $opts):bool{$ch->options=$opts;$GLOBALS['imageRequests'][]=$ch;return true;}
 function curl_exec(object $ch):bool{
  $r=array_shift($GLOBALS['imageResponses']);if(!$r)throw new \LogicException('unexpected request');$ch->code=$r['code']??200;$ch->errno=$r['errno']??0;
  $h=$ch->options[CURLOPT_HEADERFUNCTION];$h($ch,'HTTP/1.1 '.$ch->code." Fixture\r\n");
  foreach(['mime'=>'Content-Type','location'=>'Location','length'=>'Content-Length']as $key=>$name)if(isset($r[$key])&&$h($ch,$name.': '.$r[$key]."\r\n")===0){$ch->errno=CURLE_WRITE_ERROR;return false;}
  foreach(str_split($r['body']??'',19)as $part)if($ch->options[CURLOPT_WRITEFUNCTION]($ch,$part)!==strlen($part)){$ch->errno=CURLE_WRITE_ERROR;return false;}
  return !$ch->errno;
 }
 function curl_errno(object $ch):int{return $ch->errno;}
 function curl_getinfo(object $ch,int $field):int{return $ch->code;}
 function curl_close(object $ch):void{}
}
namespace {
 require __DIR__.'/bootstrap.php';
 use App\Ksan\Parser\{ImageDownload,Proxy,ParserException,CollectionWriter};
 use App\Ksan\{Schema,Media};
 $names=['CURLOPT_PROXY','CURLOPT_NOPROXY','CURLOPT_FOLLOWLOCATION','CURLOPT_PROTOCOLS','CURLPROTO_HTTP','CURLPROTO_HTTPS','CURLOPT_CONNECTTIMEOUT_MS','CURLOPT_TIMEOUT_MS','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_NOSIGNAL','CURLOPT_USERAGENT','CURLOPT_REFERER','CURLOPT_HTTPHEADER','CURLOPT_COOKIE','CURLOPT_HEADERFUNCTION','CURLOPT_WRITEFUNCTION','CURLOPT_NOPROGRESS','CURLOPT_XFERINFOFUNCTION','CURLINFO_RESPONSE_CODE','CURLE_WRITE_ERROR','CURLE_OPERATION_TIMEDOUT'];foreach($names as $i=>$name)if(!defined($name))define($name,11000+$i);
 $checks=[];function ckimg(bool $v,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)echo "FAIL $n\n";}
 function raisesimg(callable $f,string $reason,string $name):void{try{$f();ckimg(false,$name);}catch(ParserException $e){ckimg($e->reason===$reason,$name.' / '.$e->reason);}}
 $bytes=file_get_contents(resource_path('ksan/demo-media/demo-seller-1.png'));
 $cookies=[['name'=>'session','value'=>'SECRET-fixture','domain'=>'source.example','path'=>'/','secure'=>true],['name'=>'other','value'=>'OTHER-fixture','domain'=>'cdn.example','path'=>'/'],['name'=>'expired','value'=>'x','domain'=>'cdn.example','path'=>'/','expiry'=>1]];
 $download=function(array $responses,string $url='https://source.example/storage/stores/52/hash.jpg',int $max=5242880,?\Closure $stop=null)use($cookies):string{
  $GLOBALS['imageRequests']=[];$GLOBALS['imageResponses']=$responses;return(new ImageDownload)->fetch($url,'https://source.example/stores?page=12',$cookies,'BrowserFixture/23',Proxy::parse('socks5h://127.0.0.1:9053'),$max,9,43,$stop);
 };
 $got=$download([['body'=>$bytes,'mime'=>'image/png']]);$opts=$GLOBALS['imageRequests'][0]->options;
 ckimg($got===$bytes,'full binary file preserved, not URL/ID/thumbnail');
 ckimg($opts[CURLOPT_REFERER]==='https://source.example/stores?page=12','explicit full listing-page Referer');
 ckimg($opts[CURLOPT_PROXY]==='socks5h://127.0.0.1:9053'&&$opts[CURLOPT_NOPROXY]==='','uses exact browser proxy and remote DNS; no environment bypass');
 ckimg($opts[CURLOPT_COOKIE]==='session=SECRET-fixture','current host receives only own valid cookies');
 ckimg($opts[CURLOPT_SSL_VERIFYPEER]&&$opts[CURLOPT_SSL_VERIFYHOST]===2&&!$opts[CURLOPT_FOLLOWLOCATION],'TLS verified and redirects controlled');
 ckimg($opts[CURLOPT_TIMEOUT_MS]<=43000&&$opts[CURLOPT_CONNECTTIMEOUT_MS]===9000,'admin transfer timeouts honored');
 $got=$download([['body'=>$bytes]],'https://cdn.example/changed-path/real-logo.webp');$opts=$GLOBALS['imageRequests'][0]->options;
 ckimg($got===$bytes&&$opts[CURLOPT_COOKIE]==='other=OTHER-fixture','different CDN source works without source-host cookies');
 ckimg($opts[CURLOPT_REFERER]==='https://source.example/stores?page=12','cross-origin transfer retains explicit referer');
 $got=$download([['code'=>302,'location'=>'/storage/new.jpg'],['body'=>$bytes]]);ckimg($got===$bytes&&count($GLOBALS['imageRequests'])===2&&$GLOBALS['imageRequests'][1]->url==='https://source.example/storage/new.jpg','same-origin changed filename redirect followed');
 raisesimg(fn()=>$download([['code'=>302,'location'=>'https://foreign.example/steal']]),'IMAGE_REDIRECT','unapproved redirected origin never receives credentials');
 raisesimg(fn()=>$download([['body'=>'<html>Login or captcha</html>','mime'=>'image/png']]),'IMAGE_CONTENT','HTML disguised as image not imported');
 raisesimg(fn()=>$download([['body'=>$bytes,'length'=>99999999]]),'IMAGE_SIZE','declared oversize blocked');
 raisesimg(fn()=>$download([['body'=>$bytes]],max:10),'IMAGE_SIZE','chunked oversize blocked without content length');
 raisesimg(fn()=>$download([['code'=>403,'body'=>'captcha']]),'IMAGE_HTTP_403','HTTP denial explicit');
 raisesimg(fn()=>$download([['code'=>0,'errno'=>CURLE_OPERATION_TIMEDOUT]]),'IMAGE_TIMEOUT','network timeout explicit');
 raisesimg(fn()=>$download([],stop:fn()=>true),'CANCELLED','stop before transfer honored');
 foreach(['http://127.0.0.1/x','http://169.254.169.254/x','http://2130706433/x','http://localhost/x','https://x.local/x','https://cdn.example:444/x','file:///tmp/x','https://u:p@cdn.example/x']as $url)raisesimg(fn()=>ImageDownload::url($url,'https://source.example/stores'),in_array($url,['file:///tmp/x','https://u:p@cdn.example/x'])?'IMAGE_URL':'IMAGE_HOST','unsafe external image '.$url);
 ckimg(ImageDownload::url('http://fixture.onion/storage/logo.jpg','http://origin.onion/stores')==='http://fixture.onion/storage/logo.jpg','onion mirror image supported without rewriting source');
 ckimg(ImageDownload::cookieHeader([['name'=>'a','value'=>'x','domain'=>'.example.com','path'=>'/store'],['name'=>'b','value'=>'y','domain'=>'example.com','path'=>'/']], 'https://sub.example.com/stores')==='','host-only and cookie path boundaries enforced');
 ckimg(ImageDownload::cookieHeader([['name'=>'a','value'=>'x','domain'=>'.example.com','path'=>'/store']], 'https://sub.example.com/store/file')==='a=x','domain cookie and matching path accepted');
 $dir=sys_get_temp_dir().'/ksan-v23-image-'.bin2hex(random_bytes(8));mkdir($dir,0700,true);$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents(dirname(__DIR__,2).'/database/ksan/catalog.sql'));Schema::upgrade($db);$platform=$db->insert('platforms',['code'=>'image','name'=>'Image fixture']);$writer=new CollectionWriter($db,$dir.'/media');$row=['external_id'=>'52','name'=>'Магазин','seller_path'=>'/stores/52'];
 $res=$writer->seller($platform,$row,$got);$uid=$db->value('SELECT photo_uid FROM photos');$file=(new Media($db,$dir.'/media'))->file($uid);
 ckimg($res['image_saved']===1&&$file&&file_get_contents($file['path'])===$bytes,'downloaded full bytes stored locally and referenced by photo row');
 $again=$writer->seller($platform,$row,$bytes);ckimg($again['changed']===0&&$again['image_saved']===1&&(int)$db->value('SELECT COUNT(*) FROM media_assets')===1,'rerun reuses existing full file');
 $writer->seller($platform,$row,null);ckimg($db->value('SELECT photo_uid FROM photos')===$uid&&file_get_contents($file['path'])===$bytes,'failed/missing replacement preserves previous file');
 $report=['checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'Production ImageDownload with namespaced cURL doubles; real file writes/validation and SQLite bridge, NOT native network'];echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
}
