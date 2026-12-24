<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';

if (!Auth::check()) {
    header('Location: login.php');
    exit;
}

Auth::refreshPermissions();
if (!Auth::companyId()) {
    $cs = Auth::companies();
    if ($cs) {
        Auth::switchCompany((int)$cs[0]['id']);
    } else {
        die('Účet nie je priradený k žiadnej spoločnosti.');
    }
}
scan_ensure_wh();

/* prepnutie spoločnosti z terminálu */
if (isset($_GET['switch_company'])) {
    if (link_token_ok() && Auth::switchCompany((int)$_GET['switch_company'])) {
        unset($_SESSION['scan_wh'], $_SESSION['scan_task']);
        scan_ensure_wh();
        flash('info', 'Spoločnosť: ' . h((string)($_SESSION['company_name'] ?? '')));
    }
    header('Location: ' . surl('menu'));
    exit;
}

$SCAN_ROUTES = [
    'menu'      => 'menu.php',
    'receipt'   => 'receipt.php',
    'issue'     => 'issue.php',
    'tasks'     => 'tasks.php',
    'task'      => 'task.php',
    'check'     => 'check.php',
    'orders'    => 'orders.php',
    'reports'   => 'reports.php',
    'more'      => 'more.php',
    'loc'       => 'loc.php',
    'find'      => 'find.php',
    'open'      => 'open.php',
    'move'      => 'move.php',
    'inv'       => 'inv.php',
    'newitem'   => 'newitem.php',
    'newloc'    => 'newloc.php',
    'stock'     => 'stock.php',
    'warehouse' => 'warehouse.php',
    'wave'      => 'wave.php',
    'sorders'   => 'sorders.php',
    'pallet'    => 'pallet.php',
];

$p = get_str('p', 'menu');
if (!isset($SCAN_ROUTES[$p])) {
    $p = 'menu';
}
$SCAN_PAGE = $p;

require __DIR__ . '/../../pages/scan/' . $SCAN_ROUTES[$p];
