<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid  = Auth::companyId();
$type = get_str('type');
if (!($type === '' || in_array($type, doc_type_codes(), true))) {
    $type = '';
}

/* právo na zobrazenie */
if ($type !== '') {
    if (!Auth::canDoc($type, 'view')) {
        http_response_code(403);
        $PAGE_TITLE = 'Prístup zamietnutý';
        include __DIR__ . '/../views/header.php';
        $DENY_PERM = $DENY_PERM ?? Auth::docPerm($type ?? 'PR', 'view');
    include __DIR__ . '/../views/403.php';
        include __DIR__ . '/../views/footer.php';
        return;
    }
} elseif (!Auth::canAny(['doc.in.view', 'doc.out.view', 'doc.transfer.view'])) {
    http_response_code(403);
    $PAGE_TITLE = 'Prístup zamietnutý';
    include __DIR__ . '/../views/header.php';
    $DENY_PERM = $DENY_PERM ?? Auth::docPerm($type ?? 'PR', 'view');
    include __DIR__ . '/../views/403.php';
    include __DIR__ . '/../views/footer.php';
    return;
}

$q       = get_str('q');
$status  = get_str('status');
$partner = get_int('partner');
$from    = get_str('from');
$to      = get_str('to');
/* Filtrovanie aj triedenie na serveri – nad stranami to inak klame. */
$grid = new GridQuery([
    'dtype'    => ['sql' => 'd.doc_type', 'type' => 'enum',
                   'enum' => ['PR' => 'Príjemka', 'VY' => 'Výdajka', 'PP' => 'Prevodka',
                              'IP' => 'Inv. prebytok', 'IM' => 'Inv. manko']],
    'number'   => ['sql' => 'd.number',          'type' => 'text'],
    'date'     => ['sql' => 'd.doc_date',        'type' => 'date'],
    'wh'       => ['sql' => 'w.code',            'type' => 'text'],
    'target'   => ['sql' => 'tw.code',           'type' => 'text'],
    'partner'  => ['sql' => 'pa.name',           'type' => 'text'],
    'extnum'   => ['sql' => 'd.external_number', 'type' => 'text'],
    'items'    => ['sql' => 'd.item_count',      'type' => 'number'],
    'quantity' => ['sql' => 'd.total_quantity',  'type' => 'number'],
    'value'    => ['sql' => 'd.total_value',     'type' => 'number'],
    'status'   => ['sql' => 'd.status', 'type' => 'enum',
                   'enum' => ['DRAFT' => 'Rozpracovaný', 'CONFIRMED' => 'Potvrdený',
                              'POSTED' => 'Realizovaný', 'CANCELLED' => 'Stornovaný']],
    'author'   => ['sql' => 'us.full_name',      'type' => 'text'],
]);
$perPage = $grid->perPage();
$page    = $grid->page();

$where  = ['d.company_id = :c'];
$params = ['c' => $cid];

if ($type !== '') {
    $where[] = 'd.doc_type = :t';
    $params['t'] = $type;
} else {
    // len typy, na ktoré má právo
    $allowed = [];
    foreach (doc_type_codes() as $t) {
        if (Auth::canDoc($t, 'view')) {
            $allowed[] = $t;
        }
    }
    if (!$allowed) {
        $allowed = ['__NONE__'];
    }
    $in = [];
    foreach ($allowed as $i => $t) {
        $in[] = ':t' . $i;
        $params['t' . $i] = $t;
    }
    $where[] = 'd.doc_type IN (' . implode(',', $in) . ')';
}
if ($q !== '') {
    $where[] = '(d.number LIKE :q1 OR d.external_number LIKE :q2 OR d.reference LIKE :q3 OR pa.name LIKE :q4)';
    $params['q1'] = $params['q2'] = $params['q3'] = $params['q4'] = '%' . $q . '%';
}
if ($status !== '' && in_array($status, ['DRAFT', 'CONFIRMED', 'POSTED', 'CANCELLED'], true)) {
    $where[] = 'd.status = :st';
    $params['st'] = $status;
} elseif ($status === 'OPEN') {
    /* Čaká na vybavenie – rozpracované a potvrdené (z nástenky). */
    $where[] = "d.status IN ('DRAFT','CONFIRMED')";
}
/* Sklad z pätičky. Prevodka sa počíta do oboch skladov, preto OR. */
$whId = Context::warehouseId();
if ($whId > 0) {
    $where[] = '(d.warehouse_id = :w OR d.target_warehouse_id = :w2)';
    $params['w'] = $whId;
    $params['w2'] = $whId;
}
if ($partner > 0) {
    $where[] = 'd.partner_id = :pa';
    $params['pa'] = $partner;
}
if ($from !== '') {
    $where[] = 'd.doc_date >= :df';
    $params['df'] = $from;
}
if ($to !== '') {
    $where[] = 'd.doc_date <= :dt';
    $params['dt'] = $to;
}
$whereSql = implode(' AND ', $where) . wh_filter('d.warehouse_id')
          . $grid->whereSql($params);

