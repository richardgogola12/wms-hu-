<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$uid = Auth::id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* Prihlásené zariadenia */
    if ($act === 'sess_revoke') {
        if (Sessions::revoke($uid, post_int('sid'))) {
            Audit::log('USER', $uid, 'SESSION_REVOKE', 'Odhlásené jedno zariadenie');
            flash('success', 'Zariadenie bolo odhlásené.');
        }
        redirect(url('profile') . '#zariadenia');
    }
    if ($act === 'my_export') {
        Audit::log('USER', $uid, 'GDPR_EXPORT', 'Používateľ si stiahol svoje osobné údaje');
        Privacy::download('moje-udaje-' . date('Y-m-d') . '.json', Privacy::userExport($uid));
    }
    if ($act === 'sess_others') {
        $n = Sessions::revokeOthers($uid);
        Audit::log('USER', $uid, 'SESSION_REVOKE', 'Odhlásené všetky ostatné zariadenia (' . $n . ')');
        flash('success', $n > 0 ? 'Odhlásené ostatné zariadenia: ' . $n . '.' : 'Iné prihlásené zariadenia nie sú.');
        redirect(url('profile') . '#zariadenia');
    }

    if ($act === 'profile') {
        $fullName = post_str('full_name');
        $email    = post_str('email');
        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('danger', 'Zadajte platné meno a e-mail.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM users WHERE email = :e AND id <> :i', ['e' => $email, 'i' => $uid]) > 0) {
            flash('danger', 'E-mail už používa iný účet.');
        } else {
            DB::update('users', [
                'full_name'  => $fullName,
                'email'      => $email,
                'phone'      => post_str('phone') ?: null,
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :i', ['i' => $uid]);
            $_SESSION['full_name'] = $fullName;
            Audit::log('USER', $uid, 'UPDATE_PROFILE', 'Úprava vlastného profilu');
            flash('success', 'Profil bol uložený.');
        }
        redirect(url('profile'));
    }

    if ($act === 'password') {
        $old  = (string)($_POST['old_password'] ?? '');
        $new  = (string)($_POST['new_password'] ?? '');
        $new2 = (string)($_POST['new_password2'] ?? '');
        $u = DB::one('SELECT password_hash FROM users WHERE id = :i', ['i' => $uid]);
        if (!$u || !password_verify($old, (string)$u['password_hash'])) {
            flash('danger', 'Súčasné heslo nie je správne.');
        } elseif (($pwErr = PasswordReset::validate($new)) !== '') {
            flash('danger', h($pwErr));
        } elseif ($new !== $new2) {
            flash('danger', 'Nové heslá sa nezhodujú.');
        } else {
            DB::q('UPDATE users SET password_hash = :p, updated_at = NOW() WHERE id = :i',
                  ['p' => password_hash($new, PASSWORD_DEFAULT), 'i' => $uid]);
            Sessions::revokeOthers($uid);   /* aj skenery a ostatné zariadenia */
            /* Po zmene hesla nové id relácie – keby sa niekto k starej
               relácii dostal, zmenou hesla sa od nej odstrihne. */
            session_regenerate_id(true);
            $_SESSION['pw_sig'] = Auth::pwSig($uid);   /* táto relácia platí ďalej, ostatné sa odhlásia */
            Audit::log('USER', $uid, 'CHANGE_PW', 'Zmena vlastného hesla');
            flash('success', 'Heslo bolo zmenené.');
        }
        redirect(url('profile'));
    }
}

$u     = Auth::user();
$perms = $_SESSION['perms'] ?? [];
$permRows = $perms
    ? DB::all('SELECT code, name, module FROM permissions WHERE code IN (' .
              implode(',', array_map(static fn($i) => ':p' . $i, array_keys($perms))) . ') ORDER BY module, code',
              array_combine(array_map(static fn($i) => 'p' . $i, array_keys($perms)), $perms))
    : [];
$byModule = [];
foreach ($permRows as $p) {
    $byModule[$p['module']][] = $p;
}

