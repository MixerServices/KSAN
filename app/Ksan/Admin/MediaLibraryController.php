<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Media,Thumbnail};
use Illuminate\Http\Request;
final class MediaLibraryController
{
    private MediaLibrary $library;
    public function __construct(private CatalogEditor $editor,private Media $media,private Accounts $accounts)
    {$this->library=new MediaLibrary($editor->db,$media);}
    private function actor(Request $r):array{return $r->attributes->get('ksan_admin');}
    private function requirePermission(array $actor,string $permission):void{if(!Accounts::allowed($actor,$permission))abort(403);}
    private function page(Request $r,string $view,array $data=[]){$admin=$this->actor($r);$this->requirePermission($admin,'media.view');return response()->view('ksan::admin.'.$view,['admin'=>$admin,'navigation'=>Registry::forUser($admin),...$data]);}
    public function index(Request $r){
        $data=$this->library->page($this->actor($r),$r->query());
        $data['mediaRuntime']=['root'=>(string)config('ksan.media_path'),'readable'=>is_readable((string)config('ksan.media_path')),'gd'=>\App\Ksan\Watermark::available()];
        $data['mediaJobs']=[];$data['recentMediaJobs']=[];
        if(Accounts::allowed($this->actor($r),'parser.view'))try{$data['mediaJobs']=app(\App\Ksan\MediaJobs::class)->statistics();$data['recentMediaJobs']=app(\App\Ksan\MediaJobs::class)->recent();}catch(\Throwable){}
        return $this->page($r,'media',$data);
    }
    public function bulk(Request $r){
        $actor=$this->actor($r);$this->requirePermission($actor,'media.edit');
        $r->validate(['action'=>'required|string|max:30','selected'=>'required|array|min:1|max:100','selected.*'=>'required|string|max:100','etags'=>'required|array|max:100','confirm'=>'nullable|string|max:10']);
        if($r->input('action')==='delete'&&$r->input('confirm')!=='DELETE')return back()->withErrors(['bulk'=>'Для массового удаления оригиналов введите DELETE.']);
        try{$result=BulkActions::media($this->library,$this->accounts,$actor,(string)$r->input('action'),BulkActions::selection($r->input('selected'),$r->input('etags')));}
        catch(\Throwable){return back()->withErrors(['bulk'=>'Выберите от 1 до 100 изображений и действие. Обновите страницу при изменении связей.']);}
        return back()->with('status',BulkActions::message($result));
    }
    public function show(Request $r,string $uid){$this->requirePermission($this->actor($r),'media.view');try{$asset=$this->library->asset($uid);$uses=$this->library->usages($uid);}catch(\RuntimeException){abort(404);}
        return $this->page($r,'media-show',['asset'=>$asset,'uses'=>$uses,'etag'=>$this->library->etag($uid),'editor'=>$this->editor,'readableOriginal'=>$this->media->file($uid,true)!==null,'mediaRoot'=>(string)config('ksan.media_path')]);}
    public function file(Request $r,string $uid){$this->requirePermission($this->actor($r),'media.view');$file=$this->media->file($uid,true);if(!$file)abort(404);
        if(in_array((int)$r->query('size'),Thumbnail::SIZES,true))$file=Thumbnail::build($file,(int)$r->query('size'))??$file;
        return response()->file($file['path'],['Content-Type'=>$file['mime'],'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff','Content-Security-Policy'=>"default-src 'none'; sandbox"]);}
    public function upload(Request $r){$actor=$this->actor($r);$this->requirePermission($actor,'media.edit');$r->validate(['image'=>'required|file|max:5120','group'=>'in:sellers,products,platforms,other']);
        try{$f=$r->file('image');if(!$f||!$f->isValid())throw new \RuntimeException('MEDIA_FILE');$asset=$this->media->import($f->getRealPath(),(int)$actor['id'],null,$f->getClientOriginalName());$this->editor->db->run('UPDATE media_assets SET group_name=? WHERE uid=?',[$r->input('group','other'),$asset['uid']]);$this->accounts->audit((int)$actor['id'],'media_uploaded','media_assets',$asset['uid']);}
        catch(\Throwable){return back()->withErrors(['image'=>'Изображение не загружено. Допустимы PNG, JPEG и WebP до 5 МБ.']);}
        return redirect()->route('ksan.admin.media.show',['uid'=>$asset['uid']])->with('status','Изображение сохранено локально.');}
    public function action(Request $r,string $uid){$actor=$this->actor($r);$this->requirePermission($actor,'media.edit');$r->validate(['action'=>'required|in:enable,disable,delete,replace,detach,group,approve,pending,reject','etag'=>'required|string|max:128','usage'=>'nullable|string|max:150','image'=>'nullable|file|max:5120']);
        $action=(string)$r->input('action');$new=null;$committed=false;
        try{
            if(in_array($action,['delete','detach'],true)&&$r->input('confirm')!=='yes')throw new \RuntimeException('MEDIA_CONFIRM');
            if($action==='replace'){
                // Validate ownership/version before accepting bytes; repeat under the write transaction.
                if(!hash_equals($this->library->etag($uid),(string)$r->input('etag')))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
                $f=$r->file('image');if(!$f||!$f->isValid())throw new \RuntimeException('MEDIA_FILE');
                $new=$this->media->import($f->getRealPath(),(int)$actor['id'],null,$f->getClientOriginalName());
            }
            $result=$this->library->act($actor,$uid,$action,(string)$r->input('etag'),$r->input('usage')?:null,$new['uid']??null,$r->input('group'));
            $committed=true;
            $this->accounts->audit((int)$actor['id'],'media_'.$action,'media_assets',$uid,['scope'=>$r->input('usage')?:'global','replacement'=>$new['uid']??null]);
        }catch(\Throwable $e){
            if($committed)return redirect()->route('ksan.admin.media.show',['uid'=>$result['uid']])->withErrors(['media'=>'Изменение сохранено, но журнал действий недоступен. Проверьте служебную базу.']);
            if($new){$this->editor->db->run('UPDATE media_assets SET enabled=0,deleted_at=? WHERE uid=?',[gmdate('Y-m-d H:i:s'),$new['uid']]);try{$this->media->erase($new);}catch(\Throwable){}}
            $message=match($e->getMessage()){'ADMIN_RECORD_CHANGED'=>'Связи или изображение изменились. Обновите страницу.','RECORD_LOCKED'=>'Изображение или одна из связанных карточек защищены от изменений.','ADMIN_FORBIDDEN'=>'Нужны права на изображения и на все затрагиваемые карточки.','MEDIA_NOT_APPROVED'=>'Изображение ожидает одобрения. Сначала выберите «Одобрить».','MEDIA_CONFIRM'=>'Подтвердите удаление.','MEDIA_DELETED'=>'Файл уже удалён.','MEDIA_FILE','MEDIA_SIZE','MEDIA_TYPE','MEDIA_DIMENSIONS'=>'Выберите PNG, JPEG или WebP до 5 МБ.',default=>'Изменение не выполнено. Проверьте права и состояние связанных карточек.'};
            return back()->withErrors(['media'=>$message]);
        }
        $message=isset($result['file_removed'])&&!$result['file_removed']?'Изображение закрыто для показа. Не все файлы удалось удалить с диска: проверьте права хранилища.':'Изменение сохранено. Другие связи не меняются при действии в одной карточке.';
        return redirect()->route('ksan.admin.media.show',['uid'=>$result['uid']])->with('status',$message);
    }
}
