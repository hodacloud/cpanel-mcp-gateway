<?php include __DIR__ . '/_head.php'; ?>
<div class="card">
  <h1>Installer locked</h1>
  <p>CPanel MCP Gateway is already installed. The installer cannot be run again.</p>
  <p class="muted small">To reinstall from scratch, delete <code>config/local.php</code> and the storage <code>data</code> folder in cPanel File Manager (this removes all tokens and settings), then upload the release ZIP again.</p>
  <p><a class="btn btn-primary" href="<?= e($base) ?>/admin/">Admin panel</a></p>
</div>
</div></body></html>
