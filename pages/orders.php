<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
Auth::require('order.view');
$cid = Auth::companyId();

$status = get_str('status');
$whId   = Context::warehouseId();   /* pracovný sklad z pätičky */
$partId = get_int('partner');
$q      = get_str('q');
$from   = get_str('from');
$to     = get_str('to');
$grid = new GridQuery([
    'number'   => ['sql' => 'o.number',         'type' => 'text'],
    'status'   => ['sql' => 'o.status', 'type' => 'enum',
                   'enum' => ['DRAFT' => 'Rozpracovaná', 'SENT' => 'Odoslaná',
                              'PARTIAL' => 'Čiastočne dodaná', 'COMPLETED' => 'Vybavená',
                              'CANCELLED' => 'Zrušená']],
    'date'     => ['sql' => 'o.order_date',     'type' => 'date'],
    'expected' => ['sql' => 'o.expected_date',  'type' => 'date'],
    'wh'       => ['sql' => 'w.code',           'type' => 'text'],
    'partner'  => ['sql' => 'pa.name',          'type' => 'text'],
    'items'    => ['sql' => 'o.item_count',     'type' => 'number'],
    'value'    => ['sql' => 'o.total_value',    'type' => 'number'],
]);
$page   = $grid->page();
$per    = $grid->perPage();

$where  = ['o.company_id = :c', "o.order_type = 'PURCHASE'"];   /* objednávky od odberateľov majú vlastný zoznam */
$params = ['c' => $cid];
if (in_array($status, ['DRAFT', 'SENT', 'PARTIAL', 'COMPLETED', 'CANCELLED'], true)) {
    $where[] = 'o.status = :st';
    $params['st'] = $status;
} elseif ($status === 'OPEN') {
    $where[] = "o.status IN ('DRAFT','SENT','PARTIAL')";
} elseif ($status === 'LATE') {
    /* Po termíne: odoslané, ale tovar mal už prísť (z nástenky). */
    $where[] = "o.status IN ('SENT','PARTIAL') AND o.expected_date < CURDATE()";
}
if ($whId > 0) {
    $where[] = 'o.warehouse_id = :w';
    $params['w'] = $whId;
}
if ($partId > 0) {
    $where[] = 'o.partner_id = :p';
    $params['p'] = $partId;
}
if ($q !== '') {
    $where[] = '(o.number LIKE :q1 OR o.reference LIKE :q2)';
    $params['q1'] = $params['q2'] = '%' . $q . '%';
}
if ($from !== '') {
    $where[] = 'o.order_date >= :df';
    $params['df'] = $from;
}
if ($to !== '') {
    $where[] = 'o.order_date <= :dt';
    $params['dt'] = $to;
}

$base = 'FROM orders o
         JOIN warehouses w ON w.id = o.warehouse_id
         LEFT JOIN partners pa ON pa.id = o.partner_id
         JOIN users us ON us.id = o.created_by
         WHERE ' . implode(' AND ', $where) . wh_filter('o.warehouse_id')
         . $grid->whereSql($params);

$flt = ['status' => $status, 'wh' => $whId, 'partner' => $partId, 'q' => $q,
        'from' => $from, 'to' => $to] + $grid->queryArgs();

/* ---------- export ---------- */
if (in_array(get_str('export'), ['xlsx', 'csv'], true)) {
    $all = DB::all(
        "SELECT o.number, o.status, o.order_date, o.expected_date, w.code AS wh_code,
                pa.name AS partner_name, o.reference, o.item_count, o.total_quantity, o.total_value,
                us.full_name AS creator
         $base ORDER BY o.order_date DESC, o.id DESC LIMIT 50000", $params
    );
    foreach ($all as &$r) {
        $r['status'] = Orders::statusName((string)$r['status']);
    }
    unset($r);
    Audit::log('ORDER', 0, 'EXPORT', 'Export objednávok (' . count($all) . ' riadkov)');
    Export::xlsx('objednavky',
        ['Číslo', 'Stav', 'Dátum', 'Očakávané', 'Sklad', 'Dodávateľ', 'Referencia',
         'Položiek', 'Množstvo', 'Hodnota', 'Vytvoril'], $all);
}

$total = (int)DB::val('SELECT COUNT(*) ' . $base, $params, 0);
$rows  = DB::all(
    'SELECT o.*, w.code AS wh_code, pa.name AS partner_name, us.full_name AS creator,
            COALESCE((SELECT SUM(oi.received_quantity) FROM order_items oi WHERE oi.order_id = o.id),0) AS received
     ' . $base . ' ORDER BY ' . $grid->orderSql('o.order_date DESC, o.id DESC') . $grid->limitSql(),
    $params
);

$agg = DB::one('SELECT COALESCE(SUM(o.total_value),0) AS val, COALESCE(SUM(o.total_quantity),0) AS qty ' . $base, $params)
    ?: ['val' => 0, 'qty' => 0];

$openCount = (int)DB::val(
    "SELECT COUNT(*) FROM orders WHERE company_id = :c AND order_type = 'PURCHASE'
       AND status IN ('DRAFT','SENT','PARTIAL')"
    . wh_cond('warehouse_id'), ['c' => $cid], 0);


