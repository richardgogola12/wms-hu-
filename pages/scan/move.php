<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – Zmena umiestnenia.
 *
 * Postup: čaká sa na sken tovaru → zobrazí sa okno s informáciami,
 * poľom „odkiaľ" (len lokácie, kde tovar naozaj je), poľom „kam"
 * a množstvom. Ak sa naskenuje lokácia, ponúkne sa presun celého
 * jej obsahu inam.
 */
Auth::require('doc.transfer.edit');
$cid = Auth::companyId();
$uid = Auth::id();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}
$whId = scan_wh();

/* ===================================================================
 * POST
 * =================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* univerzálny sken – tovar alebo lokácia */
    if ($act === 'scan') {
        $code = trim(post_str('code'));

        $prod = scan_find_product($code);
        if ($prod) {
            $has = (int)DB::val(
                'SELECT COUNT(*) FROM stock_items WHERE company_id = :c AND warehouse_id = :w
                   AND product_id = :p AND quantity > 0',
                ['c' => $cid, 'w' => $whId, 'p' => (int)$prod['id']], 0);
            if (!$has) {
                flash('warning', '<b>' . h((string)$prod['code']) . '</b> nie je na tomto sklade.');
                header('Location: ' . surl('move'));
                exit;
            }
            header('Location: ' . surl('move', ['item' => (int)$prod['id']]));
            exit;
        }

        $loc = scan_find_location($code);
        if ($loc) {
            header('Location: ' . surl('move', ['from' => (int)$loc['id']]));
            exit;
        }

        flash('danger', 'Kód <b>' . h($code) . '</b> nie je tovar ani lokácia.');
        header('Location: ' . surl('move'));
        exit;
    }

    /* presun množstva */
    if ($act === 'move') {
        $si = DB::one(
            'SELECT * FROM stock_items WHERE id = :i AND company_id = :c AND warehouse_id = :w',
            ['i' => post_int('si'), 'c' => $cid, 'w' => $whId]
        );
        if (!$si) {
            flash('danger', 'Zdrojová zásoba už neexistuje.');
            header('Location: ' . surl('move'));
            exit;
        }
        $res = Stock::relocate($cid, $whId, (int)$si['product_id'], (int)$si['location_id'],
                               post_int('to'), (string)$si['batch_no'], post_num('qty'), $uid);
        flash($res['ok'] ? 'success' : 'danger', $res['message']);
        header('Location: ' . surl('move',
               $res['ok'] ? [] : ['item' => (int)$si['product_id'], 'si' => (int)$si['id']]));
        exit;
    }

    /* presun celého obsahu lokácie */
    if ($act === 'moveall') {
        $res = Stock::relocateAll($cid, $whId, post_int('from'), post_int('to'), $uid);
        flash($res['ok'] ? 'success' : 'warning', $res['message']);
        header('Location: ' . surl('move', $res['ok'] ? [] : ['from' => post_int('from')]));
        exit;
    }
}

$SC_CAMERA = true;

/* Z kontroly lokácie prichádza len číslo skladovej karty – tovar si
   dohľadáme sami, aby sa nemusel posielať v odkaze dvakrát. */
if (get_int('si') && !get_int('item')) {
    $pid = (int)DB::val(
        'SELECT product_id FROM stock_items
         WHERE id = :i AND company_id = :c AND warehouse_id = :w',
        ['i' => get_int('si'), 'c' => $cid, 'w' => $whId], 0
    );
    if (!$pid) {
        flash('danger', 'Skladová karta nie je dostupná.');
        header('Location: ' . surl('move'));
        exit;
    }
    header('Location: ' . surl('move', ['item' => $pid, 'si' => get_int('si')]));
    exit;
}

/* ===================================================================
 * PRESUN CELÉHO OBSAHU LOKÁCIE (naskenovaná lokácia)
 * =================================================================== */
