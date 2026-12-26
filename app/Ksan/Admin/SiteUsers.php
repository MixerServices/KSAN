<?php
declare(strict_types=1);
namespace App\Ksan\Admin;

/** Пользователи основного Laravel, не административные аккаунты Ksan. Модель задаёт только конфигурация. */
final class SiteUsers
{
    private static function model(): ?object
    {
        if(!function_exists('config'))return null;
        $class=config('auth.providers.users.model');
        if(!is_string($class)||!is_subclass_of($class,\Illuminate\Database\Eloquent\Model::class))return null;
        return new $class;
    }
    public static function options(array $actor,string $q='',array $selected=[],int $page=1): array
    {
        Accounts::require($actor,'advertising.edit');
        $model=self::model();if(!$model)return ['items'=>[],'more'=>false];
        // Выбираем только публичное имя и ключ, никогда пароль/email/весь профиль.
        $column=(string)config('ksan.admin.user_label_column','name');
        if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$column))return ['items'=>[],'more'=>false];
        $key=$model->getKeyName();$query=$model->newQuery();
        if(trim($q)!=='')$query->where($column,'like','%'.mb_substr(trim($q),0,100).'%');
        try {
            $rows=$query->select([$key,$column])->orderBy($column)->orderBy($key)->skip((max(1,min($page,10000))-1)*30)->take(31)->get();
            $more=$rows->count()>30;$rows=$rows->take(30);
            if($selected&&trim($q)==='')$rows=$rows->merge($model->newQuery()->select([$key,$column])->whereKey(array_slice($selected,0,100))->get())->unique($key);
            return ['items'=>$rows->map(fn($row)=>['value'=>(string)$row->getKey(),'label'=>(string)$row->getAttribute($column)])->values()->all(),'more'=>$more];
        }catch(\Throwable){return ['items'=>[],'more'=>false];}
    }
    public static function exists(mixed $id): bool
    {
        $model=self::model();if(!$model||!is_scalar($id))return false;
        try{return $model->newQuery()->whereKey($id)->exists();}catch(\Throwable){return false;}
    }
}
