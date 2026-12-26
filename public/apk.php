<?php
declare(strict_types=1);
/**
 * Stiahnutie aplikácie WMS Skener pre Android – stály odkaz
 * (…/apk.php) na najnovšiu verziu. Nevyžaduje prihlásenie: inštalačný
 * súbor je verejný a bez neho sa skladník do skenera ani neprihlási.
 */
require __DIR__ . '/../src/bootstrap.php';

header('Cache-Control: no-store');
/* kópia na tomto serveri (sklad bez internetu) má prednosť, ak je aspoň taká nová ako na GitHube */
$loc = AppRelease::localInfo();
$r = AppRelease::latest();
if ($loc && (!$r || !empty($r['local']) || (int)$loc['code'] >= (int)$r['code'])) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="wms-skener-' . preg_replace('/[^0-9.]/', '', (string)$loc['version']) . '.apk"');
    header('Content-Length: ' . (string)filesize(AppRelease::localFile()));
    header('X-Content-Type-Options: nosniff');
    readfile(AppRelease::localFile());
    exit;
}
if ($r && str_starts_with((string)$r['url'], 'https://')) {
    header('Location: ' . $r['url'], true, 302);
    exit;
}
http_response_code(503);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<title>' . h(app_name()) . ' Skener</title><p style="font:18px system-ui;padding:24px">Inštalačný súbor aplikácie sa práve '
   . 'pripravuje. Skúste to o pár minút. Dovtedy funguje skener v prehliadači: <a href="scan/">otvoriť skener</a>.</p>';
