<?php
declare(strict_types=1);

/**
 * Merné jednotky a prepočty medzi nimi.
 *
 * Karta sa vedie v jednej jednotke – evidenčnej. Všetko na sklade,
 * všetky pohyby a celé ocenenie sú v nej. Objednáva sa však v kartónoch
 * a expeduje v paletách, preto má karta prevodník: koľko evidenčných
 * jednotiek je v jednej cudzej.
 *
 * Prepočet sa deje len na okraji – pri zadávaní a pri tlači. Do skladu
 * sa vždy zapíše evidenčné množstvo, takže sa nestane, že by jeden
 * doklad hovoril o kartónoch a druhý o kusoch a súčet by nesedel.
 *
 * Prevod sa dá zadať aj všeobecne (product_id = NULL) – napríklad
 * „paleta = 48 kartónov" pre celý sklad. Prevod na konkrétnej karte
 * má vždy prednosť pred všeobecným.
 */
final class Units
{
    /** @var array<int,array<string,mixed>>|null číselník jednotiek */
    private static ?array $units = null;
    /** @var array<int,array<int,array<string,mixed>>> prevody podľa karty */
    private static array $conv = [];

    /* ------------------------------------------------------------------
       ČÍSELNÍK JEDNOTIEK
       ------------------------------------------------------------------ */

    public static function all(bool $activeOnly = true): array
    {
        self::$units ??= DB::all('SELECT * FROM units ORDER BY code');
        if (!$activeOnly) {
            return self::$units;
        }
        return array_values(array_filter(self::$units, static fn($u) => (int)$u['is_active'] === 1));
    }

    public static function get(?int $id): ?array
    {
        if (!$id) {
            return null;
        }
        foreach (self::all(false) as $u) {
            if ((int)$u['id'] === $id) {
                return $u;
            }
        }
        return null;
    }

    public static function code(?int $id): string
    {
        $u = self::get($id);
        return $u ? (string)$u['code'] : '';
    }

    public static function forget(): void
    {
        self::$units = null;
        self::$conv  = [];
    }

    /* ------------------------------------------------------------------
       PREVODY
       ------------------------------------------------------------------ */

    /**
     * Prevody použiteľné pre kartu: jej vlastné plus všeobecné, ktoré
     * sedia na jej evidenčnú jednotku. Vlastné prebíjajú všeobecné.
     *
     * @return array<int,array<string,mixed>> kľúč = unit_id
     */
    public static function forProduct(int $productId, ?int $baseUnitId = null): array
    {
        if (isset(self::$conv[$productId])) {
            return self::$conv[$productId];
        }
        $company = Auth::companyId();
        $baseUnitId ??= (int)DB::val('SELECT unit_id FROM products WHERE id = :p', ['p' => $productId]);

        $rows = DB::all(
            'SELECT c.*, u.code AS unit_code, u.name AS unit_name, u.decimals
               FROM unit_conversions c
               JOIN units u ON u.id = c.unit_id
              WHERE c.company_id = :co AND c.is_active = 1
                AND (c.product_id = :p
                     OR (c.product_id IS NULL AND (c.base_unit_id = :b OR c.base_unit_id IS NULL)))
              ORDER BY c.product_id IS NULL, c.factor',
            ['co' => $company, 'p' => $productId, 'b' => $baseUnitId]
        );

        $out = [];
        foreach ($rows as $r) {
            $uid = (int)$r['unit_id'];
            if (!isset($out[$uid])) {        // prvý vyhráva – vlastné sú zoradené prvé
                $out[$uid] = $r;
            }
        }
        self::$conv[$productId] = $out;
        return $out;
    }

    /**
     * Koľko evidenčných jednotiek je v jednej jednotke `$unitId`.
     * Evidenčná jednotka aj neznámy prevod dávajú 1.
     */
    /**
     * Evidenčná jednotka karty. Doklad bez určenej jednotky si ju berie
     * odtiaľto – stĺpec `unit_id` je povinný a NULL by doklad neuložil.
     */
    public static function baseFor(int $productId): int
    {
        return (int)DB::val('SELECT unit_id FROM products WHERE id = :p', ['p' => $productId], 0);
    }

    public static function factor(int $productId, ?int $unitId, ?int $baseUnitId = null): float
    {
        if (!$unitId) {
            return 1.0;
        }
        $baseUnitId ??= (int)DB::val('SELECT unit_id FROM products WHERE id = :p', ['p' => $productId]);
        if ($unitId === $baseUnitId) {
            return 1.0;
        }
        $c = self::forProduct($productId, $baseUnitId)[$unitId] ?? null;
        return $c ? max(0.000001, (float)$c['factor']) : 1.0;
    }

    /** Zadané množstvo v cudzej jednotke → evidenčné množstvo. */
    public static function toBase(int $productId, float $qty, ?int $unitId, ?int $baseUnitId = null): float
    {
        return $qty * self::factor($productId, $unitId, $baseUnitId);
    }

