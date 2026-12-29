<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

if (!Auth::check()) {
    redirect('login.php');
}
if (!Auth::companyId()) {
    // používateľ nemá priradenú žiadnu spoločnosť
    $cs = Auth::companies();
    if ($cs) {
        Auth::switchCompany((int)$cs[0]['id']);
    } else {
        die('<div style="font-family:sans-serif;padding:30px">Váš účet nie je priradený k žiadnej spoločnosti. Kontaktujte administrátora. <a href="logout.php">Odhlásiť</a></div>');
    }
}

/* zmena práv sa prejaví okamžite, netreba sa odhlasovať */
Auth::refreshPermissions();

/* prepnutie spoločnosti */
if (isset($_GET['switch_company'])) {
    $cid = (int)$_GET['switch_company'];
    if (!link_token_ok()) {
        flash('danger', 'Odkaz na prepnutie spoločnosti je neplatný – použite výber v hlavičke.');
    } elseif (Auth::switchCompany($cid)) {
        Audit::log('COMPANY', $cid, 'SWITCH', 'Prepnutie na spoločnosť');
        flash('info', 'Prepnuté na spoločnosť: ' . h((string)($_SESSION['company_name'] ?? '')));
    } else {
        flash('danger', 'Nemáte prístup k tejto spoločnosti.');
    }
    redirect(url('dashboard'));
}

/**
 * Mapa stránok: page => [súbor, požadované právo (null = bez kontroly)]
 */
$ROUTES = [
    'dashboard'      => ['dashboard.php',      'dashboard.view'],
    'guide'          => ['guide.php',          'dashboard.view'],
    'prirucka'       => ['prirucka.php',       'dashboard.view'],
    'products'       => ['products.php',       'product.view'],
    'product_card'   => ['product_card.php',   'product.view'],
    'categories'     => ['categories.php',     'product.view'],
    'api'            => ['api.php',            null],
    'currencies'     => ['currencies.php',     'currency.view'],
    'units'          => ['units.php',          'unit.view'],
    'pricelevels'    => ['pricelevels.php',    'price.view'],
    'partners'       => ['partners.php',       'partner.view'],
    'warehouses'     => ['warehouses.php',     'warehouse.view'],
    'locations'      => ['locations.php',      'warehouse.view'],
    'scanners'       => ['scanners.php',       'warehouse.view'],
    'relocate'       => ['relocate.php',       'doc.transfer.edit'],
    'location_labels' => ['location_labels.php', 'warehouse.view'],
    'product_labels' => ['product_labels.php',  'product.view'],
    'documents'      => ['documents.php',      null],
    'document_form'  => ['document_form.php',  null],
    'document_view'  => ['document_view.php',  null],
    'document_print' => ['document_print.php', null],
    'stock'          => ['stock.php',          'stock.view'],
    'movements'      => ['movements.php',      'movement.view'],
    'inventory'      => ['inventory.php',      'inventory.view'],
    'inventory_form' => ['inventory_form.php', 'inventory.view'],
    'inventory_print'=> ['inventory_print.php','inventory.view'],
    'orders'         => ['orders.php',         'order.view'],
    'order_form'     => ['order_form.php',     'order.edit'],
    'order_view'     => ['order_view.php',     'order.view'],
    'order_print'    => ['order_print.php',    'order.view'],
    'sales'          => ['sales.php',          'sales.view'],
    'sales_form'     => ['sales_form.php',     'sales.edit'],
    'sales_view'     => ['sales_view.php',     'sales.view'],
    'sales_print'    => ['order_print.php',    'sales.view'],
    'waves'          => ['waves.php',          'wave.view'],
    'wave_print'     => ['wave_print.php',     'wave.view'],
    'notes'          => ['notes.php',          'attach.view'],
    'pallets'        => ['pallets.php',        'pallet.edit'],
    'blocked'        => ['blocked.php',        'stock.view'],
    'claims'         => ['claims.php',         'claim.view'],
    'serials'        => ['serials.php',        'serial.view'],
    'kits'           => ['kits.php',           'stock.view'],
    'shipments'      => ['shipments.php',      'shipment.view'],
    'shipment_view'  => ['shipment_view.php',  'shipment.view'],
    'shipment_print' => ['shipment_print.php', 'shipment.view'],
    'carriers'       => ['carriers.php',       'shipment.view'],
    'serials_item'   => ['serials_item.php',   'stock.view'],
    'claim_view'     => ['claim_view.php',     'claim.view'],
    'errors'         => ['errors.php',         'admin.errors'],
    'pallet_label'   => ['pallet_label.php',   'pallet.edit'],
    'accounting'     => ['accounting.php',     'export.accounting'],
    'reports'        => ['reports.php',        'report.view'],
    'import'         => ['import.php',         null],
    'users'          => ['users.php',          'admin.users'],
    'roles'          => ['roles.php',          'admin.roles'],
    'company'        => ['company.php',        'admin.company'],
    'series'         => ['series.php',         'admin.series'],
    'audit'          => ['audit.php',          'admin.audit'],
    'integrity'      => ['integrity.php',      'admin.company'],
    'data_reset'     => ['data_reset.php',     'data.reset'],
    'license'        => ['license.php',        'admin.license'],
    'sessions'       => ['sessions.php',       'admin.users'],
    'profile'        => ['profile.php',        null],
    'update'         => ['update.php',         null],   /* stránka sama overí správcu systému */
];

