<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** @var string $CURRENT_PAGE */
$cid = Auth::companyId();

/* Sklad zvolený v pätičke platí aj pre nástenku. Kedysi sa podľa neho
   riadili len reklamácie a zásielky – čísla, graf aj podlimitné zásoby
   ukazovali celú firmu, hoci mal človek vybraný jeden sklad. Keď nie je
   vybraný žiadny, berú sa všetky sklady, na ktoré má používateľ právo. */
$dW   = Context::warehouseId();
$whc  = static fn(string $col): string => $dW > 0
    ? ' AND ' . $col . ' = ' . (int)$dW
    : wh_filter($col);

$kpiProducts = (int)DB::val('SELECT COUNT(*) FROM products WHERE company_id = :c AND is_active = 1', ['c' => $cid], 0);
$kpiWh       = $dW > 0 ? 1 : (int)DB::val(
    'SELECT COUNT(*) FROM warehouses w WHERE w.company_id = :c AND w.is_active = 1' . $whc('w.id'),
    ['c' => $cid], 0
);
$kpiValue    = (float)DB::val(
    'SELECT COALESCE(SUM(si.quantity * si.avg_price),0) FROM stock_items si
      WHERE si.company_id = :c' . $whc('si.warehouse_id'),
    ['c' => $cid], 0
);
$kpiQty      = (float)DB::val(
    'SELECT COALESCE(SUM(si.quantity),0) FROM stock_items si
      WHERE si.company_id = :c' . $whc('si.warehouse_id'),
    ['c' => $cid], 0
);
/* ---------------- ČO DNES ČAKÁ ----------------
   Dlaždice hore odpovedajú na otázku „čo mám dnes urobiť". Každá vedie
   na zoznam, ktorý ukáže presne tie isté záznamy. */
$today = date('Y-m-d');
$docCnt = static function (array $types, string $statusSql, string $extra = '') use ($cid, $whc): int {
    $types = array_values(array_filter($types, static fn($t) => Auth::canDoc($t, 'view')));
    if (!$types) {
        return -1;   /* bez práva – dlaždica sa neukáže */
    }
    $in = implode(',', array_map(static fn($t) => "'" . preg_replace('/[^A-Z]/', '', (string)$t) . "'", $types));
    return (int)DB::val(
        "SELECT COUNT(*) FROM documents d WHERE d.company_id = :c AND d.doc_type IN ($in) AND $statusSql $extra"
        . $whc('d.warehouse_id'), ['c' => $cid], 0);
};
$tInToday  = $docCnt(['PR'], "d.status = 'POSTED'", "AND d.doc_date = CURDATE()");
$tOutToday = $docCnt(['VY'], "d.status = 'POSTED'", "AND d.doc_date = CURDATE()");
$tToPick   = $docCnt(['VY'], "d.status IN ('DRAFT','CONFIRMED')");
$tToRecv   = $docCnt(['PR'], "d.status IN ('DRAFT','CONFIRMED')");
$tPoLate   = Auth::can('order.view') ? (int)DB::val(
    "SELECT COUNT(*) FROM orders o WHERE o.company_id = :c AND o.order_type = 'PURCHASE'
        AND o.status IN ('SENT','PARTIAL') AND o.expected_date < CURDATE()" . $whc('o.warehouse_id'),
    ['c' => $cid], 0) : -1;
$tSoLate   = Auth::can('sales.view') ? (int)DB::val(
    "SELECT COUNT(*) FROM orders o WHERE o.company_id = :c AND o.order_type = 'SALES'
        AND o.status IN ('CONFIRMED','PARTIAL') AND o.required_date < CURDATE()" . $whc('o.warehouse_id'),
    ['c' => $cid], 0) : -1;
$tInvOpen  = Auth::can('inventory.view') ? (int)DB::val(
    "SELECT COUNT(*) FROM inventories i WHERE i.company_id = :c AND i.status IN ('OPEN','COUNTING')"
    . $whc('i.warehouse_id'), ['c' => $cid], 0) : -1;
$tShips    = Auth::can('shipment.view') ? Shipments::openCount($cid, Context::warehouseId()) : -1;
$tClaims   = Auth::can('claim.view') ? Claims::openCount($cid, Context::warehouseId()) : -1;

