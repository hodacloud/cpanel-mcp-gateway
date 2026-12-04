<?php /** @var string $base @var ?string $error */ ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Reset administrator - <?= e(__('app.name')) ?></title>
<link rel="stylesheet" href="<?= e($base) ?>/assets/app.css?v=<?= e(MCPGW_VERSION) ?>">
</head>
<body class="center-page">
<form method="post" action="<?= e($base) ?>/admin/?page=login" class="card login-card">
  <div class="brand big"><span class="logo">&#9670;</span> <?= e(__('app.name')) ?></div>
  <h2>Reset administrator</h2>
  <p class="muted small">The file <code>storage/data/RESET_ADMIN</code> exists, so a new administrator account can be set. The file is deleted afterwards.</p>
  <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
  <?= \App\Admin\Csrf::field() ?>
  <input type="hidden" name="action" value="reset">
  <label>Username<input name="username" required maxlength="64" autocomplete="username"></label>
  <label>New password <span class="muted">(min. 12)</span><input name="password" type="password" required minlength="12" autocomplete="new-password"></label>
  <label>Confirm<input name="confirm" type="password" required minlength="12" autocomplete="new-password"></label>
  <button class="btn btn-primary wide" type="submit">Set administrator</button>
</form>
</body>
</html>
