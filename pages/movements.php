<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid     = Auth::companyId();
$product = get_int('product');
$mtype   = get_str('mtype');
$dtype   = get_str('dtype');
$from    = get_str('from');
$to      = get_str('to');
$q       = get_str('q');
$grid = new GridQuery([
    'id'       => ['sql' => 'm.id',            'type' => 'number'],
    'date'     => ['sql' => 'm.movement_date', 'type' => 'date'],
    'doc'      => ['sql' => 'd.number',        'type' => 'text'],
    'dtype'    => ['sql' => 'm.doc_type', 'type' => 'enum',
                   'enum' => ['PR' => 'Príjemka', 'VY' => 'Výdajka', 'PP' => 'Prevodka',
                              'PL' => 'Presun lokácie', 'IP' => 'Inv. prebytok', 'IM' => 'Inv. manko']],
    'code'     => ['sql' => 'p.code',          'type' => 'text'],
    'product'  => ['sql' => 'p.name',          'type' => 'text'],
    'wh'       => ['sql' => 'w.code',          'type' => 'text'],
    'loc'      => ['sql' => 'l.code',          'type' => 'text'],
    'batch'    => ['sql' => 'm.batch_no',      'type' => 'text'],
    'mtype'    => ['sql' => 'm.movement_type', 'type' => 'enum',
                   'enum' => ['IN' => 'Príjem', 'OUT' => 'Výdaj']],
    'quantity' => ['sql' => 'm.quantity',      'type' => 'number'],
    'before'   => ['sql' => 'm.quantity_before', 'type' => 'number'],
    'after'    => ['sql' => 'm.quantity_after',  'type' => 'number'],
    'price'    => ['sql' => 'm.unit_price',    'type' => 'number'],
    'value'    => ['sql' => 'm.total_value',   'type' => 'number'],
    'author'   => ['sql' => 'us.full_name',    'type' => 'text'],
]);
$perPage = (int)cfg('app.rows_per_page', 50);
$page    = max(1, get_int('page', 1));

$where  = ['m.company_id = :c'];
$params = ['c' => $cid];
if ($product > 0) {
    $where[] = 'm.product_id = :pid';
    $params['pid'] = $product;
}
if (in_array($mtype, ['IN', 'OUT'], true)) {
    $where[] = 'm.movement_type = :mt';
    $params['mt'] = $mtype;
}
if (in_array($dtype, doc_type_codes(), true)) {
    $where[] = 'm.doc_type = :dt';
    $params['dt'] = $dtype;
}
if ($from !== '') {
    $where[] = 'm.movement_date >= :df';
    $params['df'] = $from;
}
if ($to !== '') {
    $where[] = 'm.movement_date <= :dtt';
    $params['dtt'] = $to;
}
if ($q !== '') {
    $where[] = '(p.code LIKE :q1 OR p.name LIKE :q2 OR d.number LIKE :q3)';
    $params['q1'] = $params['q2'] = $params['q3'] = '%' . $q . '%';
}
/* Sklad z pätičky – vlastný výber skladu tu už nie je. */
Context::applyFilter($where, $params, 'm.warehouse_id');
$whereSql = implode(' AND ', $where) . wh_filter('m.warehouse_id')
          . $grid->whereSql($params);

$base = "FROM stock_movements m
         JOIN products p ON p.id = m.product_id
         JOIN units u ON u.id = p.unit_id
         JOIN warehouses w ON w.id = m.warehouse_id
         LEFT JOIN documents d ON d.id = m.document_id
         LEFT JOIN locations l ON l.id = m.location_id
         JOIN users us ON us.id = m.created_by
         WHERE $whereSql";

$total = (int)DB::val("SELECT COUNT(*) $base", $params, 0);
$rows  = DB::all(
    "SELECT m.id, m.movement_date, m.movement_type, m.doc_type, m.quantity, m.quantity_before, m.quantity_after,
            m.unit_price, m.total_value, m.batch_no, m.note, m.created_at,
            p.id AS product_id, p.code AS product_code, p.name AS product_name, u.code AS unit_code,
            w.code AS wh_code, l.code AS loc_code, d.id AS doc_id, d.number AS doc_number, us.full_name AS user_name
     $base ORDER BY " . $grid->orderSql('m.id DESC') . $grid->limitSql(),
    $params
);
$agg = DB::one(
    "SELECT COALESCE(SUM(CASE WHEN m.movement_type='IN'  THEN m.quantity END),0) AS qin,
            COALESCE(SUM(CASE WHEN m.movement_type='OUT' THEN m.quantity END),0) AS qout,
            COALESCE(SUM(CASE WHEN m.movement_type='IN'  THEN m.total_value END),0) AS vin,
            COALESCE(SUM(CASE WHEN m.movement_type='OUT' THEN m.total_value END),0) AS vout
     $base",
    $params
) ?: ['qin' => 0, 'qout' => 0, 'vin' => 0, 'vout' => 0];

/* ---------- export do CSV ---------- */
if (in_array(get_str('export'), ['xlsx', 'csv'], true)) {
    $all = DB::all(
        "SELECT m.movement_date, d.number AS doc_number, m.doc_type, m.movement_type,
                p.code AS product_code, p.name AS product_name, u.code AS unit_code,
                w.code AS wh_code, l.code AS loc_code, m.batch_no,
                m.quantity, m.quantity_before, m.quantity_after, m.unit_price, m.total_value,
                us.full_name AS user_name, m.note
         $base ORDER BY m.id DESC LIMIT 50000", $params
    );
    Audit::log('MOVEMENT', 0, 'EXPORT', 'Export pohybov (' . count($all) . ' riadkov)');
    Export::xlsx('pohyby',
        ['Dátum', 'Doklad', 'Typ dokladu', 'Smer', 'Kód', 'Tovar', 'MJ', 'Sklad', 'Lokácia', 'Šarža',
         'Množstvo', 'Stav pred', 'Stav po', 'Cena/MJ', 'Hodnota', 'Používateľ', 'Poznámka'],
        $all);
}