$myStats = DB::one(
    'SELECT COUNT(*) AS docs,
            COALESCE(SUM(CASE WHEN status = \'POSTED\' THEN 1 ELSE 0 END),0) AS posted
     FROM documents WHERE company_id = :c AND created_by = :u',
    ['c' => $cid, 'u' => $uid]
) ?: ['docs' => 0, 'posted' => 0];
$myMovs = (int)DB::val('SELECT COUNT(*) FROM stock_movements WHERE company_id = :c AND created_by = :u',
                       ['c' => $cid, 'u' => $uid], 0);

$myCompanies = Auth::companies();
$mySessions  = Sessions::list($uid);
$mySessId    = Sessions::currentId();

$PAGE_TITLE = 'Môj profil';
$PAGE_ICON  = 'user';
$PAGE_SUBTITLE = (string)$u['full_name'];
include __DIR__ . '/../views/header.php';
?>
<div class="row g-2">
  <div class="col-lg-5">
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="profile">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-user-gear"></i> Osobné údaje</div>
        <div class="hx-panel-body">
          <div class="mb-r"><label>Prihlasovacie meno</label>
            <input class="form-control" value="<?= h((string)$u['username']) ?>" readonly style="background:#eef2f6"></div>
          <div class="mb-r"><label class="hx-req">Meno a priezvisko</label>
            <input name="full_name" class="form-control" required value="<?= h((string)$u['full_name']) ?>"></div>
          <div class="mb-r"><label class="hx-req">E-mail</label>
            <input type="email" name="email" class="form-control" required value="<?= h((string)$u['email']) ?>"></div>
          <div class="mb-r"><label>Telefón</label>
            <input name="phone" class="form-control" value="<?= h((string)$u['phone']) ?>"></div>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť profil</button>
        </div>
      </div>
    </form>

    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="password">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-key"></i> Zmena hesla</div>
        <div class="hx-panel-body">
          <div class="mb-r"><label class="hx-req">Súčasné heslo</label>
            <input type="password" name="old_password" class="form-control" required></div>
          <div class="mb-r"><label class="hx-req">Nové heslo (min. 8 znakov)</label>
            <input type="password" name="new_password" class="form-control" required minlength="8"></div>
          <div class="mb-r"><label class="hx-req">Nové heslo znova</label>
            <input type="password" name="new_password2" class="form-control" required minlength="8"></div>
          <button class="btn btn-sm btn-warning"><i class="fa-solid fa-user-shield"></i> Zmeniť heslo</button>
        </div>
      </div>
    </form>

    <div class="row g-2">
      <div class="col-4"><div class="hx-kpi"><span class="k-label">Moje doklady</span><span class="k-value" style="font-size:18px"><?= (int)$myStats['docs'] ?></span></div></div>
      <div class="col-4"><div class="hx-kpi k-green"><span class="k-label">Realizované</span><span class="k-value" style="font-size:18px"><?= (int)$myStats['posted'] ?></span></div></div>
      <div class="col-4"><div class="hx-kpi k-amber"><span class="k-label">Pohyby</span><span class="k-value" style="font-size:18px"><?= $myMovs ?></span></div></div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="hx-panel" id="zariadenia">
      <div class="hx-panel-head d-flex align-items-center">
        <span><i class="fa-solid fa-display"></i> Prihlásené zariadenia</span>
        <?php if (count($mySessions) > 1): ?>
          <form method="post" class="ms-auto" onsubmit="return confirm('Odhlásiť všetky ostatné zariadenia? Toto zostane prihlásené.');">
            <?= csrf_field() ?><input type="hidden" name="act" value="sess_others">
            <button class="hx-btn hx-btn-line hx-btn-sm hx-btn-danger"><i class="fa-solid fa-right-from-bracket"></i> Odhlásiť všade inde</button>
          </form>
        <?php endif; ?>
      </div>
      <?php if (!Sessions::ready()): ?>
        <div class="hx-panel-body text-muted">Zoznam sa zobrazí po dorovnaní databázy (Aktualizácia systému alebo install/wms.sql).</div>
      <?php else: ?>
      <div class="hx-sess">
        <?php foreach ($mySessions as $se): $me = (int)$se['id'] === $mySessId; ?>
          <div class="hx-sess-row<?= $me ? ' me' : '' ?>">
            <i class="fa-solid fa-<?= $se['kind'] === 'TERMINAL' ? 'barcode' : (preg_match('/Android|iPhone|iPad/', (string)$se['user_agent']) ? 'mobile-screen' : 'desktop') ?>"></i>
            <div class="hx-sess-main">
              <b><?= h(Sessions::describe((string)$se['user_agent'])) ?><?= $se['kind'] === 'TERMINAL' ? ' · terminál' : '' ?></b>
              <span>IP <?= h((string)$se['ip_address']) ?> · prihlásené <?= h(fmt_datetime((string)$se['created_at'])) ?>
                · naposledy <?= h(fmt_datetime((string)$se['last_seen_at'])) ?></span>
            </div>
            <?php if ($me): ?>
              <span class="hx-sess-me">toto zariadenie</span>
            <?php else: ?>
              <form method="post">
                <?= csrf_field() ?><input type="hidden" name="act" value="sess_revoke">
                <input type="hidden" name="sid" value="<?= (int)$se['id'] ?>">
                <button class="hx-btn hx-btn-line hx-btn-sm">Odhlásiť</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
        <?php if (!$mySessions): ?>
          <div class="hx-panel-body text-muted">Žiadne iné prihlásenia.</div>
        <?php endif; ?>
      </div>
      <div class="hx-panel-body text-muted small pt-0">
        Nepoznáte niektoré zariadenie? Odhláste ho a zmeňte si heslo – zmena hesla odhlási všetky zariadenia okrem tohto.
      </div>
      <?php endif; ?>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-user-shield"></i> Moje osobné údaje</div>
      <div class="hx-panel-body d-flex align-items-center gap-3">
        <div class="flex-grow-1 text-muted" style="font-size:14px">
          Stiahnite si všetko, čo o vás systém vie – účet, firmy, prihlásenia a záznamy o vašej práci.
          Ako s údajmi zaobchádzame, popisuje stránka <a href="legal.php?d=privacy">Ochrana osobných údajov</a>.
        </div>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="my_export">
          <button class="hx-btn hx-btn-line hx-btn-sm"><i class="fa-solid fa-download"></i> Stiahnuť moje údaje</button></form>
      </div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-city"></i> Prístup do spoločností</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr><th style="width:90px">Kód</th><th>Spoločnosť</th><th style="width:160px">Rola</th><th style="width:90px"></th></tr></thead>
          <tbody>
          <?php foreach ($myCompanies as $c): ?>
            <tr <?= (int)$c['id'] === $cid ? 'style="background:#cfe3f5"' : '' ?>>
              <td><strong><?= h($c['code']) ?></strong></td>
              <td><?= h($c['name']) ?></td>
              <td><?= h((string)$c['role_name']) ?></td>
              <td><?php if ((int)$c['id'] !== $cid): ?>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= h(switch_company_url((int)$c['id'])) ?>">
                  <i class="fa-solid fa-right-left"></i> Prepnúť</a>
              <?php else: ?><span class="hx-status st-posted">Aktuálna</span><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-shield-halved"></i> Moje oprávnenia v tejto spoločnosti
        <span class="ms-auto"><?= h(Auth::roleName()) ?></span></div>
      <div class="hx-panel-body">
        <?php if (!$byModule): ?>
          <div class="hx-empty">Nemáte pridelené žiadne oprávnenia.</div>
        <?php endif; ?>
        <?php foreach ($byModule as $module => $ps): ?>
          <fieldset class="hx-fieldset"><legend><?= h($module) ?></legend>
            <div class="row">
              <?php foreach ($ps as $p): ?>
                <div class="col-md-6" style="font-size:12px">
                  <i class="fa-solid fa-circle-check text-success"></i> <?= h($p['name']) ?>
                  <small class="text-muted">(<?= h($p['code']) ?>)</small>
                </div>
              <?php endforeach; ?>
            </div>
          </fieldset>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
