<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid     = Auth::companyId();
/* Sklad je ten z pätičky – vlastný výber skladu tu už nie je. */
$whId    = Context::warehouseId();
$q       = get_str('q');
$zero    = get_str('zero');

/* Filtre a triedenie rieši server – inak by sa hľadaný tovar z druhej
   strany na prvej nikdy nenašiel. */
$grid = new GridQuery([
    /* Filter v stĺpci Kód hľadá aj podľa EAN – nahrádza vyhľadávacie
       pole, ktoré bolo kedysi nad tabuľkou. */
    'code'      => ['sql' => "CONCAT(p.code, ' ', COALESCE(p.ean, ''))", 'type' => 'text'],
    'name'      => ['sql' => 'p.name',      'type' => 'text'],
    'wh'        => ['sql' => 'w.code',      'type' => 'text'],
    'loc'       => ['sql' => 'l.code',      'type' => 'text'],
    'batch'     => ['sql' => 'si.batch_no', 'type' => 'text'],
    'unit'      => ['sql' => 'u.code',      'type' => 'text'],
    'quantity'  => ['sql' => 'si.quantity', 'type' => 'number'],
    'reserved'  => ['sql' => 'si.reserved_quantity', 'type' => 'number'],
    'blocked'   => ['sql' => 'si.blocked_quantity', 'type' => 'number'],
    'available' => ['sql' => '(si.quantity - si.reserved_quantity - si.blocked_quantity)',
                    'type' => 'number'],
    'price'     => ['sql' => 'si.avg_price', 'type' => 'number'],
    'value'     => ['sql' => '(si.quantity * si.avg_price)', 'type' => 'number'],
    'expiry'    => ['sql' => 'si.expiry_date', 'type' => 'date'],
    'moved'     => ['sql' => 'si.last_movement_at', 'type' => 'date'],
]);
$perPage = $grid->perPage();
$page    = $grid->page();

$where  = ['si.company_id = :c'];
$params = ['c' => $cid];

/* Sklad z pätičky; „všetky sklady" = všetky povolené (wh_filter nižšie). */
Context::applyFilter($where, $params, 'si.warehouse_id');
if ($q !== '') {
    $where[] = '(p.code LIKE :q1 OR p.name LIKE :q2 OR p.ean LIKE :q3)';
    $params['q1'] = $params['q2'] = $params['q3'] = '%' . $q . '%';
}
if ($zero !== '1') {
    $where[] = 'si.quantity <> 0';
}
$whereSql = implode(' AND ', $where) . wh_filter('si.warehouse_id')
          . $grid->whereSql($params);

$base = "FROM stock_items si
         JOIN products p ON p.id = si.product_id
         JOIN units u ON u.id = p.unit_id
         JOIN warehouses w ON w.id = si.warehouse_id
         LEFT JOIN locations l ON l.id = si.location_id
         WHERE $whereSql";

$total = (int)DB::val("SELECT COUNT(*) $base", $params, 0);
$rows  = DB::all(
    "SELECT si.id, si.quantity, si.reserved_quantity, si.blocked_quantity,
            si.avg_price, si.batch_no, si.expiry_date, si.last_movement_at,
            (si.quantity * si.avg_price) AS stock_value,
            p.id AS product_id, p.code, p.name, p.min_stock, u.code AS unit_code,
            w.code AS wh_code, l.code AS loc_code
     $base ORDER BY " . $grid->orderSql('p.code ASC') . $grid->limitSql(),
    $params
);
$sums = DB::one("SELECT COALESCE(SUM(si.quantity),0) AS q, COALESCE(SUM(si.quantity * si.avg_price),0) AS v $base", $params)
        ?: ['q' => 0, 'v' => 0];

$flt = ['q' => $q, 'zero' => $zero] + $grid->queryArgs();

/* ---------- export do CSV (rovnaké filtre, bez stránkovania) ---------- */
if (in_array(get_str('export'), ['xlsx', 'csv'], true)) {
    $all = DB::all(
        "SELECT p.code, p.name, w.code AS wh_code, l.code AS loc_code, si.batch_no, u.code AS unit_code,
                si.quantity, si.reserved_quantity, si.blocked_quantity,
                (si.quantity - si.reserved_quantity - si.blocked_quantity) AS available,
                si.avg_price, (si.quantity * si.avg_price) AS stock_value, si.expiry_date, si.last_movement_at
         $base ORDER BY p.code", $params
    );
    /* Bez práva na obstarávacie ceny sa do súboru nedostanú – inak by
       sa dalo ocenenie zásob vyexportovať aj vtedy, keď je na obrazovke
       zakryté. */
    if (!can_cost()) {
        foreach ($all as &$exRow) {
            $exRow['avg_price']   = '';
            $exRow['stock_value'] = '';
        }
        unset($exRow);
    }
    Audit::log('STOCK', 0, 'EXPORT', 'Export stavu skladu (' . count($all) . ' riadkov)');
    Export::xlsx('stav_skladu',
        ['Kód', 'Názov', 'Sklad', 'Lokácia', 'Šarža', 'MJ', 'Množstvo', 'Rezervované',
         'Blokované', 'Dostupné', 'Priemerná cena', 'Hodnota', 'Expirácia', 'Posledný pohyb'],
        $all);
}

