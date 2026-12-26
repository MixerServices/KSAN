<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Backup\{Archive,Manager,EncryptedArchive};
use App\Ksan\Parser\Vault;
$checks=[];
function ck(bool $v,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $n\n");}
function bad(callable $f,string $code,string $name):void{try{$f();ck(false,$name);}catch(Throwable $e){ck($e->getMessage()===$code,$name.' ['.$e->getMessage().']');}}
$dir=sys_get_temp_dir().'/ksan-backup17-'.bin2hex(random_bytes(5));mkdir($dir,0700);$project=$dir.'/project';mkdir($project,0700);
function put(string $path,string $value):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$value);chmod($path,0600);}
put($project.'/.env',"APP_KEY=fixture-secret-key\nDB_CONNECTION=sqlite\n");put($project.'/app/example.php','<?php echo "fixture";');put($project.'/public/ksan/style.css','body{}');
put($project.'/storage/app/private/ksan/system-settings.json','{"values":{"API_KEY":"plaintext-fixture"}}');
foreach(['bootstrap/cache/config.php','storage/framework/cache/x','storage/framework/sessions/x','storage/framework/views/x','storage/app/private/ksan/parser/profiles/p/Default/Cache/x','storage/app/private/ksan/parser/profiles/p/Code Cache/x','tmp/transient','data.tmp','.git/HEAD','storage/app/private/ksan/parser/locks/profile.lock']as $n)put($project.'/'.$n,'must not copy');
put($project.'/storage/app/private/ksan/parser/profiles/p/Default/Preferences','persistent-browser-settings');put($project.'/media/logo.png','fixture-image');
$long='storage/'.str_repeat('юникод/',27).'file.txt';put($project.'/'.$long,'long UTF8 PAX path');
symlink($dir.'/outside-secret',$project.'/linked-outside');put($dir.'/outside-secret','must not follow');
$dbpath=$project.'/storage/app/private/ksan/catalog.sqlite';$db=test_db($dbpath);$db->pdo->exec('PRAGMA journal_mode=WAL; CREATE TABLE items(id INTEGER PRIMARY KEY,value TEXT);');$db->insert('items',['value'=>'WAL-committed-value']);
$external=$dir.'/external-media';put($external.'/extra.png','external-media');
$backupRoot=$project.'/storage/app/private/ksan/backups';
$snapshot=function($source,$target){$db=test_db($source);$db->run('VACUUM INTO ?',[$target]);};
$password='SecureBackup-фраза-37';$key=random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
$vault=new Vault(function($s)use($key){$n=random_bytes(24);return base64_encode($n.sodium_crypto_secretbox($s,$n,$key));},function($s)use($key){$s=base64_decode($s,true);return sodium_crypto_secretbox_open(substr($s,24),substr($s,0,24),$key);},$key);
$m=new Manager($project,$backupRoot,['catalog'=>$dbpath,'media'=>$external],['max_gb'=>1,'upload_mb'=>10,'timeout'=>60],$snapshot,[],$vault);
$job=$m->queue(1,$password);ck($job['status']==='queued'&&!is_file($backupRoot.'/'.$job['id'].'.tar.gz'),'request queues job without synchronous archive creation');
$done=$m->work();ck($done['id']===$job['id']&&$done['status']==='ready','disk worker creates verified ready archive');
if($done['status']!=='ready')throw new RuntimeException('fixture backup failed: '.json_encode($done));
$archive=$m->download($job['id']);ck((fileperms($archive)&0777)===0600&&(fileperms($backupRoot)&0777)===0700,'private archive permissions');
$format=new Archive;$plain=$dir.'/verified.tar.gz';(new EncryptedArchive)->decrypt($archive,$plain,$password,1073741824);$manifest=$format->verify($plain,1073741824);
ck(!is_file($backupRoot.'/'.$job['id'].'.secret')&&!is_file($backupRoot.'/'.$job['id'].'.part'),'password envelope and plaintext temporary removed');
ck(str_starts_with(file_get_contents($archive),"KSANENC\x01"),'download is encrypted envelope not plaintext gzip');$names=array_keys($manifest['files']);
ck(in_array('project/.env',$names,true)&&in_array('project/storage/app/private/ksan/system-settings.json',$names,true),'env and plaintext application settings included');
ck(in_array('project/storage/app/private/ksan/parser/profiles/p/Default/Preferences',$names,true),'persistent browser profile data retained');
ck(in_array('external/media/extra.png',$names,true),'configured external storage included');
ck(in_array('project/'.$long,$names,true),'long UTF8 paths roundtrip via PAX');
ck(count($manifest['metadata']['symlinks'])===1&&!in_array('project/linked-outside',$names,true),'symlink recorded but not followed');
ck(!array_filter($names,fn($n)=>str_contains($n,'/backups/')||str_contains($n,'/Cache/')||str_contains($n,'/Code Cache/')||str_contains($n,'/framework/')||str_contains($n,'/bootstrap/cache/')||str_ends_with($n,'.tmp')||str_ends_with($n,'-wal')||str_contains($n,'/.git/')),'archive excludes itself, cache, temp, WAL and VCS');
ck($manifest['metadata']['resources']['catalog']==='project/storage/app/private/ksan/catalog.sqlite'&&count($manifest['metadata']['sqlite_snapshots'])===1,'resource manifest describes real database snapshot');
$before=fileperms($dir)&0777;$out=$dir.'/restore';$m->extract($job['id'],$out,$password);
ck((fileperms($dir)&0777)===$before&&(fileperms($out)&0777)===0700,'extract does not chmod existing parent and creates private destination');
ck(file_get_contents($out.'/project/.env')===file_get_contents($project.'/.env')&&file_get_contents($out.'/project/'.$long)==='long UTF8 PAX path','extracted bytes exactly match originals');
$restored=test_db($out.'/project/storage/app/private/ksan/catalog.sqlite');ck($restored->value('SELECT value FROM items WHERE id=1')==='WAL-committed-value'&&$restored->value('PRAGMA quick_check')==='ok','SQLite snapshot contains committed WAL data and passes integrity check');
bad(fn()=>$m->extract($job['id'],$out,$password),'BACKUP_DESTINATION_EXISTS','cannot overwrite existing project/directory');
$import=$m->queueImport($archive,1,$password);ck($import['status']==='queued'&&$import['kind']==='imported','upload queued separately from expensive verification');
$importDone=$m->work();ck($importDone['status']==='ready'&&hash_file('sha256',$m->download($import['id']))===hash_file('sha256',$archive),'uploaded KSAN archive independently verified and retained');
ck(file_get_contents($project.'/app/example.php')==='<?php echo "fixture";','upload never executes or replaces live project code');
$badfile=$dir.'/bad.tar.gz';put($badfile,'not an archive');$invalid=$m->queueImport($badfile,1,$password);$badDone=$m->work();ck($badDone['status']==='failed'&&str_starts_with($badDone['error'],'BACKUP_'),'invalid upload becomes failed, never ready');
bad(fn()=>$m->download($invalid['id']),'BACKUP_NOT_READY','cannot download incomplete/unvalidated archive');
$m->delete($invalid['id']);bad(fn()=>$m->get($invalid['id']),'BACKUP_NOT_FOUND','failed upload can be removed');
$a=$m->queue(1,$password);$b=$m->queue(1,$password);$c=$m->queue(1,$password);bad(fn()=>$m->queue(1,$password),'BACKUP_QUEUE_FULL','bounded pending disk queue');$m->delete($a['id']);$m->delete($b['id']);$m->delete($c['id']);
// Simulate killed workers: only unlocked stale job is failed, no partial archive advertised.
$stale=$m->queue(1,$password);$record=$backupRoot.'/'.$stale['id'].'.json';$stale['status']='running';$stale['started_at']=gmdate('c',time()-1000);put($record,json_encode($stale));put($backupRoot.'/'.$stale['id'].'.part','partial');$m->work();
ck($m->get($stale['id'])['error']==='BACKUP_INTERRUPTED'&&!is_file($backupRoot.'/'.$stale['id'].'.part'),'interrupted job cleaned and never marked ready');
ck($m->heartbeat()!==null,'worker heartbeat shown independently of queue contents');
$originalHash=hash_file('sha256',$archive);file_put_contents($archive,'tampered',FILE_APPEND);bad(fn()=>$m->download($job['id']),'BACKUP_CHECKSUM','download rejects changed archive byte length');
$m->delete($job['id']);ck(!is_file($archive),'delete removes archive');
foreach(['../oops','/etc/passwd','project/../../env','project/a\\b','external/../../x','project/a:b','project//x','project/./x']as $n)bad(fn()=>Archive::name($n),'BACKUP_UNSAFE_NAME','unsafe archive member denied '.$n);
// .env может быть явно подключён симлинком в общей папке релизов.
$shared=$dir.'/shared-env';rename($project.'/.env',$shared);symlink($shared,$project.'/.env');
$withLink=$m->queue(1,$password);$withLink=$m->work();ck($withLink['status']==='ready','explicit .env symlink is snapshotted as regular bytes');
$linkedPlain=$dir.'/linked.tar.gz';(new EncryptedArchive)->decrypt($m->download($withLink['id']),$linkedPlain,$password,1073741824);$linkedManifest=$format->verify($linkedPlain,1073741824);
ck(isset($linkedManifest['files']['project/.env'])&&count($linkedManifest['metadata']['symlinks'])===1,'env symlink exception does not follow unrelated links');
$bare=$dir.'/bare.tar.gz';$format->create($bare,[['path'=>$project.'/app/example.php','name'=>'project/app/example.php']],[],100000,fn()=>null);bad(fn()=>$format->verify($bare,100000),'BACKUP_ENV_MISSING','archive without env not called full backup');
// Authenticated envelope: multi-chunk, wrong password, tamper, truncation and framing.
$codec=new EncryptedArchive;$input=$dir.'/large.bin';$blob=random_bytes(2100000);put($input,$blob);$encrypted=$dir.'/large.ksan';$codec->encrypt($input,$encrypted,$password,3000000);$output=$dir.'/large.restored';$codec->decrypt($encrypted,$output,$password,3000000);ck(hash_file('sha256',$output)===hash_file('sha256',$input),'multi-chunk authenticated roundtrip');
bad(fn()=>$codec->decrypt($encrypted,$dir.'/wrong',$password.'x',3000000),'BACKUP_PASSWORD_OR_CORRUPTION','wrong password rejected');ck(!file_exists($dir.'/wrong'),'wrong-password output cleaned');
$raw=file_get_contents($encrypted);$raw[70]=chr(ord($raw[70])^1);put($dir.'/tamper.ksan',$raw);bad(fn()=>$codec->decrypt($dir.'/tamper.ksan',$dir.'/tamper.out',$password,3000000),'BACKUP_PASSWORD_OR_CORRUPTION','ciphertext tamper rejected');
put($dir.'/cut.ksan',substr(file_get_contents($encrypted),0,-10));bad(fn()=>$codec->decrypt($dir.'/cut.ksan',$dir.'/cut.out',$password,3000000),'BACKUP_ENCRYPTED_TRUNCATED','missing final marker rejected');ck(!file_exists($dir.'/cut.out'),'partially decrypted file never remains');
put($dir.'/tail.ksan',file_get_contents($encrypted).'x');bad(fn()=>$codec->decrypt($dir.'/tail.ksan',$dir.'/tail.out',$password,3000000),'BACKUP_ENCRYPTED_FORMAT','trailing unauthenticated bytes rejected');
bad(fn()=>$codec->encrypt($input,$dir.'/limit.ksan',$password,10),'BACKUP_SIZE_LIMIT','encryption bounds');bad(fn()=>$codec->decrypt($encrypted,$dir.'/limit.out',$password,10),'BACKUP_SIZE_LIMIT','decryption bounds');
bad(fn()=>$m->queue(1,''),'BACKUP_PASSWORD_LENGTH','empty password cannot queue backup');bad(fn()=>$m->queue(1,'short'),'BACKUP_PASSWORD_LENGTH','short backup password denied');
$transfer=$dir.'/transfer.ksan';copy($m->download($withLink['id']),$transfer);$other=new Manager($project,$dir.'/other-backups',[],['max_gb'=>1]);$other->extractFile($transfer,$dir.'/separate-restore',$password);ck(is_file($dir.'/separate-restore/project/.env'),'transferred backup restores without old APP_KEY or metadata');
$pending=$m->queue(1,$password);ck(!str_contains(file_get_contents($backupRoot.'/'.$pending['id'].'.json'),$password)&&!str_contains(file_get_contents($backupRoot.'/'.$pending['id'].'.secret'),$password),'pending password not stored in cleartext');$m->delete($pending['id']);ck(!is_file($backupRoot.'/'.$pending['id'].'.secret'),'cancel deletes pending password');
$report=['suite'=>'v37 encrypted full backups','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'fixture'=>$dir,'scope'=>'real PHP gzip/tar/filesystem plus SQLite VACUUM INTO via bridge; no production MySQL/PG dump or Laravel scheduler'];echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
