<?php /** @var array $roots @var array $tests @var array $suggestions */ ?>
<div class="card">
  <h2>Root directories</h2>
  <p class="muted small">AI clients can only ever touch files inside these folders. Nothing outside them is reachable, including through symbolic links.</p>
  <?php if (!$roots): ?>
    <p class="muted">No roots defined yet.</p>
  <?php else: ?>
  <div class="table-wrap">
  <table class="table">
    <thead><tr><th>Name</th><th>Path</th><th>Permissions</th><th>Limits</th><th><?= e(__('roots.test')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($roots as $id => $r): $t = $tests[$id]; ?>
      <tr>
        <td><strong><?= e($r['name']) ?></strong><?= $r['enabled'] ? '' : ' <span class="badge">disabled</span>' ?><div class="muted small">id <?= e($id) ?></div></td>
        <td><code class="break"><?= e($r['path']) ?></code></td>
        <td class="small"><?= e(implode(', ', array_keys(array_filter($r['permissions'])))) ?: '<span class="muted">none</span>' ?><?= !empty($r['allow_executable_writes']) ? '<div><span class="badge badge-warn">exec files allowed</span></div>' : '' ?></td>
        <td class="small">upload: <?= $r['max_upload_bytes'] ? e(\App\Helpers\Fs::humanBytes($r['max_upload_bytes'])) : 'global' ?><br>read: <?= $r['max_read_bytes'] ? e(\App\Helpers\Fs::humanBytes($r['max_read_bytes'])) : 'global' ?></td>
        <td class="small">
          <span class="badge badge-<?= $t['exists'] && $t['readable'] ? ($t['writable'] ? 'ok' : 'warn') : 'error' ?>"><?= e($t['message']) ?></span>
          <div class="muted">read <?= $t['readable'] ? '&#10003;' : '&#10007;' ?> &middot; write <?= $t['writable'] ? '&#10003;' : '&#10007;' ?></div>
        </td>
        <td class="actions">
          <a class="btn btn-small" href="<?= e($base) ?>/admin/?page=root&amp;id=<?= e($id) ?>"><?= e(__('common.edit')) ?></a>
          <form method="post" action="<?= e($base) ?>/admin/?page=roots" data-confirm="Remove root &quot;<?= e($r['name']) ?>&quot;? Files are NOT deleted; tokens lose access to it.">
            <?= \App\Admin\Csrf::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($id) ?>">
            <button class="btn btn-small btn-danger"><?= e(__('common.delete')) ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<div class="card">
  <h2><?= e(__('roots.add')) ?></h2>
  <form method="post" action="<?= e($base) ?>/admin/?page=roots" class="form">
    <?= \App\Admin\Csrf::field() ?>
    <input type="hidden" name="action" value="create">
    <?php $root = null; include __DIR__ . '/partials/root_form.php'; ?>
    <button class="btn btn-primary" type="submit"><?= e(__('roots.add')) ?></button>
  </form>
  <p class="muted small">Addon and sub-domains usually live in <code>/home/USERNAME/DOMAIN</code> or <code>/home/USERNAME/public_html/DOMAIN</code>; check cPanel &gt; Domains for the exact document root and add each one separately.</p>
</div>
