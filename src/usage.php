<?php
declare(strict_types=1);

/**
 * Štatistika používania pre licenčný portál – len POČTY, nič citlivé.
 *
 * Počíta sa: zobrazené stránky webu, požiadavky skenera (aplikácia / web),
 * skeny (vychystanie, kontrola, presun, inventúra, hľadanie), prihlásenia
 * (PC / skener). Neposielajú sa mená, kódy tovaru, množstvá, doklady ani
 * žiadny obsah – iba čísla za posledných ~5 minút (pozri License::checkin).
 *
 * Počítadlá sa počas požiadavky zbierajú v pamäti a zapíšu sa jedným
 * príkazom na konci (žiadne spomalenie práce).
 */
final class Usage
{
    public const KEYS = ['web_views', 'scan_req_app', 'scan_req_web', 'scans', 'login_pc', 'login_scan'];

    /* Pozn.: zaúčtované doklady sa nepočítajú tu, ale pri hlásení z tabuľky
       documents (posted_at) – zobrazenie stránky pri zaúčtovaní hlásenie spustí. */

    /** @var array<string,int> */
    private static array $buf = [];
    private static bool $hooked = false;

    public static function bump(string $key, int $n = 1): void
    {
        if (!in_array($key, self::KEYS, true) || $n <= 0) {
            return;
        }
        self::$buf[$key] = (self::$buf[$key] ?? 0) + $n;
        if (!self::$hooked) {
            self::$hooked = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    public static function flush(): void
    {
        if (!self::$buf || !self::ready()) {
            return;
        }
        try {
            foreach (self::$buf as $k => $n) {
                DB::q('INSERT INTO usage_counters (ckey, n) VALUES (:k, :n) ON DUPLICATE KEY UPDATE n = n + VALUES(n)',
                      ['k' => $k, 'n' => $n]);
            }
        } catch (Throwable) {
            /* štatistika nikdy nesmie zhodiť prácu */
        }
        self::$buf = [];
    }

    /**
     * Počty od posledného hlásenia. Odpočítajú sa presne odoslané čísla
     * (čo pribudne medzitým, ostane na budúce hlásenie).
     */
    public static function take(): array
    {
        $out = array_fill_keys(self::KEYS, 0);
        if (!self::ready()) {
            return $out;
        }
        try {
            foreach (DB::all('SELECT ckey, n FROM usage_counters') as $r) {
                if (isset($out[$r['ckey']])) {
                    $out[$r['ckey']] = (int)$r['n'];
                }
            }
            foreach ($out as $k => $n) {
                if ($n > 0) {
                    DB::q('UPDATE usage_counters SET n = GREATEST(0, n - :n) WHERE ckey = :k', ['n' => $n, 'k' => $k]);
                }
            }
        } catch (Throwable) {
        }
        return $out;
    }

    /** Čaká niečo na odoslanie? */
    public static function pending(): bool
    {
        if (!self::ready()) {
            return false;
        }
        try {
            return (int)DB::val('SELECT COALESCE(SUM(n), 0) FROM usage_counters', [], 0) > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /** Hlásenie neprešlo – počty sa vrátia a pošlú nabudúce. */
    public static function giveBack(array $taken): void
    {
        foreach (self::KEYS as $k) {
            if ((int)($taken[$k] ?? 0) > 0) {
                self::bump($k, (int)$taken[$k]);
            }
        }
        self::flush();
    }

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            DB::val('SELECT COUNT(*) FROM usage_counters');
            return $ok = true;
        } catch (Throwable) {
        }
        try {
            DB::pdo()->exec('CREATE TABLE IF NOT EXISTS `usage_counters` (
                `ckey` VARCHAR(40) NOT NULL, `n` BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (`ckey`)
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            return $ok = true;
        } catch (Throwable) {
            return $ok = false;
        }
    }

    /** Práve pracujúce skenery podľa druhu klienta (aplikácia / prehliadač). */
    public static function liveScannerClients(): array
    {
        try {
            $r = DB::one("SELECT COUNT(DISTINCT CASE WHEN s.user_agent LIKE '%WMSAPP%' OR s.user_agent LIKE '%RGAWMS%' THEN s.user_id END) AS app,
                                 COUNT(DISTINCT CASE WHEN s.user_agent NOT LIKE '%WMSAPP%' AND s.user_agent NOT LIKE '%RGAWMS%' THEN s.user_id END) AS web
                            FROM user_sessions s WHERE s.kind = 'TERMINAL' AND s.revoked_at IS NULL AND s.seat_until > NOW()");
            return ['app' => (int)($r['app'] ?? 0), 'web' => (int)($r['web'] ?? 0)];
        } catch (Throwable) {
            return ['app' => 0, 'web' => 0];
        }
    }
}
