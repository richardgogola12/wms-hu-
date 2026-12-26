<?php
declare(strict_types=1);

/**
 * PRIHLÁSENÉ ZARIADENIA
 *
 * Každé prihlásenie (počítač, terminál) dostane náhodný kľúč. V relácii
 * je kľúč, v tabuľke user_sessions len jeho odtlačok. Pri každej
 * požiadavke sa overí, že prihlásenie nebolo odhlásené z iného zariadenia.
 *
 * Kým databáza tabuľku ešte nemá (aktualizácia kódu prebehla, SQL ešte
 * nie), všetko sa potichu preskočí – systém kvôli tomu nesmie prestať
 * fungovať, inak by sa správca nedostal ani k aktualizácii.
 */
final class Sessions
{
    private const SEEN_EVERY = 50;     // ako často zapisovať „naposledy aktívne" (s)
    /** Prihlásenie „žije", kým otvorená stránka / aplikácia posiela znamenie (každú minútu).
        Po zatvorení prehliadača či aplikácie sa miesto v licencii uvoľní do 3 minút. */
    public const LIVE = 180;
    /** Skener (aplikácia, skener v prehliadači) bez znamenia takto dlho = odhlásený. */
    public const SCAN_IDLE = 1800;
    private const KEEP_DAYS  = 30;     // potom sa záznam zmaže

    private static ?bool $ready = null;

    /** Je tabuľka v databáze? */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                DB::val('SELECT 1 FROM user_sessions LIMIT 1');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    public static function kind(): string
    {
        return str_contains(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '/scan/') ? 'TERMINAL' : 'PC';
    }

