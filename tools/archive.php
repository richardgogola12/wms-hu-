<?php
/**
 * ARCHIVÁCIA STARÝCH ZÁZNAMOV
 *
 *     php tools/archive.php --report            # čo by sa archivovalo
 *     php tools/archive.php --years 3           # návrh pre inú hranicu
 *     php tools/archive.php --run --years 5     # vykoná archiváciu
 *     php tools/archive.php --run --years 5 --company 2
 *
 * Prečo to treba:
 *
 * Tabuľka pohybov rastie navždy. Po piatich rokoch prevádzky má sklad
 * so sto pohybmi denne okolo 180 tisíc riadkov, po desiatich 360 tisíc.
 * Prehľady nad nimi sa spomaľujú a záloha trvá dlhšie – a nikto sa
 * desať rokov staré pohyby nepozerá.
 *
 * Čo sa deje a čo sa NEDEJE:
 *
 *   – Pohyby sa KOPÍRUJÚ do `stock_movements_archive` a z pracovnej
 *     tabuľky sa zmažú. Nie sú stratené, len nie sú v ceste.
 *   – Stav skladu sa NEMENÍ. `stock_items` drží súčasný stav a ten
 *     archiváciou nijako netrpí – sú to dve nezávislé veci.
 *   – Doklady sa NEMAŽÚ. Doklad je účetný záznam a archivuje sa podľa
 *     zákona, nie podľa výkonu databázy.
 *   – Pohyby dokladu, ktorý ešte nie je uzavretý v uzavretom období,
 *     sa nearchivujú.
 *
 * Hranica je zámerne vysoká (5 rokov) a nič sa nedeje samo – archiváciu
 * treba spustiť ručne s `--run`. Dáta, ktoré zmiznú samy od seba, sú
 * horšie než databáza, ktorá je o niečo väčšia.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

$years   = 5;
$doRun   = in_array('--run', $argv, true);
$company = 0;
for ($i = 1; $i < count($argv); $i++) {
    if ($argv[$i] === '--years') {
        $years = max(1, (int)($argv[++$i] ?? 5));
    } elseif ($argv[$i] === '--company') {
        $company = (int)($argv[++$i] ?? 0);
    }
}
$cut = date('Y-m-d', strtotime('-' . $years . ' years'));

echo "Archivácia pohybov starších ako $cut (hranica $years "
   . ($years === 1 ? 'rok' : ($years < 5 ? 'roky' : 'rokov')) . ")\n\n";

/* ---------------------------------------------------------------------
 * Archívna tabuľka
 *
 * Vytvára sa z pracovnej, takže má presne tie isté stĺpce a nemôže sa
 * s ňou rozísť pri ďalšej migrácii. Nemá cudzie kľúče ani indexy nad
 * rámec primárneho – je to odkladisko, nie pracovná tabuľka.
 * ------------------------------------------------------------------- */
$exists = (int)DB::val(
    "SELECT COUNT(*) FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements_archive'",
    [], 0
);
if (!$exists) {
    if (!$doRun) {
        echo "Archívna tabuľka stock_movements_archive ešte neexistuje – vytvorí sa pri --run.\n\n";
    } else {
        DB::q('CREATE TABLE `stock_movements_archive` LIKE `stock_movements`');
        /* Cudzie kľúče v odkladisku len prekážajú: doklad sa môže
           medzitým zmazať a archív by to zablokoval. */
        foreach (DB::all(
            "SELECT CONSTRAINT_NAME AS n FROM information_schema.TABLE_CONSTRAINTS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements_archive'
                AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
        ) as $fk) {
            DB::q('ALTER TABLE `stock_movements_archive` DROP FOREIGN KEY `'
                  . (string)$fk['n'] . '`');
        }
        echo "Archívna tabuľka stock_movements_archive vytvorená.\n\n";
    }
}

/* ---------------------------------------------------------------------
 * Čo by sa archivovalo
 * ------------------------------------------------------------------- */
$arg = ['d' => $cut];
$whereCo = '';
if ($company > 0) {
    $whereCo = ' AND m.company_id = :co';
    $arg['co'] = $company;
}

$rows = DB::all(
    "SELECT c.id, c.code, c.name,
            COUNT(m.id) AS old_cnt,
            MIN(m.movement_date) AS oldest,
            (SELECT COUNT(*) FROM stock_movements m2
              WHERE m2.company_id = c.id) AS total_cnt
       FROM companies c
       LEFT JOIN stock_movements m ON m.company_id = c.id AND m.movement_date < :d
      WHERE 1 = 1" . str_replace('m.company_id', 'c.id', $whereCo) . "
      GROUP BY c.id, c.code, c.name
      ORDER BY c.code",
    $arg
);

