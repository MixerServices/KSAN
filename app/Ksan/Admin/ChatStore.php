<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,Text};
use RuntimeException;

/** Private attachments are inert bytes. Nothing uploaded or returned by a model is executed. */
final class ChatStore
{
    public function __construct(private Db $db,private string $root,private int $maxBytes=8388608) {}
    private function directory(): void
    {
        if(is_link($this->root))throw new RuntimeException('CHAT_STORAGE');
        if(!is_dir($this->root)&&!mkdir($this->root,0700,true)&&!is_dir($this->root))throw new RuntimeException('CHAT_STORAGE');
        @chmod($this->root,0700);
    }
    public function path(string $id): string
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new RuntimeException('CHAT_FILE_NOT_FOUND');
        $file=$this->root.'/'.$id.'.bin';if(is_link($file)||!is_file($file))throw new RuntimeException('CHAT_FILE_NOT_FOUND');return $file;
    }
    public function file(int $admin,string $id): array
    {
        $r=$this->db->one('SELECT * FROM admin_chat_files WHERE id=? AND admin_id=?',[$id,$admin]);if(!$r)throw new RuntimeException('CHAT_FILE_NOT_FOUND');return $r;
    }
    public function saveFile(int $admin,string $name,string $bytes,bool $generated=false): array
    {
        $limit=$generated?26214400:min(16777216,max(1048576,$this->maxBytes));
        if(strlen($bytes)<1||strlen($bytes)>$limit)throw new RuntimeException('CHAT_FILE_SIZE');
        $name=preg_replace('~[\x00-\x1f\x7f/\\\\]+~u','_',Text::cut($name,150))?:'attachment.txt';
        if($name[0]==='.')$name='file'.$name;
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$mime='';$info=@getimagesizefromstring($bytes);
        if(in_array($ext,['png','jpg','jpeg','webp'],true)){
            if(!$info||!in_array($info['mime']??'',['image/png','image/jpeg','image/webp'],true)||$info[0]*$info[1]>33177600)throw new RuntimeException('CHAT_FILE_FORMAT');$mime=$info['mime'];
        }elseif($ext==='pdf'){
            if(!str_starts_with($bytes,'%PDF-'))throw new RuntimeException('CHAT_FILE_FORMAT');$mime='application/pdf';
        }elseif(in_array($ext,['docx','xlsx','pptx'],true)){
            if(!str_starts_with($bytes,"PK\x03\x04"))throw new RuntimeException('CHAT_FILE_FORMAT');
            $mime=['docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation'][$ext];
            // No archive extraction. The provider, not this PHP process, parses Office documents.
        }else{
            if(!in_array($ext,['txt','md','json','csv','log','php','js','ts','tsx','jsx','py','rb','go','rs','c','h','cpp','java','css','html','xml','yml','yaml','sql','sh','ini','toml'],true)||!preg_match('//u',$bytes)||str_contains($bytes,"\0"))throw new RuntimeException('CHAT_FILE_FORMAT');
            if(strlen($bytes)>1048576)throw new RuntimeException('CHAT_TEXT_SIZE');$mime='text/plain';
        }
        $this->directory();$id=bin2hex(random_bytes(16));$path=$this->root.'/'.$id.'.bin';
        $fp=fopen($path,'x');if(!$fp)throw new RuntimeException('CHAT_STORAGE');
        @chmod($path,0600);
        try{if(fwrite($fp,$bytes)!==strlen($bytes))throw new RuntimeException('CHAT_STORAGE');}catch(\Throwable $e){fclose($fp);@unlink($path);throw $e;}fclose($fp);
        $row=['id'=>$id,'admin_id'=>$admin,'name'=>$name,'mime'=>$mime,'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'created_at'=>time()];
        try{$this->db->insert('admin_chat_files',$row);}catch(\Throwable $e){@unlink($path);throw $e;}return $row;
    }
    public function removeFile(int $admin,string $id): void
    {
        $this->file($admin,$id);$path=$this->root.'/'.$id.'.bin';if(is_file($path)&&!@unlink($path))throw new RuntimeException('CHAT_STORAGE');
        $this->db->run('DELETE FROM admin_chat_files WHERE id=? AND admin_id=?',[$id,$admin]);
    }
    public function append(int $admin,string $request,string $role,string $text,array $files=[]): int
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$request)||!in_array($role,['user','assistant','error'],true))throw new RuntimeException('CHAT_MESSAGE');
        foreach($files as $id)$this->file($admin,$id);
        return $this->db->insert('admin_chat_messages',['admin_id'=>$admin,'request_id'=>$request,'role'=>$role,'content'=>$text,'attachments_json'=>Text::json(array_values($files)),'created_at'=>time()]);
    }
    public function existing(int $admin,string $request): bool {return (bool)$this->db->value('SELECT 1 FROM admin_chat_messages WHERE admin_id=? AND request_id=?',[$admin,$request]);}
    public function history(int $admin,?int $before=null): array
    {
        $b=[$admin];if($before)$b[]=$before;
        $rows=$this->db->all('SELECT * FROM admin_chat_messages WHERE admin_id=?'.($before?' AND id<?':'').' ORDER BY id DESC LIMIT 31',$b);
        $more=count($rows)>30;$rows=array_slice($rows,0,30);$cursor=$more?(int)end($rows)['id']:null;
        foreach($rows as &$r){$r['files']=[];foreach(json_decode($r['attachments_json'],true)as $id){try{$r['files'][]=$this->file($admin,$id);}catch(RuntimeException){}}}unset($r);
        return ['rows'=>array_reverse($rows),'before'=>$cursor];
    }
    /** Latest bounded context only; full history remains in SQLite until explicit clearing. */
    public function context(int $admin,array $cfg): array
    {
        $opts=$cfg['admin_ai']??[];$limit=max(2,min(60,(int)($opts['context_messages']??24)));$max=max(2000,min(200000,(int)($opts['context_chars']??60000)));
        $rows=$this->db->all("SELECT m.* FROM admin_chat_messages m WHERE m.admin_id=? AND m.role IN ('user','assistant') AND NOT EXISTS(SELECT 1 FROM admin_chat_messages e WHERE e.admin_id=m.admin_id AND e.request_id=m.request_id AND e.role='error') ORDER BY m.id DESC LIMIT ".$limit,[$admin]);
        $messages=[];$chars=0;$fileBytes=0;$omitted=max(0,(int)$this->db->value("SELECT COUNT(*) FROM admin_chat_messages m WHERE m.admin_id=? AND m.role IN ('user','assistant') AND NOT EXISTS(SELECT 1 FROM admin_chat_messages e WHERE e.admin_id=m.admin_id AND e.request_id=m.request_id AND e.role='error')",[$admin])-count($rows));
        foreach($rows as $index=>$r){
            $n=preg_match_all('/./us',$r['content']);if($chars+$n>$max){if($index===0)throw new RuntimeException('CHAT_CONTEXT_TOO_LARGE');$omitted++;break;}$chars+=$n;
            $parts=[['type'=>'text','text'=>$r['content']]];
            if($r['role']==='user')foreach(json_decode($r['attachments_json'],true)as $id){
                $f=$this->file($admin,$id);if($fileBytes+$f['bytes']>25165824){if($index===0)throw new RuntimeException('CHAT_CONTEXT_TOO_LARGE');$omitted++;continue;}
                $bytes=file_get_contents($this->path($id));if($bytes===false||!hash_equals($f['sha256'],hash('sha256',$bytes)))throw new RuntimeException('CHAT_FILE_CHANGED');
                $fileBytes+=(int)$f['bytes'];
                if(str_starts_with($f['mime'],'image/'))$parts[]=['type'=>'image_url','image_url'=>['url'=>'data:'.$f['mime'].';base64,'.base64_encode($bytes)]];
                elseif($f['mime']==='text/plain'){
                    $n=preg_match_all('/./us',$bytes);if($chars+$n>$max){if($index===0)throw new RuntimeException('CHAT_CONTEXT_TOO_LARGE');$omitted++;continue;}$chars+=$n;
                    $parts[]=['type'=>'text','text'=>"\nAttached file: ".$f['name']."\n".$bytes];
                }elseif(($cfg['ai']['provider']??'')==='venice')$parts[]=['type'=>'file','file'=>['filename'=>$f['name'],'file_data'=>'data:'.$f['mime'].';base64,'.base64_encode($bytes)]];
                else throw new RuntimeException('CHAT_DOCUMENT_PROVIDER');
            }
            $messages[]=['role'=>$r['role'],'content'=>count($parts)===1?$r['content']:$parts];
        }
        $messages=array_reverse($messages);
        while($messages&&$messages[0]['role']!=='user')array_shift($messages);
        if(!$messages)throw new RuntimeException('CHAT_CONTEXT_TOO_LARGE');
        return ['messages'=>$messages,'omitted'=>$omitted,'history_window'=>$limit,'text_chars'=>$chars];
    }
    public function codeFiles(int $admin,string $reply): array
    {
        $out=[];preg_match_all('/```([a-zA-Z0-9_+#-]*)[^\r\n]*\R([\s\S]*?)```/u',$reply,$matches,PREG_SET_ORDER);
        $map=['php'=>'php','python'=>'py','py'=>'py','javascript'=>'js','js'=>'js','typescript'=>'ts','ts'=>'ts','json'=>'json','html'=>'html','css'=>'css','sql'=>'sql','bash'=>'sh','sh'=>'sh','yaml'=>'yaml','xml'=>'xml','go'=>'go','rust'=>'rs','java'=>'java','cpp'=>'cpp','c'=>'c'];
        foreach(array_slice($matches,0,8)as $i=>$m){$ext=$map[strtolower($m[1])]??'txt';$out[]=$this->saveFile($admin,'code-'.($i+1).'.'.$ext,$m[2],true)['id'];}return $out;
    }
    public function clear(int $admin): int
    {
        $ids=array_column($this->db->all('SELECT id FROM admin_chat_files WHERE admin_id=?',[$admin]),'id');
        $this->db->transaction(function()use($admin){$this->db->run('DELETE FROM admin_chat_messages WHERE admin_id=?',[$admin]);});
        $left=0;foreach($ids as $id)try{$this->removeFile($admin,$id);}catch(\Throwable){$left++;}return $left;
    }
}
