<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Spoločný vzhľad obrazoviek pred prihlásením: prihlásenie, zabudnuté
 * heslo, nové heslo a registrácia. Vľavo tmavý pás s názvom systému
 * a žltým regálovým štítkom (tá istá žltá ako pracovný sklad v hornej
 * lište), vpravo formulár.
 *
 *   auth_open('Prihlásenie', 'Prihláste sa', 'Úvodný text…');
 *   … obsah formulára …
 *   auth_close();
 */

function auth_open(string $title, string $heading, string $lead = '', bool $wide = false): void
{
    $app = (string)app_name();
    ?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h($title) ?> – <?= h($app) ?></title>
<link href="<?= asset('assets/vendor/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/vendor/fontawesome/css/all.min.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/vendor/fonts/fonts.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/css/base.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/css/layout.css') ?>" rel="stylesheet">
</head>
<body class="hx-auth">
<div class="hx-auth-wrap">
  <aside class="hx-auth-side">
    <div class="hx-auth-brand"><img src="assets/img/icon.svg" alt="" width="34" height="34"> <?= h($app) ?></div>

    <div class="hx-auth-tag" aria-hidden="true">
      <div class="hx-auth-tag-top"><span>Skladové hospodárstvo</span><span>v<?= h(app_version()) ?></span></div>
      <div class="hx-auth-tag-code"><?= h($app) ?></div>
      <div class="hx-auth-tag-bars"></div>
    </div>

    <p class="hx-auth-side-text">Príjem, výdaj, inventúry a zásoby na jednom mieste.
      Pracovný sklad si vyberiete po prihlásení.</p>
  </aside>

  <main class="hx-auth-main">
    <div class="hx-auth-card<?= $wide ? ' wide' : '' ?>">
      <h1 class="hx-auth-title"><?= h($heading) ?></h1>
      <?php if ($lead !== ''): ?><p class="hx-auth-lead"><?= h($lead) ?></p><?php endif; ?>
      <div class="hx-login-body hx-form">
<?php
}

function auth_close(): void
{
    ?>
      </div>
      <nav class="hx-auth-legal" aria-label="Právne informácie">
        <a href="legal.php?d=privacy">Ochrana osobných údajov</a>
        <a href="legal.php?d=cookies">Cookies</a>
        <a href="legal.php?d=terms">Podmienky používania</a>
      </nav>
    </div>
  </main>
</div>
<?= Legal::banner() ?>
<script>
/* Ukázať / skryť heslo – na sklade sa často píše v rukaviciach. */
document.querySelectorAll('[data-pw-toggle]').forEach(function (b) {
  b.addEventListener('click', function () {
    var i = document.getElementById(b.getAttribute('data-pw-toggle'));
    var show = i.type === 'password';
    i.type = show ? 'text' : 'password';
    b.setAttribute('aria-pressed', show ? 'true' : 'false');
    b.title = show ? 'Skryť heslo' : 'Ukázať heslo';
    b.querySelector('i').className = 'fa-solid ' + (show ? 'fa-eye-slash' : 'fa-eye');
    i.focus();
  });
});
</script>
</body>
</html>
<?php
}