/* Spojenia a podmienka zvlášť: export s položkami pripája ďalšie
   tabuľky, a tie musia byť pred WHERE, nie za ním. */
$baseFrom = "FROM documents d
         JOIN warehouses w ON w.id = d.warehouse_id
         LEFT JOIN warehouses tw ON tw.id = d.target_warehouse_id
         LEFT JOIN partners pa ON pa.id = d.partner_id
         JOIN users us ON us.id = d.created_by";

$base = "$baseFrom WHERE $whereSql";

$total = (int)DB::val("SELECT COUNT(*) $base", $params, 0);
$rows  = DB::all(
    "SELECT d.id, d.doc_type, d.number, d.doc_date, d.status, d.external_number, d.reference,
            d.total_quantity, d.total_value, d.item_count, d.created_at,
            w.code AS wh_code, tw.code AS target_wh_code, pa.name AS partner_name, us.full_name AS creator
     $base ORDER BY " . $grid->orderSql('d.doc_date DESC, d.id DESC') . $grid->limitSql(),
    $params
);
$sums = DB::one("SELECT COALESCE(SUM(d.total_quantity),0) AS q, COALESCE(SUM(d.total_value),0) AS v $base", $params)
        ?: ['q' => 0, 'v' => 0];

/* ---------- export do CSV ---------- */
if (in_array(get_str('export'), ['xlsx', 'csv'], true)) {
    if (get_str('detail') === '1') {
        /* rozpis po položkách */
        $all = DB::all(
            "SELECT d.number, d.doc_type, d.doc_date, d.status, w.code AS wh_code,
                    pa.name AS partner_name, d.external_number,
                    di.line_no, p.code AS product_code, p.name AS product_name, un.code AS unit_code,
                    l.code AS loc_code, di.batch_no, di.quantity, di.picked_quantity,
                    di.unit_price, di.line_total
             $baseFrom
             JOIN document_items di ON di.document_id = d.id
             JOIN products p ON p.id = di.product_id
             JOIN units un ON un.id = di.unit_id
             LEFT JOIN locations l ON l.id = di.location_id
             WHERE $whereSql
             ORDER BY d.doc_date, d.id, di.line_no LIMIT 50000", $params
        );
        Audit::log('DOCUMENT', 0, 'EXPORT', 'Export dokladov s položkami (' . count($all) . ' riadkov)');
        Export::xlsx('doklady_polozky',
            ['Číslo', 'Typ', 'Dátum', 'Stav', 'Sklad', 'Partner', 'Externé číslo',
             'Riadok', 'Kód', 'Tovar', 'MJ', 'Lokácia', 'Šarža', 'Množstvo', 'Naskenované',
             'Cena/MJ', 'Spolu'], $all);
    }
    $all = DB::all(
        "SELECT d.number, d.doc_type, d.doc_date, d.status, w.code AS wh_code, tw.code AS target_wh_code,
                pa.name AS partner_name, d.external_number, d.reference,
                d.item_count, d.total_quantity, d.total_value, us.full_name AS creator, d.created_at
         $base ORDER BY d.doc_date, d.id LIMIT 50000", $params
    );
    Audit::log('DOCUMENT', 0, 'EXPORT', 'Export zoznamu dokladov (' . count($all) . ' riadkov)');
    Export::xlsx('doklady',
        ['Číslo', 'Typ', 'Dátum', 'Stav', 'Sklad', 'Cieľový sklad', 'Partner', 'Externé číslo',
         'Referencia', 'Položiek', 'Množstvo', 'Hodnota', 'Vytvoril', 'Vytvorené'], $all);
}


$flt = ['type' => $type, 'q' => $q, 'status' => $status, 'partner' => $partner,
        'from' => $from, 'to' => $to] + $grid->queryArgs();

/* Množné číslo je v registri typov – „Príjemka" + „y" dávalo „Príjemkay". */
$PAGE_TITLE = $type !== '' && isset(doc_types()[$type]) ? (string)doc_types()[$type]['plural'] : 'Všetky doklady';
$PAGE_ICON  = $type !== '' ? doc_type_icon($type) : 'copy';
$PAGE_SUBTITLE = 'prehľad dokladov';
$RIBBON['export'] = Export::url('documents', $flt);
$RIBBON['type']    = $type;
$RIBBON['export2'] = Export::url('documents', $flt + ['detail' => 1]);
include __DIR__ . '/../views/header.php';
?>
<?php
/* Filter príde z nástenky odkazom – musí byť vidieť, že je zapnutý,
   a jedným klikom sa musí dať zrušiť. */
