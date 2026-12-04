<?php
/** @var string $content @var string $page @var string $base @var array $flash @var string $title */
$nav = ['dashboard', 'tokens', 'roots', 'terminal', 'security', 'logs', 'system', 'account'];
$current = $page === 'token' ? 'tokens' : ($page === 'root' ? 'roots' : $page);
?><!DOCTYPE html>
<html lang="<?= e(\App\Helpers\Lang::locale()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> - <?= e(__('app.name')) ?></title>
<link rel="stylesheet" href="<?= e($base) ?>/assets/app.css?v=<?= e(MCPGW_VERSION) ?>">
<script src="<?= e($base) ?>/assets/app.js?v=<?= e(MCPGW_VERSION) ?>" defer></script>
</head>
<body>
<header class="topbar">
  <button class="menu-toggle" type="button" data-toggle-nav aria-label="Menu">&#9776;</button>
  <a class="brand" href="<?= e($base) ?>/admin/"><span class="logo">&#9670;</span> <?= e(__('app.name')) ?></a>
  <form method="post" action="<?= e($base) ?>/admin/?page=logout" class="logout">
    <?= \App\Admin\Csrf::field() ?>
    <button type="submit" class="btn btn-ghost"><?= e(__('nav.logout')) ?></button>
  </form>
</header>
<div class="shell">
  <nav class="sidebar" id="sidebar">
    <?php foreach ($nav as $item): ?>
      <a href="<?= e($base) ?>/admin/?page=<?= e($item) ?>" class="<?= $item === $current ? 'active' : '' ?>"><?= e(__('nav.' . $item)) ?></a>
    <?php endforeach; ?>
    <div class="version">v<?= e(MCPGW_VERSION) ?></div>
  </nav>
  <main class="main">
    <h1><?= e($title) ?></h1>
    <?php foreach ($flash as $f): ?>
      <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
  </main>
</div>
</body>
</html>
