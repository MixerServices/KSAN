<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>\App\Ksan\L::t('Статистика карточек')])->render() ?>
<?= view('ksan::admin.related',compact('admin','navigation')+['topics'=>'promotion_rules support'])->render() ?>

<h1><?= e(\App\Ksan\L::t('Статистика карточек')) ?> <small data-help="Статистика карточек">Просмотр фиксируется при открытии карточки. Переход учитывается отдельно, когда посетитель нажимает ссылку. Один человек в разных браузерах может учитываться несколько раз.</small></h1><p><?= e(\App\Ksan\L::t('За весь период. Повторные просмотры одной карточки в одном браузере учитываются один раз. Товар учитывается как общая модель, без разделения фасовок. Один IP не объединяет посетителей. Это не статистика покупок и не гарантированный подсчёт людей.')) ?></p>
<div class="table-scroll"><table><thead><tr><th><?= e(\App\Ksan\L::t('Тип')) ?></th><th>ID</th><th><?= e(\App\Ksan\L::t('Просмотры')) ?></th><th><?= e(\App\Ksan\L::t('Переходы')) ?></th></tr></thead><tbody><?php if(!$rows): ?><tr><td colspan="4">Пока нет данных о просмотрах и переходах.</td></tr><?php endif; ?><?php foreach($rows as $row): ?><tr><td><?= e($row['entity_type']) ?></td><td><?= e($row['entity_id']) ?></td><td><?= e($row['unique_views']) ?></td><td><?= e($row['unique_clicks']) ?></td></tr><?php endforeach; ?></tbody></table></div>

<?= view('ksan::admin.pagination',['pagination'=>$pagination??\App\Ksan\Admin\Pagination::make(count($rows)),'routeName'=>'ksan.admin.statistics'])->render() ?>
<?= view('ksan::admin.footer')->render() ?>
