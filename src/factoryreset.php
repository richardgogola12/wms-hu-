<?php
declare(strict_types=1);

/**
 * ÚPLNÝ RESET SYSTÉMU (len správca systému).
 *
 * Zmaže všetky tabuľky WMS z databázy a otvorí sprievodcu inštaláciou, ako
 * keby sa systém inštaloval prvýkrát – do tej istej databázy.
 *
 *  - pred zmazaním sa uloží záloha celej databázy (storage/backups),
 *  - mažú sa len tabuľky, ktoré systém sám vytvára (install/wms.sql) – keď je
 *    v databáze aj niečo iné, ostane to na pokoji,
 *  - licenčnému portálu sa inštalácia odhlási, aby jej miesto v licencii
 *    ostalo voľné pre novú,
 *  - inštaláciu môže dokončiť len prehliadač, ktorý reset spustil (alebo kto
 *    pozná heslo k databáze).
 */
final class FactoryReset
{
    public const WORD = 'VYMAZAT VSETKO';

    /** Tabuľky systému, ktoré v databáze naozaj sú. */
    public static function tables(): array
    {
        $sql = (string)file_get_contents(Updater::root() . '/install/wms.sql');
        preg_match_all('/CREATE TABLE IF NOT EXISTS `([a-z0-9_]+)`/', $sql, $m);
        $have = DB::pdo()->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_intersect($have, array_unique($m[1])));
    }

    /**
     * @return array{ok:bool, message:string, backup:string}
     */
    public static function run(bool $dropConfig): array
    {
        $root = Updater::root();
        @set_time_limit(0);
        @ignore_user_abort(true);
        try {
            $tables = self::tables();
            if (!$tables) {
                throw new RuntimeException('V databáze sa nenašli tabuľky systému.');
            }
            $backup = basename(Updater::backupDatabase('pred-resetom'));
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Záloha databázy sa nepodarila, nič sa nezmazalo: ' . $e->getMessage(), 'backup' => ''];
        }
        try {
            License::checkin(true, true);        // uvoľní miesto inštalácie v licencii (keď je portál dostupný)
        } catch (Throwable) {
        }
        /* od tejto chvíle nikto iný do systému nezapisuje */
        file_put_contents(Updater::maintenanceFile(), date('c') . ' reset');
        $pdo = DB::pdo();
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $t) {
                $pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e) {
            @unlink(Updater::maintenanceFile());
            return ['ok' => false, 'backup' => $backup, 'message' => 'Mazanie sa zastavilo: ' . $e->getMessage()
                . '. Obnovte zálohu ' . $backup . ' alebo reset zopakujte.'];
        }
        foreach (glob($root . '/storage/scan_reports/*.json') ?: [] as $f) {
            @unlink($f);
        }
        self::grantInstaller($root);
        if ($dropConfig && is_file($root . '/config.php')) {
            /* nastavenie sa nezahodí – odloží sa k zálohám (chránený priečinok) */
            @rename($root . '/config.php', $root . '/storage/backups/config_' . date('Y-m-d_His') . '.php');
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
        }
        @unlink($root . '/storage/install.lock');
        @unlink(Updater::maintenanceFile());
        return ['ok' => true, 'message' => count($tables) . ' tabuliek zmazaných', 'backup' => $backup];
    }

    /** Kľúč pre sprievodcu inštaláciou – rovnaký ako v public/install.php. */
    private static function grantInstaller(string $root): void
    {
        $k = bin2hex(random_bytes(24));
        file_put_contents($root . '/storage/install.owner', hash('sha256', $k));
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        if (PHP_SAPI !== 'cli') {
            setcookie('wms_inst_' . substr(hash('sha256', dirname(__DIR__)), 0, 8) . 'o', $k, ['expires' => time() + 86400, 'path' => '/', 'httponly' => true,
                                       'samesite' => 'Strict', 'secure' => $https]);
        }
    }
}
