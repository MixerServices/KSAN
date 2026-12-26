<?php foreach($items as $item): $active=\App\Ksan\Admin\Navigation::active($item,$current); ?>
<?php if(isset($item['items'])): ?><details class="nav-branch" open><summary><?= e(\App\Ksan\L::t($item['label'])) ?></summary><div class="nav-children">
<?= view('ksan::admin.nav-items',['items'=>$item['items'],'current'=>$current])->render() ?>
</div></details>
<?php else: ?><a class="nav-link" href="<?= e(route($item['route'],$item['parameters'])) ?>" <?= $active?'aria-current="page"':'' ?><?= !empty($item['hint'])?' title="'.e(\App\Ksan\L::t($item['hint'])).'"':'' ?>><?= e(\App\Ksan\L::t($item['label'])) ?></a><?php endif; ?>
<?php endforeach; ?>
