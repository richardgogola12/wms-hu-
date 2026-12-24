<?php
/**
 * OBNOVA DATABÁZY ZO ZÁLOHY
 *
 *     php tools/restore.php --list                 # čo je k dispozícii
 *     php tools/restore.php --verify               # overí poslednú zálohu (nič nemení)
 *     php tools/restore.php --verify <súbor>       # overí konkrétnu zálohu
 *     php tools/restore.php --test                 # obnoví do dočasnej databázy a porovná
 *     php tools/restore.php --into wms_kopia       # obnoví do inej databázy
 *     php tools/restore.php --force                # obnoví do ostrej databázy (prepíše ju!)
 *
 * Prečo tento skript existuje:
 *
 * Záloha, ktorú nikto nikdy neobnovil, nie je záloha – je to súbor.
 * Prvý pokus o obnovu sa typicky robí vo chvíli, keď je databáza
 * stratená, a práve vtedy sa zistí, že archív je skrátený, chýbajú
 * v ňom tabuľky alebo ho zapísal iný používateľ a nedá sa prečítať.
 *
 * Preto sú tu dva bezpečné režimy, ktoré sa dajú pustiť kedykoľvek aj
 * na ostrom serveri:
 *
 *   --verify  prečíta archív a overí, že je celý (gzip má kontrolný
 *             súčet), že obsahuje očakávané tabuľky a že je ukončený
 *             tak, ako mysqldump končí. Netrvá dlho a nič nemení.
 *
 *   --test    obnoví zálohu do dočasnej databázy, porovná počty tabuliek
 *             a riadkov s ostrou a dočasnú databázu zmaže. Toto je
 *             jediná skutočná odpoveď na otázku „funguje naša záloha".
 *
 * Do cronu sa hodí týždenná skúška:
 *     15 4 * * 0  php /cesta/wms/tools/restore.php --test >> /var/log/wms-restore.log 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

$cfg = cfg('backup', []);
$dir = (string)($cfg['dir'] ?? __DIR__ . '/../storage/backups');
$db  = cfg('db', []);
$mysql = (string)($cfg['mysql'] ?? 'mysql');

$argvRest = array_slice($argv, 1);
$flags = [];
$files = [];
$into  = '';
for ($i = 0; $i < count($argvRest); $i++) {
    $a = $argvRest[$i];
    if ($a === '--into') {
        $into = (string)($argvRest[++$i] ?? '');
    } elseif (str_starts_with($a, '--')) {
        $flags[] = $a;
    } else {
        $files[] = $a;
    }
}

/** Zoznam záloh, najnovšia prvá. */
function restore_backups(string $dir): array
{
    $f = glob($dir . '/*.sql.gz') ?: [];
    usort($f, static fn($a, $b) => filemtime($b) <=> filemtime($a));
    return $f;
}

/** Vyberie zálohu zo zadaného argumentu alebo tú najnovšiu. */
function restore_pick(string $dir, array $files): ?string
{
    if ($files) {
        $p = $files[0];
        if (is_file($p)) {
            return $p;
        }
        $p2 = rtrim($dir, '/') . '/' . basename($p);
        return is_file($p2) ? $p2 : null;
    }
    $all = restore_backups($dir);
    return $all[0] ?? null;
}

/** Príkaz pre klienta mysql s heslom v premennej prostredia. */
function restore_mysql_cmd(array $db, string $mysql, string $dbName, string $extra = ''): string
{
    return sprintf(
        'MYSQL_PWD=%s %s --host=%s --user=%s --default-character-set=utf8mb4 %s %s',
        escapeshellarg((string)($db['pass'] ?? '')),
        escapeshellcmd($mysql),
        escapeshellarg((string)($db['host'] ?? 'localhost')),
        escapeshellarg((string)($db['user'] ?? 'root')),
        $extra,
        escapeshellarg($dbName)
    );
}

/* =====================================================================
 * --list
 * ===================================================================== */
