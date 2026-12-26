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
       raz denne hlási (…/api/checkin.php). */
    'portal_url'  => 'https://licencie.vasafirma.sk',
    /* Súkromný kľúč na podpisovanie licencií. Mimo webu, alebo v storage/
       (je chránený .htaccess). NIKDY ho nedávajte do repozitára. */
    'private_key' => __DIR__ . '/storage/private.pem',
];
