<?php
/** @var int $step @var int $maxStep @var ?string $error @var array $steps */
use App\Admin\Csrf;
use App\Authorization\Permission;
include __DIR__ . '/_head.php';
$failed = isset($checks) && \App\Installer\Requirements::hasFailures($checks);
?>
<ol class="steps">
  <?php foreach ($steps as $n => $label): ?>
    <li class="<?= $n === $step ? 'current' : ($n < $maxStep ? 'done' : '') ?>">
      <?php if ($n <= $maxStep && $n !== $step): ?><a href="<?= e($base) ?>/installer/?step=<?= (int) $n ?>"><?= e($label) ?></a><?php else: ?><?= e($label) ?><?php endif; ?>
    </li>
  <?php endforeach; ?>
</ol>

<div class="card">
<h1>Step <?= (int) $step ?>: <?= e($steps[$step]) ?></h1>
<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<form method="post" action="<?= e($base) ?>/installer/?step=<?= (int) $step ?>" class="form">
<?= Csrf::field() ?>

<?php if ($step <= 4): ?>
  <?php if ($step === 1): ?><p>The gateway needs PHP 8.2 or newer (tested with 8.2 - 8.5).</p><?php endif; ?>
  <?php if ($step === 2): ?><p>FAIL items are required. WARN items are optional; the gateway falls back gracefully.</p><?php endif; ?>
  <?php if ($step === 3): ?><p>Shared hosts often disable process functions. That only affects the optional Terminal; file management always works.</p><?php endif; ?>
  <?php if ($step === 4): ?><p>The PHP user must be able to write to the storage and config folders. Upload limits matter for file uploads through MCP.</p><?php endif; ?>
  <?php include __DIR__ . '/partials/checks.php'; ?>
  <?php if ($failed): ?>
    <div class="alert alert-error">Fix the FAIL items above, then reload this page.</div>
    <div class="nav-buttons"><a class="btn" href="<?= e($base) ?>/installer/?step=<?= (int) $step ?>">Re-check</a></div>
  <?php else: ?>
    <div class="nav-buttons"><span></span><button class="btn btn-primary" type="submit">Continue</button></div>
  <?php endif; ?>

<?php elseif ($step === 5): ?>
  <p>All private data (tokens, settings, logs) is stored here. Best practice is a folder <strong>outside</strong> <code>public_html</code>, so it can never be served over the web.</p>
  <label>Storage directory (absolute path)
    <input name="storage_path" value="<?= e($storage) ?>" spellcheck="false">
  </label>
  <p class="muted small">Default: <code class="pick" data-fill="storage_path" data-value="<?= e($default) ?>"><?= e($default) ?></code> (protected by .htaccess deny rules).
  <?php if ($suggestion): ?><br>Recommended because the package is inside your web root: <code class="pick" data-fill="storage_path" data-value="<?= e($suggestion) ?>"><?= e($suggestion) ?></code><?php endif; ?></p>
  <p class="muted small">Database: <?= $sqlite ? 'SQLite (pdo_sqlite available)' : 'JSON files with file locking (pdo_sqlite not available)' ?>. No MySQL database is needed.</p>
  <div class="nav-buttons"><a class="btn" href="<?= e($base) ?>/installer/?step=4">Back</a><button class="btn btn-primary" type="submit">Save and continue</button></div>

<?php elseif ($step === 6): ?>
  <p>This account logs in to the admin panel. It is not used by MCP clients.</p>
  <?php if ($admin): ?><div class="alert alert-info">An administrator (<?= e($admin['username']) ?>) already exists. Submitting replaces it.</div><?php endif; ?>
  <label>Username<input name="username" required minlength="3" maxlength="64" autocomplete="username" value="<?= e($admin['username'] ?? 'admin') ?>"></label>
  <label>Password <span class="muted">(at least 12 characters, letters plus a digit or symbol)</span><input name="password" type="password" required minlength="12" autocomplete="new-password"></label>
  <label>Confirm password<input name="confirm" type="password" required minlength="12" autocomplete="new-password"></label>
  <div class="nav-buttons"><a class="btn" href="<?= e($base) ?>/installer/?step=5">Back</a><button class="btn btn-primary" type="submit">Create administrator</button></div>

