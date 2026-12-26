<?php use App\Ksan\Admin\SystemSettingsSchema; ?>
<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>'Настройки проекта'])->render() ?>
<?= view('ksan::admin.related',compact('admin','navigation')+['topics'=>'operations backups'])->render() ?>

<h1>Настройки проекта <small data-help="Настройки проекта">Значение из панели имеет приоритет над настройкой на сервере. Уже открытый браузер продолжит работу с прежними параметрами. Чтобы применить изменения, перейдите к подтверждению внизу страницы.</small></h1>
<p class="notice safety-note">Резервные копии содержат ключи и адреса прокси. Не передавайте архив посторонним. <small data-help="Защита настроек">Ключи и прокси доступны главному администратору и хранятся открыто в приватном файле JSON с правами 0600. Пустое поле не удалит ключ. Для удаления выберите «Очистить значение».</small></p>
<div class="setting-tools" hidden>
<label class="tool-search"><span class="sr-only">Найти настройку</span><?= view('ksan::admin.icon',['name'=>'search'])->render() ?><input type="search" data-find-setting placeholder="Найти настройку"></label>
<label class="check"><input type="checkbox" data-show-changes> Только изменения</label>
<button type="button" data-show-all>Показать всё</button>
<a class="primary" href="#approve">К сохранению ↓</a>
<span role="status" data-change-count></span>
</div>
<?php $short=['rates'=>'Валюты и курсы','media'=>'Изображения','search'=>'Поиск и Векса','ai'=>'Подключение ИИ','parser'=>'Сканеры','links'=>'Проверка ссылок','captcha'=>'Распознавание капчи','statistics'=>'Статистика','limits'=>'Нагрузка и кеш','admin'=>'Безопасность','backup'=>'Резервные копии','admin_ai'=>'Помощник админа','support'=>'Обращения']; ?>
<div class="settings-layout">
<nav class="child-tabs setting-tabs" aria-label="Группы настроек">
<?php foreach($settings['groups'] as $group=>$caption): ?><a href="#settings-<?= e($group) ?>"><?= e($short[$group]??$caption) ?></a><?php endforeach; ?>
</nav>
<form method="post" action="<?= e(route('ksan.admin.settings.save')) ?>" class="system-settings-form" autocomplete="off" data-system-settings>
<input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="revision" value="<?= e($settings['revision']) ?>">
<?php foreach($settings['groups'] as $group=>$caption): ?><section class="panel" data-settings-group id="settings-<?= e($group) ?>"><h2><?= e($caption) ?> <small data-help="Как изменить настройку">Введите новое значение, и панель выберет «Сохранить значение». «Не менять» оставит прежний параметр. «Вернуть настройку сервера» отменит значение из панели. Для ключей действие «Очистить значение» удалит сохранённый ключ.</small></h2><div class="settings-grid">
<?php foreach($settings['fields'] as $id=>$f): if($f['group']!==$group)continue; ?>
<?php $help=match($id){
    'KSAN_RATES_ENABLED'=>'Если включено, Векса может назвать курс без запроса к ИИ. Система обновляет данные каждые 10 минут. Основной источник — Coinbase, запасные — ExchangeRate-API и Kraken.',
    'KSAN_RATES_DEFAULT_QUOTE'=>'В этой валюте Векса покажет результат, если посетитель не назвал валюту сам. Например, для запроса «Сколько стоит доллар?» можно выбрать российский рубль.',
    'KSAN_RATES_TIMEOUT'=>'Сколько секунд ждать ответа от источника курсов. Если он не ответит вовремя, сохранится последний успешный курс.',
    'KSAN_RATES_PROXY'=>'Оставьте поле пустым для прямого подключения. Если нужен прокси, укажите адрес в формате socks5h://host:port.',
    default=>$f['help'],
}; ?>
<div class="setting-field <?= $f['type']==='json'?'setting-wide':'' ?>" data-setting>
<div class="setting-caption"><label for="value-<?= e($id) ?>"><?= e($f['label']) ?></label>
<small data-help="<?= e($f['label']) ?>"><?= e($help) ?><?php if(in_array($f['type'],['int','decimal'],true)): ?> Допустимо от <?= e($f['min']) ?> до <?= e($f['max']) ?>.<?php endif; ?></small></div>
<div class="field-value">
<?php if($f['type']==='bool'||$f['type']==='enum'): $options=$f['type']==='bool'?['0'=>'Нет','1'=>'Да']:$f['choices']; ?><select id="value-<?= e($id) ?>" name="settings[<?= e($id) ?>][value]" data-setting-value><?php foreach($options as $v=>$text): ?><option value="<?= e($v) ?>" <?= (string)(is_bool($f['value'])?(int)$f['value']:$f['value'])===(string)$v?'selected':'' ?>><?= e($text) ?></option><?php endforeach; ?></select>
<?php elseif($f['type']==='json'): ?><textarea rows="9" maxlength="24000" id="value-<?= e($id) ?>" name="settings[<?= e($id) ?>][value]" data-setting-value spellcheck="false"><?= e(json_encode(json_decode($f['value'],true),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)) ?></textarea><?php else: ?><input id="value-<?= e($id) ?>" name="settings[<?= e($id) ?>][value]" data-setting-value type="<?= in_array($f['type'],['int','decimal'],true)?'number':($f['secret']?'password':'text') ?>" value="<?= e($f['value']) ?>" autocomplete="off" spellcheck="false" maxlength="4096" <?= in_array($f['type'],['int','decimal'],true)?'min="'.e($f['min']).'" max="'.e($f['max']).'" step="'.($f['type']==='decimal'?'0.01':'1').'"':'' ?> placeholder="<?= $f['secret']?($f['configured']?'Значение задано — введите для замены':'Значение не задано'):'' ?>">
<?php endif; ?>
</div><div class="setting-meta"><span class="source-badge"><?= $f['overridden']?'Из панели':'С сервера' ?></span><?php if($f['secret']): ?><span><?= $f['configured']?'Секрет задан':'Не задан' ?></span><?php endif; ?></div>
<label class="setting-action"><span>Действие</span><select name="settings[<?= e($id) ?>][action]" data-setting-action><option value="keep">Не менять</option><option value="set">Сохранить значение</option><option value="reset">Вернуть настройку сервера</option><?php if($f['secret']): ?><option value="clear">Очистить значение</option><?php endif; ?></select></label><details class="technical-name"><summary>Техническое имя</summary><code><?= e($id) ?></code></details>
</div><?php endforeach; ?></div></section><?php endforeach; ?>
<section class="panel" id="approve"><h2>Подтверждение изменений <small data-help="Подтверждение изменений">Будут применены выбранные действия из всех групп, включая скрытые фильтром. Проверьте список с помощью переключателя «Только изменения».</small></h2><?= view('ksan::admin.confirm-sensitive',['mfaEnabled'=>$mfaEnabled??false])->render() ?><button class="primary" type="submit">Сохранить настройки</button><p class="muted">Меняются только поля с выбранным действием. Чтобы использовать новый ключ после прежней ошибки API, снимите паузу на странице «Обзор».</p></section></form></div>
<details class="panel"><summary>Параметры, которые меняются только на сервере</summary><p>APP_KEY, APP_ENV, APP_DEBUG, APP_URL, основные подключения БД, SESSION_*, CACHE_STORE, пути баз и файлов KSAN_*, KSAN_PREFIX, KSAN_ADMIN_PATH, начальный пароль администратора, пути Chrome/ChromeDriver, параметры песочницы и подключения очереди. Они влияют на запуск приложения, безопасность, миграцию данных или маршруты. Изменять их через работающую панель небезопасно.</p><p>Веб-панель не редактирует произвольные строки .env. Указанные выше прикладные параметры сохраняются отдельно; исходный .env остаётся резервным источником значений.</p></details>
<?= view('ksan::admin.footer')->render() ?>
