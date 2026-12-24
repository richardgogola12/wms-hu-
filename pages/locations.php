<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid  = Auth::companyId();
/* Lokácie patria skladu z pätičky. Odkaz zo zoznamu skladov (?wh=)
   sklad v pätičke prepne – a adresa sa hneď očistí, aby neskoršia
   zmena v pätičke nebola prebitá starým parametrom. */
$askWh = get_int('wh');
if ($askWh > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (!Context::setWarehouse($askWh)) {
        flash('danger', 'Na tento sklad nemáte prístup.');
    }
    $q = $_GET;
    unset($q['wh'], $q['p']);
    redirect(url('locations', $q));
}
$whId = Context::warehouseId();
if ($whId > 0 && !own_warehouse($whId)) {
    $whId = 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('warehouse.edit');
    $act = post_str('act');
    $id  = post_int('id');
    $targetWh = require_context_wh(url('locations'));

    if ($act === 'save') {
        $code = strtoupper(post_str('code'));
        if ($code === '') {
            flash('danger', 'Kód lokácie je povinný.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM locations WHERE warehouse_id = :w AND code = :k AND id <> :i',
                               ['w' => $targetWh, 'k' => $code, 'i' => $id]) > 0) {
            flash('danger', 'Lokácia s kódom ' . h($code) . ' už na tomto sklade existuje.');
        } else {
            $data = [
                'warehouse_id' => $targetWh,
                'code'         => $code,
                'name'         => post_str('name') ?: null,
                'zone'         => post_str('zone') ?: null,
                'rack'         => post_str('rack') ?: null,
                'shelf_level'  => post_str('shelf_level') ?: null,
                'pos_code'     => post_str('pos_code') ?: null,
                'capacity'      => post_num('capacity'),
                'max_weight_kg' => post_num('max_weight_kg'),
                'max_volume_m3' => post_num('max_volume_m3'),
                'capacity_mode' => in_array(post_str('capacity_mode'), ['OFF','WARN','BLOCK'], true)
                                   ? post_str('capacity_mode') : 'OFF',
                'is_active'    => post_int('is_active') ? 1 : 0,
            ];
            if ($id > 0) {
                /* Bez `company_id` sa dala cudzia lokácia presunúť do
                   svojho skladu – aj so zásobami, ktoré na nej ležali. */
                $patri = (int)DB::val(
                    'SELECT COUNT(*) FROM locations l JOIN warehouses w ON w.id = l.warehouse_id
                      WHERE l.id = :i AND w.company_id = :c',
                    ['i' => $id, 'c' => $cid], 0
                );
                if (!$patri) {
                    flash('danger', 'Lokácia nepatrí tejto spoločnosti.');
                    redirect(url('locations'));
                }
                DB::update('locations', $data, 'id = :id', ['id' => $id]);
                Audit::log('LOCATION', $id, 'UPDATE', 'Úprava lokácie ' . $code);
                flash('success', 'Lokácia bola uložená.');
            } else {
                $id = DB::insert('locations', $data);
                Audit::log('LOCATION', $id, 'CREATE', 'Vytvorenie lokácie ' . $code);
                flash('success', 'Lokácia bola vytvorená.');
            }
        }
        redirect(url('locations', []));
    }

    if ($act === 'generate') {
        $from = post_str('range_from');
        $to   = post_str('range_to');
        try {
            $res = LocationRange::expand($from, $to);
        } catch (Throwable $e) {
            flash('danger', h($e->getMessage()));
            redirect(url('locations', ['gen' => 1, 'f' => $from, 't' => $to]));
        }
        $codes = $res['codes'];

        /* náhľad pred zápisom */
        if (post_int('preview') === 1) {
            $_SESSION['locgen'] = ['from' => $from, 'to' => $to,
                                   'codes' => $codes, 'zone' => post_str('zone'),
                                   'name' => post_str('name_tpl'), 'capacity' => post_num('capacity')];
            redirect(url('locations', ['gen' => 2]));
        }

        $zone = post_str('zone') ?: null;
        $tpl  = post_str('name_tpl');
        $cap  = post_num('capacity');
        $created = $skipped = 0;
        DB::begin();
        try {
            foreach ($codes as $code) {
                $exists = (int)DB::val('SELECT COUNT(*) FROM locations WHERE warehouse_id = :w AND code = :k',
                                       ['w' => $targetWh, 'k' => $code]);
                if ($exists) {
                    $skipped++;
                    continue;
                }
                DB::insert('locations', [
                    'warehouse_id' => $targetWh,
                    'code'         => $code,
                    'name'         => $tpl !== '' ? str_replace('{kod}', $code, $tpl) : null,
                    'zone'         => $zone,
                    'capacity'     => $cap,
                    'is_active'    => 1,
                ]);
                $created++;
            }
            DB::commit();
            Audit::log('LOCATION', 0, 'GENERATE',
                       'Hromadné vytvorenie lokácií ' . $from . ' – ' . $to . ': ' . $created . ' nových');
            flash('success', 'Vytvorených lokácií: <b>' . $created . '</b>'
                . ($skipped ? ', preskočených (už existovali): ' . $skipped : '') . '.');
        } catch (Throwable $e) {
            DB::rollback();
            flash('danger', 'Chyba pri vytváraní: ' . h($e->getMessage()));
        }
        unset($_SESSION['locgen']);
        redirect(url('locations', []));
    }

    if ($act === 'delete') {
        $patri = (int)DB::val(
            'SELECT COUNT(*) FROM locations l JOIN warehouses w ON w.id = l.warehouse_id
              WHERE l.id = :i AND w.company_id = :c',
            ['i' => $id, 'c' => $cid], 0
        );
        if (!$patri) {
            flash('danger', 'Lokácia nepatrí tejto spoločnosti.');
            redirect(url('locations'));
        }
        /* Okrem zásoby treba pozrieť aj to, čo na lokáciu ešte len
           ukazuje. Zmazaná lokácia inak zostane visieť na rozpracovaných
           dokladoch a pri ich realizácii vznikne zásoba na mieste, ktoré
           neexistuje a nikto ho fyzicky nenájde. */
        $viazane = (int)DB::val(
            "SELECT (SELECT COUNT(*) FROM document_items di JOIN documents d ON d.id = di.document_id
                      WHERE d.status <> 'CANCELLED'
                        AND (di.location_id = :i1 OR di.target_location_id = :i2))
                  + (SELECT COUNT(*) FROM products WHERE default_location_id = :i3)
                  + (SELECT COUNT(*) FROM stock_blocks WHERE location_id = :i4)
                  + (SELECT COUNT(*) FROM serial_numbers WHERE location_id = :i5)",
            ['i1' => $id, 'i2' => $id, 'i3' => $id, 'i4' => $id, 'i5' => $id], 0
        );
        $used = (int)DB::val('SELECT COUNT(*) FROM stock_items WHERE location_id = :i AND quantity <> 0', ['i' => $id]);
        $used += $viazane;
        if ($used > 0) {
            DB::q('UPDATE locations SET is_active = 0 WHERE id = :i', ['i' => $id]);
            flash('warning', 'Na lokácii sú zásoby – bola iba deaktivovaná.');
        } else {
            DB::q('DELETE FROM locations WHERE id = :i', ['i' => $id]);
            flash('success', 'Lokácia bola zmazaná.');
        }
        Audit::log('LOCATION', $id, 'DELETE', 'Mazanie / deaktivácia lokácie');
        redirect(url('locations', []));
    }
}