if (in_array('--list', $flags, true)) {
    $all = restore_backups($dir);
    if (!$all) {
        echo "V $dir nie je žiadna záloha.\n";
        exit(1);
    }
    echo "Zálohy v $dir (najnovšia prvá):\n";
    foreach ($all as $f) {
        printf("  %-40s %8.1f MB   %s\n", basename($f),
            filesize($f) / 1048576, date('d.m.Y H:i', filemtime($f)));
    }
    exit(0);
}

/* =====================================================================
 * --verify – prečíta archív bez toho, aby čokoľvek menil
 * ===================================================================== */
if (in_array('--verify', $flags, true) || $flags === []) {
    $file = restore_pick($dir, $files);
    if (!$file) {
        fwrite(STDERR, "Nenašla sa žiadna záloha.\n");
        exit(1);
    }
    echo 'Overujem ' . basename($file) . ' (' . round(filesize($file) / 1048576, 1) . " MB)\n";

    $fh = @gzopen($file, 'rb');
    if (!$fh) {
        fwrite(STDERR, "CHYBA: archív sa nedá otvoriť.\n");
        exit(1);
    }

    $tables = [];
    $bytes  = 0;
    $lines  = 0;
    $tail   = '';
    $inserts = 0;
    while (!gzeof($fh)) {
        $line = gzgets($fh, 1048576);
        if ($line === false) {
            break;
        }
        $bytes += strlen($line);
        $lines++;
        if (preg_match('/^CREATE TABLE `(\w+)`/', $line, $m)) {
            $tables[$m[1]] = true;
        } elseif (str_starts_with($line, 'INSERT INTO')) {
            $inserts++;
        }
        $t = trim($line);
        if ($t !== '') {
            $tail = $t;
        }
    }
    /* gzclose vráti chybu, keď je archív skrátený alebo poškodený –
       práve to chceme zistiť teraz a nie pri havárii. */
    $closed = gzclose($fh);

    $ok = true;
    printf("  rozbalené      : %.1f MB v %d riadkoch\n", $bytes / 1048576, $lines);
    printf("  tabuliek       : %d\n", count($tables));
    printf("  príkazov INSERT: %d\n", $inserts);

    if ($closed === false) {
        echo "  CHYBA: archív je poškodený alebo skrátený (gzip hlási chybu)\n";
        $ok = false;
    }

    /* Presná kontrola celistvosti: gzip má na konci uloženú veľkosť
       pôvodných dát. Keď sa nerovná tomu, čo sa naozaj rozbalilo,
       archív je skrátený – typicky keď sa počas zálohy zaplnil disk.
       Samotné čítanie to nemusí ohlásiť, preto sa to overuje takto. */
    $fp = @fopen($file, 'rb');
    if ($fp) {
        fseek($fp, -4, SEEK_END);
        $isize = unpack('V', (string)fread($fp, 4))[1] ?? -1;
        fclose($fp);
        if ($isize !== ($bytes % 4294967296)) {
            printf("  CHYBA: archív je skrátený – v hlavičke je %d B, "
                 . "rozbaliť sa dalo %d B\n", $isize, $bytes);
            $ok = false;
        } else {
            echo "  celistvosť     : veľkosť po rozbalení sedí s hlavičkou gzip\n";
        }
    }
    if (!str_contains($tail, 'Dump completed')) {
        echo '  CHYBA: archív nekončí riadkom „Dump completed" – mysqldump '
           . "pravdepodobne skončil predčasne\n";
        $ok = false;
    }

    /* Porovnanie so schémou: tabuľky, ktoré má aplikácia, musia v zálohe byť. */
    $schema = __DIR__ . '/../install/schema.sql';
    if (is_file($schema)) {
        $want = [];
        preg_match_all('/CREATE TABLE `(\w+)`/', (string)file_get_contents($schema), $m);
        foreach ($m[1] as $t) {
            $want[$t] = true;
        }
        $missing = array_diff(array_keys($want), array_keys($tables));
        if ($missing) {
            echo '  CHYBA: v zálohe chýbajú tabuľky: ' . implode(', ', $missing) . "\n";
            $ok = false;
        } else {
            echo "  schéma         : všetky tabuľky aplikácie sú v zálohe\n";
        }
    }

    echo $ok
        ? "VÝSLEDOK: záloha je čitateľná a kompletná.\n"
        : "VÝSLEDOK: ZÁLOHA JE NEPOUŽITEĽNÁ – zariaďte novú a zistite príčinu.\n";
    if ($ok) {
        echo "Pozor: toto overenie nehovorí, že sa dáta dajú načítať do MySQL.\n"
           . "Na to je --test, ktorý zálohu naozaj obnoví do dočasnej databázy.\n";
    }
    exit($ok ? 0 : 1);
}

