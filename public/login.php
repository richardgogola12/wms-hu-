<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) {
    redirect(url('dashboard'));
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $login = post_str('login');
    $pass  = (string)($_POST['password'] ?? '');
    if ($login === '' || $pass === '') {
        $error = 'Zadajte prihlasovacie meno a heslo.';
    } elseif (Auth::attempt($login, $pass)) {
        redirect(url('dashboard'));
    } else {
        if (Auth::ipBlocked()) {
            $error = 'Z tejto siete prišlo priveľa neúspešných pokusov. '
                . 'Skúste znova o ' . Auth::IP_WINDOW_MIN . ' minút.';
        } else {
        $lock = Auth::lockedUntil($login);
        if ($lock !== null) {
            $error = 'Účet je dočasne zablokovaný po opakovaných neúspešných pokusoch. '
                . 'Skúste znova po ' . h(date('H:i', (int)strtotime($lock))) . '.';
        } else {
            $error = 'Nesprávne prihlasovacie údaje alebo je účet zablokovaný.';
        }
        }
        usleep(400000);
    }
}
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Prihlásenie – <?= h(cfg('app.name')) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="assets/css/helios.css" rel="stylesheet">
</head>
<body>
<div class="hx-login-wrap">
  <div class="hx-login-card">
    <div class="hx-login-head">
      <i class="bi bi-boxes"></i>
      <h1><?= h(cfg('app.name')) ?></h1>
      <p>Skladové hospodárstvo a WMS &middot; v<?= h(app_version()) ?></p>
    </div>
    <div class="hx-login-body hx-form">
      <?php foreach (flash_take() as $f): ?>
        <div class="alert alert-<?= h($f['type']) ?> py-2 px-3" style="font-size:12.5px"><?= $f['msg'] ?></div>
      <?php endforeach; ?>
      <?php if ($error): ?>
        <div class="alert alert-danger py-2 px-3" style="font-size:12.5px"><i class="bi bi-exclamation-triangle"></i> <?= h($error) ?></div>
      <?php endif; ?>

      <form method="post" autocomplete="on">
        <?= csrf_field() ?>
        <div class="mb-3">
          <label class="form-label">Prihlasovacie meno alebo e-mail</label>
          <div class="input-group">
            <span class="input-group-text"><i class="bi bi-person"></i></span>
            <input type="text" name="login" class="form-control" required autofocus
                   value="<?= h((string)($_POST['login'] ?? '')) ?>">
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Heslo</label>
          <div class="input-group">
            <span class="input-group-text"><i class="bi bi-key"></i></span>
            <input type="password" name="password" class="form-control" required>
          </div>
        </div>
        <button class="btn btn-primary w-100" style="background:#12557f;border-color:#0b3c66">
          <i class="bi bi-box-arrow-in-right"></i> Prihlásiť sa
        </button>
      </form>

      <div class="text-center mt-3" style="font-size:12.5px">
        <a href="forgot.php">Zabudli ste heslo?</a>
      </div>

      <?php if (cfg('app.allow_register')): ?>
        <hr>
        <div class="text-center" style="font-size:12.5px">
          Nemáte účet? <a href="register.php">Zaregistrujte spoločnosť</a>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
