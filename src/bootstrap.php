<?php
declare(strict_types=1);

/* Zavedenie smie prebehnúť len raz.
   Stránky terminálu si zavádzajú prostredie samé, takže keď ich načíta
   niečo, čo už zavedené je (testy, dávkové skripty), bez tejto poistky
   by sa triedy deklarovali druhýkrát a skript by spadol. */
if (defined('WMS_BOOTSTRAPPED')) {
    return;
}
define('WMS_BOOTSTRAPPED', true);

mb_internal_encoding('UTF-8');
date_default_timezone_set('Europe/Bratislava');

$CONFIG = require __DIR__ . '/../' . (is_file(__DIR__ . '/../config.php') ? 'config.php' : 'config.sample.php');

if ($CONFIG['app']['debug']) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
}

require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/audit.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/money.php';
require __DIR__ . '/units.php';
require __DIR__ . '/pricing.php';
require __DIR__ . '/stock.php';
require __DIR__ . '/inventory.php';
require __DIR__ . '/spreadsheet.php';
require __DIR__ . '/importer.php';
require __DIR__ . '/barcode.php';
require __DIR__ . '/locrange.php';
require __DIR__ . '/export.php';
require __DIR__ . '/orders.php';
require __DIR__ . '/salesorders.php';
require __DIR__ . '/waves.php';
require __DIR__ . '/landedcosts.php';
require __DIR__ . '/notes.php';
require __DIR__ . '/errors.php';
require __DIR__ . '/zpl.php';
require __DIR__ . '/capacity.php';
require __DIR__ . '/blocking.php';
require __DIR__ . '/claims.php';
require __DIR__ . '/serials.php';
require __DIR__ . '/kits.php';
require __DIR__ . '/shipments.php';
require __DIR__ . '/putaway.php';
require __DIR__ . '/accounting.php';
require __DIR__ . '/settings.php';
require __DIR__ . '/context.php';
require __DIR__ . '/gridquery.php';
require __DIR__ . '/integrity.php';
require __DIR__ . '/schema_check.php';
require __DIR__ . '/mailer.php';
require __DIR__ . '/passwordreset.php';
require __DIR__ . '/updater.php';

DB::init($CONFIG['db']);

/* ---------------------------------------------------------------------
 * BEZPEČNOSTNÉ HLAVIČKY
 *
 * Posielajú sa pri každej odpovedi, aj pri chybovej – inak by stačilo
 * doviesť používateľa na stránku, ktorá spadne skôr, než sa hlavičky
 * nastavia. Nastavujú sa tu, lebo cez bootstrap prejde úplne všetko.
 * ------------------------------------------------------------------- */
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    /* Stránka sa nesmie dať vložiť do cudzieho rámu – inak sa dá
       používateľovi podstrčiť kliknutie na niečo iné, než vidí. */
    header('X-Frame-Options: SAMEORIGIN');
    /* Prehliadač nesmie hádať typ súboru. Nahratá príloha sa tak nikdy
       nespustí ako skript, aj keby sa tvárila ako obrázok. */
    header('X-Content-Type-Options: nosniff');
    /* Na cudzí web neposielame celú adresu – mohli by z nej vyčítať
       čísla dokladov alebo identifikátory. */
    header('Referrer-Policy: same-origin');
    /* Aplikácia nepotrebuje ani kameru, ani polohu, ani mikrofón. */
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');

    /* Obsah sa načítava z vlastného servera. Výnimky sú vedomé:
       - 'unsafe-inline' pre štýly a skripty, lebo stránky majú vloženú
         obsluhu priamo v HTML; odstránenie by znamenalo prepísať ich
         všetky a zaviesť nonce,
       - CDN pre Bootstrap a Font Awesome, Google Fonts pre písmo Barlow,
       - data: pre čiarové kódy a obrázky generované do stránky. */
    $cdn = "https://cdn.jsdelivr.net https://cdnjs.cloudflare.com";
    header(
        "Content-Security-Policy: "
        . "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' $cdn; "
        . "style-src 'self' 'unsafe-inline' $cdn https://fonts.googleapis.com; "
        . "font-src 'self' data: $cdn https://fonts.gstatic.com; "
        . "img-src 'self' data: blob:; "
        . "connect-src 'self'; "
        . "frame-ancestors 'self'; "
        . "form-action 'self'; "
        . "base-uri 'self'; "
        . "object-src 'none'"
    );

    /* Keď beží na HTTPS, prehliadač sa už nemá pokúšať o nešifrované
       spojenie. Na HTTP sa hlavička zámerne neposiela – bola by
       ignorovaná a na lokálnom vývoji by zavadzala. */
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=15552000; includeSubDomains');
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name($CONFIG['app']['session_name']);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        /* Za reverznou proxy (nginx, Cloudflare) príde HTTPS ako hlavička.
           Bez toho by cookie zostala bez príznaku secure a chodila by
           aj po nešifrovanom spojení. */
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                   || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
    ]);
    session_start();

    /* Session fixation: identifikátor, ktorý si útočník vyrobil sám
       a podstrčil obeti, sa pri prvom kontakte zahodí. */
    if (empty($_SESSION['started'])) {
        session_regenerate_id(true);
        $_SESSION['started'] = time();
    }
}

// automatické odhlásenie po nečinnosti
if (!empty($_SESSION['uid'])) {
    $timeout = (int)$CONFIG['app']['session_timeout'];
    if (isset($_SESSION['last_seen']) && (time() - (int)$_SESSION['last_seen']) > $timeout) {
        Auth::logout();
        session_start();
        flash('warning', 'Boli ste odhlásený z dôvodu dlhšej nečinnosti.');
        header('Location: login.php');
        exit;
    }
    $_SESSION['last_seen'] = time();
}

/* ---------------------------------------------------------------------
 * ÚDRŽBA POČAS AKTUALIZÁCIE
 *
 * Kým sa prepisujú súbory a dorovnáva databáza, nikto okrem správcu
 * systému nesmie nič ukladať – rozpracovaný doklad by sa mohol uložiť
 * polovicou starého a polovicou nového kódu. Prihlásenie zostáva
 * dostupné, aby sa správca mohol dostať dnu.
 * ------------------------------------------------------------------- */
if (PHP_SAPI !== 'cli' && Updater::inMaintenance()
    && !in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), ['login.php', 'logout.php'], true)
    && !Auth::isSuperadmin()) {
    http_response_code(503);
    header('Retry-After: 120');
    echo '<!DOCTYPE html><html lang="sk"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>Prebieha aktualizácia</title><meta http-equiv="refresh" content="30">'
       . '<body style="font-family:system-ui,sans-serif;background:#f2f4f6;color:#16324f;display:flex;'
       . 'align-items:center;justify-content:center;min-height:100vh;margin:0">'
       . '<div style="max-width:440px;padding:28px;background:#fff;border-radius:10px;border-top:6px solid #f3c316">'
       . '<h1 style="font-size:22px;margin:0 0 8px">Prebieha aktualizácia systému</h1>'
       . '<p style="margin:0;color:#5f6f7f">Trvá zvyčajne do dvoch minút. Stránka sa obnoví sama – '
       . 'rozpracovanú prácu nič nestratí, len ju zatiaľ nie je možné uložiť.</p></div></body></html>';
    exit;
}
