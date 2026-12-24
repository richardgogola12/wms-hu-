<?php
/**
 * ZÁLOHOVANIE DATABÁZY
 *
 *     php tools/backup.php                # vytvorí zálohu
 *     php tools/backup.php --list         # vypíše existujúce zálohy
 *     php tools/backup.php --check        # overí, že posledná záloha nie je stará
 *
 * Do cronu denne v noci:
 *     30 2 * * *  php /cesta/wms/tools/backup.php >> /var/log/wms-backup.log 2>&1
 *
 * Zálohy sa ukladajú do storage/backups a staršie sa automaticky mažú
 * podľa nastavenia 'backup.keep' v config.php.
 *
 * OBNOVA (pozor, prepíše celú databázu):
 *     gunzip < storage/backups/wms_2026-08-13_0230.sql.gz | mysql -u root -p wms_helios
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

$cfg  = cfg('backup', []);
$dir  = (string)($cfg['dir'] ?? __DIR__ . '/../storage/backups');
$keep = (int)($cfg['keep'] ?? 14);
$db   = cfg('db', []);

if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
    fwrite(STDERR, "Adresár pre zálohy sa nepodarilo vytvoriť: $dir\n");
    exit(1);
}

/* ---------------- výpis existujúcich záloh ---------------- */
if (in_array('--list', $argv, true)) {
    $files = glob($dir . '/*.sql.gz') ?: [];
    usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
    if (!$files) {
        echo "Zatiaľ neexistuje žiadna záloha.\n";
        exit(0);
    }
    echo "Zálohy v $dir:\n";
    foreach ($files as $f) {
        printf("  %-40s %8.1f MB   %s\n", basename($f),
            filesize($f) / 1048576, date('d.m.Y H:i', filemtime($f)));
    }
    exit(0);
}

/* ---------------- kontrola aktuálnosti ---------------- */
if (in_array('--check', $argv, true)) {
    $files = glob($dir . '/*.sql.gz') ?: [];
    if (!$files) {
        echo "CHYBA: neexistuje žiadna záloha!\n";
        exit(1);
    }
    $newest = max(array_map('filemtime', $files));
    $hours  = (int)round((time() - $newest) / 3600);
    if ($hours > 36) {
        echo "CHYBA: posledná záloha je stará $hours hodín (" . date('d.m.Y H:i', $newest) . ")\n";
        exit(1);
    }
    echo "OK: posledná záloha pred $hours hodinami (" . date('d.m.Y H:i', $newest) . ")\n";
    exit(0);
}

/* ---------------- samotná záloha ---------------- */
$mysqldump = (string)($cfg['mysqldump'] ?? 'mysqldump');
$file = $dir . '/wms_' . date('Y-m-d_Hi') . '.sql.gz';

/* heslo cez premennú prostredia, aby sa neobjavilo v zozname procesov */
$cmd = sprintf(
    'MYSQL_PWD=%s %s --host=%s --user=%s --single-transaction --quick '
    . '--default-character-set=utf8mb4 --routines --triggers %s 2>&1 | gzip -9 > %s',
    escapeshellarg((string)($db['pass'] ?? '')),
    escapeshellcmd($mysqldump),
    escapeshellarg((string)($db['host'] ?? 'localhost')),
    escapeshellarg((string)($db['user'] ?? 'root')),
    escapeshellarg((string)($db['name'] ?? 'wms_helios')),
    escapeshellarg($file)
);

echo 'Zálohujem databázu ' . ($db['name'] ?? '?') . " …\n";
$out = [];
$rc = 0;
exec($cmd, $out, $rc);

if ($rc !== 0 || !is_file($file) || filesize($file) < 1024) {
    fwrite(STDERR, "ZÁLOHA ZLYHALA (kód $rc)\n" . implode("\n", $out) . "\n");
    @unlink($file);
    exit(1);
}
@chmod($file, 0640);
printf("Hotovo: %s (%.1f MB)\n", basename($file), filesize($file) / 1048576);

/* ---------------- rotácia ---------------- */
$files = glob($dir . '/*.sql.gz') ?: [];
usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
$removed = 0;
foreach (array_slice($files, $keep) as $old) {
    if (@unlink($old)) {
        $removed++;
    }
}
if ($removed) {
    echo "Odstránených starých záloh: $removed (ponechávam posledných $keep)\n";
}

/* kontrolný záznam do auditu */
try {
    Audit::log('SYSTEM', 0, 'BACKUP', 'Záloha ' . basename($file)
        . ' (' . round(filesize($file) / 1048576, 1) . ' MB)');
} catch (Throwable $e) {
    /* audit nie je kritický */
}
exit(0);
