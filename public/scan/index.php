<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';

/* Skener – rovnaký ako aplikácia pre Android (prihlasuje sa sám cez api.php).
   Klasický terminál ostáva na index.php?p=… */
if (!isset($_GET['p']) && !isset($_GET['switch_company'])) {
    require __DIR__ . '/skener.php';
    exit;
}

if (!Auth::check()) {
    header('Location: login.php');
    exit;
}

Auth::refreshPermissions();
/* znamenie „terminál je otvorený" – drží miesto v licencii, inak nič nerobí */
if (get_str('p') === 'ping') {
    Sessions::beat(get_str('s'));
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    exit('{"ok":true}');
}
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

/* ---------------- kto a čím smie skenovať ----------------
   1) používateľ musí mať v skeneri povolenú aspoň jednu funkciu,
   2) zariadenie musí mať miesto na zvolenom sklade (limit skenerov),
   3) každá obrazovka patrí jednej funkcii – Príjem, Výdaj, … */
$scanStop = static function (string $title, string $msg, bool $canSwitch): never {
    $SC_TITLE  = $title;
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    echo '<div class="sc-stop"><div class="sc-stop-ico">!</div><p>' . h($msg) . '</p></div>';
    echo '<div class="sc-grid">';
    if ($canSwitch) {
        echo '<a class="sc-tile ico" href="' . h(surl('warehouse')) . '" data-menu-key="1">' . scan_icon('wh')
           . '<span class="lb">1-Zmena skladu</span></a>';
    }
    echo '<a class="sc-tile ico orange" href="logout.php" data-menu-key="' . ($canSwitch ? 2 : 1) . '">' . scan_icon('logout')
       . '<span class="lb">' . ($canSwitch ? 2 : 1) . '-Odhlásenie</span></a></div>';
    include __DIR__ . '/../../views/scan_footer.php';
    exit;
};
/* poradie ako v aplikácii: licencia → zariadenie → práva; vždy jeden presný dôvod */
if (License::blocked()) {
    $scanStop('Licencia systému neplatí', License::current()['warn'] . ' Obráťte sa na správcu systému.', false);
}
if (!License::has('SCANNER')) {
    $scanStop('Licencia neobsahuje skener', License::denyReason('SCANNER'), false);
}
if ($p !== 'warehouse') {
    $admitErr = Scanners::admit(scan_wh());
    if ($admitErr !== '') {
        $scanStop(['device_blocked' => 'Zariadenie je zablokované', 'wh_limit' => 'Sklad má obsadené všetky skenery',
                   'license_limit' => 'Limit skenerov v licencii'][Scanners::$admitCode] ?? 'Skener nemá prístup', $admitErr, true);
    }
}
if (!Scanners::anyRight()) {
    $whyAll = [];
    foreach (array_keys(Scanners::FUNCTIONS) as $fnK) {
        if ($fnK !== 'MAN' && ($w = Scanners::why($fnK)) !== '') {
            $whyAll[$w][] = Scanners::FUNCTIONS[$fnK][0];
        }
    }
    $scanStop('Žiadna povolená činnosť', count($whyAll) === 1 ? (string)array_key_first($whyAll)
        : implode(' ', array_map(static fn($w, $f) => implode(', ', $f) . ': ' . $w, array_keys($whyAll), $whyAll)), false);
}
$needFn = Scanners::pageFunction($p);
if ($p === 'tasks' && get_str('t') !== '') {
    $needFn = Scanners::docFunction(get_str('t'));
}
if ($p === 'task' && get_int('id') > 0) {
    $tType = (string)DB::val('SELECT doc_type FROM documents WHERE id = :i AND company_id = :c',
                             ['i' => get_int('id'), 'c' => Auth::companyId()], '');
    if ($tType !== '') {
        $needFn = Scanners::docFunction($tType);
    }
}
if ($needFn !== null && !Scanners::can($needFn)) {
    flash('danger', h(Scanners::denyText($needFn)));
    header('Location: ' . surl('menu'));
    exit;
}

require __DIR__ . '/../../pages/scan/' . $SCAN_ROUTES[$p];