$PAGE_TITLE = 'Objednávky u dodávateľa';
$PAGE_ICON  = 'cart-shopping';
$PAGE_SUBTITLE = 'čo má prísť na sklad';
$RIBBON['export'] = Export::url('orders', $flt);
$RIBBON['actions'] = [['Zobraziť', [
    ['folder-open', "Otvorené\n($openCount)", url('orders', ['status' => $status === 'OPEN' ? '' : 'OPEN']), 'big', null,
     'on' => $status === 'OPEN'],
    ['clock', 'Po termíne', url('orders', ['status' => $status === 'LATE' ? '' : 'LATE']), 'small', null,
     'on' => $status === 'LATE'],
    ['list', 'Všetky', url('orders'), 'small', null],
]]];
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2 mb-2">
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Objednávok</span>
    <span class="k-value"><?= $total ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-amber"><span class="k-label">Otvorených</span>
    <span class="k-value"><?= $openCount ?></span>
    <span class="k-sub">čaká sa na dodávku</span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Objednané množstvo</span>
    <span class="k-value"><?= fmt_qty($agg['qty']) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-green"><span class="k-label">Hodnota</span>
    <span class="k-value"><?= fmt_money($agg['val']) ?></span>
    <span class="k-sub">EUR bez DPH</span></div></div>
</div>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-list-ul"></i> Zoznam objednávok</div>
  <?php
$GRID_Q    = $grid;
$GRID_PAGE = 'orders';
$GRID_KEEP = ['status' => $status, 'partner' => $partId,
              'q' => $q, 'from' => $from, 'to' => $to];
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
    <table class="hx-grid" data-server-filter="1">
      <?php
      $GRID_Q    = $grid;
      $GRID_PAGE = 'orders';
      $GRID_KEEP = ['status' => $status, 'partner' => $partId,
                    'q' => $q, 'from' => $from, 'to' => $to];
      $GRID_COLS = [
          'number'   => ['Číslo',      'width' => 130],
          'status'   => ['Stav',       'width' => 110],
          'date'     => ['Dátum',      'width' => 90],
          'expected' => ['Očakávané',  'width' => 90],
          'wh'       => ['Sklad',      'width' => 70],
          'partner'  => ['Dodávateľ'],
          '__prog'   => ['Dodané',     'width' => 170],
          'items'    => ['Položiek',   'width' => 70,  'num' => true],
          'value'    => ['Hodnota',    'width' => 110, 'num' => true],
          '__act'    => ['',           'width' => 90],
      ];
      include __DIR__ . '/../views/grid_filters.php';
      ?>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="10" class="hx-empty">Žiadne objednávky nezodpovedajú filtru.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r):
          $planned = (float)$r['total_quantity'];
          $got     = (float)$r['received'];
          $pct     = $planned > 0 ? min(100, (int)round($got / $planned * 100)) : 0;
          $late    = $r['expected_date'] && strtotime((string)$r['expected_date']) < strtotime('today')
                     && in_array((string)$r['status'], ['DRAFT', 'SENT', 'PARTIAL'], true); ?>
        <tr>
          <td><a href="<?= url('order_view', ['id' => (int)$r['id']]) ?>"><strong><?= h((string)$r['number']) ?></strong></a></td>
          <td><?= Orders::statusBadge((string)$r['status']) ?></td>
          <td><?= h(fmt_date($r['order_date'])) ?></td>
          <td class="<?= $late ? 'text-danger fw-bold' : '' ?>">
            <?= $r['expected_date'] ? h(fmt_date($r['expected_date'])) : '—' ?>
            <?= $late ? '<i class="fa-solid fa-triangle-exclamation" title="Termín prekročený"></i>' : '' ?>
          </td>
          <td><?= h((string)$r['wh_code']) ?></td>
          <td><?= h((string)($r['partner_name'] ?? '—')) ?></td>
          <td>
            <div style="height:6px;background:#e3e7eb;border-radius:3px;overflow:hidden">
              <div style="height:100%;width:<?= $pct ?>%;background:<?= $pct >= 100 ? '#1f8a3b' : '#e08c0a' ?>"></div>
            </div>
            <div style="font-size:10.5px;color:#6d747c"><?= fmt_qty($got) ?> z <?= fmt_qty($planned) ?></div>
          </td>
          <td class="hx-num"><?= (int)$r['item_count'] ?></td>
          <td class="hx-num"><?= fmt_money($r['total_value']) ?></td>
          <td class="text-nowrap">
            <a class="btn btn-sm btn-outline-secondary py-0 px-1" title="Detail"
               href="<?= url('order_view', ['id' => (int)$r['id']]) ?>"><i class="fa-solid fa-eye"></i></a>
            <a class="btn btn-sm btn-outline-secondary py-0 px-1" title="Tlač" target="_blank"
               href="<?= url('order_print', ['id' => (int)$r['id']]) ?>"><i class="fa-solid fa-print"></i></a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= paginator($total, $page, $per, 'orders', $flt) ?>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
