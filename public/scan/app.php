<?php
declare(strict_types=1);
/**
 * Pre aplikáciu RGA WMS Skener (Android): je k dispozícii novšia verzia?
 * Vráti JSON {code, version, url, notes}. Aplikácia sa pýta pri spustení
 * a potom najviac raz za hodinu; ak je code vyššie ako jej vlastné,
 * ponúkne aktualizáciu. Nevyžaduje prihlásenie – nič citlivé tu nie je.
 */
require __DIR__ . '/../../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$r = AppRelease::latest();
echo json_encode($r ? [
    'code'    => $r['code'],
    'version' => $r['version'],
    'url'     => $r['url'],
    'notes'   => $r['notes'],
] : ['code' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
