<?php
declare(strict_types=1);
/**
 * Logo inštalácie – nastavuje ho správca (Správa systému → Licencia
 * a značka) alebo inštalácia. Je uložené v databáze, aby ho aktualizácia
 * neprepísala; tu sa len vydá. Bez prihlásenia: je aj na prihlasovacej
 * stránke a v skeneri pred prihlásením.
 */
require __DIR__ . '/../src/bootstrap.php';

$logo = SysConf::get('brand.logo');
if ($logo === '' || !str_contains($logo, ';')) {
    header('Location: assets/img/icon.svg', true, 302);
    exit;
}
[$mime, $b64] = explode(';', $logo, 2);
if (!in_array($mime, ['image/png', 'image/jpeg', 'image/svg+xml', 'image/webp'], true)) {
    http_response_code(404);
    exit;
}
$etag = '"' . substr(md5($logo), 0, 16) . '"';
header('Content-Type: ' . $mime);
header('Cache-Control: public, max-age=86400');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');
if ($mime === 'image/svg+xml') {
    /* SVG od správcu nesmie spúšťať skripty, keď sa otvorí priamo */
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:");
}
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}
echo base64_decode($b64);
