<?php
declare(strict_types=1);

/**
 * PIN do skenera – 4 číslice namiesto hesla pri prihlásení na skeneri.
 *
 * - Kým si ho človek nezmení, platí predvolený PIN 1111 (users.scan_pin_hash
 *   je NULL). Po prihlásení predvoleným PINom ho skener hneď vyzve na zmenu.
 * - Do skenera sa prihlasuje len PINom (heslo len keď hlavný správca PIN
 *   vypne). Kým má človek predvolený PIN, server mu v skeneri nedovolí nič
 *   okrem zmeny PINu. Zoznam mien dostane len zaregistrované zariadenie,
 *   zablokované zariadenie sa neprihlási vôbec.
 * - Po 5 chybných PINoch sa PIN zablokuje (heslo funguje ďalej); odblokuje
 *   ho správca tlačidlom „Obnoviť PIN na 1111" alebo prihlásenie heslom.
 * - Hlavný správca môže PIN vypnúť pre celý systém (Sklad → Skenery).
 */
final class ScanPin
{
    public const DEFAULT = '1111';
    public const MAX_FAILS = 5;

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            DB::val('SELECT scan_pin_hash, scan_pin_fails FROM users LIMIT 1');
            return $ok = true;
        } catch (Throwable) {
        }
        foreach (["ADD COLUMN `scan_pin_hash` VARCHAR(255) NULL DEFAULT NULL AFTER `password_hash`",
                  "ADD COLUMN `scan_pin_fails` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `scan_pin_hash`"] as $ddl) {
            try {
                DB::pdo()->exec('ALTER TABLE users ' . $ddl);
            } catch (Throwable) {
            }
        }
        try {
            DB::val('SELECT scan_pin_hash, scan_pin_fails FROM users LIMIT 1');
            return $ok = true;
        } catch (Throwable) {
            return $ok = false;
        }
    }

    public static function enabled(): bool
    {
        return SysConf::get('scan.pin', '1') === '1' && self::ready();
    }

    public static function valid(string $pin): bool
    {
        return (bool)preg_match('/^[0-9]{4}$/', $pin);
    }

    /** Overí PIN používateľa (riadok z users). */
    public static function check(array $u, string $pin): bool
    {
        if (!self::valid($pin) || self::locked($u)) {
            return false;
        }
        $h = (string)($u['scan_pin_hash'] ?? '');
        return $h === '' ? hash_equals(self::DEFAULT, $pin) : password_verify($pin, $h);
    }

    public static function locked(array $u): bool
    {
        return (int)($u['scan_pin_fails'] ?? 0) >= self::MAX_FAILS;
    }

    public static function isDefault(array $u): bool
    {
        return (string)($u['scan_pin_hash'] ?? '') === '';
    }

    /** Zaznamená chybný PIN; vráti text pre obsluhu. */
    public static function fail(array $u): string
    {
        $n = (int)($u['scan_pin_fails'] ?? 0) + 1;
        DB::q('UPDATE users SET scan_pin_fails = :n WHERE id = :i', ['n' => min($n, 99), 'i' => (int)$u['id']]);
        if ($n >= self::MAX_FAILS) {
            Audit::log('USER', (int)$u['id'], 'PIN_LOCKED', 'PIN do skenera zablokovaný po ' . $n . ' chybných pokusoch',
                       null, (int)$u['id'], (string)$u['username']);
            return 'PIN je zablokovaný po ' . self::MAX_FAILS . ' chybných pokusoch. Prihláste sa heslom, alebo nech správca PIN obnoví.';
        }
        return 'Nesprávny PIN (zostáva ' . (self::MAX_FAILS - $n) . ' pokusov).';
    }

    public static function ok(int $userId): void
    {
        DB::q('UPDATE users SET scan_pin_fails = 0 WHERE id = :i AND scan_pin_fails <> 0', ['i' => $userId]);
    }

    /** Nový PIN (zmena zo skenera). Vráti '' alebo text chyby. */
    public static function set(int $userId, string $pin): string
    {
        if (!self::valid($pin)) {
            return 'PIN musí mať presne 4 číslice.';
        }
        if ($pin === self::DEFAULT || preg_match('/^(\d)\1{3}$/', $pin) || in_array($pin, ['1234', '4321', '0123', '9876'], true)) {
            return 'Tento PIN je príliš jednoduchý – zvoľte iný.';
        }
        DB::q('UPDATE users SET scan_pin_hash = :h, scan_pin_fails = 0 WHERE id = :i',
              ['h' => password_hash($pin, PASSWORD_DEFAULT), 'i' => $userId]);
        Audit::log('USER', $userId, 'PIN_SET', 'Zmena PINu do skenera');
        return '';
    }

    /** Správca vráti PIN na predvolený 1111 (a odblokuje ho). */
    public static function reset(int $userId): void
    {
        DB::q('UPDATE users SET scan_pin_hash = NULL, scan_pin_fails = 0 WHERE id = :i', ['i' => $userId]);
        Audit::log('USER', $userId, 'PIN_RESET', 'PIN do skenera obnovený na predvolený');
    }

    /** Je zariadenie zaregistrované a všade zablokované? */
    public static function deviceBlocked(): bool
    {
        $r = DB::one('SELECT COUNT(*) AS n, SUM(is_blocked = 0) AS ok FROM scanner_devices WHERE device_uid = :d',
                     ['d' => Scanners::deviceUid()]);
        return $r && (int)$r['n'] > 0 && (int)$r['ok'] === 0;
    }

    /** Je zariadenie (z hlavičky/cookie) zaregistrované a nezablokované? */
    public static function deviceKnown(): bool
    {
        return (bool)DB::val('SELECT 1 FROM scanner_devices WHERE device_uid = :d AND is_blocked = 0 LIMIT 1',
                             ['d' => Scanners::deviceUid()]);
    }
}
