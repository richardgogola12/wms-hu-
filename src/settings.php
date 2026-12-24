<?php
declare(strict_types=1);

/**
 * Nastavenia používateľa uložené na serveri.
 *
 * Čo si systém o človeku pamätá – zobrazenie mriežok, zvolený sklad,
 * poslednú kartu pásu – patrí do databázy, nie do prehliadača. Dôvody
 * sú tri: prejde to s ním na iný počítač, je to v zálohe a správca to
 * vidí, keď niekto hlási, že „mu zmizli stĺpce".
 *
 * Kľúč je textový a hodnota JSON, takže nový druh nastavenia nevyžaduje
 * migráciu. Nastavenie je vždy na dvojicu používateľ + spoločnosť: ten
 * istý človek má v inej firme iné sklady aj iné stĺpce.
 *
 * Čítanie je v rámci požiadavky cachované – mriežka sa pýta na svoje
 * nastavenie aj trikrát za stránku.
 */
final class Settings
{
    /** @var array<string,mixed>|null načítané nastavenia aktuálneho používateľa */
    private static ?array $cache = null;

    /** Zahodí cache – po zmene spoločnosti alebo po zápise. */
    public static function forget(): void
    {
        self::$cache = null;
    }

    /** @return array<string,mixed> všetky nastavenia naraz */
    private static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        self::$cache = [];
        $uid = Auth::id();
        $cid = Auth::companyId();
        if ($uid <= 0 || $cid <= 0) {
            return self::$cache;
        }
        foreach (DB::all(
            'SELECT skey, svalue FROM user_settings WHERE user_id = :u AND company_id = :c',
            ['u' => $uid, 'c' => $cid]
        ) as $r) {
            $v = json_decode((string)$r['svalue'], true);
            self::$cache[(string)$r['skey']] = $v;
        }
        return self::$cache;
    }

    /**
     * Prečíta nastavenie. Keď nie je uložené, vráti sa `$default`.
     *
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        $all = self::all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    /**
     * Uloží nastavenie. Hodnota `null` nastavenie zmaže – nemá zmysel
     * držať riadok s prázdnotou.
     *
     * @param mixed $value
     */
    public static function set(string $key, $value): void
    {
        $uid = Auth::id();
        $cid = Auth::companyId();
        if ($uid <= 0 || $cid <= 0) {
            return;
        }
        $key = mb_substr($key, 0, 120);

        if ($value === null) {
            DB::q('DELETE FROM user_settings WHERE user_id = :u AND company_id = :c AND skey = :k',
                  ['u' => $uid, 'c' => $cid, 'k' => $key]);
            unset(self::$cache[$key]);
            return;
        }

        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 200000) {
            /* Nastavenie, ktoré sa nedá zakódovať alebo je neúmerne
               veľké, radšej neuložíme, než aby sme ním zaplnili tabuľku. */
            return;
        }

        /* Jeden príkaz namiesto SELECT + INSERT/UPDATE: pri súbežnom
           ukladaní z dvoch okien by sa inak dalo naraziť na duplicitu. */
        DB::q(
            'INSERT INTO user_settings (user_id, company_id, skey, svalue)
             VALUES (:u, :c, :k, :v)
             ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)',
            ['u' => $uid, 'c' => $cid, 'k' => $key, 'v' => $json]
        );
        self::$cache[$key] = $value;
    }

    /**
     * Nastavenia mriežok pre stránku, ktorá sa práve vykresľuje.
     *
     * Vráti sa bez predpony `grid:`, lebo presne v tom tvare ich pozná
     * skript v prehliadači. Posiela sa všetko naraz – pár desiatok
     * krátkych hodnôt, ktoré sa navyše čítajú jedným dotazom.
     *
     * @return array<string,mixed>
     */
    public static function gridState(): array
    {
        $out = [];
        foreach (self::all() as $k => $v) {
            if (str_starts_with($k, 'grid:')) {
                $out[substr($k, 5)] = $v;
            }
        }
        return $out;
    }

    /** Zmaže všetky nastavenia používateľa – „vrátiť do pôvodného stavu". */
    public static function reset(string $prefix = ''): int
    {
        $uid = Auth::id();
        $cid = Auth::companyId();
        if ($uid <= 0 || $cid <= 0) {
            return 0;
        }
        if ($prefix === '') {
            DB::q('DELETE FROM user_settings WHERE user_id = :u AND company_id = :c',
                  ['u' => $uid, 'c' => $cid]);
        } else {
            DB::q('DELETE FROM user_settings WHERE user_id = :u AND company_id = :c AND skey LIKE :p',
                  ['u' => $uid, 'c' => $cid, 'p' => $prefix . '%']);
        }
        self::forget();
        return 1;
    }
}
