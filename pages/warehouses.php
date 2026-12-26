<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('warehouse.edit');
    $act = post_str('act');
    $id  = post_int('id');

    if ($act === 'save') {
        $code = strtoupper(post_str('code'));
        $name = post_str('name');
        if ($code === '' || $name === '') {
            flash('danger', 'Kód a názov sú povinné.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM warehouses WHERE company_id = :c AND code = :k AND id <> :i',
                               ['c' => $cid, 'k' => $code, 'i' => $id]) > 0) {
            flash('danger', 'Sklad s kódom ' . h($code) . ' už existuje.');
        } else {
            $data = [
                'code'       => $code,
                'name'       => $name,
                'street'     => post_str('street') ?: null,
                'city'       => post_str('city') ?: null,
                'zip'        => post_str('zip') ?: null,
                'is_default' => post_int('is_default') ? 1 : 0,
                'is_active'  => post_int('is_active') ? 1 : 0,
            ];
            $wasActive = $id > 0 ? (int)DB::val('SELECT is_active FROM warehouses WHERE id = :i', ['i' => $id], 0) : 0;
            if ($data['is_active'] === 1 && !$wasActive && ($licErr = License::canAdd('warehouses')) !== '') {
                flash('danger', h($licErr));
                redirect(url('warehouses'));
            }
            if ($data['is_default'] === 1) {
                DB::q('UPDATE warehouses SET is_default = 0 WHERE company_id = :c', ['c' => $cid]);
            }
            if ($id > 0) {
                DB::update('warehouses', $data, 'id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
                Audit::log('WAREHOUSE', $id, 'UPDATE', 'Úprava skladu ' . $code);
                flash('success', 'Sklad bol uložený.');
            } else {
                $id = DB::insert('warehouses', $data + ['company_id' => $cid]);
                Audit::log('WAREHOUSE', $id, 'CREATE', 'Vytvorenie skladu ' . $code);
                flash('success', 'Sklad bol vytvorený.');
            }
        }
        redirect(url('warehouses'));
    }

    if ($act === 'delete') {
        $docs = (int)DB::val('SELECT COUNT(*) FROM documents WHERE warehouse_id = :i OR target_warehouse_id = :i2',
                             ['i' => $id, 'i2' => $id]);
        $stk  = (int)DB::val('SELECT COUNT(*) FROM stock_items WHERE warehouse_id = :i AND quantity <> 0', ['i' => $id]);
        if ($docs > 0 || $stk > 0) {
            DB::q('UPDATE warehouses SET is_active = 0 WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            flash('warning', 'Sklad má doklady alebo zásoby – bol iba deaktivovaný.');
        } else {
            DB::q('DELETE FROM warehouses WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            flash('success', 'Sklad bol zmazaný.');
        }
        Audit::log('WAREHOUSE', $id, 'DELETE', 'Mazanie / deaktivácia skladu');
        redirect(url('warehouses'));
    }
}

$editId = get_int('edit');
$edit   = $editId ? DB::one('SELECT * FROM warehouses WHERE id = :i AND company_id = :c', ['i' => $editId, 'c' => $cid]) : null;

$rows = DB::all(
    'SELECT w.*,
            (SELECT COUNT(*) FROM locations l WHERE l.warehouse_id = w.id) AS loc_count,
            (SELECT COUNT(*) FROM stock_items si WHERE si.warehouse_id = w.id AND si.quantity <> 0) AS card_count,
            (SELECT COALESCE(SUM(si.quantity),0) FROM stock_items si WHERE si.warehouse_id = w.id) AS qty,
            (SELECT COALESCE(SUM(si.quantity * si.avg_price),0) FROM stock_items si WHERE si.warehouse_id = w.id) AS val
     FROM warehouses w WHERE w.company_id = :c ORDER BY w.code',
    ['c' => $cid]
);

$PAGE_TITLE = 'Sklady';
$PAGE_ICON  = 'warehouse';
include __DIR__ . '/../views/header.php';
?>
<div class="row g-2">
  <div class="col-lg-8">
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:90px">Kód</th><th>Názov</th><th style="width:150px">Mesto</th>
          <th style="width:80px" class="hx-num">Lokácie</th><th style="width:80px" class="hx-num">Karty</th>
          <th style="width:110px" class="hx-num">Množstvo</th><th style="width:110px" class="hx-num">Hodnota</th>
          <th style="width:130px">Stav</th><th style="width:90px">Akcie</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="9" class="hx-empty">Nie sú definované žiadne sklady.</td></tr><?php endif; ?>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><strong><?= h($r['code']) ?></strong></td>
            <td><?= h($r['name']) ?></td>
            <td><?= h((string)$r['city']) ?></td>
            <td class="hx-num"><a href="<?= url('locations', ['wh' => $r['id']]) ?>"><?= (int)$r['loc_count'] ?></a></td>
            <td class="hx-num"><a href="<?= url('stock', ['wh' => $r['id']]) ?>"><?= (int)$r['card_count'] ?></a></td>
            <td class="hx-num"><?= fmt_qty($r['qty']) ?></td>
            <td class="hx-num"><?= fmt_money($r['val']) ?></td>
            <td>
              <?= (int)$r['is_active'] ? '<span class="hx-status st-posted">Aktívny</span>' : '<span class="hx-status st-cancelled">Neaktívny</span>' ?>
              <?php if ((int)$r['is_default']): ?><span class="hx-status st-confirmed">Predvolený</span><?php endif; ?>
            </td>
            <td>
              <?php if (Auth::can('warehouse.edit')): ?>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('warehouses', ['edit' => $r['id']]) ?>"><i class="fa-solid fa-pen"></i></a>
                <button type="submit" form="delWh<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                        data-confirm="Zmazať sklad <?= h($r['code']) ?>?"><i class="fa-solid fa-trash"></i></button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if (Auth::can('warehouse.edit')): ?>
  <div class="col-lg-4">
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-<?= $edit ? 'pen' : 'plus' ?>"></i>
          <?= $edit ? 'Úprava skladu' : 'Nový sklad' ?></div>
        <div class="hx-panel-body">
          <div class="mb-r"><label class="hx-req">Kód</label>
            <input name="code" class="form-control" required maxlength="20" style="text-transform:uppercase"
                   value="<?= h((string)($edit['code'] ?? '')) ?>"></div>
          <div class="mb-r"><label class="hx-req">Názov</label>
            <input name="name" class="form-control" required maxlength="120" value="<?= h((string)($edit['name'] ?? '')) ?>"></div>
          <div class="mb-r"><label>Ulica</label>
            <input name="street" class="form-control" value="<?= h((string)($edit['street'] ?? '')) ?>"></div>
          <div class="row">
            <div class="col-4 mb-r"><label>PSČ</label>
              <input name="zip" class="form-control" value="<?= h((string)($edit['zip'] ?? '')) ?>"></div>
            <div class="col-8 mb-r"><label>Mesto</label>
              <input name="city" class="form-control" value="<?= h((string)($edit['city'] ?? '')) ?>"></div>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="is_default" value="1" id="wd" <?= (int)($edit['is_default'] ?? 0) ? 'checked' : '' ?>>
            <label class="form-check-label" for="wd">Predvolený sklad</label></div>
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="wa" <?= (int)($edit['is_active'] ?? 1) ? 'checked' : '' ?>>
            <label class="form-check-label" for="wa">Aktívny</label></div>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť</button>
          <?php if ($edit): ?><a class="btn btn-sm btn-secondary" href="<?= url('warehouses') ?>">Zrušiť</a><?php endif; ?>
        </div>
      </div>
    </form>
  </div>
  <?php endif; ?>
</div>

<?php foreach ($rows as $r): ?>
  <form method="post" id="delWh<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
