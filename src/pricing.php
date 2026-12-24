<?php
declare(strict_types=1);

/**
 * Cenotvorba – cenové úrovne, zľavy, marže a akcie.
 *
 * Cenová úroveň je spôsob, akým sa k cene dospeje:
 *
 *   FIXED     cena sa zadá ručne na karte (klasický cenník)
 *   MARGIN    cena = nákupná cena + marža %
 *   DISCOUNT  cena = základná predajná cena − zľava %
 *
 * Nad tým stoja záznamy v `product_prices`: konkrétna cena karty v danej
 * úrovni, voliteľne od množstva a s platnosťou od–do. To isté zariadi
 * množstevné zľavy aj termínované akcie – akcia je len cena s obdobím
 * a príznakom `is_action`, ktorá prebije bežnú.
 *
 * Poradie, v akom sa cena hľadá:
 *   1. akcia platná dnes na danú úroveň a množstvo
 *   2. bežná cena úrovne platná dnes
 *   3. výpočet podľa druhu úrovne (marža / zľava)
 *   4. základná predajná cena z karty
 * Nakoniec sa odpočíta individuálna zľava partnera.
 */
final class Pricing
{
    /** @var array<int,array<string,mixed>>|null cenové úrovne firmy */
    private static ?array $levels = null;

    /* ------------------------------------------------------------------
       CENOVÉ ÚROVNE
       ------------------------------------------------------------------ */

    public static function levels(bool $activeOnly = true): array
    {
        self::$levels ??= DB::all(
            'SELECT * FROM price_levels WHERE company_id = :c ORDER BY sort_order, code',
            ['c' => Auth::companyId()]
        );
        if (!$activeOnly) {
            return self::$levels;
        }
        return array_values(array_filter(self::$levels, static fn($l) => (int)$l['is_active'] === 1));
    }

    public static function level(?int $id): ?array
    {
        if (!$id) {
            return null;
        }
        foreach (self::levels(false) as $l) {
            if ((int)$l['id'] === $id) {
                return $l;
            }
        }
        return null;
    }

    /** Úroveň, ktorá sa použije, keď žiadna nie je zadaná. */
    public static function defaultLevel(): ?array
    {
        foreach (self::levels() as $l) {
            if ((int)$l['is_default'] === 1) {
                return $l;
            }
        }
        return self::levels()[0] ?? null;
    }

    public static function forget(): void
    {
        self::$levels = null;
    }

    /* ------------------------------------------------------------------
       VÝPOČET CENY
       ------------------------------------------------------------------ */

    /**
     * Predajná cena karty.
     *
     * @param array $opt  level_id, partner_id, quantity, date, unit_id
     * @return array{price:float,source:string,level:?array,discount:float}
     *         `source` hovorí, odkiaľ cena je – zobrazuje sa obsluhe,
     *         aby vedela, prečo tam to číslo je.
     */
    public static function sale(int $productId, array $opt = []): array
    {
        $date     = $opt['date'] ?? date('Y-m-d');
        $qty      = (float)($opt['quantity'] ?? 1);
        $partner  = isset($opt['partner_id']) ? (int)$opt['partner_id'] : 0;
        $levelId  = isset($opt['level_id']) ? (int)$opt['level_id'] : 0;
        $discount = 0.0;

        /* úroveň: zadaná → partnerova → východzia */
        if (!$levelId && $partner) {
            /* Cenotvorba beží aj cez verejné API napovedania, preto
               sa partner aj karta čítajú len v rámci vlastnej firmy –
               inak sa dali prechodom cez id vyčítať cudzie cenníky. */
            $p = DB::one('SELECT price_level_id, discount_pct FROM partners
                           WHERE id = :p AND company_id = :c',
                         ['p' => $partner, 'c' => Auth::companyId()]);
            if ($p) {
                $levelId  = (int)($p['price_level_id'] ?? 0);
                $discount = (float)($p['discount_pct'] ?? 0);
            }
        }
        $level = self::level($levelId) ?: self::defaultLevel();
        $prod  = DB::one('SELECT purchase_price, sale_price, vat_rate FROM products
                           WHERE id = :p AND company_id = :c',
                         ['p' => $productId, 'c' => Auth::companyId()]);
        if (!$prod) {
            return ['price' => 0.0, 'source' => 'karta neexistuje', 'level' => $level, 'discount' => 0.0];
        }

        $price  = (float)$prod['sale_price'];
        $source = 'základná cena karty';

        if ($level) {
            $row = self::lookup($productId, (int)$level['id'], $qty, $date);
            if ($row) {
                $price  = (float)$row['price'];
                $source = (int)$row['is_action'] === 1
                    ? 'akcia ' . self::period($row)
                    : 'cenník ' . $level['name'];
            } else {
                [$price, $source] = self::compute($level, $prod, $price);
            }
            if ((float)$level['rounding'] > 0) {
                $step  = (float)$level['rounding'];
                $price = round($price / $step) * $step;
            }
        }

        /* individuálna zľava partnera sa odpočíta až nakoniec */
        if ($discount > 0) {
            $price  *= (1 - $discount / 100);
            $source .= sprintf(', zľava partnera %s %%', rtrim(rtrim(number_format($discount, 2, ',', ''), '0'), ','));
        }

        /* cena je za evidenčnú jednotku – keď sa predáva v kartónoch,
           prepočítaj ju na tú jednotku, ktorá je na doklade */
        if (!empty($opt['unit_id'])) {
            $price *= Units::factor($productId, (int)$opt['unit_id']);
        }

        return [
            'price'    => round($price, 4),
            'source'   => $source,
            'level'    => $level,
            'discount' => $discount,
        ];
    }

