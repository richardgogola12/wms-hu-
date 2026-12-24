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
        /* Adresa systému nie je nastavená alebo nejde pošta. Podrobnosti
           idú do logu – návštevník nemá vidieť nastavenie servera. */
        error_log('[WMS] obnova hesla: ' . $e->getMessage());
        $res = ['ok' => false, 'message' => 'Obnova hesla teraz nefunguje. Obráťte sa na správcu systému.'];
    }
    if ($res['ok']) {
        $done = true;
        $msg = $res['message'];
    } else {
        $error = $res['message'];
    }
}
PasswordReset::cleanup();
require __DIR__ . '/../views/auth_shell.php';
auth_open('Zabudnuté heslo', 'Zabudnuté heslo');
?>

      <?php if ($done): ?>
        <div class="alert alert-success hx-auth-alert"> <?= h($msg) ?>
        </div>
        <div class="text-muted" style="font-size:12px;line-height:1.6">
          Odkaz platí <?= (int)cfg('reset.ttl_minutes', 60) ?> minút a dá sa použiť iba raz.
          Ak e-mail nepríde do niekoľkých minút, skontrolujte, či máte v systéme uloženú
          správnu adresu – prípadne požiadajte správcu.
        </div>
        <a class="hx-auth-submit mt-3" href="login.php">Späť na prihlásenie</a>
      <?php else: ?>

        <?php if ($error): ?>
          <div class="alert alert-danger hx-auth-alert"> <?= h($error) ?>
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
              <span class="input-group-text"></span>
              <input type="text" name="login" class="form-control" required autofocus
                     value="<?= h((string)($_POST['login'] ?? '')) ?>">
            </div>
          </div>
          <button class="hx-auth-submit"> Poslať odkaz
          </button>
        </form>

        <div class="text-center mt-3" style="font-size:12.5px">
          <a href="login.php">Späť na prihlásenie</a>
        </div>
      <?php endif; ?>

<?php auth_close();
