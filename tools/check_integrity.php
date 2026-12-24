<?php
/**
 * KONTROLA INTEGRITY SKLADOVÝCH DÁT (príkazový riadok)
 *
 *     php tools/check_integrity.php            # prejde všetky spoločnosti
 *     php tools/check_integrity.php --fix      # nájdené rozdiely aj opraví
 *
 * Do cronu napr. týždenne:  0 3 * * 1 php /cesta/wms/tools/check_integrity.php
 * Návratový kód 1 = našli sa problémy (dá sa naň naviazať upozornenie).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

$fix = in_array('--fix', $argv, true);
$companies = DB::all('SELECT id, code, name FROM companies WHERE is_active = 1 ORDER BY code');
$totalProblems = 0;

foreach ($companies as $co) {
    echo "\n" . str_repeat('=', 74) . "\n";
    echo 'SPOLOČNOSŤ: ' . $co['code'] . ' – ' . $co['name'] . "\n";
    echo str_repeat('=', 74) . "\n";

    $res = Integrity::run((int)$co['id']);
    foreach ($res['checks'] as $c) {
        $n = count($c['issues']);
        printf("  %-42s %s\n", $c['title'], $n === 0 ? 'OK' : 'ZISTENÍ: ' . $n);
        foreach (array_slice($c['issues'], 0, 20) as $iss) {
            echo '      · ' . $iss['what'] . ' – ' . $iss['detail'] . "\n";
        }
        if ($n > 20) {
            echo '      … a ďalších ' . ($n - 20) . "\n";
        }
    }
    $totalProblems += $res['problems'];

    if ($fix && $res['problems'] > 0) {
        $r = Integrity::repair((int)$co['id']);
        echo "\n  OPRAVA: " . $r['message'] . "\n";
    }
}

echo "\n" . str_repeat('-', 74) . "\n";
if ($totalProblems === 0) {
    echo "VÝSLEDOK: všetko sedí.\n";
    exit(0);
}
echo 'VÝSLEDOK: nájdených problémov: ' . $totalProblems
   . ($fix ? " (opravené)\n" : " – spustite s --fix alebo opravte cez web.\n");
exit(1);
