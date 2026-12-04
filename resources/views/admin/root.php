<?php /** @var array $root @var array $suggestions */ ?>
<div class="card">
  <h2>Edit root: <?= e($root['name']) ?></h2>
  <form method="post" action="<?= e($base) ?>/admin/?page=root&amp;id=<?= e($root['id']) ?>" class="form">
    <?= \App\Admin\Csrf::field() ?>
    <input type="hidden" name="action" value="update">
    <?php include __DIR__ . '/partials/root_form.php'; ?>
    <button class="btn btn-primary" type="submit"><?= e(__('common.save')) ?></button>
    <a class="btn" href="<?= e($base) ?>/admin/?page=roots"><?= e(__('common.cancel')) ?></a>
  </form>
</div>
