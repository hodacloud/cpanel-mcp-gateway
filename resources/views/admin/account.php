<?php /** @var array $admin */ ?>
<div class="card narrow">
  <h2>Administrator</h2>
  <dl class="kv">
    <dt>Username</dt><dd><?= e($admin['username'] ?? '') ?></dd>
    <dt>Last login</dt><dd><?= !empty($admin['last_login_at']) ? e(gmdate('Y-m-d H:i', (int) $admin['last_login_at']) . ' UTC from ' . ($admin['last_login_ip'] ?? '?')) : '-' ?></dd>
    <dt>Password changed</dt><dd><?= !empty($admin['password_changed_at']) ? e(gmdate('Y-m-d H:i', (int) $admin['password_changed_at']) . ' UTC') : '-' ?></dd>
  </dl>
</div>
<div class="card narrow">
  <h2>Change password</h2>
  <form method="post" action="<?= e($base) ?>/admin/?page=account" class="form">
    <?= \App\Admin\Csrf::field() ?>
    <input type="hidden" name="action" value="password">
    <label>Current password<input type="password" name="current" required autocomplete="current-password"></label>
    <label>New password <span class="muted">(min. 12 characters)</span><input type="password" name="new" required minlength="12" autocomplete="new-password"></label>
    <label>Confirm new password<input type="password" name="confirm" required minlength="12" autocomplete="new-password"></label>
    <button class="btn btn-primary" type="submit">Change password</button>
  </form>
  <p class="muted small">Forgot the password later? In cPanel File Manager create an empty file named <code>RESET_ADMIN</code> in <code>storage/data/</code>; the login page then offers a password reset once and deletes that file (see TROUBLESHOOTING.md).</p>
</div>
