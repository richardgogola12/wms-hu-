<?php
declare(strict_types=1);

/**
 * Licenčný portál predajcu WMS – spoločné funkcie.
 *
 * Portál je samostatná aplikácia (vlastná databáza, vlastná doména).
 * Drží súkromný kľúč, ktorým podpisuje licenčné kódy a odpovede na
 * hlásenia inštalácií. Kľúč nesmie nikdy opustiť tento server.
 */
mb_internal_encoding('UTF-8');
date_default_timezone_set('Europe/Bratislava');

const PORTAL_ROOT = __DIR__ . '/..';

$cfgFile = PORTAL_ROOT . '/config.php';
if (!is_file($cfgFile) && !defined('PORTAL_INSTALLER')) {
    if (str_contains(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '/api/')) {
        http_response_code(503);
        exit('{"error":"not installed"}');
    }
    header('Location: install.php');
    exit;
}
$PCFG = is_file($cfgFile) ? require $cfgFile : [];
require __DIR__ . '/installer.php';
require __DIR__ . '/updater.php';
require __DIR__ . '/reset.php';

function pcfg(string $path, $default = null)
{
    global $PCFG;
    $v = $PCFG;
    foreach (explode('.', $path) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) {
            return $default;
        }
        $v = $v[$k];
    }
    return $v;
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/* ============================== DATABÁZA ============================== */
function pdb(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $d = pcfg('db');
        $pdo = new PDO('mysql:host=' . $d['host'] . ';port=' . (int)($d['port'] ?? 3306) . ';dbname=' . $d['name'] . ';charset=utf8mb4',
                       $d['user'], $d['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                                                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                                                PDO::ATTR_EMULATE_PREPARES => true]);
    }
    return $pdo;
}

function q(string $sql, array $p = []): PDOStatement
{
    $st = pdb()->prepare($sql);
    $st->execute($p);
    return $st;
}

function qall(string $sql, array $p = []): array
{
    return q($sql, $p)->fetchAll();
}

function qone(string $sql, array $p = []): ?array
{
    $r = q($sql, $p)->fetch();
    return $r ?: null;
}

function qval(string $sql, array $p = [], $d = null)
{
    $r = q($sql, $p)->fetchColumn();
    return $r === false || $r === null ? $d : $r;
}

function qins(string $table, array $data): int
{
    $k = array_keys($data);
    q('INSERT INTO ' . $table . ' (' . implode(',', $k) . ') VALUES (:' . implode(',:', $k) . ')', $data);
    return (int)pdb()->lastInsertId();
}

function setting(string $k, string $d = ''): string
{
    try {
        $v = qval('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
    } catch (Throwable) {
        $v = null;
    }
    return $v === null ? $d : (string)$v;
}

function setting_set(string $k, string $v): void
{
    q('INSERT INTO settings (skey, svalue) VALUES (:k, :v) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', ['k' => $k, 'v' => $v]);
}

/* ============================== PRIHLÁSENIE ============================== */
function portal_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Bezpečnostné hlavičky – portál sa nedá vložiť do cudzej stránky, nič z cudzích serverov. */
function portal_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; "
         . "img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'");
    header('Cache-Control: no-store');
    if (portal_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/** IP adresa klienta (za proxy len ak je proxy v config.php uvedená ako dôveryhodná). */
function client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (in_array($ip, (array)pcfg('trusted_proxies', []), true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return substr($ip, 0, 45);
}

/**
 * Správu portálu smú otvoriť len povolené adresy (ak sú v config.php
 * nastavené v 'admin_ips'). Hlásenie inštalácií (api/) to neobmedzuje.
 */
function portal_ip_guard(): void
{
    $allow = (array)pcfg('admin_ips', []);
    if ($allow && !in_array(client_ip(), $allow, true)) {
        http_response_code(403);
        exit('Prístup z tejto adresy nie je povolený.');
    }
}

function portal_session(): void
{
    portal_headers();
    portal_ip_guard();
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_name(portal_https() ? '__Host-WMSPORTAL' : 'WMSPORTAL');
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'path' => '/', 'secure' => portal_https()]);
        session_start();
    }
    /* nečinnosť 30 minút alebo 12 hodín od prihlásenia = odhlásenie */
    if (!empty($_SESSION['admin_id'])) {
        $now = time();
        if ($now - (int)($_SESSION['seen'] ?? $now) > 1800 || $now - (int)($_SESSION['login_at'] ?? $now) > 43200) {
            $_SESSION = [];
            session_regenerate_id(true);
            flash('err', 'Boli ste odhlásený po nečinnosti.');
        } else {
            $_SESSION['seen'] = $now;
        }
    }
}