if (get_int('from')) {
    $from = get_int('from');
    $loc = DB::one('SELECT * FROM locations WHERE id = :i AND warehouse_id = :w',
                   ['i' => $from, 'w' => $whId]);
    if (!$loc) {
        flash('danger', 'Lokácia nepatrí aktívnemu skladu.');
        header('Location: ' . surl('move'));
        exit;
    }
    $rows = DB::all(
        'SELECT si.id AS si_id, si.product_id, si.quantity, si.reserved_quantity, si.blocked_quantity, si.batch_no,
                p.code, p.name, u.code AS unit_code
         FROM stock_items si
         JOIN products p ON p.id = si.product_id
         JOIN units u ON u.id = p.unit_id
         WHERE si.company_id = :c AND si.warehouse_id = :w AND si.location_id = :l
           AND si.quantity <> 0 ORDER BY p.code',
        ['c' => $cid, 'w' => $whId, 'l' => $from]
    );
    $to = get_int('to');
    $toRow = $to ? DB::one('SELECT code FROM locations WHERE id = :i AND warehouse_id = :w',
                           ['i' => $to, 'w' => $whId]) : null;

    /* výber cieľovej lokácie */
    if (get_int('pickto')) {
        $locs = DB::all(
            'SELECT l.id, l.code, l.name,
                    (SELECT COUNT(*) FROM stock_items s2 WHERE s2.location_id = l.id AND s2.quantity <> 0) AS cards
             FROM locations l WHERE l.warehouse_id = :w AND l.is_active = 1 AND l.id <> :src
             ORDER BY cards, l.code LIMIT 300',
            ['w' => $whId, 'src' => $from]
        );
        $SC_TITLE = 'Výber umiestnenia – kam';
        include __DIR__ . '/../../views/scan_header.php';
        $grid = [];
        foreach ($locs as $l) {
            $grid[] = ['url' => surl('move', ['from' => $from, 'to' => (int)$l['id']]),
                       'cells' => [h((string)$l['code']), h((string)$l['name']),
                                   (int)$l['cards'] === 0 ? 'voľná' : (string)(int)$l['cards']]];
        }
        scan_grid([['label' => 'Kód', 'width' => '130px'], ['label' => 'Názov'],
                   ['label' => 'Druhov', 'class' => 'num', 'width' => '90px']],
                  $grid, ['empty' => 'Sklad nemá inú lokáciu.', 'bar' => true,
                          'back' => surl('move', ['from' => $from]), 'confirm' => 'OK']);
        include __DIR__ . '/../../views/scan_footer.php';
        return;
    }

    $SC_TITLE = 'Zmena umiestnenia';
    $SC_INFO  = ['Lokácia: <b>' . h((string)$loc['code']) . '</b>',
                 count($rows) . ' druhov tovaru'];
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <?php
    /* ťuknutím na riadok sa presúva konkrétna položka z tejto lokácie */
    $grid = [];
    foreach ($rows as $r) {
        $free = (float)$r['quantity'] - (float)$r['reserved_quantity'] - (float)$r['blocked_quantity'];
        $grid[] = [
            'url'   => surl('move', ['item' => (int)$r['product_id'], 'si' => (int)$r['si_id']]),
            'cells' => [
                h((string)$r['code']),
                h(mb_strimwidth((string)$r['name'], 0, 18, '…')),
                h((string)$r['batch_no']) ?: '<span class="m-txt">–</span>',
                fmt_qty($free, 0),
            ],
        ];
    }
    scan_grid(
        [['label' => 'Kód', 'width' => '110px'], ['label' => 'Názov'],
         ['label' => 'Šarža'], ['label' => 'Voľné', 'class' => 'num', 'width' => '84px']],
        $grid,
        ['empty' => 'Lokácia je prázdna.']
    );
    ?>
    <div class="sc-hint" style="margin:-6px 0 10px">
      Ťuknutím vyberiete jednu položku, dvojitým ťuknutím ju otvoríte na presun.
    </div>

    <?php if ($rows): ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="moveall">
        <input type="hidden" name="from" value="<?= $from ?>">
        <input type="hidden" name="to" value="<?= (int)$to ?>">

        <div class="sc-label">Presunúť celý obsah lokácie – kam</div>
        <div class="sc-field">
          <input type="text" class="sc-input" readonly placeholder="vyberte lokáciu"
                 value="<?= $toRow ? h((string)$toRow['code']) : '' ?>">
          <a class="sc-sq" href="<?= surl('move', ['from' => $from, 'pickto' => 1]) ?>">&hellip;</a>
        </div>

        <div class="sc-bar">
          <button class="sc-btn third" <?= $to ? '' : 'disabled' ?>
                  data-confirm="Presunúť celý obsah lokácie <?= h((string)$loc['code']) ?>?">OK</button>
          <span class="third"></span>
          <a class="sc-btn third" href="<?= surl('move') ?>">Späť</a>
        </div>
        <div class="sc-hint">Rezervované kusy zostanú na pôvodnej lokácii.</div>
      </form>
    <?php else: ?>
      <div class="sc-bar">
        <a class="sc-btn third" style="margin-left:auto" href="<?= surl('move') ?>">Späť</a>
      </div>
    <?php endif; ?>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * PRESUN KONKRÉTNEHO TOVARU (naskenovaný tovar)
 * =================================================================== */
if (get_int('item')) {
    $pid = get_int('item');
    $prod = DB::one('SELECT p.*, u.code AS unit_code FROM products p
                     JOIN units u ON u.id = p.unit_id
                     WHERE p.id = :i AND p.company_id = :c', ['i' => $pid, 'c' => $cid]);
    if (!$prod) {
        flash('danger', 'Tovar neexistuje.');
        header('Location: ' . surl('move'));
        exit;
    }

    /* zásoby tohto tovaru – zdrojové lokácie */
    $stocks = DB::all(
        'SELECT si.id, si.quantity, si.reserved_quantity, si.blocked_quantity, si.batch_no, si.expiry_date,
                si.location_id, l.code AS loc_code
         FROM stock_items si
         LEFT JOIN locations l ON l.id = si.location_id
         WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p
           AND si.quantity > 0
         ORDER BY l.code, si.batch_no',
        ['c' => $cid, 'w' => $whId, 'p' => $pid]
    );
    $siId = get_int('si') ?: (int)($stocks[0]['id'] ?? 0);
    $src  = null;
    foreach ($stocks as $x) {
        if ((int)$x['id'] === $siId) {
            $src = $x;
            break;
        }
    }
    $to    = get_int('to');
    $toRow = $to ? DB::one('SELECT code FROM locations WHERE id = :i AND warehouse_id = :w',
                           ['i' => $to, 'w' => $whId]) : null;

    /* výber zdrojovej lokácie – iba tam, kde tovar naozaj je */
    if (get_int('pickfrom')) {
        $SC_TITLE = 'Výber umiestnenia – odkiaľ';
        include __DIR__ . '/../../views/scan_header.php';
        $grid = [];
        foreach ($stocks as $x) {
            $free = (float)$x['quantity'] - (float)$x['reserved_quantity'] - (float)$x['blocked_quantity'];
            $grid[] = [
                'url'   => surl('move', ['item' => $pid, 'si' => (int)$x['id'], 'to' => $to]),
                'sel'   => (int)$x['id'] === $siId,
                'cells' => [
                    h((string)($x['loc_code'] ?? 'bez lokácie')),
                    h((string)$x['batch_no']) ?: '<span class="m-txt">–</span>',
                    fmt_qty($free, 0),
                ],
            ];
        }
        scan_grid([['label' => 'Kód', 'width' => '130px'], ['label' => 'Šarža'],
                   ['label' => 'Voľné', 'class' => 'num', 'width' => '90px']],
                  $grid, ['empty' => 'Tovar nie je na žiadnej lokácii.', 'bar' => true,
                          'back' => surl('move', ['item' => $pid]), 'confirm' => 'OK']);
        include __DIR__ . '/../../views/scan_footer.php';
        return;
    }

    /* výber cieľovej lokácie */
    if (get_int('pickto')) {
        $locs = DB::all(
            'SELECT l.id, l.code, l.name,
                    (SELECT COUNT(*) FROM stock_items s2 WHERE s2.location_id = l.id AND s2.quantity <> 0) AS cards
             FROM locations l WHERE l.warehouse_id = :w AND l.is_active = 1 AND l.id <> :src
             ORDER BY cards, l.code LIMIT 300',
            ['w' => $whId, 'src' => (int)($src['location_id'] ?? 0)]
        );
        $SC_TITLE = 'Výber umiestnenia – kam';
        include __DIR__ . '/../../views/scan_header.php';
        $grid = [];
        foreach ($locs as $l) {
            $grid[] = ['url' => surl('move', ['item' => $pid, 'si' => $siId, 'to' => (int)$l['id']]),
                       'sel' => (int)$l['id'] === $to,
                       'cells' => [h((string)$l['code']), h((string)$l['name']),
                                   (int)$l['cards'] === 0 ? 'voľná' : (string)(int)$l['cards']]];
        }
        scan_grid([['label' => 'Kód', 'width' => '130px'], ['label' => 'Názov'],
                   ['label' => 'Druhov', 'class' => 'num', 'width' => '90px']],
                  $grid, ['empty' => 'Sklad nemá inú lokáciu.', 'bar' => true,
                          'back' => surl('move', ['item' => $pid, 'si' => $siId]), 'confirm' => 'OK']);
        include __DIR__ . '/../../views/scan_footer.php';
        return;
    }

    $free  = $src ? max(0, (float)$src['quantity'] - (float)$src['reserved_quantity'] - (float)$src['blocked_quantity']) : 0.0;
    $total = 0.0;
    foreach ($stocks as $x) {
        $total += (float)$x['quantity'];
    }

    $SC_TITLE = 'Zmena umiestnenia';
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-det" style="border-bottom:1px solid var(--line)">
      <div class="nm"><?= h((string)$prod['code']) ?><br><?= h((string)$prod['name']) ?></div>
      <div class="qt"><span class="lbl">Mn.:</span>
        <b><?= fmt_qty($total, 0) ?> <?= h((string)$prod['unit_code']) ?></b></div>
      <?php if ($src && $src['batch_no']): ?>
        <div class="qt"><span class="lbl">Šarža:</span> <b><?= h((string)$src['batch_no']) ?></b></div>
      <?php endif; ?>
    </div>

    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="move">
      <input type="hidden" name="si" value="<?= (int)$siId ?>">
      <input type="hidden" name="to" value="<?= (int)$to ?>">

      <div class="sc-label">Umiestnenie – odkiaľ</div>
      <div class="sc-field">
        <input type="text" class="sc-input" readonly
               value="<?= $src ? h((string)($src['loc_code'] ?? 'bez lokácie')) : '' ?>">
        <a class="sc-sq" href="<?= surl('move', ['item' => $pid, 'pickfrom' => 1, 'to' => $to]) ?>">&hellip;</a>
      </div>

      <div class="sc-label">Umiestnenie – kam</div>
      <div class="sc-field">
        <input type="text" class="sc-input" readonly placeholder="vyberte lokáciu"
               value="<?= $toRow ? h((string)$toRow['code']) : '' ?>">
        <a class="sc-sq" href="<?= surl('move', ['item' => $pid, 'si' => $siId, 'pickto' => 1]) ?>">&hellip;</a>
      </div>

      <div class="sc-lbl-row">
        <span class="lb">Množstvo</span>
        <span class="sc-req" style="margin-left:14px">Voľné: <?= fmt_qty($free, 0) ?>
          <?= h((string)$prod['unit_code']) ?></span>
      </div>
      <div class="sc-qty">
        <button type="button" data-qty-minus>&minus;</button>
        <input type="text" inputmode="decimal" name="qty" data-qty data-step="1" autocomplete="off"
               value="<?= h(rtrim(rtrim(number_format($free, 3, '.', ''), '0'), '.')) ?>">
        <span class="sc-unit"><?= h((string)$prod['unit_code']) ?></span>
        <button type="button" data-qty-plus>+</button>
      </div>

      <div class="sc-bar">
        <button class="sc-btn third" <?= ($src && $to) ? '' : 'disabled' ?>>OK</button>
        <span class="third"></span>
        <a class="sc-btn third" href="<?= surl('move') ?>">Späť</a>
      </div>
      <?php if (!$to): ?>
        <div class="sc-hint">Vyberte cieľové umiestnenie.</div>
      <?php endif; ?>
    </form>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * ČAKÁ SA NA SKEN TOVARU
 * =================================================================== */
$SC_TITLE = 'Zmena umiestnenia';
include __DIR__ . '/../../views/scan_header.php';
?>

<div class="sc-empty">Čaká sa na naskenovanie tovaru.</div>

<?php scan_box([
    'label'    => 'Čiarový kód',
    'hint'     => 'Naskenujte tovar. Po naskenovaní regálu ponúkne terminál presun celého jeho obsahu.',
    'pick_url' => surl('stock', ['pick' => 'move']),
]); ?>

<div class="sc-bar">
  <a class="sc-btn third" style="margin-left:auto" href="<?= surl('menu') ?>">Späť</a>
</div>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
