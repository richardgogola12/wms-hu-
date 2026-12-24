<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – objednávky u dodávateľa.
 * Skladník vidí, čo má prísť, a z objednávky vie priamo vytvoriť príjemku,
 * ktorá sa hneď otvorí ako úloha na vybavenie.
 */
Auth::require('order.view');
$cid = Auth::companyId();
$uid = Auth::id();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    if ($act === 'scan') {
        $code = trim(post_str('code'));
        $o = DB::one("SELECT id, warehouse_id FROM orders WHERE company_id = :c AND number = :n AND order_type = 'PURCHASE'",
                     ['c' => $cid, 'n' => $code]);
        if (!$o) {
            flash('danger', 'Objednávka <b>' . h($code) . '</b> nebola nájdená.');
            header('Location: ' . surl('orders'));
            exit;
        }
        header('Location: ' . surl('orders', ['id' => (int)$o['id']]));
        exit;
    }

    if ($act === 'receipt') {
        Auth::require('doc.in.edit');
        $ordId = post_int('id');
        $o = DB::one("SELECT * FROM orders WHERE id = :i AND company_id = :c AND warehouse_id = :w AND order_type = 'PURCHASE'",
                     ['i' => $ordId, 'c' => $cid, 'w' => scan_wh()]);
        if (!$o) {
            flash('danger', 'Objednávka nepatrí tomuto skladu.');
            header('Location: ' . surl('orders'));
            exit;
        }
        $res = Orders::createReceipt($ordId, $uid);
        if ($res['ok']) {
            flash('success', 'Príjemka vytvorená – môžete začať skenovať.');
            header('Location: ' . surl('task', ['id' => (int)$res['doc_id']]));
            exit;
        }
        flash('danger', strip_tags($res['message']));
        header('Location: ' . surl('orders', ['id' => $ordId]));
        exit;
    }
}

$SC_TITLE  = 'Objednávky';
$SC_CAMERA = true;

