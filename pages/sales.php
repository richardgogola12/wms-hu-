<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Zoznam odberateľských objednávok – čo má zo skladu odísť.
 */
$cid = Auth::companyId();

$status = get_str('status');

$partId = get_int('partner');
$from   = get_str('from');
$to     = get_str('to');
$q      = get_str('q');

/* Filtrovanie a triedenie beží na serveri. */
$grid = new GridQuery([
    'number'  => ['sql' => 'o.number', 'type' => 'text'],
    'status'  => ['sql' => 'o.status', 'type' => 'enum',
                  'enum' => ['DRAFT' => 'Rozpracovaná', 'CONFIRMED' => 'Potvrdená',
                             'PARTIAL' => 'Čiastočne vybavená', 'COMPLETED' => 'Vybavená',
                             'CANCELLED' => 'Zrušená']],
    'date'    => ['sql' => 'o.order_date',    'type' => 'date'],
    'req'     => ['sql' => 'o.required_date', 'type' => 'date'],
    'wh'      => ['sql' => 'wh.code',         'type' => 'text'],
    'partner' => ['sql' => 'p.name',          'type' => 'text'],
    'items'   => ['sql' => 'o.item_count',    'type' => 'number'],
    'value'   => ['sql' => 'o.total_value',   'type' => 'number'],
]);
$page = $grid->page();
$per  = $grid->perPage();

$w   = ["o.company_id = :c", "o.order_type = 'SALES'"];
$arg = ['c' => $cid];

if ($status === 'OPEN') {
    $w[] = "o.status IN ('DRAFT','CONFIRMED','PARTIAL')";
} elseif ($status === 'LATE') {
    /* Po termíne: zákazník mal tovar už dostať (z nástenky). */
    $w[] = "o.status IN ('CONFIRMED','PARTIAL') AND o.required_date < CURDATE()";
} elseif ($status !== '') {
    $w[] = 'o.status = :st';
    $arg['st'] = $status;
}
if ($partId > 0) {
    $w[] = 'o.partner_id = :pa';
    $arg['pa'] = $partId;
}
if ($from !== '') {
    $w[] = 'o.order_date >= :f';
    $arg['f'] = $from;
}
if ($to !== '') {
    $w[] = 'o.order_date <= :t';
    $arg['t'] = $to;
}
if ($q !== '') {
    $w[] = '(o.number LIKE :q OR o.reference LIKE :q OR p.name LIKE :q)';
    $arg['q'] = '%' . $q . '%';
}
$where = implode(' AND ', $w) . wh_cond('o.warehouse_id') . $grid->whereSql($arg);

$base = "FROM orders o
         LEFT JOIN partners   p ON p.id = o.partner_id
         LEFT JOIN warehouses wh ON wh.id = o.warehouse_id
         WHERE $where";

$total = (int)DB::val("SELECT COUNT(*) $base", $arg, 0);
$openCount = (int)DB::val(
    "SELECT COUNT(*) FROM orders o WHERE o.company_id = :c AND o.order_type = 'SALES'
      AND o.status IN ('DRAFT','CONFIRMED','PARTIAL')" . wh_cond('o.warehouse_id'),
    ['c' => $cid],
    0
);
$sumQty = (float)DB::val("SELECT COALESCE(SUM(o.total_quantity),0) $base", $arg, 0);
$sumVal = (float)DB::val("SELECT COALESCE(SUM(o.total_value),0) $base", $arg, 0);


$rows = DB::all(
    "SELECT o.*, p.name AS partner_name, wh.code AS wh_code,
            COALESCE((SELECT SUM(oi.delivered_quantity) FROM order_items oi WHERE oi.order_id = o.id),0) AS delivered,
            COALESCE((SELECT SUM(oi.reserved_quantity)  FROM order_items oi WHERE oi.order_id = o.id),0) AS reserved
     $base ORDER BY " . $grid->orderSql('o.order_date DESC, o.id DESC') . $grid->limitSql(),
    $arg
);

$flt = ['status' => $status, 'partner' => $partId,
        'from' => $from, 'to' => $to, 'q' => $q] + $grid->queryArgs();

