<?php
use App\Ksan\Admin\Accounts;
if(Accounts::allowed($admin,'parser.edit')&&Accounts::allowed($admin,'platforms.edit')&&Accounts::allowed($admin,'sellers.edit')):
$filter=$table==='seller_cards'?'c.id=?':'c.seller_id=?';
$stores=$editor->db->all("SELECT c.id,c.external_id,c.platform_id,c.name,p.name AS platform_name FROM seller_cards c JOIN sellers s ON s.id=c.seller_id JOIN platforms p ON p.id=c.platform_id JOIN parser_platform_settings ps ON ps.platform_id=p.id WHERE ".$filter." AND c.is_edit_locked=0 AND s.is_edit_locked=0 AND p.is_edit_locked=0 AND ps.enabled=1 AND ps.module='bumerang' AND c.external_id<>'' AND c.external_id NOT GLOB '*[^0-9]*' ORDER BY p.name,c.id",[$row['id']]);
if($stores): ?>
<section class="sync-controls" aria-label="Обновление товаров магазина"><header class="sync-heading"><div><h2>Товары и наличие <small data-help="Обновление магазина">Кнопка запускает обновление для выбранного магазина. Если у продавца несколько витрин, у каждой свой запуск.</small></h2><p>Обход выбранной витрины. Скрытые записи сохраняются; сбой не стирает последнее наличие.</p></div></header>
<?php foreach($stores as $store): ?><form class="sync-actions" data-submit-once method="post" action="<?= e(route('ksan.admin.parser.sync',['platform'=>$store['platform_id']])) ?>">
<input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="products"><input type="hidden" name="store" value="<?= e($store['external_id']) ?>">
<strong><?= e($store['platform_name']) ?> · <?= e($store['name']) ?> <small>#<?= e($store['external_id']) ?></small></strong>
<label class="sync-worker-select">Потоков <select name="workers" aria-label="Количество потоков"><?php for($i=1;$i<=5;$i++): ?><option<?= $i===5?' selected':'' ?>><?= $i ?></option><?php endfor; ?></select></label><button class="primary" type="submit">Пересканировать товары</button>
</form><details class="command-guide"><summary>Команда Artisan <span class="admin-disclosure-arrow" aria-hidden="true">⌄</span></summary><div class="command-guide-body"><div class="command-line"><code>php artisan ksan:parser:sync <?= (int)$store['platform_id'] ?> --products --store=<?= e($store['external_id']) ?> --workers=5</code><button type="button" data-copy-command>Копировать</button></div><p class="muted">Для видимого браузера замените --workers=5 на --inline --headed --log. Нужен графический сеанс. При работающем общем обходе используется текущая очередь без дубликатов.</p></div></details>
<?php endforeach; ?></section>
<?php endif;endif; ?>