/* ---------------- detail objednávky ---------------- */
if (get_int('id')) {
    $o = DB::one(
        'SELECT o.*, pa.name AS partner_name FROM orders o
         LEFT JOIN partners pa ON pa.id = o.partner_id
         WHERE o.id = :i AND o.company_id = :c AND o.warehouse_id = :w AND o.order_type = \'PURCHASE\'',
        ['i' => get_int('id'), 'c' => $cid, 'w' => scan_wh()]
    );
    if (!$o) {
        flash('danger', 'Objednávka nie je dostupná na tomto sklade.');
        header('Location: ' . surl('orders'));
        exit;
    }
    $items = DB::all(
        'SELECT oi.*, p.code, p.name, u.code AS unit_code
         FROM order_items oi
         JOIN products p ON p.id = oi.product_id
         JOIN units u ON u.id = oi.unit_id
         WHERE oi.order_id = :o ORDER BY oi.line_no', ['o' => (int)$o['id']]
    );
    $pending = 0;
    foreach ($items as $it) {
        if ((float)$it['quantity'] - (float)$it['received_quantity'] > 0.0000001) {
            $pending++;
        }
    }
    $SC_TITLE = (string)$o['number'];
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-doc">
      <div style="min-width:0">
        <div class="num"><?= h((string)$o['number']) ?></div>
        <div class="meta"><?= h(mb_strimwidth((string)($o['partner_name'] ?? '—'), 0, 24, '…')) ?>
          <?= $o['expected_date'] ? ' · do ' . h(fmt_date($o['expected_date'])) : '' ?></div>
      </div>
      <div class="cnt"><b><?= $pending ?></b><small>nedodaných</small></div>
    </div>

    <ul class="sc-list">
      <?php foreach ($items as $it):
          $rest = (float)$it['quantity'] - (float)$it['received_quantity'];
          $done = $rest <= 0.0000001; ?>
        <li class="sc-li <?= $done ? 'done' : 'open' ?>">
          <span class="mark <?= $done ? 'ok' : '' ?>"><?= $done ? '&#10003;' : (int)$it['line_no'] ?></span>
          <span class="tx">
            <span class="c"><?= h((string)$it['code']) ?></span>
            <span class="n"><?= h((string)$it['name']) ?></span>
          </span>
          <span class="q">
            <b class="<?= $done ? 'g-txt' : '' ?>"><?= fmt_qty($rest > 0 ? $rest : 0, 0) ?></b>
            <small>z <?= fmt_qty($it['quantity'], 0) ?> <?= h((string)$it['unit_code']) ?></small>
          </span>
        </li>
      <?php endforeach; ?>
    </ul>

    <?php if ($pending > 0 && Auth::can('doc.in.edit')
              && in_array((string)$o['status'], ['SENT', 'PARTIAL', 'DRAFT'], true)): ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="receipt">
        <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
        <button class="sc-btn" style="min-height:64px;font-size:19px"
                data-confirm="Vytvoriť príjemku so zostávajúcimi množstvami a začať skenovať?">
          &#8681; PRIJAŤ TOVAR (<?= $pending ?>)
        </button>
      </form>
    <?php else: ?>
      <div class="sc-flash sc-ok">Z tejto objednávky už bolo prijaté všetko.</div>
    <?php endif; ?>

    <a class="sc-btn sm" href="<?= surl('orders') ?>">Späť na zoznam</a>
    <?php
    ?>
    <div class="sc-bar">
      <a class="sc-btn third" style="margin-left:auto" href="<?= surl('menu') ?>">Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------------- zoznam objednávok ---------------- */
$orders = DB::all(
    "SELECT o.id, o.number, o.status, o.order_date, o.expected_date, o.item_count,
            pa.name AS partner_name,
            COALESCE((SELECT SUM(oi.received_quantity) FROM order_items oi WHERE oi.order_id = o.id),0) AS received,
            COALESCE((SELECT SUM(oi.quantity) FROM order_items oi WHERE oi.order_id = o.id),0) AS planned
     FROM orders o
     LEFT JOIN partners pa ON pa.id = o.partner_id
     WHERE o.company_id = :c AND o.warehouse_id = :w AND o.order_type = 'PURCHASE'
       AND o.status IN ('SENT','PARTIAL')
     ORDER BY (o.expected_date IS NULL), o.expected_date LIMIT 60",
    ['c' => $cid, 'w' => scan_wh()]
);

include __DIR__ . '/../../views/scan_header.php';
?>

<?php scan_box([
    'label' => 'Naskenujte číslo objednávky',
    'hint'  => 'alebo si ju vyberte zo zoznamu nižšie',
]); ?>

<?php if (!$orders): ?>
  <div class="sc-empty"><span class="ic">&#128722;</span>
    Na tento sklad nečaká žiadna dodávka.</div>
<?php endif; ?>

<?php
$grid = [];
foreach ($orders as $o) {
    $pct = (float)$o['planned'] > 0
        ? min(100, (int)round((float)$o['received'] / (float)$o['planned'] * 100)) : 0;
    $late = $o['expected_date'] && strtotime((string)$o['expected_date']) < strtotime('today');
    $grid[] = [
        'url'   => surl('orders', ['id' => (int)$o['id']]),
        'cells' => [
            h((string)$o['number']),
            h(mb_strimwidth((string)($o['partner_name'] ?? '—'), 0, 16, '…')),
            $o['expected_date']
                ? '<span class="' . ($late ? 'r-txt' : '') . '">'
                  . h(date('d.m.', strtotime((string)$o['expected_date']))) . '</span>'
                : '<span class="m-txt">–</span>',
            $pct . ' %',
        ],
    ];
}
scan_grid(
    [['label' => 'Objednávka', 'width' => '130px'], ['label' => 'Dodávateľ'],
     ['label' => 'Termín', 'class' => 'ctr', 'width' => '80px'],
     ['label' => 'Dodané', 'class' => 'num', 'width' => '80px']],
    $grid,
    ['empty' => 'Na tento sklad nečaká žiadna dodávka.',
     'bar' => true, 'back' => surl('menu'), 'confirm' => 'Výber']
);
?>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