$grandOld = 0;
printf("%-10s %-28s %10s %10s  %s\n", 'Kód', 'Spoločnosť', 'na archív', 'celkom', 'najstarší');
foreach ($rows as $r) {
    $grandOld += (int)$r['old_cnt'];
    printf("%-10s %-28s %10d %10d  %s\n",
        (string)$r['code'], mb_strimwidth((string)$r['name'], 0, 27, '…'),
        (int)$r['old_cnt'], (int)$r['total_cnt'],
        $r['oldest'] ? date('d.m.Y', strtotime((string)$r['oldest'])) : '—');
}
echo "\nNa archiváciu celkom: $grandOld pohybov\n";

/* Uzavreté obdobia – pohyb z otvoreného obdobia sa nearchivuje, lebo
   sa s ním ešte môže pracovať (storno, oprava dokladu). */
$openOld = (int)DB::val(
    "SELECT COUNT(*) FROM stock_movements m
       JOIN documents d ON d.id = m.document_id
      WHERE m.movement_date < :d AND d.status <> 'POSTED'" . $whereCo,
    $arg, 0
);
if ($openOld > 0) {
    echo "Z toho $openOld pohybov patrí dokladom, ktoré nie sú realizované – tie zostanú.\n";
}

if (!$doRun) {
    echo "\nNič sa nezmenilo. Archiváciu spustíte:\n";
    echo "  php tools/archive.php --run --years $years\n";
    echo "Pred spustením si urobte zálohu:  php tools/backup.php\n";
    exit(0);
}

if ($grandOld === 0) {
    echo "\nNie je čo archivovať.\n";
    exit(0);
}

/* ---------------------------------------------------------------------
 * Vykonanie
 *
 * Po dávkach po 5000 riadkov: jedna obrovská transakcia by držala
 * zámky na celej tabuľke a sklad by medzitým nemohol pracovať.
 * ------------------------------------------------------------------- */
echo "\nArchivujem…\n";
$moved = 0;
$batch = 5000;

while (true) {
    DB::begin();
    try {
        /* Archivuje sa len to, čo už nikto nebude potrebovať.
        
           Storno dokladu zostavuje opačné pohyby výhradne z
           `stock_movements`. Keď sa pohyby odnesú do archívu, storno
           nemá z čoho stavať – kedysi prepísalo doklad na CANCELLED a
           zásobu nechalo navýšenú, ticho a nenávratne. Preto sa
           neberú pohyby dokladov v uzavretom období: tie sa už
           stornovať nedajú, opravujú sa opravným dokladom. */
        $ids = DB::all(
            "SELECT m.id FROM stock_movements m
               JOIN documents d ON d.id = m.document_id
              WHERE m.movement_date < :d AND d.status = 'POSTED'
                AND EXISTS (SELECT 1 FROM companies co
                             WHERE co.id = d.company_id
                               AND co.locked_until IS NOT NULL
                               AND d.doc_date <= co.locked_until)" . $whereCo . "
              ORDER BY m.id LIMIT " . $batch,
            $arg
        );
        if (!$ids) {
            DB::commit();
            break;
        }
        $list = implode(',', array_map(static fn($r) => (int)$r['id'], $ids));

        DB::q("INSERT INTO stock_movements_archive
               SELECT * FROM stock_movements WHERE id IN ($list)");
        DB::q("DELETE FROM stock_movements WHERE id IN ($list)");
        DB::commit();

        $moved += count($ids);
        echo "  presunutých $moved…\n";
    } catch (Throwable $e) {
        DB::rollback();
        fwrite(STDERR, "ARCHIVÁCIA ZLYHALA po $moved riadkoch: " . $e->getMessage() . "\n");
        fwrite(STDERR, "Databáza je v poriadku – dávka sa vrátila. Zistite príčinu a spustite znova.\n");
        exit(1);
    }
}

/* Kontrola: v archíve musí byť presne to, čo z pracovnej tabuľky zmizlo. */
$inArchive = (int)DB::val('SELECT COUNT(*) FROM stock_movements_archive', [], 0);
echo "\nPresunutých: $moved\n";
echo "V archíve celkom: $inArchive\n";

try {
    Audit::log('SYSTEM', 0, 'ARCHIVE',
        'Archivácia pohybov starších ako ' . $cut . ': ' . $moved . ' riadkov');
} catch (Throwable $e) {
    /* audit nie je kritický */
}

echo "\nHotovo. Stav skladu sa nezmenil – archivujú sa len pohyby.\n";
echo "Staré pohyby sú v stock_movements_archive a dajú sa odtiaľ kedykoľvek prečítať:\n";
echo "  SELECT * FROM stock_movements_archive WHERE product_id = … ORDER BY movement_date;\n";
exit(0);
