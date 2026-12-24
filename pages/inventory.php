<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$uid = Auth::id();
$a   = get_str('a', 'list');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('inventory.edit');
    $act = post_str('act');

    if ($act === 'create') {
        /* Sklad je ten z pätičky – vo formulári sa nevyberá. */
        $whId = require_context_wh(url('inventory'));
        $name = post_str('name') ?: ('Inventúra ' . date('d.m.Y'));
        $date = valid_date(post_str('inventory_date')) ?? date('Y-m-d');
        $open = (int)DB::val(
            "SELECT COUNT(*) FROM inventories WHERE company_id = :c AND warehouse_id = :w AND status IN ('OPEN','COUNTING')",
            ['c' => $cid, 'w' => $whId]
        );
        if ($open > 0) {
            flash('warning', 'Na tomto sklade už prebieha otvorená inventúra. Najprv ju uzavrite alebo zrušte.');
            redirect(url('inventory'));
        }
        DB::begin();
        try {
            /* Číslo z MAX()+1 – pri súbehu sa skúsi ďalšie. */
            $invId = retry_unique(static fn(): int => DB::insert('inventories', [
                'company_id'     => $cid,
                'warehouse_id'   => $whId,
                'number'         => Numbering::nextInventoryNumber($cid),
                'name'           => $name,
                'status'         => 'OPEN',
                'is_blind'       => post_int('is_blind'),
                'scope'          => in_array(post_str('scope'), ['FULL','ZONE','RACK','CATEGORY','ABC'], true)
                                    ? post_str('scope') : 'FULL',
                'scope_value'    => post_str('scope_value'),
                'cycle_days'     => post_int('cycle_days'),
                'inventory_date' => $date,
                'note'           => post_str('note') ?: null,
                'created_by'     => $uid,
            ]));
            DB::commit();
            Inventory::generateItems($invId, post_str('mode', 'stock'));
            Audit::log('INVENTORY', $invId, 'CREATE', 'Vytvorenie inventúry ' . $name);
            flash('success', 'Inventúra bola vytvorená a položky vygenerované.');
            redirect(url('inventory_form', ['id' => $invId]));
        } catch (Throwable $e) {
            DB::rollback();
            flash('danger', 'Chyba: ' . h($e->getMessage()));
            redirect(url('inventory'));
        }
    }

    if ($act === 'cancel') {
        $invId = post_int('id');
        DB::q("UPDATE inventories SET status = 'CANCELLED' WHERE id = :i AND company_id = :c AND status <> 'CLOSED'",
              ['i' => $invId, 'c' => $cid]);
        Audit::log('INVENTORY', $invId, 'CANCEL', 'Zrušenie inventúry');
        flash('info', 'Inventúra bola zrušená.');
        redirect(url('inventory'));
    }
}

