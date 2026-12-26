<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Palety a ich SSCC kódy.
 *
 * SSCC je 18-miestne číslo, ktorým sa paleta označí na celej ceste –
 * dopravca aj odberateľ ju podľa neho vedia načítať. Paleta tu je
 * zoznam tovaru, nie skladová zásoba: zásobu drží `stock_items`, paleta
 * len hovorí, čo je fyzicky naskladané spolu a kam to ide.
 */
Auth::require('pallet.edit');
$cid = Auth::companyId();
$a   = get_str('a', 'list');
$id  = get_int('id');

/* ------------------------------- AKCIE -------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    if ($act === 'create') {
        $sscc = preg_replace('/\D/', '', post_str('sscc')) ?: Barcode::nextSscc($cid);
        $dup  = (int)DB::val('SELECT COUNT(*) FROM pallets WHERE company_id = :c AND sscc = :s',
                             ['c' => $cid, 's' => $sscc], 0);
        if ($dup > 0) {
            flash('danger', 'Paleta s kódom ' . h($sscc) . ' už existuje.');
            redirect(url('pallets'));
        }
        $palWh = require_context_wh(url('pallets'));
        $pid = DB::insert('pallets', [
            'company_id'   => $cid,
            'sscc'         => $sscc,
            'warehouse_id' => $palWh,
            'location_id'  => post_int('location_id') ?: null,
            'status'       => 'OPEN',
            'note'         => post_str('note'),
            'created_by'   => Auth::id(),
        ]);
        Audit::log('PALLET', $pid, 'CREATE', 'Založená paleta ' . $sscc);
        flash('success', 'Paleta <b>' . h(Barcode::ssccHuman($sscc)) . '</b> je založená.');
        redirect(url('pallets', ['a' => 'view', 'id' => $pid]));
    }

    /* Všetko ďalej mení existujúcu paletu – musí byť z tejto firmy
       a zo skladu, na ktorý má používateľ prístup. */
    $palRow = DB::one('SELECT id, status, warehouse_id FROM pallets WHERE id = :i AND company_id = :c',
                      ['i' => $id, 'c' => $cid]);
    if (!$palRow || ($palRow['warehouse_id'] && !Auth::canWarehouse((int)$palRow['warehouse_id']))) {
        flash('danger', 'Paleta sa nenašla.');
        redirect(url('pallets'));
    }
    /* Obsah sa mení len na otvorenej palete – uzavretá je zabalená
       a expedovaná už odišla. */
    if (in_array($act, ['additem', 'delitem'], true) && (string)$palRow['status'] !== 'OPEN') {
        flash('warning', 'Obsah sa dá meniť len na otvorenej palete – najprv ju otvorte.');
        redirect(url('pallets', ['a' => 'view', 'id' => $id]));
    }

    if ($act === 'additem') {
        $qty = post_num('quantity');
        $prodOk = (int)DB::val('SELECT COUNT(*) FROM products WHERE id = :p AND company_id = :c',
                               ['p' => post_int('product_id'), 'c' => $cid], 0);
        if (!$prodOk || $qty <= 0) {
            flash('warning', 'Vyberte tovar a zadajte množstvo.');
        } else {
            DB::insert('pallet_items', [
                'pallet_id'  => $id,
                'product_id' => post_int('product_id'),
                'batch_no'   => post_str('batch_no'),
                'quantity'   => round($qty, 3),
            ]);
            self_recalc_pallet($id);
            flash('success', 'Tovar bol pridaný na paletu.');
        }
    } elseif ($act === 'delitem') {
        DB::q('DELETE FROM pallet_items WHERE id = :i AND pallet_id = :p',
              ['i' => post_int('item'), 'p' => $id]);
        self_recalc_pallet($id);
        flash('success', 'Položka bola z palety odobraná.');
    } elseif ($act === 'status') {
        $st = post_str('status');
        if (in_array($st, ['OPEN', 'CLOSED', 'SHIPPED'], true)) {
            DB::q('UPDATE pallets SET status = :s WHERE id = :i AND company_id = :c',
                  ['s' => $st, 'i' => $id, 'c' => $cid]);
            Audit::log('PALLET', $id, 'STATUS', 'Stav palety: ' . $st);
            flash('success', 'Stav palety bol zmenený.');
        }
    } elseif ($act === 'delete') {
        DB::q('DELETE FROM pallets WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
        flash('success', 'Paleta bola zrušená.');
        redirect(url('pallets'));
    }
    redirect(url('pallets', ['a' => 'view', 'id' => $id]));
}

