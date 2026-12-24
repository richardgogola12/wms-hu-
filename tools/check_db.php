<?php
/**
 * KONTROLA AKTUÁLNOSTI DATABÁZY
 *
 *     php tools/check_db.php
 *
 * Vypíše, ktoré migrácie ešte neboli spustené. Vhodné pustiť po každej
 * aktualizácii kódu – návratový kód 1 znamená, že databáza nie je aktuálna.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

$missing = SchemaCheck::missing();
$db = (string)cfg('db.name', 'wms_helios');

echo "Databáza: $db\n";
echo str_repeat('-', 66) . "\n";

if (!$missing) {
    echo "Databáza je aktuálna – všetky migrácie sú spustené.\n";
    exit(0);
}

echo "CHÝBAJÚCE MIGRÁCIE:\n\n";
foreach ($missing as $file => $items) {
    echo '  ' . $file . "\n";
    foreach ($items as $i) {
        echo '      chýba: ' . $i . "\n";
    }
    echo "\n";
}
echo str_repeat('-', 66) . "\n";
echo "Spustite ich v tomto poradí (najprv záloha!):\n\n";
echo "  php tools/backup.php\n";
foreach (array_keys($missing) as $file) {
    echo "  mysql -u root -p $db < install/$file\n";
}
echo "\n";
exit(1);
