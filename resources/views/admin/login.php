<?php /** @var string $base @var ?string $error */ ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e(__('login.title')) ?> - <?= e(__('app.name')) ?></title>
<link rel="stylesheet" href="<?= e($base) ?>/assets/app.css?v=<?= e(MCPGW_VERSION) ?>">
</head>
<body class="center-page">
<form method="post" action="<?= e($base) ?>/admin/?page=login" class="card login-card" autocomplete="on">
  <div class="brand big"><span class="logo">&#9670;</span> <?= e(__('app.name')) ?></div>
  <h2><?= e(__('login.title')) ?></h2>
  <?php foreach ($flash ?? [] as $f): ?><div class="alert alert-<?= e($f['type']) ?>"><?= e($f['message']) ?></div><?php endforeach; ?>
  <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
  <?= \App\Admin\Csrf::field() ?>
  <input type="hidden" name="action" value="login">
  <label><?= e(__('login.username')) ?><input name="username" required autocomplete="username" maxlength="64" autofocus></label>
  <label><?= e(__('login.password')) ?><input name="password" type="password" required autocomplete="current-password" maxlength="256"></label>
  <button class="btn btn-primary wide" type="submit"><?= e(__('login.submit')) ?></button>
</form>
</body>
</html>
