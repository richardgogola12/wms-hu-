<?php
declare(strict_types=1);
/**
 * Stiahnutie aplikácie WMS Skener pre Android – stály odkaz
 * (…/apk.php) na najnovšiu verziu. Nevyžaduje prihlásenie: inštalačný
 * súbor je verejný a bez neho sa skladník do skenera ani neprihlási.
 */
require __DIR__ . '/../src/bootstrap.php';

header('Cache-Control: no-store');
$r = AppRelease::latest();
if ($r && str_starts_with((string)$r['url'], 'https://')) {
    header('Location: ' . $r['url'], true, 302);
    exit;
}
http_response_code(503);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<title>' . h(app_name()) . ' Skener</title><p style="font:18px system-ui;padding:24px">Inštalačný súbor aplikácie sa práve '
   . 'pripravuje. Skúste to o pár minút. Dovtedy funguje skener v prehliadači: <a href="scan/">otvoriť skener</a>.</p>';
