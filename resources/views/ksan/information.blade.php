<?php use App\Ksan\L; ?>
<section id="information-page" class="information-page" data-chat-home="<?= e(route('ksan.index')) ?>"><span class="eyebrow">KSAN / API</span><h1><?= e($title) ?></h1>
<p><?= e(L::t('Это действующие методы веб-интерфейса, а не открытый API без авторизации. Чужая история, административные настройки и ключи недоступны.')) ?></p><p><?= e(L::t('POST-запросам нужны сессия этого сайта и CSRF-токен. Токен и идентификатор диалога выдаёт главная страница. Лимиты запросов сохраняются.')) ?></p><div class="api-methods"><?php foreach($methods as $method): ?><section class="api-method"><h3><?= e($method['verb']) ?> <code><?= e($method['path']) ?></code></h3><p><?= e(L::t($method['description'])) ?></p></section><?php endforeach; ?></div><h2><?= e(L::t('Сообщение в чат')) ?></h2><pre>message: "<?= e(L::t('Покажи каталог')) ?>"
thread: "32 hex characters from your own session"
request_id: "32 unique hex characters"
_token: "CSRF token"
Accept: text/event-stream</pre><p><?= e(L::t('Поток содержит события status, result, error и done. result включает HTML хода, turn_id, locale и словарь ui. Это не OpenAI-совместимый API. При устаревшем диалоге сервер возвращает 409 THREAD_EXPIRED; новую отправку подтверждает пользователь.')) ?></p>

</section>
