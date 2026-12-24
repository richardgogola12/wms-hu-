<?php
declare(strict_types=1);

/**
 * Meny, kurzy a prepočty medzi nimi.
 *
 * Číselník mien si napĺňa používateľ sám – systém dopredu nevie, s čím
 * firma obchoduje. Práve jedna mena je domáca (`is_home`); v nej sa
 * vedie sklad a v nej sú všetky súčty. Cudzie meny majú kurzový lístok
 * s platnosťou odo dňa, takže doklad spred roka sa prepočíta kurzom,
 * ktorý vtedy platil, a nie dnešným.
 *
 * Kurz je zapísaný ako „koľko domácej meny za `unit` cudzej". Pri HUF
 * sa bežne uvádza kurz za 100 jednotiek – preto stĺpec `unit`.
 */
final class Money
{
    /** @var array<int,array<string,mixed>>|null zoznam mien firmy */
    private static ?array $cache = null;
    /** @var array<string,float> kurzy načítané v tejto požiadavke */
    private static array $rates = [];

    /* ------------------------------------------------------------------
       ČÍSELNÍK
       ------------------------------------------------------------------ */

    /** Všetky meny firmy, domáca prvá. */
    public static function all(bool $activeOnly = true): array
    {
        if (self::$cache === null) {
            self::$cache = DB::all(
                'SELECT * FROM currencies WHERE company_id = :c
                  ORDER BY is_home DESC, sort_order, code',
                ['c' => Auth::companyId()]
            );
        }
        if (!$activeOnly) {
            return self::$cache;
        }
        return array_values(array_filter(self::$cache, static fn($r) => (int)$r['is_active'] === 1));
    }

    /** Jedna mena podľa id. */
    public static function get(?int $id): ?array
    {
        if (!$id) {
            return null;
        }
        foreach (self::all(false) as $c) {
            if ((int)$c['id'] === $id) {
                return $c;
            }
        }
        return null;
    }

    /** Mena podľa kódu (EUR, CZK…). */
    public static function byCode(string $code): ?array
    {
        $code = strtoupper(trim($code));
        foreach (self::all(false) as $c) {
            if ($c['code'] === $code) {
                return $c;
            }
        }
        return null;
    }

    /**
     * Domáca mena firmy. Keď ešte žiadna nie je označená, vráti prvú –
     * systém sa tak nezasekne na nenastavenom číselníku.
     */
    public static function home(): ?array
    {
        foreach (self::all(false) as $c) {
            if ((int)$c['is_home'] === 1) {
                return $c;
            }
        }
        return self::all(false)[0] ?? null;
    }

    public static function homeId(): ?int
    {
        $h = self::home();
        return $h ? (int)$h['id'] : null;
    }

    public static function homeCode(): string
    {
        $h = self::home();
        return $h ? (string)$h['code'] : 'EUR';
    }

    /** Po zápise do číselníka treba zabudnúť, čo sme si zapamätali. */
    public static function forget(): void
    {
        self::$cache = null;
        self::$rates = [];
    }

    /* ------------------------------------------------------------------
       KURZY
       ------------------------------------------------------------------ */

    /**
     * Kurz meny k dátumu: koľko domácej meny stojí jedna cudzia.
     *
     * Berie posledný lístok platný k danému dňu. Keď žiadny nie je,
     * vráti 1 – to je viditeľne zlé číslo, takže sa chyba prejaví hneď
     * a nie až v súčtoch o mesiac neskôr. Volajúci si to vie overiť
     * cez hasRate().
     */
    public static function rate(?int $currencyId, ?string $date = null): float
    {
        if (!$currencyId || $currencyId === self::homeId()) {
            return 1.0;
        }
        $date ??= date('Y-m-d');
        $key = $currencyId . '|' . $date;
        if (isset(self::$rates[$key])) {
            return self::$rates[$key];
        }

        $row = DB::one(
            'SELECT rate FROM exchange_rates
              WHERE currency_id = :c AND valid_from <= :d
              ORDER BY valid_from DESC LIMIT 1',
            ['c' => $currencyId, 'd' => $date]
        );
        $cur  = self::get($currencyId);
        $unit = $cur ? max(0.000001, (float)$cur['unit']) : 1.0;
        $rate = $row ? (float)$row['rate'] / $unit : 1.0;

        self::$rates[$key] = $rate;
        return $rate;
    }