$editId = get_int('edit');
$edit   = $editId ? DB::one(
    'SELECT l.* FROM locations l JOIN warehouses w ON w.id = l.warehouse_id
     WHERE l.id = :i AND w.company_id = :c AND l.warehouse_id = :w',
    ['i' => $editId, 'c' => $cid, 'w' => $whId]
) : null;

/* Lokácií býva v rozbehnutom sklade aj niekoľko tisíc – filter preto
   patrí na server a zoznam sa stránkuje. */
$grid = new GridQuery([
    'code'     => ['sql' => 'l.code',       'type' => 'text'],
    'name'     => ['sql' => 'l.name',       'type' => 'text'],
    'zone'     => ['sql' => 'l.zone',       'type' => 'text'],
    'rack'     => ['sql' => 'l.rack',       'type' => 'text'],
    'shelf'    => ['sql' => 'l.shelf_level', 'type' => 'text'],
    'pos'      => ['sql' => 'l.pos_code',   'type' => 'text'],
    'capacity' => ['sql' => 'l.capacity',   'type' => 'number'],
    'cards'    => ['sql' => 'card_count',   'type' => 'number', 'having' => true],
    'qty'      => ['sql' => 'qty',          'type' => 'number', 'having' => true],
    'active'   => ['sql' => 'l.is_active', 'type' => 'enum',
                   'enum' => ['1' => 'Aktívna', '0' => 'Neaktívna']],
]);
$locArgs   = ['w' => $whId];
$locWhere  = 'l.warehouse_id = :w' . $grid->whereSql($locArgs);
$locHaving = $grid->havingSql($locArgs, '');

