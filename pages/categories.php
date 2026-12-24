<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('product.edit');
    $act = post_str('act');
    $id  = post_int('id');

    if ($act === 'save') {
        $code = strtoupper(post_str('code'));
        $name = post_str('name');
        if ($code === '' || $name === '') {
            flash('danger', 'Kód a názov sú povinné.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM product_categories WHERE company_id = :c AND code = :k AND id <> :i',
                               ['c' => $cid, 'k' => $code, 'i' => $id]) > 0) {
            flash('danger', 'Kategória s týmto kódom už existuje.');
        } else {
            $data = [
                'code'      => $code,
                'name'      => $name,
                'parent_id' => post_int('parent_id') ?: null,
                'is_active' => post_int('is_active') ? 1 : 0,
            ];
            if ($id > 0) {
                DB::update('product_categories', $data, 'id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
                Audit::log('CATEGORY', $id, 'UPDATE', 'Úprava kategórie ' . $code);
                flash('success', 'Kategória bola uložená.');
            } else {
                $id = DB::insert('product_categories', $data + ['company_id' => $cid]);
                Audit::log('CATEGORY', $id, 'CREATE', 'Vytvorenie kategórie ' . $code);
                flash('success', 'Kategória bola vytvorená.');
            }
        }
        redirect(url('categories'));
    }

    if ($act === 'delete') {
        $used = (int)DB::val('SELECT COUNT(*) FROM products WHERE category_id = :i', ['i' => $id]);
        if ($used > 0) {
            flash('warning', 'Kategória je použitá pri ' . $used . ' kartách – nemožno ju zmazať.');
        } else {
            DB::q('DELETE FROM product_categories WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            Audit::log('CATEGORY', $id, 'DELETE', 'Zmazanie kategórie');
            flash('success', 'Kategória bola zmazaná.');
        }
        redirect(url('categories'));
    }
}

$editId = get_int('edit');
$edit   = $editId ? DB::one('SELECT * FROM product_categories WHERE id = :i AND company_id = :c', ['i' => $editId, 'c' => $cid]) : null;

$rows = DB::all(
    'SELECT pc.*, par.name AS parent_name,
            (SELECT COUNT(*) FROM products p WHERE p.category_id = pc.id) AS product_count
     FROM product_categories pc
     LEFT JOIN product_categories par ON par.id = pc.parent_id
     WHERE pc.company_id = :c ORDER BY pc.code',
    ['c' => $cid]
);

$PAGE_TITLE = 'Kategórie tovaru';
$PAGE_ICON  = 'tags';
include __DIR__ . '/../views/header.php';
?>
<div class="row g-2">
  <div class="col-lg-8">
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:100px">Kód</th><th>Názov</th><th style="width:160px">Nadradená</th>
          <th style="width:90px" class="hx-num">Kariet</th><th style="width:90px">Stav</th><th style="width:90px">Akcie</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="6" class="hx-empty">Zatiaľ nie sú definované žiadne kategórie.</td></tr><?php endif; ?>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><strong><?= h($r['code']) ?></strong></td>
            <td><?= h($r['name']) ?></td>
            <td><?= h((string)($r['parent_name'] ?? '—')) ?></td>
            <td class="hx-num"><?= (int)$r['product_count'] ?></td>
            <td><?= (int)$r['is_active'] ? '<span class="hx-status st-posted">Aktívna</span>' : '<span class="hx-status st-cancelled">Neaktívna</span>' ?></td>
            <td>
              <?php if (Auth::can('product.edit')): ?>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('categories', ['edit' => $r['id']]) ?>" data-modal="Kategória"><i class="fa-solid fa-pen"></i></a>
                <button type="submit" form="delCat<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                        data-confirm="Zmazať kategóriu <?= h($r['code']) ?>?"><i class="fa-solid fa-trash"></i></button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if (Auth::can('product.edit')): ?>
  <div class="col-lg-4" data-frag>
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-<?= $edit ? 'pen' : 'plus' ?>"></i>
          <?= $edit ? 'Úprava kategórie' : 'Nová kategória' ?></div>
        <div class="hx-panel-body">
          <div class="mb-r"><label class="hx-req">Kód</label>
            <input name="code" class="form-control" required maxlength="20" style="text-transform:uppercase"
                   value="<?= h((string)($edit['code'] ?? '')) ?>"></div>
          <div class="mb-r"><label class="hx-req">Názov</label>
            <input name="name" class="form-control" required maxlength="120" value="<?= h((string)($edit['name'] ?? '')) ?>"></div>
          <div class="mb-r"><label>Nadradená kategória</label>
            <select name="parent_id" class="form-select">
              <option value="">— žiadna —</option>
              <?php foreach ($rows as $r): if ((int)$r['id'] === (int)($edit['id'] ?? 0)) { continue; } ?>
                <option value="<?= (int)$r['id'] ?>" <?= (int)($edit['parent_id'] ?? 0) === (int)$r['id'] ? 'selected' : '' ?>>
                  <?= h($r['code']) ?> – <?= h($r['name']) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="ca"
                   <?= (int)($edit['is_active'] ?? 1) ? 'checked' : '' ?>>
            <label class="form-check-label" for="ca">Aktívna</label></div>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť</button>
          <?php if ($edit): ?><a class="btn btn-sm btn-secondary" href="<?= url('categories') ?>">Zrušiť</a><?php endif; ?>
        </div>
      </div>
    </form>
  </div>
  <?php endif; ?>
</div>

<?php foreach ($rows as $r): ?>
  <form method="post" id="delCat<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
