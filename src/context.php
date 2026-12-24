<?php
declare(strict_types=1);

/**
 * Pracovný sklad – kontext, v ktorom beží celý systém.
 *
 * V Heliose si človek vyberie sklad a všetko ostatné sa mu podľa neho
 * zúži: stav, doklady, inventúry, objednávky. Je to podstatne menej
 * klikania než vyberať sklad na každej obrazovke zvlášť, a hlavne sa
 * tým nedá omylom vydať z nesprávneho skladu.
 *
 * Voľba sa drží na dvoch miestach:
 *   - v session, kvôli rýchlosti počas práce,
 *   - v `user_companies.last_warehouse_id`, aby ju systém vedel aj
 *     po odhlásení a na inom počítači.
 *
 * Keď je zvolený sklad, obrazovky sa ním riadia samy. Kto potrebuje
 * vidieť naprieč skladmi (vedúci, prehľady), prepne sa na „všetky".
 */
final class Context
{
    private const SESSION_KEY = 'ctx_warehouse';

    /**
     * Aktuálny sklad, alebo 0 keď sú zvolené všetky.
     *
     * Hodnota sa vždy overí proti tomu, čo používateľ smie vidieť –
     * medzitým mu mohli prístup odobrať alebo sklad vyradiť.
     */
    public static function warehouseId(): int
    {
        if (!Auth::check()) {
            return 0;
        }
        if (!isset($_SESSION[self::SESSION_KEY])) {
            self::load();
        }
        return (int)($_SESSION[self::SESSION_KEY] ?? 0);
    }

    /** Hlavička aktuálneho skladu, alebo null pri „všetky sklady". */
    public static function warehouse(): ?array
    {
        $id = self::warehouseId();
        if ($id <= 0) {
            return null;
        }
        return DB::one(
            'SELECT id, code, name, street, city, zip FROM warehouses WHERE id = :i',
            ['i' => $id]
        );
    }

    /** Popis do pätičky: „HL – Hlavný sklad" alebo „všetky sklady". */
    public static function label(): string
    {
        $w = self::warehouse();
        if (!$w) {
            return 'všetky sklady';
        }
        return (string)$w['code'] . ' – ' . (string)$w['name'];
    }

    /**
     * Sklady, medzi ktorými si používateľ môže vyberať.
     *
     * Rešpektuje obmedzenie na pridelené sklady; kto ho má zapnuté,
     * iné v zozname ani neuvidí.
     *
     * @return array<int,array>
     */
    public static function available(): array
    {
        $cid = Auth::companyId();
        if ($cid <= 0) {
            return [];
        }
        $sql = "SELECT w.id, w.code, w.name, w.city, w.sort_order,
                       (SELECT COUNT(*) FROM locations l
                         WHERE l.warehouse_id = w.id AND l.is_active = 1) AS loc_count,
                       (SELECT COALESCE(SUM(si.quantity),0) FROM stock_items si
                         WHERE si.warehouse_id = w.id) AS qty
                  FROM warehouses w
                 WHERE w.company_id = :c AND w.is_active = 1";
        $arg = ['c' => $cid];

        /* Obmedzenie na pridelené sklady. `warehouseIds()` vráti null,
           keď obmedzenie neplatí, a zoznam, keď platí – prázdny zoznam
           znamená, že človek nevidí žiadny sklad, nie všetky. */
        $allowed = Auth::warehouseIds();
        if ($allowed !== null) {
            if (!$allowed) {
                return [];
            }
            $sql .= ' AND w.id IN (' . implode(',', array_map('intval', $allowed)) . ')';
        }
        $sql .= ' ORDER BY w.sort_order, w.code';
        return DB::all($sql, $arg);
    }

    /**
     * Nastaví pracovný sklad. 0 znamená „všetky".
     *
     * @return bool podarilo sa – false, keď na ten sklad nemá právo
     */
    public static function setWarehouse(int $warehouseId): bool
    {
        if ($warehouseId > 0) {
            $ok = false;
            foreach (self::available() as $w) {
                if ((int)$w['id'] === $warehouseId) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return false;
            }
        }

        $_SESSION[self::SESSION_KEY] = $warehouseId;

        /* Zapamätanie na server. Keď sa zápis nepodarí, voľba aj tak
           platí do konca prihlásenia – nie je to dôvod ju zahodiť. */
        try {
            DB::q(
                'UPDATE user_companies SET last_warehouse_id = :w
                  WHERE user_id = :u AND company_id = :c',
                ['w' => $warehouseId ?: null, 'u' => Auth::id(), 'c' => Auth::companyId()]
            );
        } catch (Throwable $e) {
            AppErrors::note('Zapamätanie zvoleného skladu zlyhalo: ' . $e->getMessage(),
                            'src/context.php');
        }
        return true;
    }

    /**
     * Načíta zapamätanú voľbu pri prvom použití v relácii.
     *
     * Keď používateľ nemá nič zapamätané a vidí práve jeden sklad,
     * nastaví sa mu rovno – nemá zmysel pýtať sa na výber z jedného.
     */
    private static function load(): void
    {
        $_SESSION[self::SESSION_KEY] = 0;

        $last = (int)DB::val(
            'SELECT last_warehouse_id FROM user_companies WHERE user_id = :u AND company_id = :c',
            ['u' => Auth::id(), 'c' => Auth::companyId()],
            0
        );

        $avail = self::available();
        if ($last > 0) {
            foreach ($avail as $w) {
                if ((int)$w['id'] === $last) {
                    $_SESSION[self::SESSION_KEY] = $last;
                    return;
                }
            }
        }
        if (count($avail) === 1) {
            $_SESSION[self::SESSION_KEY] = (int)$avail[0]['id'];
        }
    }

    /** Pri prepnutí spoločnosti sa voľba skladu nesmie preniesť. */
    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /* ==================================================================
     * POMÔCKY DO DOTAZOV
     * ================================================================== */

    /**
     * Doplní podmienku na sklad do zoznamu WHERE podmienok.
     *
     * Volá sa z každej obrazovky, ktorá pracuje so skladom:
     *
     *     $w = ['d.company_id = :c'];
     *     $arg = ['c' => $cid];
     *     Context::applyFilter($w, $arg, 'd.warehouse_id');
     *
     * Keď je zvolené „všetky sklady", nepridá nič a obrazovka sa správa
     * ako doteraz.
     *
     * @param array<int,string>   $where
     * @param array<string,mixed> $args
     */
    public static function applyFilter(array &$where, array &$args, string $column,
                                       string $param = 'ctxwh'): void
    {
        $id = self::warehouseId();
        if ($id <= 0) {
            return;
        }
        $where[]      = $column . ' = :' . $param;
        $args[$param] = $id;
    }

    /**
     * Predvolený sklad do formulára: ten pracovný, inak prvý dostupný.
     * Vďaka tomu je nový doklad rovno v správnom sklade.
     */
    public static function defaultWarehouseId(): int
    {
        $id = self::warehouseId();
        if ($id > 0) {
            return $id;
        }
        $a = self::available();
        return $a ? (int)$a[0]['id'] : 0;
    }
}
