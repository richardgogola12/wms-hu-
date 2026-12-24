<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$token = get_str('token') ?: post_str('token');
$row   = PasswordReset::check($token);
$error = '';
$done  = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $row) {
    csrf_verify();
    $res = PasswordReset::complete($token, (string)($_POST['password'] ?? ''),
                                   (string)($_POST['password2'] ?? ''));
    if ($res['ok']) {
        $done = true;
        $username = $res['username'];
    } else {
        $error = $res['message'];
        $row = PasswordReset::check($token);   // mohol medzitým vypršať
    }
}
require __DIR__ . '/../views/auth_shell.php';
auth_open('Nové heslo', 'Nastavenie nového hesla', '');
?>

      <?php if ($done): ?>
        <div class="alert alert-success hx-auth-alert"> Heslo bolo zmenené.
        </div>
        <p class="text-muted" style="font-size:12.5px">
          Prihláste sa menom <strong><?= h($username) ?></strong> a novým heslom.
        </p>
        <a class="hx-auth-submit" href="login.php"> Prejsť na prihlásenie</a>

      <?php elseif (!$row): ?>
        <div class="alert alert-danger hx-auth-alert">
          Odkaz je neplatný, už bol použitý alebo mu vypršala platnosť.
        </div>
        <a class="hx-auth-submit" href="forgot.php">Vyžiadať nový odkaz</a>

      <?php else: ?>
        <?php if ($error): ?>
          <div class="alert alert-danger hx-auth-alert"> <?= h($error) ?>
          </div>
        <?php endif; ?>

        <p class="text-muted" style="font-size:12.5px">
          Účet <strong><?= h((string)$row['username']) ?></strong>
          <?= $row['full_name'] ? '(' . h((string)$row['full_name']) . ')' : '' ?>
        </p>

        <form method="post" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="token" value="<?= h($token) ?>">
          <div class="mb-3">
            <label class="form-label">Nové heslo</label>
            <div class="input-group">
              <span class="input-group-text"></span>
              <input type="password" name="password" class="form-control" required minlength="8"
                     autofocus autocomplete="new-password">
            </div>
            <div class="text-muted" style="font-size:11.5px;margin-top:4px">
              Aspoň 8 znakov, musí obsahovať písmeno aj číslicu.
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">Heslo znova</label>
            <div class="input-group">
              <span class="input-group-text"></span>
              <input type="password" name="password2" class="form-control" required minlength="8"
                     autocomplete="new-password">
            </div>
          </div>
          <button class="hx-auth-submit"> Nastaviť heslo
          </button>
        </form>
      <?php endif; ?>

<?php auth_close();
