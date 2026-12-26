<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>'Монитор браузеров'])->render() ?>
<?= view('ksan::admin.related',compact('admin','navigation')+['topics'=>'scanners parser_sync_runs'])->render() ?>

<div class="eyebrow">ПАРСЕРЫ</div>
<h1>Монитор браузеров</h1>
<p class="muted">Состояние последних браузерных запусков из базы парсера. Здесь видны этап, авторизация, целевой домен, режим окна, PID и время последнего heartbeat. Содержимое страниц, cookies, пароли и полный URL с параметрами не отображаются.</p>
<p><a class="button" href="<?= e(route('ksan.admin.browsers')) ?>">Обновить</a> <span class="muted">Автообновление каждые 10 секунд.</span></p>
<?php if($error): ?><div class="notice"><?= e($error) ?></div><?php endif; ?>
<div class="panel"><div class="table-wrap"><table><thead><tr><th>Запуск</th><th>Площадка / профиль</th><th>Этап</th><th>Состояние</th><th>Домен</th><th>Окно</th><th>Процесс</th><th>Последняя активность</th></tr></thead><tbody>
<?php foreach($runs as $run): ?>
<tr>
<td><code><?= e($run['id_short']) ?></code><div class="muted"><?= e(date('d.m.Y H:i:s',(int)$run['started_at'])) ?></div></td>
<td><?= e($run['marketplace']) ?><div class="muted"><?= e($run['profile']) ?> · <?= e($run['step']) ?></div></td>
<td><?= e($run['stage']??'—') ?><div class="muted"><?= e($run['authentication']??'unknown') ?></div></td>
<td><?= e($run['status']) ?><?php if(!empty($run['error_code'])): ?><div class="muted"><?= e($run['error_code']) ?></div><?php endif; ?><?php if(!empty($run['stale'])): ?><div class="danger">Нет heartbeat более 45 секунд</div><?php endif; ?></td>
<td><?= e($run['target_origin']) ?></td>
<td><?= !empty($run['headless'])?'Скрытый':'Видимый' ?></td>
<td>PID <?= e($run['pid']) ?><div class="muted"><?= $run['process_alive']===true?'Процесс найден':($run['process_alive']===false?'Процесс не найден':'Не проверен') ?></div></td>
<td><?= !empty($run['heartbeat_at'])?e(date('d.m.Y H:i:s',(int)$run['heartbeat_at'])):'—' ?></td>
</tr>
<?php endforeach; ?>
<?php if(!$runs): ?><tr><td colspan="8">Запусков пока нет.</td></tr><?php endif; ?>
</tbody></table></div></div>
<div class="panel"><h2>Последние события браузеров</h2><p class="muted">Без полного URL, HTML, cookies, паролей и значений полей. Обновляется вместе со статусом запусков.</p><div class="table-wrap"><table><thead><tr><th>Время UTC</th><th>Событие</th><th>Безопасные параметры</th></tr></thead><tbody>
<?php foreach(array_reverse($events) as $event): ?><tr><td><?= e($event['time']) ?></td><td><code><?= e($event['event']) ?></code></td><td><code><?= e(json_encode($event['data']??[],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?></code></td></tr><?php endforeach; ?>
<?php if(!$events): ?><tr><td colspan="3">Событий пока нет. Для очереди включите parser workers; для ручного запуска используйте ksan-browser.</td></tr><?php endif; ?>
</tbody></table></div></div>
<script>setTimeout(()=>location.reload(),10000);</script>
<?= view('ksan::admin.footer')->render() ?>
