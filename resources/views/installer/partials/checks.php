<?php /** Requirement rows: expects $checks (list of label/status/value/fix). */ ?>
<div class="table-wrap">
<table class="table">
  <thead><tr><th>Check</th><th>Result</th><th>Value</th><th>How to fix</th></tr></thead>
  <tbody>
  <?php foreach ($checks as $c): ?>
    <tr>
      <td><?= e($c['label']) ?></td>
      <td><span class="badge badge-<?= $c['status'] === 'ok' ? 'ok' : ($c['status'] === 'warn' ? 'warn' : 'error') ?>"><?= e(strtoupper($c['status'])) ?></span></td>
      <td class="small break"><?= e($c['value']) ?></td>
      <td class="small"><?= e($c['fix']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