    /**
     * Nákupná cena karty od dodávateľa – z dodávateľského cenníka,
     * inak z karty.
     *
     * @return array{price:float,source:string}
     */
    public static function purchase(int $productId, ?int $supplierId = null, float $qty = 1, ?string $date = null): array
    {
        $date ??= date('Y-m-d');
        if ($supplierId) {
            $row = DB::one(
                'SELECT unit_price FROM supplier_prices
                  WHERE product_id = :p AND partner_id = :s
                    AND min_qty <= :q
                    AND valid_from <= :d
                    AND (valid_to IS NULL OR valid_to >= :d)
                  ORDER BY min_qty DESC, valid_from DESC LIMIT 1',
                ['p' => $productId, 's' => $supplierId, 'q' => $qty, 'd' => $date]
            );
            if ($row) {
                return ['price' => (float)$row['unit_price'], 'source' => 'dodávateľský cenník'];
            }
        }
        $p = DB::val('SELECT purchase_price FROM products WHERE id = :p', ['p' => $productId]);
        return ['price' => (float)$p, 'source' => 'nákupná cena karty'];
    }

    /* ------------------------------------------------------------------
       VNÚTORNÉ
       ------------------------------------------------------------------ */

    /**
     * Najlepší záznam z cenníka: akcia má prednosť pred bežnou cenou,
     * pri rovnakom postavení vyhráva vyššie množstevné pásmo.
     */
    private static function lookup(int $productId, int $levelId, float $qty, string $date): ?array
    {
        return DB::one(
            'SELECT * FROM product_prices
              WHERE company_id = :c AND product_id = :p AND price_level_id = :l
                AND min_quantity <= :q
                AND (valid_from IS NULL OR valid_from <= :d)
                AND (valid_to   IS NULL OR valid_to   >= :d)
              ORDER BY is_action DESC, min_quantity DESC, id DESC
              LIMIT 1',
            ['c' => Auth::companyId(), 'p' => $productId, 'l' => $levelId, 'q' => $qty, 'd' => $date]
        );
    }

    /** Cena dopočítaná z druhu úrovne, keď v cenníku nič nie je. */
    private static function compute(array $level, array $prod, float $base): array
    {
        $val = (float)$level['value'];
        return match ($level['kind']) {
            'MARGIN'   => [(float)$prod['purchase_price'] * (1 + $val / 100),
                           sprintf('marža %s %% z nákupnej ceny', self::num($val))],
            'DISCOUNT' => [$base * (1 - $val / 100),
                           sprintf('zľava %s %% zo základnej ceny', self::num($val))],
            default    => [$base, 'základná cena karty'],
        };
    }

    private static function period(array $row): string
    {
        $f = $row['valid_from'] ? date('d.m.Y', strtotime((string)$row['valid_from'])) : '';
        $t = $row['valid_to']   ? date('d.m.Y', strtotime((string)$row['valid_to']))   : '';
        if ($f && $t) {
            return $f . ' – ' . $t;
        }
        if ($f) {
            return 'od ' . $f;
        }
        if ($t) {
            return 'do ' . $t;
        }
        return '';
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }

    /* ------------------------------------------------------------------
       HROMADNÉ PREPOČTY
       ------------------------------------------------------------------ */

    /**
     * Prepočíta ceny celej úrovne podľa jej predpisu a zapíše ich do
     * cenníka. Používa sa po zmene marže alebo nákupných cien.
     *
     * @return int koľko kariet sa prepísalo
     */
    public static function recalcLevel(int $levelId, ?int $categoryId = null): int
    {
        $level = self::level($levelId);
        if (!$level || $level['kind'] === 'FIXED') {
            return 0;
        }
        $company = Auth::companyId();
        $sql = 'SELECT id, purchase_price, sale_price, vat_rate FROM products
                 WHERE company_id = :c AND is_active = 1';
        $par = ['c' => $company];
        if ($categoryId) {
            $sql .= ' AND category_id = :cat';
            $par['cat'] = $categoryId;
        }

        $n = 0;
        foreach (DB::all($sql, $par) as $p) {
            [$price] = self::compute($level, $p, (float)$p['sale_price']);
            if ((float)$level['rounding'] > 0) {
                $step  = (float)$level['rounding'];
                $price = round($price / $step) * $step;
            }
            $id = DB::val(
                'SELECT id FROM product_prices
                  WHERE company_id = :c AND product_id = :p AND price_level_id = :l
                    AND min_quantity = 0 AND is_action = 0
                    AND valid_from IS NULL AND valid_to IS NULL',
                ['c' => $company, 'p' => (int)$p['id'], 'l' => $levelId]
            );
            if ($id) {
                DB::update('product_prices', ['price' => round($price, 4)], 'id = :id', ['id' => (int)$id]);
            } else {
                DB::insert('product_prices', [
                    'company_id'     => $company,
                    'product_id'     => (int)$p['id'],
                    'price_level_id' => $levelId,
                    'price'          => round($price, 4),
                    'min_quantity'   => 0,
                    'is_action'      => 0,
                    'note'           => 'prepočet úrovne',
                    'created_by'     => Auth::id(),
                ]);
            }
            $n++;
        }
        return $n;
    }

    /**
     * Všetky ceny karty naprieč úrovňami – na kartu tovaru.
     */
    public static function forProduct(int $productId, ?string $date = null): array
    {
        $date ??= date('Y-m-d');
        $out = [];
        foreach (self::levels() as $l) {
            $r = self::sale($productId, ['level_id' => (int)$l['id'], 'date' => $date]);
            $out[] = [
                'level'    => $l,
                'price'    => $r['price'],
                'source'   => $r['source'],
                'currency' => $l['currency_id'] ? (int)$l['currency_id'] : Money::homeId(),
            ];
        }
        return $out;
    }
}
