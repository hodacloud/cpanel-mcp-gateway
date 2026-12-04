<?php
/** Root x permission checkbox matrix. Expects $roots and optionally $token (for current grants). */
use App\Authorization\Permission;
$current = isset($token) ? (array) $token['roots'] : [];
?>
<?php if ($roots): ?>
<div class="table-wrap">
<table class="table matrix">
  <thead><tr><th>Root</th><?php foreach (Permission::ALL as $p): ?><th><?= e(__('perm.' . $p)) ?></th><?php endforeach; ?></tr></thead>
  <tbody>
  <?php foreach ($roots as $rid => $r): ?>
    <tr>
      <td><strong><?= e($r['name']) ?></strong><?= $r['enabled'] ? '' : ' <span class="badge">disabled</span>' ?></td>
      <?php foreach (Permission::ALL as $p):
          $rootAllows = !empty($r['permissions'][$p]);
          $checked = in_array($p, (array) ($current[$rid] ?? []), true);
      ?>
        <td>
          <?php if ($rootAllows): ?>
            <input type="checkbox" name="grant[<?= e($rid) ?>][<?= e($p) ?>]" value="1" <?= $checked ? 'checked' : '' ?> aria-label="<?= e($r['name'] . ' ' . $p) ?>">
          <?php else: ?>
            <span class="muted" title="Not allowed by the root settings">&ndash;</span>
          <?php endif; ?>
        </td>
      <?php endforeach; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<p class="muted small">A dash means the root itself does not allow that permission (change it on the Root Directories page). Effective access = root setting AND token grant.</p>
<?php endif; ?>
