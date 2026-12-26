<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Ai,AiFailure,AiDiagnostics,AiGateway,State,FileCache,Text};
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class AiChatController extends Controller
{
    public function __construct(private Accounts $accounts,private ChatStore $store,private FileCache $cache) {}
    private function root(Request $r): array
    {
        $u=$r->attributes->get('ksan_admin');if(!$u||empty($u['is_root']))abort(403);return $u;
    }
    private function cfg(): array
    {
        $cfg=config('ksan');$cfg['offline']=false;$cfg['ai']['enabled']=true;
        if(trim((string)($cfg['admin_ai']['model']??''))!=='')$cfg['ai']['model']=$cfg['admin_ai']['model'];
        $cfg['ai']['timeout']=(int)($cfg['admin_ai']['timeout']??180);$cfg['ai']['total_timeout']=$cfg['ai']['timeout'];return $cfg;
    }
    private function key(array $cfg): string {return 'admin-ai-models:'.Text::hash([$cfg['ai']['provider'],$cfg['ai']['endpoint'],$cfg['ai']['key']]);}
    private function requireVision(array $cfg,int $images=1): void
    {
        $models=$this->cache->get($this->key($cfg));
        if(!$models)throw new \RuntimeException('CHAT_VISION');
        foreach($models['text'] as $m)if($m['id']===$cfg['ai']['model']&&!empty($m['vision'])&&empty($m['offline'])){if($images>1&&empty($m['multiple_images']))throw new \RuntimeException('CHAT_MULTIPLE_IMAGES');return;}
        throw new \RuntimeException('CHAT_VISION');
    }
    private function error(\Throwable $e): string
    {
        if($e instanceof AiFailure)return AiDiagnostics::describe($e->reason).' ('.$e->reason.').';
        return match($e->getMessage()){
            'CHAT_FILE_SIZE'=>'Файл превышает установленный предел.', 'CHAT_TEXT_SIZE'=>'Текстовый файл должен быть не больше 1 МБ.',
            'CHAT_FILE_FORMAT'=>'Поддерживаются PNG, JPEG, WebP, PDF, DOCX, XLSX, PPTX и текстовые файлы/код UTF-8. Архивы и исполняемые программы не принимаются.',
            'CHAT_DOCUMENT_PROVIDER'=>'Документы подключены для Venice. Для совместимого провайдера используйте текстовый файл.',
            'CHAT_VISION'=>'У выбранной модели не подтверждена поддержка изображений. Обновите список моделей и выберите модель с пометкой «Изображения».',
            'CHAT_MULTIPLE_IMAGES'=>'У модели не подтверждена поддержка нескольких изображений в одном контексте. Выберите модель с поддержкой нескольких изображений или очистите историю, сохранив нужные ответы.',
            'CHAT_TOO_MANY_FILES'=>'Не больше трёх файлов и 24 МБ суммарно за сообщение.',
            'CHAT_CONTEXT_TOO_LARGE'=>'Сообщение или файл не помещается в текстовый контекст. Уменьшите вложение или увеличьте лимит в настройках.',
            'CHAT_FILE_CHANGED'=>'Сохранённый файл изменился. Загрузите исходник снова.',
            default=>'Операция не завершена. Проверьте доступность служебной базы и приватного хранилища. Текст ошибки сервера скрыт, чтобы не раскрыть ключи.'};
    }
    public function index(Request $r)
    {
        $admin=$this->root($r);$cfg=$this->cfg();$page=$this->store->history((int)$admin['id'],$r->filled('before')?max(1,(int)$r->query('before')):null);
        $models=$this->cache->get($this->key($cfg))??['text'=>[],'inpaint'=>[]];
        return response()->view('ksan::admin.ai-chat',['admin'=>$admin,'navigation'=>Registry::forUser($admin),'page'=>$page,'cfg'=>$cfg,'models'=>$models,'mfaEnabled'=>app(TwoFactor::class)->enabled((int)$admin['id'])]);
    }
    public function models(Request $r)
    {
        $admin=$this->root($r);(new State($this->accounts->db))->charge([['models:'.$admin['id'],6,60]]);
        try{app(Operations::class)->enqueue('models',[],$admin);}
        catch(\Throwable $e){return back()->withErrors(['ai'=>'Не удалось поставить обновление в очередь. Проверьте служебную базу.']);}
        return redirect()->route('ksan.admin.operations')->with('status','Список моделей обновляется в фоне. После завершения вернитесь в чат.');
    }
    public function send(Request $r)
    {
        $admin=$this->root($r);$uid=(int)$admin['id'];$cfg=$this->cfg();
        $v=$r->validate(['request_id'=>'required|string|regex:/^[a-f0-9]{32}$/','message'=>'required|string|max:20000','action'=>'required|in:chat,edit','reuse_file'=>'nullable|string|regex:/^[a-f0-9]{32}$/','files'=>'nullable|array|max:3','files.*'=>'file|max:'.((int)$cfg['admin_ai']['upload_mb']*1024)]);
        $lock=$this->cache->lock('admin-ai:'.$uid);if(!$lock)return back()->withErrors(['ai'=>'В этом чате уже готовится ответ. Обновите страницу после его завершения.']);
        $ids=[];$saved=false;
        try{
            if($this->store->existing($uid,$v['request_id']))return redirect()->route('ksan.admin.ai')->with('status','Это сообщение уже принято. Повторный платный запрос не отправлен.');
            $state=new State($this->accounts->db);$state->charge([['admin-chat:'.$uid,12,60]]);
            $total=0;foreach($r->file('files',[])as $upload){if(!$upload->isValid())throw new \RuntimeException('CHAT_FILE_FORMAT');$f=$this->store->saveFile($uid,$upload->getClientOriginalName(),file_get_contents($upload->getRealPath()));$ids[]=$f['id'];$total+=$f['bytes'];}
            if(!empty($v['reuse_file'])){$f=$this->store->file($uid,$v['reuse_file']);$ids[]=$f['id'];$total+=$f['bytes'];}
            if(count($ids)>3||$total>25165824)throw new \RuntimeException('CHAT_TOO_MANY_FILES');
            $files=array_map(fn($id)=>$this->store->file($uid,$id),$ids);
            if($v['action']==='edit'){
                if(count($files)!==1||!str_starts_with($files[0]['mime'],'image/'))throw new \RuntimeException('CHAT_FILE_FORMAT');
                if($cfg['ai']['provider']!=='venice'||trim((string)$cfg['admin_ai']['image_model'])==='')throw new AiFailure('image_not_configured');
            }else{
                foreach($files as $f)if(!str_starts_with($f['mime'],'image/')&&$f['mime']!=='text/plain'&&$cfg['ai']['provider']!=='venice')throw new \RuntimeException('CHAT_DOCUMENT_PROVIDER');
                if(array_filter($files,fn($f)=>str_starts_with($f['mime'],'image/'))){
                    $this->requireVision($cfg,count(array_filter($files,fn($f)=>str_starts_with($f['mime'],'image/'))));
                }
            }
            $this->store->append($uid,$v['request_id'],'user',$v['message'],$ids);$saved=true;$r->session()->save();
            @set_time_limit((int)$cfg['admin_ai']['timeout']+90);
            if($v['action']==='edit'){
                $state->charge([['ai:user:admin:'.$uid,(int)$cfg['ai_calls_per_user_day'],86400],['ai:global',(int)$cfg['ai_calls_global_day'],86400]]);
                $result=AiGateway::editImage($cfg['ai'],$cfg['admin_ai']['image_model'],$v['message'],file_get_contents($this->store->path($ids[0])),(int)$cfg['admin_ai']['timeout']);
                $ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$result['mime']];
                $f=$this->store->saveFile($uid,'edited-image.'.$ext,$result['bytes'],true);$out=[$f['id']];$text='Готовое изображение. Для следующей правки нажмите «Использовать в следующем сообщении».';
            }else{
                $context=$this->store->context($uid,$cfg);
                $imageCount=0;foreach($context['messages'] as $message)if(is_array($message['content']))foreach($message['content'] as $part)if(($part['type']??'')==='image_url')$imageCount++;if($imageCount)$this->requireVision($cfg,$imageCount);
                $text=(new Ai($cfg,$state,'admin:'.$uid))->talk($context['messages'],(int)$cfg['admin_ai']['output_tokens']);
                $out=[];try{$out=$this->store->codeFiles($uid,$text);}catch(\Throwable){} // Never lose a paid textual answer because optional code-file export failed.
                if($context['omitted'])$text.="\n\n[Часть старого контекста/вложений не отправлена из-за лимитов. Полная история сохранена.]";
            }
            $this->store->append($uid,$v['request_id'],'assistant',$text,$out);
            try{$this->accounts->audit($uid,'admin_ai_message',null,null,['action'=>$v['action'],'files'=>count($ids)]);}catch(\Throwable){} // The saved paid answer must not be reclassified as failed if audit storage is temporarily unavailable.
        }catch(\Throwable $e){
            $message=$this->error($e);
            if($saved){try{$this->store->append($uid,$v['request_id'],'error',$message);}catch(\Throwable){}}
            else foreach($ids as $id)if($id!==($v['reuse_file']??null))try{$this->store->removeFile($uid,$id);}catch(\Throwable){}
            return redirect()->route('ksan.admin.ai')->withErrors(['ai'=>$message]);
        }finally{$this->cache->unlock($lock);}
        return redirect()->route('ksan.admin.ai');
    }
    public function file(Request $r,string $id)
    {
        $admin=$this->root($r);try{$f=$this->store->file((int)$admin['id'],$id);$path=$this->store->path($id);}catch(\Throwable){abort(404);}
        if($r->boolean('inline')&&str_starts_with($f['mime'],'image/'))return response()->file($path,['Content-Type'=>$f['mime'],'Cache-Control'=>'private, no-store']);
        return response()->download($path,$f['name'],['Content-Type'=>str_starts_with($f['mime'],'image/')?$f['mime']:'application/octet-stream','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
    public function answer(Request $r,int $id)
    {
        $admin=$this->root($r);$m=$this->accounts->db->one("SELECT content FROM admin_chat_messages WHERE id=? AND admin_id=? AND role='assistant'",[$id,(int)$admin['id']]);if(!$m)abort(404);
        return response($m['content'],200,['Content-Type'=>'text/plain; charset=utf-8','Content-Disposition'=>'attachment; filename="answer-'.$id.'.md"','Cache-Control'=>'private, no-store']);
    }
    public function clear(Request $r)
    {
        $admin=$this->root($r);try{app(RootAction::class)->confirm($r);}catch(\Throwable){return back()->withErrors(['ai'=>'Подтвердите текущий пароль и, если включена 2FA, новый код.']);}
        $lock=$this->cache->lock('admin-ai:'.$admin['id']);if(!$lock)return back()->withErrors(['ai'=>'Во время подготовки ответа очистка недоступна.']);
        try{$left=$this->store->clear((int)$admin['id']);$this->accounts->audit((int)$admin['id'],'admin_ai_cleared',null,null,['files_left'=>$left]);}
        finally{$this->cache->unlock($lock);}
        return redirect()->route('ksan.admin.ai')->with('status',$left?'История очищена, но часть файлов удалить не удалось. Проверьте права хранилища.':'История и вложения очищены. Существующие резервные копии не изменялись.');
    }
}
