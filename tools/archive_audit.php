<?php
/**
 * ARCHIVÁCIA AUDITNÉHO DENNÍKA
 *
 *     php tools/archive_audit.php --dry-run      # len ukáže, čoho sa to týka
 *     php tools/archive_audit.php                # archivuje a zmaže staré záznamy
 *     php tools/archive_audit.php --anonymize    # staré záznamy len zbaví IP a prehliadača
 *
 * Auditný denník rastie donekonečna – pri desiatkach tisíc pohybov mesačne
 * to za rok znamená milióny riadkov. Skript staršie záznamy vyexportuje
 * do komprimovaného CSV v storage/archives a z databázy ich odstráni.
 *
 * Voľba --anonymize je vhodná, ak si potrebujete záznamy ponechať dlhšie:
 * vymaže z nich IP adresu a identifikáciu prehliadača (osobné údaje),
 * ale samotné záznamy o zmenách zachová.
 *
 * Do cronu mesačne:  0 4 1 * *  php /cesta/wms/tools/archive_audit.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

$dry       = in_array('--dry-run', $argv, true);
$anonymize = in_array('--anonymize', $argv, true);

$cfg    = cfg('audit', []);
$months = (int)($cfg['keep_months'] ?? 24);
$anonMonths = (int)($cfg['anonymize_after_months'] ?? 6);
$dir    = (string)($cfg['archive_dir'] ?? __DIR__ . '/../storage/archives');

/* ---------------- anonymizácia ---------------- */
if ($anonymize) {
    $n = (int)DB::val(
        "SELECT COUNT(*) FROM audit_log
         WHERE created_at < DATE_SUB(NOW(), INTERVAL :m MONTH)
           AND (ip_address <> '' OR user_agent <> '')",
        ['m' => $anonMonths], 0
    );
    echo "Záznamov starších než $anonMonths mesiacov s osobnými údajmi: $n\n";
    if ($n === 0 || $dry) {
        exit(0);
    }
    DB::q("UPDATE audit_log SET ip_address = '', user_agent = ''
           WHERE created_at < DATE_SUB(NOW(), INTERVAL :m MONTH)", ['m' => $anonMonths]);
    echo "Hotovo – z $n záznamov odstránená IP adresa a identifikácia prehliadača.\n";
    exit(0);
}

/* ---------------- archivácia ---------------- */
$cutoff = date('Y-m-d', strtotime("-$months months"));
$total  = (int)DB::val('SELECT COUNT(*) FROM audit_log WHERE created_at < :d', ['d' => $cutoff], 0);

echo "Hranica: záznamy staršie než $cutoff (ponechávam $months mesiacov)\n";
echo "Na archiváciu: $total záznamov\n";

if ($total === 0) {
    echo "Niet čo archivovať.\n";
    exit(0);
}
if ($dry) {
    $oldest = DB::val('SELECT MIN(created_at) FROM audit_log');
    echo "Najstarší záznam: $oldest\n";
    echo "(skúšobný beh – nič sa nezmenilo)\n";
    exit(0);
}

if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
    fwrite(STDERR, "Adresár pre archív sa nepodarilo vytvoriť: $dir\n");
    exit(1);
}

$file = $dir . '/audit_do_' . $cutoff . '_' . date('YmdHis') . '.csv.gz';
$gz = gzopen($file, 'wb9');
if (!$gz) {
    fwrite(STDERR, "Súbor archívu sa nepodarilo vytvoriť.\n");
    exit(1);
}
gzwrite($gz, "\xEF\xBB\xBF");
gzwrite($gz, implode(';', ['ID', 'Spoločnosť', 'Používateľ', 'Meno', 'Typ', 'ID záznamu',
                           'Akcia', 'Popis', 'IP', 'Prehliadač', 'Čas']) . "\r\n");

/* po dávkach, aby sme nezožrali pamäť pri miliónoch riadkov */
$written = 0;
$lastId  = 0;
while (true) {
    $rows = DB::all(
        'SELECT * FROM audit_log WHERE created_at < :d AND id > :i ORDER BY id LIMIT 5000',
        ['d' => $cutoff, 'i' => $lastId]
    );
    if (!$rows) {
        break;
    }
    foreach ($rows as $r) {
        $lastId = (int)$r['id'];
        $line = [$r['id'], $r['company_id'], $r['user_id'], $r['username'], $r['entity_type'],
                 $r['entity_id'], $r['action'], $r['description'], $r['ip_address'],
                 $r['user_agent'], $r['created_at']];
        $line = array_map(static function ($v) {
            $v = (string)$v;
            return str_contains($v, ';') || str_contains($v, '"')
                ? '"' . str_replace('"', '""', $v) . '"' : $v;
        }, $line);
        gzwrite($gz, implode(';', $line) . "\r\n");
        $written++;
    }
    echo "  … zapísaných $written / $total\r";
}
gzclose($gz);
echo "\n";

if ($written !== $total) {
    fwrite(STDERR, "POZOR: zapísaných $written z $total – mazanie sa nespustí.\n");
    exit(1);
}

/* mazanie až po úspešnom zápise a overení počtu */
$deleted = 0;
while (true) {
    $n = DB::q('DELETE FROM audit_log WHERE created_at < :d LIMIT 5000', ['d' => $cutoff]);
    $n = is_int($n) ? $n : (int)DB::val('SELECT ROW_COUNT()', [], 0);
    if ($n <= 0) {
        break;
    }
    $deleted += $n;
    echo "  … zmazaných $deleted\r";
}
echo "\n";

printf("Hotovo: archivovaných %d záznamov do %s (%.1f MB), z databázy odstránených %d.\n",
    $written, basename($file), filesize($file) / 1048576, $deleted);

Audit::log('SYSTEM', 0, 'AUDIT_ARCHIVE',
    'Archivácia auditu do ' . basename($file) . ': ' . $written . ' záznamov');
exit(0);
