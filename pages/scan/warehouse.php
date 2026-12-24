<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Terminál – výber skladu */
$cid = Auth::companyId();

if (get_int('set')) {
    if (scan_set_wh(get_int('set'))) {
        flash('success', 'Sklad: <b>' . h((string)(scan_wh_row()['code'] ?? '')) . '</b>');
        header('Location: ' . surl('menu'));
        exit;
    }
    flash('danger', 'Na tento sklad nemáte prístup.');
    header('Location: ' . surl('warehouse'));
    exit;
}

$warehouses = DB::all(
    'SELECT w.id, w.code, w.name,
            (SELECT COUNT(*) FROM documents d WHERE d.warehouse_id = w.id
              AND d.status IN (\'DRAFT\',\'CONFIRMED\') AND d.doc_type IN (\'PR\',\'VY\',\'PP\')) AS tasks
     FROM warehouses w WHERE w.company_id = :c AND w.is_active = 1'
     . wh_filter('w.id') . ' ORDER BY w.code',
    ['c' => $cid]
);
$companies = Auth::companies();
$openTask  = scan_task();

$SC_TITLE  = 'Výber skladu';
$SC_CAMERA = false;
include __DIR__ . '/../../views/scan_header.php';
?>

<?php if ($openTask): ?>
  <div class="sc-flash sc-warn">
    Rozpracovaná úloha <b><?= h((string)$openTask['number']) ?></b> sa zmenou skladu odloží.
    Naskenované množstvá zostanú uložené.
  </div>
<?php endif; ?>

<?php
$rows = [];
foreach ($warehouses as $w) {
    $rows[] = [
        'url'   => surl('warehouse', ['set' => (int)$w['id']]),
        'sel'   => (int)$w['id'] === scan_wh(),
        'cells' => [
            h((string)$w['code']),
            h((string)$w['name']),
            (int)$w['tasks'] ? (string)(int)$w['tasks'] : '<span class="m-txt">–</span>',
        ],
    ];
}
scan_grid(
    [['label' => 'Číslo', 'width' => '100px'], ['label' => 'Názov'],
     ['label' => 'Dokladov', 'class' => 'num', 'width' => '100px']],
    $rows,
    ['empty' => 'Nemáte pridelený žiadny sklad.',
     'bar' => true, 'back' => surl('menu'), 'confirm' => 'OK']
);

if (count($companies) > 1) {
    echo '<div class="sc-label">Spoločnosť</div>';
    $crows = [];
    foreach ($companies as $c) {
        $crows[] = [
            'url'   => switch_company_url((int)$c['id']),
            'sel'   => (int)$c['id'] === $cid,
            'cells' => [h((string)$c['name'])],
        ];
    }
    scan_grid([['label' => 'Názov']], $crows);
}
?>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