$locTotal = $locHaving === ''
    ? (int)DB::val("SELECT COUNT(*) FROM locations l WHERE $locWhere", $locArgs, 0)
    : (int)DB::val("SELECT COUNT(*) FROM (SELECT l.id,
          (SELECT COUNT(*) FROM stock_items si WHERE si.location_id = l.id AND si.quantity <> 0) AS card_count,
          (SELECT COALESCE(SUM(si.quantity),0) FROM stock_items si WHERE si.location_id = l.id) AS qty
          FROM locations l WHERE $locWhere $locHaving) t", $locArgs, 0);

$rows = DB::all(
    "SELECT l.*,
            (SELECT COUNT(*) FROM stock_items si WHERE si.location_id = l.id AND si.quantity <> 0) AS card_count,
            (SELECT COALESCE(SUM(si.quantity),0) FROM stock_items si WHERE si.location_id = l.id) AS qty
     FROM locations l WHERE $locWhere $locHaving
     ORDER BY " . $grid->orderSql('l.code ASC') . $grid->limitSql(),
    $locArgs
);

$PAGE_TITLE = 'Skladové lokácie';
$PAGE_ICON  = 'table-cells-large';
$RIBBON['actions'] = [['Lokácie', array_values(array_filter([
    Auth::can('warehouse.edit')
        ? ['table-cells', "Hromadné\nvytvorenie", url('locations', ['gen' => 1]), 'big', null] : null,
    ['barcode', "Tlač etikiet\npre skener", url('location_labels'), 'big', null, 'target' => '_blank'],
]))]];
include __DIR__ . '/../views/header.php';
?>
<?= wh_badge() ?>
<?php if ($whId <= 0) { include __DIR__ . '/../views/footer.php'; return; } ?>
<?php
/* ============ HROMADNÉ VYTVORENIE LOKÁCIÍ ============ */
$gen = get_int('gen');
if ($gen === 2 && !empty($_SESSION['locgen'])):
    $g = $_SESSION['locgen'];
    $existing = [];
    foreach (DB::all('SELECT code FROM locations WHERE warehouse_id = :w', ['w' => (int)$g['wh']]) as $e) {
        $existing[$e['code']] = true;
    }
    $newCount = 0;
    foreach ($g['codes'] as $c) {
        if (!isset($existing[$c])) {
            $newCount++;
        }
    }
?>
  <form method="post" class="hx-form">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="generate">
    <input type="hidden" name="range_from" value="<?= h((string)$g['from']) ?>">
    <input type="hidden" name="range_to" value="<?= h((string)$g['to']) ?>">
    <input type="hidden" name="zone" value="<?= h((string)$g['zone']) ?>">
    <input type="hidden" name="name_tpl" value="<?= h((string)$g['name']) ?>">
    <input type="hidden" name="capacity" value="<?= h((string)$g['capacity']) ?>">

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-eye"></i> Náhľad – <?= count($g['codes']) ?> lokácií
        (<?= h((string)$g['from']) ?> – <?= h((string)$g['to']) ?>)</div>
      <div class="hx-panel-body">
        <div class="row g-2 mb-2">
          <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Celkom v rozsahu</span>
            <span class="k-value"><?= count($g['codes']) ?></span></div></div>
          <div class="col-md-3"><div class="hx-kpi k-green"><span class="k-label">Nových</span>
            <span class="k-value"><?= $newCount ?></span></div></div>
          <div class="col-md-3"><div class="hx-kpi k-amber"><span class="k-label">Už existujú</span>
            <span class="k-value"><?= count($g['codes']) - $newCount ?></span>
            <span class="k-sub">preskočia sa</span></div></div>
        </div>

        <div style="max-height:220px;overflow-y:auto;background:#fbfcfd;border:1px solid var(--hx-border);padding:8px">
          <?php foreach ($g['codes'] as $c): ?>
            <span class="badge <?= isset($existing[$c]) ? 'bg-secondary' : 'bg-success' ?>"
                  style="font-size:11px;margin:1px"><?= h($c) ?></span>
          <?php endforeach; ?>
        </div>

        <div class="mt-3">
          <button class="btn btn-sm btn-success" <?= $newCount === 0 ? 'disabled' : '' ?>>
            <i class="fa-solid fa-check"></i> Vytvoriť <?= $newCount ?> lokácií</button>
          <a class="btn btn-sm btn-secondary" href="<?= url('locations', ['gen' => 1]) ?>">Späť na zadanie</a>
          <a class="btn btn-sm btn-outline-secondary" href="<?= url('locations', []) ?>">Zrušiť</a>
        </div>
      </div>
    </div>
  </form>

