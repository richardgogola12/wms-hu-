<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – Kontrola umiestnenia tovaru.
 *
 * Odpovedá na otázku „kde všade ten tovar leží" a na rozdiel od kontroly
 * čiarového kódu ide naprieč všetkými skladmi, na ktoré má obsluha právo.
 * Má navyše stĺpec Šarža.
 */
Auth::require('stock.view');
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $code = post_str('code');
    $prod = scan_find_product($code);
    if (!$prod) {
        /* možno to bola lokácia – ponúkneme jej obsah */
        $loc = scan_find_location($code);
        if ($loc) {
            flash('info', 'To bola lokácia – zobrazujem, čo na nej leží.');
            header('Location: ' . surl('loc', ['id' => (int)$loc['id']]));
            exit;
        }
        flash('danger', 'Kód <b>' . h($code) . '</b> nebol nájdený.');
        header('Location: ' . surl('find'));
        exit;
    }
    header('Location: ' . surl('find', ['pid' => (int)$prod['id']]));
    exit;
}

$prod = null;
if (get_int('pid')) {
    $prod = DB::one(
        'SELECT p.*, u.code AS unit_code FROM products p
         JOIN units u ON u.id = p.unit_id
         WHERE p.id = :i AND p.company_id = :c',
        ['i' => get_int('pid'), 'c' => $cid]
    );
}

$SC_TITLE  = 'Umiestnenie tovaru';
$SC_CAMERA = true;
if ($prod) {
    $SC_INFO = [h((string)$prod['code']) . ' – ' . h(mb_strimwidth((string)$prod['name'], 0, 26, '…'))];
}
include __DIR__ . '/../../views/scan_header.php';
?>

<?php scan_box([
    'label'    => 'ČK tovaru',
    'hint'     => 'Hľadá sa na všetkých skladoch, ktoré máte povolené',
    'pick_url' => surl('stock', ['pick' => 1]),
    'found'    => (bool)$prod,
]); ?>

<?php if (!$prod): ?>
  <div class="sc-empty"><span class="ic">&#9636;</span>Čaká sa na naskenovanie tovaru.</div>
  <div class="sc-bar">
    <a class="sc-btn third" style="margin-left:auto" href="<?= surl('check') ?>">Späť</a>
  </div>
<?php else:
    /* obmedzenie na povolené sklady sa musí dodržať aj tu */
    $whIds = Auth::warehouseIds();
    $params = ['c' => $cid, 'p' => (int)$prod['id']];
    $cond = '';
    if ($whIds !== null) {
        if (!$whIds) {
            $whIds = [0];
        }
        $in = [];
        foreach (array_values($whIds) as $i => $wid) {
            $in[] = ':w' . $i;
            $params['w' . $i] = (int)$wid;
        }
        $cond = ' AND si.warehouse_id IN (' . implode(',', $in) . ')';
    }
    $rows = DB::all(
        'SELECT si.quantity, si.batch_no, w.code AS wh_code, l.code AS loc_code
         FROM stock_items si
         JOIN warehouses w ON w.id = si.warehouse_id
         LEFT JOIN locations l ON l.id = si.location_id
         WHERE si.company_id = :c AND si.product_id = :p AND si.quantity <> 0' . $cond . '
         ORDER BY w.code, l.code',
        $params
    );
    $perWh = [];
    $sum = 0.0;
    foreach ($rows as $r) {
        $sum += (float)$r['quantity'];
        $k = (string)$r['wh_code'];
        $perWh[$k] = ($perWh[$k] ?? 0) + (float)$r['quantity'];
    }
    $sumTxt = [];
    foreach ($perWh as $k => $v) {
        $sumTxt[] = $k . ': ' . fmt_qty($v, 0);
    }

    $grid = [];
    foreach ($rows as $i => $r) {
        $grid[] = [
            'url'   => '#',
            'class' => (string)$r['wh_code'] === (string)(scan_wh_row()['code'] ?? '') ? 'done' : '',
            'cells' => [
                (string)($i + 1),
                h((string)$r['wh_code']),
                h((string)($r['loc_code'] ?? 'bez lokácie')),
                h((string)($r['batch_no'] ?: '—')),
                fmt_qty($r['quantity'], 0),
            ],
        ];
    }
    scan_grid(
        [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
         ['label' => 'Sklad', 'class' => 'ctr', 'width' => '84px'],
         ['label' => 'Umiestnenie', 'width' => '150px'],
         ['label' => 'Šarža', 'width' => '110px'],
         ['label' => 'Množstvo', 'class' => 'num', 'width' => '104px']],
        $grid,
        ['empty' => 'Tovar nie je na žiadnom sklade.',
         'head'  => ['title' => 'Umiestnenie tovaru', 'count' => '[' . count($rows) . ']'],
         'hint'  => $rows
             ? 'Spolu ' . fmt_qty($sum, 0) . ' ' . (string)$prod['unit_code']
                 . ($sumTxt ? ' · ' . implode(' · ', $sumTxt) : '')
             : 'Skontrolujte kód a hľadanie zopakujte.',
         'buttons' => [
             ['label' => 'Karta<br>tovaru', 'url' => surl('stock', ['pid' => (int)$prod['id']]), 'class' => 'third'],
             ['label' => 'Skenovať<br>ďalší', 'url' => surl('find'), 'class' => 'third light'],
             ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('check')],
         ]]
    );
endif; ?>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
