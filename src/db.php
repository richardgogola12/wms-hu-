<?php
declare(strict_types=1);

/**
 * Jednoduchá DB vrstva nad PDO.
 */
final class DB
{
    private static ?PDO $pdo = null;
    private static array $cfg = [];

    public static function init(array $cfg): void
    {
        self::$cfg = $cfg;
    }

    /** Chyba pripojenia ako výnimka (nie koniec behu) – pre kontrolu inštalácie. */
    public static bool $soft = false;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c   = self::$cfg;
            $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset={$c['charset']}";
            try {
                self::$pdo = new PDO($dsn, $c['user'], $c['pass'], [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_STRINGIFY_FETCHES  => false,
                ]);
                self::$pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
            } catch (PDOException $e) {
                /* Hláška z PDO obsahuje hostiteľa, názov databázy aj
                   používateľa. Do prehliadača ide len pri zapnutom
                   ladení; inak zostáva v logu servera, kde patrí. */
                error_log('[WMS] pripojenie k databáze zlyhalo: ' . $e->getMessage());
                /* počas kontroly „je systém nainštalovaný?" sa chyba len oznámi – bootstrap otvorí sprievodcu */
                if (self::$soft) {
                    throw new RuntimeException('db-connect');
                }
                http_response_code(500);
                $detail = cfg('app.debug', false) && PHP_SAPI === 'cli'
                    ? '<pre>' . htmlspecialchars($e->getMessage()) . '</pre>'
                    : '<p>Podrobnosti sú v chybovom zázname servera.</p>';
                die('<h3>Chyba pripojenia k databáze</h3>' . $detail);
            }
        }
        return self::$pdo;
    }

    public static function q(string $sql, array $params = []): PDOStatement
    {
        [$sql, $params] = self::uniqueParams($sql, $params);
        $params = self::usedParams($sql, $params);
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st;
    }

    /**
     * Rozpíše ten istý :parameter použitý v dotaze viackrát.
     *
     * Pripojenie beží bez napodobňovania príkazov (EMULATE_PREPARES =
     * false), čo je správne – príkaz skladá databáza, nie PHP. Má to
     * však jeden dôsledok: PDO v tomto režime neznesie ten istý
     * pomenovaný parameter dvakrát a ohlási „Invalid parameter number".
     * Stáva sa to prirodzene, napríklad pri platnosti cenníka:
     *
     *     valid_from <= :d AND (valid_to IS NULL OR valid_to >= :d)
     *
     * Dalo by sa to riešiť premenovaním v každom dotaze, ale na to sa
     * raz za čas zabudne a chyba sa ukáže až používateľovi. Preto sa to
     * rieši tu, na jedinom mieste: druhý a ďalší výskyt dostane vlastné
     * meno a rovnakú hodnotu. Dotazy, kde sa nič neopakuje, prejdú bez
     * zmeny – rýchla previerka ich pustí ďalej hneď.
     *
     * @param  array<string,mixed> $params
     * @return array{0:string,1:array<string,mixed>}
     */
    /**
     * Zahodí pomenované parametre, ktoré v dotaze nie sú.
     *
     * Bez napodobňovania príkazov PDO na nadbytočný parameter odpovie
     * „Invalid parameter number: parameter was not defined" a stránka
     * spadne – stalo sa to pri súčte nad zoznamom s filtrom. Dymový test
     * takú nezhodu hlási ako chybu; tu je to poistka, aby ostrá
     * prevádzka nepadala.
     */
    private static function usedParams(string $sql, array $params): array
    {
        if (!$params || array_is_list($params)) {
            return $params;
        }
        $clean = preg_replace(["/'(?:[^'\\\\]|\\\\.)*'/s", '/"(?:[^"\\\\]|\\\\.)*"/s', '/`[^`]*`/',
                               '#/\*.*?\*/#s'], ' ', $sql) ?? $sql;
        preg_match_all('/(?<![:\w]):([A-Za-z_]\w*)/', $clean, $m);
        $in = array_flip($m[1]);
        foreach (array_keys($params) as $k) {
            if (is_string($k) && !isset($in[ltrim($k, ':')])) {
                unset($params[$k]);
            }
        }
        return $params;
    }

    private static function uniqueParams(string $sql, array $params): array
    {
        if (!str_contains($sql, ':')) {
            return [$sql, $params];
        }
        /* Rýchla previerka: keď je každé meno v dotaze najviac raz,
           nie je čo prepisovať. Počíta aj mená v reťazcoch, takže môže
           poslať dotaz na dôkladný rozbor zbytočne – nie však naopak. */
        preg_match_all('/:[A-Za-z_][A-Za-z0-9_]*/', $sql, $m);
        if (!$m[0] || count($m[0]) === count(array_unique($m[0]))) {
            return [$sql, $params];
        }

        $out = '';
        $i   = 0;
        $n   = strlen($sql);
        $seen = [];
        $add  = [];

        while ($i < $n) {
            $c = $sql[$i];

            /* Reťazec alebo meno v spätných apostrofoch – dvojbodka
               vnútri nie je parameter ('12:30', `a:b`). */
            if ($c === "'" || $c === '"' || $c === '`') {
                $q = $c;
                $out .= $c;
                $i++;
                while ($i < $n) {
                    $d = $sql[$i];
                    if ($d === '\\' && $q !== '`' && $i + 1 < $n) {
                        $out .= $d . $sql[$i + 1];
                        $i += 2;
                        continue;
                    }
                    $out .= $d;
                    $i++;
                    if ($d === $q) {
                        if ($i < $n && $sql[$i] === $q) {   // zdvojený = únik
                            $out .= $q;
                            $i++;
                            continue;
                        }
                        break;
                    }
                }
                continue;
            }

            /* Komentáre */
            if (($c === '-' && $i + 1 < $n && $sql[$i + 1] === '-') || $c === '#') {
                while ($i < $n && $sql[$i] !== "\n") {
                    $out .= $sql[$i];
                    $i++;
                }
                continue;
            }
            if ($c === '/' && $i + 1 < $n && $sql[$i + 1] === '*') {
                $out .= '/*';
                $i += 2;
                while ($i + 1 < $n && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $out .= $sql[$i];
                    $i++;
                }
                $out .= '*/';
                $i += 2;
                continue;
            }

            /* Pomenovaný parameter */
            if ($c === ':' && $i + 1 < $n
                && preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', substr($sql, $i + 1), $mm)) {
                $name = $mm[0];
                $seen[$name] = ($seen[$name] ?? 0) + 1;
                if ($seen[$name] === 1) {
                    $out .= ':' . $name;
                } else {
                    $nn = $name . '_r' . $seen[$name];
                    $add[$nn] = $name;
                    $out .= ':' . $nn;
                }
                $i += 1 + strlen($name);
                continue;
            }

            $out .= $c;
            $i++;
        }

        foreach ($add as $nn => $orig) {
            if (array_key_exists($orig, $params)) {
                $params[$nn] = $params[$orig];
            } elseif (array_key_exists(':' . $orig, $params)) {
                $params[':' . $nn] = $params[':' . $orig];
            }
        }
        return [$out, $params];
    }

    /** @return array<int,array<string,mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::q($sql, $params)->fetchAll();
    }

    /**
     * Riadky po jednom (generátor) – na exporty a dávky, kde by fetchAll
     * pri desaťtisícoch riadkov zbytočne zaplnil pamäť PHP.
     *
     * @return Generator<int,array<string,mixed>>
     */
    public static function each(string $sql, array $params = []): Generator
    {
        $st = self::q($sql, $params);
        while (($r = $st->fetch()) !== false) {
            yield $r;
        }
        $st->closeCursor();
    }

    /** @return array<string,mixed>|null */
    public static function one(string $sql, array $params = []): ?array
    {
        $r = self::q($sql, $params)->fetch();
        return $r === false ? null : $r;
    }

    public static function val(string $sql, array $params = [], mixed $default = null): mixed
    {
        $v = self::q($sql, $params)->fetchColumn();
        return $v === false ? $default : $v;
    }

    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $ph   = array_map(static fn($c) => ':' . $c, $cols);
        $sql  = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $ph) . ')';
        self::q($sql, $data);
        return (int)self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $set = [];
        foreach (array_keys($data) as $c) {
            $set[] = "`$c` = :s_$c";
        }
        $params = [];
        foreach ($data as $k => $v) {
            $params['s_' . $k] = $v;
        }
        $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', $set) . ' WHERE ' . $where;
        return self::q($sql, array_merge($params, $whereParams))->rowCount();
    }

    /* =================================================================
     * TRANSAKCIE
     *
     * Operácie sa skladajú jedna z druhej: realizácia dokladu musí
     * uvoľniť rezerváciu, odpis karantény musí založiť výdajku. Keby
     * vnútorná operácia potvrdila transakciu, vonkajšia by už nemala čo
     * vrátiť späť a pri chybe by sa zapísala polovica práce – presne
     * tak sa strácali rezervácie.
     *
     * Preto sa počíta hĺbka. Prvý `begin()` otvorí skutočnú transakciu,
     * každý ďalší založí `SAVEPOINT`. `rollback()` vo vnútornej vrstve
     * vráti len jej vlastnú prácu, vo vonkajšej celú transakciu.
     * ================================================================= */

    /** Hĺbka zanorenia; 0 = žiadna transakcia nebeží. */
    private static int $depth = 0;

    public static function begin(): void
    {
        if (self::$depth === 0) {
            if (!self::pdo()->inTransaction()) {
                self::pdo()->beginTransaction();
            }
        } else {
            self::pdo()->exec('SAVEPOINT hx_' . self::$depth);
        }
        self::$depth++;
    }

    public static function commit(): void
    {
        if (self::$depth === 0) {
            return;                       // commit bez begin – nič nerobíme
        }
        self::$depth--;
        if (self::$depth === 0) {
            if (self::pdo()->inTransaction()) {
                self::pdo()->commit();
            }
            return;
        }
        /* Vnútorná vrstva skončila dobre – bod návratu už netreba.
           Nič sa nezapisuje, zápis urobí až vonkajší commit. */
        self::pdo()->exec('RELEASE SAVEPOINT hx_' . self::$depth);
    }

    public static function rollback(): void
    {
        if (self::$depth === 0) {
            if (self::pdo()->inTransaction()) {
                self::pdo()->rollBack();  // poistka pri nesúmernom volaní
            }
            return;
        }
        self::$depth--;
        if (self::$depth === 0) {
            if (self::pdo()->inTransaction()) {
                self::pdo()->rollBack();
            }
            return;
        }
        self::pdo()->exec('ROLLBACK TO SAVEPOINT hx_' . self::$depth);
    }

    /** Beží práve nejaká transakcia? */
    public static function inTransaction(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Zahodí rozpracovanú transakciu bez ohľadu na hĺbku.
     *
     * Volá sa z obsluhy neočakávanej chyby: keď sa stránka rúca, nemá
     * zmysel odvíjať vrstvy po jednej a hlavne sa nesmie zapísať nič.
     */
    public static function abortAll(): void
    {
        self::$depth = 0;
        try {
            if (self::pdo()->inTransaction()) {
                self::pdo()->rollBack();
            }
        } catch (Throwable $e) {
            /* spojenie už nemusí stáť – vtedy sa transakcia zruší sama */
        }
    }
}
