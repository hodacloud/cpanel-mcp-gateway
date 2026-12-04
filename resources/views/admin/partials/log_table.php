<?php
/** Audit log table. Expects $entries or $recent. */
$rows = $entries ?? $recent ?? [];
?>
<?php if (!$rows): ?>
  <p class="muted">No log entries.</p>
<?php else: ?>
<div class="table-wrap">
<table class="table">
  <thead><tr><th>Time (UTC)</th><th>Action</th><th>Status</th><th>Token</th><th>IP</th><th>Details</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r):
      $details = $r;
      unset($details['time'], $details['action'], $details['status'], $details['token_id'], $details['token_name'], $details['ip']);
      $statusClass = ['ok' => 'ok', 'denied' => 'error', 'failed' => 'error', 'locked' => 'error', 'error' => 'warn', 'invalid' => 'warn'][$r['status'] ?? ''] ?? '';
  ?>
    <tr>
      <td class="nowrap"><?= e(str_replace(['T', 'Z'], [' ', ''], (string) ($r['time'] ?? ''))) ?></td>
      <td><code><?= e($r['action'] ?? '') ?></code></td>
      <td><span class="badge badge-<?= e($statusClass) ?>"><?= e($r['status'] ?? '') ?></span></td>
      <td><?= e($r['token_name'] ?? ($r['token_id'] ?? '')) ?></td>
      <td class="nowrap"><?= e($r['ip'] ?? '') ?></td>
      <td class="details"><code><?= e(json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></code></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
