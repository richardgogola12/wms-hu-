<?php
declare(strict_types=1);
/**
 * ROZHRANIE PRE APLIKÁCIU WMS SKENER (Android)
 *
 * Aplikácia má vlastné obrazovky; sem posiela len dáta. Prihlásenie je
 * tokenom (hlavička Authorization: Bearer …), firma a sklad v hlavičkách
 * X-Company a X-Warehouse. Token je jeden riadok v „Prihlásených
 * zariadeniach" – používateľ ho vidí v profile a dá sa odhlásiť.
 *
 * Obchodné pravidlá sú tie isté ako v termináli v prehliadači
 * (pages/scan/task.php, move.php, inv.php): kontrola zásoby pri výdaji,
 * lokácia pri príjme, delenie riadku na viac lokácií, zámok dokladu,
 * jednorazový token proti dvojitému započítaniu skenu.
 *
 * Odpoveď je vždy JSON: {"ok":true,…} alebo {"ok":false,"error":"…"}.
 */
define('WMS_API', true);
require __DIR__ . '/_boot.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** @return never */
function api_out(array $data, int $http = 200): void
{
    http_response_code($http);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** @return never */
function api_err(string $msg, string $code = 'error', int $http = 200): void
{
    api_out(['ok' => false, 'code' => $code, 'error' => $msg], $http);
}

/** Text hlásenia bez HTML (hlásenia z jadra systému môžu obsahovať <b>). */
function api_txt(string $s): string
{
    return trim(html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8'));
}

function api_num($v): float
{
    return round((float)$v, 3);
}

/* -------- vstup: JSON telo + parametre v adrese -------- */
$raw = (string)file_get_contents('php://input');
$in  = $raw !== '' ? (json_decode($raw, true) ?: []) : [];
$_POST = array_merge($_POST, is_array($in) ? $in : []);
$a = (string)($_GET['a'] ?? $_POST['a'] ?? '');

/* štatistika pre licenčný portál – len počty (src/usage.php) a hlásenie
   portálu aj zo skenera (inštalácia, kde sa pracuje len skenermi) */
if (!in_array($a, ['ping', 'release', 'brand', 'users'], true)) {
    Usage::bump(preg_match('#(WMSAPP|RGAWMS)/#', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')) ? 'scan_req_app' : 'scan_req_web');
}
if (in_array($a, ['task_scan', 'task_pick', 'check', 'move', 'inv_scan', 'inv_count', 'inv_put', 'lookup'], true)
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' || in_array($a, ['check', 'lookup'], true)) {
    Usage::bump('scans');
}
register_shutdown_function(static function (): void {
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    try {
        License::checkin();
    } catch (Throwable) {
    }
});

if (!Sessions::ready() || !Scanners::ready()) {
    api_err('Server treba aktualizovať (Správa systému → Aktualizácia systému).', 'server');
}

/* ======================= PRIHLÁSENIE ======================= */
/* Názov a logo inštalácie (bez prihlásenia – ukazujú sa aj na prihlásení).
   Logo je adresa voči priečinku skenera; prázdne = predvolená ikona. */
function api_brand(): array
{
    return ['name' => app_name(), 'logo' => brand_has_logo() ? app_logo_url('../') : '',
            'login' => ScanPin::enabled() ? 'pin' : 'password'];
}
if ($a === 'brand') {
    api_out(['ok' => true, 'brand' => api_brand()]);
}

/* Zoznam používateľov na prihlásenie (ťuknutím namiesto písania mena).
   Len pre zariadenie, ktoré je už zaregistrované na niektorom sklade a nie je
   zablokované (cudzí telefón zoznam nedostane), a len keď to správca nezakázal
   (Sklad → Skenery). Bez hlavných správcov a bez ľudí, ktorí nesmú do skenera. */
if ($a === 'users') {
    if (Auth::ipBlocked() || SysConf::get('scan.user_list', '1') !== '1') {
        api_out(['ok' => true, 'users' => [], 'why' => 'off']);
    }
    $uidDev = Scanners::deviceUid();
    $cos = array_column(DB::all('SELECT DISTINCT company_id FROM scanner_devices WHERE device_uid = :d AND is_blocked = 0', ['d' => $uidDev]), 'company_id');
    if (!$cos) {
        api_out(['ok' => true, 'users' => [], 'why' => 'device']);
    }
    $ph = implode(',', array_map('intval', $cos));
    $pinOn = ScanPin::enabled();
    $rows = DB::all("SELECT DISTINCT u.username, u.full_name" . ($pinOn ? ', u.scan_pin_fails' : '') . " FROM users u JOIN user_companies uc ON uc.user_id = u.id
                      WHERE u.is_active = 1 AND u.is_superadmin = 0 AND uc.company_id IN ($ph)
                        AND (uc.scan_rights IS NULL OR uc.scan_rights <> '')
                      ORDER BY u.full_name, u.username LIMIT 300");
    api_out(['ok' => true, 'users' => array_map(static fn($r) => ['login' => (string)$r['username'],
                                                                   'name' => (string)($r['full_name'] ?: $r['username']),
                                                                   'pin' => $pinOn && (int)($r['scan_pin_fails'] ?? 0) < ScanPin::MAX_FAILS], $rows)]);
}

if ($a === 'login') {
    $login = post_str('login');
    $pin   = (string)($_POST['pin'] ?? '');
    $byPin = $pin !== '';
    $pass  = $byPin ? $pin : (string)($_POST['password'] ?? '');
    if (Auth::ipBlocked()) {
        api_err('Príliš veľa neúspešných pokusov z tejto siete. Skúste to neskôr.', 'auth');
    }
    if ($login === '' || $pass === '') {
        api_err($byPin ? 'Zadajte PIN.' : 'Zadajte meno a heslo.', 'auth');
    }
    /* do skenera sa prihlasuje len PINom (heslo len keď správca PIN vypol) */
    if (!$byPin && ScanPin::enabled()) {
        api_err('Do skenera sa prihlasuje PINom – vyberte meno a zadajte PIN.', 'auth');
    }
    if ($byPin && !ScanPin::valid($pin)) {
        api_err('PIN má 4 číslice.', 'auth');
    }
    /* zariadenie, ktoré správca zablokoval všade, kde je zaregistrované, sa neprihlási */
    if (ScanPin::deviceBlocked()) {
        api_err('Toto zariadenie má správca zablokované (Sklad → Skenery).', 'auth');
    }
    if (!Auth::attempt($login, $pass, $byPin)) {
        api_err(Auth::$failReason ?: 'Nesprávne meno alebo heslo.', 'auth');
    }
    Usage::bump('login_scan');
    if (!Auth::isSuperadmin() && ($devErr = Scanners::anyWarehouse(Auth::id())) !== '') {
        Sessions::end();
        api_err($devErr, 'auth');
    }
    if (empty($_SESSION['skey'])) {
        api_err('Prihlásenie sa nepodarilo uložiť.', 'server');
    }
    api_out(['ok' => true, 'token' => (string)$_SESSION['skey'], 'name' => (string)$_SESSION['full_name'],
             'brand' => api_brand(), 'pin_change' => $byPin && Auth::$pinDefault]);
}

/* ======================= OVERENIE TOKENU ======================= */
$hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($hdr === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
        if (strcasecmp($k, 'Authorization') === 0) {
            $hdr = (string)$v;
        }
    }
}
/* Niektoré hostingy hlavičku Authorization zahodia – preto aj X-Auth-Token. */
if ($hdr === '' && !empty($_SERVER['HTTP_X_AUTH_TOKEN'])) {
    $hdr = 'Bearer ' . (string)$_SERVER['HTTP_X_AUTH_TOKEN'];
}
$token = preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($hdr), $m) ? strtolower($m[1]) : '';
if ($token === '') {
    api_err('Prihláste sa.', 'auth', 401);
}
$sess = DB::one('SELECT s.id, s.user_id, s.revoked_at, s.last_seen_at, u.is_active, u.is_superadmin, u.username, u.full_name
                   FROM user_sessions s JOIN users u ON u.id = s.user_id
                  WHERE s.key_hash = :k', ['k' => hash('sha256', $token)]);
if (!$sess) {
    api_err('Prihlásenie skončilo – prihláste sa znova.', 'auth', 401);
}
if ((int)$sess['is_active'] !== 1) {
    api_err('Správca váš účet deaktivoval. Obráťte sa na neho.', 'auth', 401);
}
if ($sess['revoked_at'] !== null) {
    api_err('Toto zariadenie bolo odhlásené (z profilu alebo správcom, alebo sa zmenilo heslo). Prihláste sa znova.', 'auth', 401);
}
/* aplikácia / skener bez znamenia dlhšie ako 30 minút (zatvorené) = odhlásený */
if (strtotime((string)$sess['last_seen_at']) < time() - Sessions::SCAN_IDLE) {
    DB::q('UPDATE user_sessions SET revoked_at = NOW() WHERE id = :i AND revoked_at IS NULL', ['i' => (int)$sess['id']]);
    api_err('Boli ste odhlásený – skener bol dlhšie zatvorený. Prihláste sa znova.', 'auth', 401);
}
/* aplikácia sa zatvára (späť z hlavnej obrazovky): miesto v licencii sa uvoľní hneď,
   prihlásenie platí ďalej (do 30 minút sa dá vrátiť bez prihlasovania, ak je voľné miesto) */
if ($a === 'release' || $a === 'leave') {
    Sessions::touch((int)$sess['id'], $a === 'release' ? 0 : Sessions::LEAVE);
    api_out(['ok' => true]);
}
/* Miesto v licencii: kto ho má, drží si ho. Kto sa odmlčal a miesto medzitým
   obsadil iný, sa čisto odhlási – žiadny stav „prihlásený, ale nič nejde".
   sleep = zhasnutý displej (človek pracuje ďalej), hide = skener v prehliadači na pozadí. */
if (($seatErr = License::holdSeat((int)$sess['id'], (int)$sess['user_id'], 'TERMINAL', match ($a) {
        'sleep' => Sessions::SCAN_IDLE,
        'hide'  => Sessions::LIVE,
        default => Sessions::hold(),
    })) !== '') {
    DB::q('UPDATE user_sessions SET revoked_at = NOW() WHERE id = :i AND revoked_at IS NULL', ['i' => (int)$sess['id']]);
    api_err('Boli ste odhlásený. ' . $seatErr, 'auth', 401);
}
/* znamenie „skener je otvorený" (každých 5 sekúnd); odhlásenie správcom sa cez neho
   prejaví na telefóne hneď (odpoveď 401 vyššie) */
if (in_array($a, ['ping', 'sleep', 'hide'], true)) {
    api_out(['ok' => true]);
}
$_SESSION['uid']       = (int)$sess['user_id'];
$_SESSION['username']  = (string)$sess['username'];
$_SESSION['full_name'] = (string)$sess['full_name'];
$_SESSION['is_superadmin'] = (int)$sess['is_superadmin'] === 1 ? 1 : 0;   /* vždy podľa databázy */
$_SESSION['skey']      = $token;
$uid = Auth::id();

if ($a === 'logout') {
    DB::q('UPDATE user_sessions SET revoked_at = NOW() WHERE id = :i', ['i' => (int)$sess['id']]);
    Audit::log('USER', $uid, 'LOGOUT', 'Odhlásenie zo skenera');
    api_out(['ok' => true]);
}

/* zmena PINu do skenera (po prihlásení) – starý PIN, nový 4-miestny */
if ($a === 'pin_set') {
    if (!ScanPin::enabled()) {
        api_err('Prihlasovanie PINom je vypnuté.', 'pin');
    }
    $me = DB::one('SELECT * FROM users WHERE id = :i', ['i' => (int)$sess['user_id']]);
    $old = (string)($_POST['old'] ?? '');
    if (!$me || !ScanPin::check($me, $old)) {
        api_err($me && ScanPin::locked($me) ? 'PIN je zablokovaný – nech ho správca obnoví.' : 'Súčasný PIN nesedí.', 'pin');
    }
    $err = ScanPin::set((int)$sess['user_id'], (string)($_POST['new'] ?? ''));
    if ($err !== '') {
        api_err($err, 'pin');
    }
    api_out(['ok' => true, 'message' => 'PIN je zmenený.']);
}

/* predvolený PIN 1111: kým si ho človek nezmení, skener nesmie nič iné
   (vynútené na serveri – nie len v aplikácii) */
if (ScanPin::enabled() && !in_array($a, ['me', 'ping', 'diag', 'report'], true)
    && DB::val('SELECT scan_pin_hash FROM users WHERE id = :i', ['i' => $uid]) === null) {
    api_err('Najprv si zmeňte predvolený PIN 1111.', 'pin_change');
}

/* -------- firma -------- */
$companies = Auth::companies();
if (!$companies) {
    api_err('Účet nie je priradený k žiadnej spoločnosti.', 'auth', 401);
}
$wantC = (int)($_SERVER['HTTP_X_COMPANY'] ?? 0);
$cid = 0;
foreach ($companies as $c) {
    if ((int)$c['id'] === $wantC) {
        $cid = $wantC;
    }
}
if (!$cid) {
    $cid = (int)$companies[0]['id'];
}
if (!Auth::switchCompany($cid)) {
    api_err('Spoločnosť nie je dostupná.', 'auth', 401);
}

/* -------- sklad -------- */
$whList = array_values(array_filter(wh_list(), static fn($w) => Auth::canWarehouse((int)$w['id'])));
$wantW = (int)($_SERVER['HTTP_X_WAREHOUSE'] ?? 0);
$whId = 0;
foreach ($whList as $w) {
    if ((int)$w['id'] === $wantW) {
        $whId = $wantW;
    }
}
if (!$whId && $whList) {
    $whId = (int)$whList[0]['id'];
}
if ($whId) {
    scan_set_wh($whId);
}

/* -------- čo bráni práci: vždy jeden presný dôvod, v poradí, v akom ho treba riešiť --------
   licencia → modul Skener → sklad → zariadenie (zablokované / limit skladu / limit licencie) → práva */
$problem = null;
if (License::blocked()) {
    $problem = ['code' => 'license', 'title' => 'Licencia systému neplatí',
                'text' => License::current()['warn'] . ' Obráťte sa na správcu systému.'];
} elseif (!License::has('SCANNER')) {
    $problem = ['code' => 'license_module', 'title' => 'Licencia neobsahuje skener', 'text' => License::denyReason('SCANNER')];
} elseif (!$whId) {
    $problem = ['code' => 'warehouse', 'title' => 'Nemáte pridelený sklad',
                'text' => 'Váš účet nemá pridelený žiadny sklad. Správca ho pridelí v Správa systému → Používatelia → Sklady.'];
} elseif (($admit = Scanners::admit($whId)) !== '') {
    $titles = ['device_blocked' => 'Zariadenie je zablokované', 'wh_limit' => 'Sklad má obsadené všetky skenery',
               'license_limit' => 'Limit skenerov v licencii'];
    $problem = ['code' => Scanners::$admitCode ?: 'device', 'title' => $titles[Scanners::$admitCode] ?? 'Skener nemá prístup',
                'text' => $admit];
}
$rights = [];
$why = [];
foreach (array_keys(Scanners::FUNCTIONS) as $fn) {
    $why[$fn] = Scanners::why($fn);
    $rights[$fn] = $why[$fn] === '';
}
$anyRight = (bool)array_filter($rights, static fn($v, $k) => $v && $k !== 'MAN', ARRAY_FILTER_USE_BOTH);
if (!$problem && !$anyRight) {
    $txt = array_values(array_unique(array_filter(array_diff_key($why, ['MAN' => 1]))));
    $problem = ['code' => 'no_rights', 'title' => 'Žiadna povolená činnosť',
                'text' => count($txt) === 1 ? $txt[0] : implode("\n", array_map(
                    static fn($fn) => Scanners::FUNCTIONS[$fn][0] . ': ' . $why[$fn],
                    array_keys(array_filter(array_diff_key($why, ['MAN' => 1])))))];
}
$invRunning = $whId > 0 && (int)DB::val(
    "SELECT COUNT(*) FROM inventories WHERE company_id = :c AND warehouse_id = :w AND status IN ('OPEN','COUNTING')",
    ['c' => $cid, 'w' => $whId], 0) > 0;

/* ======================= KTO SOM, ČO SMIEM ======================= */
if ($a === 'me') {
    $pinRow = ScanPin::enabled() ? DB::one('SELECT scan_pin_hash, scan_pin_fails FROM users WHERE id = :i', ['i' => (int)$sess['user_id']]) : null;
    api_out([
        'ok'          => true,
        'pin'         => $pinRow ? ['default' => ScanPin::isDefault($pinRow), 'locked' => ScanPin::locked($pinRow)] : null,
        'name'        => (string)$sess['full_name'],
        'company_id'  => $cid,
        'companies'   => array_map(static fn($c) => ['id' => (int)$c['id'], 'name' => (string)$c['name']], $companies),
        'warehouse_id'=> $whId,
        'warehouses'  => array_map(static fn($w) => ['id' => (int)$w['id'], 'code' => (string)$w['code'],
                                                    'name' => (string)$w['name']], $whList),
        'rights'      => $rights,
        'why'         => $why,
        'any_right'   => $anyRight,
        'inv_running' => $invRunning,
        /* staršie aplikácie ukazujú len device_error – dostanú tam ten istý presný dôvod */
        'device_error'=> $problem ? $problem['title'] . ': ' . $problem['text'] : '',
        'problem'     => $problem,
        'system'      => app_name() . ' ' . app_version(),
        'brand'       => api_brand(),
    ]);
}

/* ======================= DIAGNOSTIKA A HLÁSENIE PROBLÉMU =======================
   Fungujú aj na zablokovanom zariadení – práve vtedy ich človek potrebuje. */
if ($a === 'diag') {
    $uidDev = Scanners::deviceUid();
    $dev = $whId ? DB::one('SELECT name, is_blocked, last_seen_at FROM scanner_devices
                             WHERE device_uid = :d AND warehouse_id = :w', ['d' => $uidDev, 'w' => $whId]) : null;
    api_out([
        'ok' => true,
        'system' => app_name() . ' ' . app_version(),
        'server_time' => date('d.m.Y H:i:s'),
        'user' => (string)$sess['full_name'],
        'warehouse' => $whId ? (string)DB::val('SELECT CONCAT(code, " ", name) FROM warehouses WHERE id = :w', ['w' => $whId], '') : '',
        'device' => $dev ? ((string)$dev['name'] . ((int)$dev['is_blocked'] === 1 ? ' (zablokované)' : '')) : '',
        'device_id' => substr($uidDev, 0, 8),
        'device_error' => $whId ? Scanners::admit($whId) : 'Nemáte pridelený žiadny sklad.',
        'rights' => $rights,
    ]);
}

if ($a === 'report') {
    $text = mb_substr(trim(post_str('text')), 0, 2000);
    $log  = mb_substr(is_scalar($_POST['log'] ?? '') ? (string)($_POST['log'] ?? '') : '', 0, 30000);
    $info = mb_substr(is_scalar($_POST['info'] ?? '') ? (string)($_POST['info'] ?? '') : '', 0, 4000);
    if ($text === '' && $log === '') {
        api_err('Napíšte, čo sa stalo.');
    }
    $dir = Updater::root() . '/storage/scan_reports';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    $id = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    $ok = @file_put_contents($dir . '/' . $id . '.json', json_encode([
        'id' => $id, 'at' => date('Y-m-d H:i:s'), 'company_id' => $cid, 'warehouse_id' => $whId,
        'user_id' => $uid, 'user' => (string)$sess['full_name'], 'text' => $text, 'info' => $info, 'log' => $log,
        'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300),
        'ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    if ($ok === false) {
        api_err('Hlásenie sa nepodarilo uložiť na server.');
    }
    Audit::log('SCANNER', 0, 'REPORT', 'Hlásenie problému zo skenera: ' . mb_substr($text !== '' ? $text : 'bez popisu', 0, 200), $cid);
    api_out(['ok' => true, 'message' => 'Hlásenie odoslané správcovi (číslo ' . $id . ').']);
}

/* Odtiaľto ďalej treba platnú licenciu, sklad a povolené zariadenie. */
if ($problem && $problem['code'] !== 'no_rights') {
    $legacy = ['license' => 'license', 'license_module' => 'license', 'license_limit' => 'license',
               'warehouse' => 'warehouse'][$problem['code']] ?? 'device';
    api_out(['ok' => false, 'code' => $legacy, 'reason' => $problem['code'], 'title' => $problem['title'],
             'error' => $problem['text']]);
}
$need = static function (string $fn) use ($why): void {
    if ($why[$fn] !== '') {
        api_out(['ok' => false, 'code' => 'right', 'reason' => 'right', 'title' => 'Nemáte povolenie', 'error' => $why[$fn]]);
    }
};

/** Doklad ako úloha + riadky pre aplikáciu. */
/* Nález: kde tento tovar podľa systému leží (nespočítané regály tej istej
   inventúry). Pri uzavretí sa odtiaľ presunie sem – skladník tam nemusí
   chodiť zapisovať nulu. */
$foundHint = static function (int $invId, int $pid, int $locId): string {
    $rows = DB::all('SELECT l.code, ii.system_quantity FROM inventory_items ii
                       LEFT JOIN locations l ON l.id = ii.location_id
                      WHERE ii.inventory_id = :i AND ii.product_id = :p AND ii.location_id <> :l
                        AND ii.is_counted = 0 AND ii.system_quantity > 0
                      ORDER BY ii.system_quantity DESC LIMIT 3', ['i' => $invId, 'p' => $pid, 'l' => $locId]);
    if (!$rows) {
        return '';
    }
    return ' · v systéme je na ' . implode(', ', array_map(static fn($r) => ($r['code'] ?: 'bez lokácie')
           . ' (' . fmt_qty((float)$r['system_quantity']) . ')', $rows)) . ' – pri uzavretí sa presunie sem';
};

$blindInv = static fn(int $invId): bool =>
    (int)DB::val('SELECT is_blind FROM inventories WHERE id = :i', ['i' => $invId], 0) === 1;

/* Neznámy kód: s právom scan.product_new / scan.location_new skener
   ponúkne založiť skladovú kartu alebo regál priamo pri skenovaní. */
$notFound = static function (string $code, string $msg, bool $prod = true, bool $loc = true) use ($cid, $whId): void {
    $code = trim($code);
    $np = $prod && $code !== '' && Auth::can('scan.product_new') && mb_strlen($code) <= 40
        && !(int)DB::val('SELECT COUNT(*) FROM products WHERE company_id = :c AND (code = :k OR ean = :e)',
                         ['c' => $cid, 'k' => $code, 'e' => $code], 0);
    $nl = $loc && $code !== '' && Auth::can('scan.location_new') && mb_strlen($code) <= 30
        && !(int)DB::val('SELECT COUNT(*) FROM locations WHERE warehouse_id = :w AND code = :k', ['w' => $whId, 'k' => $code], 0);
    $out = ['ok' => false, 'code' => 'notfound', 'error' => $msg, 'scanned' => $code,
            'new_product' => $np, 'new_location' => $nl];
    if ($np) {
        $out['units'] = array_map(static fn($u) => ['id' => (int)$u['id'], 'code' => (string)$u['code'], 'name' => (string)$u['name']],
            DB::all("SELECT id, code, name FROM units WHERE is_active = 1 ORDER BY code = 'ks' DESC, code"));
        /* kategórie s cestou „Nadradená › Podkategória" */
        $cats = DB::all('SELECT id, parent_id, name FROM product_categories WHERE company_id = :c AND is_active = 1',
                        ['c' => $cid]);
        $byId = array_column($cats, null, 'id');
        $path = static function (array $c) use ($byId): string {
            $p = [(string)$c['name']];
            for ($i = 0, $x = $c; $i < 6 && $x['parent_id'] && isset($byId[$x['parent_id']]); $i++) {
                $x = $byId[$x['parent_id']];
                array_unshift($p, (string)$x['name']);
            }
            return implode(' › ', $p);
        };
        $out['categories'] = array_map(static fn($c) => ['id' => (int)$c['id'], 'name' => $path($c)], $cats);
        usort($out['categories'], static fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    }
    api_out($out);
};

/* Pridávanie tovaru na príjemku / výdajku zo skenera (právo scan.doc_items).
   Hlavičku dokladu založí kancelária, skladník naskenuje tovar a zadá
   množstvo – riadok vznikne sám. Takýto riadok má množstvo vždy rovné
   naskenovanému a v poznámke značku SCAN_ADDED. */
const SCAN_ADDED = 'Pridané v skeneri';
$canAdd = static function (array $doc): bool {
    return Auth::can('scan.doc_items') && in_array(doc_type_dir((string)$doc['doc_type']), ['in', 'out'], true);
};
$isAdded = static fn(array $item): bool => (string)$item['note'] === SCAN_ADDED;
/** Riadok pridaný skenerom pre tovar (a regál); keď nie je, založí sa prázdny. */
$addedLine = static function (int $docId, string $type, int $pid, int $locId, bool $create = true): int {
    $id = (int)DB::val('SELECT id FROM document_items WHERE document_id = :d AND product_id = :p AND note = :n
                          AND location_id = :l ORDER BY id LIMIT 1',
                       ['d' => $docId, 'p' => $pid, 'n' => SCAN_ADDED, 'l' => $locId], 0);
    if ($id || !$create) {
        return $id;
    }
    $p = DB::one('SELECT unit_id, vat_rate, purchase_price, sale_price FROM products WHERE id = :i', ['i' => $pid]);
    $lineNo = (int)DB::val('SELECT COALESCE(MAX(line_no),0)+1 FROM document_items WHERE document_id = :d', ['d' => $docId], 1);
    return (int)DB::insert('document_items', [
        'document_id' => $docId, 'line_no' => $lineNo, 'product_id' => $pid, 'location_id' => $locId,
        'quantity' => 0, 'unit_id' => (int)$p['unit_id'], 'vat_rate' => (float)$p['vat_rate'],
        'unit_price' => doc_type_dir($type) === 'in' ? (float)$p['purchase_price'] : (float)$p['sale_price'],
        'line_total' => 0, 'note' => SCAN_ADDED, 'picked_quantity' => 0,
    ]);
};

$taskOut = static function (array $doc) use ($cid, $whId, $canAdd): array {
    $lines = DB::all(
        'SELECT di.id, di.product_id, di.location_id, di.target_location_id, di.batch_no, di.quantity,
                di.picked_quantity, di.note, p.code AS product_code, p.name AS product_name, p.ean,
                u.code AS unit_code, l.code AS loc_code, tl.code AS target_code
           FROM document_items di
           JOIN products p ON p.id = di.product_id
           JOIN units u ON u.id = di.unit_id
           LEFT JOIN locations l ON l.id = di.location_id
           LEFT JOIN locations tl ON tl.id = di.target_location_id
          WHERE di.document_id = :d
          ORDER BY (di.picked_quantity >= di.quantity), l.code, di.line_no',
        ['d' => (int)$doc['id']]);
    $dir = doc_type_dir((string)$doc['doc_type']);
    /* Návrh regálu – pri príjme rovnaký ako riadené zakladanie v kancelárii
       (predvolená lokácia karty, kde tovar leží, prázdne miesto v zóne,
       kapacita), pri výdaji regál s najväčším voľným množstvom.
       Skladník návrh potvrdí skenom regálu. */
    $sugg = [];
    $suggest = static function (int $pid, float $qty) use (&$sugg, $cid, $whId, $dir): array {
        $k = $pid . '|' . $dir;
        if (isset($sugg[$k])) {
            return $sugg[$k];
        }
        if ($dir === 'in') {
            try {
                $s = Putaway::suggest($cid, $whId, $pid, max($qty, 0.001), 1);
            } catch (Throwable $e) {
                $s = [];
            }
            return $sugg[$k] = $s ? [(string)$s[0]['code'], (string)$s[0]['reason']] : ['', ''];
        }
        $code = (string)DB::val(
            'SELECT l.code FROM stock_items si JOIN locations l ON l.id = si.location_id AND l.is_active = 1
              WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p
                AND si.quantity - si.blocked_quantity > 0
              ORDER BY (si.quantity - si.blocked_quantity) DESC LIMIT 1',
            ['c' => $cid, 'w' => $whId, 'p' => $pid], '');
        return $sugg[$k] = [$code, $code !== '' ? 'najviac tovaru (bez blokovaného)' : ''];
    };
    /* Výdaj: odkiaľ a koľko vziať. Pre každý tovar sa načíta zásoba po
       regáloch (bez blokovaného, najskôr expirujúce, potom najstaršie),
       odpočíta sa, čo je z regála na tomto doklade už naskenované, a
       nevybavené riadky si ju postupne rozdelia – dva riadky toho istého
       tovaru tak nedostanú ten istý kus. */
    $avail = [];      // pid|batch => [loc_id => ['loc'=>code,'q'=>voľné]] – postupne sa rozdeľuje
    $rawAvail = [];   // to isté pred rozdelením medzi riadky
    $stockOf = static function (int $pid, string $batch) use (&$avail, &$rawAvail, $cid, $whId, $doc): array {
        $k = $pid . '|' . $batch;
        if (!isset($avail[$k])) {
            $par = ['c' => $cid, 'w' => $whId, 'p' => $pid];
            $sql = 'SELECT si.location_id, COALESCE(l.code, \'\') AS code, SUM(si.quantity - si.blocked_quantity) AS q,
                           MIN(si.expiry_date) AS exp, MIN(si.id) AS sid
                      FROM stock_items si LEFT JOIN locations l ON l.id = si.location_id
                     WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p
                       AND si.quantity - si.blocked_quantity > 0 AND (si.location_id = 0 OR l.is_active = 1)';
            if ($batch !== '') {
                $sql .= ' AND si.batch_no = :b';
                $par['b'] = $batch;
            }
            /* v ORDER BY priamo agregáty – MySQL alias súhrnnej funkcie vo výraze
               odmieta („reference to group function") */
            $sql .= ' GROUP BY si.location_id, l.code
                      ORDER BY (MIN(si.expiry_date) IS NULL), MIN(si.expiry_date), MIN(si.id)';
            $avail[$k] = [];
            try {
                $stockRows = DB::all($sql, $par);
            } catch (Throwable $e) {
                /* rozpis je pomôcka – keď zlyhá, doklad sa musí dať otvoriť aj tak */
                error_log('[WMS] skener – rozpis výdaja: ' . $e->getMessage());   // bez zápisu do DB – môže bežať v transakcii
                $stockRows = [];
            }
            foreach ($stockRows as $r) {
                $avail[$k][(int)$r['location_id']] = ['loc' => (string)$r['code'], 'q' => (float)$r['q']];
            }
            /* už naskenované z regála na tomto doklade */
            foreach (DB::all('SELECT location_id, SUM(picked_quantity) AS q FROM document_items
                               WHERE document_id = :d AND product_id = :p AND picked_quantity > 0 GROUP BY location_id',
                             ['d' => (int)$doc['id'], 'p' => $pid]) as $r) {
                if (isset($avail[$k][(int)$r['location_id']])) {
                    $avail[$k][(int)$r['location_id']]['q'] = max(0, $avail[$k][(int)$r['location_id']]['q'] - (float)$r['q']);
                }
            }
            $rawAvail[$k] = $avail[$k];
        }
        return $avail[$k];
    };
    $plan = 0.0;
    $done = 0.0;
    $out = [];
    foreach ($lines as $l) {
        $plan += (float)$l['quantity'];
        $done += min((float)$l['picked_quantity'], (float)$l['quantity']);
        $out[] = [
            'id' => (int)$l['id'], 'product_id' => (int)$l['product_id'],
            'code' => (string)$l['product_code'], 'name' => (string)$l['product_name'],
            'ean' => (string)($l['ean'] ?? ''), 'unit' => (string)$l['unit_code'],
            'qty' => api_num($l['quantity']), 'picked' => api_num($l['picked_quantity']),
            'location_id' => (int)$l['location_id'], 'loc' => (string)($l['loc_code'] ?? ''),
            'target' => (string)($l['target_code'] ?? ''), 'batch' => (string)$l['batch_no'],
            'suggest' => '', 'suggest_why' => '', 'added' => (string)$l['note'] === SCAN_ADDED,
        ];
        $rem = (float)$l['quantity'] - (float)$l['picked_quantity'];
        if ($dir !== 'in' && (string)$l['note'] !== SCAN_ADDED) {
            $pid = (int)$l['product_id'];
            $st  = $stockOf($pid, (string)$l['batch_no']);
            $k   = $pid . '|' . (string)$l['batch_no'];
            /* zostatok na regáloch pre ručné zadanie množstva v skeneri */
            $at = [];
            foreach ($rawAvail[$k] as $lid => $x) {
                $at[(string)$lid] = api_num($x['q']);
            }
            $out[count($out) - 1]['at'] = (object)$at;
            if ($rem > 0.0000001) {
                /* regál z dokladu ide prvý, potom poradie zásoby */
                $order = array_keys($st);
                if ((int)$l['location_id'] > 0) {
                    usort($order, static fn($a, $b) => ((int)$a === (int)$l['location_id'] ? 0 : 1)
                                                      <=> ((int)$b === (int)$l['location_id'] ? 0 : 1));
                }
                $pl = [];
                $need = $rem;
                foreach ($order as $lid) {
                    if ($need <= 0.0000001) {
                        break;
                    }
                    $take = min($need, $avail[$k][$lid]['q']);
                    if ($take <= 0.0000001) {
                        continue;
                    }
                    $avail[$k][$lid]['q'] -= $take;
                    $need -= $take;
                    $pl[] = ['location_id' => (int)$lid, 'loc' => $st[$lid]['loc'] !== '' ? $st[$lid]['loc'] : 'bez regálu',
                             'qty' => api_num($take)];
                }
                $out[count($out) - 1]['plan'] = $pl;
                $out[count($out) - 1]['short'] = api_num(max(0, $need));
                if ($pl) {
                    $first = $pl[0];
                    $out[count($out) - 1]['suggest'] = $first['loc'];
                    $out[count($out) - 1]['suggest_id'] = $first['location_id'];
                    $out[count($out) - 1]['suggest_why'] = 'vezmite ' . fmt_qty($first['qty']) . ' ' . $l['unit_code']
                        . (count($pl) > 1 ? ' · potom ' . implode(', ', array_map(
                            static fn($x) => $x['loc'] . ' ' . fmt_qty($x['qty']), array_slice($pl, 1))) : '')
                        . ($need > 0.0000001 ? ' · chýba ' . fmt_qty($need) : '');
                } elseif ($need > 0.0000001) {
                    $out[count($out) - 1]['suggest_why'] = 'na sklade nie je voľný tovar';
                }
            }
        } elseif ((int)$l['location_id'] === 0 && $rem > 0.0000001) {
            [$sc, $sw] = $suggest((int)$l['product_id'], $rem);
            $out[count($out) - 1]['suggest'] = $sc;
            $out[count($out) - 1]['suggest_why'] = $sw;
        }
    }
    /* Trasa: nevybavené riadky podľa poradia regálov (A-2 pred A-10),
       vybavené na koniec – skladník ide skladom po poradí. */
    $ix = array_flip(array_keys($out));
    $keys = array_keys($out);
    usort($keys, static function ($a, $b) use ($out) {
        $da = $out[$a]['picked'] >= $out[$a]['qty'] - 0.0005;
        $db = $out[$b]['picked'] >= $out[$b]['qty'] - 0.0005;
        if ($da !== $db) {
            return $da ? 1 : -1;
        }
        $la = $out[$a]['loc'] !== '' ? $out[$a]['loc'] : $out[$a]['suggest'];
        $lb = $out[$b]['loc'] !== '' ? $out[$b]['loc'] : $out[$b]['suggest'];
        if ($la === '' xor $lb === '') {
            return $la === '' ? 1 : -1;
        }
        return strnatcasecmp($la, $lb) ?: $a <=> $b;
    });
    $out = array_map(static fn($k) => $out[$k], $keys);
    unset($ix);
    return [
        'id' => (int)$doc['id'], 'type' => (string)$doc['doc_type'],
        'type_name' => doc_type_name((string)$doc['doc_type']),
        'dir' => doc_type_dir((string)$doc['doc_type']),
        'number' => (string)$doc['number'], 'date' => fmt_date((string)$doc['doc_date']),
        'partner' => (string)($doc['partner_name'] ?? ''), 'note' => (string)($doc['note'] ?? ''),
        'progress' => $plan > 0 ? (int)floor($done / $plan * 100) : 0,
        'can_add' => $canAdd($doc),
        'lines' => $out,
    ];
};

/** Otvorí doklad ako úlohu (overí sklad, právo, zámok). */
$loadTask = static function (int $id, bool $take = true) use ($need): array {
    $doc = scan_load_task($id);
    if (!$doc) {
        api_err('Doklad nie je dostupný na tomto sklade alebo už bol vybavený.', 'task');
    }
    $need(Scanners::docFunction((string)$doc['doc_type']));
    $holder = scan_lock_holder($doc);
    if ($holder && empty($_POST['force']) && empty($_GET['force'])) {
        api_out(['ok' => false, 'code' => 'busy', 'error' => 'Doklad práve vybavuje ' . $holder['name']
            . ' (od ' . fmt_datetime($holder['at']) . '). Prevziať ho?']);
    }
    if ($take) {
        scan_lock_take($id);
    }
    return $doc;
};

switch ($a) {

    /* ======================= ÚLOHY (PRÍJEM / VÝDAJ / PRESUN) ======================= */
    /* ======================= ZALOŽENIE KARTY / REGÁLA ======================= */
    case 'new_product':
        if (!Auth::can('scan.product_new')) {
            api_err('Na zakladanie skladových kariet nemáte právo.', 'right');
        }
        $code    = trim(post_str('code'));
        $name    = trim(post_str('name'));
        $scanned = trim(post_str('scanned'));
        $unit    = (int)DB::val('SELECT id FROM units WHERE id = :i AND is_active = 1', ['i' => post_int('unit_id')], 0);
        if ($code === '' || $name === '') {
            api_err('Kód a názov sú povinné.');
        }
        if (mb_strlen($code) > 40 || mb_strlen($name) > 200) {
            api_err('Kód môže mať najviac 40 znakov, názov 200.');
        }
        if (!$unit) {
            api_err('Vyberte mernú jednotku.');
        }
        $ean = '';
        if ($scanned !== '' && mb_strlen($scanned) <= 20 && ($scanned !== $code || preg_match('/^\d{8}$|^\d{12,14}$/', $scanned))) {
            $ean = $scanned;      // naskenovaný kód ostane na karte, aby sa dal znova načítať
        }
        $dup = DB::one('SELECT code, is_active FROM products WHERE company_id = :c AND (code = :k OR (:e <> \'\' AND ean = :e2))',
                       ['c' => $cid, 'k' => $code, 'e' => $ean, 'e2' => $ean]);
        if ($dup) {
            api_err('Skladová karta ' . $dup['code'] . ' už existuje' . ((int)$dup['is_active'] ? '.' : ' – je vyradená, obnovte ju v kancelárii.'));
        }
        $cat = post_int('category_id') > 0
            ? (int)DB::val('SELECT id FROM product_categories WHERE id = :i AND company_id = :c AND is_active = 1',
                           ['i' => post_int('category_id'), 'c' => $cid], 0) : 0;
        if (post_int('category_id') > 0 && !$cat) {
            api_err('Kategória neexistuje alebo je vyradená.');
        }
        $id = DB::insert('products', ['company_id' => $cid, 'code' => $code, 'ean' => $ean !== '' ? $ean : null,
                                      'name' => $name, 'unit_id' => $unit, 'category_id' => $cat ?: null]);
        Audit::log('PRODUCT', $id, 'CREATE', 'Vytvorenie karty ' . $code . ' – ' . $name . ' v skeneri');
        api_out(['ok' => true, 'id' => $id, 'code' => $code,
                 'message' => 'Skladová karta ' . $code . ' založená. Cenu a ďalšie údaje doplní kancelária.']);

    case 'new_location':
        if (!Auth::can('scan.location_new')) {
            api_err('Na zakladanie lokácií nemáte právo.', 'right');
        }
        $code = trim(post_str('code'));
        $name = trim(post_str('name'));
        if ($code === '' || mb_strlen($code) > 30) {
            api_err('Kód regálu je povinný (najviac 30 znakov).');
        }
        $dup = DB::one('SELECT is_active FROM locations WHERE warehouse_id = :w AND code = :k', ['w' => $whId, 'k' => $code]);
        if ($dup) {
            api_err('Regál ' . $code . ' na tomto sklade už je' . ((int)$dup['is_active'] ? '.' : ' – je vyradený, obnovte ho v kancelárii.'));
        }
        $id = DB::insert('locations', ['warehouse_id' => $whId, 'code' => $code,
                                       'name' => $name !== '' ? mb_substr($name, 0, 120) : null]);
        Audit::log('LOCATION', $id, 'CREATE', 'Vytvorenie lokácie ' . $code . ' v skeneri');
        api_out(['ok' => true, 'id' => $id, 'code' => $code, 'message' => 'Regál ' . $code . ' založený.']);

    case 'tasks':
        $t = (string)($_GET['t'] ?? 'PR');
        if (!in_array($t, doc_type_manual(), true) || !Auth::canDoc($t, 'view')) {
            api_err('Na tento typ dokladu nemáte oprávnenie.', 'right');
        }
        $need(Scanners::docFunction($t));
        $rows = DB::all(
            "SELECT d.id, d.number, d.doc_date, d.item_count, d.locked_by, d.locked_at, d.reference,
                    pa.name AS partner, lu.full_name AS locker,
                    COALESCE((SELECT SUM(di.picked_quantity) FROM document_items di WHERE di.document_id = d.id),0) AS picked,
                    COALESCE((SELECT SUM(di.quantity) FROM document_items di WHERE di.document_id = d.id),0) AS planned
               FROM documents d
               LEFT JOIN partners pa ON pa.id = d.partner_id
               LEFT JOIN users lu ON lu.id = d.locked_by
              WHERE d.company_id = :c AND d.warehouse_id = :w AND d.doc_type = :t
                AND d.status IN ('DRAFT','CONFIRMED')
              ORDER BY d.doc_date, d.id LIMIT 100",
            ['c' => $cid, 'w' => $whId, 't' => $t]);
        api_out(['ok' => true, 'type_name' => doc_type_name($t), 'tasks' => array_map(static fn($r) => [
            'id' => (int)$r['id'], 'number' => (string)$r['number'], 'date' => fmt_date((string)$r['doc_date']),
            'partner' => (string)($r['partner'] ?? ''), 'items' => (int)$r['item_count'],
            'progress' => (float)$r['planned'] > 0 ? (int)floor((float)$r['picked'] / (float)$r['planned'] * 100) : 0,
            'busy' => ($r['locked_by'] && (int)$r['locked_by'] !== $uid
                       && strtotime((string)$r['locked_at']) > time() - SCAN_LOCK_MINUTES * 60) ? (string)$r['locker'] : '',
        ], $rows)]);

    case 'task':
        $doc = $loadTask((int)($_GET['id'] ?? 0));
        api_out(['ok' => true, 'task' => $taskOut($doc)]);

    case 'task_leave':
        scan_lock_release((int)($_POST['id'] ?? 0));
        api_out(['ok' => true]);

    /* naskenovaný kód v úlohe: tovar, lokácia alebo iný doklad */
    case 'task_scan':
        $doc  = $loadTask(post_int('id'));
        $code = trim(post_str('code'));
        $docId = (int)$doc['id'];
        $type = (string)$doc['doc_type'];
        $other = scan_find_document($code);
        if ($other && (int)$other['id'] !== $docId) {
            api_out(['ok' => true, 'kind' => 'document', 'id' => (int)$other['id'], 'number' => (string)$other['number']]);
        }
        $loc = scan_find_location($code);
        if ($loc) {
            $atLoc = (int)DB::val('SELECT COUNT(*) FROM document_items WHERE document_id = :d AND location_id = :l
                                     AND picked_quantity < quantity', ['d' => $docId, 'l' => (int)$loc['id']], 0);
            api_out(['ok' => true, 'kind' => 'location', 'location_id' => (int)$loc['id'], 'loc' => (string)$loc['code'],
                     'message' => $atLoc > 0 ? $atLoc . ' položiek na vybavenie' : 'Na doklade tu nič nezostáva']);
        }
        $prod = scan_find_product($code);
        if (!$prod) {
            $notFound($code, 'Kód ' . $code . ' nebol nájdený.', doc_type_dir($type) === 'in');
        }
        $open = DB::all('SELECT id FROM document_items WHERE document_id = :d AND product_id = :p
                           AND picked_quantity < quantity ORDER BY line_no', ['d' => $docId, 'p' => (int)$prod['id']]);
        $any = (int)DB::val('SELECT COUNT(*) FROM document_items WHERE document_id = :d AND product_id = :p',
                            ['d' => $docId, 'p' => (int)$prod['id']], 0);
        if (!$open) {
            /* tovar, ktorý na doklade nie je (alebo len ako už pridaný skenerom) */
            $added = (int)DB::val('SELECT COUNT(*) FROM document_items WHERE document_id = :d AND product_id = :p
                                     AND note = :n', ['d' => $docId, 'p' => (int)$prod['id'], 'n' => SCAN_ADDED], 0);
            if ($any && !$added) {
                api_err((string)$prod['code'] . ' je už na doklade kompletne vybavený.', 'done');
            }
            if (!$canAdd($doc)) {
                api_err((string)$prod['code'] . ' – ' . (string)$prod['name'] . ' nie je na tomto doklade.'
                        . (in_array(doc_type_dir($type), ['in', 'out'], true)
                           ? ' Na pridávanie tovaru na doklad nemáte právo.' : ''), 'notondoc');
            }
            if (doc_type_dir($type) === 'out' && scan_avail_for_doc((int)$prod['id'], $docId) <= 0.0000001
                && !Stock::negativeAllowed((int)$prod['id'])) {
                $bl = scan_blocked_qty((int)$prod['id']);
                api_err((string)$prod['code'] . ' – na sklade nie je voľná zásoba, vydať sa nedá'
                        . ($bl > 0 ? ' (blokované ' . fmt_qty($bl) . ')' : '') . '.', 'stock');
            }
            $locId = post_int('location_id');
            if ($locId > 0 && !(int)DB::val('SELECT COUNT(*) FROM locations WHERE id = :i AND warehouse_id = :w AND is_active = 1',
                                            ['i' => $locId, 'w' => $whId], 0)) {
                $locId = 0;
            }
            $lineId = $locId > 0 ? 0 : (int)DB::val('SELECT id FROM document_items WHERE document_id = :d AND product_id = :p
                                                        AND note = :n ORDER BY picked_at DESC, id DESC LIMIT 1',
                                                       ['d' => $docId, 'p' => (int)$prod['id'], 'n' => SCAN_ADDED], 0);
            $lineId = $lineId ?: $addedLine($docId, $type, (int)$prod['id'], $locId);
            api_out(['ok' => true, 'kind' => 'product', 'product_id' => (int)$prod['id'], 'code' => (string)$prod['code'],
                     'pack' => (float)($prod['scanned_factor'] ?? 0), 'pack_unit' => (string)($prod['scanned_unit'] ?? ''),
                     'item_ids' => [$lineId], 'added' => true,
                     'task' => $taskOut(scan_load_task($docId) ?? $doc)]);
        }
        api_out(['ok' => true, 'kind' => 'product', 'product_id' => (int)$prod['id'], 'code' => (string)$prod['code'],
                 'pack' => (float)($prod['scanned_factor'] ?? 0), 'pack_unit' => (string)($prod['scanned_unit'] ?? ''),
                 'item_ids' => array_map(static fn($r) => (int)$r['id'], $open),
                 'task' => $taskOut($doc)]);

    /* zápis množstva na riadok (pridať / nastaviť), voliteľne s lokáciou */
    case 'task_pick':
        $doc   = $loadTask(post_int('id'));
        $docId = (int)$doc['id'];
        $type  = (string)$doc['doc_type'];
        if (!scan_token_consume(post_str('token'))) {
            api_out(['ok' => true, 'message' => 'Už zapísané.', 'task' => $taskOut($doc)]);
        }
        $itemId = post_int('item_id');
        $qty    = post_num('qty');
        $item = DB::one('SELECT di.*, p.code AS product_code, u.code AS unit_code FROM document_items di
                           JOIN products p ON p.id = di.product_id JOIN units u ON u.id = di.unit_id
                          WHERE di.id = :i AND di.document_id = :d', ['i' => $itemId, 'd' => $docId]);
        if (!$item) {
            api_err('Riadok dokladu neexistuje.');
        }
        if ($qty < 0) {
            api_err('Množstvo nesmie byť záporné.');
        }
        $mode = post_str('mode', 'add') === 'set' ? 'set' : 'add';
        $new  = round(max(0, $mode === 'set' ? $qty : (float)$item['picked_quantity'] + $qty), 3);
        $dir  = doc_type_dir($type);
        $negOk = $dir === 'out' && Stock::negativeAllowed((int)$item['product_id']);   // výdaj do mínusu
        $negWarn = '';
        if ($dir !== 'in') {
            $onHand = scan_avail_for_doc((int)$item['product_id'], $docId);
            $otherPicked = (float)DB::val('SELECT COALESCE(SUM(picked_quantity),0) FROM document_items
                                            WHERE document_id = :d AND product_id = :p AND id <> :i',
                                          ['d' => $docId, 'p' => (int)$item['product_id'], 'i' => $itemId], 0.0);
            if ($new + $otherPicked > $onHand + 0.0000001 && $negOk) {
                $negWarn = 'POZOR – do mínusu: na vydanie je voľných len ' . fmt_qty(max(0, $onHand - $otherPicked))
                         . ' ' . $item['unit_code'] . ', sklad pôjde na ' . fmt_qty($onHand - $otherPicked - $new) . '.';
            } elseif ($new + $otherPicked > $onHand + 0.0000001) {
                $bl = scan_blocked_qty((int)$item['product_id']);
                api_err('Na vydanie je voľných len ' . fmt_qty(max(0, $onHand - $otherPicked)) . ' ' . $item['unit_code']
                        . ($bl > 0 ? ' (ďalších ' . fmt_qty($bl) . ' je blokovaných)' : '') . ' – toľko sa vydať nedá.', 'stock');
            }
        }
        $newLoc = array_key_exists('location_id', $_POST) ? post_int('location_id') : (int)$item['location_id'];
        if (post_str('loc') !== '') {
            $l = scan_find_location(post_str('loc'));
            if (!$l) {
                api_err('Lokácia ' . post_str('loc') . ' na tomto sklade neexistuje.', 'location');
            }
            $newLoc = (int)$l['id'];
        }
        if ($dir === 'in') {
            $lc = $newLoc > 0 ? (string)DB::val('SELECT code FROM locations WHERE id = :i', ['i' => $newLoc], '') : '';
            if ($newLoc <= 0 || $lc === '' || $lc === '-') {
                api_err('Pri príjme naskenujte lokáciu, kam tovar ukladáte.', 'needloc');
            }
        }
        /* výdaj bez regálu: keď tovar „bez regálu" nie je (leží na regáloch),
           skladník musí naskenovať, odkiaľ berie – inak by sa nevedelo, z
           ktorého regála kusy ubudli */
        if ($dir !== 'in' && $newLoc <= 0 && $qty > 0) {
            $atZero = (float)DB::val('SELECT COALESCE(SUM(quantity - blocked_quantity),0) FROM stock_items
                                       WHERE company_id = :c AND warehouse_id = :w AND product_id = :p AND location_id = 0',
                                     ['c' => $cid, 'w' => $whId, 'p' => (int)$item['product_id']], 0.0);
            $onShelf = (int)DB::val('SELECT COUNT(*) FROM stock_items WHERE company_id = :c AND warehouse_id = :w
                                       AND product_id = :p AND location_id > 0 AND quantity - blocked_quantity > 0',
                                    ['c' => $cid, 'w' => $whId, 'p' => (int)$item['product_id']], 0);
            if ($onShelf > 0 && $atZero + 0.0000001 < $qty) {
                api_err('Naskenujte regál, odkiaľ ' . $item['product_code'] . ' beriete.', 'needloc');
            }
        }
        if ($newLoc > 0 && !(int)DB::val('SELECT COUNT(*) FROM locations WHERE id = :i AND warehouse_id = :w AND is_active = 1',
                                          ['i' => $newLoc, 'w' => $whId])) {
            api_err('Regál nepatrí tomuto skladu alebo je vyradený.', 'location');
        }
        /* riadok pridaný skenerom: množstvo = naskenované; iný regál = ďalší riadok */
        $free = $isAdded($item);
        if ($free && $mode === 'add' && $newLoc !== (int)$item['location_id']) {
            if ($qty <= 0) {
                api_err('Zadajte množstvo väčšie ako 0.');
            }
            $hasPicked = (float)$item['picked_quantity'] > 0;
            $other = $addedLine($docId, $type, (int)$item['product_id'], $newLoc, $hasPicked);
            if (!$other) {      // prázdny riadok sa len presunie na regál
                DB::q('UPDATE document_items SET location_id = :l WHERE id = :i', ['l' => $newLoc, 'i' => $itemId]);
                $other = $itemId;
            } elseif (!$hasPicked && $other !== $itemId) {   // na tom regáli už riadok je – prázdny sa zruší
                DB::q('DELETE FROM document_items WHERE id = :i', ['i' => $itemId]);
            }
            $item = DB::one('SELECT di.*, p.code AS product_code, u.code AS unit_code FROM document_items di
                               JOIN products p ON p.id = di.product_id JOIN units u ON u.id = di.unit_id
                              WHERE di.id = :i', ['i' => $other]);
            $itemId = $other;
            $new = round((float)$item['picked_quantity'] + $qty, 3);
        }
        if ($free && $new <= 0.0000001) {
            DB::q('DELETE FROM document_items WHERE id = :i', ['i' => $itemId]);
            Stock::recalcDocument($docId);
            api_out(['ok' => true, 'message' => $item['product_code'] . ' odobraté z dokladu.',
                     'task' => $taskOut(scan_load_task($docId) ?? $doc)]);
        }
        $planned   = $free ? $new : (float)$item['quantity'];
        $remaining = max(0, $planned - (float)$item['picked_quantity']);
        $addQty    = $mode === 'set' ? max(0, $new - (float)$item['picked_quantity']) : $qty;
        /* výdaj: na regáli, odkiaľ sa berie, musí tovar naozaj byť */
        if ($dir !== 'in' && $newLoc > 0 && $addQty > 0) {
            $atLoc = (float)DB::val('SELECT COALESCE(SUM(quantity - blocked_quantity),0) FROM stock_items WHERE company_id = :c
                                       AND warehouse_id = :w AND product_id = :p AND location_id = :l',
                                    ['c' => $cid, 'w' => $whId, 'p' => (int)$item['product_id'], 'l' => $newLoc], 0.0);
            $pickedHere = (float)DB::val('SELECT COALESCE(SUM(picked_quantity),0) FROM document_items
                                            WHERE document_id = :d AND product_id = :p AND location_id = :l AND id <> :i',
                                         ['d' => $docId, 'p' => (int)$item['product_id'], 'l' => $newLoc, 'i' => $itemId], 0.0);
            $mine = $newLoc === (int)$item['location_id'] ? $new : $addQty;
            if ($pickedHere + $mine > $atLoc + 0.0000001 && $negOk) {
                $lc = (string)DB::val('SELECT code FROM locations WHERE id = :i', ['i' => $newLoc], '');
                if ($negWarn === '') {
                    $negWarn = 'POZOR – do mínusu: na regáli ' . $lc . ' je len ' . fmt_qty(max(0, $atLoc - $pickedHere))
                             . ' ' . $item['unit_code'] . ', regál pôjde na ' . fmt_qty($atLoc - $pickedHere - $mine) . '.';
                }
            } elseif ($pickedHere + $mine > $atLoc + 0.0000001) {
                $lc = (string)DB::val('SELECT code FROM locations WHERE id = :i', ['i' => $newLoc], '');
                $blHere = (float)DB::val('SELECT COALESCE(SUM(blocked_quantity),0) FROM stock_items WHERE company_id = :c
                                            AND warehouse_id = :w AND product_id = :p AND location_id = :l',
                                         ['c' => $cid, 'w' => $whId, 'p' => (int)$item['product_id'], 'l' => $newLoc], 0.0);
                api_err('Na regáli ' . $lc . ' je ' . $item['product_code'] . ' na vydanie len ' . fmt_qty(max(0, $atLoc - $pickedHere))
                        . ' ' . $item['unit_code'] . ($blHere > 0 ? ' (' . fmt_qty($blHere) . ' blokované)' : '')
                        . '. Naskenujte iný regál.', 'stockloc');
            }
        }
        /* časť na inú lokáciu = nový riadok, zvyšok zostane */
        if (!$free && $addQty > 0 && $addQty < $remaining - 0.0000001 && $newLoc !== (int)$item['location_id']) {
            DB::begin();
            try {
                $lineNo = (int)DB::val('SELECT COALESCE(MAX(line_no),0)+1 FROM document_items WHERE document_id = :d',
                                       ['d' => $docId], 1);
                DB::insert('document_items', [
                    'document_id' => $docId, 'line_no' => $lineNo, 'product_id' => (int)$item['product_id'],
                    'location_id' => $newLoc, 'target_location_id' => (int)$item['target_location_id'],
                    'batch_no' => (string)$item['batch_no'], 'expiry_date' => $item['expiry_date'],
                    'serial_no' => (string)$item['serial_no'], 'quantity' => round($addQty, 3),
                    'unit_id' => (int)$item['unit_id'], 'unit_price' => (float)$item['unit_price'],
                    'vat_rate' => (float)$item['vat_rate'], 'line_total' => round($addQty * (float)$item['unit_price'], 2),
                    'note' => 'Rozdelené v termináli', 'picked_quantity' => round($addQty, 3),
                    'picked_by' => $uid, 'picked_at' => date('Y-m-d H:i:s'),
                ]);
                $rest = round($planned - $addQty, 3);
                DB::q('UPDATE document_items SET quantity = :q, line_total = :t WHERE id = :i',
                      ['q' => $rest, 't' => round($rest * (float)$item['unit_price'], 2), 'i' => $itemId]);
                DB::commit();
            } catch (Throwable $e) {
                DB::rollback();
                api_err('Rozdelenie sa nepodarilo: ' . $e->getMessage());
            }
            Stock::recalcDocument($docId);
            api_out(['ok' => true, 'message' => fmt_qty($addQty, 0) . ' ' . $item['unit_code'] . ($dir === 'in' ? ' uložené' : ' vzaté z regála')
                     . ', zvyšok ' . fmt_qty($remaining - $addQty, 0) . ' ' . $item['unit_code'] . ' čaká na ďalší regál.',
                     'task' => $taskOut(scan_load_task($docId) ?? $doc)]);
        }
        if ($newLoc !== (int)$item['location_id']) {
            DB::q('UPDATE document_items SET location_id = :l WHERE id = :i', ['l' => $newLoc, 'i' => $itemId]);
        }
        DB::q('UPDATE document_items SET picked_quantity = :q, picked_by = :u, picked_at = NOW() WHERE id = :i',
              ['q' => $new, 'u' => $uid, 'i' => $itemId]);
        if ($free) {
            DB::q('UPDATE document_items SET quantity = :q, line_total = :t WHERE id = :i',
                  ['q' => $new, 't' => round($new * (float)$item['unit_price'], 2), 'i' => $itemId]);
            Stock::recalcDocument($docId);
            api_out(['ok' => true, 'message' => ($negWarn !== '' ? $negWarn . ' ' : '')
                         . $item['product_code'] . ': na doklade ' . fmt_qty($new) . ' ' . $item['unit_code'],
                     'warn' => $negWarn !== '', 'negative' => $negWarn !== '',
                     'task' => $taskOut(scan_load_task($docId) ?? $doc)]);
        }
        $msg = $new > $planned + 0.0000001
            ? $item['product_code'] . ': o ' . fmt_qty($new - $planned) . ' viac, než je na doklade.'
            : (abs($new - $planned) < 0.0000001 ? $item['product_code'] . ' vybavené.'
                : $item['product_code'] . ': ' . fmt_qty($new) . ' z ' . fmt_qty($planned));
        if ($negWarn !== '') {
            $msg = $negWarn . ' ' . $msg;
        }
        api_out(['ok' => true, 'message' => $msg, 'warn' => $new > $planned + 0.0000001 || $negWarn !== '',
                 'negative' => $negWarn !== '',
                 'task' => $taskOut(scan_load_task($docId) ?? $doc)]);

    case 'task_reset':
        $doc = $loadTask(post_int('id'));
        if (DB::q('DELETE FROM document_items WHERE id = :i AND document_id = :d AND note = :n',
                  ['i' => post_int('item_id'), 'd' => (int)$doc['id'], 'n' => SCAN_ADDED])->rowCount()) {
            Stock::recalcDocument((int)$doc['id']);
            api_out(['ok' => true, 'task' => $taskOut($doc)]);
        }
        DB::q('UPDATE document_items SET picked_quantity = 0, picked_by = NULL, picked_at = NULL
                WHERE id = :i AND document_id = :d', ['i' => post_int('item_id'), 'd' => (int)$doc['id']]);
        api_out(['ok' => true, 'task' => $taskOut($doc)]);

    case 'task_finish':
        $doc   = $loadTask(post_int('id'));
        $docId = (int)$doc['id'];
        $type  = (string)$doc['doc_type'];
        DB::q('DELETE FROM document_items WHERE document_id = :d AND note = :n AND picked_quantity <= 0',
              ['d' => $docId, 'n' => SCAN_ADDED]);
        $lines = DB::all('SELECT * FROM document_items WHERE document_id = :d', ['d' => $docId]);
        if (!$lines) {
            api_err('Doklad neobsahuje položky.');
        }
        $short = 0;
        foreach ($lines as $l) {
            if ((float)$l['picked_quantity'] < (float)$l['quantity'] - 0.0000001) {
                $short++;
            }
        }
        $adjust = !empty($_POST['adjust']);
        if ($short > 0 && !$adjust) {
            api_out(['ok' => false, 'code' => 'short', 'short' => $short,
                     'error' => $short . ' položiek nie je vybavených v plnom množstve. Ukončiť so skutočne '
                              . 'naskenovaným množstvom?']);
        }
        /* výdaj do mínusu: pred ukončením sa skladník musí výslovne potvrdiť */
        if (doc_type_dir($type) === 'out' && empty($_POST['neg_ok'])) {
            $byProd = [];
            foreach ($lines as $l) {
                $q = $adjust ? (float)$l['picked_quantity'] : max((float)$l['quantity'], (float)$l['picked_quantity']);
                $byProd[(int)$l['product_id']] = ($byProd[(int)$l['product_id']] ?? 0) + $q;
            }
            $neg = [];
            foreach ($byProd as $pid => $q) {
                $av = scan_avail_for_doc($pid, $docId);
                if ($q > $av + 0.0000001 && Stock::negativeAllowed($pid)) {
                    $pr = DB::one('SELECT p.code, u.code AS unit FROM products p JOIN units u ON u.id = p.unit_id WHERE p.id = :i',
                                  ['i' => $pid]);
                    $neg[] = $pr['code'] . ' ' . fmt_qty($av - $q) . ' ' . $pr['unit'];
                }
            }
            if ($neg) {
                api_out(['ok' => false, 'code' => 'negconfirm',
                         'error' => 'Doklad pôjde do mínusu: ' . implode(', ', $neg) . '. Naozaj ukončiť?']);
            }
        }
        DB::begin();
        try {
            if ($adjust) {
                $removed = 0;
                foreach ($lines as $l) {
                    $picked = (float)$l['picked_quantity'];
                    if ($picked <= 0) {
                        Stock::releaseItem($doc, $l);
                        DB::q('DELETE FROM document_items WHERE id = :i', ['i' => (int)$l['id']]);
                        $removed++;
                        continue;
                    }
                    if (abs($picked - (float)$l['quantity']) > 0.0000001) {
                        DB::q('UPDATE document_items SET quantity = :q, line_total = :t WHERE id = :i',
                              ['q' => $picked, 't' => round($picked * (float)$l['unit_price'], 2), 'i' => (int)$l['id']]);
                    }
                }
                $n = 1;
                foreach (DB::all('SELECT id FROM document_items WHERE document_id = :d ORDER BY line_no, id',
                                 ['d' => $docId]) as $row) {
                    DB::q('UPDATE document_items SET line_no = :n WHERE id = :i', ['n' => $n++, 'i' => $row['id']]);
                }
                Stock::recalcDocument($docId);
                Audit::log('DOCUMENT', $docId, 'PICK_ADJUST', 'Skener – prevzatie skutočných množstiev, odstránených riadkov: ' . $removed);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            api_err('Chyba pri úprave dokladu: ' . $e->getMessage());
        }
        if (!(int)DB::val('SELECT COUNT(*) FROM document_items WHERE document_id = :d', ['d' => $docId], 0)) {
            api_err('Doklad zostal bez položiek – nebolo naskenované nič. Vráťte ho kancelárii.');
        }
        if (!Auth::canDoc($type, 'post')) {
            DB::q("UPDATE documents SET status = 'CONFIRMED', updated_by = :u, updated_at = NOW(),
                          locked_by = NULL, locked_at = NULL WHERE id = :i AND status = 'DRAFT'",
                  ['u' => $uid, 'i' => $docId]);
            $warn = '';
            try {
                Stock::reserveDocument($docId);
            } catch (Throwable $e) {
                $warn = ' Zásobu sa nepodarilo odložiť: ' . $e->getMessage();
            }
            Audit::log('DOCUMENT', $docId, 'PICKED', 'Skener – doklad vybavený a odovzdaný na realizáciu');
            api_out(['ok' => true, 'message' => 'Doklad ' . $doc['number'] . ' je vybavený a odovzdaný vedúcemu.' . $warn]);
        }
        $res = Stock::postDocument($docId, $uid);
        if (!$res['ok']) {
            api_err(api_txt((string)$res['message']));
        }
        scan_lock_release($docId);
        Audit::log('DOCUMENT', $docId, 'PICKED', 'Skener – vybavenie a realizácia dokladu');
        api_out(['ok' => true, 'message' => 'Hotovo – doklad ' . $doc['number'] . ' je zrealizovaný.'
                 . (!empty($res['negative']) ? ' POZOR – do mínusu išlo: ' . implode(', ', $res['negative']) . '.' : '')]);

    /* ======================= RUČNÉ ZADANIE =======================
       Keď sa kód nedá naskenovať (poškodený štítok, chýba): vyhľadanie
       tovaru alebo regálu podľa kódu, názvu či EAN. Vybraný kód aplikácia
       spracuje, akoby bol naskenovaný. Každé použitie sa zapíše do denníka. */
    case 'lookup':
        $need('MAN');
        $q = trim((string)($_GET['q'] ?? ''));
        $kind = (string)($_GET['kind'] ?? 'any');
        $ctx = (string)($_GET['ctx'] ?? '');
        $ctxId = (int)($_GET['ctx_id'] ?? 0);
        $atLoc = (int)($_GET['loc_id'] ?? 0);
        if ($q === '') {
            api_out(['ok' => true, 'rows' => [], 'scope' => '']);
        }
        $esc = addcslashes($q, '%_\\');
        $like = '%' . $esc . '%';
        $pre = $esc . '%';

        /* Rozsah hľadania podľa toho, čo človek práve robí:
           inventúra  – len tovar a regály z tejto inventúry,
           doklad     – len tovar z dokladu; regály z dokladu (pri príjme všetky regály skladu),
           presun     – len tovar, ktorý na sklade leží, a regály skladu. */
        $pWhere = 'p.company_id = :c AND p.is_active = 1';
        $lWhere = 'l.warehouse_id = :w AND l.is_active = 1';
        $pPar = ['c' => $cid];
        $lPar = ['w' => $whId];
        $pOrder = '';
        $lOrder = '';
        $scope = 'sklad';
        if ($ctx === 'inv' && $ctxId > 0) {
            $ok = (int)DB::val("SELECT COUNT(*) FROM inventories WHERE id = :i AND company_id = :c AND warehouse_id = :w
                                 AND status IN ('OPEN','COUNTING')", ['i' => $ctxId, 'c' => $cid, 'w' => $whId], 0);
            if (!$ok) {
                api_err('Inventúra už nie je otvorená.');
            }
            $pWhere .= ' AND p.id IN (SELECT product_id FROM inventory_items WHERE inventory_id = :ii)';
            $invRow = DB::one('SELECT scope, scope_value FROM inventories WHERE id = :i', ['i' => $ctxId]);
            $sc = (string)($invRow['scope'] ?? 'FULL');
            $sv = (string)($invRow['scope_value'] ?? '');
            if (($sc === 'ZONE' || $sc === 'RACK') && $sv !== '') {
                // aj prázdne regály z tejto zóny / regálu – tovar sa môže nájsť aj tam
                $lWhere .= ' AND (l.id IN (SELECT location_id FROM inventory_items WHERE inventory_id = :ii2) OR l.'
                         . ($sc === 'ZONE' ? 'zone' : 'rack') . ' = :isv)';
                $lPar['isv'] = $sv;
            } else {
                $lWhere .= ' AND l.id IN (SELECT location_id FROM inventory_items WHERE inventory_id = :ii2)';
            }
            $pPar['ii'] = $ctxId;
            $lPar['ii2'] = $ctxId;
            if ($atLoc > 0) {   // tovar z naskenovaného regála ako prvý
                $pOrder = '(p.id IN (SELECT product_id FROM inventory_items WHERE inventory_id = :io AND location_id = :lo)) DESC, ';
                $pPar['io'] = $ctxId;
                $pPar['lo'] = $atLoc;
            }
            $scope = 'inventúra';
        } elseif ($ctx === 'task' && $ctxId > 0) {
            $doc = scan_load_task($ctxId);
            if (!$doc) {
                api_err('Doklad nie je dostupný.');
            }
            if ($canAdd($doc)) {
                // smie pridávať: doklad najprv, potom ostatné (pri výdaji len tovar so zásobou)
                $pOrder = '(p.id IN (SELECT product_id FROM document_items WHERE document_id = :d)) DESC, ';
                if (doc_type_dir((string)$doc['doc_type']) === 'out') {
                    $pWhere .= ' AND (p.id IN (SELECT product_id FROM document_items WHERE document_id = :dd)
                                 OR p.id IN (SELECT product_id FROM stock_items WHERE company_id = :sc AND warehouse_id = :sw
                                             AND quantity > 0))';
                    $pPar['dd'] = $ctxId;
                    $pPar['sc'] = $cid;
                    $pPar['sw'] = $whId;
                }
            } else {
                $pWhere .= ' AND p.id IN (SELECT product_id FROM document_items WHERE document_id = :d)';
            }
            $pPar['d'] = $ctxId;
            $docLocs = '(SELECT location_id FROM document_items WHERE document_id = :d2
                         UNION SELECT target_location_id FROM document_items WHERE document_id = :d3)';
            if (doc_type_dir((string)$doc['doc_type']) === 'in') {
                $lOrder = '(l.id IN ' . $docLocs . ') DESC, ';   // pri príjme sa ukladá kamkoľvek
            } elseif ($canAdd($doc)) {
                $lOrder = '(l.id IN ' . $docLocs . ') DESC, ';
                $lWhere .= ' AND (l.id IN ' . $docLocs . ' OR l.id IN (SELECT location_id FROM stock_items
                              WHERE company_id = :lc AND warehouse_id = :lw AND quantity > 0))';
                $lPar['lc'] = $cid;
                $lPar['lw'] = $whId;
            } else {
                $lWhere .= ' AND l.id IN ' . $docLocs;
            }
            $lPar['d2'] = $ctxId;
            $lPar['d3'] = $ctxId;
            $scope = 'doklad';
        } elseif ($ctx === 'stock') {
            $pWhere .= ' AND p.id IN (SELECT product_id FROM stock_items WHERE company_id = :sc AND warehouse_id = :sw
                                       AND quantity > 0)';
            $pPar['sc'] = $cid;
            $pPar['sw'] = $whId;
            $scope = 'zásoba';
        }

        $out = [];
        if ($kind !== 'product') {
            foreach (DB::all("SELECT l.code, l.name FROM locations l WHERE $lWhere
                                AND (l.code LIKE :l OR l.name LIKE :l2)
                              ORDER BY {$lOrder}(l.code LIKE :p) DESC, l.code LIMIT 20",
                             $lPar + ['l' => $like, 'l2' => $like, 'p' => $pre]) as $r) {
                $out[] = ['kind' => 'location', 'code' => (string)$r['code'],
                          'title' => 'Regál ' . $r['code'], 'sub' => (string)($r['name'] ?? '')];
            }
        }
        if ($kind !== 'location') {
            foreach (DB::all("SELECT p.code, p.name, p.ean, u.code AS unit FROM products p JOIN units u ON u.id = p.unit_id
                               WHERE $pWhere AND (p.code LIKE :l OR p.name LIKE :l2 OR p.ean LIKE :l3)
                               ORDER BY {$pOrder}(p.code LIKE :p) DESC, p.code LIMIT 25",
                             $pPar + ['l' => $like, 'l2' => $like, 'l3' => $like, 'p' => $pre]) as $r) {
                $out[] = ['kind' => 'product', 'code' => (string)$r['code'], 'title' => $r['code'] . ' – ' . $r['name'],
                          'sub' => ($r['ean'] ? 'EAN ' . $r['ean'] . ' · ' : '') . $r['unit']];
            }
        }
        api_out(['ok' => true, 'rows' => $out, 'scope' => $scope]);

    case 'lookup_used':
        $need('MAN');
        Audit::log('SCANNER', 0, 'MANUAL_CODE', 'Ručne zadaný kód ' . mb_substr(post_str('code'), 0, 60)
                   . ' (' . mb_substr(post_str('where'), 0, 40) . ')', $cid);
        api_out(['ok' => true]);

    /* ======================= KONTROLA ======================= */
    case 'check':
        $need('KO');
        /* dôvod blokovania (karanténa, poškodené…) k riadku zásoby */
        $blockWhy = static function (int $siId) use ($cid): string {
            $si = DB::one('SELECT warehouse_id, product_id, location_id, batch_no FROM stock_items WHERE id = :i', ['i' => $siId]);
            if (!$si) {
                return '';
            }
            $kinds = ['QUARANTINE' => 'karanténa', 'DAMAGED' => 'poškodené', 'HOLD' => 'pozastavené',
                      'EXPIRED' => 'po exspirácii', 'RECALL' => 'stiahnuté'];
            $k = DB::all("SELECT DISTINCT kind FROM stock_blocks WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                            AND location_id = :l AND batch_no = :b AND status = 'ACTIVE'",
                         ['c' => $cid, 'w' => (int)$si['warehouse_id'], 'p' => (int)$si['product_id'],
                          'l' => (int)$si['location_id'], 'b' => (string)$si['batch_no']]);
            $t = array_map(static fn($x) => $kinds[$x['kind']] ?? strtolower((string)$x['kind']), $k);
            return $t ? ' (' . implode(', ', $t) . ')' : '';
        };
        $code = trim((string)($_GET['code'] ?? ''));
        $loc = scan_find_location($code);
        if ($loc) {
            $rows = DB::all(
                'SELECT si.id, si.quantity, si.reserved_quantity, si.blocked_quantity, si.batch_no,
                        p.code, p.name, u.code AS unit
                   FROM stock_items si JOIN products p ON p.id = si.product_id JOIN units u ON u.id = p.unit_id
                  WHERE si.company_id = :c AND si.warehouse_id = :w AND si.location_id = :l AND si.quantity <> 0
                  ORDER BY p.code', ['c' => $cid, 'w' => $whId, 'l' => (int)$loc['id']]);
            api_out(['ok' => true, 'kind' => 'location', 'title' => 'Lokácia ' . $loc['code'],
                     'rows' => array_map(static fn($r) => [
                         'si' => (int)$r['id'], 'title' => $r['code'] . ' – ' . $r['name'],
                         'sub' => ($r['batch_no'] !== '' ? 'šarža ' . $r['batch_no'] . ' · ' : '')
                                . ((float)$r['reserved_quantity'] > 0 ? 'odložené ' . fmt_qty($r['reserved_quantity']) . ' · ' : '')
                                . ((float)$r['blocked_quantity'] > 0 ? 'blokované ' . fmt_qty($r['blocked_quantity']) . $blockWhy((int)$r['id']) : ''),
                         'qty' => fmt_qty($r['quantity']) . ' ' . $r['unit']], $rows)]);
        }
        $prod = scan_find_product($code);
        if ($prod) {
            $rows = DB::all(
                'SELECT si.id, si.quantity, si.reserved_quantity, si.blocked_quantity, si.batch_no, l.code AS loc
                   FROM stock_items si LEFT JOIN locations l ON l.id = si.location_id
                  WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p AND si.quantity <> 0
                  ORDER BY l.code', ['c' => $cid, 'w' => $whId, 'p' => (int)$prod['id']]);
            api_out(['ok' => true, 'kind' => 'product', 'title' => $prod['code'] . ' – ' . $prod['name'],
                     'total' => fmt_qty(scan_total_qty((int)$prod['id'])) . ' ' . $prod['unit_code']
                              . ' · voľné ' . fmt_qty(scan_on_hand((int)$prod['id']))
                              . (($bl = scan_blocked_qty((int)$prod['id'])) > 0 ? ' · blokované ' . fmt_qty($bl) : '')
                              . (Stock::negativeOnCard((int)$prod['id']) ? ' · výdaj do mínusu povolený' : ''),
                     'rows' => array_map(static fn($r) => [
                         'si' => (int)$r['id'], 'title' => (string)($r['loc'] ?: 'bez lokácie'),
                         'sub' => ($r['batch_no'] !== '' ? 'šarža ' . $r['batch_no'] : '')
                                . ((float)$r['reserved_quantity'] > 0 ? ' odložené ' . fmt_qty($r['reserved_quantity']) : '')
                                . ((float)$r['blocked_quantity'] > 0 ? ' blokované ' . fmt_qty($r['blocked_quantity']) . $blockWhy((int)$r['id']) : ''),
                         'qty' => fmt_qty($r['quantity']) . ' ' . $prod['unit_code']], $rows)]);
        }
        $notFound($code, 'Kód ' . $code . ' nie je tovar ani lokácia na tomto sklade.');

    /* ======================= ZMENA UMIESTNENIA ======================= */
    case 'move_find':
        $need('PP');
        $code = trim((string)($_GET['code'] ?? ''));
        $prod = scan_find_product($code);
        $loc  = $prod ? null : scan_find_location($code);
        if (!$prod && !$loc) {
            $notFound($code, 'Kód ' . $code . ' nie je tovar ani lokácia.', false);
        }
        $rows = DB::all(
            'SELECT si.id, si.quantity, si.reserved_quantity, si.blocked_quantity, si.batch_no, l.code AS loc,
                    p.code, p.name, u.code AS unit
               FROM stock_items si JOIN products p ON p.id = si.product_id JOIN units u ON u.id = p.unit_id
               LEFT JOIN locations l ON l.id = si.location_id
              WHERE si.company_id = :c AND si.warehouse_id = :w AND si.quantity > 0 AND '
              . ($prod ? 'si.product_id = :x' : 'si.location_id = :x') . '
              ORDER BY l.code, p.code', ['c' => $cid, 'w' => $whId, 'x' => $prod ? (int)$prod['id'] : (int)$loc['id']]);
        if (!$rows) {
            api_err(($prod ? $prod['code'] . ' nie je na tomto sklade.' : 'Lokácia ' . $loc['code'] . ' je prázdna.'), 'empty');
        }
        api_out(['ok' => true, 'title' => $prod ? $prod['code'] . ' – ' . $prod['name'] : 'Lokácia ' . $loc['code'],
                 'rows' => array_map(static fn($r) => [
                     'si' => (int)$r['id'], 'loc' => (string)($r['loc'] ?: '—'), 'code' => (string)$r['code'],
                     'name' => (string)$r['name'], 'batch' => (string)$r['batch_no'], 'unit' => (string)$r['unit'],
                     'free' => api_num(max(0, (float)$r['quantity'] - (float)$r['reserved_quantity'] - (float)$r['blocked_quantity'])),
                     'blocked' => api_num($r['blocked_quantity']), 'reserved' => api_num($r['reserved_quantity']),
                     'qty' => api_num($r['quantity'])], $rows)]);

    case 'move':
        $need('PP');
        $si = DB::one('SELECT * FROM stock_items WHERE id = :i AND company_id = :c AND warehouse_id = :w',
                      ['i' => post_int('si'), 'c' => $cid, 'w' => $whId]);
        if (!$si) {
            api_err('Zdrojová zásoba už neexistuje.');
        }
        $to = scan_find_location(post_str('to'));
        if (!$to) {
            api_err('Cieľová lokácia ' . post_str('to') . ' na tomto sklade neexistuje.', 'location');
        }
        $res = Stock::relocate($cid, $whId, (int)$si['product_id'], (int)$si['location_id'], (int)$to['id'],
                               (string)$si['batch_no'], post_num('qty'), $uid, 'Skener');
        if (!$res['ok']) {
            api_err(api_txt((string)$res['message']));
        }
        api_out(['ok' => true, 'message' => api_txt((string)$res['message'])]);

    /* ======================= INVENTÚRA ======================= */
    case 'inv_list':
        $need('INV');
        $rows = DB::all("SELECT id, number, name, is_blind, status FROM inventories
                          WHERE company_id = :c AND warehouse_id = :w AND status IN ('OPEN','COUNTING')
                          ORDER BY id DESC", ['c' => $cid, 'w' => $whId]);
        api_out(['ok' => true, 'inventories' => array_map(static fn($r) => [
            'id' => (int)$r['id'], 'number' => (string)$r['number'], 'name' => (string)$r['name'],
            'blind' => (int)$r['is_blind'] === 1], $rows)]);

    case 'inv_open':
        $need('INV');
        $id = post_int('inv_id');
        $row = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c AND warehouse_id = :w
                          AND status IN ('OPEN','COUNTING')", ['i' => $id, 'c' => $cid, 'w' => $whId]);
        if (!$row) {
            api_err('Inventúra nie je dostupná.');
        }
        if (!(int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE inventory_id = :i', ['i' => $id], 0)) {
            try {
                Inventory::generateItems($id);
            } catch (Throwable $e) {
                api_err('Nepodarilo sa pripraviť inventúru: ' . $e->getMessage());
            }
        }
        $tot = DB::one('SELECT COUNT(*) AS n, COALESCE(SUM(is_counted),0) AS c FROM inventory_items WHERE inventory_id = :i',
                       ['i' => $id]);
        api_out(['ok' => true, 'inv' => ['id' => $id, 'number' => (string)$row['number'], 'name' => (string)$row['name'],
                 'blind' => (int)$row['is_blind'] === 1, 'items' => (int)$tot['n'], 'counted' => (int)$tot['c'],
                 'recount' => Inventory::recountPending($id)]]);

    /* položky s rozdielom, ktoré treba prepočítať (druhý počet) */
    case 'inv_recount':
        $need('INV');
        $invId = (int)($_GET['inv_id'] ?? 0);
        $inv = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c AND warehouse_id = :w
                          AND status IN ('OPEN','COUNTING')", ['i' => $invId, 'c' => $cid, 'w' => $whId]);
        if (!$inv) {
            api_err('Inventúra už nie je otvorená.');
        }
        $w = ['ii.inventory_id = :i', 'ii.recount = 1'];
        $p = ['i' => $invId];
        $locF = (int)($_GET['location_id'] ?? 0);
        if ($locF > 0) {
            $w[] = 'ii.location_id = :l';
            $p['l'] = $locF;
        }
        $rows = DB::all(
            'SELECT ii.id, ii.location_id, ii.first_by, p.code, p.name, u.code AS unit, l.code AS loc
               FROM inventory_items ii JOIN products p ON p.id = ii.product_id JOIN units u ON u.id = p.unit_id
               LEFT JOIN locations l ON l.id = ii.location_id
              WHERE ' . implode(' AND ', $w) . ' LIMIT 1000', $p);
        usort($rows, static fn($a, $b) => strnatcasecmp((string)$a['loc'], (string)$b['loc']) ?: strcmp($a['code'], $b['code']));
        $other = (int)$inv['recount_other'] === 1;
        api_out(['ok' => true, 'other' => $other,
                 'done' => (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE inventory_id = :i AND recount = 2', ['i' => $invId], 0),
                 'rows' => array_map(static fn($r) => [
                     'item_id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name'],
                     'unit' => (string)$r['unit'], 'loc' => (string)($r['loc'] ?? ''), 'location_id' => (int)$r['location_id'],
                     'mine' => (int)$r['first_by'] === $uid, 'blocked' => $other && (int)$r['first_by'] === $uid,
                 ], $rows)]);

    /* naskenovaný kód v inventúre: lokácia (zoznam na nej) alebo tovar */
    case 'inv_scan':
        $need('INV');
        $invId = post_int('inv_id');
        $inv = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c AND warehouse_id = :w
                          AND status IN ('OPEN','COUNTING')", ['i' => $invId, 'c' => $cid, 'w' => $whId]);
        if (!$inv) {
            api_err('Inventúra už nie je otvorená.');
        }
        $blind = (int)$inv['is_blind'] === 1;
        $code = trim(post_str('code'));
        $locId = post_int('location_id');
        $loc = scan_find_location($code);
        if ($loc) {
            $locId = (int)$loc['id'];
        }
        $items = static function (int $locId) use ($invId, $blind): array {
            return array_map(static fn($r) => [
                'item_id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name'],
                'unit' => (string)$r['unit'],
                /* na prepočítanie sa nič neukazuje – druhý počet nemá byť ovplyvnený prvým */
                'recount' => (int)($r['recount'] ?? 0) === 1,
                'counted' => (int)$r['is_counted'] === 1 && (int)($r['recount'] ?? 0) !== 1,
                'counted_qty' => (int)($r['recount'] ?? 0) === 1 ? 0 : api_num($r['counted_quantity']),
                'system_qty' => ($blind || (int)($r['recount'] ?? 0) === 1) ? null : api_num($r['system_quantity'])],
                DB::all('SELECT ii.*, p.code, p.name, u.code AS unit FROM inventory_items ii
                           JOIN products p ON p.id = ii.product_id JOIN units u ON u.id = p.unit_id
                          WHERE ii.inventory_id = :i AND ii.location_id = :l ORDER BY p.code',
                        ['i' => $invId, 'l' => $locId]));
        };
        if ($loc && ($e = Inventory::scopeError($inv, $locId, null))) {
            api_err($e, 'scope');
        }
        if ($loc) {
            api_out(['ok' => true, 'kind' => 'location', 'location_id' => $locId, 'loc' => (string)$loc['code'],
                     'items' => $items($locId)]);
        }
        $prod = scan_find_product($code);
        if ($locId <= 0) {
            if (!$prod) {
                $notFound($code, 'Kód ' . $code . ' nebol nájdený.', false);
            }
            api_err('Najprv naskenujte lokáciu (regál).', 'needloc');
        }
        if (!$prod) {
            $notFound($code, 'Kód ' . $code . ' nebol nájdený.');
        }
        $item = DB::one('SELECT ii.*, u.code AS unit FROM inventory_items ii JOIN products p ON p.id = ii.product_id
                           JOIN units u ON u.id = p.unit_id
                          WHERE ii.inventory_id = :i AND ii.product_id = :p AND ii.location_id = :l LIMIT 1',
                        ['i' => $invId, 'p' => (int)$prod['id'], 'l' => $locId]);
        if (!$item && ($e = Inventory::scopeError($inv, null, (int)$prod['id']))) {
            api_err($e, 'scope');
        }
        $pack = (float)($prod['scanned_factor'] ?? 0);
        $rc = $item && (int)($item['recount'] ?? 0) === 1;
        if ($item && $pack > 0 && !$rc) {
            DB::q('UPDATE inventory_items SET counted_quantity = counted_quantity + :q, is_counted = 1,
                          counted_by = :u, counted_at = NOW() WHERE id = :i',
                  ['q' => $pack, 'u' => $uid, 'i' => (int)$item['id']]);
            api_out(['ok' => true, 'kind' => 'packed', 'message' => $prod['code'] . ' +' . fmt_qty($pack, 0)
                     . ' (1× ' . ($prod['scanned_unit'] ?? 'balenie') . ')', 'items' => $items($locId)]);
        }
        api_out(['ok' => true, 'kind' => $item ? 'item' : 'extra',
                 'item_id' => $item ? (int)$item['id'] : 0, 'product_id' => (int)$prod['id'],
                 'code' => (string)$prod['code'], 'name' => (string)$prod['name'], 'unit' => (string)$prod['unit_code'],
                 'counted_qty' => ($item && !$rc) ? api_num($item['counted_quantity']) : 0,
                 'counted' => $item && !$rc ? (int)$item['is_counted'] === 1 : false,
                 'recount' => $rc,
                 'system_qty' => ($item && !$blind && !$rc) ? api_num($item['system_quantity']) : null]);

    /* postup Tovar → množstvo → regál: 1) tovar */
    case 'inv_product':
        $need('INV');
        $prod = scan_find_product(trim(post_str('code')));
        if (!$prod) {
            if (scan_find_location(trim(post_str('code')))) {
                api_err('To je regál – najprv naskenujte tovar.', 'needprod');
            }
            $notFound(post_str('code'), 'Kód ' . post_str('code') . ' nebol nájdený.', true, false);
        }
        if (post_int('inv_id') > 0) {
            $inv = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c AND warehouse_id = :w
                              AND status IN ('OPEN','COUNTING')", ['i' => post_int('inv_id'), 'c' => $cid, 'w' => $whId]);
            if (!$inv) {
                api_err('Inventúra už nie je otvorená.');
            }
            if ($e = Inventory::scopeError($inv, null, (int)$prod['id'])) {
                api_err($e, 'scope');
            }
        }
        api_out(['ok' => true, 'product_id' => (int)$prod['id'], 'code' => (string)$prod['code'],
                 'name' => (string)$prod['name'], 'unit' => (string)$prod['unit_code'],
                 'pack' => (float)($prod['scanned_factor'] ?? 0)]);

    /* postup Tovar → množstvo → regál: 3) regál – pripočíta k spočítanému na regáli */
    case 'inv_put':
        $need('INV');
        $invId = post_int('inv_id');
        $inv = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c AND warehouse_id = :w
                          AND status IN ('OPEN','COUNTING')", ['i' => $invId, 'c' => $cid, 'w' => $whId]);
        if (!$inv) {
            api_err('Inventúra už nie je otvorená.');
        }
        $loc = scan_find_location(trim(post_str('loc')));
        if (!$loc) {
            api_err('Regál ' . post_str('loc') . ' na tomto sklade neexistuje.', 'location');
        }
        $pid = post_int('product_id');
        $prod = DB::one('SELECT p.*, u.code AS unit_code FROM products p JOIN units u ON u.id = p.unit_id
                          WHERE p.id = :i AND p.company_id = :c AND p.is_active = 1', ['i' => $pid, 'c' => $cid]);
        $qty = post_num('qty');
        if (!$prod) {
            api_err('Tovar neexistuje alebo je vyradený.', 'notfound');
        }
        if ($qty <= 0) {
            api_err('Množstvo musí byť väčšie ako 0.');
        }
        if ($e = Inventory::scopeError($inv, (int)$loc['id'], $pid)) {
            api_err($e, 'scope');
        }
        if (!scan_token_consume(post_str('token'))) {
            api_out(['ok' => true, 'message' => 'Už zapísané.']);
        }
        $item = DB::one('SELECT * FROM inventory_items WHERE inventory_id = :i AND product_id = :p AND location_id = :l
                          ORDER BY (batch_no = \'\') DESC, id LIMIT 1',
                        ['i' => $invId, 'p' => $pid, 'l' => (int)$loc['id']]);
        try {
            if ($item) {
                $fresh = (int)$item['is_counted'] !== 1 || (int)($item['recount'] ?? 0) === 1;
                $total = ($fresh ? 0.0 : (float)$item['counted_quantity']) + $qty;
                Inventory::saveCount((int)$item['id'], $total, $uid, 'Skener', true);
            } else {
                $sys = (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM stock_items WHERE company_id = :c
                                         AND warehouse_id = :w AND product_id = :p AND location_id = :l',
                                      ['c' => $cid, 'w' => $whId, 'p' => $pid, 'l' => (int)$loc['id']], 0.0);
                $newId = DB::insert('inventory_items', [
                    'inventory_id' => $invId, 'product_id' => $pid, 'location_id' => (int)$loc['id'], 'batch_no' => '',
                    'system_quantity' => $sys, 'counted_quantity' => 0, 'difference_quantity' => 0,
                    'unit_price' => (float)$prod['purchase_price'], 'difference_value' => 0, 'is_counted' => 0,
                ]);
                $total = $qty;
                Inventory::saveCount($newId, $qty, $uid, $sys > 0 ? 'Skener' : 'Skener – nájdené navyše');
            }
        } catch (Throwable $e) {
            api_err(api_txt($e->getMessage()));
        }
        $sysHere = (float)DB::val('SELECT system_quantity FROM inventory_items WHERE inventory_id = :i AND product_id = :p
                                     AND location_id = :l ORDER BY id LIMIT 1', ['i' => $invId, 'p' => $pid, 'l' => (int)$loc['id']], 0.0);
        api_out(['ok' => true, 'message' => $prod['code'] . ' → regál ' . $loc['code'] . ': +' . fmt_qty($qty)
                 . ' (spolu ' . fmt_qty($total) . ' ' . $prod['unit_code'] . ')'
                 . ($total > $sysHere + 0.0000001 && !$blindInv($invId) ? $foundHint($invId, $pid, (int)$loc['id']) : '')]);

    /* čo už je v inventúre spočítané – na kontrolu a opravu */
    case 'inv_counted':
        $need('INV');
        $invId = (int)($_GET['inv_id'] ?? 0);
        $inv = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c AND warehouse_id = :w
                          AND status IN ('OPEN','COUNTING')", ['i' => $invId, 'c' => $cid, 'w' => $whId]);
        if (!$inv) {
            api_err('Inventúra už nie je otvorená.');
        }
        $blind = (int)$inv['is_blind'] === 1;
        $q = trim((string)($_GET['q'] ?? ''));
        $w = ['ii.inventory_id = :i', 'ii.is_counted = 1'];
        $p = ['i' => $invId];
        if (!empty($_GET['mine'])) {
            $w[] = 'ii.counted_by = :u';
            $p['u'] = $uid;
        }
        if ($q !== '') {
            $w[] = '(p.code LIKE :q OR p.name LIKE :q2 OR l.code LIKE :q3 OR p.ean = :q4)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $p += ['q' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $q];
        }
        $rows = DB::all(
            'SELECT ii.id, ii.counted_quantity, ii.system_quantity, ii.counted_at, ii.location_id,
                    p.code, p.name, u.code AS unit, l.code AS loc, us.full_name AS who
               FROM inventory_items ii
               JOIN products p ON p.id = ii.product_id
               JOIN units u ON u.id = p.unit_id
               LEFT JOIN locations l ON l.id = ii.location_id
               LEFT JOIN users us ON us.id = ii.counted_by
              WHERE ' . implode(' AND ', $w) . '
              ORDER BY ii.counted_at DESC, ii.id DESC LIMIT 300', $p);
        api_out(['ok' => true, 'rows' => array_map(static fn($r) => [
            'item_id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name'],
            'unit' => (string)$r['unit'], 'loc' => (string)($r['loc'] ?? ''), 'location_id' => (int)$r['location_id'],
            'counted_qty' => api_num($r['counted_quantity']),
            'system_qty' => $blind ? null : api_num($r['system_quantity']),
            'who' => (string)($r['who'] ?? ''), 'at' => fmt_datetime((string)$r['counted_at']),
        ], $rows)]);

    /* zrušiť spočítanie (napr. omylom naskenovaný tovar) */
    case 'inv_uncount':
        $need('INV');
        $invId = post_int('inv_id');
        $item = DB::one("SELECT ii.* FROM inventory_items ii JOIN inventories i ON i.id = ii.inventory_id
                          WHERE ii.id = :it AND i.id = :i AND i.company_id = :c AND i.warehouse_id = :w
                            AND i.status IN ('OPEN','COUNTING')",
                        ['it' => post_int('item_id'), 'i' => $invId, 'c' => $cid, 'w' => $whId]);
        if (!$item) {
            api_err('Položka už nie je v otvorenej inventúre.');
        }
        if ((float)$item['system_quantity'] == 0.0 && str_contains((string)$item['note'], 'nájdené navyše')) {
            /* nález pridaný skenerom – riadok sa odstráni celý */
            DB::q('DELETE FROM inventory_items WHERE id = :i', ['i' => (int)$item['id']]);
        } else {
            DB::q("UPDATE inventory_items SET counted_quantity = 0, difference_quantity = 0, difference_value = 0,
                          is_counted = 0, counted_by = NULL, counted_at = NULL, note = ''
                    WHERE id = :i", ['i' => (int)$item['id']]);
        }
        Audit::log('INVENTORY', $invId, 'UNCOUNT', 'Skener – zrušené spočítanie riadku ' . (int)$item['id']);
        api_out(['ok' => true, 'message' => 'Spočítanie zrušené.']);

    case 'inv_count':
        $need('INV');
        $invId = post_int('inv_id');
        $inv = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c AND warehouse_id = :w
                          AND status IN ('OPEN','COUNTING')", ['i' => $invId, 'c' => $cid, 'w' => $whId]);
        if (!$inv) {
            api_err('Inventúra už nie je otvorená.');
        }
        if (!scan_token_consume(post_str('token'))) {
            api_out(['ok' => true, 'message' => 'Už zapísané.']);
        }
        $qty = post_num('qty');
        if ($qty < 0) {
            api_err('Množstvo nesmie byť záporné.');
        }
        $itemId = post_int('item_id');
        if ($itemId > 0) {
            if (!(int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE id = :i AND inventory_id = :inv',
                              ['i' => $itemId, 'inv' => $invId], 0)) {
                api_err('Položka nepatrí tejto inventúre.');
            }
            try {
                Inventory::saveCount($itemId, $qty, $uid, 'Skener', true);
            } catch (Throwable $e) {
                api_err(api_txt($e->getMessage()));
            }
            $it = DB::one('SELECT product_id, location_id, system_quantity FROM inventory_items WHERE id = :i', ['i' => $itemId]);
            $hint = ($it && $qty > (float)$it['system_quantity'] + 0.0000001 && !$blindInv($invId))
                ? $foundHint($invId, (int)$it['product_id'], (int)$it['location_id']) : '';
            api_out(['ok' => true, 'message' => 'Zapísané: ' . fmt_qty($qty, 0) . $hint]);
        }
        /* tovar navyše – nový riadok inventúry na lokácii */
        $pid = post_int('product_id');
        $locId = post_int('location_id');
        $prod = DB::one('SELECT * FROM products WHERE id = :i AND company_id = :c AND is_active = 1',
                        ['i' => $pid, 'c' => $cid]);
        if (!$prod) {
            api_err('Tovar neexistuje alebo je vyradený.', 'notfound');
        }
        if ($qty <= 0) {
            api_err('Množstvo musí byť väčšie ako 0.');
        }
        if (!(int)DB::val('SELECT COUNT(*) FROM locations WHERE id = :l AND warehouse_id = :w AND is_active = 1',
                          ['l' => $locId, 'w' => $whId], 0)) {
            api_err('Regál na tomto sklade neexistuje alebo je vyradený.', 'location');
        }
        if ($e = Inventory::scopeError($inv, $locId, $pid)) {
            api_err($e, 'scope');
        }
        $sys = (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM stock_items WHERE company_id = :c
                                 AND warehouse_id = :w AND product_id = :p AND location_id = :l',
                              ['c' => $cid, 'w' => $whId, 'p' => $pid, 'l' => $locId], 0.0);
        try {
            $newId = DB::insert('inventory_items', [
                'inventory_id' => $invId, 'product_id' => $pid, 'location_id' => $locId, 'batch_no' => '',
                'system_quantity' => $sys, 'counted_quantity' => 0, 'difference_quantity' => 0,
                'unit_price' => (float)$prod['purchase_price'], 'difference_value' => 0, 'is_counted' => 0,
            ]);
            Inventory::saveCount($newId, $qty, $uid, 'Skener – nájdené navyše');
        } catch (Throwable $e) {
            api_err('Nepodarilo sa doplniť: ' . api_txt($e->getMessage()));
        }
        api_out(['ok' => true, 'message' => $prod['code'] . ' zapísané ako nález: ' . fmt_qty($qty, 0)
                 . ($blindInv($invId) ? ' · pri uzavretí sa presunie z regála, kde ho systém vedie'
                    : $foundHint($invId, $pid, $locId))]);
}

api_err('Neznáma požiadavka.', 'request', 400);
