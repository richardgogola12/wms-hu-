<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$uid = Auth::id();

$roles = DB::all(
    'SELECT id, code, name FROM roles WHERE company_id IS NULL OR company_id = :c ORDER BY is_system DESC, name',
    ['c' => $cid]
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('admin.users');
    $act = post_str('act');

    /* ---------- nový používateľ v spoločnosti ---------- */
    if ($act === 'create') {
        $username = post_str('username');
        $email    = post_str('email');
        $fullName = post_str('full_name');
        $pass     = (string)($_POST['password'] ?? '');
        $roleId   = post_int('role_id');

        $roleOk = (int)DB::val('SELECT COUNT(*) FROM roles WHERE id = :r AND (company_id IS NULL OR company_id = :c)',
                               ['r' => $roleId, 'c' => $cid]);
        if ($username === '' || $email === '' || $fullName === '' || !$roleOk) {
            flash('danger', 'Vyplňte všetky polia a vyberte platnú rolu.');
        } elseif (($pwErr = PasswordReset::validate($pass)) !== '') {
            flash('danger', h($pwErr));
        } elseif ((int)DB::val('SELECT COUNT(*) FROM users WHERE username = :u', ['u' => $username]) > 0) {
            flash('danger', 'Prihlasovacie meno je už obsadené.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM users WHERE email = :e', ['e' => $email]) > 0) {
            flash('danger', 'E-mail je už registrovaný.');
        } else {   /* účtov môže byť koľkokoľvek – licencia ráta súčasne prihlásených */
            DB::begin();
            try {
                $newId = DB::insert('users', [
                    'username'      => $username,
                    'email'         => $email,
                    'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
                    'full_name'     => $fullName,
                    'phone'         => post_str('phone') ?: null,
                    'is_active'     => 1,
                    'is_superadmin' => 0,
                ]);
                DB::insert('user_companies', [
                    'user_id' => $newId, 'company_id' => $cid, 'role_id' => $roleId, 'is_default' => 1,
                ]);
                DB::commit();
                Audit::log('USER', $newId, 'CREATE', 'Vytvorenie používateľa ' . $username);
                flash('success', 'Používateľ bol vytvorený.');
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Chyba: ' . h($e->getMessage()));
            }
        }
        redirect(url('users'));
    }

    /* ---------- pripojenie existujúceho používateľa ---------- */
    if ($act === 'attach') {
        $login  = post_str('login');
        $roleId = post_int('role_id');
        /* Správca smie do svojej spoločnosti pridať len používateľa,
           ktorý zatiaľ nikam nepatrí – teda účet vytvorený na pozvanie.
           Kedysi sa hľadalo naslepo v celej databáze: stačilo zadať
           prihlasovacie meno superadmina, pridať si ho a hneď nato mu
           cez „Reset hesla" heslo prepísať. Dva kliky a cudzí systém. */
        $u = DB::one(
            'SELECT u.id, u.username, u.is_superadmin,
                    (SELECT COUNT(*) FROM user_companies uc WHERE uc.user_id = u.id) AS firiem
               FROM users u
              WHERE u.username = :l OR u.email = :l2',
            ['l' => $login, 'l2' => $login]
        );
        if ($u && ((int)$u['is_superadmin'] === 1 || (int)$u['firiem'] > 0)) {
            flash('danger', 'Tento účet už patrí inej spoločnosti. '
                . 'Požiadajte správcu systému, aby vám ho sprístupnil.');
            redirect(url('users'));
        }
        $roleOk = (int)DB::val('SELECT COUNT(*) FROM roles WHERE id = :r AND (company_id IS NULL OR company_id = :c)',
                               ['r' => $roleId, 'c' => $cid]);
        if (!$u) {
            flash('danger', 'Používateľ nebol nájdený.');
        } elseif (!$roleOk) {
            flash('danger', 'Neplatná rola.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                               ['u' => $u['id'], 'c' => $cid]) > 0) {
            flash('warning', 'Používateľ už má prístup do tejto spoločnosti.');
        } else {
            DB::insert('user_companies', [
                'user_id' => (int)$u['id'], 'company_id' => $cid, 'role_id' => $roleId, 'is_default' => 0,
            ]);
            Audit::log('USER', (int)$u['id'], 'ATTACH', 'Pridanie používateľa ' . $u['username'] . ' do spoločnosti');
            flash('success', 'Používateľ bol pridaný do spoločnosti.');
        }
        redirect(url('users'));
    }

    /* ---------- zmena roly ---------- */
    if ($act === 'setrole') {
        $userId = post_int('user_id');
        $roleId = post_int('role_id');
        $roleOk = (int)DB::val('SELECT COUNT(*) FROM roles WHERE id = :r AND (company_id IS NULL OR company_id = :c)',
                               ['r' => $roleId, 'c' => $cid]);
        if ($roleOk) {
            DB::q('UPDATE user_companies SET role_id = :r WHERE user_id = :u AND company_id = :c',
                  ['r' => $roleId, 'u' => $userId, 'c' => $cid]);
            Audit::log('USER', $userId, 'SET_ROLE', 'Zmena roly používateľa');
            flash('success', 'Rola bola zmenená.');
            if ($userId === $uid) {
                Auth::switchCompany($cid);   // obnoví práva v session
            }
        }
        redirect(url('users'));
    }

    /* ---------- aktivácia / blokovanie ---------- */
    if ($act === 'toggle') {
        $userId = post_int('user_id');
        if ($userId === $uid) {
            flash('warning', 'Nemôžete zablokovať sám seba.');
        } else {
            $member = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                                   ['u' => $userId, 'c' => $cid]);
            /* Blokovanie platí pre celý účet, nie len pre túto firmu. Kto je
               aj v inej firme (alebo je správca systému), toho môže zablokovať
               len správca systému – správca firmy ho môže z firmy odobrať. */
            $tUser   = DB::one('SELECT is_superadmin FROM users WHERE id = :u', ['u' => $userId]);
            $others  = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id <> :c',
                                    ['u' => $userId, 'c' => $cid], 0);
            if ($member && !Auth::isSuperadmin() && ((int)($tUser['is_superadmin'] ?? 0) === 1 || $others > 0)) {
                flash('danger', 'Používateľ pracuje aj v inej firme – zablokovať ho môže len správca systému. '
                    . 'Z vašej firmy ho môžete odobrať.');
                redirect(url('users'));
            }
            if ($member) {
                DB::q('UPDATE users SET is_active = 1 - is_active WHERE id = :u', ['u' => $userId]);
                Audit::log('USER', $userId, 'TOGGLE', 'Zmena aktivity používateľa');
                flash('success', 'Stav používateľa bol zmenený.');
            }
        }
        redirect(url('users'));
    }

    /* ---------- pridelenie skladov ---------- */
    if ($act === 'warehouses') {
        $userId = post_int('user_id');
        $member = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                               ['u' => $userId, 'c' => $cid]);
        if (!$member) {
            flash('danger', 'Používateľ nepatrí do tejto spoločnosti.');
            redirect(url('users'));
        }
        $picked = array_map('intval', array_keys((array)($_POST['wh'] ?? [])));
        /* overíme, že sklady patria tejto spoločnosti */
        $valid = [];
        foreach ($picked as $w) {
            if ((int)DB::val('SELECT COUNT(*) FROM warehouses WHERE id = :i AND company_id = :c',
                             ['i' => $w, 'c' => $cid])) {
                $valid[] = $w;
            }
        }
        DB::begin();
        try {
            DB::q('DELETE FROM user_warehouses WHERE user_id = :u AND company_id = :c',
                  ['u' => $userId, 'c' => $cid]);
            foreach ($valid as $w) {
                DB::insert('user_warehouses', ['user_id' => $userId, 'company_id' => $cid, 'warehouse_id' => $w]);
            }
            DB::q('UPDATE user_companies SET restrict_warehouses = :r
                   WHERE user_id = :u AND company_id = :c',
                  ['r' => $valid ? 1 : 0, 'u' => $userId, 'c' => $cid]);
            DB::commit();
            Auth::clearWarehouseCache();
            Audit::log('USER', $userId, 'WAREHOUSES',
                       $valid ? 'Obmedzenie na sklady: ' . count($valid) : 'Prístup na všetky sklady');
            flash('success', $valid
                ? 'Používateľ má prístup na <b>' . count($valid) . '</b> vybraných skladov.'
                : 'Používateľ má prístup na <b>všetky</b> sklady spoločnosti.');
        } catch (Throwable $e) {
            DB::rollback();
            flash('danger', 'Uloženie zlyhalo: ' . h($e->getMessage()));
        }
        redirect(url('users'));
    }

    /* ---------- odblokovanie účtu ---------- */
    if ($act === 'unlock') {
        $userId = post_int('user_id');
        $member = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                               ['u' => $userId, 'c' => $cid]);
        if ($member) {
            DB::q('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = :u', ['u' => $userId]);
            Audit::log('USER', $userId, 'UNLOCK', 'Odblokovanie účtu administrátorom');
            flash('success', 'Účet bol odblokovaný.');
        }
        redirect(url('users'));
    }

    /* ---------- reset hesla ---------- */
    if ($act === 'resetpw') {
        $userId = post_int('user_id');
        $pass   = (string)($_POST['new_password'] ?? '');
        /* Heslo smie správca prepísať len tomu, kto patrí do jeho
           spoločnosti a NIKAM INAM. Superadmina ani človeka, ktorý
           pracuje aj pre inú firmu, nie – inak by si cez neho otvoril
           dvere aj tam. */
        $cudzi = (int)DB::val(
            'SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id <> :c',
            ['u' => $userId, 'c' => $cid], 0
        );
        $super = (int)DB::val('SELECT is_superadmin FROM users WHERE id = :u',
                              ['u' => $userId], 0);
        $member = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                               ['u' => $userId, 'c' => $cid]);
        if (($pwErr = PasswordReset::validate($pass)) !== '') {
            flash('danger', h($pwErr));
        } elseif ($super || $cudzi > 0) {
            flash('danger', 'Tomuto používateľovi heslo meniť nemôžete – '
                . 'pracuje aj pre inú spoločnosť. Nech použije „Zabudnuté heslo".');
        } elseif ($member) {
            DB::q('UPDATE users SET password_hash = :p, failed_logins = 0 WHERE id = :u',
                  ['p' => password_hash($pass, PASSWORD_DEFAULT), 'u' => $userId]);
            Sessions::revokeAll($userId);
            Audit::log('USER', $userId, 'RESET_PW', 'Reset hesla administrátorom');
            flash('success', 'Heslo bolo zmenené.');
        }
        redirect(url('users'));
    }

    /* ---------- odobratie zo spoločnosti ---------- */
    /* ---------- PIN do skenera: obnoviť na predvolený 1111 ---------- */
    if ($act === 'scanpin_reset') {
        $userId = post_int('user_id');
        $member = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                               ['u' => $userId, 'c' => $cid], 0);
        $super  = (int)DB::val('SELECT is_superadmin FROM users WHERE id = :u', ['u' => $userId], 0);
        if (!$member || ($super && !Auth::isSuperadmin())) {
            flash('danger', 'Tomuto používateľovi PIN obnoviť nemôžete.');
        } elseif (!ScanPin::ready()) {
            flash('warning', 'Najprv treba dorovnať databázu (Aktualizácia systému).');
        } else {
            ScanPin::reset($userId);
            flash('success', 'PIN do skenera je obnovený na ' . ScanPin::DEFAULT . ' (a odblokovaný). Pri prvom prihlásení ho skener vyzve na zmenu.');
        }
        redirect(url('users'));
    }

    /* ---------- čo smie v skeneri ---------- */
    if ($act === 'scanrights') {
        $userId = post_int('user_id');
        $member = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                               ['u' => $userId, 'c' => $cid], 0);
        if (!$member) {
            flash('danger', 'Používateľ nepatrí do tejto spoločnosti.');
        } elseif (!Scanners::ready()) {
            flash('warning', 'Najprv treba dorovnať databázu (Aktualizácia systému).');
        } else {
            $mode = post_str('mode');
            $fns  = array_map('strval', (array)($_POST['fn'] ?? []));
            Scanners::saveRights($userId, $cid, $mode === 'role' ? null : $fns);
            Audit::log('USER', $userId, 'SCAN_RIGHTS', $mode === 'role' ? 'Skener: podľa roly'
                : 'Skener: ' . ($fns ? implode(', ', $fns) : 'žiadna činnosť'));
            flash('success', 'Nastavenie skenera bolo uložené.');
        }
        redirect(url('users'));
    }

    /* ---------- osobné údaje (GDPR) a prihlásenia ---------- */
    if (in_array($act, ['gdpr_export', 'gdpr_anon', 'sess_all'], true)) {
        $userId = post_int('user_id');
        $deny = Privacy::userDenied($userId);
        if ($deny !== '') {
            flash('danger', h($deny));
            redirect(url('users'));
        }
        if ($act === 'gdpr_export') {
            Audit::log('USER', $userId, 'GDPR_EXPORT', 'Export osobných údajov používateľa');
            Privacy::download('osobne-udaje-pouzivatel-' . $userId . '-' . date('Y-m-d') . '.json',
                              Privacy::userExport($userId));
        }
        if ($act === 'sess_all') {
            $n = Sessions::revokeAll($userId);
            Audit::log('USER', $userId, 'SESSION_REVOKE', 'Správca odhlásil všetky zariadenia (' . $n . ')');
            flash('success', 'Používateľ bol odhlásený zo všetkých zariadení (' . $n . ').');
            redirect(url('users'));
        }
        /* anonymizácia – treba opísať prihlasovacie meno, aby sa to nestalo omylom */
        $uname = (string)DB::val('SELECT username FROM users WHERE id = :u', ['u' => $userId], '');
        if (post_str('confirm_name') !== $uname) {
            flash('danger', 'Prihlasovacie meno na potvrdenie nesedí – nič sa nezmenilo.');
        } else {
            try {
                Privacy::userAnonymize($userId);
                flash('success', 'Osobné údaje používateľa boli anonymizované. Doklady a záznamy o práci zostali.');
            } catch (RuntimeException $e) {
                flash('danger', h($e->getMessage()));
            }
        }
        redirect(url('users'));
    }

    if ($act === 'detach') {
        $userId = post_int('user_id');
        if ($userId === $uid) {
            flash('warning', 'Nemôžete odobrať sám seba.');
        } else {
            DB::q('DELETE FROM user_companies WHERE user_id = :u AND company_id = :c', ['u' => $userId, 'c' => $cid]);
            /* Pridelené sklady tejto firmy idú preč tiež – inak by sa po
               opätovnom pridaní nečakane vrátilo staré obmedzenie. */
            DB::q('DELETE FROM user_warehouses WHERE user_id = :u AND company_id = :c', ['u' => $userId, 'c' => $cid]);
            Audit::log('USER', $userId, 'DETACH', 'Odobratie prístupu do spoločnosti');
            flash('success', 'Prístup do spoločnosti bol odobratý.');
        }
        redirect(url('users'));
    }
}