$page = get_str('p', 'dashboard');
if (!isset($ROUTES[$page])) {
    $page = 'dashboard';
}
[$file, $perm] = $ROUTES[$page];

/* Presný dôvod zamietnutia: licencia (modul) alebo rola (právo). */
$DENY_REASON = '';
if (!License::blocked()) {
    $mod = License::PAGE_MODULES[$page] ?? ($perm !== null ? License::moduleOfPerm($perm) : 'CORE');
    if (!License::has($mod)) {
        $DENY_REASON = License::denyReason($mod);
    }
}
if ($DENY_REASON === '' && $perm !== null && !Auth::can($perm)) {
    $DENY_PERM = $perm;
}
if ($DENY_REASON !== '' || isset($DENY_PERM)) {
    http_response_code(403);
    $PAGE_TITLE = 'Prístup zamietnutý';
    include __DIR__ . '/../views/header.php';
    include __DIR__ . '/../views/403.php';
    include __DIR__ . '/../views/footer.php';
    exit;
}

/* Neplatná alebo vypršaná licencia: systém sa zastaví na stránke licencie.
   Ostáva len to, čo treba na nápravu – licencia, profil, aktualizácia. */
if (License::blocked() && !in_array($page, ['license', 'profile', 'update', 'prirucka'], true)) {
    if (Auth::can('admin.license')) {
        redirect(url('license'));
    }
    http_response_code(402);
    $FATAL_TITLE = 'Licencia systému neplatí';
    $FATAL_LEAD  = License::current()['warn'] . ' Obráťte sa na správcu systému.';
    require __DIR__ . '/../views/fatal.php';
    exit;
}
/* raz za deň sa inštalácia nahlási licenčnému portálu (ak je nastavený) –
   až po odoslaní stránky, aby používateľ nečakal */
register_shutdown_function(static function (): void {
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    try {
        License::checkin();
    } catch (Throwable) {
    }
    try {
        AppRelease::mirror();     /* kópia aplikácie pre Android na server (práca bez internetu) */
    } catch (Throwable) {
    }
});

if ($page !== 'api') {
    Usage::bump('web_views');      /* len počet – pozri src/usage.php */
}
$CURRENT_PAGE = $page;
$pagePath = __DIR__ . '/../pages/' . $file;
if (!is_file($pagePath)) {
    http_response_code(404);
    die('Stránka nenájdená: ' . h($file));
}

/* Zastaraná databáza je najčastejšia príčina bielej stránky po aktualizácii –
   radšej to povieme zrozumiteľne než aby server vrátil holú chybu 500. */
if (!SchemaCheck::isCurrent()) {
    $missing = SchemaCheck::missing();
    if ($missing) {
        http_response_code(503);
        $FATAL_TITLE = 'Databázu treba aktualizovať';
        $FATAL_LEAD  = 'Kód je novší než databáza.';
        $FATAL_MIGRATIONS = $missing;
        require __DIR__ . '/../views/fatal.php';
        exit;
    }
}

try {
    require $pagePath;
} catch (Throwable $e) {
    /* Chyba sa zapíše do evidencie, aby o nej vedel aj ten, kto nemá
       prístup k logu servera. Zápis sám nikdy nevyhodí chybu. */
    AppErrors::record($e, (string)($_GET['p'] ?? ''),
        SchemaCheck::looksLikeSchemaError($e) ? 'DB' : 'EXCEPTION');
    http_response_code(500);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $FATAL_MIGRATIONS = [];
    if (SchemaCheck::looksLikeSchemaError($e)) {
        SchemaCheck::forget();
        $FATAL_MIGRATIONS = SchemaCheck::missing();
        $FATAL_TITLE = 'Databázu treba aktualizovať';
        $FATAL_LEAD  = 'Dotaz zlyhal na chýbajúcej tabuľke alebo stĺpci.';
    } else {
        $FATAL_TITLE = 'Chyba aplikácie';
        $FATAL_LEAD  = 'Stránku sa nepodarilo zobraziť.';
    }
    $FATAL_DETAIL = cfg('app.debug', false) && Auth::isSuperadmin()
        ? $e->getMessage() . "\n\n" . $e->getFile() . ':' . $e->getLine() . "\n\n" . $e->getTraceAsString()
        : '';
    require __DIR__ . '/../views/fatal.php';
    exit;
}
