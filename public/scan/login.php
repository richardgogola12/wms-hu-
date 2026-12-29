<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';

if (Auth::check() && Auth::companyId()) {
    header('Location: ' . surl('menu'));
    exit;
}

/* do skenera sa prihlasuje PINom – klasické prihlásenie heslom len keď správca PIN vypol */
if (ScanPin::enabled()) {
    header('Location: ./');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $login = post_str('login');
    $pass  = (string)($_POST['password'] ?? '');
    if ($login === '' || $pass === '') {
        $error = 'Zadajte meno a heslo.';
    } elseif (($okLogin = Auth::attempt($login, $pass))
              && (Auth::isSuperadmin() || (Auth::$failReason = Scanners::anyWarehouse(Auth::id())) === '')) {
        unset($_SESSION['scan_wh'], $_SESSION['scan_task']);
        Usage::bump('login_scan');
        header('Location: ' . surl('menu'));
        exit;
    } else {
        if (Auth::check()) {            // heslo sedí, ale zariadenie nemá prístup na žiadny sklad
            Sessions::end();
            unset($_SESSION['uid'], $_SESSION['skey']);
        }
        $error = Auth::$failReason ?: 'Nesprávne meno alebo heslo.';
        usleep(400000);
    }
}
$co = null;
try {
    $co = DB::one('SELECT name FROM companies WHERE is_active = 1 ORDER BY id LIMIT 1');
} catch (Throwable $e) {
    /* pri neinicializovanej databáze nechceme zhodiť prihlásenie */
}
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('../') ?>
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
<meta name="theme-color" content="#ffffff">
<title>Prihlásenie obsluhy</title>
<link href="<?= scan_asset('scan.css') ?>" rel="stylesheet">
<link rel="manifest" href="manifest.webmanifest">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<meta name="apple-mobile-web-app-title" content="Terminál">
</head>
<body class="<?= Scanners::isApp() ? 'sc-app' : '' ?>">

<header class="sc-head">
  <div class="t" style="text-align:left;display:flex;align-items:center;gap:10px"><?= app_logo_img(30, '../') ?> Prihlásenie obsluhy</div>
</header>

<main class="sc-main">
  <div class="sc-login">

    <?php foreach (flash_take() as $f): ?>
      <div class="sc-flash sc-info"><?= $f['msg'] ?></div>
    <?php endforeach; ?>
    <?php if ($error): ?>
      <div class="sc-flash sc-err" data-flash="err"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post">
      <?= csrf_field() ?>

      <div class="sc-label">Prihlasovacie meno</div>
      <div class="sc-field">
        <input type="text" name="login" class="sc-input" required autofocus
               autocapitalize="off" autocomplete="username"
               value="<?= h((string)($_POST['login'] ?? '')) ?>">
        <span class="sc-sq" style="visibility:hidden">&hellip;</span>
      </div>

      <div class="sc-label">Heslo</div>
      <div class="sc-field">
        <input type="password" name="password" class="sc-input" required autocomplete="current-password"
               style="max-width:60%">
        <a class="sc-sq" href="../index.php?p=profile" style="flex:0 0 150px;font-size:16px"
           title="Zmena hesla v plnej verzii">Zmena hesla</a>
      </div>

      <div style="height:30px"></div>
      <button class="sc-btn" style="min-height:66px;font-size:19px">Prihlásenie obsluhy</button>
    </form>

    <a class="sc-btn" style="width:45%;margin-top:24px" href="../index.php">Koniec</a>

    <div style="margin-top:30px;font-size:17px">
      <?= h((string)($co['name'] ?? app_name())) ?>
    </div>
  </div>
</main>
<button type="button" class="sc-appset" data-app-settings hidden>Nastavenia aplikácie (adresa servera, čítačka)</button>
<p class="sc-legal"><a href="../legal.php?d=privacy">Ochrana osobných údajov</a> · <a href="../legal.php?d=cookies">Cookies</a></p>
<?= Legal::banner('../') ?>

<script src="<?= scan_asset('scan.js') ?>"></script>
</body>
</html>
