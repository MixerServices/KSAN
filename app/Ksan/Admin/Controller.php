<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{PromptStore,Text};
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Validator;

/** Все изменения — POST с CSRF. Роли из формы не определяют права текущего администратора. */
final class Controller extends BaseController
{
    public function __construct(private Accounts $accounts,private CatalogEditor $editor,private \App\Ksan\Media $mediaStore) {}
    private function user(Request $r): array{return $r->attributes->get('ksan_admin');}
    private function page(Request $r,string $view,array $data=[])
    {
        $admin=$r->attributes->get('ksan_admin');
        return response()->view('ksan::admin.'.$view,['admin'=>$admin,'navigation'=>$admin?Registry::forUser($admin):[],...$data]);
    }
    private function spec(string $table): array
    {
        try{return Registry::get($table);}catch(\RuntimeException){abort(404,\App\Ksan\L::t('Раздел не найден.'));}
    }
    private function denied(array $u,string $permission): void {if(!Accounts::allowed($u,$permission))abort(403,\App\Ksan\L::t('Недостаточно прав.'));}
    private function failure(\Throwable $e)
    {
        if($e instanceof FieldError)return back()->withErrors($e->errors)->withInput(request()->except(['_token','password','password_confirmation','current_password','bootstrap','_parser_accounts','_parser']));
        if($e instanceof \App\Ksan\Parser\ParserException)return back()->withErrors(['_parser'=>$e->getMessage()])->withInput(request()->except(['_token','password','password_confirmation','current_password','bootstrap','_parser_accounts','_parser']));
        $code=$e->getMessage();
        $message=match(true){
            str_starts_with($code,'PARSER_DOMAIN_ONLY')=>'Для парсера укажите только домен со схемой, без пути: https://market.example. Путь /login задаётся в настройках сканера.',
            str_starts_with($code,'INVALID_ENDPOINT_URL')=>\App\Ksan\L::t('Укажите полный HTTP/HTTPS-адрес ссылки.'),
            str_starts_with($code,'INVALID_RELATIVE_PATH')=>\App\Ksan\L::t('Путь должен начинаться с / и не содержать домен или переход ..'),
            str_starts_with($code,'INVALID_CONTACT')=>\App\Ksan\L::t('Проверьте адрес и тип контакта.'),
            str_starts_with($code,'MEDIA_')=>\App\Ksan\L::t('Не удалось загрузить изображение. Допустимы PNG, JPEG и WebP до 5 МБ.'),
            str_contains($code,'NOT NULL constraint')=>\App\Ksan\L::t('Не заполнено обязательное поле. Проверьте название и выбранные связи.'),
            str_contains($code,'CHECK constraint')||str_contains($code,'inconsistent relation')=>\App\Ksan\L::t('Несовместимые значения: проверьте родительскую карточку, территорию, цену и единицы.'),
            str_contains($code,'RECORD_LOCKED')=>\App\Ksan\L::t('Запись заблокирована для веб-изменений. Даже root не может снять этот флаг через браузер.'),
            str_contains($code,'FOREIGN KEY')=>\App\Ksan\L::t('Запись связана с другими данными. Проверьте выбранные связи или сначала скройте карточку вместо удаления.'),
            str_contains($code,'UNIQUE constraint')=>\App\Ksan\L::t('Такая запись или сочетание ключей уже существует.'),
            str_starts_with($code,'RATE_LIMIT:')=>\App\Ksan\L::t('Слишком много попыток. Подождите перед повторным входом; ограничение не привязано к IP.'),
            $code==='ADMIN_RECORD_CHANGED'=>\App\Ksan\L::t('Запись уже изменилась. Обновите страницу и внесите правку заново.'),
            $code==='ADMIN_PASSWORD_LENGTH'=>\App\Ksan\L::t('Пароль должен содержать от 12 до 72 байт; toor использовать нельзя.'),
            $code==='ADMIN_SAME_PASSWORD'=>\App\Ksan\L::t('Новый пароль должен отличаться от старого.'),
            $code==='ADMIN_BAD_PASSWORD'=>\App\Ksan\L::t('Текущий пароль неверен.'),
            $code==='ADMIN_LOGIN_FORMAT'=>\App\Ksan\L::t('Логин: 3–48 латинских букв, цифр, точек, дефисов или подчёркиваний.'),
            $code==='ROOT_ACCOUNT_USE_OWN_PASSWORD_FORM'=>\App\Ksan\L::t('Пароль root меняется в разделе «Мой пароль». Заблокировать или удалить root через веб нельзя.'),
            $code==='USE_MERGE_MODULE'=>\App\Ksan\L::t('Для переноса карточки между продавцами используйте раздел объединения.'),
            $code==='ADMIN_FORBIDDEN'||$code==='ADMIN_READ_ONLY'=>\App\Ksan\L::t('Эта операция не разрешена для вашей роли.'),
            str_starts_with($code,'ADMIN_INTEGER:')||str_starts_with($code,'ADMIN_NUMBER:')=>\App\Ksan\L::t('Проверьте числовые поля. Цены задаются целым числом копеек, вес — граммами.'),
            default=>\App\Ksan\L::t('Не удалось сохранить. Проверьте обязательные поля, форматы ссылок, JSON и связи записей.'),
        };
        logger()->warning('KSAN admin operation rejected',['type'=>get_class($e),'operation'=>request()->route()?->getName(),'code'=>preg_match('/^[A-Z_]+(?::[a-z_]+)?$/D',$code)?$code:'database_or_validation']);
        return back()->withErrors(['admin'=>$message])->withInput(request()->except(['_token','password','password_confirmation','current_password','bootstrap','_parser_accounts','_parser']));
    }
    public function login(Request $r){$r->session()->forget('ksan_mfa_pending');return $this->page($r,'login');}
    public function authenticate(Request $r)
    {
        $v=Validator::make($r->only(['login','password']),['login'=>'required|string|max:48','password'=>'required|string|max:128']);
        if($v->fails())return back()->withErrors(['admin'=>\App\Ksan\L::t('Проверьте логин и пароль.')]);
        try {$user=$this->accounts->login($r->input('login'),$r->input('password'),'',$r->session()->getId());}
        catch(\Throwable $e){return $this->failure($e);}
        if(!$user)return back()->withErrors(['admin'=>\App\Ksan\L::t('Вход не выполнен. Проверьте реквизиты или обратитесь к главному администратору.')]);
        $r->session()->forget(['ksan_admin','ksan_mfa_pending','ksan_mfa_setup','ksan_mfa_recovery']);
        $r->session()->regenerate();
        if(app(TwoFactor::class)->enabled((int)$user['id'])){
            $r->session()->put('ksan_mfa_pending',['id'=>(int)$user['id'],'version'=>(int)$user['auth_version'],'expires'=>time()+300]);
            return redirect()->route('ksan.admin.mfa');
        }
        $r->session()->put('ksan_admin',['id'=>(int)$user['id'],'version'=>(int)$user['auth_version'],'seen'=>time(),'mfa'=>false]);
        $this->accounts->audit((int)$user['id'],'login',null,null,['two_factor'=>false]);
        return redirect()->route($user['must_change_password']?'ksan.admin.password':'ksan.admin.home');
    }
    public function logout(Request $r)
    {
        $r->session()->forget(['ksan_admin','ksan_mfa_pending','ksan_mfa_setup','ksan_mfa_recovery']);$r->session()->regenerate();$r->session()->regenerateToken();
        return redirect()->route('ksan.admin.login');
    }
    public function home(Request $r)
    {
        $u=$this->user($r);$counts=[];
        foreach(Registry::forUser($u)as $table=>$spec)if(!$spec['readonly']&&in_array($table,Hierarchy::mainTables(),true))$counts[]=['title'=>$spec['title'],'table'=>$table,'count'=>$this->editor->db->value('SELECT COUNT(*) FROM '.$table)];
        $circuits=$u['is_root']?$this->accounts->db->all('SELECT reason,last_status,open_until,updated_at FROM ai_circuits WHERE open_until>'.time().' ORDER BY updated_at DESC LIMIT 10'):[];
        $diagnostics=$u['is_root']?\App\Ksan\AiDiagnostics::snapshot(config('ksan'),new \App\Ksan\State($this->accounts->db)):null;
        $dashboard=$u['is_root']?(new Dashboard($this->editor->db,$this->accounts->db,app(\App\Ksan\FileCache::class)))->snapshot($u):[];
        $balances=$u['is_root']?app(\App\Ksan\ApiBalances::class)->snapshot():[];
        return $this->page($r,'home',compact('counts','circuits','diagnostics','dashboard','balances'));
    }
    public function systemSettings(Request $r)
    {
        $this->root($r);return $this->page($r,'system-settings',['settings'=>app(SystemSettings::class)->snapshot(true),'mfaEnabled'=>app(TwoFactor::class)->enabled((int)$this->user($r)['id'])]);
    }
    public function saveSystemSettings(Request $r)
    {
        $actor=$this->root($r);
        try {
            app(RootAction::class)->confirm($r);
            $changes=$r->input('settings',[]);$revision=$r->input('revision');
            if(!is_array($changes)||!is_scalar($revision)||!preg_match('/^\d{1,12}$/D',(string)$revision))throw new FieldError(['settings'=>'Некорректная форма настроек.']);
            $fields=app(SystemSettings::class)->save($actor,$changes,(int)$revision);
        }catch(\Throwable $e){
            $message=$e instanceof FieldError?implode(' ',$e->errors):match($e->getMessage()){
                'ADMIN_BAD_PASSWORD'=>'Не подтверждён текущий пароль администратора.',
                'TOTP_INVALID'=>'Код 2FA не подходит или уже использован. Введите новый код.',
                'ADMIN_RECORD_CHANGED'=>'Настройки изменены в другом окне. Обновите страницу перед сохранением.',
                default=>'Настройки не сохранены. Проверьте значения, пароль, права записи и APP_KEY. После нескольких ошибок подождите 10 минут.',
            };
            return back()->withErrors(['settings'=>$message]); // Не сохраняем тело запроса или ключи в session.
        }
        try {$this->accounts->audit((int)$actor['id'],'system_settings_changed',null,null,['fields'=>$fields]);}
        catch(\Throwable){return redirect()->route('ksan.admin.settings')->withErrors(['settings'=>'Настройки сохранены, но запись в журнал действий не удалась. Проверьте доступность служебной базы.']);}
        return redirect()->route('ksan.admin.settings')->with('status','Настройки сохранены. Новые веб-запросы и следующие задания очереди используют новые значения. Уже запущенный браузер не меняется.');
    }
    public function scanners(Request $r)
    {
        $actor=$this->user($r);$this->denied($actor,'parser.view');$this->denied($actor,'platforms.view');
        $pagination=Pagination::make((int)$this->editor->db->value('SELECT COUNT(*) FROM platforms'),(int)$r->query('page',1),30);
        $scanners=$this->editor->db->all('SELECT p.id,p.name,p.is_edit_locked,COALESCE(s.enabled,0) AS enabled,s.module,(SELECT COUNT(*) FROM parser_accounts a WHERE a.platform_id=p.id AND a.enabled=1) AS accounts FROM platforms p LEFT JOIN parser_platform_settings s ON s.platform_id=p.id ORDER BY p.name,p.id LIMIT '.$pagination['per_page'].' OFFSET '.$pagination['offset']);
        return $this->page($r,'scanners',['scanners'=>$scanners,'editor'=>$this->editor,'pagination'=>$pagination]);
    }
    public function resetAi(Request $r)
    {
        $u=$this->root($r);$this->accounts->db->run('DELETE FROM ai_circuits');
        $this->accounts->audit((int)$u['id'],'ai_circuit_reset');
        return back()->with('status','Пауза повторных обращений снята. Квоты не изменены.');
    }
    public function records(Request $r,string $table)
    {
        try {$page=$this->editor->page($this->user($r),$table,(int)$r->query('page',1),(string)$r->query('q',''),(array)$r->query('filter',[]),\App\Ksan\Admin\Pagination::size($r->query('per_page',30)));}
        catch(\RuntimeException $e){abort(403,\App\Ksan\L::t('Раздел недоступен.'));}
        return $this->page($r,'records',['table'=>$table,'page'=>$page,'editor'=>$this->editor,'relations'=>new Relations($this->editor->db)]);
    }
    public function bulk(Request $r,string $table)
    {
        $actor=$this->user($r);$this->denied($actor,'sellers.edit');
        $r->validate(['action'=>'required|string|max:30','selected'=>'required|array|min:1|max:100','selected.*'=>'required|string|max:1200','etags'=>'required|array|max:100','confirm'=>'nullable|string|max:10']);
        if($r->input('action')==='delete'&&$r->input('confirm')!=='DELETE')return back()->withErrors(['bulk'=>'Для массового удаления введите DELETE. Связанные витрины, предложения и отзывы также могут быть удалены.']);
        try{$result=BulkActions::records($this->editor,$actor,$table,(string)$r->input('action'),BulkActions::selection($r->input('selected'),$r->input('etags')));}
        catch(\Throwable $e){return $this->failure($e);}
        return back()->with('status',BulkActions::message($result));
    }
    public function edit(Request $r,string $table,?string $key=null)
    {
        $spec=$this->spec($table);$this->denied($this->user($r),$spec['group'].'.view');
        $row=$key?$this->editor->row($table,$key):null;if($key&&!$row)abort(404);if(!$row&&!RecordPolicy::create($table))abort(403);
        if($table==='platform_endpoints'&&($row['visibility']??'public')==='parser')$this->denied($this->user($r),'parser.view');
        $columns=$this->editor->columns($table);
        $editable=!$spec['readonly']&&Accounts::allowed($this->user($r),$spec['group'].'.edit')&&empty($row['is_edit_locked']);
        return $this->page($r,'edit',compact('spec','row','columns','table','key','editable')+['forms'=>new Forms($this->editor),'editor'=>$this->editor,'parserView'=>$table==='platforms'&&Accounts::allowed($this->user($r),'parser.view')?app(ParserSettings::class)->view($this->user($r),isset($row['id'])?(int)$row['id']:null):null]);
    }
    public function save(Request $r,string $table)
    {
        $spec=$this->spec($table);$this->denied($this->user($r),$spec['group'].'.edit');
        try {
            $actor=$this->user($r);
            $input=$r->except(['_token','_record_key','_etag','_logo','_gallery','_photo','_thumb','_seller_logo']);
            // Права медиа проверяются до записи файла. Пользователь не задаёт UID загрузки.
            foreach(['_logo'=>'logo_uid','_photo'=>'photo_uid','_thumb'=>'thumb_uid','_seller_logo'=>'photo_uid_override'] as $uploadField=>$column) {
                if(!$r->hasFile($uploadField))continue;
                $this->denied($actor,'media.edit');
                if(!in_array($column,array_column($this->editor->columns($table),'name'),true))throw new FieldError([$uploadField=>'Изображение не поддерживается этим разделом.']);
                $file=$r->file($uploadField);if(!$file||!$file->isValid())throw new FieldError([$uploadField=>'Файл не загружен.']);
                $asset=$this->mediaStore->import($file->getRealPath(),(int)$actor['id'],null,$file->getClientOriginalName());$input[$column]=$asset['uid'];
            }
            $files=$r->file('_gallery',[]);
            if($files) {
                $this->denied($actor,'media.edit');
                if(!is_array($files)||count($files)>5)throw new FieldError(['_gallery'=>'Разрешено не более пяти изображений.']);
                $input['_gallery_uids']=[];
                foreach($files as $file){if(!$file||!$file->isValid())throw new FieldError(['_gallery'=>'Файл не загружен.']);$input['_gallery_uids'][]=$this->mediaStore->import($file->getRealPath(),(int)$actor['id'],null,$file->getClientOriginalName())['uid'];}
            }
            $key=(new Forms($this->editor,app(ParserSettings::class)))->save($actor,$table,$r->input('_record_key')?:null,$input,(string)$r->input('_etag',''));
        } catch(\Throwable $e){return $this->failure($e);}
        return redirect()->route('ksan.admin.edit',compact('table','key'))->with('status',\App\Ksan\L::t('Изменения сохранены. Кеш каталога обновлён.'));
    }
    public function delete(Request $r,string $table,string $key)
    {
        $spec=$this->spec($table);$this->denied($this->user($r),$spec['group'].'.edit');
        if($r->input('confirm')!=='DELETE')return back()->withErrors(['admin'=>\App\Ksan\L::t('Для удаления введите DELETE в поле подтверждения.')]);
        try {$this->editor->delete($this->user($r),$table,$key,(string)$r->input('_etag'));}
        catch(\Throwable $e){return $this->failure($e);}
        return redirect()->route('ksan.admin.records',compact('table'))->with('status',\App\Ksan\L::t('Запись удалена.'));
    }

