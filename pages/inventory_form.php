<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$uid = Auth::id();
$id  = get_int('id');

$inv = DB::one(
    'SELECT i.*, w.code AS wh_code, w.name AS wh_name, uc.full_name AS creator
     FROM inventories i
     JOIN warehouses w ON w.id = i.warehouse_id
     JOIN users uc ON uc.id = i.created_by
     WHERE i.id = :id AND i.company_id = :c',
    ['id' => $id, 'c' => $cid]
);
if (!$inv) {
    flash('danger', 'Inventúra nebola nájdená.');
    redirect(url('inventory'));
}
Auth::requireWarehouse((int)$inv['warehouse_id']);

$editable = in_array($inv['status'], ['OPEN', 'COUNTING'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    if ($act === 'savecounts') {
        Auth::require('inventory.edit');
        if (!$editable) {
            flash('danger', 'Inventúra už nie je otvorená.');
            redirect(url('inventory_form', ['id' => $id]));
        }
        $counts = $_POST['cnt'] ?? [];
        $notes  = $_POST['cnote'] ?? [];
        $n = 0;
        foreach ((array)$counts as $itemId => $val) {
            if ($val === '' || $val === null) {
                continue;
            }
            $itemId = (int)$itemId;
            $own = (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE id = :i AND inventory_id = :inv', ['i' => $itemId, 'inv' => $id]);
            if (!$own) {
                continue;
            }
            $qv = (float)str_replace([' ', ','], ['', '.'], (string)$val);
            if ($qv < 0) {
                flash('danger', 'Napočítané množstvo nemôže byť záporné.');
                continue;
            }
            try {
                Inventory::saveCount($itemId, $qv, $uid, (string)($notes[$itemId] ?? ''));
                $n++;
            } catch (Throwable $e) {
                flash('danger', h($e->getMessage()));
            }
        }
        Audit::log('INVENTORY', $id, 'COUNT', 'Zápis ' . $n . ' inventúrnych položiek');
        flash('success', 'Zapísaných položiek: ' . $n . '.');
        redirect(url('inventory_form', ['id' => $id, 'f' => get_str('f')]));
    }

    if ($act === 'confirmrest') {
        Auth::require('inventory.edit');
        /* Na uzavretej inventúre by sa prepísali zapísané počty v histórii. */
        if (!$editable) {
            flash('danger', 'Inventúra už nie je otvorená.');
            redirect(url('inventory_form', ['id' => $id]));
        }
        /* Tovar, ktorý sa našiel na inom regáli (nález), sa na pôvodnom
           regáli NEPOTVRDÍ naslepo. Potvrdením by systém uveril, že leží
           aj tam, a nájdený kus by skončil ako prebytok namiesto presunu
           na správne miesto. Tieto položky treba spočítať (často je tam 0). */
        $hold = DB::all(
            'SELECT ii.id, p.code, l.code AS loc FROM inventory_items ii
               JOIN products p ON p.id = ii.product_id
               LEFT JOIN locations l ON l.id = ii.location_id
              WHERE ii.inventory_id = :i AND ii.is_counted = 0
                AND ii.product_id IN (SELECT f.product_id FROM inventory_items f
                                       WHERE f.inventory_id = :i2 AND f.is_counted = 1
                                         AND f.counted_quantity > f.system_quantity)',
            ['i' => $id, 'i2' => $id]);
        $holdIds = array_map(static fn($r) => (int)$r['id'], $hold);
        DB::q(
            'UPDATE inventory_items
             SET counted_quantity = system_quantity, difference_quantity = 0, difference_value = 0,
                 is_counted = 1, counted_by = :u, counted_at = NOW()
             WHERE inventory_id = :i AND is_counted = 0'
            . ($holdIds ? ' AND id NOT IN (' . implode(',', $holdIds) . ')' : ''),
            ['u' => $uid, 'i' => $id]
        );
        Audit::log('INVENTORY', $id, 'CONFIRM_REST', 'Hromadné potvrdenie nezapísaných položiek'
                   . ($hold ? ' (nepotvrdené pre nález inde: ' . count($hold) . ')' : ''));
        if ($hold) {
            $names = array_map(static fn($r) => $r['code'] . ' na ' . ($r['loc'] ?: 'bez lokácie'), array_slice($hold, 0, 8));
            flash('warning', 'Nezapísané položky sú potvrdené bez rozdielu – okrem ' . count($hold)
                . ' položiek tovaru, ktorý sa našiel navyše na inom regáli: ' . implode(', ', $names)
                . (count($hold) > 8 ? ' …' : '') . '. Tie spočítajte (ak tam tovar nie je, zapíšte 0). '
                . 'Pri uzavretí sa potom nájdený tovar presunie na správne miesto namiesto prebytku.');
        } else {
            flash('info', 'Nezapísané položky boli potvrdené v systémovom stave (bez rozdielu).');
        }
        redirect(url('inventory_form', ['id' => $id]));
    }

    if ($act === 'recount' || $act === 'recount_cancel') {
        Auth::require('inventory.edit');
        if (!$editable) {
            flash('danger', 'Inventúra už nie je otvorená.');
            redirect(url('inventory_form', ['id' => $id]));
        }
        if ($act === 'recount') {
            $n = Inventory::startRecount($id, post_int('other', 1) === 1);
            Audit::log('INVENTORY', $id, 'RECOUNT', 'Na prepočítanie poslaných rozdielov: ' . $n);
            flash($n ? 'success' : 'info', $n
                ? 'Na prepočítanie čaká ' . $n . ' položiek s rozdielom. Skladníci ich v skeneri nájdu pod tlačidlom „Prepočítanie rozdielov“.'
                : 'Nie je čo prepočítať – žiadna zapísaná položka nemá rozdiel (alebo už bola prepočítaná).');
        } else {
            $n = Inventory::cancelRecount($id);
            Audit::log('INVENTORY', $id, 'RECOUNT_CANCEL', 'Zrušené prepočítanie: ' . $n);
            flash('info', 'Prepočítanie zrušené pri ' . $n . ' položkách – platí prvý počet.');
        }
        redirect(url('inventory_form', ['id' => $id]));
    }

    if ($act === 'close') {
        Auth::require('inventory.close');
        $res = Inventory::close($id, $uid);
        flash($res['ok'] ? 'success' : 'danger', h($res['message']));
        redirect(url('inventory_form', ['id' => $id]));
    }

    if ($act === 'regenerate') {
        Auth::require('inventory.edit');
        try {
            $n = Inventory::generateItems($id, post_str('mode', 'stock'));
            flash('success', 'Položky boli aktualizované (' . $n . ').');
        } catch (Throwable $e) {
            flash('danger', h($e->getMessage()));
        }
        redirect(url('inventory_form', ['id' => $id]));
    }
}

/* ---------- filter zobrazenia ---------- */
$f = get_str('f');
$q = get_str('q');
$where  = ['ii.inventory_id = :i'];
$params = ['i' => $id];
if ($f === 'uncounted') {
    $where[] = 'ii.is_counted = 0';
} elseif ($f === 'diff') {
    $where[] = 'ii.difference_quantity <> 0';
} elseif ($f === 'counted') {
    $where[] = 'ii.is_counted = 1';
} elseif ($f === 'recount') {
    $where[] = 'ii.recount = 1';
} elseif ($f === 'recounted') {
    $where[] = 'ii.recount = 2';
}
if ($q !== '') {
    $where[] = '(p.code LIKE :q1 OR p.name LIKE :q2)';
    $params['q1'] = $params['q2'] = '%' . $q . '%';
}
$whereSql = implode(' AND ', $where);

$items = DB::all(
    "SELECT ii.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code, l.code AS loc_code,
            us.full_name AS counter_name, uf.full_name AS first_name
     FROM inventory_items ii
     JOIN products p ON p.id = ii.product_id
     JOIN units u ON u.id = p.unit_id
     LEFT JOIN locations l ON l.id = ii.location_id
     LEFT JOIN users us ON us.id = ii.counted_by
     LEFT JOIN users uf ON uf.id = ii.first_by
     WHERE $whereSql
     ORDER BY p.code LIMIT 2000",
    $params
);

$stats = DB::one(
    'SELECT COUNT(*) AS total, SUM(is_counted) AS counted,
            COALESCE(SUM(CASE WHEN difference_quantity > 0 THEN difference_value END),0) AS surplus,
            COALESCE(SUM(CASE WHEN difference_quantity < 0 THEN difference_value END),0) AS shortage,
            COALESCE(SUM(difference_value),0) AS diff_total,
            SUM(CASE WHEN difference_quantity <> 0 THEN 1 ELSE 0 END) AS diff_count,
            SUM(CASE WHEN recount = 1 THEN 1 ELSE 0 END) AS recount_wait,
            SUM(CASE WHEN recount = 2 THEN 1 ELSE 0 END) AS recount_done
     FROM inventory_items WHERE inventory_id = :i',
    ['i' => $id]
) ?: ['total' => 0, 'counted' => 0, 'surplus' => 0, 'shortage' => 0, 'diff_total' => 0, 'diff_count' => 0,
      'recount_wait' => 0, 'recount_done' => 0];

$PAGE_TITLE = 'Inventúra ' . $inv['number'];
$PAGE_ICON  = 'list-check';
$PAGE_SUBTITLE = $inv['wh_code'] . ' – ' . $inv['name'] . ' (' . status_name((string)$inv['status']) . ')';
$ifA = [];
if ($editable && Auth::can('inventory.edit')) {
    $ifA[] = ['floppy-disk', "Uložiť\nzápis", '#', 'big', null, 'submit' => 'cntForm'];
    $ifA[] = ['check-double', 'Potvrdiť zvyšok bez rozdielu', '#', 'small', null, 'post' => ['act' => 'confirmrest'],
              'confirm' => 'Potvrdiť všetky nezapísané položky v systémovom stave?'];
    $ifA[] = ['arrows-rotate', 'Obnoviť systémový stav', '#', 'small', null,
              'post' => ['act' => 'regenerate', 'mode' => 'stock'],
              'confirm' => 'Znovu načítať systémové stavy pre nezapísané položky?'];
    $ifA[] = ['file-arrow-up', 'Import zápisu', url('import'), 'small', null];
    $ifA[] = ['rotate', "Prepočítať\nrozdiely", '#', 'big', null, 'post' => ['act' => 'recount', 'other' => 1],
              'confirm' => 'Poslať všetky položky s rozdielom na prepočítanie? Prepočítať ich musí v skeneri iný skladník, '
                         . 'než ktorý ich počítal prvýkrát. Kým sa neprepočítajú, inventúra sa nedá uzavrieť.'];
    $ifA[] = ['user-check', 'Prepočítať rozdiely (aj ten istý človek)', '#', 'small', null,
              'post' => ['act' => 'recount', 'other' => 0],
              'confirm' => 'Poslať rozdiely na prepočítanie tak, aby ich mohol prepočítať ktokoľvek, aj ten, kto ich počítal prvýkrát?'];
    if ((int)$stats['recount_wait'] > 0) {
        $ifA[] = ['ban', 'Zrušiť prepočítanie', '#', 'small', null, 'post' => ['act' => 'recount_cancel'],
                  'confirm' => 'Zrušiť čakajúce prepočítanie? Pri týchto položkách zostane platiť prvý počet.'];
    }
}
if ($editable && Auth::can('inventory.close')) {
    $ifA[] = ['lock', "Uzavrieť a\nzaúčtovať", '#', 'big', null, 'post' => ['act' => 'close'],
              'confirm' => 'Uzavrieť inventúru? Tovar nájdený na inom regáli sa presunie tam, kde naozaj leží; zvyšné rozdiely sa zapíšu dokladmi inventúrneho prebytku a manka a zrealizujú sa na sklad.'];
}
$ifA[] = ['print', 'Hárok na počítanie', url('inventory_print', ['id' => $id, 't' => 'count']), 'small', null, 'target' => '_blank'];
$ifA[] = ['print', 'Inventúrny súpis', url('inventory_print', ['id' => $id, 't' => 'result']), 'small', null, 'target' => '_blank'];
$ifA[] = ['arrow-left', 'Späť na zoznam', url('inventory'), 'small', null];
$RIBBON['actions'] = [['Inventúra', $ifA]];
include __DIR__ . '/../views/header.php';
?>
<div class="hx-toolbar">
  <form method="get" action="index.php">
    <input type="hidden" name="p" value="inventory_form"><input type="hidden" name="id" value="<?= $id ?>">
    <input type="text" name="q" class="form-control" style="width:180px" placeholder="Kód alebo názov…" value="<?= h($q) ?>">
    <select name="f" class="form-select" style="width:170px" data-autosubmit>
      <option value="">— všetky položky —</option>
      <option value="uncounted" <?= $f === 'uncounted' ? 'selected' : '' ?>>Nezapísané</option>
      <option value="counted"   <?= $f === 'counted' ? 'selected' : '' ?>>Zapísané</option>
      <option value="diff"      <?= $f === 'diff' ? 'selected' : '' ?>>Iba rozdiely</option>
      <option value="recount"   <?= $f === 'recount' ? 'selected' : '' ?>>Čaká na prepočítanie</option>
      <option value="recounted" <?= $f === 'recounted' ? 'selected' : '' ?>>Prepočítané</option>
    </select>
    <button class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i></button>
  </form>
</div>

<div class="row g-2 mb-2">
  <div class="col-md-2"><div class="hx-kpi"><span class="k-label">Položiek</span><span class="k-value" style="font-size:18px"><?= (int)$stats['total'] ?></span></div></div>
  <div class="col-md-2"><div class="hx-kpi k-green"><span class="k-label">Zapísaných</span><span class="k-value" style="font-size:18px"><?= (int)$stats['counted'] ?></span></div></div>
  <div class="col-md-2"><div class="hx-kpi k-amber"><span class="k-label">S rozdielom</span><span class="k-value" style="font-size:18px"><?= (int)$stats['diff_count'] ?></span></div></div>
  <div class="col-md-2"><div class="hx-kpi k-green"><span class="k-label">Prebytok</span><span class="k-value" style="font-size:16px"><?= fmt_money($stats['surplus']) ?></span></div></div>
  <div class="col-md-2"><div class="hx-kpi k-red"><span class="k-label">Manko</span><span class="k-value" style="font-size:16px"><?= fmt_money($stats['shortage']) ?></span></div></div>
  <div class="col-md-2"><div class="hx-kpi"><span class="k-label">Rozdiel spolu</span><span class="k-value" style="font-size:16px"><?= fmt_money($stats['diff_total']) ?></span></div></div>
</div>

<?php if ((int)$stats['recount_wait'] > 0 || (int)$stats['recount_done'] > 0): ?>
  <div class="alert <?= (int)$stats['recount_wait'] > 0 ? 'alert-warning' : 'alert-success' ?> hx-alert">
    <i class="fa-solid fa-rotate"></i>
    <strong>Prepočítanie rozdielov:</strong>
    čaká <?= (int)$stats['recount_wait'] ?>, prepočítané <?= (int)$stats['recount_done'] ?>.
    <?php if ((int)$stats['recount_wait'] > 0): ?>
      Skladníci ich nájdu v skeneri v inventúre pod tlačidlom „Prepočítanie rozdielov“<?= (int)$inv['recount_other'] === 1
        ? '; prepočítať musí iný človek, než ktorý počítal prvýkrát' : '' ?>. Kým čakajú, inventúra sa nedá uzavrieť.
    <?php endif; ?>
    <a href="<?= url('inventory_form', ['id' => $id, 'f' => (int)$stats['recount_wait'] > 0 ? 'recount' : 'recounted']) ?>">Zobraziť</a>
  </div>
<?php endif; ?>

<form method="post" id="cntForm" data-main class="hx-form hx-items" action="<?= url('inventory_form', ['id' => $id, 'f' => $f]) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="savecounts">
  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead><tr>
        <th style="width:110px">Kód</th><th>Názov tovaru</th><th style="width:95px">Lokácia</th>
        <th style="width:85px">Šarža</th><th style="width:45px">MJ</th>
        <th style="width:100px" class="hx-num">Systém</th>
        <th style="width:110px" class="hx-num">Napočítané</th>
        <th style="width:100px" class="hx-num">Rozdiel</th>
        <th style="width:90px" class="hx-num">Cena</th>
        <th style="width:105px" class="hx-num">Hodnota rozdielu</th>
        <th style="width:150px">Poznámka</th>
        <th style="width:130px">Zapísal</th>
      </tr></thead>
      <tbody>
      <?php if (!$items): ?>
        <tr><td colspan="12" class="hx-empty">Žiadne položky zodpovedajúce filtru.</td></tr>
      <?php endif; ?>
      <?php foreach ($items as $it):
        $d = (float)$it['difference_quantity']; ?>
        <tr>
          <td><a href="<?= url('product_card', ['id' => $it['product_id']]) ?>" target="_blank"><?= h($it['product_code']) ?></a></td>
          <td><?= h($it['product_name']) ?></td>
          <td><?= h((string)($it['loc_code'] ?? '—')) ?></td>
          <td><?= h((string)$it['batch_no']) ?: '—' ?></td>
          <td><?= h($it['unit_code']) ?></td>
          <td class="hx-num">
            <?php if ((int)$inv['is_blind'] === 1 && (int)$it['is_counted'] !== 1): ?>
              <span class="text-muted" title="Slepá inventúra – systémový stav sa odhalí až po zapísaní">skryté</span>
            <?php else: ?>
              <?= fmt_qty($it['system_quantity']) ?>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($editable): ?>
              <input type="number" step="0.001" name="cnt[<?= (int)$it['id'] ?>]" class="form-control text-end"
                     value="<?= (int)$it['is_counted'] ? h((string)$it['counted_quantity']) : '' ?>" placeholder="—">
            <?php else: ?>
              <span class="hx-num d-block"><?= fmt_qty($it['counted_quantity']) ?></span>
            <?php endif; ?>
          </td>
          <td class="hx-num" style="color:<?= $d < 0 ? '#b3261e' : ($d > 0 ? '#2e7d32' : '#6b7c8d') ?>">
            <strong><?= (int)$it['is_counted'] ? ($d > 0 ? '+' : '') . fmt_qty($d) : '—' ?></strong></td>
          <td class="hx-num"><?= fmt_money($it['unit_price'], 4) ?></td>
          <td class="hx-num" style="color:<?= (float)$it['difference_value'] < 0 ? '#b3261e' : '#2e7d32' ?>">
            <?= (int)$it['is_counted'] ? fmt_money($it['difference_value']) : '—' ?></td>
          <td>
            <?php if ($editable): ?>
              <input name="cnote[<?= (int)$it['id'] ?>]" class="form-control" maxlength="255" value="<?= h((string)$it['note']) ?>">
            <?php else: ?><?= h((string)$it['note']) ?><?php endif; ?>
          </td>
          <td><?= h((string)($it['counter_name'] ?? '')) ?><br>
              <small class="text-muted"><?= h(fmt_datetime($it['counted_at'])) ?></small>
              <?php if ((int)($it['recount'] ?? 0) === 1): ?>
                <br><span class="badge text-bg-warning" title="1. počet <?= h(fmt_qty((float)$it['first_quantity'])) ?> – <?= h((string)($it['first_name'] ?? '')) ?>">čaká na prepočítanie</span>
              <?php elseif ((int)($it['recount'] ?? 0) === 2): ?>
                <br><span class="badge text-bg-success" title="1. počet <?= h(fmt_qty((float)$it['first_quantity'])) ?> – <?= h((string)($it['first_name'] ?? '')) ?>">prepočítané</span>
              <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</form>

<?php if (count($items) >= 2000): ?>
  <div class="alert alert-warning hx-alert mt-2"><i class="fa-solid fa-triangle-exclamation"></i>
    Zobrazených je prvých 2000 položiek. Použite filter alebo vyhľadávanie na zúženie výberu.</div>
<?php endif; ?>

<?php if ((int)$inv['is_blind'] === 1): ?>
  <div class="alert alert-info hx-alert">
    <i class="fa-solid fa-eye-slash"></i> <strong>Slepá inventúra.</strong>
    Systémový stav sa pri nespočítaných položkách nezobrazuje – ani tu, ani v termináli.
    Odhalí sa až po zapísaní napočítaného množstva, aby počítajúci nebol ovplyvnený tým,
    koľko „má byť“.
  </div>
<?php endif; ?>


<?php
/* Prílohy a komentáre – ten istý panel ako na ostatných detailoch. */
$NOTES_ENTITY = 'INVENTORY';
$NOTES_ID = (int)($id ?? 0);
include __DIR__ . '/../views/notes.php';
?>

<?php include __DIR__ . '/../views/footer.php'; ?>