    /** Evidenčné množstvo → množstvo v cudzej jednotke. */
    public static function fromBase(int $productId, float $qty, ?int $unitId, ?int $baseUnitId = null): float
    {
        $f = self::factor($productId, $unitId, $baseUnitId);
        return $f > 0 ? $qty / $f : $qty;
    }

    /**
     * Predvolená jednotka karty pre daný účel.
     *
     * @param string $purpose 'purchase' | 'sale' | 'stock'
     */
    public static function defaultFor(int $productId, string $purpose, ?int $baseUnitId = null): ?int
    {
        $col = match ($purpose) {
            'purchase' => 'use_purchase',
            'sale'     => 'use_sale',
            'stock'    => 'use_stock',
            default    => null,
        };
        if ($col === null) {
            return $baseUnitId;
        }
        foreach (self::forProduct($productId, $baseUnitId) as $uid => $c) {
            if ((int)$c[$col] === 1) {
                return $uid;
            }
        }
        return $baseUnitId;
    }

    /**
     * Zoznam jednotiek do výberu na doklade: evidenčná plus všetko,
     * na čo má karta prevod. Hodnota je unit_id, popis obsahuje aj
     * prepočet, aby bolo vidieť, čo sa zadáva.
     *
     * @return array<int,string>
     */
    public static function options(int $productId, ?int $baseUnitId = null): array
    {
        $baseUnitId ??= (int)DB::val('SELECT unit_id FROM products WHERE id = :p', ['p' => $productId]);
        $base = self::get($baseUnitId);
        $out  = [];
        if ($base) {
            $out[(int)$base['id']] = (string)$base['code'];
        }
        foreach (self::forProduct($productId, $baseUnitId) as $uid => $c) {
            if ($uid === $baseUnitId) {
                continue;
            }
            $out[$uid] = sprintf(
                '%s (%s %s)',
                $c['unit_code'],
                rtrim(rtrim(number_format((float)$c['factor'], 3, ',', ' '), '0'), ','),
                $base['code'] ?? ''
            );
        }
        return $out;
    }

    /**
     * Nájde kartu podľa čiarového kódu balenia.
     * Vráti [product_id, unit_id, factor] alebo null.
     */
    public static function byEan(string $ean): ?array
    {
        $ean = trim($ean);
        if ($ean === '') {
            return null;
        }
        $r = DB::one(
            'SELECT product_id, unit_id, factor FROM unit_conversions
              WHERE company_id = :c AND ean = :e AND is_active = 1 AND product_id IS NOT NULL
              LIMIT 1',
            ['c' => Auth::companyId(), 'e' => $ean]
        );
        if (!$r) {
            return null;
        }
        return [(int)$r['product_id'], (int)$r['unit_id'], (float)$r['factor']];
    }

    /**
     * Uloží prevod. Dvojica karta + jednotka je jedinečná, takže
     * opakované uloženie ten predošlý upraví.
     */
    public static function save(array $d): int
    {
        $company = Auth::companyId();
        $pid     = $d['product_id'] ?? null;
        $data = [
            'company_id'   => $company,
            'product_id'   => $pid ?: null,
            'unit_id'      => (int)$d['unit_id'],
            'base_unit_id' => $d['base_unit_id'] ?? null,
            'factor'       => max(0.000001, (float)$d['factor']),
            'ean'          => ($d['ean'] ?? '') !== '' ? $d['ean'] : null,
            'weight_kg'    => (float)($d['weight_kg'] ?? 0),
            'volume_m3'    => (float)($d['volume_m3'] ?? 0),
            'use_purchase' => !empty($d['use_purchase']) ? 1 : 0,
            'use_sale'     => !empty($d['use_sale']) ? 1 : 0,
            'use_stock'    => !empty($d['use_stock']) ? 1 : 0,
            'is_active'    => isset($d['is_active']) ? (int)$d['is_active'] : 1,
        ];

        $existing = DB::val(
            'SELECT id FROM unit_conversions
              WHERE company_id = :c AND unit_id = :u
                AND ' . ($pid ? 'product_id = :p' : 'product_id IS NULL'),
            $pid ? ['c' => $company, 'u' => $data['unit_id'], 'p' => $pid]
                 : ['c' => $company, 'u' => $data['unit_id']]
        );

        self::$conv = [];
        if ($existing) {
            DB::update('unit_conversions', $data, 'id = :id', ['id' => (int)$existing]);
            return (int)$existing;
        }
        return DB::insert('unit_conversions', $data);
    }

    /**
     * Pri jednom účele smie byť predvolená len jedna jednotka karty –
     * inak by systém nevedel, ktorú ponúknuť.
     */
    public static function clearDefault(int $productId, string $purpose, int $keepId): void
    {
        $col = match ($purpose) {
            'purchase' => 'use_purchase',
            'sale'     => 'use_sale',
            'stock'    => 'use_stock',
            default    => null,
        };
        if ($col === null) {
            return;
        }
        DB::q(
            "UPDATE unit_conversions SET $col = 0
              WHERE company_id = :c AND product_id = :p AND id <> :k",
            ['c' => Auth::companyId(), 'p' => $productId, 'k' => $keepId]
        );
        self::$conv = [];
    }
}