    public function parserAccount(Request $r,string $platform,string $account)
    {
        $actor=$this->user($r);$this->denied($actor,'platforms.edit');$this->denied($actor,'parser.edit');
        $action=$r->input('action');$etag=$r->input('_parser_etag');
        if(!is_string($action)||!is_string($etag))abort(422);
        try {
            app(ParserSettings::class)->accountAction($actor,(int)$platform,(int)$account,$action,$etag);
            $this->accounts->audit((int)$actor['id'],'parser_account_'.$action,'platforms',$platform,['account_id'=>(int)$account]);
        }catch(\Throwable $e){return $this->failure($e);}
        return back()->with('status','Настройки аккаунта обновлены.');
    }
    public function choices(Request $r,string $table,string $field)
    {
        $this->spec($table);
        try {$data=(new Relations($this->editor->db))->options($this->user($r),$table,$field,
            (string)$r->query('q',''),(array)$r->query('context',[]),[],max(1,(int)$r->query('page',1)));}
        catch(\Throwable){abort(403);}
        return response()->json($data)->header('Cache-Control','private, no-store');
    }
    public function mergeForm(Request $r){$this->denied($this->user($r),'sellers.edit');return $this->page($r,'merge',['forms'=>new Forms($this->editor)]);}
    public function merge(Request $r)
    {
        $this->denied($this->user($r),'sellers.edit');
        try {$this->editor->merge($this->user($r),is_array($r->input('cards'))?$r->input('cards'):explode(',',(string)$r->input('cards','')),(int)$r->input('seller',0));}
        catch(\Throwable $e){return $this->failure($e);}
        return back()->with('status',\App\Ksan\L::t('Карточки объединены. Исходные тексты, площадки и отзывы сохранены.'));
    }
    public function password(Request $r){return $this->page($r,'password');}
    public function savePassword(Request $r)
    {
        if(!is_string($r->input('password'))||$r->input('password')!==$r->input('password_confirmation'))return back()->withErrors(['admin'=>\App\Ksan\L::t('Подтверждение пароля не совпадает.')]);
        try {$u=$this->accounts->changeOwnPassword($this->user($r),(string)$r->input('current_password',''),$r->input('password'));}
        catch(\Throwable $e){return $this->failure($e);}
        $r->session()->regenerate();$r->session()->regenerateToken();
        $r->session()->put('ksan_admin',['id'=>(int)$u['id'],'version'=>(int)$u['auth_version'],'seen'=>time(),'mfa'=>app(TwoFactor::class)->enabled((int)$u['id'])]);
        return redirect()->route('ksan.admin.home')->with('status',\App\Ksan\L::t('Пароль изменён. Остальные административные сеансы отозваны.'));
    }
    private function root(Request $r): array {$u=$this->user($r);if(empty($u['is_root']))abort(403);return $u;}
    public function users(Request $r)
    {
        $this->root($r);$pagination=Pagination::make((int)$this->accounts->db->value('SELECT COUNT(*) FROM admin_users'),(int)$r->query('page',1),30);
        $users=$this->accounts->db->all('SELECT id,login,name,blocked,is_root,must_change_password,permissions_json FROM admin_users ORDER BY id LIMIT '.$pagination['per_page'].' OFFSET '.$pagination['offset']);
        return $this->page($r,'users',compact('users','pagination'));
    }
    public function userForm(Request $r,?string $id=null)
    {
        $this->root($r);$record=$id?$this->accounts->db->one('SELECT id,login,name,blocked,is_root,permissions_json FROM admin_users WHERE id=?',[(int)$id]):null;
        if($id&&!$record)abort(404);if(!empty($record['is_root']))return redirect()->route('ksan.admin.password');
        return $this->page($r,'user-edit',compact('record'));
    }
    public function saveUser(Request $r)
    {
        $actor=$this->root($r);
        try {$this->accounts->saveUser($actor,$r->input('id')?(int)$r->input('id'):null,$r->only(['login','name','blocked','permissions','password']));}
        catch(\Throwable $e){return $this->failure($e);}
        return redirect()->route('ksan.admin.users')->with('status',\App\Ksan\L::t('Администратор сохранён. Его предыдущие сеансы отозваны.'));
    }
    public function prompts(Request $r,string $task='writer')
    {
        $this->root($r);if(!in_array($task,PromptStore::TASKS,true))abort(404);
        $effective=(new PromptStore($this->accounts->db))->get($task);
        $row=$this->accounts->db->one('SELECT * FROM admin_prompts WHERE task=?',[$task]);
        return $this->page($r,'prompts',['task'=>$task,'content'=>$row['content']??'','effective'=>$effective,'locked'=>!empty($row['is_edit_locked']),'etag'=>Text::hash($effective)]);
    }
    public function savePrompt(Request $r,string $task)
    {
        $u=$this->root($r);if(!in_array($task,PromptStore::TASKS,true))abort(404);
        $raw=$r->input('content');if($raw!==null&&!is_string($raw))abort(422);$content=trim((string)$raw);
        if(($content!==''&&strlen($content)<50)||strlen($content)>60000)return back()->withErrors(['admin'=>\App\Ksan\L::t('Промпт должен содержать от 50 до 60000 байт либо быть пустым для восстановления штатного файла.')]);
        try {
            $this->accounts->db->transaction(function()use($r,$task,$content,$u){
                if(!hash_equals(Text::hash((new PromptStore($this->accounts->db))->get($task)),(string)$r->input('_etag')))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
                $now=gmdate('Y-m-d H:i:s');
                $this->accounts->db->run('INSERT INTO admin_prompts(task,content,updated_by,created_at,updated_at) VALUES(?,?,?,?,?) ON CONFLICT(task) DO UPDATE SET content=excluded.content,revision=admin_prompts.revision+1,updated_by=excluded.updated_by,updated_at=excluded.updated_at',[$task,$content,$u['id'],$now,$now]);
                $this->accounts->audit((int)$u['id'],$content===''?'prompt_reset':'prompt_changed','admin_prompts',$task,['sha256'=>hash('sha256',$content)]);
            });
        } catch(\Throwable $e){return $this->failure($e);}
        return back()->with('status',\App\Ksan\L::t('Промпт сохранён. Новые ответы используют новый ключ кеша.'));
    }
    public function media(Request $r)
    {
        $this->denied($this->user($r),'media.view');
        $pagination=Pagination::make((int)$this->editor->db->value('SELECT COUNT(*) FROM media_assets'),(int)$r->query('page',1),30);
        $rows=$this->editor->db->all('SELECT * FROM media_assets ORDER BY id DESC LIMIT '.$pagination['per_page'].' OFFSET '.$pagination['offset']);
        return $this->page($r,'media',compact('rows','pagination'));
    }
    public function uploadMedia(Request $r)
    {
        $u=$this->user($r);$this->denied($u,'media.edit');
        $r->validate(['image'=>'required|file|max:5120']);
        try {
            $upload=$r->file('image');if(!$upload||!$upload->isValid())throw new \RuntimeException('MEDIA_FILE');
            $image=$this->mediaStore->import($upload->getRealPath(),(int)$u['id'],null,$upload->getClientOriginalName());
            $this->accounts->audit((int)$u['id'],'media_uploaded','media_assets',$image['uid'],['bytes'=>$image['bytes']]);
        }catch(\Throwable $e){return $this->failure($e);}
        return back()->with('status','UID: '.$image['uid']);
    }
    public function statistics(Request $r)
    {
        $this->denied($this->user($r),'statistics.view');
        $pagination=Pagination::make((int)$this->accounts->db->value('SELECT COUNT(*) FROM analytics_totals'),(int)$r->query('page',1),50);
        $rows=$this->accounts->db->all('SELECT * FROM analytics_totals ORDER BY updated_at DESC,entity_type,entity_id LIMIT '.$pagination['per_page'].' OFFSET '.$pagination['offset']);
        return $this->page($r,'statistics',compact('rows','pagination'));
    }
    public function audit(Request $r)
    {
        $this->root($r);$pagination=Pagination::make((int)$this->accounts->db->value('SELECT COUNT(*) FROM admin_audit'),(int)$r->query('page',1),50);
        $rows=$this->accounts->db->all('SELECT a.*,u.login FROM admin_audit a LEFT JOIN admin_users u ON u.id=a.actor_id ORDER BY a.id DESC LIMIT '.$pagination['per_page'].' OFFSET '.$pagination['offset']);
        return $this->page($r,'audit',compact('rows','pagination'));
    }
}
