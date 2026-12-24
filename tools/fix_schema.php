<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   /* len z príkazového riadka */
/**
 * Porovná živú databázu so súborom install/schema.sql a dorovná rozdiel.
 *
 * Načo to je: migrácia v MySQL je jeden veľký ALTER. Keď v ňom čo i len
 * jeden stĺpec už existuje, zlyhá celý príkaz a ostatné stĺpce sa
 * nepridajú – a to potichu. Databáza potom vyzerá aktualizovane, ale
 * polovica stĺpcov chýba a zistí sa to až pri prvej chybe za behu.
 *
 * Tento nástroj si vezme schému ako pravdu, pozrie, čo v databáze
 * naozaj je, a vypíše presne tie príkazy, ktoré chýbajú.
 *
 * Použitie:
 *   php tools/fix_schema.php            vypíše, čo chýba (nič nemení)
 *   php tools/fix_schema.php --apply    rovno to aj spustí
 *
 * Pridáva len chýbajúce tabuľky a stĺpce. Nikdy nič nemaže ani nemení
 * typ existujúceho stĺpca – to by mohlo zahodiť dáta a patrí to do ruky
 * človeka, nie skriptu.
 */

require __DIR__ . '/../src/bootstrap.php';

$apply = in_array('--apply', $argv, true);
$schemaFile = __DIR__ . '/../install/schema.sql';

if (!is_file($schemaFile)) {
    fwrite(STDERR, "Nenašiel som install/schema.sql\n");
    exit(2);
}

echo str_repeat('=', 74), "\n";
echo " POROVNANIE DATABÁZY SO SCHÉMOU\n";
echo str_repeat('=', 74), "\n";

/* ------------------------------------------------ 1. schéma zo súboru */
$sql = (string)file_get_contents($schemaFile);

/** @var array<string,array<string,string>> tabuľka => stĺpec => definícia */
$want = [];
/** @var array<string,string> tabuľka => celý CREATE TABLE */
$create = [];

preg_match_all('/CREATE TABLE\s+`(\w+)`\s*\((.*?)\n\)\s*ENGINE[^;]*;/si', $sql, $m, PREG_SET_ORDER);
foreach ($m as $t) {
    $name = $t[1];
    $create[$name] = $t[0];
    foreach (explode("\n", $t[2]) as $line) {
        $line = trim($line);
        if (preg_match('/^`(\w+)`\s+([A-Za-z].*?),?\s*(--.*)?$/', $line, $c)) {
            $want[$name][$c[1]] = rtrim($c[2], ',');
        }
    }
}
echo 'V schéme: ', count($want), " tabuliek\n";

/* --------------------------------------------- 2. čo je v databáze */
try {
    $db = (string)DB::val('SELECT DATABASE()');
} catch (Throwable $e) {
    fwrite(STDERR, "Nepodarilo sa pripojiť k databáze: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Skontrolujte sekciu 'db' v config.php.\n");
    exit(2);
}
echo 'Databáza: ', $db, "\n\n";

$have = [];
foreach (DB::all(
    'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = :d ORDER BY TABLE_NAME, ORDINAL_POSITION',
    ['d' => $db]
) as $r) {
    $have[(string)$r['TABLE_NAME']][(string)$r['COLUMN_NAME']] = true;
}

/* ------------------------------------------------- 3. čo chýba */
$missingTables = [];
$missingCols   = [];

foreach ($want as $table => $cols) {
    if (!isset($have[$table])) {
        $missingTables[] = $table;
        continue;
    }
    foreach ($cols as $col => $def) {
        if (!isset($have[$table][$col])) {
            $missingCols[] = [$table, $col, $def];
        }
    }
}

/* tabuľky navyše len vypíšeme – mazať ich nebudeme */
$extra = array_diff(array_keys($have), array_keys($want));

if (!$missingTables && !$missingCols) {
    echo "Databáza sedí so schémou – nič nechýba.\n";
    if ($extra) {
        echo "\nTabuľky navyše (schéma ich nepozná, nechávam tak):\n";
        foreach ($extra as $t) {
            echo '   ', $t, "\n";
        }
    }
    echo str_repeat('-', 74), "\n";
    echo "VÝSLEDOK:  OK\n";
    exit(0);
}

$stmts = [];

foreach ($missingTables as $t) {
    echo "CHÝBA TABUĽKA  $t\n";
    $stmts[] = $create[$t];
}
foreach ($missingCols as [$t, $c, $def]) {
    echo "CHÝBA STĹPEC   $t.$c\n";
    $stmts[] = "ALTER TABLE `$t` ADD COLUMN `$c` $def;";
}

echo "\n", str_repeat('-', 74), "\n";
echo 'Chýba: ', count($missingTables), ' tabuliek, ', count($missingCols), " stĺpcov\n";
echo str_repeat('-', 74), "\n\n";

if (!$apply) {
    echo "Nasledujúce príkazy to dorovnajú. Spustite ich, alebo zavolajte\n";
    echo "tento nástroj znova s prepínačom --apply:\n\n";
    foreach ($stmts as $s) {
        echo $s, "\n";
    }
    echo "\nNajprv si spravte zálohu: php tools/backup.php\n";
    exit(1);
}

/* ------------------------------------------------- 4. aplikovanie */
echo "Spúšťam…\n";
$ok = 0;
$bad = 0;
foreach ($stmts as $s) {
    try {
        DB::q($s);
        echo '   OK    ', mb_substr(preg_replace('/\s+/', ' ', $s) ?? '', 0, 90), "\n";
        $ok++;
    } catch (Throwable $e) {
        echo '   CHYBA ', mb_substr(preg_replace('/\s+/', ' ', $s) ?? '', 0, 70), "\n";
        echo '         ', $e->getMessage(), "\n";
        $bad++;
    }
}

echo "\n", str_repeat('-', 74), "\n";
echo $bad === 0
    ? "VÝSLEDOK:  OK – dorovnaných $ok zmien.\n"
    : "VÝSLEDOK:  $ok zmien prešlo, $bad zlyhalo. Zvyšok doplňte ručne.\n";
echo str_repeat('-', 74), "\n";
exit($bad === 0 ? 0 : 1);