$fltNote = [];
if ($status !== '') {
    $fltNote[] = $status === 'OPEN' ? 'čaká na vybavenie' : 'stav ' . mb_strtolower(status_name($status));
}
if ($from !== '' || $to !== '') {
    $fltNote[] = $from === $to ? 'dátum ' . fmt_date($from) : 'od ' . ($from !== '' ? fmt_date($from) : '…') . ' do ' . ($to !== '' ? fmt_date($to) : '…');
}
?>
<?php if ($fltNote): ?>
  <div class="hx-fltnote"><i class="fa-solid fa-filter"></i> Zobrazené: <b><?= h(implode(', ', $fltNote)) ?></b>
    <a href="<?= url('documents', array_filter(['type' => $type])) ?>">Zrušiť filter</a></div>
<?php endif; ?>


<div class="hx-grid-wrap">
<?php
$GRID_Q    = $grid;
$GRID_PAGE = 'documents';
$GRID_KEEP = ['type' => $type, 'q' => $q, 'status' => $status,
              'partner' => $partner, 'from' => $from, 'to' => $to];
$GRID_COLS = [];
if ($type === '') {
    $GRID_COLS['dtype'] = ['Typ', 'width' => 110];
}
$GRID_COLS += [
    'number'   => ['Číslo dokladu', 'width' => 125],
    'date'     => ['Dátum',         'width' => 85],
    'wh'       => ['Sklad',         'width' => 80],
    'target'   => ['Cieľ',          'width' => 80],
    'partner'  => ['Partner / referencia'],
    'extnum'   => ['Externé číslo', 'width' => 110],
    'items'    => ['Pol.',          'width' => 55,  'num' => true],
    'quantity' => ['Množstvo',      'width' => 95,  'num' => true],
    'value'    => ['Hodnota',       'width' => 105, 'num' => true],
    'status'   => ['Stav',          'width' => 105],
    'author'   => ['Vytvoril',      'width' => 110],
    '__act'    => ['Akcie',         'width' => 90],
];
include __DIR__ . '/../views/grid_form.php';
?>
  <table class="hx-grid" data-server-filter="1">
    <?php include __DIR__ . '/../views/grid_filters.php'; ?>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="<?= $type === '' ? 13 : 12 ?>" class="hx-empty">Neboli nájdené žiadne doklady.</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $d): ?>
      <tr>
        <?php if ($type === ''): ?>
          <td><i class="fa-solid fa-<?= h(doc_type_icon((string)$d['doc_type'])) ?>"></i> <?= h(doc_type_name((string)$d['doc_type'])) ?></td>
        <?php endif; ?>
        <td><a href="<?= url('document_view', ['id' => $d['id']]) ?>"><strong><?= h($d['number']) ?></strong></a></td>
        <td><?= h(fmt_date($d['doc_date'])) ?></td>
        <td><?= h($d['wh_code']) ?></td>
        <td><?= h((string)($d['target_wh_code'] ?? '—')) ?></td>
        <td><?= h((string)($d['partner_name'] ?? $d['reference'] ?? '—')) ?></td>
        <td><?= h((string)$d['external_number']) ?></td>
        <td class="hx-num"><?= (int)$d['item_count'] ?></td>
        <td class="hx-num"><?= fmt_qty($d['total_quantity']) ?></td>
        <td class="hx-num"><?= fmt_money($d['total_value']) ?></td>
        <td><?= status_badge((string)$d['status']) ?></td>
        <td><?= h(mb_strimwidth((string)$d['creator'], 0, 16, '…')) ?></td>
        <td>
          <a class="btn btn-sm btn-outline-secondary py-0 px-1" href="<?= url('document_view', ['id' => $d['id']]) ?>" title="Detail"><i class="fa-solid fa-eye"></i></a>
          <?php if ($d['status'] === 'DRAFT' && Auth::canDoc((string)$d['doc_type'], 'edit')): ?>
            <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('document_form', ['id' => $d['id']]) ?>" title="Upraviť"><i class="fa-solid fa-pen"></i></a>
          <?php endif; ?>
          <a class="btn btn-sm btn-outline-secondary py-0 px-1" href="<?= url('document_print', ['id' => $d['id']]) ?>" target="_blank" title="Tlač"><i class="fa-solid fa-print"></i></a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr>
      <td colspan="<?= $type === '' ? 8 : 7 ?>">SPOLU (podľa filtra)</td>
      <td class="hx-num"><?= fmt_qty($sums['q']) ?></td>
      <td class="hx-num"><?= fmt_money($sums['v']) ?></td>
      <td colspan="3"></td>
    </tr></tfoot>
  </table>
</div>
<?= paginator($total, $page, $perPage, 'documents', $flt) ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
