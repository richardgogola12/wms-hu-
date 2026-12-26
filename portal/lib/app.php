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
if (!is_file($cfgFile)) {
    http_response_code(503);
    exit('Licenčný portál nie je nastavený – skopírujte config.sample.php ako config.php a doplňte údaje.');
}
$PCFG = require $cfgFile;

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
function portal_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('WMSPORTAL');
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/',
                                   'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
        session_start();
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
    if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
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
    $n = $last !== '' ? (int)substr($last, -4) + 1 : 1;
    return sprintf('WMS-%s-%04d', $y, $n);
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

/* ============================== OKAMŽITÉ ODOSLANIE ZMENY ============================== */

/** Doplní do databázy portálu, čo pribudlo v novších verziách (dá sa volať opakovane). */
function portal_upgrade(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        if (!qall("SHOW COLUMNS FROM installs LIKE 'push_url'")) {
            q("ALTER TABLE installs ADD COLUMN push_url VARCHAR(255) NOT NULL DEFAULT '' AFTER host");
        }
        if (!qall("SHOW COLUMNS FROM installs LIKE 'push_result'")) {
            q("ALTER TABLE installs ADD COLUMN push_result VARCHAR(255) NOT NULL DEFAULT '' AFTER push_url");
        }
    } catch (Throwable) {
        /* iná databáza než MySQL (testy) – stĺpce sú už v install.sql */
    }
}

/** Čo dostane inštalácia: stav licencie a pri aktívnej jej aktuálny kód. */
function remote_state(?array $lic): array
{
    if (!$lic) {
        return ['status' => 'unknown', 'message' => ''];
    }
    if ($lic['status'] === 'revoked') {
        return ['status' => 'revoked', 'message' => (string)$lic['revoke_reason']];
    }
    return ['status' => 'active', 'message' => '', 'code' => (string)$lic['code']];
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
    foreach (qall("SELECT * FROM installs WHERE license_id = :l AND push_url <> ''
                    AND last_seen > DATE_SUB(NOW(), INTERVAL 90 DAY)", ['l' => $licenseId]) as $i) {
        $data = json_encode(['kind' => 'push', 'install' => $i['install_id'], 'ts' => time()] + remote_state($lic),
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ch = curl_init((string)$i['push_url']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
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
