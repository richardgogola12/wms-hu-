<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – Rozpracované doklady.
 *
 * Posledná voľba v menu Kontrola. Ukazuje doklady, ktoré prihlásený
 * používateľ otvoril alebo na ne skenoval a nedokončil ich – vrátane
 * rozpracovanej inventúry. Je to kontrola po každej operácii: keď sa
 * stav nezmenil, doklad pravdepodobne zostal rozpracovaný.
 */
Auth::require('stock.view');
$cid = Auth::companyId();
$uid = Auth::id();

$all = get_int('all') === 1;   /* 1 = rozpracované kýmkoľvek */

$cond = "d.company_id = :c AND d.status IN ('DRAFT','CONFIRMED')";
$params = ['c' => $cid];

/* obmedzenie na povolené sklady musí platiť aj v tomto prehľade */
$whIds = Auth::warehouseIds();
$whCond = '';
if ($whIds !== null) {
    $in = [];
    foreach (array_values($whIds ?: [0]) as $i => $wid) {
        $in[] = ':w' . $i;
        $params['w' . $i] = (int)$wid;
    }
    $whCond = ' IN (' . implode(',', $in) . ')';
    $cond .= ' AND d.warehouse_id' . $whCond;
}
if ($all) {
    $cond .= " AND (d.locked_by IS NOT NULL
                    OR COALESCE((SELECT SUM(di.picked_quantity) FROM document_items di
                                 WHERE di.document_id = d.id),0) > 0)";
} else {
    $cond .= ' AND (d.locked_by = :me OR EXISTS (SELECT 1 FROM document_items di2
                    WHERE di2.document_id = d.id AND di2.picked_by = :me2))';
    $params['me']  = $uid;
    $params['me2'] = $uid;
}

$docs = DB::all(
    "SELECT d.id, d.number, d.doc_type, d.doc_date, d.locked_by,
            w.code AS wh_code, lu.full_name AS locked_name,
            COALESCE((SELECT SUM(di.picked_quantity) FROM document_items di WHERE di.document_id = d.id),0) AS picked,
            COALESCE((SELECT SUM(di.quantity) FROM document_items di WHERE di.document_id = d.id),0) AS planned
     FROM documents d
     JOIN warehouses w ON w.id = d.warehouse_id
     LEFT JOIN users lu ON lu.id = d.locked_by
     WHERE $cond ORDER BY d.doc_date DESC, d.id DESC LIMIT 100",
    $params
);

/* rozpracovaná inventúra sa počíta tiež */
$invParams = ['c' => $cid];
foreach ($params as $k => $v) {
    if (str_starts_with($k, 'w')) {
        $invParams[$k] = $v;
    }
}
$invs = DB::all(
    "SELECT i.id, i.number, i.name, w.code AS wh_code,
            (SELECT COUNT(*) FROM inventory_items ii WHERE ii.inventory_id = i.id) AS total,
            (SELECT COUNT(*) FROM inventory_items ii WHERE ii.inventory_id = i.id AND ii.is_counted = 1) AS done
     FROM inventories i JOIN warehouses w ON w.id = i.warehouse_id
     WHERE i.company_id = :c AND i.status = 'COUNTING'"
     . ($whCond !== '' ? ' AND i.warehouse_id' . $whCond : '') . "
     ORDER BY i.id DESC LIMIT 20",
    $invParams
);

$SC_TITLE  = 'Rozpracované doklady';
$SC_CAMERA = false;
include __DIR__ . '/../../views/scan_header.php';

$grid = [];
$i = 0;
foreach ($docs as $d) {
    $planned = (float)$d['planned'];
    $picked  = (float)$d['picked'];
    $pct = $planned > 0 ? min(100, (int)round($picked / $planned * 100)) : 0;
    $who = $d['locked_by'] && (int)$d['locked_by'] !== $uid
        ? mb_strimwidth((string)$d['locked_name'], 0, 14, '…') : '';
    $grid[] = [
        'url'   => surl('task', ['id' => (int)$d['id']]),
        'cells' => [
            (string)(++$i),
            h(scan_type_label((string)$d['doc_type'])),
            h((string)$d['number']),
            h((string)$d['wh_code']),
            $pct . ' %' . ($who !== '' ? '<br><span style="font-size:14px">' . h($who) . '</span>' : ''),
        ],
    ];
}
foreach ($invs as $x) {
    $t = (int)$x['total'];
    $d = (int)$x['done'];
    $grid[] = [
        'url'   => surl('inv'),
        'class' => 'warn',
        'cells' => [
            (string)(++$i),
            'Inventúra',
            h((string)$x['number']),
            h((string)$x['wh_code']),
            $t > 0 ? (int)round($d / $t * 100) . ' %' : '0 %',
        ],
    ];
}

scan_grid(
    [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
     ['label' => 'Typ', 'width' => '110px'],
     ['label' => 'Číslo', 'width' => '120px'],
     ['label' => 'Sklad', 'class' => 'ctr', 'width' => '80px'],
     ['label' => 'Vybavené', 'class' => 'num', 'width' => '104px']],
    $grid,
    ['empty' => $all
        ? 'Nikto nemá rozpracovaný žiadny doklad.'
        : 'Nemáte rozpracovaný žiadny doklad.',
     'head' => ['title' => 'Rozpracované', 'count' => '[' . count($grid) . ']'],
     'buttons' => [
         ['label' => $all ? 'Moje<br>doklady' : 'Všetky<br>rozprac.',
          'url' => surl('open', ['all' => $all ? 0 : 1]), 'class' => 'third light'],
         ['label' => 'Výber', 'sel' => true, 'class' => 'third green'],
         ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('check')],
     ]]
);

include __DIR__ . '/../../views/scan_footer.php';