/* ---------- formulár novej inventúry ---------- */
if ($a === 'new') {
    Auth::require('inventory.edit');
    $PAGE_TITLE = 'Nová inventúra';
    $PAGE_ICON  = 'list-check';
    include __DIR__ . '/../views/header.php';
    ?>
    <div data-frag>
    <form method="post" class="hx-form" action="<?= url('inventory') ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="create">
      <div class="hx-panel"><div class="hx-panel-body">
        <div class="row">
          <div class="col-md-9 mb-r"><label>Sklad</label><br>
            <?= wh_badge() ?></div>
          <div class="col-md-3 mb-r"><label class="hx-req">Dátum inventúry</label>
            <input type="date" name="inventory_date" class="form-control" value="<?= h(date('Y-m-d')) ?>" required></div>
          <div class="col-md-12 mb-r">
            <fieldset class="hx-fieldset"><legend>Rozsah inventúry</legend>
              <div class="row">
                <div class="col-md-4 mb-r"><label>Počítať</label>
                  <select name="scope" class="form-select" id="invScope">
                    <option value="FULL">celý sklad</option>
                    <option value="ZONE">len jednu zónu</option>
                    <option value="RACK">len jeden regál</option>
                    <option value="CATEGORY">len jednu skupinu kariet</option>
                    <option value="ABC">len triedu ABC</option>
                  </select></div>
                <div class="col-md-4 mb-r" id="invScopeVal" hidden>
                  <label>Ktorú</label>
                  <input name="scope_value" class="form-control"
                         placeholder="napr. A, R-01, trieda A"></div>
                <div class="col-md-4 mb-r"><label>Opakovať každých (dní)</label>
                  <input type="number" name="cycle_days" class="form-control text-end" value="0" min="0">
                  <div class="text-muted" style="font-size:11px">0 = jednorazovo</div></div>
                <div class="col-12">
                  <div class="text-muted" style="font-size:11.5px">
                    Cyklická inventúra je rozumnejšia než raz ročne zavrieť sklad:
                    po zónach alebo po triede A sa dá počítať priebežne a chyby
                    sa nájdu skôr, než narastú.
                  </div>
                </div>
              </div>
            </fieldset>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="is_blind" value="1" id="isBlind" checked>
              <label class="form-check-label" for="isBlind">
                <strong>Slepá inventúra</strong> – počítajúci nevidí systémový stav
                <div class="text-muted" style="font-size:11.5px">
                  Dôrazne odporúčané. Keď skladník vidí, koľko „má byť“, nepočíta –
                  potvrdzuje, a inventúra stráca zmysel. Systémový stav aj rozdiel
                  sa odhalia až po zapísaní napočítaného množstva.
                </div>
              </label>
            </div>
          </div>
          <div class="col-md-6 mb-r"><label>Názov / označenie</label>
            <input name="name" class="form-control" value="Inventúra <?= h(date('d.m.Y')) ?>"></div>
          <div class="col-md-4 mb-r"><label>Rozsah</label>
            <select name="mode" class="form-select">
              <option value="stock">Len karty s nenulovým stavom</option>
              <option value="all">Všetok aktívny tovar (vrátane nulových)</option>
            </select></div>
          <div class="col-md-8 mb-r"><label>Poznámka</label>
            <input name="note" class="form-control"></div>
        </div>
        <div class="alert alert-info py-2 mb-0" style="font-size:12px">
          <i class="fa-solid fa-circle-info"></i> Po vytvorení sa automaticky vygenerujú inventúrne položky so systémovým
          stavom. Následne zapíšete skutočne napočítané množstvá a inventúru uzavriete – rozdiely sa premietnu
          dokladmi inventúrneho prebytku a manka.
        </div>
      </div>
      <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
        <button class="btn btn-success" data-hotkey-save <?= Context::warehouseId() > 0 ? '' : 'disabled' ?>>
          <i class="fa-solid fa-check"></i> Vytvoriť inventúru</button>
      </div></div>
    </form>
    <script>
    /* Políčko „ktorú" má zmysel len vtedy, keď sa inventúra na niečo zužuje. */
    (function () {
      var sel = document.getElementById('invScope');
      var box = document.getElementById('invScopeVal');
      if (!sel || !box) { return; }
      function sync() { box.hidden = sel.value === 'FULL'; }
      sel.addEventListener('change', sync);
      sync();
    }());
    </script>
    </div>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* ---------- zoznam ---------- */
$rows = DB::all(
    'SELECT i.*, w.code AS wh_code, w.name AS wh_name, uc.full_name AS creator, ucl.full_name AS closer,
            (SELECT COUNT(*) FROM inventory_items ii WHERE ii.inventory_id = i.id) AS item_count,
            (SELECT COUNT(*) FROM inventory_items ii WHERE ii.inventory_id = i.id AND ii.is_counted = 1) AS counted_count,
            (SELECT COALESCE(SUM(ii.difference_value),0) FROM inventory_items ii WHERE ii.inventory_id = i.id) AS diff_value
     FROM inventories i
     JOIN warehouses w ON w.id = i.warehouse_id
     JOIN users uc ON uc.id = i.created_by
     LEFT JOIN users ucl ON ucl.id = i.closed_by
     WHERE i.company_id = :c' . wh_cond('i.warehouse_id') . ' ORDER BY i.id DESC LIMIT 200',
    ['c' => $cid]
);

$PAGE_TITLE = 'Inventúry';
$PAGE_ICON  = 'list-check';
$PAGE_SUBTITLE = 'fyzická inventarizácia zásob';
include __DIR__ . '/../views/header.php';
?>

<div class="hx-grid-wrap">
  <table class="hx-grid">
    <thead><tr>
      <th style="width:115px">Číslo</th><th>Názov</th><th style="width:150px">Sklad</th>
      <th style="width:90px">Dátum</th><th style="width:120px">Stav</th>
      <th style="width:110px" class="hx-num">Položky</th><th style="width:120px" class="hx-num">Rozdiel (EUR)</th>
      <th style="width:130px">Vytvoril</th><th style="width:130px">Uzavrel</th><th style="width:110px">Akcie</th>
    </tr></thead>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="10" class="hx-empty">Zatiaľ nebola vykonaná žiadna inventúra.</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="<?= url('inventory_form', ['id' => $r['id']]) ?>"><strong><?= h($r['number']) ?></strong></a><?php if ((int)$r['is_blind'] === 1): ?>
            <i class="fa-solid fa-eye-slash text-muted" title="Slepá inventúra"></i>
          <?php endif; ?></td>
        <td><?= h($r['name']) ?></td>
        <td><?= h($r['wh_code']) ?> – <?= h($r['wh_name']) ?></td>
        <td><?= h(fmt_date($r['inventory_date'])) ?></td>
        <td><?= status_badge((string)$r['status']) ?></td>
        <td class="hx-num"><?= (int)$r['counted_count'] ?> / <?= (int)$r['item_count'] ?></td>
        <td class="hx-num" style="color:<?= (float)$r['diff_value'] < 0 ? '#b3261e' : '#2e7d32' ?>"><?= fmt_money($r['diff_value']) ?></td>
        <td><?= h((string)$r['creator']) ?></td>
        <td><?= h((string)($r['closer'] ?? '—')) ?></td>
        <td>
          <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('inventory_form', ['id' => $r['id']]) ?>"><i class="fa-solid fa-pen-to-square"></i></a>
          <a class="btn btn-sm btn-outline-secondary py-0 px-1" target="_blank" title="Tlač inventúry"
             href="<?= url('inventory_print', ['id' => $r['id'], 't' => in_array($r['status'], ['CLOSED', 'CANCELLED'], true) ? 'result' : 'count']) ?>"><i class="fa-solid fa-print"></i></a>
          <?php if ($r['status'] !== 'CLOSED' && $r['status'] !== 'CANCELLED' && Auth::can('inventory.edit')): ?>
            <button type="submit" form="cancInv<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                    data-confirm="Zrušiť inventúru <?= h($r['number']) ?>?"><i class="fa-solid fa-xmark"></i></button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php foreach ($rows as $r): if ($r['status'] === 'CLOSED' || $r['status'] === 'CANCELLED') { continue; } ?>
  <form method="post" id="cancInv<?= (int)$r['id'] ?>" action="<?= url('inventory') ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
