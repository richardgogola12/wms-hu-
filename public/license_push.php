<?php
declare(strict_types=1);
/**
 * Okamžitá zmena licencie z licenčného portálu.
 *
 * Keď predajca v portáli licenciu zmení (moduly, limity, platnosť) alebo
 * ju zruší či obnoví, portál pošle sem podpísanú správu a inštalácia ju
 * prevezme hneď – nečaká na pravidelné hlásenie.
 *
 * Správa je podpísaná súkromným kľúčom predajcu a overí sa verejným
 * kľúčom v systéme. Podvrhnutá správa sa odmietne; platí len pre túto
 * inštaláciu (ID inštalácie) a len pár minút (čas v správe).
 */
/* bez relácie a bez formulárového tokenu – správu overuje podpis predajcu */
define('WMS_API', true);
require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$out = static function (bool $ok, string $msg, int $http = 200): void {
    http_response_code($http);
    echo json_encode(['ok' => $ok, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $out(false, 'POST', 405);
}
$r = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($r) || empty($r['data']) || empty($r['sig'])) {
    $out(false, 'bad request', 400);
}
if (!License::verify((string)$r['data'], License::b64d((string)$r['sig']))) {
    $out(false, 'Podpis nesedí.', 403);
}
$d = json_decode((string)$r['data'], true) ?: [];
try {
    $iid = SysConf::installId();
} catch (Throwable) {
    $out(false, 'Databáza nie je pripravená.', 503);
}
if (($d['kind'] ?? '') !== 'push' || ($d['install'] ?? '') !== $iid || abs(time() - (int)($d['ts'] ?? 0)) > 600) {
    $out(false, 'Správa nepatrí tejto inštalácii alebo je stará.', 403);
}
$status = License::applyRemote($d);
SysConf::set('license.last_checkin', date('Y-m-d H:i:s'));
$c = License::current();
$out(true, 'Prevzaté: ' . ($c['lic'] ?: 'bez licencie') . ', stav ' . $status . ', ' . License::modeLabel($c['mode']));