/* Zásoba karty na zvolenom sklade (alebo povolených skladoch). */
$onHand = 'COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                      WHERE si.product_id = p.id' . $whc('si.warehouse_id') . '),0)';

$kpiLow      = (int)DB::val(
    'SELECT COUNT(*) FROM products p
     WHERE p.company_id = :c AND p.is_active = 1 AND p.min_stock > 0
       AND ' . $onHand . ' < p.min_stock',
    ['c' => $cid], 0
);

$recentDocs = DB::all(
    'SELECT d.id, d.doc_type, d.number, d.doc_date, d.status, d.total_quantity, d.total_value,
            w.code AS wh_code, pa.name AS partner_name, us.full_name AS creator
     FROM documents d
     JOIN warehouses w ON w.id = d.warehouse_id
     LEFT JOIN partners pa ON pa.id = d.partner_id
     JOIN users us ON us.id = d.created_by
     WHERE d.company_id = :c' . $whc('d.warehouse_id') . '
     ORDER BY d.id DESC LIMIT 12',
    ['c' => $cid]
);

$lowStock = DB::all(
    'SELECT p.id, p.code, p.name, p.min_stock, u.code AS unit_code,
            ' . $onHand . ' AS on_hand
     FROM products p
     JOIN units u ON u.id = p.unit_id
     WHERE p.company_id = :c AND p.is_active = 1 AND p.min_stock > 0
       AND ' . $onHand . ' < p.min_stock
     ORDER BY (' . $onHand . ' / p.min_stock)
     LIMIT 10',
    ['c' => $cid]
);

$chart = DB::all(
    "SELECT DATE_FORMAT(m.movement_date,'%Y-%m') AS ym,
            SUM(CASE WHEN m.movement_type = 'IN'  THEN m.total_value ELSE 0 END) AS val_in,
            SUM(CASE WHEN m.movement_type = 'OUT' THEN m.total_value ELSE 0 END) AS val_out
     FROM stock_movements m
     WHERE m.company_id = :c AND m.movement_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)"
     . $whc('m.warehouse_id') . "
     GROUP BY ym ORDER BY ym",
    ['c' => $cid]
);
$maxVal = 0.0;
foreach ($chart as $r) {
    $maxVal = max($maxVal, (float)$r['val_in'], (float)$r['val_out']);
}

$whStock = DB::all(
    'SELECT w.code, w.name,
            COALESCE(SUM(si.quantity),0) AS qty,
            COALESCE(SUM(si.quantity * si.avg_price),0) AS val,
            COUNT(DISTINCT si.product_id) AS cards
     FROM warehouses w
     LEFT JOIN stock_items si ON si.warehouse_id = w.id AND si.quantity <> 0
     WHERE w.company_id = :c AND w.is_active = 1' . $whc('w.id') . '
     GROUP BY w.id, w.code, w.name ORDER BY w.code',
    ['c' => $cid]
);

$PAGE_TITLE = 'Nástenka';
$PAGE_ICON  = 'gauge-high';
$dashWhRow  = Context::warehouse();
$PAGE_SUBTITLE = (string)($_SESSION['company_name'] ?? '')
    . ($dashWhRow ? ' · sklad ' . (string)$dashWhRow['code'] . ' ' . (string)$dashWhRow['name']
                  : ' · všetky sklady');
include __DIR__ . '/../views/header.php';
?>

<?php
/* Kým sa nezrealizoval prvý doklad, systém sa ešte len rozbieha –
   ponúkneme sprievodcu namiesto prázdnych grafov. */
$firstRun = (int)DB::val("SELECT COUNT(*) FROM documents WHERE company_id = :c AND status = 'POSTED'",
                         ['c' => $cid], 0) === 0;
?>
<?php if ($firstRun): ?>
  <div class="gd-invite" style="display:flex;align-items:center;gap:18px;
       background:var(--ink);color:#fff;
       border-radius:6px;padding:18px 22px;margin-bottom:12px">
    <i class="fa-solid fa-compass" style="font-size:34px;opacity:.9"></i>
    <div style="flex:1;min-width:0">
      <div style="font-size:17px;font-weight:600;margin-bottom:3px">Systém sa ešte len rozbieha</div>
      <div style="font-size:13px;opacity:.93;line-height:1.55">
        Zatiaľ nemáte zrealizovaný žiadny doklad. Sprievodca ukáže, čo je pripravené
        a kde pokračovať – od skladu a lokácií až po prvú príjemku.
      </div>
    </div>
    <a class="btn btn-light" href="<?= url('guide') ?>" style="flex:0 0 auto">
      Otvoriť sprievodcu</a>
  </div>
