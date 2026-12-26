<?php
declare(strict_types=1);

/**
 * Úplný reset portálu: záloha databázy, zmazanie tabuliek portálu a návrat
 * do sprievodcu inštaláciou (install.php). Súkromný kľúč sa NIKDY nemaže –
 * bez neho by prestali platiť všetky vydané licencie.
 */
final class PortalReset
{
    public const WORD = 'VYMAZAT VSETKO';
    private const TABLES = ['installs', 'licenses', 'customers', 'admins', 'settings', 'log', 'login_attempts'];

    /** Záloha do storage/backups; vráti meno súboru. */
    public static function backup(): string
    {
        $pdo = pdb();
        $file = PortalUpdater::backupDir() . '/databaza_' . date('Y-m-d_His') . '.sql';
        $fh = fopen($file, 'wb');
        if (!$fh) {
            throw new RuntimeException('Zálohu databázy sa nepodarilo založiť.');
        }
        fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        foreach (self::existing() as $t) {
            $c = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM);
            fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n" . $c[1] . ";\n");
            foreach ($pdo->query("SELECT * FROM `$t`", PDO::FETCH_NUM) as $row) {
                fwrite($fh, "INSERT INTO `$t` VALUES (" . implode(',', array_map(
                    static fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ");\n");
            }
        }
        if (fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n") === false || !fclose($fh)) {
            throw new RuntimeException('Zálohu databázy sa nepodarilo uložiť.');
        }
        return basename($file);
    }

    private static function existing(): array
    {
        return array_values(array_intersect(self::TABLES,
            pdb()->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN)));
    }

    public static function run(bool $dropConfig): string
    {
        $backup = self::backup();
        /* číslovanie licencií pokračuje – staré kódy zákazníkov by inak patrili k novým licenciám s rovnakým číslom */
        remember_license_number();
        $pdo = pdb();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::existing() as $t) {
            $pdo->exec("DROP TABLE IF EXISTS `$t`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        installer_grant();
        if ($dropConfig) {
            /* odloží sa k zálohám (chránený priečinok); kľúč ostáva, kde je */
            @rename(PORTAL_ROOT . '/config.php', PORTAL_ROOT . '/storage/backups/config_' . date('Y-m-d_His') . '.php');
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
        }
        return $backup;
    }
}