/** Dopočíta hmotnosť palety z toho, čo na nej leží. */
function self_recalc_pallet(int $palletId): void
{
    $w = (float)DB::val(
        'SELECT COALESCE(SUM(pi.quantity * p.weight_kg),0)
           FROM pallet_items pi JOIN products p ON p.id = pi.product_id
          WHERE pi.pallet_id = :p',
        ['p' => $palletId],
        0
    );
    DB::q('UPDATE pallets SET weight_kg = :w WHERE id = :i', ['w' => round($w, 3), 'i' => $palletId]);
}

$statusName = ['OPEN' => 'Otvorená', 'CLOSED' => 'Uzavretá', 'SHIPPED' => 'Expedovaná'];

/* ================================ DETAIL =============================== */
if ($a === 'view' && $id > 0) {
    $pal = DB::one(
        'SELECT pa.*, w.code AS wh_code, l.code AS loc_code, u.full_name AS author
           FROM pallets pa
           LEFT JOIN warehouses w ON w.id = pa.warehouse_id
           LEFT JOIN locations  l ON l.id = pa.location_id
           LEFT JOIN users      u ON u.id = pa.created_by
          WHERE pa.id = :i AND pa.company_id = :c',
        ['i' => $id, 'c' => $cid]
    );
    if (!$pal || ($pal['warehouse_id'] && !Auth::canWarehouse((int)$pal['warehouse_id']))) {
        flash('danger', 'Paleta sa nenašla.');
        redirect(url('pallets'));
    }
    $items = DB::all(
        'SELECT pi.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code
           FROM pallet_items pi
           JOIN products p ON p.id = pi.product_id
           LEFT JOIN units u ON u.id = p.unit_id
          WHERE pi.pallet_id = :p ORDER BY pi.id',
        ['p' => $id]
    );
    $products = [];   /* tovar sa hľadá na serveri (data-remote) – nie celý katalóg v stránke */

    $PAGE_TITLE    = 'Paleta ' . Barcode::ssccHuman((string)$pal['sscc']);
    $PAGE_ICON     = 'pallet';
    $PAGE_SUBTITLE = $statusName[(string)$pal['status']] ?? '';
    $palStav = [];
    foreach (['OPEN' => ['lock-open', 'Otvoriť'], 'CLOSED' => ['lock', 'Uzavrieť'],
              'SHIPPED' => ['truck', 'Expedovaná']] as $stK => [$stI, $stV]) {
        if ((string)$pal['status'] !== $stK) {
            $palStav[] = [$stI, $stV, '#', 'small', null, 'post' => ['act' => 'status', 'status' => $stK]];
        }
    }
    $RIBBON['actions'] = [
        ['Paleta', [
            ['print', "Vytlačiť\netiketu", url('pallet_label', ['id' => $id]), 'big', null, 'target' => '_blank'],
            ['trash', 'Zrušiť paletu', '#', 'small', null, 'post' => ['act' => 'delete'],
             'confirm' => 'Naozaj zrušiť paletu aj s jej obsahom?', 'danger' => true],
            ['arrow-left', 'Späť na zoznam', url('pallets'), 'small', null],
        ]],
        ['Stav', $palStav],
    ];
    include __DIR__ . '/../views/header.php';
    ?>
        <div class="row g-2 mb-2">
      <div class="col-md-4"><div class="hx-kpi"><span class="k-label">SSCC</span>
        <span class="k-value" style="font-size:15px"><?= h(Barcode::ssccHuman((string)$pal['sscc'])) ?></span>
        <span class="k-sub"><?= h((string)$pal['sscc']) ?></span></div></div>
      <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Umiestnenie</span>
        <span class="k-value" style="font-size:15px">
          <?= h((string)($pal['wh_code'] ?? '—')) ?> / <?= h((string)($pal['loc_code'] ?? '—')) ?></span></div></div>
      <div class="col-md-2"><div class="hx-kpi"><span class="k-label">Položiek</span>
        <span class="k-value"><?= count($items) ?></span></div></div>
      <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Hmotnosť</span>
        <span class="k-value"><?= fmt_qty($pal['weight_kg']) ?> kg</span></div></div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-boxes-stacked"></i> Obsah palety</div>
      <div class="hx-panel-body">
        <table class="hx-grid mb-2">
          <thead><tr>
            <th style="width:110px">Kód</th><th>Tovar</th>
            <th style="width:110px">Šarža</th>
            <th style="width:110px" class="hx-num">Množstvo</th>
            <th style="width:60px">MJ</th><th style="width:34px"></th>
          </tr></thead>
          <tbody>
          <?php if (!$items): ?>
            <tr><td colspan="6" class="hx-empty">Paleta je zatiaľ prázdna.</td></tr>
          <?php endif; ?>
          <?php foreach ($items as $it): ?>
            <tr>
              <td><?= h((string)$it['product_code']) ?></td>
              <td><?= h((string)$it['product_name']) ?></td>
              <td><?= h((string)$it['batch_no']) ?: '—' ?></td>
              <td class="hx-num"><?= fmt_qty($it['quantity']) ?></td>
              <td><?= h((string)($it['unit_code'] ?? '')) ?></td>
              <td>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="act" value="delitem">
                  <input type="hidden" name="item" value="<?= (int)$it['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Odobrať">
                    <i class="fa-solid fa-xmark"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>

        <?php if ((string)$pal['status'] === 'OPEN'): ?>
          <form method="post" class="row g-1 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="additem">
            <div class="col-md-6"><label>Tovar</label>
              <select name="product_id" class="hx-sel form-select" data-remote="products"
                      data-warehouse="<?= (int)$pal['warehouse_id'] ?>">
                <option value="0">— vyberte —</option>
                <?php foreach ($products as $pr): ?>
                  <option value="<?= (int)$pr['id'] ?>">
                    <?= h((string)$pr['code']) ?> – <?= h((string)$pr['name']) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-md-3"><label>Šarža</label>
              <input name="batch_no" class="form-control" maxlength="40"></div>
            <div class="col-md-2"><label>Množstvo</label>
              <input name="quantity" class="form-control text-end" inputmode="decimal"></div>
            <div class="col-md-1">
              <button class="btn btn-outline-primary w-100"><i class="fa-solid fa-plus"></i></button>
            </div>
          </form>
        <?php else: ?>
          <div class="text-muted" style="font-size:12px">
            Paleta je <?= h(mb_strtolower($statusName[(string)$pal['status']] ?? '')) ?> –
            obsah sa už nemení. Otvorte ju, ak treba niečo doplniť.
          </div>
        <?php endif; ?>
      </div>
    </div>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* ============================= NOVÁ PALETA ============================= */
if ($a === 'new') {
    $PAGE_TITLE = 'Nová paleta';
    $PAGE_ICON  = 'pallet';
    include __DIR__ . '/../views/header.php';
    ?>
    <div data-frag>
    <form method="post" action="<?= url('pallets') ?>" class="hx-panel">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="create">
      <div class="hx-panel-head"><i class="fa-solid fa-pallet"></i> Nová paleta</div>
      <div class="hx-panel-body">
        <?= wh_badge() ?>
        <div class="row g-2">
          <div class="col-md-6"><label>SSCC</label>
            <input name="sscc" class="form-control" maxlength="18" placeholder="nechajte prázdne – vygeneruje sa">
          </div>
          <div class="col-md-6"><label>Poznámka</label>
            <input name="note" class="form-control" maxlength="120" placeholder="napr. pre odberateľa Novák"></div>
          <div class="col-12">
            <div class="text-muted" style="font-size:11px">
              SSCC sa skladá z prefixu firmy (nastavuje sa v Spoločnosti) a poradového
              čísla s kontrolnou číslicou. Bez prefixu systém použije náhradný,
              ktorý je dobrý na vnútorné použitie, ale nie na výmenu s obchodnými partnermi.
            </div>
          </div>
        </div>
      </div>
      <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
        <button class="btn btn-success" data-hotkey-save <?= Context::warehouseId() > 0 ? '' : 'disabled' ?>><i class="fa-solid fa-check"></i> Založiť</button>
      </div>
    </form>
    </div>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* =============================== ZOZNAM ================================ */
$grid = new GridQuery([
    'sscc'   => ['sql' => 'pa.sscc',   'type' => 'text'],
    'status' => ['sql' => 'pa.status', 'type' => 'enum',
                 'enum' => ['OPEN' => 'Otvorená', 'CLOSED' => 'Uzavretá',
                            'SHIPPED' => 'Expedovaná']],
    'wh'     => ['sql' => 'w.code',    'type' => 'text'],
    'loc'    => ['sql' => 'l.code',    'type' => 'text'],
    'weight' => ['sql' => 'pa.weight_kg', 'type' => 'number'],
    'note'   => ['sql' => 'pa.note',   'type' => 'text'],
    'created'=> ['sql' => 'pa.created_at', 'type' => 'date'],
]);
$palArg = ['c' => $cid];
/* Paleta bez skladu (založená kedysi bez neho) sa ukáže pri „všetkých skladoch". */
if (Context::warehouseId() > 0) {
    $palWhere = wh_cond('pa.warehouse_id');
} else {
    $palIds   = Auth::warehouseIds();
    $palWhere = $palIds === null ? ''
        : ' AND (pa.warehouse_id IS NULL'
          . ($palIds ? ' OR pa.warehouse_id IN (' . implode(',', array_map('intval', $palIds)) . ')' : '') . ')';
}

$rows = DB::all(
    'SELECT pa.*, w.code AS wh_code, l.code AS loc_code,
            (SELECT COUNT(*) FROM pallet_items pi WHERE pi.pallet_id = pa.id) AS item_count
       FROM pallets pa
       LEFT JOIN warehouses w ON w.id = pa.warehouse_id
       LEFT JOIN locations  l ON l.id = pa.location_id
      WHERE pa.company_id = :c' . $palWhere . $grid->whereSql($palArg) . '
      ORDER BY ' . $grid->orderSql('pa.id DESC') . $grid->limitSql(),
    $palArg
);

$PAGE_TITLE    = 'Palety a SSCC';
$PAGE_ICON     = 'pallet';
$PAGE_SUBTITLE = 'označenie paliet na ceste k odberateľovi';
include __DIR__ . '/../views/header.php';
?>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-list-ul"></i> Palety</div>
  <?php
  $GRID_PAGE = 'pallets';
  $GRID_KEEP = [];
  /* Formulár filtra musí stáť mimo tabuľky – HTML nedovoľuje
     <form> ako rodiča <table> a prehliadač by ho vytiahol von. */
  include __DIR__ . '/../views/grid_form.php';
  ?>
  <div class="hx-grid-wrap">
    <table class="hx-grid" data-server-filter="1">
      <?php
      $GRID_Q    = $grid;
      $GRID_PAGE = 'pallets';
      $GRID_KEEP = [];
      $GRID_COLS = [
          'sscc'    => ['SSCC',     'width' => 200],
          'status'  => ['Stav',     'width' => 110],
          'wh'      => ['Sklad',    'width' => 70],
          'loc'     => ['Lokácia',  'width' => 110],
          '__items' => ['Položiek', 'width' => 80, 'num' => true],
          'weight'  => ['Hmotnosť', 'width' => 100, 'num' => true],
          'note'    => ['Poznámka'],
          'created' => ['Založená', 'width' => 130],
      ];
      include __DIR__ . '/../views/grid_filters.php';
      ?>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="8" class="hx-empty">Zatiaľ žiadna paleta.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><a href="<?= url('pallets', ['a' => 'view', 'id' => (int)$r['id']]) ?>">
            <strong><?= h(Barcode::ssccHuman((string)$r['sscc'])) ?></strong></a></td>
          <td><?= h($statusName[(string)$r['status']] ?? (string)$r['status']) ?></td>
          <td><?= h((string)($r['wh_code'] ?? '—')) ?></td>
          <td><?= h((string)($r['loc_code'] ?? '—')) ?></td>
          <td class="hx-num"><?= (int)$r['item_count'] ?></td>
          <td class="hx-num"><?= fmt_qty($r['weight_kg']) ?> kg</td>
          <td><?= h((string)$r['note']) ?></td>
          <td><?= h(fmt_datetime($r['created_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
