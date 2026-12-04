<?php /** @var array $checks @var array $storageUsage @var ?array $test @var string $endpoint */ ?>
<div class="grid two">
  <div class="card">
    <h2>Application</h2>
    <dl class="kv">
      <dt>Version</dt><dd><?= e($version) ?></dd>
      <dt>PHP</dt><dd><?= e(PHP_VERSION) ?> (<?= e(PHP_SAPI) ?>)</dd>
      <dt>Server</dt><dd><?= e(preg_replace('#/[\d.]+.*$#', '', (string) ($_SERVER['SERVER_SOFTWARE'] ?? 'unknown'))) ?></dd>
      <dt>Storage driver</dt><dd><?= e($driver) ?></dd>
      <dt>Storage size</dt><dd><?= e(\App\Helpers\Fs::humanBytes($storageUsage['bytes'])) ?> in <?= (int) $storageUsage['files'] ?> files</dd>
      <dt>Storage location</dt><dd><?= $storageInsideWebroot ? '<span class="badge badge-warn">inside the web root</span> protected by .htaccess; moving it outside public_html is safer' : '<span class="badge badge-ok">outside the web root</span>' ?></dd>
      <dt>Installer</dt><dd><?= $installerPresent ? '<span class="badge badge-ok">locked</span>' : '<span class="badge badge-ok">removed</span>' ?></dd>
    </dl>
    <?php if ($installerPresent): ?>
    <form method="post" action="<?= e($base) ?>/admin/?page=system" data-confirm="Delete the public/installer folder? (It is already locked; this just removes the files.)">
      <?= \App\Admin\Csrf::field() ?><input type="hidden" name="action" value="delete_installer">
      <button class="btn btn-small" type="submit">Delete installer files</button>
    </form>
    <?php endif; ?>
  </div>
  <div class="card">
    <h2>Test MCP endpoint</h2>
    <p><code><?= e($endpoint) ?></code></p>
    <form method="post" action="<?= e($base) ?>/admin/?page=system">
      <?= \App\Admin\Csrf::field() ?><input type="hidden" name="action" value="test">
      <button class="btn btn-primary" type="submit">Run test</button>
    </form>
    <?php if ($test): ?>
      <ul class="checklist">
        <?php foreach ($test['steps'] as $st): ?>
          <li class="<?= $st['ok'] ? 'ok' : 'fail' ?>"><?= e($st['name']) ?> <div class="muted small"><?= e($st['detail']) ?></div></li>
        <?php endforeach; ?>
      </ul>
      <p class="muted small">Some hosts block HTTP requests from the server to itself. If only this test fails, try connecting from a real MCP client.</p>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <h2>Requirements and file permissions</h2>
  <?php include __DIR__ . '/../installer/partials/checks.php'; ?>
</div>
