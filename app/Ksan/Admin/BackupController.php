<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use App\Ksan\Backup\Manager;
final class BackupController extends Controller
{
    public function __construct(private Accounts $accounts,private RootAction $guard,private TwoFactor $mfa,private Manager $backups) {}
    public function index(Request $r)
    {
        $admin=$this->guard->actor($r);$slice=Pagination::slice($this->backups->all(),(int)$r->query('page',1),20);return response()->view('ksan::admin.backups',['admin'=>$admin,'navigation'=>Registry::forUser($admin),'backups'=>$slice['rows'],'pagination'=>$slice['pagination'],'heartbeat'=>$this->backups->heartbeat(),'mfaEnabled'=>$this->mfa->enabled((int)$admin['id']),'uploadMb'=>(int)config('ksan.backup.upload_mb',2048)]);
    }
    private function password(Request $r,bool $confirm): string
    {
        $value=$r->input('archive_password');if(!is_string($value))throw new \RuntimeException('BACKUP_PASSWORD_LENGTH');
        \App\Ksan\Backup\EncryptedArchive::password($value);
        if($confirm&&(!is_string($r->input('archive_password_confirmation'))||!hash_equals($value,$r->input('archive_password_confirmation'))))throw new \RuntimeException('BACKUP_PASSWORD_CONFIRM');
        return $value;
    }
    private function error(\Throwable $e)
    {
        $code=$e->getMessage();$message=match($code){
            'BACKUP_PASSWORD_LENGTH'=>'Пароль архива должен содержать от 12 до 128 символов.',
            'BACKUP_PASSWORD_CONFIRM'=>'Пароли архива не совпадают.',
            'BACKUP_QUEUE_FULL'=>'Уже есть три незавершённых задания. Дождитесь их окончания или отмените ожидающее.',
            'BACKUP_NOT_READY'=>'Копия ещё не готова. Обновите список позднее.',
            'BACKUP_WORKER_BUSY'=>'Копия сейчас создаётся. Удаление работающей задачи запрещено.',
            'BACKUP_UPLOAD_LIMIT'=>'Архив больше допустимого размера. Проверьте настройку лимита загрузки.',
            'BACKUP_CHECKSUM'=>'Контрольная сумма архива изменилась. Скачивание остановлено.',
            default=>str_starts_with($code,'BACKUP_')?'Операция с архивом не выполнена ('.$code.'). Проверьте формат, свободное место и права приватной папки.':RootAction::error($e),
        };
        return back()->withErrors(['backup'=>$message]);
    }
    public function create(Request $r)
    {
        $this->guard->actor($r); // Не превращать запрет доступа в ошибку формы.
        try{$actor=$this->guard->confirm($r);$job=$this->backups->queue((int)$actor['id'],$this->password($r,true));$this->accounts->audit((int)$actor['id'],'backup_queued',null,$job['id']);}
        catch(\Throwable $e){return $this->error($e);}
        return redirect()->route('ksan.admin.backups')->with('status','Задание добавлено. Его выполнит серверный планировщик или команда ksan:backups:work. Архив появится в этом списке.');
    }
    public function upload(Request $r)
    {
        $this->guard->actor($r); // Не превращать запрет доступа в ошибку формы.
        try{
            $actor=$this->guard->confirm($r);$file=$r->file('backup');if(!$file||!$file->isValid())throw new \RuntimeException('BACKUP_UPLOAD_LIMIT');
            $job=$this->backups->queueImport($file->getRealPath(),(int)$actor['id'],$this->password($r,false));$this->accounts->audit((int)$actor['id'],'backup_uploaded',null,$job['id']);
        }catch(\Throwable $e){return $this->error($e);}
        return redirect()->route('ksan.admin.backups')->with('status','Архив загружен и ожидает проверки структуры и контрольных сумм. Работающий сайт не изменён.');
    }
    public function download(Request $r,string $id)
    {
        $this->guard->actor($r); // Не превращать запрет доступа в ошибку формы.
        try{$actor=$this->guard->confirm($r);$path=$this->backups->download($id);$this->accounts->audit((int)$actor['id'],'backup_downloaded',null,$id);}
        catch(\Throwable $e){return $this->error($e);}
        return response()->download($path,'ksan-backup-'.$id.'.ksan',['Content-Type'=>'application/octet-stream','Cache-Control'=>'private, no-store']);
    }
    public function delete(Request $r,string $id)
    {
        $this->guard->actor($r); // Не превращать запрет доступа в ошибку формы.
        try{$actor=$this->guard->confirm($r);if($r->input('confirm')!=='DELETE')throw new \RuntimeException('BACKUP_CONFIRM');$this->backups->delete($id);$this->accounts->audit((int)$actor['id'],'backup_deleted',null,$id);}
        catch(\Throwable $e){return $this->error($e);}
        return redirect()->route('ksan.admin.backups')->with('status','Архив или ожидающее задание удалены.');
    }
}
