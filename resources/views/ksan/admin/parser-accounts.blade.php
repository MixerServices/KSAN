<?php
use App\Ksan\Admin\Accounts;
$can=$editable&&Accounts::allowed($admin,'parser.edit');
$list=$parserView['accounts'];$enabled=count(array_filter($list,fn($a)=>!empty($a['enabled'])));
$authenticated=count(array_filter($list,fn($a)=>!empty($a['enabled'])&&$a['authentication']==='authenticated'));
$authLabels=['unknown'=>'Вход не проверен','authenticated'=>'Вход подтверждён','rejected'=>'Вход отклонён','manual_required'=>'Нужна проверка'];
?>
<details class="parser-account-list" id="parser-accounts">
<summary class="account-list-summary"><span class="account-list-title">Аккаунты парсера</span><span class="account-summary-stats"><span>Всего <b><?= count($list) ?></b></span><span>Включены <b><?= $enabled ?></b></span><span>С подтверждённым входом <b><?= $authenticated ?></b></span></span><span class="admin-disclosure-arrow" aria-hidden="true">⌄</span></summary>
<div class="account-list-body">
<p class="muted">Один аккаунт — один профиль браузера. Аккаунты и пароли добавляются в настройках сканера. Статистика ниже — по сохранённым запускам, а не по числу страниц.</p>
<?php if(!$list): ?><p>Аккаунты ещё не добавлены.</p><?php endif; ?>
<?php foreach($list as $account):$stats=$account['statistics']??null;$accountCan=$can&&empty($account['is_edit_locked']); ?>
<details class="parser-account">
<summary><span class="parser-account-name"><strong><?= e($account['login']) ?></strong><small>#<?= (int)$account['id'] ?> · <?= !empty($account['enabled'])?'Включён':'Отключён' ?> · <?= e($authLabels[$account['authentication']]??'Вход не проверен') ?></small></span><span class="parser-account-metrics"><span>Запусков <b><?= $stats===null?'—':e($stats['runs']) ?></b></span><span>Успешно <b><?= $stats===null?'—':e($stats['succeeded']) ?></b></span><span>Ошибок <b><?= $stats===null?'—':e($stats['failed']) ?></b></span></span><span class="admin-disclosure-arrow" aria-hidden="true">⌄</span></summary>
<div class="parser-account-body">
<dl class="compact-facts"><dt>Проверка входа</dt><dd><?= !empty($account['last_auth_at'])?e(gmdate('d.m.Y H:i',(int)$account['last_auth_at']).' UTC'):'Ещё не выполнялась' ?></dd><dt>Последний запуск</dt><dd><?= !empty($stats['last_started_at'])?e(gmdate('d.m.Y H:i',(int)$stats['last_started_at']).' UTC'):($stats===null?'Статистика недоступна':'Запусков пока нет') ?></dd><dt>Последняя ошибка входа</dt><dd><?= e(($account['last_error_code']??null)?:'Нет') ?></dd></dl>
<p class="muted">Очистка удаляет cookies и кэш, но сохраняет пароль. Работающий профиль изменить нельзя.</p>
<div class="command-line"><code>php artisan ksan:parser:run <?= (int)$row['id'] ?> login --account=<?= (int)$account['id'] ?> --strict-account</code><button type="button" data-copy-command>Копировать</button></div>
<?php if($accountCan): ?><form class="account-actions" method="post" action="<?= e(route('ksan.admin.parser.account',['platform'=>$row['id'],'account'=>$account['id']])) ?>">
<input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="_parser_etag" value="<?= e($parserView['etag']) ?>">
<button type="submit" name="action" value="clear" data-confirm="Очистить cookies и кэш этого аккаунта?">Очистить профиль</button>
<button type="submit" name="action" value="<?= $account['enabled']?'disable':'enable' ?>" <?= $account['enabled']?'':'data-confirm="Включить аккаунт после проверки его доступности на площадке?"' ?>><?= $account['enabled']?'Отключить':'Включить' ?></button>
<button type="submit" class="danger" name="action" value="delete" data-confirm="Удалить аккаунт и его профиль? Это действие нельзя отменить.">Удалить</button>
</form><?php elseif(!empty($account['is_edit_locked'])): ?><p class="muted">Аккаунт защищён от изменений.</p><?php endif; ?>
</div></details><?php endforeach; ?>
</div></details>
