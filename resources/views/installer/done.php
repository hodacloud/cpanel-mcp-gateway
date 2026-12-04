<?php /** @var string $endpoint @var ?array $token @var bool $installerRemoved @var bool $https */ include __DIR__ . '/_head.php'; ?>
<div class="card highlight">
  <h1>Installation complete</h1>
  <p>The installer is now locked<?= $installerRemoved ? ' and its files were deleted' : '' ?>.</p>
</div>
<?php if (!$installerRemoved): ?><div class="alert alert-warn">The <code>public/installer</code> folder could not be deleted automatically. It is locked and harmless, but you can delete it in File Manager.</div><?php endif; ?>
<?php if (!$https): ?><div class="alert alert-warn">This site is not using HTTPS yet. Enable SSL (cPanel &gt; SSL/TLS Status &gt; Run AutoSSL) before connecting AI clients, then switch on "Require HTTPS" under Security.</div><?php endif; ?>
<div class="card">
  <h2>Connect an MCP client</h2>
  <p>Endpoint</p>
  <div class="copy-row"><code id="ep"><?= e($endpoint) ?></code> <button class="btn btn-small" data-copy="#ep">Copy</button></div>
  <?php if ($token): ?>
    <p>Token "<?= e($token['name']) ?>" (last time it is shown)</p>
    <div class="copy-row"><code id="tok" class="secret"><?= e($token['token']) ?></code> <button class="btn btn-small" data-copy="#tok">Copy</button></div>
    <p>Example (Claude Code):</p>
    <pre class="card"><code>claude mcp add --transport http cpanel <?= e($endpoint) ?> --header "Authorization: Bearer <?= e($token['token']) ?>"</code></pre>
  <?php endif; ?>
  <p class="muted small">More clients: docs/MCP_CLIENTS.md</p>
  <p><a class="btn btn-primary" href="<?= e($base) ?>/admin/">Open the admin panel</a></p>
</div>
</div></body></html>