    /** Je k dátumu vôbec nejaký kurz? Domáca mena ho nepotrebuje. */
    public static function hasRate(?int $currencyId, ?string $date = null): bool
    {
        if (!$currencyId || $currencyId === self::homeId()) {
            return true;
        }
        return (bool)DB::val(
            'SELECT 1 FROM exchange_rates WHERE currency_id = :c AND valid_from <= :d LIMIT 1',
            ['c' => $currencyId, 'd' => $date ?? date('Y-m-d')]
        );
    }

    /** Suma z cudzej meny do domácej. */
    public static function toHome(float $amount, ?int $currencyId, ?string $date = null): float
    {
        return $amount * self::rate($currencyId, $date);
    }

    /** Suma z domácej meny do cudzej. */
    public static function fromHome(float $amount, ?int $currencyId, ?string $date = null): float
    {
        $r = self::rate($currencyId, $date);
        return $r > 0 ? $amount / $r : $amount;
    }

    /* ------------------------------------------------------------------
       ZÁPIS
       ------------------------------------------------------------------ */

    /**
     * Uloží kurz. Na jeden deň je jeden kurz – opakovaný zápis ten
     * pôvodný prepíše, nezaloží druhý.
     */
    public static function setRate(int $currencyId, string $validFrom, float $rate, string $note = ''): void
    {
        /* Bez `company_id` sa dal prepísať kurz cudzej firme – a keďže
           kurz vstupuje do ocenenia zásob, prejavilo sa jej to okamžite. */
        $id = DB::val(
            'SELECT id FROM exchange_rates
              WHERE currency_id = :c AND valid_from = :d AND company_id = :co',
            ['c' => $currencyId, 'd' => $validFrom, 'co' => Auth::companyId()]
        );
        if ($id) {
            DB::update('exchange_rates', ['rate' => $rate, 'note' => $note], 'id = :id', ['id' => (int)$id]);
            return;
        }
        DB::insert('exchange_rates', [
            'company_id'  => Auth::companyId(),
            'currency_id' => $currencyId,
            'valid_from'  => $validFrom,
            'rate'        => $rate,
            'note'        => $note,
            'created_by'  => Auth::id(),
        ]);
        self::$rates = [];
    }

    /**
     * Označí menu ako domácu. Domáca je vždy práve jedna, preto sa
     * ostatným príznak zhodí v tej istej transakcii.
     */
    public static function setHome(int $currencyId): void
    {
        $company = Auth::companyId();
        DB::q('UPDATE currencies SET is_home = 0 WHERE company_id = :c', ['c' => $company]);
        DB::q('UPDATE currencies SET is_home = 1, is_active = 1 WHERE id = :i AND company_id = :c',
              ['i' => $currencyId, 'c' => $company]);
        DB::update('companies', ['home_currency_id' => $currencyId], 'id = :id', ['id' => $company]);
        self::forget();
    }

    /* ------------------------------------------------------------------
       ZOBRAZENIE
       ------------------------------------------------------------------ */

    /** Suma so symbolom meny, zaokrúhlená na jej počet desatinných miest. */
    public static function fmt(float $amount, ?int $currencyId = null): string
    {
        $cur = self::get($currencyId) ?? self::home();
        $dec = $cur ? (int)$cur['decimals'] : 2;
        $sym = $cur ? (string)$cur['symbol'] : '';
        $num = number_format($amount, $dec, ',', ' ');
        return $sym !== '' ? $num . ' ' . $sym : $num . ' ' . ($cur['code'] ?? '');
    }

    /** Zaokrúhlenie na počet miest danej meny – na to, čo sa ukladá. */
    public static function round(float $amount, ?int $currencyId = null): float
    {
        $cur = self::get($currencyId) ?? self::home();
        return round($amount, $cur ? (int)$cur['decimals'] : 2);
    }
}