<?php elseif ($step === 7): ?>
  <?php if ($token): ?>
    <div class="card highlight">
      <h2>API token "<?= e($token['name']) ?>"</h2>
      <p><strong>Copy it now and keep it secret.</strong> Only a hash is stored; it is shown again once on the last step, then never.</p>
      <div class="copy-row"><code id="tok" class="secret"><?= e($token['token']) ?></code> <button class="btn btn-small" data-copy="#tok">Copy</button></div>
    </div>
    <p class="muted small">The next step creates the first root directory and grants this token access to it.</p>
    <div class="nav-buttons"><span></span><button class="btn btn-primary" type="submit">I saved the token - continue</button></div>
  <?php else: ?>
    <p>MCP clients authenticate with <code>Authorization: Bearer &lt;token&gt;</code>. You can create more tokens with their own permissions later.</p>
    <label>Token name<input name="name" required maxlength="80" value="Initial token"></label>
    <label class="check"><input type="checkbox" name="terminal" value="1"> Allow this token to use the Terminal (only if you enable it later)</label>
    <div class="nav-buttons"><a class="btn" href="<?= e($base) ?>/installer/?step=6">Back</a><button class="btn btn-primary" type="submit">Create token</button></div>
  <?php endif; ?>

<?php elseif ($step === 8): ?>
  <p>A root directory is a folder the AI may access. Nothing outside your roots is reachable. Start narrow (for example one site's <code>public_html</code>); add more later.</p>
  <?php if ($roots): ?><div class="alert alert-info">Already defined: <?= e(implode(', ', array_column($roots, 'name'))) ?>. You can add another or <a href="<?= e($base) ?>/installer/?step=9">skip to the test</a>.</div><?php endif; ?>
  <label>Name<input name="name" required maxlength="60" value="<?= $roots ? '' : 'site' ?>"></label>
  <label>Absolute path<input name="path" required spellcheck="false" placeholder="/home/USERNAME/public_html" list="sugg"></label>
  <datalist id="sugg"><?php foreach ($suggestions as $s): ?><option value="<?= e($s) ?>"><?php endforeach; ?></datalist>
  <?php if ($suggestions): ?><p class="muted small">Detected: <?php foreach ($suggestions as $s): ?><code class="pick" data-fill="path" data-value="<?= e($s) ?>"><?= e($s) ?></code> <?php endforeach; ?></p><?php endif; ?>
  <fieldset><legend>Permissions (for the root and the initial token)</legend>
    <div class="checks inline">
      <?php foreach (Permission::ALL as $p): ?>
        <label class="check"><input type="checkbox" name="perm[<?= e($p) ?>]" value="1" <?= in_array($p, ['read', 'write', 'upload', 'download'], true) ? 'checked' : '' ?>> <?= e(ucfirst($p)) ?></label>
      <?php endforeach; ?>
    </div>
  </fieldset>
  <label class="check"><input type="checkbox" name="allow_executable_writes" value="1"> Allow creating executable files (.php, .htaccess) in this root</label>
  <div class="nav-buttons"><a class="btn" href="<?= e($base) ?>/installer/?step=7">Back</a><button class="btn btn-primary" type="submit">Add root</button></div>

<?php elseif ($step === 9): ?>
  <p>Endpoint: <code><?= e($endpoint) ?></code></p>
  <?php if ($results): ?>
    <h3>In-process MCP test</h3>
    <ul class="checklist"><?php foreach ($results['steps'] as $s): ?><li class="<?= $s['ok'] ? 'ok' : 'fail' ?>"><?= e($s['name']) ?> <span class="muted small"><?= e($s['detail']) ?></span></li><?php endforeach; ?></ul>
    <h3>Through the web server</h3>
    <ul class="checklist"><?php foreach ($results['http']['steps'] as $s): ?><li class="<?= $s['ok'] ? 'ok' : 'warn' ?>"><?= e($s['name']) ?> <span class="muted small"><?= e($s['detail']) ?></span></li><?php endforeach; ?></ul>
    <p class="muted small">If the web-server check fails, make sure <code>public/.htaccess</code> was extracted (enable "Show Hidden Files" in File Manager) and that the domain points at the <code>public</code> folder.</p>
  <?php endif; ?>
  <div class="nav-buttons">
    <button class="btn" type="submit" name="action" value="test">Run test</button>
    <button class="btn btn-primary" type="submit" name="action" value="next">Continue</button>
  </div>

<?php elseif ($step === 10): ?>
  <p>Finishing locks the installer permanently and tries to delete the <code>public/installer</code> folder.</p>
  <ul>
    <li>Allowed host (DNS-rebinding protection): <code><?= e($host) ?></code></li>
    <li>HTTPS: <?= $https ? 'active - HTTPS will be enforced' : '<strong>not active</strong> - enable AutoSSL in cPanel, then turn on "Require HTTPS" under Security' ?></li>
  </ul>
  <div class="nav-buttons"><a class="btn" href="<?= e($base) ?>/installer/?step=9">Back</a><button class="btn btn-primary" type="submit">Finish installation</button></div>
<?php endif; ?>
</form>
</div>
</div>
</body>
</html>
