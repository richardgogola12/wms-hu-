<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) {
    redirect(url('dashboard'));
}

$done = false;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        $res = PasswordReset::request(post_str('login'), PasswordReset::baseUrl());
    } catch (Throwable $e) {
        /* Adresa systému nie je nastavená – odkaz by viedol nevedno kam. */
        $res = ['ok' => false, 'message' => $e->getMessage()];
    }
    if ($res['ok']) {
        $done = true;
        $msg = $res['message'];
    } else {
        $error = $res['message'];
    }
}
PasswordReset::cleanup();
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Zabudnuté heslo – <?= h(cfg('app.name', 'WMS')) ?></title>
<link href="assets/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/bootstrap-icons.css" rel="stylesheet">
<link href="assets/css/helios.css" rel="stylesheet">
</head>
<body class="hx-login">

<div class="hx-login-wrap">
  <div class="hx-login-card">
    <div class="hx-login-head">
      <i class="bi bi-key"></i>
      <div>
        <div class="t"><?= h(cfg('app.name', 'WMS')) ?></div>
        <div class="s">Obnova zabudnutého hesla</div>
      </div>
    </div>
    <div class="hx-login-body hx-form">

      <?php if ($done): ?>
        <div class="alert alert-success py-2 px-3" style="font-size:12.5px">
          <i class="bi bi-envelope-check"></i> <?= h($msg) ?>
        </div>
        <div class="text-muted" style="font-size:12px;line-height:1.6">
          Odkaz platí <?= (int)cfg('reset.ttl_minutes', 60) ?> minút a dá sa použiť iba raz.
          Ak e-mail nepríde do niekoľkých minút, skontrolujte, či máte v systéme uloženú
          správnu adresu – prípadne požiadajte správcu.
        </div>
        <a class="btn btn-primary w-100 mt-3" href="login.php"
           style="background:#12557f;border-color:#0b3c66">Späť na prihlásenie</a>
      <?php else: ?>

        <?php if ($error): ?>
          <div class="alert alert-danger py-2 px-3" style="font-size:12.5px">
            <i class="bi bi-exclamation-triangle"></i> <?= h($error) ?>
          </div>
        <?php endif; ?>

        <p class="text-muted" style="font-size:12.5px;line-height:1.6">
          Zadajte prihlasovacie meno alebo e-mail. Pošleme vám odkaz,
          na ktorom si nastavíte nové heslo.
        </p>

        <form method="post">
          <?= csrf_field() ?>
          <div class="mb-3">
            <label class="form-label">Prihlasovacie meno alebo e-mail</label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-person"></i></span>
              <input type="text" name="login" class="form-control" required autofocus
                     value="<?= h((string)($_POST['login'] ?? '')) ?>">
            </div>
          </div>
          <button class="btn btn-primary w-100" style="background:#12557f;border-color:#0b3c66">
            <i class="bi bi-send"></i> Poslať odkaz
          </button>
        </form>

        <div class="text-center mt-3" style="font-size:12.5px">
          <a href="login.php">Späť na prihlásenie</a>
        </div>
      <?php endif; ?>

    </div>
  </div>
</div>
</body>
</html>
