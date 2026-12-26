<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>'Сканеры страниц'])->render() ?>
<?= view('ksan::admin.related',compact('admin','navigation')+['topics'=>'parser_sync_runs parser_sync_tasks'])->render() ?>

<div class="eyebrow">ПРОЕКТ</div><h1>Сканеры страниц</h1><p class="muted">Выберите маркетплейс, чтобы настроить вход, аккаунты и проверки страниц. Загрузка идёт в фоне. Если задание долго не начинается, попросите администратора проверить очередь.</p>
<div class="toolbar scanner-toolbar">
<?php if($admin['is_root']): ?><a class="primary" href="<?= e(route('ksan.admin.settings')) ?>#settings-parser">Общие настройки сканеров</a><?php endif; ?>
<a class="button" href="<?= e(route('ksan.admin.browsers')) ?>">Монитор браузеров</a>
</div>
<?php if(!$scanners): ?><p class="panel">Сначала добавьте маркетплейс.</p><?php endif; ?>
<?php foreach($scanners as $scanner): ?>
<article class="panel scanner-card">
    <div class="toolbar">
        <div>
            <h2><?= e($scanner['name']) ?></h2>
            <div class="scanner-summary">
                <span>Сбор страниц <b><?= $scanner['enabled']?'включён':'выключен' ?></b></span>
                <span>Активных аккаунтов <b><?= e($scanner['accounts']) ?></b></span>
            </div>
        </div>
        <a href="<?= e(route('ksan.admin.edit',['table'=>'platforms','key'=>$editor->key('platforms',['id'=>$scanner['id']])])) ?>#parser-sync">Настройки площадки <?= view('ksan::admin.icon',['name'=>'arrow'])->render() ?></a>
    </div>
    <?= view('ksan::admin.sync-controls',['admin'=>$admin,'platformId'=>$scanner['id'],'compact'=>true,'editable'=>empty($scanner['is_edit_locked'])])->render() ?>
</article>
<?php endforeach; ?>
<?= view('ksan::admin.pagination',['pagination'=>$pagination??\App\Ksan\Admin\Pagination::make(count($scanners)),'routeName'=>'ksan.admin.scanners'])->render() ?>
<?= view('ksan::admin.footer')->render() ?>
