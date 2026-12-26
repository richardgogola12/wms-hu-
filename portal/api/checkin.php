<?php
declare(strict_types=1);
/**
 * Hlásenie inštalácie WMS (raz denne).
 *
 * WMS pošle číslo licencie, ID inštalácie, doménu, verziu a využitie
 * (používatelia, skenery, sklady, spoločnosti). Portál si to zapíše a
 * vráti podpísanú odpoveď: stav licencie (active / revoked / unknown),
 * správu a – keď je licencia medzitým obnovená alebo rozšírená – nový kód.
 */
require __DIR__ . '/../lib/app.php';
header('Content-Type: application/json; charset=utf-8');

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in) || empty($in['install']) || !preg_match('/^[a-f0-9]{32}$/', (string)$in['install'])) {
    http_response_code(400);
    exit('{"error":"bad request"}');
}
$num = substr((string)($in['lic'] ?? ''), 0, 20);
$lic = $num !== '' ? qone('SELECT l.*, c.name AS cust_name FROM licenses l JOIN customers c ON c.id = l.customer_id
                           WHERE l.number = :n', ['n' => $num]) : null;

$usage = is_array($in['usage'] ?? null) ? $in['usage'] : [];
q('INSERT INTO installs (license_id, lic_number, install_id, host, brand, version, mode, modules, usage_json, php, ip, checkins)
   VALUES (:l, :n, :i, :h, :b, :v, :m, :mo, :u, :p, :ip, 1)
   ON DUPLICATE KEY UPDATE license_id = VALUES(license_id), host = VALUES(host), brand = VALUES(brand), version = VALUES(version),
     mode = VALUES(mode), modules = VALUES(modules), usage_json = VALUES(usage_json), php = VALUES(php), ip = VALUES(ip),
     checkins = checkins + 1, last_seen = NOW()',
  ['l' => $lic ? (int)$lic['id'] : null, 'n' => $num, 'i' => (string)$in['install'],
   'h' => mb_substr((string)($in['host'] ?? ''), 0, 190), 'b' => mb_substr((string)($in['brand'] ?? ''), 0, 80),
   'v' => mb_substr((string)($in['version'] ?? ''), 0, 20), 'm' => mb_substr((string)($in['mode'] ?? ''), 0, 20),
   'mo' => json_encode($in['modules'] ?? []), 'u' => json_encode($usage), 'p' => mb_substr((string)($in['php'] ?? ''), 0, 20),
   'ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);

$out = ['install' => (string)$in['install'], 'ts' => time(), 'status' => 'unknown', 'message' => ''];
if ($lic) {
    if ($lic['status'] === 'revoked') {
        $out['status'] = 'revoked';
        $out['message'] = (string)$lic['revoke_reason'];
    } else {
        $out['status'] = 'active';
        /* obnovená / rozšírená licencia – inštalácia dostane nový kód sama */
        $out['code'] = (string)$lic['code'];
    }
}
$data = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo json_encode(['data' => $data, 'sig' => b64u(sign($data))]);
