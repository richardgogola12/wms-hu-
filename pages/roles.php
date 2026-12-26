<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('admin.roles');
    $act = post_str('act');
    $id  = post_int('id');

    /* vlastnú rolu spoločnosti možno meniť, systémovú nie */
    if ($act === 'save') {
        $code = strtoupper(post_str('code'));
        $name = post_str('name');
        if ($code === '' || $name === '') {
            flash('danger', 'Kód a názov sú povinné.');
            redirect(url('roles'));
        }
        if ($id > 0) {
            $role = DB::one('SELECT * FROM roles WHERE id = :i', ['i' => $id]);
            if (!$role || (int)$role['is_system'] === 1 || (int)$role['company_id'] !== $cid) {
                flash('danger', 'Systémovú rolu nie je možné upravovať.');
                redirect(url('roles'));
            }
            DB::update('roles', ['code' => $code, 'name' => $name, 'description' => post_str('description') ?: null],
                       'id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            flash('success', 'Rola bola uložená.');
        } else {
            if ((int)DB::val('SELECT COUNT(*) FROM roles WHERE company_id = :c AND code = :k', ['c' => $cid, 'k' => $code]) > 0) {
                flash('danger', 'Rola s týmto kódom už existuje.');
                redirect(url('roles'));
            }
            $id = DB::insert('roles', [
                'company_id'  => $cid,
                'code'        => $code,
                'name'        => $name,
                'description' => post_str('description') ?: null,
                'is_system'   => 0,
            ]);
            flash('success', 'Rola bola vytvorená. Priraďte jej práva.');
        }
        Audit::log('ROLE', $id, 'SAVE', 'Uloženie roly ' . $code);
        redirect(url('roles', ['edit' => $id]));
    }

    /* uloženie práv */
    if ($act === 'perms') {
        $role = DB::one('SELECT * FROM roles WHERE id = :i', ['i' => $id]);
        if (!$role || (int)$role['is_system'] === 1 || (int)$role['company_id'] !== $cid) {
            flash('danger', 'Práva systémovej roly nie je možné meniť. Vytvorte vlastnú rolu.');
            redirect(url('roles'));
        }
        $sel = array_map('intval', (array)($_POST['perm'] ?? []));
        DB::begin();
        try {
            DB::q('DELETE FROM role_permissions WHERE role_id = :r', ['r' => $id]);
            foreach ($sel as $pid) {
                if ((int)DB::val('SELECT COUNT(*) FROM permissions WHERE id = :p', ['p' => $pid]) > 0) {
                    DB::insert('role_permissions', ['role_id' => $id, 'permission_id' => $pid]);
                }
            }
            DB::q('UPDATE roles SET perms_version = perms_version + 1 WHERE id = :r', ['r' => $id]);
            DB::commit();
            Auth::refreshPermissions();   // zmena platí okamžite aj pre mňa
            Audit::log('ROLE', $id, 'PERMS', 'Zmena práv roly – priradených ' . count($sel));
            flash('success', 'Práva boli uložené (' . count($sel) . ') a platia okamžite – '
                . 'používatelia sa nemusia odhlasovať.');
            if ((int)($_SESSION['role_id'] ?? 0) === $id) {
                Auth::switchCompany($cid);
            }
        } catch (Throwable $e) {
            DB::rollback();
            flash('danger', 'Chyba: ' . h($e->getMessage()));
        }
        redirect(url('roles', ['edit' => $id]));
    }

    if ($act === 'delete') {
        $role = DB::one('SELECT * FROM roles WHERE id = :i', ['i' => $id]);
        $used = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE role_id = :r', ['r' => $id]);
        if (!$role || (int)$role['is_system'] === 1) {
            flash('danger', 'Systémovú rolu nie je možné zmazať.');
        } elseif ($used > 0) {
            flash('warning', 'Rolu používa ' . $used . ' používateľov – najprv im priraďte inú rolu.');
        } else {
            DB::q('DELETE FROM roles WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            flash('success', 'Rola bola zmazaná.');
        }
        redirect(url('roles'));
    }
}

$roles = DB::all(
    'SELECT r.*,
            (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS perm_count,
            (SELECT COUNT(*) FROM user_companies uc WHERE uc.role_id = r.id AND uc.company_id = :c) AS user_count
     FROM roles r WHERE r.company_id IS NULL OR r.company_id = :c2
     ORDER BY r.is_system DESC, r.name',
    ['c' => $cid, 'c2' => $cid]
);

$editId = get_int('edit');
$edit   = $editId ? DB::one('SELECT * FROM roles WHERE id = :i AND (company_id IS NULL OR company_id = :c)',
                            ['i' => $editId, 'c' => $cid]) : null;
$editPerms = $edit ? array_column(DB::all('SELECT permission_id FROM role_permissions WHERE role_id = :r', ['r' => $edit['id']]), 'permission_id') : [];
$editPerms = array_map('intval', $editPerms);

$permissions = DB::all('SELECT * FROM permissions ORDER BY module, code');
$byModule = [];
foreach ($permissions as $p) {
    $byModule[$p['module']][] = $p;
}

$PAGE_TITLE = 'Role a práva';
$PAGE_ICON  = 'user-shield';
include __DIR__ . '/../views/header.php';
?>
<div class="row g-2">
  <div class="col-lg-5">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-shield"></i> Zoznam rolí</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr><th style="width:100px">Kód</th><th>Názov</th>
            <th style="width:70px" class="hx-num">Práv</th><th style="width:80px" class="hx-num">Použ.</th>
            <th style="width:90px">Typ</th><th style="width:80px">Akcie</th></tr></thead>
          <tbody>
          <?php foreach ($roles as $ro): ?>
            <tr>
              <td><strong><?= h($ro['code']) ?></strong></td>
              <td><?= h($ro['name']) ?><br><small class="text-muted"><?= h((string)$ro['description']) ?></small></td>
              <td class="hx-num"><?= (int)$ro['perm_count'] ?></td>
              <td class="hx-num"><?= (int)$ro['user_count'] ?></td>
              <td><?= (int)$ro['is_system'] ? '<span class="hx-status st-confirmed">Systémová</span>' : '<span class="hx-status st-draft">Vlastná</span>' ?></td>
              <td>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('roles', ['edit' => $ro['id']]) ?>"><i class="fa-solid fa-eye"></i></a>
                <?php if (!(int)$ro['is_system']): ?>
                  <button type="submit" form="delRole<?= (int)$ro['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                          data-confirm="Zmazať rolu <?= h($ro['code']) ?>?"><i class="fa-solid fa-trash"></i></button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="id" value="<?= $edit && !(int)$edit['is_system'] ? (int)$edit['id'] : 0 ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-plus"></i>
          <?= $edit && !(int)$edit['is_system'] ? 'Úprava roly' : 'Nová vlastná rola' ?></div>
        <div class="hx-panel-body">
          <div class="row">
            <div class="col-4 mb-r"><label class="hx-req">Kód</label>
              <input name="code" class="form-control" required maxlength="30" style="text-transform:uppercase"
                     value="<?= $edit && !(int)$edit['is_system'] ? h((string)$edit['code']) : '' ?>"></div>
            <div class="col-8 mb-r"><label class="hx-req">Názov</label>
              <input name="name" class="form-control" required maxlength="80"
                     value="<?= $edit && !(int)$edit['is_system'] ? h((string)$edit['name']) : '' ?>"></div>
            <div class="col-12 mb-r"><label>Popis</label>
              <input name="description" class="form-control" maxlength="255"
                     value="<?= $edit && !(int)$edit['is_system'] ? h((string)$edit['description']) : '' ?>"></div>
          </div>
          <button class="btn btn-sm btn-success"><i class="fa-solid fa-check"></i> Uložiť rolu</button>
        </div>
      </div>
    </form>
  </div>

  <div class="col-lg-7">
    <?php if (!$edit): ?>
      <div class="hx-panel"><div class="hx-panel-body hx-empty">
        Vyberte rolu vľavo pre zobrazenie a úpravu jej práv.</div></div>
    <?php else: ?>
      <form method="post" class="hx-form">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="perms">
        <input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
        <div class="hx-panel">
          <div class="hx-panel-head">
            <i class="fa-solid fa-key"></i> Práva roly: <?= h($edit['name']) ?>
            <?php if (!(int)$edit['is_system']): ?>
              <button class="btn btn-sm btn-primary ms-auto py-0" data-hotkey-save><i class="fa-solid fa-floppy-disk"></i> Uložiť práva</button>
            <?php endif; ?>
          </div>
          <div class="hx-panel-body">
            <?php if ((int)$edit['is_system']): ?>
              <div class="alert alert-info py-2" style="font-size:12px">
                <i class="fa-solid fa-circle-info"></i> Ide o systémovú rolu – jej práva sú pevne dané a nie je možné ich meniť.
                Ak potrebujete inú kombináciu práv, vytvorte vlastnú rolu.
              </div>
            <?php endif; ?>
            <?php foreach ($byModule as $module => $perms): ?>
              <fieldset class="hx-fieldset">
                <legend><?= h($module) ?></legend>
                <div class="row">
                  <?php foreach ($perms as $p): ?>
                    <div class="col-md-6">
                      <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="perm[]" value="<?= (int)$p['id'] ?>"
                               id="perm<?= (int)$p['id'] ?>"
                               <?= in_array((int)$p['id'], $editPerms, true) ? 'checked' : '' ?>
                               <?= (int)$edit['is_system'] ? 'disabled' : '' ?>>
                        <label class="form-check-label" for="perm<?= (int)$p['id'] ?>" style="font-size:12px">
                          <?= h($p['name']) ?><br><small class="text-muted"><?= h($p['code']) ?></small>
                          <?php if (!License::permAllowed((string)$p['code'])): ?>
                            <span class="hx-status st-draft" title="Právo je v role uložené, ale nič nedovolí, kým licencia modul neobsahuje">
                              nie je v licencii – modul <?= h(License::moduleName(License::moduleOfPerm((string)$p['code']))) ?></span>
                          <?php endif; ?>
                        </label>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              </fieldset>
            <?php endforeach; ?>
          </div>
        </div>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php foreach ($roles as $ro): if ((int)$ro['is_system']) { continue; } ?>
  <form method="post" id="delRole<?= (int)$ro['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$ro['id'] ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