<?php endif; ?>


<?php
/* Otvorené chyby aplikácie – kto ich rieši, má o nich vedieť hneď pri
   prihlásení, nie až keď niekto zavolá, že „systém nefunguje". */
$dashErrors = Auth::can('admin.errors') ? AppErrors::recentCount(24) : 0;
?>
<?php if ($dashErrors > 0): ?>
  <div class="alert alert-warning d-flex align-items-center gap-2 mb-2">
    <i class="fa-solid fa-triangle-exclamation"></i>
    <div>
      Za posledných 24 hodín systém zaznamenal
      <strong><?= $dashErrors ?></strong>
      <?= $dashErrors === 1 ? 'novú chybu' : ($dashErrors < 5 ? 'nové chyby' : 'nových chýb') ?>.
    </div>
    <a class="btn btn-sm btn-warning ms-auto" href="<?= url('errors') ?>">Zobraziť</a>
  </div>
<?php endif; ?>

<?php
/* Dlaždica: [počet, popis, pod textom, odkaz, ikona, naliehavá?]
   Počet -1 = používateľ na to nemá právo, dlaždica sa vynechá. */
$tiles = [
    [$tInToday,  'Prijaté dnes',        'zrealizované príjemky',       url('documents', ['type' => 'PR', 'status' => 'POSTED', 'from' => $today, 'to' => $today]), 'inbox', false],
    [$tOutToday, 'Vydané dnes',         'zrealizované výdajky',        url('documents', ['type' => 'VY', 'status' => 'POSTED', 'from' => $today, 'to' => $today]), 'arrow-up-from-bracket', false],
    [$tToPick,   'Čaká na vychystanie', 'výdajky na vybavenie',        url('documents', ['type' => 'VY', 'status' => 'OPEN']), 'dolly', false],
    [$tToRecv,   'Čaká na príjem',      'rozpracované príjemky',       url('documents', ['type' => 'PR', 'status' => 'OPEN']), 'truck-ramp-box', false],
    [$tPoLate,   'Dodávky po termíne',  'objednávky u dodávateľov',    url('orders', ['status' => 'LATE']), 'clock', true],
    [$tSoLate,   'Expedícia po termíne', 'objednávky odberateľov',  url('sales', ['status' => 'LATE']), 'hourglass-end', true],
    [$kpiLow,    'Pod minimom',         'skladové karty na doobjednanie', url('products', ['stockf' => 'low']), 'arrow-trend-down', true],
    [$tInvOpen,  'Otvorené inventúry',  'počítanie prebieha',          url('inventory'), 'clipboard-check', false],
    [$tShips,    'Zásielky',            'na zabalenie alebo odvoz',    url('shipments'), 'truck-fast', false],
    [$tClaims,   'Reklamácie',          'otvorené',                    url('claims'), 'triangle-exclamation', true],
];
$tiles = array_values(array_filter($tiles, static fn($t) => $t[0] >= 0));
?>
<div class="hx-today">
  <div class="hx-today-head">
    <h2>Čo dnes čaká</h2>
    <span><?= h(['nedeľa','pondelok','utorok','streda','štvrtok','piatok','sobota'][(int)date('w')]) ?>, <?= h(fmt_date($today)) ?></span>
  </div>
  <div class="hx-tiles">
    <?php foreach ($tiles as [$n, $label, $sub, $href, $ico, $urgent]):
        $cls = $n > 0 ? ($urgent ? ' warn' : ' has') : ' none'; ?>
      <a class="hx-tile<?= $cls ?>" href="<?= h($href) ?>">
        <span class="hx-tile-top"><i class="fa-solid fa-<?= h($ico) ?>"></i><?= h($label) ?></span>
        <span class="hx-tile-n"><?= number_format($n, 0, ',', ' ') ?></span>
        <span class="hx-tile-sub"><?= $n > 0 ? h($sub) : ($urgent ? 'všetko v poriadku' : h($sub)) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</div>

