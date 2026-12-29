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

/* Chyby PHP sa na webe nikdy nevypisujú do stránky – prezradili by cesty
   na serveri a rozbili hlavičky. Idú do logu a do Chýb aplikácie; pri
   zapnutom ladení ich podrobnosti uvidí len správca systému. */
ini_set('log_errors', '1');
if (PHP_SAPI === 'cli') {
    ini_set('display_errors', $CONFIG['app']['debug'] ? '1' : '0');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting($CONFIG['app']['debug'] ? E_ALL : (E_ALL & ~E_NOTICE & ~E_DEPRECATED));
}

require __DIR__ . '/db.php';
require __DIR__ . '/sysconf.php';
require __DIR__ . '/license.php';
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
require __DIR__ . '/datareset.php';
require __DIR__ . '/schema_check.php';
require __DIR__ . '/mailer.php';
require __DIR__ . '/passwordreset.php';
require __DIR__ . '/updater.php';
require __DIR__ . '/factoryreset.php';
require __DIR__ . '/legal.php';
require __DIR__ . '/sessions.php';
require __DIR__ . '/privacy.php';
require __DIR__ . '/scanners.php';
require __DIR__ . '/scanpin.php';
require __DIR__ . '/usage.php';
require __DIR__ . '/demodata.php';
require __DIR__ . '/apprelease.php';

DB::init($CONFIG['db']);

/* ---------------------------------------------------------------------
 * NENAINŠTALOVANÝ SYSTÉM → SPRIEVODCA INŠTALÁCIOU
 *
 * Bez config.php, bez databázy alebo bez tabuliek sa namiesto prihlásenia
 * otvorí install.php. Po dokončení inštalácie (storage/install.lock) sa to
 * už nikdy nekontroluje. Staršie inštalácie bez zámku dostanú zámok samy,
 * keď majú aspoň jedného používateľa.
 * ------------------------------------------------------------------- */
if (PHP_SAPI !== 'cli' && !defined('WMS_INSTALLER') && !is_file(__DIR__ . '/../storage/install.lock')) {
    $wmsInstalled = false;
    if (is_file(__DIR__ . '/../config.php')) {
        DB::$soft = true;
        try {
            $wmsInstalled = (int)DB::val('SELECT COUNT(*) FROM users', [], 0) > 0;
        } catch (Throwable) {
            $wmsInstalled = false;
        }
        DB::$soft = false;
    }
    if ($wmsInstalled) {
        if (!is_dir(__DIR__ . '/../storage')) {
            @mkdir(__DIR__ . '/../storage', 0750, true);
        }
        @file_put_contents(__DIR__ . '/../storage/install.lock', date('c') . " (doplnené)\n");
    } else {
        $sn = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $up = preg_match('#/(scan|api)/[^/]*$#', $sn) ? '../' : '';
        if (defined('WMS_API') || str_contains($sn, '/api/') || str_ends_with($sn, '/license_push.php')) {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            exit('{"ok":false,"code":"server","error":"Systém ešte nie je nainštalovaný – otvorte install.php."}');
        }
        header('Location: ' . $up . 'install.php', true, 302);
        exit;
    }
}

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
    /* Interný systém nemá byť vo vyhľadávačoch – ani prihlasovacia stránka. */
    header('X-Robots-Tag: noindex, nofollow');
    /* Cudzia stránka otvorená z odkazu nesmie siahnuť späť do okna systému. */
    header('Cross-Origin-Opener-Policy: same-origin');

    /* Obsah sa načítava z vlastného servera. Výnimky sú vedomé:
       - 'unsafe-inline' pre štýly a skripty, lebo stránky majú vloženú
         obsluhu priamo v HTML; odstránenie by znamenalo prepísať ich
         všetky a zaviesť nonce,
       - data: pre čiarové kódy a obrázky generované do stránky.
       Knižnice (Bootstrap, Font Awesome) aj písmo sú uložené na vlastnom
       serveri, prehliadač teda nič nesťahuje od tretích strán. */
    header(
        "Content-Security-Policy: "
        . "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline'; "
        . "style-src 'self' 'unsafe-inline'; "
        . "font-src 'self' data:; "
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

/* Heslá a osobné údaje nesmú ísť nešifrovane. Na verejnom serveri sa
   každá požiadavka cez http:// presmeruje na https://. Výnimka je len
   lokálny počítač pri vývoji; vypnúť sa dá v config.php (app.force_https),
   ak by hosting HTTPS naozaj nemal. */
if (PHP_SAPI !== 'cli' && cfg('app.force_https', true)) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (($_SERVER['REQUEST_SCHEME'] ?? '') === 'https')
        || (($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '') === 'on')
        || str_contains((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https');
    $hostOnly = strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]);
    $local = $hostOnly === '' || $hostOnly === 'localhost' || str_starts_with($hostOnly, '127.')
        || $hostOnly === '[::1]' || str_ends_with($hostOnly, '.local') || str_ends_with($hostOnly, '.test');
    /* Poistka proti nekonečnému presmerovaniu: keď hosting HTTPS ukončuje
       na proxy a PHP sa o ňom nedozvie, po prvom pokuse sa už
       nepresmerováva (inak by sa do systému nedalo dostať). */
    if (!$isHttps && !$local && empty($_COOKIE['wms_hr'])) {
        setcookie('wms_hr', '1', ['expires' => time() + 600, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true]);
        /* Meno servera z hlavičky sa prijme len ako platný názov domény. */
        $target = preg_match('/^[a-z0-9.-]{1,253}$/', $hostOnly) ? $hostOnly
                : strtolower((string)($_SERVER['SERVER_NAME'] ?? ''));
        header('Location: https://' . $target . ($_SERVER['REQUEST_URI'] ?? '/'), true, 302);
        exit;
    }
}