$rows = DB::all(
    'SELECT u.id, u.username, u.email, u.full_name, u.phone, u.is_active, u.last_login_at, u.created_at,
            u.locked_until, u.failed_logins,
            r.id AS role_id, r.name AS role_name,
            (SELECT COUNT(*) FROM documents d WHERE d.created_by = u.id AND d.company_id = :c2) AS doc_count
     FROM user_companies uc
     JOIN users u ON u.id = uc.user_id
     JOIN roles r ON r.id = uc.role_id
     WHERE uc.company_id = :c ORDER BY u.full_name',
    ['c' => $cid, 'c2' => $cid]
);

$PAGE_TITLE = 'Používatelia';
$PAGE_ICON  = 'id-badge';
$PAGE_SUBTITLE = (string)($_SESSION['company_name'] ?? '');
$RIBBON['actions'] = [['Používateľ', [
    ['user-plus', "Nový\npoužívateľ", '#', 'big', null, 'bsmodal' => 'newUserModal'],
    ['link', 'Pridať existujúceho', '#', 'small', null, 'bsmodal' => 'attachModal'],
]]];
$RIBBON['new'] = '';
include __DIR__ . '/../views/header.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid">
    <thead><tr>
      <th style="width:130px">Prihlas. meno</th><th>Meno a priezvisko</th><th style="width:190px">E-mail</th>
      <th style="width:120px">Telefón</th><th style="width:190px">Rola v spoločnosti</th>
      <th style="width:80px" class="hx-num">Dokladov</th>
      <th style="width:130px">Posledné prihlásenie</th><th style="width:90px">Stav</th><th style="width:130px">Akcie</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><strong><?= h($r['username']) ?></strong></td>
        <td><?= h($r['full_name']) ?><?= (int)$r['id'] === $uid ? ' <small class="text-muted">(vy)</small>' : '' ?></td>
        <td><?= h($r['email']) ?></td>
        <td><?= h((string)$r['phone']) ?></td>
        <td>
          <form method="post" style="display:flex;gap:3px">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="setrole">
            <input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
            <select name="role_id" class="hx-sel form-select form-select-sm py-0" style="font-size:11.5px" data-autosubmit>
              <?php foreach ($roles as $ro): ?>
                <option value="<?= (int)$ro['id'] ?>" <?= (int)$r['role_id'] === (int)$ro['id'] ? 'selected' : '' ?>>
                  <?= h($ro['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </form>
        </td>
        <td class="hx-num"><?= (int)$r['doc_count'] ?></td>
        <td><?= h(fmt_datetime($r['last_login_at'])) ?: '—' ?></td>
        <td>
          <?= (int)$r['is_active'] ? '<span class="hx-status st-posted">Aktívny</span>' : '<span class="hx-status st-cancelled">Blokovaný</span>' ?>
          <?php if (!empty($r['locked_until']) && strtotime((string)$r['locked_until']) > time()): ?>
            <span class="hx-status st-cancelled" title="Zablokovaný po neúspešných prihláseniach do <?= h(fmt_datetime($r['locked_until'])) ?>">
              <i class="fa-solid fa-lock"></i> zamknutý</span>
          <?php elseif ((int)$r['failed_logins'] > 0): ?>
            <span class="text-muted" style="font-size:11px"><?= (int)$r['failed_logins'] ?> zlyhaní</span>
          <?php endif; ?>
          <?php
          $whCount = (int)DB::val('SELECT COUNT(*) FROM user_warehouses WHERE user_id = :u AND company_id = :c',
                                  ['u' => (int)$r['id'], 'c' => $cid], 0);
          if ($whCount > 0): ?>
            <span class="badge bg-info text-dark" title="Obmedzený prístup na sklady">
              <i class="fa-solid fa-warehouse"></i> <?= $whCount ?></span>
          <?php endif; ?>
        </td>
        <td>
          <button type="submit" form="tgl<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-secondary py-0 px-1"
                  title="Aktivovať / blokovať"><i class="fa-solid fa-power-off"></i></button>
          <button class="btn btn-sm btn-outline-primary py-0 px-1" data-bs-toggle="modal"
                  data-bs-target="#whModal<?= (int)$r['id'] ?>" title="Prístup na sklady">
            <i class="fa-solid fa-warehouse"></i></button>
          <button class="btn btn-sm btn-outline-warning py-0 px-1" data-bs-toggle="modal"
                  data-bs-target="#pwModal<?= (int)$r['id'] ?>" title="Reset hesla"><i class="fa-solid fa-key"></i></button>
          <?php if (!empty($r['locked_until']) && strtotime((string)$r['locked_until']) > time()): ?>
            <button type="submit" form="unl<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-success py-0 px-1"
                    title="Odblokovať účet"><i class="fa-solid fa-lock-open"></i></button>
          <?php endif; ?>
          <button class="btn btn-sm btn-outline-secondary py-0 px-1" data-bs-toggle="modal"
                  data-bs-target="#scModal<?= (int)$r['id'] ?>" title="Čo smie v skeneri">
            <i class="fa-solid fa-barcode"></i></button>
          <button class="btn btn-sm btn-outline-secondary py-0 px-1" data-bs-toggle="modal"
                  data-bs-target="#gdModal<?= (int)$r['id'] ?>" title="Osobné údaje a prihlásenia">
            <i class="fa-solid fa-user-shield"></i></button>
          <?php if ((int)$r['id'] !== $uid): ?>
            <button type="submit" form="det<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                    data-confirm="Odobrať prístup používateľovi <?= h($r['username']) ?>?" title="Odobrať zo spoločnosti">
              <i class="fa-solid fa-user-minus"></i></button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php foreach ($rows as $r): ?>
  <form method="post" id="unl<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="unlock"><input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>"></form>
  <form method="post" id="tgl<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="toggle"><input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>"></form>
  <form method="post" id="det<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="detach"><input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>"></form>

  <!-- prístup na sklady -->
  <?php
  $allWh = DB::all('SELECT id, code, name FROM warehouses WHERE company_id = :c AND is_active = 1 ORDER BY code',
                   ['c' => $cid]);
  $userWh = [];
  foreach (DB::all('SELECT warehouse_id FROM user_warehouses WHERE user_id = :u AND company_id = :c',
                   ['u' => (int)$r['id'], 'c' => $cid]) as $x) {
      $userWh[(int)$x['warehouse_id']] = true;
  }
  ?>
  <div class="modal fade" id="whModal<?= (int)$r['id'] ?>" tabindex="-1"><div class="modal-dialog">
    <form method="post" class="modal-content hx-form"><?= csrf_field() ?>
      <input type="hidden" name="act" value="warehouses">
      <input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
      <div class="modal-header py-2">
        <h6 class="modal-title"><i class="fa-solid fa-warehouse"></i>
          Prístup na sklady – <?= h((string)$r['full_name']) ?></h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px">
          <strong>Nezaškrtnutý ani jeden sklad = prístup na všetky.</strong>
          Len čo zaškrtnete konkrétne, používateľ uvidí výhradne ich –
          v dokladoch, zásobách, pohyboch, inventúrach, objednávkach aj v termináli.
        </p>
        <?php if (!$allWh): ?>
          <div class="alert alert-warning py-2 mb-0" style="font-size:12px">
            Spoločnosť nemá žiadny aktívny sklad.</div>
        <?php endif; ?>
        <?php foreach ($allWh as $w): ?>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="wh[<?= (int)$w['id'] ?>]" value="1"
                   id="wh<?= (int)$r['id'] ?>_<?= (int)$w['id'] ?>"
                   <?= isset($userWh[(int)$w['id']]) ? 'checked' : '' ?>>
            <label class="form-check-label" for="wh<?= (int)$r['id'] ?>_<?= (int)$w['id'] ?>">
              <strong><?= h((string)$w['code']) ?></strong> – <?= h((string)$w['name']) ?></label>
          </div>
        <?php endforeach; ?>
        <?php if ($userWh): ?>
          <div class="alert alert-info py-2 mt-2 mb-0" style="font-size:12px">
            <i class="fa-solid fa-circle-info"></i> Používateľ je teraz obmedzený na
            <?= count($userWh) ?> skladov. Zrušením všetkých zaškrtnutí mu vrátite prístup na všetky.
          </div>
        <?php endif; ?>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Späť</button>
        <button class="btn btn-sm btn-primary"><i class="fa-solid fa-floppy-disk"></i> Uložiť</button></div>
    </form></div></div>

  <?php $scByRole = Scanners::byRole((int)$r['id'], $cid);
        $scFns    = Scanners::rightsOf((int)$r['id'], $cid); ?>
  <div class="modal fade" id="scModal<?= (int)$r['id'] ?>" tabindex="-1">
    <div class="modal-dialog"><form method="post" class="modal-content hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="scanrights">
      <input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
      <div class="modal-header py-2"><h6 class="modal-title">Skener – <?= h($r['full_name']) ?></h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body hx-scr">
        <label class="hx-scr-mode"><input type="radio" name="mode" value="role" <?= $scByRole ? 'checked' : '' ?>>
          <span><b>Podľa roly</b> – v skeneri smie všetko, čo mu dovoľuje rola <?= h($r['role_name']) ?>.</span></label>
        <label class="hx-scr-mode"><input type="radio" name="mode" value="custom" <?= $scByRole ? '' : 'checked' ?>>
          <span><b>Len vybrané činnosti</b> (rola platí stále – toto ju môže len zúžiť):</span></label>
        <div class="hx-scr-fns">
          <?php foreach (Scanners::FUNCTIONS as $fk => [$fl, $fd]): ?>
            <label><input type="checkbox" name="fn[]" value="<?= h($fk) ?>" <?= in_array($fk, $scFns, true) ? 'checked' : '' ?>
                          onchange="this.form.mode[1].checked = true">
              <span><b><?= h($fl) ?></b><small><?= h($fd) ?></small></span></label>
          <?php endforeach; ?>
        </div>
        <div class="text-muted small mt-2">Bez jedinej zaškrtnutej činnosti sa používateľ do skenera neprihlási.</div>
        <?php if (ScanPin::ready()): $pinU = DB::one('SELECT scan_pin_hash, scan_pin_fails FROM users WHERE id = :i', ['i' => (int)$r['id']]) ?: []; ?>
          <hr class="my-2">
          <div class="d-flex align-items-center gap-2 flex-wrap">
            <div class="flex-grow-1"><b>PIN do skenera</b> (4 číslice namiesto hesla):
              <?= ScanPin::locked($pinU) ? '<span class="text-danger fw-semibold">zablokovaný po chybných pokusoch</span>'
                  : (ScanPin::isDefault($pinU) ? 'predvolený <code>' . ScanPin::DEFAULT . '</code> – pri prihlásení ho skener vyzve na zmenu'
                  : 'vlastný (nastavil si ho sám)') ?>
              <?= ScanPin::enabled() ? '' : '<br><span class="text-muted">Prihlasovanie PINom je v systéme vypnuté (Sklad → Skenery).</span>' ?></div>
            <button type="submit" form="pinReset<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-secondary"
                    onclick="return confirm('Obnoviť PIN na <?= ScanPin::DEFAULT ?>?')"><i class="fa-solid fa-rotate-left"></i> Obnoviť na <?= ScanPin::DEFAULT ?></button>
          </div>
        <?php endif; ?>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Zrušiť</button>
        <button class="btn btn-sm btn-primary"><i class="fa-solid fa-floppy-disk"></i> Uložiť</button>
      </div>
    </form></div>
  </div>

  <form method="post" id="pinReset<?= (int)$r['id'] ?>" class="d-none"><?= csrf_field() ?>
    <input type="hidden" name="act" value="scanpin_reset"><input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>"></form>
  <?php $gdDeny = Privacy::userDenied((int)$r['id']); ?>
  <div class="modal fade" id="gdModal<?= (int)$r['id'] ?>" tabindex="-1">
    <div class="modal-dialog"><div class="modal-content hx-form">
      <div class="modal-header py-2"><h6 class="modal-title">Osobné údaje – <?= h($r['full_name']) ?></h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <?php if ($gdDeny !== ''): ?>
          <div class="alert alert-secondary mb-0"><?= h($gdDeny) ?></div>
        <?php else: ?>
          <div class="hx-gd-row">
            <div><b>Export údajov</b><span>Všetko, čo o používateľovi systém vie (účet, firmy, prihlásenia,
              auditný denník) v súbore JSON – na žiadosť dotknutej osoby.</span></div>
            <form method="post"><?= csrf_field() ?>
              <input type="hidden" name="act" value="gdpr_export"><input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
              <button class="hx-btn hx-btn-line hx-btn-sm"><i class="fa-solid fa-download"></i> Stiahnuť</button></form>
          </div>
          <div class="hx-gd-row">
            <div><b>Odhlásiť zo všetkých zariadení</b><span>Napríklad pri stratenom termináli alebo telefóne.</span></div>
            <form method="post"><?= csrf_field() ?>
              <input type="hidden" name="act" value="sess_all"><input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
              <button class="hx-btn hx-btn-line hx-btn-sm"><i class="fa-solid fa-right-from-bracket"></i> Odhlásiť</button></form>
          </div>
          <?php if ((int)$r['id'] !== $uid): ?>
          <form method="post" class="hx-gd-danger">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="gdpr_anon"><input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
            <b>Anonymizovať používateľa</b>
            <span>Meno, e-mail a telefón sa nahradia, IP adresy zmiznú, účet sa zablokuje. Doklady a záznamy
              o práci zostanú pod menom „Anonymizovaný používateľ". <b>Nedá sa vrátiť.</b></span>
            <label class="mt-2">Na potvrdenie opíšte prihlasovacie meno <code><?= h($r['username']) ?></code></label>
            <div class="d-flex gap-2">
              <input type="text" name="confirm_name" class="form-control form-control-sm" autocomplete="off" required>
              <button class="hx-btn hx-btn-line hx-btn-sm hx-btn-danger">Anonymizovať</button>
            </div>
          </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div></div>
  </div>

  <div class="modal fade" id="pwModal<?= (int)$r['id'] ?>" tabindex="-1">
    <div class="modal-dialog"><form method="post" class="modal-content hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="resetpw">
      <input type="hidden" name="user_id" value="<?= (int)$r['id'] ?>">
      <div class="modal-header py-2"><h6 class="modal-title">Reset hesla – <?= h($r['username']) ?></h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <label class="hx-req">Nové heslo (min. 8 znakov)</label>
        <input type="password" name="new_password" class="form-control" required minlength="8">
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Zrušiť</button>
        <button class="btn btn-sm btn-warning">Zmeniť heslo</button>
      </div>
    </form></div>
  </div>
<?php endforeach; ?>

<!-- nový používateľ -->
<div class="modal fade" id="newUserModal" tabindex="-1">
  <div class="modal-dialog"><form method="post" class="modal-content hx-form">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="create">
    <div class="modal-header py-2"><h6 class="modal-title"><i class="fa-solid fa-user-plus"></i> Nový používateľ</h6>
      <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
      <div class="row">
        <div class="col-12 mb-r"><label class="hx-req">Meno a priezvisko</label><input name="full_name" class="form-control" required></div>
        <div class="col-6 mb-r"><label class="hx-req">Prihlasovacie meno</label><input name="username" class="form-control" required></div>
        <div class="col-6 mb-r"><label class="hx-req">E-mail</label><input type="email" name="email" class="form-control" required></div>
        <div class="col-6 mb-r"><label class="hx-req">Heslo (min. 8)</label><input type="password" name="password" class="form-control" required minlength="8"></div>
        <div class="col-6 mb-r"><label>Telefón</label><input name="phone" class="form-control"></div>
        <div class="col-12 mb-r"><label class="hx-req">Rola</label>
          <select name="role_id" class="hx-sel form-select" required>
            <?php foreach ($roles as $ro): ?>
              <option value="<?= (int)$ro['id'] ?>" <?= $ro['code'] === 'SKLADNIK' ? 'selected' : '' ?>><?= h($ro['name']) ?></option>
            <?php endforeach; ?>
          </select></div>
      </div>
    </div>
    <div class="modal-footer py-2">
      <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Zrušiť</button>
      <button class="btn btn-sm btn-success">Vytvoriť</button>
    </div>
  </form></div>
</div>

<!-- pridanie existujúceho -->
<div class="modal fade" id="attachModal" tabindex="-1">
  <div class="modal-dialog"><form method="post" class="modal-content hx-form">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="attach">
    <div class="modal-header py-2"><h6 class="modal-title"><i class="fa-solid fa-link"></i> Pridať existujúceho používateľa</h6>
      <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
      <p class="text-muted" style="font-size:12px">Používateľ tak získa prístup aj do tejto spoločnosti – bude medzi nimi môcť prepínať.</p>
      <div class="mb-r"><label class="hx-req">Prihlasovacie meno alebo e-mail</label><input name="login" class="form-control" required></div>
      <div class="mb-r"><label class="hx-req">Rola v tejto spoločnosti</label>
        <select name="role_id" class="hx-sel form-select" required>
          <?php foreach ($roles as $ro): ?>
            <option value="<?= (int)$ro['id'] ?>"><?= h($ro['name']) ?></option>
          <?php endforeach; ?>
        </select></div>
    </div>
    <div class="modal-footer py-2">
      <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Zrušiť</button>
      <button class="btn btn-sm btn-primary">Pridať</button>
    </div>
  </form></div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
