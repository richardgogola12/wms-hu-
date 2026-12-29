<?php
declare(strict_types=1);
/**
 * Hlásenie inštalácie WMS (každých 5 minút a pri zadaní licencie).
 *
 * WMS pošle číslo licencie, ID inštalácie, doménu, verziu a využitie
 * (používatelia, skenery, sklady, spoločnosti). Portál si to zapíše a
 * vráti podpísanú odpoveď: stav licencie (active / revoked / unknown),
 * správu a – keď je licencia medzitým obnovená alebo rozšírená – nový kód.
 */
require __DIR__ . '/../lib/app.php';
header('Content-Type: application/json; charset=utf-8');

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('{"error":"POST"}');
}
/* hlásenie je malé – väčšie telo sa ani nečíta */
$raw = (string)file_get_contents('php://input', false, null, 0, 32768);
$in = strlen($raw) < 32768 ? json_decode($raw, true) : null;
if (!is_array($in) || empty($in['install']) || !preg_match('/^[a-f0-9]{32}$/', (string)$in['install'])) {
    http_response_code(400);
    exit('{"error":"bad request"}');
}
$num = substr((string)($in['lic'] ?? ''), 0, 20);
$lic = $num !== '' ? qone('SELECT l.*, c.name AS cust_name FROM licenses l JOIN customers c ON c.id = l.customer_id
                           WHERE l.number = :n', ['n' => $num]) : null;

/* jednoduchá ochrana pred zahltením falošnými inštaláciami */
try {
    if ((int)qval('SELECT COUNT(*) FROM installs WHERE ip = :ip AND first_seen > :t',
                  ['ip' => client_ip(), 't' => date('Y-m-d H:i:s', time() - 3600)], 0) > 30) {
        http_response_code(429);
        exit('{"error":"too many"}');
    }
} catch (Throwable) {
}
/* licenciu (stav, nový kód, okamžité odosielanie) dostane len inštalácia, ktorá
   preukáže platný kód tejto licencie; ostatné sa zapíšu ako „neznáme" */
if ($lic && !code_proves((string)($in['code'] ?? ''), (string)$lic['number'])) {
    $lic = null;
}
/* licencia, ktorú portál nepozná (napr. po úplnom resete portálu), s platným
   kódom tohto portálu – kód sa zapamätá a v prehľade sa dá licencia obnoviť */
$orphan = !$lic && $num !== '' && !qval('SELECT id FROM licenses WHERE number = :n', ['n' => $num])
    && code_proves((string)($in['code'] ?? ''), $num);
$usage = is_array($in['usage'] ?? null) ? $in['usage'] : [];
$usage = array_map('intval', array_intersect_key($usage, ['users' => 1, 'scanners' => 1, 'warehouses' => 1, 'companies' => 1]));
portal_upgrade();
$prev = $lic ? qval('SELECT license_id FROM installs WHERE install_id = :i AND lic_number = :n',
                    ['i' => (string)$in['install'], 'n' => $num]) : null;
$push = (string)($in['push'] ?? '');
$push = ($lic || $orphan) && preg_match('#^https?://[^\s]{3,240}$#i', $push) ? $push : '';
q('INSERT INTO installs (license_id, lic_number, install_id, host, push_url, lic_code, brand, version, mode, modules, usage_json, php, ip, checkins)
   VALUES (:l, :n, :i, :h, :pu, :lc, :b, :v, :m, :mo, :u, :p, :ip, 1)
   ON DUPLICATE KEY UPDATE license_id = VALUES(license_id), host = VALUES(host), push_url = VALUES(push_url), lic_code = VALUES(lic_code), brand = VALUES(brand), version = VALUES(version),
     mode = VALUES(mode), modules = VALUES(modules), usage_json = VALUES(usage_json), php = VALUES(php), ip = VALUES(ip),
     checkins = checkins + 1, last_seen = NOW()',
  ['l' => $lic ? (int)$lic['id'] : null, 'n' => $num, 'i' => (string)$in['install'],
   'h' => mb_substr((string)($in['host'] ?? ''), 0, 190), 'pu' => $push, 'lc' => $orphan ? preg_replace('/\s+/', '', (string)$in['code']) : null, 'b' => mb_substr((string)($in['brand'] ?? ''), 0, 80),
   'v' => mb_substr((string)($in['version'] ?? ''), 0, 20), 'm' => mb_substr((string)($in['mode'] ?? ''), 0, 20),
   'mo' => json_encode(array_values(array_filter((array)($in['modules'] ?? []), static fn($m) => is_string($m) && isset(MODULES[$m])))), 'u' => json_encode($usage), 'p' => mb_substr((string)($in['php'] ?? ''), 0, 20),
   'ip' => client_ip()]);

/* štatistika používania (len počty) – staršie WMS ju neposielajú */
$statsRes = 'none';
if (is_array($in['stats'] ?? null)) {
    try {
        record_stats((string)$in['install'], $in['stats'], $usage);
        $statsRes = 'ok';
    } catch (Throwable $e) {
        $statsRes = 'error';
        try {
            setting_set('stats.last_error', date('d.m.Y H:i') . ' – ' . mb_substr($e->getMessage(), 0, 300));
        } catch (Throwable) {
        }
    }
}

/* miesto v licencii (počet povolených inštalácií); inštalácia, ktorá sa predtým
   hlásila bez platného kódu, začína odznova */
$slot = 'ok';
if ($lic) {
    $rid = (int)qval('SELECT id FROM installs WHERE install_id = :i AND lic_number = :n', ['i' => (string)$in['install'], 'n' => $num], 0);
    /* prechod na inú licenciu uvoľní miesto v tej predošlej */
    q("UPDATE installs SET slot = 'gone' WHERE install_id = :i AND id <> :r AND slot = 'ok'", ['i' => (string)$in['install'], 'r' => $rid]);
    if (!$prev) {
        q("UPDATE installs SET slot = '' WHERE id = :i AND slot <> 'off'", ['i' => $rid]);
    }
    $slot = assign_slot((int)$lic['id'], $rid, !empty($in['uninstall']));
}
$out = ['install' => (string)$in['install'], 'ts' => time(), 'stats' => $statsRes] + remote_state($lic, $slot, (string)($in['version'] ?? ''));
$data = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo json_encode(['data' => $data, 'sig' => b64u(sign($data))]);

/* aktualizácia portálu (ak je zapnutá v Nastaveniach) – až po odoslaní odpovede */
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
    try {
        PortalUpdater::auto();
    } catch (Throwable) {
    }
}
