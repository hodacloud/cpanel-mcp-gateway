<?php /** @var array $filters @var array $entries @var array $tokens @var array $stats */ ?>
<div class="card">
  <form method="get" action="<?= e($base) ?>/admin/" class="filters">
    <input type="hidden" name="page" value="logs">
    <input name="q" placeholder="Search text" value="<?= e($filters['q'] ?? '') ?>">
    <select name="token">
      <option value="">Any token</option>
      <?php foreach ($tokens as $t): ?><option value="<?= e($t['id']) ?>" <?= ($filters['token'] ?? '') === $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?>
    </select>
    <input name="ip" placeholder="IP address" value="<?= e($filters['ip'] ?? '') ?>">
    <input name="action" placeholder="Action, e.g. tool.write_file" value="<?= e($filters['action'] ?? '') ?>" list="actions">
    <datalist id="actions">
      <?php foreach (['auth.failed', 'mcp.blocked', 'mcp.rate_limited', 'admin.login', 'tool.read_file', 'tool.write_file', 'tool.upload_file', 'tool.delete_file', 'tool.delete_directory', 'tool.move_file', 'tool.execute_command', 'download.link'] as $a): ?><option value="<?= e($a) ?>"><?php endforeach; ?>
    </datalist>
    <select name="status">
      <option value="">Any status</option>
      <?php foreach (['ok', 'denied', 'error', 'invalid', 'failed', 'locked'] as $st): ?><option <?= ($filters['status'] ?? '') === $st ? 'selected' : '' ?>><?= e($st) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-primary" type="submit">Filter</button>
    <a class="btn" href="<?= e($base) ?>/admin/?page=logs">Reset</a>
  </form>
</div>

<div class="card">
  <h2>Audit log <span class="muted small">(newest first, max 300 shown &middot; <?= (int) $stats['files'] ?> file(s), <?= e(\App\Helpers\Fs::humanBytes($stats['bytes'])) ?>, rotated automatically)</span></h2>
  <?php include __DIR__ . '/partials/log_table.php'; ?>
  <form method="post" action="<?= e($base) ?>/admin/?page=logs" data-confirm="Delete all audit log files?">
    <?= \App\Admin\Csrf::field() ?><input type="hidden" name="action" value="clear">
    <button class="btn btn-danger btn-small" type="submit">Clear logs</button>
  </form>
</div>
