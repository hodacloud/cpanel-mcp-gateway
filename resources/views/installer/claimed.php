<?php /** @var int $minutes */ include __DIR__ . '/_head.php'; ?>
<div class="card">
  <h1>Installation in progress</h1>
  <p>Another browser session started this installation. To protect it, the installer is reserved for that session for about <?= (int) $minutes ?> more minute(s).</p>
  <p class="muted small">If that was you in another browser, continue there. Otherwise delete <code>storage/data/installer.claim</code> in cPanel File Manager and reload.</p>
</div>
</div></body></html>
