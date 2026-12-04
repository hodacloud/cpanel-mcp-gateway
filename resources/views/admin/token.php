<?php /** @var array $token @var array $roots */ ?>
<div class="card">
  <h2>Edit token: <?= e($token['name']) ?></h2>
  <p class="muted small">Prefix <code><?= e($token['prefix']) ?>&hellip;</code> &middot; status <?= e(\App\Authentication\TokenManager::status($token)) ?>. The token value itself cannot be shown again; create a new token if it was lost.</p>
  <form method="post" action="<?= e($base) ?>/admin/?page=token&amp;id=<?= e($token['id']) ?>" class="form">
    <?= \App\Admin\Csrf::field() ?>
    <input type="hidden" name="action" value="update">
    <div class="grid two">
      <label><?= e(__('tokens.name')) ?><input name="name" required maxlength="80" value="<?= e($token['name']) ?>"></label>
      <label><?= e(__('tokens.expires')) ?> <span class="muted">(empty = never)</span><input type="date" name="expires_at" value="<?= $token['expires_at'] ? e(gmdate('Y-m-d', (int) $token['expires_at'])) : '' ?>"></label>
      <label><?= e(__('tokens.rate')) ?><input type="number" name="rate_limit" min="0" max="100000" value="<?= (int) $token['rate_limit'] ?>"></label>
      <div class="checks">
        <label class="check"><input type="checkbox" name="terminal" value="1" <?= !empty($token['terminal']) ? 'checked' : '' ?>> <?= e(__('tokens.terminal')) ?></label>
        <label class="check"><input type="checkbox" name="system_info" value="1" <?= !array_key_exists('system_info', $token) || !empty($token['system_info']) ? 'checked' : '' ?>> <?= e(__('tokens.system_info')) ?></label>
      </div>
    </div>
    <?php include __DIR__ . '/partials/grant_matrix.php'; ?>
    <button class="btn btn-primary" type="submit"><?= e(__('common.save')) ?></button>
    <a class="btn" href="<?= e($base) ?>/admin/?page=tokens"><?= e(__('common.cancel')) ?></a>
  </form>
</div>
