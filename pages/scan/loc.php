<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – Kontrola tovaru na umiestnení.
 *
 * Odpovedá na otázku „čo leží na tomto regáli". Pod zoznamom sú tlačidlá
 * Presun (preskladnenie označenej položky), Oprava (karta tovaru)
 * a + (doplnenie tovaru na regál). Ich dostupnosť závisí od oprávnení.
 */
Auth::require('stock.view');
$cid = Auth::companyId();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $code = post_str('code');
    $loc  = scan_find_location($code);
    if ($loc) {
        header('Location: ' . surl('loc', ['id' => (int)$loc['id']]));
        exit;
    }
    /* možno bol naskenovaný tovar – ponúkni jeho stav */
    $prod = scan_find_product($code);
    if ($prod) {
        flash('info', 'To bol tovar, nie lokácia – zobrazujem jeho zásoby.');
        header('Location: ' . surl('stock', ['pid' => (int)$prod['id']]));
        exit;
    }
    flash('danger', 'Lokácia <b>' . h($code) . '</b> na tomto sklade neexistuje.');
    header('Location: ' . surl('loc'));
    exit;
}

$loc = null;
if (get_int('id')) {
    $loc = DB::one('SELECT * FROM locations WHERE id = :i AND warehouse_id = :w',
                   ['i' => get_int('id'), 'w' => scan_wh()]);
    if (!$loc) {
        flash('danger', 'Lokácia nepatrí aktívnemu skladu.');
        header('Location: ' . surl('loc'));
        exit;
    }
}

/* ---------------- detail lokácie ---------------- */
if ($loc) {
    $rows = DB::all(
        'SELECT si.id AS si_id, si.quantity, si.reserved_quantity, si.blocked_quantity, si.batch_no,
                p.id AS product_id, p.code, p.name, u.code AS unit_code
         FROM stock_items si
         JOIN products p ON p.id = si.product_id
         JOIN units u ON u.id = p.unit_id
         WHERE si.company_id = :c AND si.warehouse_id = :w AND si.location_id = :l AND si.quantity <> 0
         ORDER BY p.code',
        ['c' => $cid, 'w' => scan_wh(), 'l' => (int)$loc['id']]
    );
    $totalQty = 0.0;
    foreach ($rows as $r) {
        $totalQty += (float)$r['quantity'];
    }
    $sel = get_int('sel') ?: ($rows ? (int)$rows[0]['si_id'] : 0);

    $SC_TITLE  = 'Tovar na umiestnení';
    $SC_INFO   = [h((string)$loc['code']) . ($loc['name'] ? ' – ' . h((string)$loc['name']) : '')];
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';

    $grid = [];
    foreach ($rows as $i => $r) {
        $grid[] = [
            'url'   => surl('stock', ['pid' => (int)$r['product_id']]),
            'id'    => (int)$r['si_id'],
            'sel'   => (int)$r['si_id'] === $sel,
            'cells' => [
                (string)($i + 1),
                h((string)$r['code']),
                h(mb_strimwidth((string)$r['name'], 0, 20, '…')),
                h((string)($r['batch_no'] ?: '—')),
                fmt_qty($r['quantity'], 0) . ((float)$r['blocked_quantity'] > 0
                    ? ' <span class="r-txt" title="blokované">(blok. ' . fmt_qty($r['blocked_quantity'], 0) . ')</span>' : ''),
                h((string)$r['unit_code']),
            ],
        ];
    }

    $canMove = Auth::canDoc('PP', 'edit');
    scan_grid(
        [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
         ['label' => 'Reg. číslo', 'width' => '130px'],
         ['label' => 'Názov'],
         ['label' => 'Šarža', 'width' => '100px'],
         ['label' => 'Množstvo', 'class' => 'num', 'width' => '104px'],
         ['label' => 'MJ', 'class' => 'ctr', 'width' => '60px']],
        $grid,
        ['empty' => 'Lokácia je prázdna.',
         'head'  => ['title' => (string)$loc['code'], 'count' => '[' . count($rows) . ']'],
         'hint'  => 'Spolu ' . fmt_qty($totalQty, 0) . ' ks v ' . count($rows) . ' druhoch tovaru.',
         'buttons' => [
             ['label' => 'Presun', 'class' => 'third',
              'selurl' => 'index.php?p=move&si=__SEL__', 'off' => !$canMove],
             ['label' => 'Oprava', 'class' => 'third',
              'selurl' => 'index.php?p=stock&si=__SEL__'],
             ['label' => '+', 'class' => 'third light',
              'url' => surl('move'), 'off' => !$canMove],
             ['label' => 'Iná<br>lokácia', 'url' => surl('loc'), 'class' => 'third light'],
             ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('check')],
         ]]
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------------- výber lokácie ---------------- */
$q = get_str('q');
$params = ['w' => scan_wh()];
$sql = 'SELECT l.id, l.code, l.name, l.zone,
               (SELECT COUNT(*) FROM stock_items si
                 WHERE si.location_id = l.id AND si.quantity <> 0) AS cards
        FROM locations l WHERE l.warehouse_id = :w AND l.is_active = 1';
if ($q !== '') {
    $sql .= ' AND (l.code LIKE :q1 OR l.name LIKE :q2 OR l.zone LIKE :q3)';
    $params['q1'] = $params['q2'] = $params['q3'] = '%' . $q . '%';
}
/* ponúkajú sa výhradne lokácie, kde nejaký tovar naozaj leží */
$sql .= ' HAVING cards > 0 ORDER BY l.code LIMIT 200';
$locs = DB::all($sql, $params);

$SC_TITLE  = 'Tovar na umiestnení';
$SC_CAMERA = true;
include __DIR__ . '/../../views/scan_header.php';
?>

<?php scan_box([
    'label' => 'ČK umiestnenia',
    'hint'  => 'Naskenujte etiketu regálu alebo si ho vyberte zo zoznamu',
]); ?>

<form method="get" action="index.php">
  <input type="hidden" name="p" value="loc">
  <input type="text" name="q" class="sc-search" value="<?= h($q) ?>"
         placeholder="Hľadať lokáciu…" autocomplete="off">
</form>

<?php
$grid = [];
foreach ($locs as $l) {
    $grid[] = [
        'url'   => surl('loc', ['id' => (int)$l['id']]),
        'cells' => [
            h((string)$l['code']),
            h((string)($l['name'] ?: ($l['zone'] ? 'zóna ' . $l['zone'] : '—'))),
            (string)(int)$l['cards'],
        ],
    ];
}
scan_grid(
    [['label' => 'Kód', 'width' => '130px'], ['label' => 'Popis'],
     ['label' => 'Druhov', 'class' => 'num', 'width' => '88px']],
    $grid,
    ['empty' => $q !== '' ? 'Nič nezodpovedá hľadaniu.' : 'Na žiadnej lokácii nie je tovar.',
     'bar' => true, 'back' => surl('check'), 'confirm' => 'Vyhľadať']
);
?>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