<div class="hx-stockline">
  <span><b><?= number_format($kpiProducts, 0, ',', ' ') ?></b> aktívnych kariet</span>
  <span><b><?= fmt_qty($kpiQty, 0) ?></b> MJ na sklade</span>
  <span>hodnota zásob <b><?= fmt_cost($kpiValue) ?> EUR</b></span>
  <span><?= $kpiWh === 1 ? '1 sklad' : $kpiWh . ($kpiWh < 5 ? ' sklady' : ' skladov') ?></span>
</div>

<div class="row g-2">
  <div class="col-lg-7">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-copy"></i> Posledné doklady</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th>Typ</th><th>Číslo</th><th>Dátum</th><th>Sklad</th><th>Partner</th>
            <th class="hx-num">Množstvo</th><th class="hx-num">Hodnota</th><th>Stav</th>
          </tr></thead>
          <tbody>
          <?php if (!$recentDocs): ?>
            <tr><td colspan="8" class="hx-empty">Zatiaľ neboli vytvorené žiadne doklady.</td></tr>
          <?php endif; ?>
          <?php foreach ($recentDocs as $d): ?>
            <tr>
              <td><i class="fa-solid fa-<?= h(doc_type_icon($d['doc_type'])) ?>"></i> <?= h(doc_type_name((string)$d['doc_type'])) ?></td>
              <td><a href="<?= url('document_view', ['id' => $d['id']]) ?>"><strong><?= h($d['number']) ?></strong></a></td>
              <td><?= h(fmt_date($d['doc_date'])) ?></td>
              <td><?= h($d['wh_code']) ?></td>
              <td><?= h((string)($d['partner_name'] ?? '—')) ?></td>
              <td class="hx-num"><?= fmt_qty($d['total_quantity']) ?></td>
              <td class="hx-num"><?= fmt_money($d['total_value']) ?></td>
              <td><?= status_badge((string)$d['status']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-chart-column"></i> Obrat za posledných 6 mesiacov (EUR)</div>
      <div class="hx-panel-body">
        <?php if (!$chart): ?>
          <div class="hx-empty">Zatiaľ nie sú zaznamenané žiadne pohyby.</div>
        <?php else: ?>
          <table style="width:100%;font-size:11.5px">
            <?php foreach ($chart as $r):
              $inP  = $maxVal > 0 ? ((float)$r['val_in'] / $maxVal) * 100 : 0;
              $outP = $maxVal > 0 ? ((float)$r['val_out'] / $maxVal) * 100 : 0; ?>
              <tr>
                <td style="width:60px"><strong><?= h($r['ym']) ?></strong></td>
                <td>
                  <div style="display:flex;align-items:center;gap:6px;margin:2px 0">
                    <div style="background:#2e7d32;height:11px;width:<?= round($inP, 1) ?>%;min-width:2px"></div>
                    <span style="color:#2e7d32">+<?= fmt_cost($r['val_in']) ?></span>
                  </div>
                  <div style="display:flex;align-items:center;gap:6px;margin:2px 0">
                    <div style="background:#b3261e;height:11px;width:<?= round($outP, 1) ?>%;min-width:2px"></div>
                    <span style="color:#b3261e">−<?= fmt_cost($r['val_out']) ?></span>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-warehouse"></i> Stav podľa skladov</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr><th>Sklad</th><th class="hx-num">Karty</th><th class="hx-num">Množstvo</th><th class="hx-num">Hodnota</th></tr></thead>
          <tbody>
          <?php foreach ($whStock as $w): ?>
            <tr>
              <td><strong><?= h($w['code']) ?></strong> <?= h($w['name']) ?></td>
              <td class="hx-num"><?= (int)$w['cards'] ?></td>
              <td class="hx-num"><?= fmt_qty($w['qty']) ?></td>
              <td class="hx-num"><?= fmt_cost($w['val']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-triangle-exclamation text-danger"></i> Podlimitné zásoby</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr><th>Kód</th><th>Názov</th><th class="hx-num">Na sklade</th><th class="hx-num">Minimum</th></tr></thead>
          <tbody>
          <?php if (!$lowStock): ?>
            <tr><td colspan="4" class="hx-empty">Všetky zásoby sú nad minimálnou hladinou.</td></tr>
          <?php endif; ?>
          <?php foreach ($lowStock as $p): ?>
            <tr>
              <td><a href="<?= url('product_card', ['id' => $p['id']]) ?>"><?= h($p['code']) ?></a></td>
              <td><?= h(mb_strimwidth((string)$p['name'], 0, 34, '…')) ?></td>
              <td class="hx-num text-danger"><strong><?= fmt_qty($p['on_hand']) ?></strong> <?= h($p['unit_code']) ?></td>
              <td class="hx-num"><?= fmt_qty($p['min_stock']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php
    $openOrders = Auth::can('order.view') ? DB::all(
        "SELECT o.id, o.number, o.expected_date, o.total_quantity, pa.name AS partner_name,
                COALESCE((SELECT SUM(oi.received_quantity) FROM order_items oi WHERE oi.order_id = o.id),0) AS received
         FROM orders o LEFT JOIN partners pa ON pa.id = o.partner_id
         WHERE o.company_id = :c AND o.order_type = 'PURCHASE' AND o.status IN ('SENT','PARTIAL')" . $whc('o.warehouse_id') . "
         ORDER BY (o.expected_date IS NULL), o.expected_date LIMIT 6",
        ['c' => $cid]) : [];
    ?>
    <?php if ($openOrders): ?>
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-cart-shopping"></i> Očakávané dodávky</div>
        <div class="hx-grid-wrap">
          <table class="hx-grid">
            <thead><tr><th style="width:130px">Objednávka</th><th>Dodávateľ</th>
              <th style="width:100px">Termín</th><th style="width:80px" class="hx-num">Dodané</th></tr></thead>
            <tbody>
            <?php foreach ($openOrders as $oo):
                $lateO = $oo['expected_date'] && strtotime((string)$oo['expected_date']) < strtotime('today');
                $pctO  = (float)$oo['total_quantity'] > 0
                    ? (int)round((float)$oo['received'] / (float)$oo['total_quantity'] * 100) : 0; ?>
              <tr>
                <td><a href="<?= url('order_view', ['id' => (int)$oo['id']]) ?>">
                  <strong><?= h((string)$oo['number']) ?></strong></a></td>
                <td><?= h((string)($oo['partner_name'] ?? '—')) ?></td>
                <td class="<?= $lateO ? 'text-danger fw-bold' : '' ?>">
                  <?= $oo['expected_date'] ? h(fmt_date($oo['expected_date'])) : '—' ?></td>
                <td class="hx-num"><?= $pctO ?> %</td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-bolt"></i> Rýchle akcie</div>
      <div class="hx-panel-body d-flex flex-wrap gap-2">
        <?php if (Auth::can('order.edit')): ?>
          <a class="btn btn-sm btn-outline-primary" href="<?= url('order_form', ['a' => 'new']) ?>"><i class="fa-solid fa-cart-plus"></i> Nová objednávka</a>
        <?php endif; ?>
        <?php if (Auth::can('doc.in.edit')): ?>
          <a class="btn btn-sm btn-success" href="<?= url('document_form', ['type' => 'PR']) ?>"><i class="fa-solid fa-inbox"></i> Nová príjemka</a>
        <?php endif; ?>
        <?php if (Auth::can('doc.out.edit')): ?>
          <a class="btn btn-sm btn-danger" href="<?= url('document_form', ['type' => 'VY']) ?>"><i class="fa-solid fa-arrow-up-from-bracket"></i> Nová výdajka</a>
        <?php endif; ?>
        <?php if (Auth::can('doc.transfer.edit')): ?>
          <a class="btn btn-sm btn-primary" href="<?= url('document_form', ['type' => 'PP']) ?>"><i class="fa-solid fa-right-left"></i> Nová prevodka</a>
        <?php endif; ?>
        <?php if (Auth::can('product.edit')): ?>
          <a class="btn btn-sm btn-outline-secondary" href="<?= url('products', ['a' => 'new']) ?>" data-modal="Nová skladová karta"><i class="fa-solid fa-plus"></i> Nová skladová karta</a>
        <?php endif; ?>
        <?php if (Auth::can('inventory.edit')): ?>
          <a class="btn btn-sm btn-outline-secondary" href="<?= url('inventory', ['a' => 'new']) ?>"><i class="fa-solid fa-list-check"></i> Nová inventúra</a>
        <?php endif; ?>
        <a class="btn btn-sm btn-dark" href="scan/index.php"><i class="fa-solid fa-barcode"></i> Terminál / skener</a>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
