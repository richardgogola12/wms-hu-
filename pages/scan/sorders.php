<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – vychystanie podľa odberateľskej objednávky.
 *
 * Skladník si zo zoznamu vyberie objednávku a terminál mu z nej spraví
 * výdajku na to, čo je naozaj na sklade. Ďalej sa pokračuje bežnou
 * kontrolou výdaja, takže sa nič nové učiť nemusí.
 *
 * Výdajka sa zakladá v stave rozpracovaná – zásobu odpíše až jej
 * realizácia. Keď sa obchôdzka preruší, nič nezostane v polovičnom
 * stave a dá sa pokračovať neskôr.
 */
Auth::require('sales.view');
$cid = Auth::companyId();
$uid = Auth::id();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

/* ===================================================================
 * POST
 * =================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    if ($act === 'pick') {
        $id = post_int('order');
        $o  = SalesOrders::get($id);
        if (!$o || (int)$o['company_id'] !== $cid) {
            flash('danger', 'Objednávka neexistuje.');
        } elseif ((int)$o['warehouse_id'] !== scan_wh()) {
            flash('warning', 'Objednávka patrí do iného skladu.');
        } elseif (!Auth::canDoc('VY', 'edit')) {
            flash('danger', 'Na výdajky nemáte oprávnenie.');
        } else {
            /* Keď už z objednávky visí rozpracovaná výdajka, otvorí sa
               tá – inak by pri každom vstupe vznikala nová. */
            $open = DB::one(
                "SELECT id, number FROM documents
                  WHERE sales_order_id = :o AND doc_type = 'VY'
                    AND status IN ('DRAFT','CONFIRMED')
                  ORDER BY id DESC LIMIT 1",
                ['o' => $id]
            );
            if ($open) {
                scan_task_set((int)$open['id']);
                scan_lock_take((int)$open['id']);
                scan_guided_set(true);
                flash('success', 'Pokračujete vo výdajke <b>' . h((string)$open['number']) . '</b>.');
                header('Location: ' . surl('task'));
                exit;
            }
            $r = SalesOrders::createIssue($id, $uid);
            if (!$r['ok']) {
                flash('danger', $r['message']);
            } else {
                scan_task_set((int)$r['doc_id']);
                scan_lock_take((int)$r['doc_id']);
                scan_guided_set(true);
                flash('success', $r['message']);
                header('Location: ' . surl('task'));
                exit;
            }
        }
        header('Location: ' . surl('sorders'));
        exit;
    }
}

/* ===================================================================
 * ZOZNAM
 * =================================================================== */
/* Koľko riadkov sa dá hneď vybaviť, počíta jedným dotazom
   SalesOrders::readyToPick() – skladník má vidieť, či sa mu oplatí ísť,
   alebo tovar ešte nie je. Terminál si to nesmie počítať po riadkoch:
   pri sto objednávkach by sa obrazovka otvárala sekundy. */
$orders = SalesOrders::readyToPick($cid, scan_wh());

$rows = [];
foreach ($orders as $o) {
    $ready = (int)$o['ready_lines'];
    $total = (int)$o['open_lines'];
    $late  = $o['required_date'] && strtotime((string)$o['required_date']) < strtotime('today');

    $rows[] = [
        'url'   => '#',
        'id'    => (string)$o['id'],
        'class' => $late ? 'warn' : ($ready === $total && $total > 0 ? 'ok' : ''),
        'cells' => [
            h((string)$o['number']),
            h(mb_strimwidth((string)($o['partner_name'] ?? '—'), 0, 18, '…')),
            $o['required_date'] ? h(fmt_date($o['required_date'])) : '—',
            $total > 0 ? $ready . ' / ' . $total : 'hotové',
        ],
    ];
}

$SC_TITLE  = 'Objednávky';
$SC_CAMERA = false;
include __DIR__ . '/../../views/scan_header.php';
?>
<form method="post" id="soForm">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="pick">
  <input type="hidden" name="order" value="" data-sel-input>
</form>
<?php
scan_grid(
    [
        ['label' => 'Objednávka', 'width' => '28%'],
        ['label' => 'Odberateľ',  'width' => '30%'],
        ['label' => 'Termín',     'width' => '22%'],
        ['label' => 'Na sklade',  'width' => '20%', 'class' => 'r'],
    ],
    $rows,
    [
        'head'     => ['title' => 'Na vychystanie', 'count' => count($rows)],
        'sortable' => false,
        'empty'    => 'Pre tento sklad nečaká žiadna potvrdená objednávka.',
        'hint'     => 'Zelený riadok znamená, že celá objednávka je na sklade. '
                    . 'Oranžový má prekročený termín.',
        'buttons'  => [
            ['label' => 'Vychystať', 'post' => 'pick', 'form' => 'soForm',
             'color' => 'green', 'needsel' => true],
            ['label' => 'Späť',      'url' => surl('issue'), 'color' => 'orange'],
        ],
    ]
);
include __DIR__ . '/../../views/scan_footer.php';