/* =====================================================================
 * --test – obnova do dočasnej databázy a porovnanie s ostrou
 * ===================================================================== */
if (in_array('--test', $flags, true)) {
    $file = restore_pick($dir, $files);
    if (!$file) {
        fwrite(STDERR, "Nenašla sa žiadna záloha.\n");
        exit(1);
    }
    $live = (string)($db['name'] ?? '');
    $tmp  = $live . '_restore_test';

    echo 'Skúšobná obnova ' . basename($file) . " do databázy $tmp\n";
    echo "Ostrá databáza $live sa nemení.\n\n";

    /* 1. dočasná databáza načisto */
    $sql = sprintf('DROP DATABASE IF EXISTS `%s`; CREATE DATABASE `%s` '
        . 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;', $tmp, $tmp);
    $cmd = restore_mysql_cmd($db, $mysql, '', '-e ' . escapeshellarg($sql));
    exec($cmd . ' 2>&1', $o, $rc);
    if ($rc !== 0) {
        fwrite(STDERR, "Dočasnú databázu sa nepodarilo vytvoriť:\n" . implode("\n", $o) . "\n");
        fwrite(STDERR, "Používateľ $live potrebuje právo CREATE/DROP DATABASE.\n");
        exit(1);
    }

    /* 2. obnova */
    $t0 = microtime(true);
    $cmd = 'gunzip -c ' . escapeshellarg($file) . ' | '
         . restore_mysql_cmd($db, $mysql, $tmp);
    exec($cmd . ' 2>&1', $o, $rc);
    $secs = round(microtime(true) - $t0, 1);
    if ($rc !== 0) {
        fwrite(STDERR, "OBNOVA ZLYHALA (kód $rc) po $secs s:\n"
            . implode("\n", array_slice($o, 0, 20)) . "\n");
        exec(restore_mysql_cmd($db, $mysql, '',
            '-e ' . escapeshellarg("DROP DATABASE IF EXISTS `$tmp`;")));
        exit(1);
    }
    echo "Obnova prebehla za $secs s.\n";

    /* 3. porovnanie s ostrou databázou */
    $cmp = DB::all(
        'SELECT TABLE_NAME AS t, TABLE_SCHEMA AS s, TABLE_ROWS AS r
           FROM information_schema.TABLES
          WHERE TABLE_SCHEMA IN (:a, :b) AND TABLE_TYPE = \'BASE TABLE\'',
        ['a' => $live, 'b' => $tmp]
    );
    $liveT = $tmpT = [];
    foreach ($cmp as $row) {
        if ((string)$row['s'] === $live) {
            $liveT[(string)$row['t']] = (int)$row['r'];
        } else {
            $tmpT[(string)$row['t']] = (int)$row['r'];
        }
    }

    $ok = true;
    printf("  tabuliek ostro / v obnove: %d / %d\n", count($liveT), count($tmpT));
    $missing = array_diff(array_keys($liveT), array_keys($tmpT));
    if ($missing) {
        echo '  CHYBA: v obnove chýbajú tabuľky: ' . implode(', ', $missing) . "\n";
        $ok = false;
    }

    /* Presné počty riadkov pre tabuľky, na ktorých najviac záleží.
       TABLE_ROWS z information_schema je u InnoDB len odhad, preto sa
       tie dôležité spočítajú naozaj. */
    foreach (['companies', 'products', 'stock_items', 'stock_movements',
              'documents', 'document_items', 'users'] as $t) {
        if (!isset($liveT[$t]) || !isset($tmpT[$t])) {
            continue;
        }
        $a = (int)DB::val("SELECT COUNT(*) FROM `$live`.`$t`", [], 0);
        $b = (int)DB::val("SELECT COUNT(*) FROM `$tmp`.`$t`", [], 0);
        $diff = $a - $b;
        printf("  %-18s ostro %8d, v obnove %8d%s\n", $t, $a, $b,
            $diff === 0 ? '' : '   ROZDIEL ' . $diff);
        /* Rozdiel sám nie je chyba: medzi zálohou a dneškom sa pracovalo.
           Chyba je, keď je obnova prázdna, hoci ostro dáta sú. */
        if ($a > 0 && $b === 0) {
            echo "  CHYBA: tabuľka $t sa obnovila prázdna\n";
            $ok = false;
        }
    }

    /* 4. upratať */
    exec(restore_mysql_cmd($db, $mysql, '',
        '-e ' . escapeshellarg("DROP DATABASE IF EXISTS `$tmp`;")), $o2, $rc2);
    echo $rc2 === 0
        ? "Dočasná databáza zmazaná.\n"
        : "POZOR: dočasnú databázu $tmp sa nepodarilo zmazať – zmažte ju ručne.\n";

    try {
        Audit::log('SYSTEM', 0, 'RESTORE_TEST',
            'Skúšobná obnova ' . basename($file) . ($ok ? ' – v poriadku' : ' – ZLYHALA'));
    } catch (Throwable $e) {
        /* audit nie je kritický */
    }

    echo $ok
        ? "\nVÝSLEDOK: záloha sa dá obnoviť.\n"
        : "\nVÝSLEDOK: OBNOVA MÁ CHYBY – riešte to teraz, nie pri havárii.\n";
    exit($ok ? 0 : 1);
}

/* =====================================================================
 * --into / --force – skutočná obnova
 * ===================================================================== */
$target = $into !== '' ? $into : (string)($db['name'] ?? '');
$isLive = ($target === (string)($db['name'] ?? ''));

if ($isLive && !in_array('--force', $flags, true)) {
    echo "Toto by prepísalo ostrú databázu $target a všetko, čo v nej dnes je.\n"
       . "Keď to naozaj chcete, pridajte --force.\n"
       . "Bezpečnejšie je obnoviť do kópie:  php tools/restore.php --into {$target}_kopia\n";
    exit(1);
}

$file = restore_pick($dir, $files);
if (!$file) {
    fwrite(STDERR, "Nenašla sa žiadna záloha.\n");
    exit(1);
}

echo 'Obnovujem ' . basename($file) . " do databázy $target\n";
if ($isLive) {
    echo "POZOR: ostrá databáza bude prepísaná. Pokračujem za 5 sekúnd, Ctrl+C to zastaví.\n";
    sleep(5);
}

$sql = sprintf('CREATE DATABASE IF NOT EXISTS `%s` '
    . 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;', $target);
exec(restore_mysql_cmd($db, $mysql, '', '-e ' . escapeshellarg($sql)) . ' 2>&1', $o, $rc);
if ($rc !== 0) {
    fwrite(STDERR, "Databázu sa nepodarilo pripraviť:\n" . implode("\n", $o) . "\n");
    exit(1);
}

$t0  = microtime(true);
$cmd = 'gunzip -c ' . escapeshellarg($file) . ' | ' . restore_mysql_cmd($db, $mysql, $target);
exec($cmd . ' 2>&1', $o, $rc);
$secs = round(microtime(true) - $t0, 1);

if ($rc !== 0) {
    fwrite(STDERR, "OBNOVA ZLYHALA (kód $rc) po $secs s:\n"
        . implode("\n", array_slice($o, 0, 20)) . "\n");
    exit(1);
}

echo "Hotovo za $secs s.\n";
if (!$isLive) {
    echo "Obnovená kópia je v databáze $target – aplikácia naďalej pracuje s ostrou.\n";
} else {
    echo "Skontrolujte prihlásenie a stav skladu. Ak schéma nesúhlasí s kódom,\n"
       . "spustite chýbajúce migrácie z install/.\n";
}
exit(0);