$PAGE_TITLE    = 'Odberateľské objednávky';
$PAGE_ICON     = 'truck-fast';
$PAGE_SUBTITLE = 'čo má zo skladu odísť';
$RIBBON['export'] = Export::url('sales', $flt);
$RIBBON['actions'] = [['Zobraziť', [
    ['folder-open', "Otvorené\n($openCount)", url('sales', ['status' => $status === 'OPEN' ? '' : 'OPEN']), 'big', null,
     'on' => $status === 'OPEN'],
    ['clock', 'Po termíne', url('sales', ['status' => $status === 'LATE' ? '' : 'LATE']), 'small', null,
     'on' => $status === 'LATE'],
    ['list', 'Všetky', url('sales'), 'small', null],
]]];
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2 mb-2">
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Objednávok</span>
    <span class="k-value"><?= $total ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-amber"><span class="k-label">Otvorených</span>
    <span class="k-value"><?= $openCount ?></span>
    <span class="k-sub">čaká na expedíciu</span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Objednané množstvo</span>
    <span class="k-value"><?= fmt_qty($sumQty) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Hodnota</span>
    <span class="k-value"><?= fmt_money($sumVal) ?></span></div></div>
</div>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-list-ul"></i> Zoznam objednávok</div>
  <?php
$GRID_Q    = $grid;
$GRID_PAGE = 'sales';
$GRID_KEEP = ['status' => $status, 'partner' => $partId,
              'from' => $from, 'to' => $to, 'q' => $q];
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
    <table class="hx-grid" data-server-filter="1">
      <?php
      $GRID_Q    = $grid;
      $GRID_PAGE = 'sales';
      $GRID_KEEP = ['status' => $status, 'partner' => $partId,
                    'from' => $from, 'to' => $to, 'q' => $q];
      $GRID_COLS = [
          'number'  => ['Číslo',    'width' => 130],
          'status'  => ['Stav',     'width' => 110],
          'date'    => ['Dátum',    'width' => 90],
          'req'     => ['Termín',   'width' => 95],
          'wh'      => ['Sklad',    'width' => 70],
          'partner' => ['Odberateľ'],
          '__prog'  => ['Vydané',   'width' => 170],
          '__res'   => ['Odložené', 'width' => 90, 'num' => true],
          'items'   => ['Položiek', 'width' => 70, 'num' => true],
          'value'   => ['Hodnota',  'width' => 110, 'num' => true],
          '__act'   => ['Akcie',    'width' => 90],
      ];
      include __DIR__ . '/../views/grid_filters.php';
      ?>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="11" class="hx-empty">Žiadne objednávky nezodpovedajú filtru.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r):
          $planned = (float)$r['total_quantity'];
          $sent    = (float)$r['delivered'];
          $pct     = $planned > 0 ? min(100, (int)round($sent / $planned * 100)) : 0;
          $late    = $r['required_date'] && strtotime((string)$r['required_date']) < strtotime('today')
                     && in_array((string)$r['status'], ['DRAFT', 'CONFIRMED', 'PARTIAL'], true); ?>
        <tr>
          <td><a href="<?= url('sales_view', ['id' => (int)$r['id']]) ?>"><strong><?= h((string)$r['number']) ?></strong></a></td>
          <td><?= Orders::statusBadge((string)$r['status']) ?></td>
          <td><?= h(fmt_date($r['order_date'])) ?></td>
          <td class="<?= $late ? 'text-danger fw-bold' : '' ?>">
            <?= $r['required_date'] ? h(fmt_date($r['required_date'])) : '—' ?>
            <?= $late ? '<i class="fa-solid fa-triangle-exclamation" title="Termín prekročený"></i>' : '' ?>
          </td>
          <td><?= h((string)$r['wh_code']) ?></td>
          <td><?= h((string)($r['partner_name'] ?? '—')) ?></td>
          <td>
            <div style="height:6px;background:#e3e7eb;border-radius:3px;overflow:hidden">
              <div style="height:100%;width:<?= $pct ?>%;background:<?= $pct >= 100 ? '#1f8a3b' : '#e08c0a' ?>"></div>
            </div>
            <div style="font-size:10.5px;color:#6d747c"><?= fmt_qty($sent) ?> z <?= fmt_qty($planned) ?></div>
          </td>
          <td class="hx-num"><?= (float)$r['reserved'] > 0 ? fmt_qty($r['reserved']) : '—' ?></td>
          <td class="hx-num"><?= (int)$r['item_count'] ?></td>
          <td class="hx-num"><?= fmt_money($r['total_value']) ?></td>
          <td class="text-nowrap">
            <a class="btn btn-sm btn-outline-secondary py-0 px-1" title="Detail objednávky"
               href="<?= url('sales_view', ['id' => (int)$r['id']]) ?>"><i class="fa-solid fa-eye"></i></a>
            <?php if (Auth::can('sales.edit') && in_array((string)$r['status'], ['DRAFT'], true)): ?>
              <a class="btn btn-sm btn-outline-primary py-0 px-1" title="Opraviť objednávku"
                 href="<?= url('sales_form', ['id' => (int)$r['id']]) ?>"><i class="fa-solid fa-pen"></i></a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= paginator($total, $page, $per, 'sales', $flt) ?>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