<?php elseif ($gen === 1 && Auth::can('warehouse.edit')): ?>
  <form method="post" class="hx-form">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="generate">
    <input type="hidden" name="preview" value="1">

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-table-cells"></i> Hromadné vytvorenie lokácií</div>
      <div class="hx-panel-body">
        <div class="row">
          <div class="col-md-3 mb-r">
            <label class="hx-req">Od kódu</label>
            <input name="range_from" class="form-control" required placeholder="A1.01.01"
                   style="text-transform:uppercase" value="<?= h(get_str('f')) ?>">
          </div>
          <div class="col-md-3 mb-r">
            <label class="hx-req">Po kód</label>
            <input name="range_to" class="form-control" required placeholder="A2.05.05"
                   style="text-transform:uppercase" value="<?= h(get_str('t')) ?>">
          </div>
          <div class="col-md-2 mb-r">
            <label>Zóna</label>
            <input name="zone" class="form-control" maxlength="30">
          </div>
          <div class="col-md-2 mb-r">
            <label>Kapacita</label>
            <input type="number" step="0.001" name="capacity" class="form-control text-end" value="0">
          </div>
          <div class="col-md-2 mb-r">
            <label>Názov (voliteľné)</label>
            <input name="name_tpl" class="form-control" placeholder="Regál {kod}">
          </div>
        </div>

        <div class="alert alert-info py-2" style="font-size:12px">
          <i class="fa-solid fa-circle-info"></i>
          Systém prejde všetky kombinácie medzi zadanými kódmi. Kódy musia mať rovnaký počet
          častí aj rovnaké oddeľovače.
          <div class="mt-2">
            <code>A1.01.01</code> – <code>A2.05.05</code> → 2 × 5 × 5 = <strong>50 lokácií</strong><br>
            <code>A-01-01</code> – <code>A-03-04</code> → 3 × 4 = <strong>12 lokácií</strong><br>
            <code>REG01</code> – <code>REG10</code> → <strong>10 lokácií</strong>
          </div>
          <div class="mt-2">Doplnenie núl sa zachová (<code>01</code> → <code>01, 02 … 10</code>).
            V názve môžete použiť zástupný text <code>{kod}</code>. Maximálne
            <?= LocationRange::MAX ?> lokácií naraz; existujúce sa preskočia.</div>
        </div>

        <button class="btn btn-sm btn-primary"><i class="fa-solid fa-eye"></i> Zobraziť náhľad</button>
        <a class="btn btn-sm btn-secondary" href="<?= url('locations', []) ?>">Zrušiť</a>
      </div>
    </div>
  </form>
<?php endif; ?>

