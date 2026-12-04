<?php /** @var array $s @var array $capability @var array $missing @var array $disabled @var array $commands @var ?string $phpBinary */ ?>
<?php if ($missing): ?>
  <div class="alert alert-warn">Your hosting provider disables <strong><?= e(implode(', ', $missing)) ?></strong>. The Terminal is switched off automatically; every file tool keeps working.</div>
<?php endif; ?>

<div class="card">
  <h2>Terminal settings</h2>
  <form method="post" action="<?= e($base) ?>/admin/?page=terminal" class="form">
    <?= \App\Admin\Csrf::field() ?>
    <input type="hidden" name="action" value="save">
    <label class="check big"><input type="checkbox" name="terminal_enabled" value="1" <?= $s['terminal_enabled'] ? 'checked' : '' ?> <?= $missing ? 'disabled' : '' ?>> Enable the Terminal (execute_command)</label>
    <p class="muted small">A token also needs "Allow Terminal" and a root with the Execute permission. Commands run as your cPanel user, without a shell, from the allowlist below.</p>
    <div class="grid three">
      <label>Default timeout (s)<input type="number" name="terminal_timeout" min="1" max="300" value="<?= (int) $s['terminal_timeout'] ?>"></label>
      <label>Maximum timeout (s)<input type="number" name="terminal_max_timeout" min="1" max="300" value="<?= (int) $s['terminal_max_timeout'] ?>"></label>
      <label>Output limit (KB)<input type="number" name="terminal_max_output_kb" min="1" max="5120" value="<?= (int) ($s['terminal_max_output'] / 1024) ?>"></label>
    </div>
    <label>PHP CLI binary <span class="muted">(empty = auto-detect; detected: <?= e($phpBinary ?? 'not found') ?>)</span>
      <input name="php_binary" value="<?= e($s['terminal_php_binary']) ?>" placeholder="/usr/local/bin/php" spellcheck="false"></label>
    <h3>Allowed commands</h3>
    <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Allow</th><th>Command</th><th>Binary on host</th><th>Usage</th></tr></thead>
      <tbody>
      <?php foreach ($commands as $key => $c): ?>
        <tr>
          <td><input type="checkbox" name="commands[]" value="<?= e($key) ?>" <?= $c['allowed'] ? 'checked' : '' ?> aria-label="<?= e($key) ?>"></td>
          <td><code><?= e($key) ?></code></td>
          <td><span class="badge badge-<?= $c['available'] ? 'ok' : 'warn' ?>"><?= $c['available'] ? 'found' : 'missing' ?></span></td>
          <td class="small"><?= e($c['help']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <p class="muted small">Never allowed, whatever is configured: shells, pipes, redirects, chaining, rm, chmod, chown, kill, sudo, find -exec/-delete, grep -R, paths outside the root.</p>
    <button class="btn btn-primary" type="submit"><?= e(__('common.save')) ?></button>
  </form>
</div>

<div class="grid two">
  <div class="card">
    <h2>Process functions</h2>
    <ul class="checklist">
      <?php foreach ($capability as $fn => $ok): ?>
        <li class="<?= $ok ? 'ok' : 'warn' ?>"><code><?= e($fn) ?></code> <span class="muted"><?= $ok ? 'available' : 'disabled' ?><?= in_array($fn, \App\Terminal\Capability::REQUIRED, true) ? ' (required)' : ' (not used)' ?></span></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <div class="card">
    <h2>disable_functions</h2>
    <?php if ($disabled): ?><p class="small"><code class="break"><?= e(implode(', ', $disabled)) ?></code></p><?php else: ?><p class="muted">None</p><?php endif; ?>
  </div>
</div>
