<?php
/** Root add/edit form fields. Expects $suggestions and optional $root. */
use App\Authorization\Permission;
$r = $root ?? ['name' => '', 'path' => '', 'enabled' => true, 'permissions' => ['read' => true], 'max_upload_bytes' => 0, 'max_read_bytes' => 0, 'allow_executable_writes' => false];
$mb = static fn ($b) => $b ? rtrim(rtrim(number_format($b / 1048576, 2, '.', ''), '0'), '.') : '0';
?>
<div class="grid two">
  <label>Name<input name="name" required maxlength="60" value="<?= e($r['name']) ?>" placeholder="e.g. site, projects, backups"></label>
  <label><?= e(__('roots.path')) ?><input name="path" required list="path-suggestions" value="<?= e($r['path']) ?>" placeholder="/home/USERNAME/public_html" spellcheck="false"></label>
</div>
<datalist id="path-suggestions"><?php foreach ($suggestions as $s): ?><option value="<?= e($s) ?>"><?php endforeach; ?></datalist>
<?php if ($suggestions): ?><p class="muted small">Detected on this account: <?php foreach ($suggestions as $s): ?><code class="pick" data-fill="path" data-value="<?= e($s) ?>"><?= e($s) ?></code> <?php endforeach; ?></p><?php endif; ?>
<fieldset>
  <legend>Allowed operations on this root</legend>
  <div class="checks inline">
    <?php foreach (Permission::ALL as $p): ?>
      <label class="check"><input type="checkbox" name="perm[<?= e($p) ?>]" value="1" <?= !empty($r['permissions'][$p]) ? 'checked' : '' ?>> <?= e(__('perm.' . $p)) ?></label>
    <?php endforeach; ?>
  </div>
  <p class="muted small">"Execute" means commands may use this root as working directory (Terminal).</p>
</fieldset>
<div class="grid two">
  <label><?= e(__('roots.max_upload')) ?><input type="number" step="0.1" min="0" name="max_upload_mb" value="<?= e($mb($r['max_upload_bytes'])) ?>"></label>
  <label><?= e(__('roots.max_read')) ?><input type="number" step="0.1" min="0" name="max_read_mb" value="<?= e($mb($r['max_read_bytes'])) ?>"></label>
</div>
<div class="checks">
  <label class="check"><input type="checkbox" name="enabled" value="1" <?= !empty($r['enabled']) ? 'checked' : '' ?>> <?= e(__('roots.enabled')) ?></label>
  <label class="check"><input type="checkbox" name="allow_executable_writes" value="1" <?= !empty($r['allow_executable_writes']) ? 'checked' : '' ?>> <?= e(__('roots.allow_exec')) ?></label>
</div>
<p class="muted small">Leave "Allow creating executable files" off for web-facing folders unless an AI must edit PHP code there. When off, write/upload/copy/move refuse .php, .phtml, .phar, .htaccess, .user.ini and content that looks like PHP or a script.</p>
