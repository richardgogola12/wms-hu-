<?php
/* Licenčný portál WMS – nastavenie. Skopírujte ako config.php. */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'wms_licencie',
        'user' => '',
        'pass' => '',
    ],
    /* Verejná adresa portálu – dostane ju každá licencia a WMS sa sem
       každú hodinu hlási (…/api/checkin.php). */
    'portal_url'  => 'https://licencie.vasafirma.sk',
    /* Súkromný kľúč na podpisovanie licencií. Mimo webu, alebo v storage/
       (je chránený .htaccess). NIKDY ho nedávajte do repozitára. */
    'private_key' => __DIR__ . '/storage/private.pem',

    /* ---------------- bezpečnosť ---------------- */
    /* Správu portálu smú otvoriť len tieto IP adresy (prázdne = odkiaľkoľvek).
       Hlásenie inštalácií (api/checkin.php) to neobmedzuje. Odporúčané. */
    'admin_ips' => [],
    /* Ak portál beží za reverznou proxy (Cloudflare, nginx), jej IP adresa –
       až potom sa verí hlavičke X-Forwarded-For. */
    'trusted_proxies' => [],
    /* Okamžité odoslanie zmeny licencie smie ísť aj na http:// (bez šifrovania). */
    'allow_http_push' => true,
    /* Smie portál posielať zmeny na neverejné adresy (192.168.x.x, 10.x…)?
       Necháva sa vypnuté – inak by sa cez podvrhnutú adresu dalo siahnuť
       do vnútornej siete servera portálu. */
    'allow_private_push' => false,

    /* Aktualizácia portálu z GitHubu (Nastavenia → Aktualizácia portálu).
       Token treba len pre súkromný repozitár. */
    'update' => ['repo' => 'richardgogola12/wms-hu-', 'branch' => 'main', 'token' => ''],
];
