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
require __DIR__ . '/../views/auth_shell.php';
auth_open('Prihlásenie', 'Prihlásenie', 'Prihláste sa menom alebo e-mailom, ktorý vám dal správca.');
?>
      <?php foreach (flash_take() as $f): ?>
        <div class="alert alert-<?= h($f['type']) ?> hx-auth-alert"><?= $f['msg'] ?></div>
      <?php endforeach; ?>
      <?php if ($error): ?>
        <div class="alert alert-danger hx-auth-alert" role="alert">
          <i class="fa-solid fa-circle-exclamation"></i> <?= h($error) ?></div>
      <?php endif; ?>

      <form method="post" autocomplete="on">
        <?= csrf_field() ?>
        <div class="mb-3">
          <label class="form-label" for="login">Prihlasovacie meno alebo e-mail</label>
          <input type="text" id="login" name="login" class="form-control" required autofocus
                 autocomplete="username" autocapitalize="none" spellcheck="false"
                 value="<?= h((string)($_POST['login'] ?? '')) ?>">
        </div>
        <div class="mb-2">
          <div class="d-flex justify-content-between align-items-baseline">
            <label class="form-label" for="password">Heslo</label>
            <a class="hx-auth-link-sm" href="forgot.php">Zabudli ste heslo?</a>
          </div>
          <div class="hx-auth-pw">
            <input type="password" id="password" name="password" class="form-control" required
                   autocomplete="current-password">
            <button type="button" class="hx-auth-eye" data-pw-toggle="password" title="Ukázať heslo"
                    aria-label="Ukázať heslo" aria-pressed="false"><i class="fa-solid fa-eye"></i></button>
          </div>
        </div>
        <button class="hx-auth-submit">Prihlásiť sa <i class="fa-solid fa-arrow-right-to-bracket"></i></button>
      </form>

      <div class="hx-auth-foot"><i class="fa-brands fa-android"></i> <a href="apk.php">Stiahnuť skener pre Android</a>
        · <a href="scan/">Skener v prehliadači</a></div>
      <?php if (registration_open()): ?>
        <div class="hx-auth-foot">Nemáte účet? <a href="register.php">Zaregistrujte spoločnosť</a></div>
      <?php endif; ?>
<?php auth_close();
