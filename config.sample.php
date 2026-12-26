<?php
/* VZOR NASTAVENIA – skopírujte ako config.php a doplňte údaje.
   Aktualizácia config.php nikdy neprepíše. */
/**
 * WMS – konfigurácia
 * Uprav podľa svojho servera.
 */
return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'wms',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'name'            => 'WMS',   // len predvolený – názov a logo nastavuje správca v aplikácii
        'version'         => '1.0.0',
        /* Podrobný výpis chyby aj so stopou zásobníka. Na ostrom
           serveri musí zostať vypnutý – výpis obsahuje SQL aj hodnoty
           parametrov, z ktorých sa dá poskladať celá schéma. */
        'debug'           => false,
        /* Odkiaľ systém beží. Používa to e-mail na obnovu hesla. Keď sa
           nevyplní, odkaz sa zostaví z hlavičky Host, ktorú vie podvrhnúť
           ktokoľvek – a obeti potom príde platný odkaz na cudzí server. */
        'base_url'        => '',            // napr. 'https://wms.firma.sk'
        'rows_per_page'   => 50,
        'session_name'    => 'WMSSESSID',
        'session_timeout' => 3600 * 8,      // 8 hodín
        'force_https'     => true,          // http:// sa presmeruje na https://
        'allow_register'  => false,         // registrácia je možná len pri prvom spustení (prázdny systém)
        'date_format'     => 'd.m.Y',
        'datetime_format' => 'd.m.Y H:i',
    ],
    'backup' => [
        // Zálohovanie databázy (tools/backup.php). Vyžaduje mysqldump a gzip.
        'dir'       => __DIR__ . '/storage/backups',
        'keep'      => 14,          // koľko posledných záloh ponechať
        'mysqldump' => 'mysqldump', // prípadne plná cesta k programu
    ],
    'audit' => [
        // Archivácia auditného denníka (tools/archive_audit.php)
        'keep_months'            => 24,   // koľko mesiacov držať v databáze
        'anonymize_after_months' => 6,    // po tomto čase zmazať IP a prehliadač
        'archive_dir'            => __DIR__ . '/storage/archives',
    ],
    'smtp' => [
        // Odosielanie pošty cez SMTP. Keď je 'host' prázdny, použije sa
        // funkcia mail() zo servera podľa sekcie 'mail' nižšie.
        'host'        => '',
        'port'        => 587,              // 587 = STARTTLS, 465 = SSL
        'encryption'  => 'STARTTLS',       // 'STARTTLS' | 'ssl' | '' (bez šifrovania)
        'username'    => '',
        'password'    => '',
        'from_email'  => '',
        'from_name'   => 'WMS',
        'timeout'     => 15,
        'verify_peer' => true,             // false len pri samopodpísanom certifikáte
    ],
    'reset' => [
        // Obnova zabudnutého hesla
        'enabled'      => true,
        'ttl_minutes'  => 60,              // ako dlho platí odkaz z e-mailu
        'max_per_hour' => 5,               // koľko žiadostí z jednej IP za hodinu
    ],
    'mail' => [
        // Upozornenia na podlimitné zásoby (tools/notify_lowstock.php).
        // Vyžaduje funkčné odosielanie pošty na serveri (PHP mail()).
        'enabled'  => false,
        'from'     => 'wms@example.sk',
        'to'       => '',          // prázdne = použije sa e-mail spoločnosti
        // Kam chodia upozornenia na chyby aplikácie (tools/notify_errors.php).
        // Prázdne = použije sa 'from'. Patrí sem adresa toho, kto chyby rieši.
        'admin_to' => '',
    ],

    /* Prevádzkovateľ systému – zobrazí sa na stránkach Ochrana osobných
       údajov, Cookies a Podmienky používania. Prázdne = údaje prvej
       spoločnosti v systéme. */
    'legal' => [
        'operator' => '',   // napr. 'Vaša firma s.r.o.'
        'address'  => '',   // ulica, PSČ, mesto
        'ico'      => '',
        'email'    => '',   // kontakt pre otázky k osobným údajom
        'phone'    => '',
    ],

    /* Aktualizácia systému z GitHubu (Správa systému → Aktualizácia systému). */
    'update' => [
        'repo'   => 'richardgogola12/wms-hu-',
        'branch' => 'main',
        'token'  => '',   // len pre súkromný repozitár
    ],
];