$PAGE_TITLE = 'Stav skladu';
$PAGE_ICON  = 'clipboard-list';
$PAGE_SUBTITLE = 'aktuálne zásoby podľa skladov a lokácií';
$RIBBON['export'] = Export::url('stock', $flt);
$RIBBON['actions'] = [
    ['Zobraziť', [
        $zero === '1'
            ? ['eye-slash', "Skryť\nnulové", url('stock', ['zero' => '']), 'big', null]
            : ['eye', "Aj nulové\nriadky", url('stock', ['zero' => '1']), 'big', null],
    ]],
];
include __DIR__ . '/../views/header.php';
?>

<?php
$GRID_Q    = $grid;
$GRID_PAGE = 'stock';
$GRID_KEEP = ['q' => $q, 'zero' => $zero];
$GRID_COLS = [
    'code'      => ['Kód',            'width' => 110],
    'name'      => ['Názov tovaru'],
    'wh'        => ['Sklad',          'width' => 90],
    'loc'       => ['Lokácia',        'width' => 100],
    'batch'     => ['Šarža',          'width' => 90],
    'unit'      => ['MJ',             'width' => 45],
    'quantity'  => ['Množstvo',       'width' => 105, 'num' => true],
    'reserved'  => ['Rezervované',    'width' => 95,  'num' => true],
    'blocked'   => ['Blokované',      'width' => 90,  'num' => true],
    'available' => ['Dostupné',       'width' => 95,  'num' => true],
    'price'     => ['Priem. cena',    'width' => 95,  'num' => true],
    'value'     => ['Hodnota',        'width' => 105, 'num' => true],
    'moved'     => ['Posledný pohyb', 'width' => 110],
];
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php include __DIR__ . '/../views/grid_filters.php'; ?>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="13" class="hx-empty">Neboli nájdené žiadne skladové zásoby.</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r):
      $low = (float)$r['min_stock'] > 0 && (float)$r['quantity'] < (float)$r['min_stock']; ?>
      <tr>
        <td><a href="<?= url('product_card', ['id' => $r['product_id']]) ?>"><strong><?= h($r['code']) ?></strong></a></td>
        <td><?= h($r['name']) ?></td>
        <td><?= h($r['wh_code']) ?></td>
        <td><?= h((string)($r['loc_code'] ?? '—')) ?></td>
        <td>
          <?= $r['batch_no'] ? h((string)$r['batch_no']) : '<span class="text-muted">—</span>' ?>
          <?php if ($r['expiry_date']):
            $days = (int)floor((strtotime((string)$r['expiry_date']) - time()) / 86400); ?>
            <span class="<?= $days < 0 ? 'text-danger fw-bold' : ($days < 30 ? 'text-warning' : 'text-muted') ?>"
                  style="font-size:11px" title="Expirácia šarže">
              <?= h(fmt_date($r['expiry_date'])) ?><?= $days < 0
                  ? ' (expirované)' : ($days < 30 ? ' (' . $days . ' dní)' : '') ?>
            </span>
          <?php endif; ?>
        </td>
        <td><?= h($r['unit_code']) ?></td>
        <td class="hx-num <?= $low ? 'text-danger fw-bold' : '' ?>"><?= fmt_qty($r['quantity']) ?></td>
        <td class="hx-num"><?= fmt_qty($r['reserved_quantity']) ?></td>
        <td class="hx-num <?= (float)$r['blocked_quantity'] > 0 ? 'text-danger fw-bold' : '' ?>">
          <?php if ((float)$r['blocked_quantity'] > 0): ?>
            <a href="<?= url('blocked', ['f' => ['product' => (string)$r['code']],
                                         'o' => ['product' => 'eq']]) ?>"
               title="Zobraziť dôvod blokovania"><?= fmt_qty($r['blocked_quantity']) ?></a>
          <?php else: ?>
            <?= fmt_qty($r['blocked_quantity']) ?>
          <?php endif; ?>
        </td>
        <td class="hx-num"><?= fmt_qty((float)$r['quantity'] - (float)$r['reserved_quantity']
                                       - (float)$r['blocked_quantity']) ?></td>
        <td class="hx-num"><?= fmt_cost($r['avg_price'], 4) ?></td>
        <td class="hx-num"><?= fmt_cost($r['stock_value']) ?></td>
        <td><?= h(fmt_datetime($r['last_movement_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr>
      <td colspan="6">SPOLU (podľa filtra)</td>
      <td class="hx-num"><?= fmt_qty($sums['q']) ?></td>
      <td colspan="4"></td>
      <td class="hx-num"><?= fmt_cost($sums['v']) ?> EUR</td>
      <td></td>
    </tr></tfoot>
  </table>
</div>
<?= paginator($total, $page, $perPage, 'stock', $flt) ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
