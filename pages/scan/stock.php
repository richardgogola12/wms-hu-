<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – Kontrola čiarového kódu tovaru.
 *
 * Odpovedá na otázku „čo je to za tovar a koľko ho je":
 *   stav 1 – prázdne pole, čaká sa na sken
 *   stav 2 – karta tovaru (skladom, objednané)
 *   stav 3 – tlačidlo Umiestnenia vypíše, kde tovar na tomto sklade leží
 */
Auth::require('stock.view');
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $code = post_str('code');
    $prod = scan_find_product($code);
    if (!$prod) {
        flash('danger', 'Kód <b>' . h($code) . '</b> nebol nájdený.');
        header('Location: ' . surl('stock'));
        exit;
    }
    header('Location: ' . surl('stock', ['pid' => (int)$prod['id']]));
    exit;
}

/* ---------- výber tovaru zo zoznamu ----------
   Ponúka výhradne tovar, ktorý má na aktívnom sklade aspoň jeden kus. */
if (get_str('pick') !== '') {
    $target = get_str('pick');           /* 'move' = pokračuj do zmeny umiestnenia */
    $q = get_str('q');
    $params = ['c' => $cid, 'w' => scan_wh()];
    $sql = 'SELECT p.id, p.code, p.name, u.code AS unit_code,
                   SUM(si.quantity) AS qty,
                   SUM(si.quantity - si.reserved_quantity - si.blocked_quantity) AS free
            FROM stock_items si
            JOIN products p ON p.id = si.product_id
            JOIN units u ON u.id = p.unit_id
            WHERE si.company_id = :c AND si.warehouse_id = :w AND si.quantity > 0';
    if ($q !== '') {
        $sql .= ' AND (p.code LIKE :q1 OR p.name LIKE :q2 OR p.ean LIKE :q3)';
        $params['q1'] = $params['q2'] = $params['q3'] = '%' . $q . '%';
    }
    $sql .= ' GROUP BY p.id, p.code, p.name, u.code
              HAVING qty > 0 ORDER BY p.code LIMIT 200';
    $list = DB::all($sql, $params);

    $SC_TITLE  = 'Výber položky';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <form method="get" action="index.php">
      <input type="hidden" name="p" value="stock">
      <input type="hidden" name="pick" value="<?= h($target) ?>">
      <input type="text" name="q" class="sc-input" value="<?= h($q) ?>"
             placeholder="Hľadať kód alebo názov…" autocomplete="off">
    </form>
    <?php
    $grid = [];
    foreach ($list as $x) {
        $grid[] = [
            'url'   => $target === 'move'
                ? surl('move', ['item' => (int)$x['id']])
                : surl('stock', ['pid' => (int)$x['id']]),
            'cells' => [
                h((string)$x['code']),
                h(mb_strimwidth((string)$x['name'], 0, 22, '…')),
                fmt_qty($x['qty'], 0),
            ],
        ];
    }
    scan_grid(
        [['label' => 'Kód', 'width' => '120px'], ['label' => 'Názov'],
         ['label' => 'Na sklade', 'class' => 'num', 'width' => '100px']],
        $grid,
        ['empty' => $q !== ''
            ? 'Nič nezodpovedá hľadaniu.'
            : 'Na sklade nie je žiadny tovar so zásobou.',
         'bar' => true,
         'back' => $target === 'move' ? surl('move') : surl('stock'),
         'confirm' => 'OK']
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* z kontroly lokácie príde číslo skladovej karty */
if (get_int('si') && !get_int('pid')) {
    $pid = (int)DB::val(
        'SELECT product_id FROM stock_items WHERE id = :i AND company_id = :c',
        ['i' => get_int('si'), 'c' => $cid], 0
    );
    header('Location: ' . surl('stock', $pid ? ['pid' => $pid] : []));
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

/* ===================================================================
 * STAV 3 – UMIESTNENIA TOVARU NA TOMTO SKLADE
 * =================================================================== */
if ($prod && get_int('umiest')) {
    $rows = DB::all(
        'SELECT si.quantity, si.reserved_quantity, si.blocked_quantity, si.batch_no, l.code AS loc_code
         FROM stock_items si
         LEFT JOIN locations l ON l.id = si.location_id
         WHERE si.company_id = :c AND si.warehouse_id = :w
           AND si.product_id = :p AND si.quantity <> 0
         ORDER BY l.code',
        ['c' => $cid, 'w' => scan_wh(), 'p' => (int)$prod['id']]
    );
    $sum = 0.0;
    foreach ($rows as $r) {
        $sum += (float)$r['quantity'];
    }

    $SC_TITLE  = 'Umiestnenie tovaru';
    $SC_INFO   = [h((string)$prod['code']) . ' – ' . h(mb_strimwidth((string)$prod['name'], 0, 26, '…'))];
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';

    $grid = [];
    foreach ($rows as $i => $r) {
        $grid[] = [
            'url'   => '#',
            'cells' => [
                (string)($i + 1),
                h((string)($r['loc_code'] ?? 'bez lokácie')),
                h((string)($r['batch_no'] ?: '—')),
                fmt_qty($r['quantity'], 0) . ((float)$r['blocked_quantity'] > 0
                    ? ' <span class="r-txt" title="blokované">(blok. ' . fmt_qty($r['blocked_quantity'], 0) . ')</span>' : ''),
                h((string)$prod['unit_code']),
            ],
        ];
    }
    scan_grid(
        [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
         ['label' => 'Umiestnenie', 'width' => '150px'],
         ['label' => 'Šarža', 'width' => '110px'],
         ['label' => 'Množstvo', 'class' => 'num', 'width' => '104px'],
         ['label' => 'MJ', 'class' => 'ctr', 'width' => '64px']],
        $grid,
        ['empty' => 'Tovar na tomto sklade nikde neleží.',
         'head'  => ['title' => 'Umiestnenie tovaru', 'count' => '[' . count($rows) . ']'],
         'hint'  => 'Spolu na sklade: ' . fmt_qty($sum, 0) . ' ' . (string)$prod['unit_code'],
         'buttons' => [
             ['label' => 'Všetky<br>sklady', 'url' => surl('find', ['pid' => (int)$prod['id']]), 'class' => 'third'],
             ['label' => 'Skenovať<br>ďalší', 'url' => surl('stock'), 'class' => 'third light'],
             ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('stock', ['pid' => (int)$prod['id']])],
         ]]
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * STAV 1 / 2 – VSTUP A KARTA TOVARU
 * =================================================================== */
$SC_TITLE  = 'Kontrola ČK tovaru';
$SC_CAMERA = true;
include __DIR__ . '/../../views/scan_header.php';
?>

<?php scan_box([
    'label'     => 'ČK tovaru',
    'hint'      => $prod ? 'Naskenujte ďalší tovar' : 'Naskenujte tovar alebo si ho vyberte zo zoznamu',
    'pick_url'  => surl('stock', ['pick' => 1]),
    'found'     => (bool)$prod,
]); ?>

<?php if (!$prod): ?>
  <div class="sc-empty">
    <span class="ic">&#9636;</span>
    Čaká sa na naskenovanie tovaru.
  </div>
<?php else:
    $here = (float)DB::val(
        'SELECT COALESCE(SUM(quantity),0) FROM stock_items
         WHERE company_id = :c AND warehouse_id = :w AND product_id = :p',
        ['c' => $cid, 'w' => scan_wh(), 'p' => (int)$prod['id']], 0.0
    );
    $res = (float)DB::val(
        'SELECT COALESCE(SUM(reserved_quantity),0) FROM stock_items
         WHERE company_id = :c AND warehouse_id = :w AND product_id = :p',
        ['c' => $cid, 'w' => scan_wh(), 'p' => (int)$prod['id']], 0.0
    );
    $total = (float)DB::val(
        'SELECT COALESCE(SUM(quantity),0) FROM stock_items
         WHERE company_id = :c AND product_id = :p',
        ['c' => $cid, 'p' => (int)$prod['id']], 0.0
    );
    /* objednané u dodávateľa a ešte nedodané */
    $ordered = (float)DB::val(
        "SELECT COALESCE(SUM(oi.quantity - oi.received_quantity),0)
         FROM order_items oi JOIN orders o ON o.id = oi.order_id
         WHERE o.company_id = :c AND oi.product_id = :p AND o.order_type = 'PURCHASE'
           AND o.status IN ('SENT','PARTIAL')",
        ['c' => $cid, 'p' => (int)$prod['id']], 0.0
    );
    $blk = (float)DB::val(
        'SELECT COALESCE(SUM(blocked_quantity),0) FROM stock_items
         WHERE company_id = :c AND warehouse_id = :w AND product_id = :p',
        ['c' => $cid, 'w' => scan_wh(), 'p' => (int)$prod['id']], 0.0
    );
    $free = max(0, $here - $res - $blk);
    $low  = (float)$prod['min_stock'] > 0 && $total < (float)$prod['min_stock'];
?>

  <div class="sc-card acc">
    <div class="sc-code"><?= h((string)$prod['code']) ?><?= $prod['ean'] ? ' · ' . h((string)$prod['ean']) : '' ?></div>
    <div class="sc-name"><?= h((string)$prod['name']) ?></div>

    <div class="sc-kv"><span class="lbl">Skladom</span>
      <b class="<?= $here > 0 ? 'g-txt' : 'r-txt' ?>"><?= fmt_qty($here, 0) ?> <?= h((string)$prod['unit_code']) ?></b></div>
    <?php if ($res > 0): ?>
      <div class="sc-kv"><span class="lbl">Z toho rezervované</span>
        <b class="a-txt"><?= fmt_qty($res, 0) ?></b></div>
    <?php endif; ?>
    <?php if ($blk > 0): ?>
      <div class="sc-kv"><span class="lbl">Z toho blokované</span>
        <b class="r-txt"><?= fmt_qty($blk, 0) ?></b></div>
    <?php endif; ?>
    <?php if ($res > 0 || $blk > 0): ?>
      <div class="sc-kv"><span class="lbl">Voľné</span>
        <b><?= fmt_qty($free, 0) ?></b></div>
    <?php endif; ?>
    <div class="sc-kv"><span class="lbl">Objednané</span>
      <b class="<?= $ordered > 0 ? 'a-txt' : 'm-txt' ?>"><?= fmt_qty($ordered, 0) ?> <?= h((string)$prod['unit_code']) ?></b></div>
    <div class="sc-kv"><span class="lbl">Na všetkých skladoch</span>
      <b><?= fmt_qty($total, 0) ?></b></div>
  </div>

  <?php if ($low): ?>
    <div class="sc-flash sc-warn">Pod minimálnou zásobou (<?= fmt_qty($prod['min_stock'], 0) ?>).</div>
  <?php endif; ?>
<?php endif; ?>

<div class="sc-bar">
  <a class="sc-btn third<?= $prod ? '' : ' off' ?>"
     href="<?= $prod ? surl('stock', ['pid' => (int)$prod['id'], 'umiest' => 1]) : '#' ?>">Umiestnenia</a>
  <a class="sc-btn third light<?= $prod ? '' : ' off' ?>"
     href="<?= $prod ? surl('stock') : '#' ?>">Skenovať<br>ďalší</a>
  <a class="sc-btn third" href="<?= surl('check') ?>">Späť</a>
</div>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
