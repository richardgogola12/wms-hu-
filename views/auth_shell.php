<?php
declare(strict_types=1);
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
    $app = (string)cfg('app.name', 'WMS');
    ?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h($title) ?> – <?= h($app) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600&family=Barlow+Semi+Condensed:wght@600&display=swap" rel="stylesheet">
<link href="<?= asset('assets/css/helios.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/css/layout.css') ?>" rel="stylesheet">
</head>
<body class="hx-auth">
<div class="hx-auth-wrap">
  <aside class="hx-auth-side">
    <div class="hx-auth-brand"><i class="fa-solid fa-boxes-stacked"></i> <?= h($app) ?></div>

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
    </div>
  </main>
</div>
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