/* Rozhranie pre aplikáciu skenera (scan/api.php) sa prihlasuje tokenom,
   nie cookie – relácia PHP sa preň nezakladá a bezpečnostný token
   formulárov nepotrebuje (útok cez podvrhnutý formulár nemá čo zneužiť). */
if (defined('WMS_API')) {
    $_SESSION = [];
} elseif (session_status() !== PHP_SESSION_ACTIVE) {
    /* len cookie, len identifikátory vydané serverom (podvrhnuté ID sa zahodí) */
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    /* Názov cookie je jedinečný pre každú inštaláciu – dve inštalácie na
       jednej doméne (napr. /wms a /wms-demo) by si inak zdieľali reláciu:
       prihlásenie z jednej by sa prenieslo do druhej a formuláre by
       hlásili neplatný token. */
    session_name(wms_session_name());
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

/* Priečinok storage/ (prílohy, zálohy, importy) sa nesmie dať stiahnuť
   cez web ani vtedy, keď na hostingu leží vo webovom priečinku. */
if (PHP_SAPI !== 'cli' && is_dir(dirname(__DIR__) . '/storage')) {
    Updater::protect(dirname(__DIR__) . '/storage');
}

/* Každý odoslaný formulár musí niesť bezpečnostný token – overuje sa tu,
   pre celý systém naraz. Jednotlivé stránky ho overujú ešte samy; toto je
   poistka pre prípad, že by to niektorá nová obrazovka zabudla. */
if (PHP_SAPI !== 'cli' && !defined('WMS_API') && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
}

// automatické odhlásenie po nečinnosti
if (!defined('WMS_API') && !empty($_SESSION['uid'])) {
    $timeout = (int)$CONFIG['app']['session_timeout'];
    /* znamenie otvorenej stránky (každú minútu) nie je práca – nečinnosť nepredlžuje */
    $isPing = (($_GET['p'] ?? '') === 'api' && ($_GET['act'] ?? '') === 'ping') || (($_GET['p'] ?? '') === 'ping');
    if (isset($_SESSION['last_seen']) && (time() - (int)$_SESSION['last_seen']) > $timeout) {
        Auth::logout();
        session_start();
        flash('warning', 'Boli ste odhlásený z dôvodu dlhšej nečinnosti.');
        header('Location: login.php');
        exit;
    }
    if (!$isPing) {
        $_SESSION['last_seen'] = time();
    }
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
    if (defined('WMS_API')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'code' => 'maintenance',
                          'error' => 'Prebieha aktualizácia systému. Skúste to o dve minúty.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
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