/* ---------- obmedzenie pokusov o prihlásenie (v databáze – nedá sa obísť zmazaním cookie) ---------- */
function login_blocked(string $user): bool
{
    portal_upgrade();
    try {
        $n = (int)qval('SELECT COUNT(*) FROM login_attempts WHERE ok = 0 AND at > :t AND (ip = :ip OR username = :u)',
                       ['t' => date('Y-m-d H:i:s', time() - 900), 'ip' => client_ip(), 'u' => mb_substr($user, 0, 60)], 0);
    } catch (Throwable) {
        return false;
    }
    return $n >= 5;
}

function login_record(string $user, bool $ok): void
{
    try {
        q('INSERT INTO login_attempts (ip, username, ok, at) VALUES (:ip, :u, :ok, :t)',
          ['ip' => client_ip(), 'u' => mb_substr($user, 0, 60), 'ok' => $ok ? 1 : 0, 't' => date('Y-m-d H:i:s')]);
        if (random_int(1, 50) === 1) {
            q('DELETE FROM login_attempts WHERE at < :t', ['t' => date('Y-m-d H:i:s', time() - 86400 * 30)]);
        }
    } catch (Throwable) {
    }
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}

function csrf_check(): void
{
    $s = (string)($_SESSION['csrf'] ?? '');
    /* prázdny token v relácii aj vo formulári sa nesmie „zhodovať" */
    if ($s === '' || !hash_equals($s, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Formulár vypršal – obnovte stránku.');
    }
}

function flash(string $t, string $m): void
{
    $_SESSION['flash'][] = [$t, $m];
}

function go(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/* ============================== PODPIS ============================== */

function private_key()
{
    $path = (string)pcfg('private_key', PORTAL_ROOT . '/storage/private.pem');
    if (!is_file($path)) {
        throw new RuntimeException('Chýba súkromný kľúč (' . $path . '). Nahrajte ho podľa README.');
    }
    $k = openssl_pkey_get_private((string)file_get_contents($path));
    if ($k === false) {
        throw new RuntimeException('Súkromný kľúč sa nedá načítať.');
    }
    return $k;
}

/** Odtlačok kľúča, ktorý pozná WMS (src/license_key.php) – portál s iným kľúčom vydá kódy, ktoré WMS odmietne. */
const WMS_KEY_FINGERPRINT = '9259:f656:8bc4:a0f2';

/** Odtlačok verejnej časti súkromného kľúča portálu (alebo zadaného kľúča). */
function key_fingerprint($key = null): string
{
    $pem = (string)(openssl_pkey_get_details($key ?? private_key())['key'] ?? '');
    $der = (string)base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem) ?? '');
    return implode(':', str_split(substr(hash('sha256', $der), 0, 16), 4));
}

