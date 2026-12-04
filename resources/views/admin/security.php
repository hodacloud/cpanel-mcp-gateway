<?php
/** @var array $s @var array $logins @var string $clientIp */
$list = static fn (string $k) => e(implode("\n", (array) $s[$k]));
$mb = static fn ($b) => rtrim(rtrim(number_format($b / 1048576, 2, '.', ''), '0'), '.');
?>
<form method="post" action="<?= e($base) ?>/admin/?page=security" class="form">
  <?= \App\Admin\Csrf::field() ?>
  <input type="hidden" name="action" value="save">

  <div class="card">
    <h2>Transport</h2>
    <label class="check"><input type="checkbox" name="force_https" value="1" <?= $s['force_https'] ? 'checked' : '' ?>> Require HTTPS (strongly recommended; enable AutoSSL in cPanel &gt; SSL/TLS Status)</label>
    <label class="check"><input type="checkbox" name="allow_url_token" value="1" <?= $s['allow_url_token'] ? 'checked' : '' ?>> Allow token in URL path (<code>/mcp/&lt;token&gt;</code>) for clients that cannot send headers</label>
    <p class="muted small">URL tokens can end up in web server access logs and browser history. Use a dedicated, narrowly-scoped token for such clients.</p>
    <div class="grid two">
      <label>Allowed hosts <span class="muted">(one per line; DNS-rebinding protection, empty = any)</span><textarea name="allowed_hosts" rows="3" spellcheck="false"><?= $list('allowed_hosts') ?></textarea></label>
      <label>Allowed browser origins <span class="muted">(e.g. https://inspector.example; same origin always allowed)</span><textarea name="allowed_origins" rows="3" spellcheck="false"><?= $list('allowed_origins') ?></textarea></label>
      <label>MCP IP allowlist <span class="muted">(IPs or CIDR, empty = everyone)</span><textarea name="ip_allowlist" rows="3" spellcheck="false"><?= $list('ip_allowlist') ?></textarea></label>
      <label>Admin panel IP allowlist <span class="muted">(your IP: <?= e($clientIp) ?>)</span><textarea name="admin_ip_allowlist" rows="3" spellcheck="false"><?= $list('admin_ip_allowlist') ?></textarea></label>
      <label>Trusted proxies <span class="muted">(only these may set X-Forwarded-For/-Proto, e.g. Cloudflare ranges)</span><textarea name="trusted_proxies" rows="3" spellcheck="false"><?= $list('trusted_proxies') ?></textarea></label>
    </div>
  </div>

  <div class="card">
    <h2>Limits</h2>
    <div class="grid three">
      <label>Rate limit per token (req/min)<input type="number" name="rate_limit_per_minute" min="1" value="<?= (int) $s['rate_limit_per_minute'] ?>"></label>
      <label>Failed auth per IP (per min)<input type="number" name="auth_fail_limit_per_minute" min="1" value="<?= (int) $s['auth_fail_limit_per_minute'] ?>"></label>
      <label>Max request size (MB)<input type="number" step="0.5" min="0.0625" name="max_request_mb" value="<?= e($mb($s['max_request_bytes'])) ?>"></label>
      <label>Max read (MB)<input type="number" step="0.1" min="0.001" name="max_read_mb" value="<?= e($mb($s['max_read_bytes'])) ?>"></label>
      <label>Max write (MB)<input type="number" step="0.1" min="0.001" name="max_write_mb" value="<?= e($mb($s['max_write_bytes'])) ?>"></label>
      <label>Max upload (MB)<input type="number" step="0.1" min="0.001" name="max_upload_mb" value="<?= e($mb($s['max_upload_bytes'])) ?>"></label>
      <label>Max download (MB)<input type="number" step="0.1" min="0.001" name="max_download_mb" value="<?= e($mb($s['max_download_bytes'])) ?>"></label>
      <label>Admin session idle timeout (min)<input type="number" name="admin_session_minutes" min="5" max="720" value="<?= (int) $s['admin_session_minutes'] ?>"></label>
      <label>Login attempts before lock<input type="number" name="login_max_attempts" min="1" max="100" value="<?= (int) $s['login_max_attempts'] ?>"></label>
      <label>Login lock duration (min)<input type="number" name="login_lock_minutes" min="1" max="1440" value="<?= (int) $s['login_lock_minutes'] ?>"></label>
    </div>
    <p class="muted small">PHP's own post_max_size (<?= e(ini_get('post_max_size')) ?>) also caps requests. Base64 uploads are ~33% larger than the file.</p>
  </div>

  <div class="card">
    <h2>File policy</h2>
    <div class="grid three">
      <label>Always-blocked names<textarea name="denied_names" rows="6" spellcheck="false"><?= $list('denied_names') ?></textarea></label>
      <label>Executable / server-config extensions<textarea name="executable_extensions" rows="6" spellcheck="false"><?= $list('executable_extensions') ?></textarea></label>
      <label>Upload extension allowlist <span class="muted">(empty = any non-executable)</span><textarea name="upload_allowed_extensions" rows="6" spellcheck="false"><?= $list('upload_allowed_extensions') ?></textarea></label>
    </div>
    <label class="check"><input type="checkbox" name="log_mcp_reads" value="1" <?= $s['log_mcp_reads'] ? 'checked' : '' ?>> Log read-only tool calls too (writes, deletes and failures are always logged)</label>
  </div>

  <button class="btn btn-primary" type="submit"><?= e(__('common.save')) ?></button>
</form>

<div class="card">
  <h2>Login attempts</h2>
  <?php $entries = $logins; include __DIR__ . '/partials/log_table.php'; ?>
</div>
