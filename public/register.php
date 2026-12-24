<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

if (!cfg('app.allow_register')) {
    die('Registrácia je vypnutá.');
}
if (Auth::check()) {
    redirect(url('dashboard'));
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $res = Auth::register($_POST);
    if ($res['ok']) {
        flash('success', 'Registrácia prebehla úspešne. Môžete sa prihlásiť.');
        redirect('login.php');
    }
    $error = $res['error'] ?? 'Neznáma chyba.';
}
$v = static fn(string $k): string => h((string)($_POST[$k] ?? ''));
require __DIR__ . '/../views/auth_shell.php';
auth_open('Registrácia', 'Registrácia spoločnosti', 'Vytvorí sa spoločnosť, hlavný sklad, číselné rady a účet administrátora.', true);
?>
      <?php if ($error): ?>
        <div class="alert alert-danger hx-auth-alert"><i class="bi bi-exclamation-triangle"></i> <?= h($error) ?></div>
      <?php endif; ?>

      <form method="post">
        <?= csrf_field() ?>

        <fieldset class="hx-fieldset">
          <legend>Spoločnosť</legend>
          <div class="row">
            <div class="col-md-4 mb-r">
              <label class="hx-req">Kód</label>
              <input type="text" name="company_code" class="form-control" required maxlength="20"
                     placeholder="FIRMA1" style="text-transform:uppercase" value="<?= $v('company_code') ?>">
            </div>
            <div class="col-md-8 mb-r">
              <label class="hx-req">Názov spoločnosti</label>
              <input type="text" name="company_name" class="form-control" required maxlength="150" value="<?= $v('company_name') ?>">
            </div>
            <div class="col-md-4 mb-r"><label>IČO</label><input type="text" name="ico" class="form-control" value="<?= $v('ico') ?>"></div>
            <div class="col-md-4 mb-r"><label>DIČ</label><input type="text" name="dic" class="form-control" value="<?= $v('dic') ?>"></div>
            <div class="col-md-4 mb-r"><label>Mesto</label><input type="text" name="city" class="form-control" value="<?= $v('city') ?>"></div>
          </div>
        </fieldset>

        <fieldset class="hx-fieldset">
          <legend>Administrátorský účet</legend>
          <div class="row">
            <div class="col-md-6 mb-r">
              <label class="hx-req">Meno a priezvisko</label>
              <input type="text" name="full_name" class="form-control" required value="<?= $v('full_name') ?>">
            </div>
            <div class="col-md-6 mb-r">
              <label class="hx-req">E-mail</label>
              <input type="email" name="email" class="form-control" required value="<?= $v('email') ?>">
            </div>
            <div class="col-md-4 mb-r">
              <label class="hx-req">Prihlasovacie meno</label>
              <input type="text" name="username" class="form-control" required value="<?= $v('username') ?>">
            </div>
            <div class="col-md-4 mb-r">
              <label class="hx-req">Heslo</label>
              <input type="password" name="password" class="form-control" required minlength="8">
            </div>
            <div class="col-md-4 mb-r">
              <label class="hx-req">Heslo znova</label>
              <input type="password" name="password2" class="form-control" required minlength="8">
            </div>
          </div>
        </fieldset>

        <button class="hx-auth-submit">
          <i class="bi bi-check2-circle"></i> Zaregistrovať
        </button>
      </form>
            <div class="hx-auth-foot">Už máte účet? <a href="login.php">Prihlásiť sa</a></div>
<?php auth_close();
