<?php
/**
 * TEST ODOSIELANIA POŠTY
 *
 *     php tools/test_mail.php vasa@adresa.sk
 *     php tools/test_mail.php vasa@adresa.sk --debug    # vypíše komunikáciu so serverom
 *
 * Overí nastavenie SMTP z config.php tak, že naozaj odošle skúšobnú správu.
 * Použite po každej zmene poštových údajov – je to rýchlejšie než čakať,
 * kým sa chyba prejaví na zabudnutom hesle.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

$to = $argv[1] ?? '';
$debug = in_array('--debug', $argv, true);

if ($to === '' || str_starts_with($to, '--')) {
    echo "Použitie: php tools/test_mail.php adresa@prijemcu.sk [--debug]\n";
    exit(1);
}

$smtp = cfg('smtp', []);
echo "NASTAVENIE\n";
echo str_repeat('-', 60) . "\n";
if (!empty($smtp['host'])) {
    printf("  server      : %s:%d\n", $smtp['host'], (int)($smtp['port'] ?? 587));
    printf("  šifrovanie  : %s\n", $smtp['encryption'] ?: 'žiadne');
    printf("  prihlásenie : %s\n", $smtp['username'] ?: '(bez prihlásenia)');
    printf("  odosielateľ : %s\n", $smtp['from_email'] ?? '?');
    printf("  overiť cert.: %s\n", !empty($smtp['verify_peer']) ? 'áno' : 'nie');
} else {
    echo "  SMTP nie je nastavené – použije sa funkcia mail() zo servera.\n";
    echo "  sekcia mail.enabled: " . (cfg('mail.enabled', false) ? 'áno' : 'NIE') . "\n";
}
echo str_repeat('-', 60) . "\n\n";

echo "Odosielam skúšobnú správu na {$to} …\n\n";
$t0 = microtime(true);
$ok = Mailer::send(
    $to,
    'Skúšobná správa – ' . cfg('app.name', 'WMS'),
    "Toto je skúšobná správa zo skladového systému.\n\n"
    . "Ak ju čítate, odosielanie pošty je nastavené správne\n"
    . "a funguje aj obnova zabudnutého hesla.\n\n"
    . 'Odoslané: ' . date('d.m.Y H:i:s') . "\n"
);
$ms = (int)round((microtime(true) - $t0) * 1000);

if ($debug || !$ok) {
    echo "KOMUNIKÁCIA SO SERVEROM\n" . str_repeat('-', 60) . "\n";
    foreach (Mailer::$log as $l) {
        echo '  ' . $l . "\n";
    }
    echo str_repeat('-', 60) . "\n\n";
}

if ($ok) {
    echo "HOTOVO – správa odoslaná za {$ms} ms.\n";
    echo "Skontrolujte schránku vrátane nevyžiadanej pošty.\n";
    exit(0);
}

echo "ZLYHALO: " . Mailer::$lastError . "\n\n";
echo "Čo preveriť:\n";
echo "  · port a šifrovanie – 587 patrí k STARTTLS, 465 k ssl\n";
echo "  · meno a heslo – pri väčšine hostingov je menom celá e-mailová adresa\n";
echo "  · odosielateľ (from_email) musí patriť k tej istej doméne\n";
echo "  · firewall hostingu – niektorí poskytovatelia blokujú odchádzajúci port 25\n";
echo "  · pri samopodpísanom certifikáte skúste 'verify_peer' => false\n";
exit(1);