$prodInfo = $product ? DB::one('SELECT code, name FROM products WHERE id = :i AND company_id = :c', ['i' => $product, 'c' => $cid]) : null;

$flt = ['product' => $product, 'mtype' => $mtype, 'dtype' => $dtype,
        'from' => $from, 'to' => $to, 'q' => $q] + $grid->queryArgs();

$PAGE_TITLE = 'História skladových pohybov';
$PAGE_ICON  = 'arrows-up-down';
$PAGE_SUBTITLE = $prodInfo ? $prodInfo['code'] . ' – ' . $prodInfo['name'] : 'kompletný denník pohybov';
$RIBBON['export'] = Export::url('movements', $flt);
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2 mb-2">
  <div class="col-md-3"><div class="hx-kpi k-green"><span class="k-label">Príjem množstvo</span><span class="k-value" style="font-size:17px"><?= fmt_qty($agg['qin']) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-red"><span class="k-label">Výdaj množstvo</span><span class="k-value" style="font-size:17px"><?= fmt_qty($agg['qout']) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-green"><span class="k-label">Hodnota príjmu</span><span class="k-value" style="font-size:17px"><?= fmt_money($agg['vin']) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-red"><span class="k-label">Hodnota výdaja</span><span class="k-value" style="font-size:17px"><?= fmt_money($agg['vout']) ?></span></div></div>
</div>

<?php
$GRID_PAGE = 'movements';
$GRID_KEEP = ['product' => $product, 'mtype' => $mtype,
              'dtype' => $dtype, 'from' => $from, 'to' => $to, 'q' => $q];
$GRID_Q    = $grid;
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php
    $GRID_Q    = $grid;
    $GRID_PAGE = 'movements';
    $GRID_KEEP = ['product' => $product, 'mtype' => $mtype,
                  'dtype' => $dtype, 'from' => $from, 'to' => $to, 'q' => $q];
    $GRID_COLS = [
        'id'       => ['ID',         'width' => 70],
        'date'     => ['Dátum',      'width' => 85],
        'doc'      => ['Doklad',     'width' => 120],
        'dtype'    => ['Typ',        'width' => 110],
        'code'     => ['Kód',        'width' => 100],
        'product'  => ['Tovar'],
        'wh'       => ['Sklad',      'width' => 75],
        'loc'      => ['Lokácia',    'width' => 85],
        'batch'    => ['Šarža',      'width' => 80],
        'mtype'    => ['Smer',       'width' => 70],
        'quantity' => ['Množstvo',   'width' => 95, 'num' => true],
        'before'   => ['Pred',       'width' => 85, 'num' => true],
        'after'    => ['Po',         'width' => 85, 'num' => true],
        'price'    => ['Cena',       'width' => 90, 'num' => true],
        'value'    => ['Hodnota',    'width' => 95, 'num' => true],
        'author'   => ['Používateľ', 'width' => 120],
    ];
    include __DIR__ . '/../views/grid_filters.php';
    ?>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="16" class="hx-empty">Neboli nájdené žiadne pohyby.</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $m): $in = $m['movement_type'] === 'IN'; ?>
      <tr>
        <td class="text-muted"><?= (int)$m['id'] ?></td>
        <td><?= h(fmt_date($m['movement_date'])) ?></td>
        <td><?php if ($m['doc_id']): ?><a href="<?= url('document_view', ['id' => $m['doc_id']]) ?>"><?= h((string)$m['doc_number']) ?></a><?php else: ?>—<?php endif; ?></td>
        <td><i class="fa-solid fa-<?= h(doc_type_icon((string)$m['doc_type'])) ?>"></i> <?= h(movement_doc_label((string)$m['doc_type'])) ?></td>
        <td><a href="<?= url('product_card', ['id' => $m['product_id']]) ?>"><?= h($m['product_code']) ?></a></td>
        <td><?= h(mb_strimwidth((string)$m['product_name'], 0, 40, '…')) ?></td>
        <td><?= h($m['wh_code']) ?></td>
        <td><?= h((string)($m['loc_code'] ?? '—')) ?></td>
        <td><?= h((string)$m['batch_no']) ?: '—' ?></td>
        <td style="color:<?= $in ? '#2e7d32' : '#b3261e' ?>"><strong><?= $in ? 'PRÍJEM' : 'VÝDAJ' ?></strong></td>
        <td class="hx-num" style="color:<?= $in ? '#2e7d32' : '#b3261e' ?>"><strong><?= $in ? '+' : '−' ?><?= fmt_qty($m['quantity']) ?></strong> <?= h($m['unit_code']) ?></td>
        <td class="hx-num text-muted"><?= fmt_qty($m['quantity_before']) ?></td>
        <td class="hx-num"><?= fmt_qty($m['quantity_after']) ?></td>
        <td class="hx-num"><?= fmt_money($m['unit_price'], 4) ?></td>
        <td class="hx-num"><?= fmt_money($m['total_value']) ?></td>
        <td><?= h(mb_strimwidth((string)$m['user_name'], 0, 18, '…')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= paginator($total, $page, $perPage, 'movements', $flt) ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