function b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function sign(string $msg): string
{
    if (!openssl_sign($msg, $sig, private_key(), OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Podpis sa nepodaril.');
    }
    return $sig;
}

/* ============================== LICENCIE ============================== */

/** Moduly – musia sedieť s WMS (src/license.php, License::MODULES). */
const MODULES = [
    'CORE'       => ['Základ', 'Číselníky, príjem, výdaj, prevodky, stav skladu, pohyby, lokácie, import, správa používateľov'],
    'SCANNER'    => ['Skener', 'Aplikácia pre Android a skener v prehliadači'],
    'INVENTORY'  => ['Inventúra', 'Inventúry, prepočítanie rozdielov, inventúra v skeneri'],
    'PURCHASE'   => ['Nákup', 'Objednávky u dodávateľa, návrh objednávky, cenník dodávateľov'],
    'SALES'      => ['Predaj', 'Odberateľské objednávky, rezervácie'],
    'EXPEDITION' => ['Expedícia', 'Zásielky, prepravcovia, vlnové vychystávanie, palety a SSCC'],
    'QUALITY'    => ['Kvalita', 'Reklamácie a vratky, blokovaná zásoba, sériové čísla'],
    'KITS'       => ['Súpravy', 'Kompletizácia a rozobratie súprav'],
    'PRICING'    => ['Cenníky a meny', 'Cenové hladiny, cenníky, meny a kurzy'],
    'REPORTS'    => ['Prehľady', 'Analýzy, obrátkovosť, ležiaky, ABC, hodnota zásob'],
    'ACCOUNTING' => ['Účtovníctvo', 'Export do účtovníctva, uzávierka obdobia'],
];

/** Ďalšie číslo licencie: WMS-2026-0001. */
function next_license_number(): string
{
    $y = date('Y');
    $last = (string)qval("SELECT number FROM licenses WHERE number LIKE :p ORDER BY number DESC LIMIT 1", ['p' => 'WMS-' . $y . '-%'], '');
    /* po resete portálu sa pokračuje v číslovaní – vydané čísla sa nesmú opakovať */
    $kept = trim((string)@file_get_contents(LAST_NUMBER_FILE));
    if (str_starts_with($kept, 'WMS-' . $y . '-') && $kept > $last) {
        $last = $kept;
    }
    $n = $last !== '' ? (int)substr($last, -4) + 1 : 1;
    return sprintf('WMS-%s-%04d', $y, $n);
}

const LAST_NUMBER_FILE = PORTAL_ROOT . '/storage/last_license.txt';

function remember_license_number(): void
{
    $last = (string)qval('SELECT MAX(number) FROM licenses', [], '');
    if ($last > trim((string)@file_get_contents(LAST_NUMBER_FILE)) && @file_put_contents(LAST_NUMBER_FILE, $last) === false) {
        throw new RuntimeException('Do priečinka storage/ sa nedá zapisovať.');
    }
}

/* ============================== POČET INŠTALÁCIÍ ============================== */

/*
 * installs.slot – má inštalácia miesto v licencii?
 *   ok     áno
 *   over   nie, počet je vyčerpaný; dostane ho sama pri ďalšom hlásení, keď sa uvoľní
 *   off    uvoľnil ju predajca v portáli; sama sa už nevráti
 *   gone   odinštalovaná (úplný reset systému); miesto nezaberá
 */
const SLOT_LABELS = ['ok' => 'Povolená', 'over' => 'Odmietnutá – počet je vyčerpaný', 'off' => 'Uvoľnená predajcom', 'gone' => 'Odinštalovaná'];

/**
 * Pridelí nahlásenej inštalácii miesto v licencii (alebo nie). Vráti stav.
 * Ide pod zámkom licencie – dve inštalácie naraz nedostanú obe posledné miesto.
 */
function assign_slot(int $licenseId, int $installRow, bool $uninstall = false): string
{
    $pdo = pdb();
    $pdo->beginTransaction();
    try {
        $max = (int)qval('SELECT max_installs FROM licenses WHERE id = :i FOR UPDATE', ['i' => $licenseId], 0);
        $slot = (string)qval('SELECT slot FROM installs WHERE id = :i', ['i' => $installRow], '');
        if ($uninstall) {
            $new = $slot === 'off' ? 'off' : 'gone';
        } elseif ($slot === 'ok' || $slot === 'off') {
            $new = $slot;
        } else {
            $used = (int)qval("SELECT COUNT(*) FROM installs WHERE license_id = :l AND slot = 'ok'", ['l' => $licenseId], 0);
            $new = $max <= 0 || $used < $max ? 'ok' : 'over';
        }
        if ($new !== $slot) {
            q('UPDATE installs SET slot = :s WHERE id = :i', ['s' => $new, 'i' => $installRow]);
        }
        $pdo->commit();
        return $new;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Text pre zákazníka, ktorého inštalácia nemá miesto. */
function limit_message(array $lic, string $slot): string
{
    $c = array_filter([setting('seller_name'), setting('seller_phone'), setting('seller_email')]);
    $max = (int)$lic['max_installs'];
    return ($slot === 'off' ? 'Predajca túto inštaláciu z licencie uvoľnil. '
                            : 'Licencia dovoľuje ' . $max . ' ' . ($max === 1 ? 'inštaláciu' : ($max < 5 ? 'inštalácie' : 'inštalácií'))
                              . ' a počet je vyčerpaný. ')
         . 'Ak ste systém preinštalovali alebo presunuli na iný počítač, požiadajte predajcu o uvoľnenie starej inštalácie'
         . ($c ? ': ' . implode(', ', $c) : '') . '.';
}

/** Vyrobí podpísaný licenčný kód z riadku licencie a zákazníka. */
function make_code(array $lic, array $cust): string
{
    $srv = rtrim((string)pcfg('portal_url', ''), '/');
    if ($srv === '' || str_contains($srv, 'vasafirma.sk')) {
        throw new RuntimeException('V config.php portálu nastavte portal_url na skutočnú adresu portálu '
            . '(napr. https://rgogola-wms.eu/licencie) – dostane ju každá licencia a inštalácie sa na ňu hlásia.');
    }
    $mods = array_values(array_unique(array_merge(['CORE'], (array)json_decode((string)$lic['modules'], true))));
    $data = [
        'v' => 1, 'lic' => $lic['number'], 'cust' => $cust['name'], 'mod' => $mods,
        'users' => (int)$lic['max_users'], 'scanners' => (int)$lic['max_scanners'],
        'warehouses' => (int)$lic['max_warehouses'], 'companies' => (int)$lic['max_companies'],
        'until' => $lic['valid_until'] ?: null, 'domain' => (string)$lic['domain'],
        'srv' => rtrim((string)pcfg('portal_url', ''), '/'), 'issued' => date('Y-m-d'), 'rev' => (int)$lic['revision'],
    ];
    $body = 'WMS1.' . b64u((string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $body . '.' . b64u(sign($body));
}

/* ============================== DÔKAZ VLASTNÍCTVA ============================== */

/** Obsah kódu WMS1.… (bez overenia podpisu – na to je code_proves). */
function code_data(string $code): array
{
    $code = preg_replace('/\s+/', '', $code) ?? '';
    if (!preg_match('/^WMS1\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]+$/', $code, $m)) {
        return [];
    }
    $d = json_decode((string)base64_decode(strtr($m[1], '-_', '+/') . str_repeat('=', (4 - strlen($m[1]) % 4) % 4)), true);
    return is_array($d) ? $d : [];
}

/**
 * Obnoví licenciu z kódu, ktorý poslala inštalácia (portál ju po resete
 * nepozná, ale kód je podpísaný naším kľúčom – vydal ho teda tento portál).
 * Zákazník sa nájde podľa názvu, inak sa založí. Vracia ID licencie.
 */
function adopt_license(string $code, int $adminId): int
{
    $d = code_data($code);
    $num = (string)($d['lic'] ?? '');
    if (!preg_match('/^WMS-\d{4}-\d{4}$/', $num) || !code_proves($code, $num)) {
        throw new RuntimeException('Kód nemá platný podpis tohto portálu – licenciu z neho nemožno obnoviť.');
    }
    if (qval('SELECT id FROM licenses WHERE number = :n', ['n' => $num])) {
        throw new RuntimeException('Licencia ' . $num . ' už v portáli je.');
    }
    $cname = trim((string)($d['cust'] ?? '')) ?: 'Zákazník licencie ' . $num;
    $cid = (int)qval('SELECT id FROM customers WHERE name = :n ORDER BY id LIMIT 1', ['n' => $cname], 0)
        ?: qins('customers', ['name' => mb_substr($cname, 0, 200), 'note' => 'Obnovené z licenčného kódu ' . $num]);
    $mods = array_values(array_filter((array)($d['mod'] ?? []), static fn($m) => is_string($m) && isset(MODULES[$m])));
    $until = is_string($d['until'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['until']) ? $d['until'] : null;
    $issued = is_string($d['issued'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['issued']) ? $d['issued'] : date('Y-m-d');
    $id = qins('licenses', [
        'number' => $num, 'customer_id' => $cid, 'modules' => json_encode($mods),
        'max_users' => (int)($d['users'] ?? 0), 'max_scanners' => (int)($d['scanners'] ?? 0),
        'max_warehouses' => (int)($d['warehouses'] ?? 0), 'max_companies' => (int)($d['companies'] ?? 1),
        'max_installs' => 1, 'valid_until' => $until, 'domain' => mb_substr((string)($d['domain'] ?? ''), 0, 120),
        'sold_at' => $issued, 'revision' => max(1, (int)($d['rev'] ?? 1)), 'code' => preg_replace('/\s+/', '', $code) ?? $code,
        'note' => 'Obnovené z kódu inštalácie (portál licenciu po resete nepoznal). Skontrolujte cenu, zákazníka a počet inštalácií.',
        'created_by' => $adminId ?: null,
    ]);
    if ($num > trim((string)@file_get_contents(LAST_NUMBER_FILE))) {
        @file_put_contents(LAST_NUMBER_FILE, $num);       /* nové čísla pokračujú za obnovenou licenciou */
    }
    /* inštalácie s týmto číslom patria odteraz k licencii; miesta sa rozdelia podľa poradia */
    q("UPDATE installs SET license_id = :l, slot = '', lic_code = NULL WHERE lic_number = :n", ['l' => $id, 'n' => $num]);
    foreach (qall('SELECT id FROM installs WHERE license_id = :l ORDER BY last_seen DESC, id', ['l' => $id]) as $r) {
        assign_slot($id, (int)$r['id']);
    }
    return $id;
}

/**
 * Patrí kód (WMS1.…) k tejto licencii a vydal ho tento portál?
 * Hlásenie inštalácie musí poslať svoj platný kód – inak by ktokoľvek,
 * kto uhádne číslo licencie (WMS-2026-0001), dostal jej kód, alebo by
 * podvrhol falošnú inštaláciu.
 */
function code_proves(string $code, string $number): bool
{
    $code = preg_replace('/\s+/', '', $code) ?? '';
    if (strlen($code) > 8000 || !preg_match('/^WMS1\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $code, $m)) {
        return false;
    }
    $det = openssl_pkey_get_details(private_key());
    $pub = openssl_pkey_get_public((string)($det['key'] ?? ''));
    $b64 = static fn(string $x): string => (string)base64_decode(strtr($x, '-_', '+/') . str_repeat('=', (4 - strlen($x) % 4) % 4));
    if (!$pub || openssl_verify('WMS1.' . $m[1], $b64($m[2]), $pub, OPENSSL_ALGO_SHA256) !== 1) {
        return false;
    }
    $d = json_decode($b64($m[1]), true);
    return is_array($d) && hash_equals($number, (string)($d['lic'] ?? ''));
}

/**
 * Smie portál poslať zmenu na túto adresu? Len http(s), bez mena a hesla
 * v adrese a len na verejnú IP adresu – aby sa podvrhnutou adresou nedalo
 * dostať do vnútornej siete portálu (SSRF). Vracia [host, port, ip] alebo null.
 */
function push_target(string $url): ?array
{
    $u = parse_url($url);
    if (!is_array($u) || !in_array(strtolower((string)($u['scheme'] ?? '')), ['http', 'https'], true)
        || empty($u['host']) || isset($u['user']) || isset($u['pass']) || strlen($url) > 250) {
        return null;
    }
    if (strtolower((string)$u['scheme']) === 'http' && !pcfg('allow_http_push', true)) {
        return null;
    }
    $host = strtolower((string)$u['host']);
    $port = (int)($u['port'] ?? (strtolower((string)$u['scheme']) === 'https' ? 443 : 80));
    $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : (string)gethostbyname($host);
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return null;
    }
    $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    if (!$public && !pcfg('allow_private_push', false)) {
        return null;
    }
    return [$host, $port, $ip];
}

/* ============================== OKAMŽITÉ ODOSLANIE ZMENY ============================== */

/** Doplní do databázy portálu, čo pribudlo v novších verziách (dá sa volať opakovane). */
/**
 * Zapíše počty z hlásenia do denného súhrnu inštalácie (install_stats).
 * Len čísla – nič, čo by identifikovalo ľudí alebo tovar.
 */
function record_stats(string $installId, array $st, array $usage): void
{
    if (random_int(1, 200) === 1) {
        q('DELETE FROM install_stats WHERE day < :d', ['d' => date('Y-m-d', time() - 400 * 86400)]);   /* viac než rok netreba */
    }
    $i = static fn(string $k, int $max = 1000000): int => max(0, min($max, (int)($st[$k] ?? 0)));
    $live = (int)($usage['users'] ?? 0) + (int)($usage['scanners'] ?? 0);
    /* čas, keď niekto pracoval: od predošlého hlásenia (najviac 15 min) – v sekundách,
       hlásenia chodia aj každých pár sekúnd */
    if (isset($st['gap'])) {
        $gap = (int)min(900, max(0, (int)$st['gap']));     /* WMS od 1.22.3 – bez ohľadu na časové pásmo */
    } else {
        $since = strtotime((string)($st['since'] ?? '')) ?: 0;
        $gap = $since > 0 ? (int)min(900, max(0, time() - $since)) : 300;
    }
    q('INSERT INTO install_stats (install_id, day, checkins, web_views, scan_req_app, scan_req_web, scans, login_pc, login_scan, docs,
                                  peak_users, peak_scanners, peak_app, peak_web, active_sec, products, last_at)
       VALUES (:i, CURDATE(), 1, :wv, :sa, :sw, :sc, :lp, :ls, :d, :pu, :ps, :pa, :pw, :am, :pr, NOW())
       ON DUPLICATE KEY UPDATE checkins = checkins + 1, web_views = web_views + VALUES(web_views),
         scan_req_app = scan_req_app + VALUES(scan_req_app), scan_req_web = scan_req_web + VALUES(scan_req_web),
         scans = scans + VALUES(scans), login_pc = login_pc + VALUES(login_pc), login_scan = login_scan + VALUES(login_scan),
         docs = docs + VALUES(docs), peak_users = GREATEST(peak_users, VALUES(peak_users)),
         peak_scanners = GREATEST(peak_scanners, VALUES(peak_scanners)), peak_app = GREATEST(peak_app, VALUES(peak_app)),
         peak_web = GREATEST(peak_web, VALUES(peak_web)), active_sec = LEAST(86400, active_sec + VALUES(active_sec)),
         products = VALUES(products), last_at = NOW()',
      ['i' => $installId, 'wv' => $i('web_views'), 'sa' => $i('scan_req_app'), 'sw' => $i('scan_req_web'), 'sc' => $i('scans'),
       'lp' => $i('login_pc', 10000), 'ls' => $i('login_scan', 10000), 'd' => $i('docs'),
       'pu' => max(0, min(10000, (int)($usage['users'] ?? 0))), 'ps' => max(0, min(10000, (int)($usage['scanners'] ?? 0))),
       'pa' => $i('live_app', 10000), 'pw' => $i('live_web', 10000), 'am' => $live > 0 ? $gap : 0, 'pr' => $i('products', 100000000)]);
}

function portal_upgrade(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        if (!qall("SHOW TABLES LIKE 'install_stats'")) {
            preg_match('/CREATE TABLE IF NOT EXISTS install_stats.*?;/s', (string)file_get_contents(PORTAL_ROOT . '/install.sql'), $m);
            if ($m) {
                pdb()->exec($m[0]);
            }
        }
        /* portál 1.2.0 ju založil s predvoleným porovnávaním servera – spojenie
           s installs potom padalo („Illegal mix of collations") */
        if (!qall("SHOW COLUMNS FROM install_stats LIKE 'active_sec'")) {
            q('ALTER TABLE install_stats ADD COLUMN active_sec INT UNSIGNED NOT NULL DEFAULT 0 AFTER active_min');
        }
        $ts = qone("SHOW TABLE STATUS LIKE 'install_stats'");
        if ($ts && (string)($ts['Collation'] ?? '') !== 'utf8mb4_unicode_ci') {
            q('ALTER TABLE install_stats CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        }
        if (!qall("SHOW COLUMNS FROM installs LIKE 'push_url'")) {
            q("ALTER TABLE installs ADD COLUMN push_url VARCHAR(255) NOT NULL DEFAULT '' AFTER host");
        }
        if (!qall("SHOW COLUMNS FROM installs LIKE 'push_result'")) {
            q("ALTER TABLE installs ADD COLUMN push_result VARCHAR(255) NOT NULL DEFAULT '' AFTER push_url");
        }
        if (!qall("SHOW COLUMNS FROM licenses LIKE 'max_installs'")) {
            /* už predané licencie ostávajú bez obmedzenia, kým im ho predajca nenastaví */
            q('ALTER TABLE licenses ADD COLUMN max_installs INT NOT NULL DEFAULT 0 AFTER max_companies');
        }
        if (!qall("SHOW COLUMNS FROM installs LIKE 'lic_code'")) {
            q('ALTER TABLE installs ADD COLUMN lic_code TEXT NULL AFTER push_result');
        }
        if (!qall("SHOW COLUMNS FROM installs LIKE 'slot'")) {
            q("ALTER TABLE installs ADD COLUMN slot VARCHAR(8) NOT NULL DEFAULT '' AFTER license_id");
            q("UPDATE installs SET slot = 'ok' WHERE license_id IS NOT NULL");
        }
        q("CREATE TABLE IF NOT EXISTS login_attempts (
             id INT UNSIGNED NOT NULL AUTO_INCREMENT, ip VARCHAR(45) NOT NULL DEFAULT '', username VARCHAR(60) NOT NULL DEFAULT '',
             ok TINYINT NOT NULL DEFAULT 0, at DATETIME NOT NULL,
             PRIMARY KEY (id), KEY idx_la_ip (ip, at), KEY idx_la_user (username, at)
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable) {
        /* iná databáza než MySQL (testy) – stĺpce sú už v install.sql */
    }
}

/** Čo dostane inštalácia: stav licencie a pri aktívnej jej aktuálny kód. $slot = miesto inštalácie, $version = verzia WMS. */
function remote_state(?array $lic, string $slot = 'ok', string $version = ''): array
{
    if (!$lic) {
        return ['status' => 'unknown', 'message' => ''];
    }
    $base = ['lic' => (string)$lic['number']];     /* WMS ignoruje správu pre inú licenciu, než práve používa */
    if ($lic['status'] === 'revoked') {
        return $base + ['status' => 'revoked', 'message' => (string)$lic['revoke_reason']];
    }
    if ($slot === 'over' || $slot === 'off') {
        /* WMS pred 1.20 stav „install_limit" nepozná – dostane zrušenie s rovnakým vysvetlením */
        return $base + ['status' => version_compare($version, '1.20.0', '>=') ? 'install_limit' : 'revoked', 'message' => limit_message($lic, $slot)];
    }
    return $base + ['status' => 'active', 'message' => '', 'code' => (string)$lic['code']];
}

/**
 * Pošle zmenu licencie hneď všetkým inštaláciám, ktoré ju používajú
 * (tým, ktoré sa už aspoň raz nahlásili a poslali svoju adresu).
 * Vracia zoznam výsledkov [host => text].
 */
function push_license(int $licenseId): array
{
    portal_upgrade();
    $lic = qone('SELECT * FROM licenses WHERE id = :i', ['i' => $licenseId]);
    if (!$lic || !function_exists('curl_init')) {
        return [];
    }
    $out = [];
    /* inštalácia, ktorá prešla na inú licenciu alebo bola odinštalovaná (slot gone), sa už neoslovuje */
    foreach (qall("SELECT * FROM installs WHERE license_id = :l AND push_url <> '' AND slot <> 'gone'
                    AND last_seen > DATE_SUB(NOW(), INTERVAL 90 DAY)", ['l' => $licenseId]) as $i) {
        $data = json_encode(['kind' => 'push', 'install' => $i['install_id'], 'ts' => time()] + remote_state($lic, (string)$i['slot'], (string)$i['version']),
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tg = push_target((string)$i['push_url']);
        if (!$tg) {
            $txt = 'neodoslané – adresa inštalácie nie je verejná alebo je neplatná; prevezme sa pri hlásení (do hodiny)';
            q('UPDATE installs SET push_result = :r WHERE id = :i', ['r' => mb_substr(date('d.m. H:i') . ' ' . $txt, 0, 255), 'i' => (int)$i['id']]);
            $out[(string)($i['host'] ?: substr((string)$i['install_id'], 0, 8))] = $txt;
            continue;
        }
        $ch = curl_init((string)$i['push_url']);
        curl_setopt_array($ch, [CURLOPT_RESOLVE => [$tg[0] . ':' . $tg[1] . ':' . $tg[2]],   /* žiadne podvrhnutie DNS medzi kontrolou a spojením */
                                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                                CURLOPT_MAXFILESIZE => 65536,
                                CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
                                CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                                CURLOPT_POSTFIELDS => json_encode(['data' => $data, 'sig' => b64u(sign($data))])]);
        $body = (string)curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $r = json_decode($body, true);
        $txt = $http === 200 && is_array($r) && !empty($r['ok'])
            ? 'prevzaté – ' . (string)$r['message']
            : 'neprevzaté (' . ($http ?: curl_error($ch) ?: 'bez spojenia') . (is_array($r) && !empty($r['message']) ? ': ' . $r['message'] : '')
              . ') – prevezme sa pri najbližšom hlásení (do hodiny)';
        q('UPDATE installs SET push_result = :r WHERE id = :i', ['r' => mb_substr(date('d.m. H:i') . ' ' . $txt, 0, 255), 'i' => (int)$i['id']]);
        $out[(string)($i['host'] ?: substr((string)$i['install_id'], 0, 8))] = $txt;
    }
    return $out;
}

/** Výsledok odoslania pre hlásenie v portáli. */
function push_summary(array $res): string
{
    if (!$res) {
        return 'Žiadna inštalácia zatiaľ neposlala svoju adresu – zmenu si prevezme pri najbližšom hlásení (do hodiny), '
             . 'alebo zákazník zadá kód ručne.';
    }
    $t = [];
    foreach ($res as $host => $txt) {
        $t[] = $host . ': ' . $txt;
    }
    return 'Odoslané inštaláciám – ' . implode('; ', $t) . '.';
}

function fmt_d(?string $d): string
{
    return $d ? date('d.m.Y', strtotime($d)) : '';
}

function lic_status_label(array $l): string
{
    if ($l['status'] === 'revoked') {
        return 'Zrušená';
    }
    if ($l['valid_until'] && $l['valid_until'] < date('Y-m-d')) {
        return 'Vypršaná';
    }
    return 'Aktívna';
}
