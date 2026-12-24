<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   /* len z príkazového riadka */
/**
 * Spustí všetky kontroly naraz.
 *
 * Päť nástrojov, jeden príkaz:
 *
 *     php tools/check_all.php
 *
 * Žiadny z nich nepotrebuje databázu, takže sa to dá pustiť kedykoľvek
 * – pred nasadením, po úprave, aj na cudzom počítači. Keď čokoľvek
 * zlyhá, skript skončí nenulovým návratovým kódom, takže sa dá zapojiť
 * aj do automatického overovania.
 *
 * Test proti skutočnej databáze je `tools/selftest.php` – ten sem
 * nepatrí, lebo potrebuje pripojenie.
 */

$root = dirname(__DIR__);
$php  = PHP_BINARY;

/* Python nemusí byť všade rovnako pomenovaný. */
$py = '';
foreach (['python3', 'python'] as $kandidat) {
    $kde = trim((string)shell_exec('command -v ' . escapeshellarg($kandidat) . ' 2>/dev/null'));
    if ($kde !== '') {
        $py = $kde;
        break;
    }
}

$kontroly = [
    ['Schéma databázy vs. SQL v kóde', $py, 'tools/check_schema.py'],
    ['Jeden inštalačný súbor',          $py, 'tools/check_sql.py'],
    ['Konzistencia aplikácie',          $py, 'tools/check_app.py'],
    ['Kancelárske obrazovky',           $php, 'tools/smoke_app.php'],
    ['Terminál',                        $php, 'tools/smoke_scan.php'],
];

$sirka = 74;
echo str_repeat('=', $sirka) . "\n";
echo " RGA WMS – všetky kontroly\n";
echo str_repeat('=', $sirka) . "\n\n";

$zlyhalo = [];
$preskocene = [];

foreach ($kontroly as [$nazov, $bin, $skript]) {
    if ($bin === '') {
        $preskocene[] = $nazov . ' (nenašiel sa Python)';
        printf("  %-42s PRESKOČENÉ\n", $nazov);
        continue;
    }
    $cmd = escapeshellarg($bin) . ' ' . escapeshellarg($root . '/' . $skript) . ' 2>&1';
    $vystup = [];
    $kod = 0;
    exec($cmd, $vystup, $kod);

    /* Z každej kontroly nás zaujíma jej posledný výrok. */
    $zhrnutie = '';
    foreach (array_reverse($vystup) as $r) {
        if (str_contains($r, 'VÝSLEDOK')) {
            $zhrnutie = trim(preg_replace('/^VÝSLEDOK:\s*/u', '', trim($r)) ?? '');
            break;
        }
    }
    printf("  %-42s %s\n", $nazov, $zhrnutie !== '' ? $zhrnutie : ($kod === 0 ? 'OK' : 'CHYBA'));

    if ($kod !== 0) {
        $zlyhalo[] = [$nazov, $vystup];
    }
}

echo "\n" . str_repeat('-', $sirka) . "\n";

if (!$zlyhalo) {
    echo "VŠETKO V PORIADKU";
    if ($preskocene) {
        echo ' (preskočené: ' . implode(', ', $preskocene) . ')';
    }
    echo "\n";
    echo str_repeat('-', $sirka) . "\n";
    echo "Test proti skutočnej databáze: php tools/selftest.php\n";
    exit(0);
}

echo 'ZLYHALO: ' . count($zlyhalo) . " z " . count($kontroly) . "\n";
echo str_repeat('-', $sirka) . "\n\n";
foreach ($zlyhalo as [$nazov, $vystup]) {
    echo "### $nazov\n";
    /* Dlhý výpis nikto nečíta – stačí koniec, kde sú chyby. */
    foreach (array_slice($vystup, -25) as $r) {
        echo '   ' . $r . "\n";
    }
    echo "\n";
}
exit(1);
