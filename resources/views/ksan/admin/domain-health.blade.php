<?php
use App\Ksan\{MarketplaceDomains,DomainUrls};
use App\Ksan\Admin\Accounts;
$health=$health??$editor->db->one('SELECT * FROM platform_endpoint_health WHERE endpoint_id=?',[$domain['id']]);
$routes=$health?\App\Ksan\Parser\ProbeRoutes::labels($health):[];
$reason=match($health['reason']??''){
    'proxy_pool_unavailable'=>'Не удалось подключиться к локальному пулу SOCKS5h; сайт не объявляется мёртвым', 'invalid_url'=>'Нужна HTTP/HTTPS-ссылка',
    'http_ok'=>'HTTP-страница отвечает', 'access_check'=>'Нужна авторизация / защитная проверка; публичная выдача скрыта',
    'timeout'=>'Истекло время ожидания','dns'=>'Не удалось разрешить домен','connect'=>'Нет соединения через настроенный маршрут',
    'tls'=>'Не удалось проверить сертификат HTTPS','foreign_redirect'=>'Переадресация за пределы этого домена запрещена',
    'redirect_limit','redirect_loop'=>'Зацикленная или слишком длинная переадресация','path_not_found'=>'Проверяемая страница вернула 404: проверьте адрес ссылки',
    'server_error'=>'Ошибка сервера маркетплейса','proxy_target'=>'SOCKS5h сообщил о недоступности целевого сайта','transport'=>'Ошибка соединения','http_error'=>'HTTP-страница недоступна',default=>'',
};
?>
<div class="domain-health">
<strong><?= e(MarketplaceDomains::statusText($health)) ?></strong>
<?php if(!empty($health['checked_at'])): ?><small title="<?= e(\App\Ksan\RelativeTime::exact($health['checked_at'])) ?>"><?= e(\App\Ksan\RelativeTime::checked($health['checked_at'])) ?></small><?php endif; ?>
<?php if(!empty($health['available_at'])): ?><small title="<?= e(\App\Ksan\RelativeTime::exact($health['available_at'])) ?>">Последний успех · <?= e(\App\Ksan\RelativeTime::checked($health['available_at'])) ?></small><?php endif; ?>
<?php if($health&&$health['checked_at']): ?><small>HTTP <?= e($health['http_code']??'—') ?> · <?= e($health['latency_ms']) ?> мс<?= $reason?' · '.e($reason):'' ?></small><?php endif; ?>
<?php if(!empty($health['unavailable_since'])): ?><small>Недоступна с: <?= e(gmdate('d.m.Y H:i:s',(int)$health['unavailable_since'])) ?> UTC</small><?php endif; ?>
<?php if(!empty($health['dead_at'])): ?><small>Мёртвая с: <?= e(gmdate('d.m.Y H:i:s',(int)$health['dead_at'])) ?> UTC</small><?php endif; ?>
<?php if(!empty($health['retry_after'])): ?><small>Следующая проверка не раньше: <?= e(gmdate('d.m.Y H:i:s',(int)$health['retry_after'])) ?> UTC</small><?php endif; ?>
<?php foreach($routes as $line): ?><small><?= e($line) ?></small><?php endforeach; ?>
<?php if(!$routes&&!empty($health['proxy_port'])): ?><small>Последний порт: <?= e($health['proxy_port']) ?> · Попыток маршрута: <?= e($health['probe_attempts']) ?></small><?php endif; ?>
<?php if(!empty($health['requested_at'])): ?><small>Перепроверка ожидает планировщик.</small><?php endif; ?>
<?php if(($button??false)&&Accounts::allowed($admin,'parser.edit')&&Accounts::allowed($admin,'platforms.edit')&&empty($domain['is_edit_locked'])): ?>
<form method="post" action="<?= e(route('ksan.admin.domains.check',['id'=>$domain['id']])) ?>"><input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><button type="submit">Проверить доступность</button></form>
<small>Планировщик проверит адрес напрямую и через прокси без входа в аккаунт. Для .onion используется только прокси. При HTTPS по IP сертификат не проверяется.</small>
<?php endif; ?>
</div>
