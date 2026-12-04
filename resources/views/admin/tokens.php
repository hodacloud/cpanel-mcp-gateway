<?php
/** @var array $tokens @var array $roots @var ?array $newToken @var string $endpoint @var bool $allowUrlToken */
use App\Authentication\TokenManager;
use App\Authorization\Permission;
$fmt = static fn ($ts) => $ts ? gmdate('Y-m-d H:i', (int) $ts) . ' UTC' : __('common.never');
?>
<?php if ($newToken): ?>
<div class="card highlight">
  <h2>New token: <?= e($newToken['name']) ?></h2>
  <p><strong><?= e(__('tokens.shown_once')) ?></strong></p>
  <div class="copy-row"><code id="newtok" class="secret"><?= e($newToken['token']) ?></code> <button class="btn btn-small" data-copy="#newtok"><?= e(__('common.copy')) ?></button></div>
  <p class="muted small">Endpoint: <code><?= e($endpoint) ?></code> &middot; Header: <code>Authorization: Bearer &lt;token&gt;</code></p>
  <?php if ($allowUrlToken): ?>
    <p class="muted small">URL-token mode is enabled: clients without header support can use <code><?= e($endpoint) ?>/&lt;token&gt;</code></p>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
  <h2>Tokens</h2>
  <?php if (!$tokens): ?>
    <p class="muted">No tokens yet.</p>
  <?php else: ?>
  <div class="table-wrap">
  <table class="table">
    <thead><tr><th>Name</th><th>Prefix</th><th>Status</th><th>Permissions</th><th><?= e(__('tokens.expires')) ?></th><th><?= e(__('tokens.last_used')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tokens as $t): $status = TokenManager::status($t); ?>
      <tr>
        <td><strong><?= e($t['name']) ?></strong><div class="muted small">created <?= e($fmt($t['created_at'])) ?></div></td>
        <td><code><?= e($t['prefix']) ?>&hellip;</code></td>
        <td><span class="badge badge-<?= $status === 'active' ? 'ok' : 'error' ?>"><?= e($status) ?></span></td>
        <td class="small">
          <?php foreach ((array) $t['roots'] as $rid => $perms): ?>
            <div><?= e($roots[$rid]['name'] ?? '(deleted root)') ?>: <?= e(implode(', ', $perms)) ?></div>
          <?php endforeach; ?>
          <?php if (!$t['roots']): ?><span class="muted">no roots</span><?php endif; ?>
          <?php if (!empty($t['terminal'])): ?><div><span class="badge">terminal</span></div><?php endif; ?>
          <div class="muted">rate: <?= (int) $t['rate_limit'] ?: 'default' ?>/min</div>
        </td>
        <td class="small"><?= e($t['expires_at'] ? $fmt($t['expires_at']) : __('common.never')) ?></td>
        <td class="small"><?= e($fmt($t['last_used_at'])) ?><div class="muted"><?= e($t['last_ip'] ?? '') ?> &middot; <?= (int) $t['use_count'] ?> req</div></td>
        <td class="actions">
          <a class="btn btn-small" href="<?= e($base) ?>/admin/?page=token&amp;id=<?= e($t['id']) ?>"><?= e(__('common.edit')) ?></a>
          <?php if ($status === 'active'): ?>
          <form method="post" action="<?= e($base) ?>/admin/?page=tokens" data-confirm="Revoke this token? Clients using it stop working immediately.">
            <?= \App\Admin\Csrf::field() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= e($t['id']) ?>">
            <button class="btn btn-small btn-warn"><?= e(__('tokens.revoke')) ?></button>
          </form>
          <?php endif; ?>
          <form method="post" action="<?= e($base) ?>/admin/?page=tokens" data-confirm="Delete this token permanently?">
            <?= \App\Admin\Csrf::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($t['id']) ?>">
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
  <h2><?= e(__('tokens.create')) ?></h2>
  <?php if (!$roots): ?><div class="alert alert-info">Add a root directory first, otherwise the token cannot access any files.</div><?php endif; ?>
  <form method="post" action="<?= e($base) ?>/admin/?page=tokens" class="form">
    <?= \App\Admin\Csrf::field() ?>
    <input type="hidden" name="action" value="create">
    <div class="grid two">
      <label><?= e(__('tokens.name')) ?><input name="name" required maxlength="80" placeholder="e.g. Claude Code laptop"></label>
      <label><?= e(__('tokens.expires')) ?> <span class="muted">(optional)</span><input type="date" name="expires_at"></label>
      <label><?= e(__('tokens.rate')) ?><input type="number" name="rate_limit" min="0" max="100000" value="0"></label>
      <div class="checks">
        <label class="check"><input type="checkbox" name="terminal" value="1"> <?= e(__('tokens.terminal')) ?></label>
        <label class="check"><input type="checkbox" name="system_info" value="1" checked> <?= e(__('tokens.system_info')) ?></label>
      </div>
    </div>
    <?php include __DIR__ . '/partials/grant_matrix.php'; ?>
    <button class="btn btn-primary" type="submit"><?= e(__('tokens.create')) ?></button>
  </form>
</div>