<div class="row g-2">
  <div class="col-lg-8">
    <?php
    $GRID_PAGE = 'locations';
    $GRID_KEEP = [];
    /* Formulár filtra musí stáť mimo tabuľky – HTML nedovoľuje
       <form> ako rodiča <table> a prehliadač by ho vytiahol von. */
    include __DIR__ . '/../views/grid_form.php';
    ?>
    <div class="hx-grid-wrap">
      <table class="hx-grid" data-server-filter="1">
        <?php
        $GRID_Q    = $grid;
        $GRID_PAGE = 'locations';
        $GRID_KEEP = [];
        $GRID_COLS = [
            'code'     => ['Kód',      'width' => 110],
            'name'     => ['Názov'],
            'zone'     => ['Zóna',     'width' => 70],
            'rack'     => ['Regál',    'width' => 70],
            'shelf'    => ['Polica',   'width' => 70],
            'pos'      => ['Pozícia',  'width' => 70],
            'capacity' => ['Kapacita', 'width' => 90,  'num' => true],
            'cards'    => ['Karty',    'width' => 70,  'num' => true],
            'qty'      => ['Množstvo', 'width' => 100, 'num' => true],
            'active'   => ['Stav',     'width' => 90],
            '__act'    => ['Akcie',    'width' => 90],
        ];
        include __DIR__ . '/../views/grid_filters.php';
        ?>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="11" class="hx-empty">Na tomto sklade nie sú definované lokácie.</td></tr><?php endif; ?>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><strong><?= h($r['code']) ?></strong></td>
            <td><?= h((string)$r['name']) ?></td>
            <td><?= h((string)$r['zone']) ?></td>
            <td><?= h((string)$r['rack']) ?></td>
            <td><?= h((string)$r['shelf_level']) ?></td>
            <td><?= h((string)$r['pos_code']) ?></td>
            <td class="hx-num"><?= fmt_qty($r['capacity']) ?></td>
            <td class="hx-num"><?= (int)$r['card_count'] ?></td>
            <td class="hx-num"><?= fmt_qty($r['qty']) ?></td>
            <td><?= (int)$r['is_active'] ? '<span class="hx-status st-posted">Aktívna</span>' : '<span class="hx-status st-cancelled">Neaktívna</span>' ?></td>
            <td>
              <?php if (Auth::can('warehouse.edit')): ?>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('locations', ['edit' => $r['id']]) ?>" data-modal="Lokácia"><i class="fa-solid fa-pen"></i></a>
                <button type="submit" form="delLoc<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                        data-confirm="Zmazať lokáciu <?= h($r['code']) ?>?"><i class="fa-solid fa-trash"></i></button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?= paginator($locTotal, $grid->page(), $grid->perPage(), 'locations',
                  $grid->queryArgs()) ?>
  </div>

  <?php if (Auth::can('warehouse.edit')): ?>
  <div class="col-lg-4" data-frag>
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-<?= $edit ? 'pen' : 'plus' ?>"></i>
          <?= $edit ? 'Úprava lokácie' : 'Nová lokácia' ?></div>
        <div class="hx-panel-body">
          <div class="mb-r"><label class="hx-req">Kód</label>
            <input name="code" class="form-control" required maxlength="30" style="text-transform:uppercase"
                   placeholder="napr. A-01-03" value="<?= h((string)($edit['code'] ?? '')) ?>"></div>
          <div class="mb-r"><label>Názov / popis</label>
            <input name="name" class="form-control" maxlength="120" value="<?= h((string)($edit['name'] ?? '')) ?>"></div>
          <div class="row">
            <div class="col-6 mb-r"><label>Zóna</label>
              <input name="zone" class="form-control" value="<?= h((string)($edit['zone'] ?? '')) ?>"></div>
            <div class="col-6 mb-r"><label>Regál</label>
              <input name="rack" class="form-control" value="<?= h((string)($edit['rack'] ?? '')) ?>"></div>
            <div class="col-6 mb-r"><label>Polica</label>
              <input name="shelf_level" class="form-control" value="<?= h((string)($edit['shelf_level'] ?? '')) ?>"></div>
            <div class="col-6 mb-r"><label>Pozícia</label>
              <input name="pos_code" class="form-control" value="<?= h((string)($edit['pos_code'] ?? '')) ?>"></div>
            <div class="col-4 mb-r"><label>Max. kusov</label>
              <input type="number" step="0.001" name="capacity" class="form-control text-end"
                     value="<?= h((string)($edit['capacity'] ?? '0')) ?>"></div>
            <div class="col-4 mb-r"><label>Max. kg</label>
              <input type="number" step="0.001" name="max_weight_kg" class="form-control text-end"
                     value="<?= h((string)($edit['max_weight_kg'] ?? '0')) ?>"></div>
            <div class="col-4 mb-r"><label>Max. m³</label>
              <input type="number" step="0.0001" name="max_volume_m3" class="form-control text-end"
                     value="<?= h((string)($edit['max_volume_m3'] ?? '0')) ?>"></div>
            <div class="col-12 mb-r"><label>Pri prekročení limitu</label>
              <select name="capacity_mode" class="form-select">
                <?php foreach (Capacity::modes() as $cmK => $cmV): ?>
                  <option value="<?= h($cmK) ?>"
                    <?= (string)($edit['capacity_mode'] ?? 'OFF') === $cmK ? 'selected' : '' ?>>
                    <?= h($cmV) ?></option>
                <?php endforeach; ?>
              </select>
              <div class="text-muted" style="font-size:11px">
                Nula znamená „bez limitu". Paletové miesto sa oplatí strážiť tvrdo,
                policu s drobnotinou vôbec.</div></div>
          </div>
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="la" <?= (int)($edit['is_active'] ?? 1) ? 'checked' : '' ?>>
            <label class="form-check-label" for="la">Aktívna</label></div>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť</button>
          <?php if ($edit): ?><a class="btn btn-sm btn-secondary" href="<?= url('locations', []) ?>">Zrušiť</a><?php endif; ?>
        </div>
      </div>
    </form>
  </div>
  <?php endif; ?>
</div>

<?php foreach ($rows as $r): ?>
  <form method="post" id="delLoc<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