    /** Po úspešnom prihlásení. */
    public static function start(int $userId): void
    {
        if (!self::ready()) {
            return;
        }
        try {
            $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
            $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            /* Nové prihlásenie z toho istého prehliadača (rovnaký prehliadač aj adresa)
               znamená, že staré prihlásenie tam už nežije (cookie sa stratila, okno
               sa zavrelo) – ukončí sa, aby v zozname nevisel „duch". */
            DB::q('UPDATE user_sessions SET revoked_at = NOW()
                    WHERE user_id = :u AND kind = :k AND user_agent = :ua AND ip_address = :ip AND revoked_at IS NULL',
                  ['u' => $userId, 'k' => self::kind(), 'ua' => $ua, 'ip' => $ip]);
            $key = bin2hex(random_bytes(32));
            DB::insert('user_sessions', [
                'user_id'    => $userId,
                'key_hash'   => self::hash($key),
                'kind'       => self::kind(),
                'ip_address' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);
            $_SESSION['skey'] = $key;
            $_SESSION['skey_seen'] = time();
        } catch (Throwable $e) {
            /* nefunkčné sledovanie zariadení nesmie zabrániť prihláseniu */
        }
    }

    /**
     * Prihlásenia na počítači, ktoré prekročili čas nečinnosti (session_timeout),
     * už neplatia – pri najbližšom kliknutí by sa používateľ musel prihlásiť
     * znova. Označia sa ako ukončené, aby sa neukazovali ako „prihlásený".
     */
    public static function expireIdle(): void
    {
        if (!self::ready()) {
            return;
        }
        try {
            $t = max(300, (int)cfg('app.session_timeout', 28800)) + self::SEEN_EVERY;
            DB::q("UPDATE user_sessions SET revoked_at = NOW()
                    WHERE kind = 'PC' AND revoked_at IS NULL AND last_seen_at < DATE_SUB(NOW(), INTERVAL " . $t . " SECOND)");
            DB::q("UPDATE user_sessions SET revoked_at = NOW()
                    WHERE kind = 'TERMINAL' AND revoked_at IS NULL AND last_seen_at < DATE_SUB(NOW(), INTERVAL " . self::SCAN_IDLE . " SECOND)");
        } catch (Throwable) {
        }
    }

    /**
     * Kto práve pracuje (živé prihlásenie – stránka alebo aplikácia je otvorená).
     * Jeden používateľ = jedno miesto, nech je prihlásený z koľkých zariadení chce.
     *
     * @return array<int,string>  user_id => meno
     */
    public static function liveUsers(string $kind, int $exceptUser = 0): array
    {
        if (!self::ready()) {
            return [];
        }
        try {
            $out = [];
            foreach (DB::all('SELECT DISTINCT u.id, u.full_name FROM user_sessions s JOIN users u ON u.id = s.user_id
                               WHERE s.kind = :k AND s.revoked_at IS NULL AND u.is_active = 1 AND s.user_id <> :x
                                 AND s.last_seen_at >= DATE_SUB(NOW(), INTERVAL ' . self::LIVE . ' SECOND)',
                             ['k' => $kind, 'x' => $exceptUser]) as $r) {
                $out[(int)$r['id']] = (string)$r['full_name'];
            }
            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Pri každej požiadavke. false = toto prihlásenie bolo odhlásené
     * z iného zariadenia a používateľ sa má odhlásiť.
     */
    public static function check(int $userId): bool
    {
        if (!self::ready()) {
            return true;
        }
        try {
            if (empty($_SESSION['skey'])) {
                /* Prihlásenie zo staršej verzie – zaradí sa do zoznamu. */
                self::start($userId);
                return true;
            }
            $row = DB::one('SELECT id, user_id, revoked_at FROM user_sessions WHERE key_hash = :k',
                           ['k' => self::hash((string)$_SESSION['skey'])]);
            if (!$row || (int)$row['user_id'] !== $userId || $row['revoked_at'] !== null) {
                return false;
            }
            if (time() - (int)($_SESSION['skey_seen'] ?? 0) >= self::SEEN_EVERY) {
                DB::q('UPDATE user_sessions SET last_seen_at = NOW(), ip_address = :ip WHERE id = :i',
                      ['i' => (int)$row['id'], 'ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
                $_SESSION['skey_seen'] = time();
            }
            return true;
        } catch (Throwable $e) {
            return true;
        }
    }

    /** Id záznamu tohto prihlásenia (na označenie „toto zariadenie"). */
    public static function currentId(): int
    {
        if (!self::ready() || empty($_SESSION['skey'])) {
            return 0;
        }
        return (int)DB::val('SELECT id FROM user_sessions WHERE key_hash = :k',
                            ['k' => self::hash((string)$_SESSION['skey'])], 0);
    }

    /** Pri odhlásení. */
    public static function end(): void
    {
        if (!self::ready() || empty($_SESSION['skey'])) {
            return;
        }
        try {
            DB::q('UPDATE user_sessions SET revoked_at = NOW() WHERE key_hash = :k AND revoked_at IS NULL',
                  ['k' => self::hash((string)$_SESSION['skey'])]);
        } catch (Throwable $e) {
        }
    }

    /** Aktívne prihlásenia používateľa, najnovšie prvé. */
    public static function list(int $userId): array
    {
        if (!self::ready()) {
            return [];
        }
        self::expireIdle();
        return DB::all(
            'SELECT id, kind, ip_address, user_agent, created_at, last_seen_at FROM user_sessions
              WHERE user_id = :u AND revoked_at IS NULL
                AND last_seen_at >= DATE_SUB(NOW(), INTERVAL ' . self::KEEP_DAYS . ' DAY)
              ORDER BY last_seen_at DESC',
            ['u' => $userId]
        );
    }

    /** Odhlási jedno zariadenie (len vlastné). */
    public static function revoke(int $userId, int $id): bool
    {
        if (!self::ready()) {
            return false;
        }
        $n = DB::q('UPDATE user_sessions SET revoked_at = NOW() WHERE id = :i AND user_id = :u AND revoked_at IS NULL',
                   ['i' => $id, 'u' => $userId])->rowCount();
        return $n > 0;
    }

    /** Odhlási všetky zariadenia okrem tohto. Vráti počet. */
    public static function revokeOthers(int $userId): int
    {
        if (!self::ready()) {
            return 0;
        }
        return DB::q('UPDATE user_sessions SET revoked_at = NOW()
                       WHERE user_id = :u AND revoked_at IS NULL AND id <> :me',
                     ['u' => $userId, 'me' => self::currentId()])->rowCount();
    }

    /** Odhlási úplne všetky prihlásenia používateľa (správca, anonymizácia). */
    public static function revokeAll(int $userId): int
    {
        if (!self::ready()) {
            return 0;
        }
        return DB::q('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = :u AND revoked_at IS NULL',
                     ['u' => $userId])->rowCount();
    }

    /** Upratanie starých záznamov (volá sa občas pri prihlásení). */
    public static function cleanup(): void
    {
        if (!self::ready()) {
            return;
        }
        try {
            DB::q('DELETE FROM user_sessions
                    WHERE last_seen_at < DATE_SUB(NOW(), INTERVAL ' . self::KEEP_DAYS . ' DAY)
                       OR (revoked_at IS NOT NULL AND revoked_at < DATE_SUB(NOW(), INTERVAL 1 DAY))');
        } catch (Throwable $e) {
        }
    }

    /** „Chrome na Windows" z hlavičky prehliadača. */
    public static function describe(string $ua): string
    {
        $b = 'Neznámy prehliadač';
        foreach ([['Edg/', 'Edge'], ['OPR/', 'Opera'], ['SamsungBrowser', 'Samsung Internet'], ['Firefox/', 'Firefox'],
                  ['Chrome/', 'Chrome'], ['Safari/', 'Safari']] as [$needle, $name]) {
            if (str_contains($ua, $needle)) {
                $b = $name;
                break;
            }
        }
        $o = '';
        foreach ([['Windows', 'Windows'], ['Android', 'Android'], ['iPhone', 'iPhone'], ['iPad', 'iPad'],
                  ['Mac OS X', 'Mac'], ['CrOS', 'Chromebook'], ['Linux', 'Linux']] as [$needle, $name]) {
            if (str_contains($ua, $needle)) {
                $o = $name;
                break;
            }
        }
        return $o !== '' ? $b . ' na ' . $o : $b;
    }
}
