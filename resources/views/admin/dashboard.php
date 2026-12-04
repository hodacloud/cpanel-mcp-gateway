<?php
/** @var array $exts @var array $recent @var array $storageUsage @var array $rootUsage @var array $protocols */
use App\Helpers\Fs;
?>
<div class="grid cards">
  <div class="card stat">
    <div class="stat-label"><?= e(__('dashboard.server')) ?></div>
    <div class="stat-value ok">Online</div>
    <div class="muted small">Protocols: <?= e(implode(', ', $protocols)) ?></div>
  </div>
  <div class="card stat">
    <div class="stat-label"><?= e(__('dashboard.php')) ?></div>
    <div class="stat-value"><?= e(PHP_VERSION) ?></div>
    <div class="muted small"><?= e(PHP_SAPI) ?> &middot; storage: <?= e($driver) ?></div>
  </div>
  <div class="card stat">
    <div class="stat-label"><?= e(__('dashboard.tokens')) ?></div>
    <div class="stat-value"><?= (int) $tokensActive ?> <span class="muted small">/ <?= (int) $tokensTotal ?></span></div>
    <div class="muted small"><?= (int) $roots ?> root director<?= $roots === 1 ? 'y' : 'ies' ?></div>
  </div>
  <div class="card stat">
    <div class="stat-label"><?= e(__('dashboard.requests')) ?></div>
    <div class="stat-value"><?= number_format((int) $requests) ?></div>
    <div class="muted small"><?= e(__('dashboard.storage')) ?>: <?= e(Fs::humanBytes($storageUsage['bytes'])) ?></div>
  </div>
</div>

<div class="card">
  <h2><?= e(__('dashboard.endpoint')) ?></h2>
  <div class="copy-row"><code id="ep"><?= e($endpoint) ?></code> <button class="btn btn-small" data-copy="#ep"><?= e(__('common.copy')) ?></button></div>
  <p class="muted small">Clients send <code>Authorization: Bearer &lt;token&gt;</code>. See <em>docs/MCP_CLIENTS.md</em> for client set-up.</p>
</div>

<div class="grid two">
  <div class="card">
    <h2><?= e(__('dashboard.extensions')) ?></h2>
    <ul class="checklist">
      <?php foreach ($exts as $name => $loaded): ?>
        <li class="<?= $loaded ? 'ok' : 'warn' ?>"><?= e($name) ?> <span class="muted"><?= $loaded ? 'loaded' : 'missing' ?></span></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <div class="card">
    <h2><?= e(__('dashboard.terminal')) ?></h2>
    <?php if (!$terminalAvailable): ?>
      <p class="badge badge-warn">Unavailable on this host</p>
      <p class="muted small">PHP process functions are disabled by the hosting provider. File tools are unaffected.</p>
    <?php elseif ($terminalEnabled): ?>
      <p class="badge badge-ok">Enabled</p>
    <?php else: ?>
      <p class="badge">Disabled</p>
      <p class="muted small">Can be enabled on the Terminal page.</p>
    <?php endif; ?>
    <h3>Disk space (filesystem)</h3>
    <ul class="plain">
      <?php foreach ($rootUsage as $r): ?>
        <li><?= e($r['name']) ?>: <?= $r['free'] === null ? '<span class="muted">n/a</span>' : e(Fs::humanBytes($r['free'])) . ' free' ?><?= $r['enabled'] ? '' : ' <span class="badge">disabled</span>' ?></li>
      <?php endforeach; ?>
      <?php if (!$rootUsage): ?><li class="muted">No roots yet</li><?php endif; ?>
    </ul>
  </div>
</div>

<div class="card">
  <h2><?= e(__('dashboard.recent')) ?></h2>
  <?php include __DIR__ . '/partials/log_table.php'; ?>
</div>
