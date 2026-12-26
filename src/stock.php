<?php
declare(strict_types=1);

final class Stock
{
    /**
     * Overí, že dátum nespadá do uzavretého (odovzdaného) obdobia.
     * @throws RuntimeException
     */
    public static function assertPeriodOpen(int $companyId, string $date): void
    {
        $lock = DB::val('SELECT locked_until FROM companies WHERE id = :c', ['c' => $companyId]);
        if ($lock && strtotime($date) <= strtotime((string)$lock)) {
            throw new RuntimeException(
                'Obdobie je uzavreté do ' . fmt_date((string)$lock)
                . ' – doklad s dátumom ' . fmt_date($date) . ' už nie je možné zaúčtovať.'
            );
        }
    }

    /* ------------------------------------------------------------------
     * REZERVÁCIE ZÁSOB
     * Potvrdený výdaj/prevod zablokuje tovar, aby ho medzitým nevydal
     * niekto iný. Rezervácia sa uvoľní pri realizácii, storne
     * alebo vrátení dokladu do rozpracovania.
     * ------------------------------------------------------------------ */
    /**
     * Odloží zásobu pre riadok dokladu a zapíše, koľko sa naozaj odložilo.
     *
     * Rozdeľuje sa po riadkoch zásoby, nie podľa lokácie z dokladu.
     * Dôvod: riadok môže mať lokáciu 0 („nezadaná"), a vtedy by sa
     * `UPDATE … WHERE location_id = 0` netrafil do ničoho – doklad by sa
     * tváril ako rezervovaný a zásobu by nedržal. Prednosť dostane
     * lokácia z riadku, zvyšok sa doberie odinakiaľ.
     *
     * @return float koľko sa skutočne podarilo odložiť
     */
    private static function reserveItem(array $doc, array $item): float
    {
        $need = round((float)$item['quantity'], 3);
        if ($need <= 0) {
            return 0.0;
        }
        $rows = DB::all(
            'SELECT id, quantity, reserved_quantity, blocked_quantity, location_id
               FROM stock_items
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND batch_no = :b
                AND quantity - reserved_quantity - blocked_quantity > 0
              ORDER BY (location_id = :pref) DESC, id
              FOR UPDATE',
            ['c' => (int)$doc['company_id'], 'w' => (int)$doc['warehouse_id'],
             'p' => (int)$item['product_id'], 'b' => (string)$item['batch_no'],
             'pref' => (int)$item['location_id']]
        );

        $left = $need;
        foreach ($rows as $r) {
            if ($left <= 0) {
                break;
            }
            $free = (float)$r['quantity'] - (float)$r['reserved_quantity']
                  - (float)$r['blocked_quantity'];
            $take = min($left, $free);
            if ($take <= 0) {
                continue;
            }
            DB::q('UPDATE stock_items SET reserved_quantity = reserved_quantity + :q
                    WHERE id = :i',
                  ['q' => round($take, 3), 'i' => (int)$r['id']]);
            $left -= $take;
        }
        $done = round($need - $left, 3);
        DB::q('UPDATE document_items SET reserved_quantity = :q WHERE id = :i',
              ['q' => $done, 'i' => (int)$item['id']]);
        return $done;
    }

    /**
     * Vráti späť presne to, čo riadok odložil.
     *
     * Berie sa zapísané `document_items.reserved_quantity`, nie aktuálne
     * množstvo riadku. Terminál totiž riadok rozdelí alebo prepíše a
     * dopočítavaná hodnota by vrátila inam, než sa odložilo – na jednej
     * lokácii by zostala rezervácia bez dokladu a inej by sa odhryzlo.
     */
    public static function releaseItem(array $doc, array $item): void
    {
        $left = round((float)($item['reserved_quantity'] ?? 0), 3);
        if ($left <= 0) {
            return;
        }
        $rows = DB::all(
            'SELECT id, reserved_quantity FROM stock_items
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND batch_no = :b AND reserved_quantity > 0
              ORDER BY (location_id = :pref) DESC, id
              FOR UPDATE',
            ['c' => (int)$doc['company_id'], 'w' => (int)$doc['warehouse_id'],
             'p' => (int)$item['product_id'], 'b' => (string)$item['batch_no'],
             'pref' => (int)$item['location_id']]
        );
        foreach ($rows as $r) {
            if ($left <= 0) {
                break;
            }
            $give = min($left, (float)$r['reserved_quantity']);
            DB::q('UPDATE stock_items SET reserved_quantity = reserved_quantity - :q
                    WHERE id = :i',
                  ['q' => round($give, 3), 'i' => (int)$r['id']]);
            $left -= $give;
        }
        DB::q('UPDATE document_items SET reserved_quantity = 0 WHERE id = :i',
              ['i' => (int)$item['id']]);
    }

    /**
     * Odloží zásobu celého dokladu.
     *
     * Beží vo vlastnej transakcii, ale tá je vnorená (DB::begin pozná
     * hĺbku), takže sa to dá volať aj zvnútra realizácie. Chyba sa
     * vyhadzuje ďalej – kedysi sa len zapísala do logu a volajúci si
     * myslel, že zásoba je odložená, hoci nebola.
     *
     * @throws RuntimeException keď sa odložiť nepodarilo
     */
    public static function reserveDocument(int $documentId): void
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = :i', ['i' => $documentId]);
        if (!$doc || (int)$doc['is_reserved'] === 1) {
            return;
        }
        if (doc_type_dir((string)$doc['doc_type']) === 'in') {
            return;   // rezervovať má zmysel len pri odchode zo skladu
        }
        /* Výdajka z objednávky odberateľa nerezervuje znova – objednávka
           ten tovar už drží. Kedysi sa pripočítalo druhýkrát a medzi
           potvrdením a realizáciou sklad tvrdil, že nemá tovar, ktorý
           má; `available()` dokonca vyšlo záporne. */
        if (!empty($doc['sales_order_id'])) {
            DB::q('UPDATE documents SET is_reserved = 1 WHERE id = :i', ['i' => $documentId]);
            return;
        }
        DB::begin();
        try {
            $items = DB::all('SELECT * FROM document_items WHERE document_id = :d',
                             ['d' => $documentId]);
            $chyba = [];
            foreach ($items as $it) {
                $done = self::reserveItem($doc, $it);
                if ($done + 0.0000001 < (float)$it['quantity']) {
                    $chyba[] = (string)$it['line_no'];
                }
            }
            DB::q('UPDATE documents SET is_reserved = 1 WHERE id = :i', ['i' => $documentId]);
            DB::commit();

            /* Čiastočne odložený doklad nie je chyba – tovar môže doraziť
               neskôr. Ale musí to byť vidieť, nie sa to dozvedieť až pri
               realizácii. */
            if ($chyba) {
                AppErrors::note(
                    'Doklad ' . (string)$doc['number'] . ': na riadkoch '
                    . implode(', ', $chyba) . ' nebolo možné odložiť celé množstvo.',
                    'src/stock.php', 'WARNING'
                );
            }
        } catch (Throwable $e) {
            DB::rollback();
            throw new RuntimeException('Odloženie zásoby zlyhalo: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Vráti odloženú zásobu celého dokladu späť medzi voľnú.
     *
     * @throws RuntimeException keď sa vrátiť nepodarilo
     */
    public static function releaseDocument(int $documentId): void
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = :i', ['i' => $documentId]);
        if (!$doc || (int)$doc['is_reserved'] !== 1) {
            return;
        }
        /* Čo doklad nerezervoval, to ani nevracia – tovar drží
           objednávka a tá si ho uvoľní sama (SalesOrders::release). */
        if (!empty($doc['sales_order_id'])) {
            DB::q('UPDATE documents SET is_reserved = 0 WHERE id = :i', ['i' => $documentId]);
            return;
        }
        DB::begin();
        try {
            $items = DB::all('SELECT * FROM document_items WHERE document_id = :d',
                             ['d' => $documentId]);
            foreach ($items as $it) {
                self::releaseItem($doc, $it);
            }
            DB::q('UPDATE documents SET is_reserved = 0 WHERE id = :i', ['i' => $documentId]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            throw new RuntimeException('Uvoľnenie zásoby zlyhalo: ' . $e->getMessage(), 0, $e);
        }
    }

    /* ------------------------------------------------------------------
     * Prepočet súčtov dokladu
     * ------------------------------------------------------------------ */
    public static function recalcDocument(int $documentId): void
    {
        $sum = DB::one(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(quantity),0) AS qty, COALESCE(SUM(line_total),0) AS val
             FROM document_items WHERE document_id = :d',
            ['d' => $documentId]
        );
        DB::q(
            'UPDATE documents SET item_count = :c, total_quantity = :q, total_value = :v, updated_at = NOW()
             WHERE id = :id',
            ['c' => (int)$sum['cnt'], 'q' => $sum['qty'], 'v' => $sum['val'], 'id' => $documentId]
        );
    }

    /* ------------------------------------------------------------------
     * Aktuálny stav skladovej karty (riadok stock_items) - s zámkom
     * ------------------------------------------------------------------ */
    /* ==================================================================
     * OCENENIE: VÁŽENÝ PRIEMER ALEBO FIFO
     *
     * Každý príjem založí vrstvu so svojou obstarávacou cenou. Výdaj
     * uberá od najstaršej vrstvy. Vrstvy sa vedú vždy, aj keď je firma
     * nastavená na vážený priemer – vďaka tomu sa dá FIFO kedykoľvek
     * zapnúť a systém má z čoho počítať.
     *
     * Vrstva je na dvojicu (sklad, karta, šarža). Lokácia v nej zámerne
     * nie je: presun medzi lokáciami v rámci skladu nie je nákup ani
     * predaj, nemá prečo meniť obstarávaciu cenu.
     * ================================================================== */

    /** @var array<int,string> ocenenie firmy – aby sme sa nepýtali pri každom riadku */
    private static array $valuationCache = [];

    /** Čo išlo pri poslednej realizácii do mínusu – na upozornenie v hláške. */
    private static array $negLog = [];

    /** Vráti 'AVG' alebo 'FIFO' podľa nastavenia firmy. */
    public static function valuationMethod(int $companyId): string
    {
        if (!isset(self::$valuationCache[$companyId])) {
            $m = (string)DB::val(
                'SELECT valuation_method FROM companies WHERE id = :c',
                ['c' => $companyId],
                'AVG'
            );
            self::$valuationCache[$companyId] = $m === 'FIFO' ? 'FIFO' : 'AVG';
        }
        return self::$valuationCache[$companyId];
    }

    /**
     * Zahodí zapamätaný spôsob ocenenia.
     *
     * Vo webovej aplikácii to netreba – každý požiadavok začína načisto.
     * Potrebujú to dlho bežiace skripty (testy, dávkové prepočty), ktoré
     * si nastavenie v priebehu behu zmenia a ďalej by počítali po starom.
     */
    public static function forgetValuation(?int $companyId = null): void
    {
        if ($companyId === null) {
            self::$valuationCache = [];
        } else {
            unset(self::$valuationCache[$companyId]);
        }
    }

    /**
     * Doplní lokácie výdajovým riadkom bez lokácie. Vráti true, keď
     * sa niečo zmenilo. Riadok sa podľa potreby rozdelí na viac lokácií.
     */
    private static function autoAssignLocations(int $documentId, int $companyId, int $whId): bool
    {
        $changed = false;
        $rows = DB::all("SELECT * FROM document_items
                          WHERE document_id = :d AND location_id = 0 AND serial_no = ''
                          ORDER BY line_no, id", ['d' => $documentId]);
        foreach ($rows as $it) {
            $qty   = (float)$it['quantity'];
            $batch = (string)$it['batch_no'];
            $pid   = (int)$it['product_id'];
            $atZero = (float)DB::val(
                'SELECT COALESCE(SUM(quantity - blocked_quantity),0) FROM stock_items
                  WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                    AND location_id = 0 AND batch_no = :b',
                ['c' => $companyId, 'w' => $whId, 'p' => $pid, 'b' => $batch], 0);
            if ($atZero + 0.0000001 >= $qty) {
                continue;
            }
            $plan = self::pickLocations($companyId, $whId, $pid, $qty, $batch);
            if ($plan['short'] > 0.0000001 && self::negativeAllowed($pid)) {
                /* výdaj do mínusu: čo je, vezme sa z regálov, chýbajúce ide
                   do mínusu na poslednom z nich (alebo na predvolenom regáli
                   karty) – nie „bez lokácie", kde by sa záporný stav stratil */
                if ($plan['lines']) {
                    $last = count($plan['lines']) - 1;
                    $plan['lines'][$last]['quantity'] = round((float)$plan['lines'][$last]['quantity'] + $plan['short'], 3);
                } else {
                    $def = (int)DB::val('SELECT COALESCE(default_location_id,0) FROM products WHERE id = :p', ['p' => $pid], 0);
                    if ($def <= 0) {
                        continue;
                    }
                    $plan['lines'][] = ['location_id' => $def, 'batch_no' => $batch, 'expiry_date' => null, 'quantity' => $qty];
                }
                $plan['short'] = 0.0;
            }
            if (!$plan['lines'] || $plan['short'] > 0.0000001) {
                continue;   /* nie je dosť nikde – nech to povie bežná kontrola */
            }
            $price = (float)$it['unit_price'];
            foreach ($plan['lines'] as $i => $pl) {
                $q = (float)$pl['quantity'];
                if ($i === 0) {
                    DB::q('UPDATE document_items SET location_id = :l, batch_no = :b, expiry_date = :e,
                                  quantity = :q, line_total = :t WHERE id = :i',
                          ['l' => $pl['location_id'], 'b' => $pl['batch_no'], 'e' => $pl['expiry_date'],
                           'q' => $q, 't' => round($q * $price, 2), 'i' => (int)$it['id']]);
                    continue;
                }
                $copy = $it;
                unset($copy['id']);
                $copy['line_no']           = (int)DB::val('SELECT COALESCE(MAX(line_no),0)+1 FROM document_items
                                                            WHERE document_id = :d', ['d' => $documentId], 1);
                $copy['location_id']       = $pl['location_id'];
                $copy['batch_no']          = $pl['batch_no'];
                $copy['expiry_date']       = $pl['expiry_date'];
                $copy['quantity']          = $q;
                $copy['line_total']        = round($q * $price, 2);
                $copy['reserved_quantity'] = 0;
                $copy['picked_quantity']   = 0;
                DB::insert('document_items', $copy);
            }
            $changed = true;
        }
        if ($changed) {
            self::recalcDocument($documentId);
        }
        return $changed;
    }

    /**
     * Presunie časť rezervácie z jednej lokácie na iné lokácie tej istej
     * šarže, kde je tovar voľný. Vráti, koľko sa podarilo presunúť.
     *
     * Rezervácia sa uvoľňuje podľa tovaru a šarže (lokácia je len
     * prednosť), takže presun medzi lokáciami nič nerozbije.
     */
    private static function shiftReservation(int $companyId, int $warehouseId, int $productId,
                                             string $batch, int $fromLocation, float $qty): float
    {
        $rows = DB::all(
            'SELECT id, quantity - reserved_quantity - blocked_quantity AS free
               FROM stock_items
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p AND batch_no = :b
                AND location_id <> :l AND quantity - reserved_quantity - blocked_quantity > 0
              ORDER BY quantity - reserved_quantity - blocked_quantity DESC
              FOR UPDATE',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId, 'b' => $batch, 'l' => $fromLocation]
        );
        $left = $qty;
        foreach ($rows as $r) {
            if ($left <= 0.0000001) {
                break;
            }
            $t = min($left, (float)$r['free']);
            DB::q('UPDATE stock_items SET reserved_quantity = reserved_quantity + :q WHERE id = :i',
                  ['q' => round($t, 3), 'i' => (int)$r['id']]);
            $left -= $t;
        }
        return round($qty - $left, 3);
    }

    /**
     * Z ktorých lokácií tovar vziať, aby sa dalo vydať `$need`.
     *
     * Poradie je FEFO – najprv to, čomu najskôr skončí doba použiteľnosti,
     * potom najstaršie uložené. Vracia rozpis, nie jedinú lokáciu: keď je
     * tovar na troch miestach, doklad má tri riadky a dá sa zrealizovať.
     * Dovtedy mal doklad z objednávky lokáciu 0 a realizácia skončila
     * hláškou o nedostatku zásoby, hoci tovar na sklade bol.
     *
     * Rezervácie sa neodčítavajú – vlastnú rezerváciu doklad pred
     * realizáciou uvoľní a cudziu stále skontroluje `applyMovement`,
     * takže by sa odčítala dvakrát.
     *
     * @param int $preferLocation lokácia, ktorú predpísala kancelária – ide prvá
     * @return array{lines:array<int,array{location_id:int,batch_no:string,expiry_date:?string,quantity:float}>,short:float}
     */
    public static function pickLocations(
        int $companyId,
        int $warehouseId,
        int $productId,
        float $need,
        string $batch = '',
        int $preferLocation = 0
    ): array {
        $need = round($need, 3);
        if ($need <= 0) {
            return ['lines' => [], 'short' => 0.0];
        }

        $args = ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId];
        /* Blokované kusy sa nevychystávajú – z riadku je k dispozícii len
           to, čo nie je v karanténe. */
        $sql  = 'SELECT location_id, batch_no, expiry_date,
                        (quantity - blocked_quantity) AS quantity
                   FROM stock_items
                  WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                    AND quantity - blocked_quantity > 0';
        if ($batch !== '') {
            $sql .= ' AND batch_no = :b';
            $args['b'] = $batch;
        }
        $sql .= ' ORDER BY (expiry_date IS NULL), expiry_date, id';
        $rows = DB::all($sql, $args);

        if ($preferLocation > 0) {
            usort($rows, static fn($a, $b) =>
                ((int)$a['location_id'] === $preferLocation ? 0 : 1)
                <=> ((int)$b['location_id'] === $preferLocation ? 0 : 1));
        }

        $lines = [];
        foreach ($rows as $r) {
            if ($need <= 0.0001) {
                break;
            }
            $take = min($need, (float)$r['quantity']);
            if ($take <= 0.0001) {
                continue;
            }
            $lines[] = [
                'location_id' => (int)$r['location_id'],
                'batch_no'    => (string)$r['batch_no'],
                'expiry_date' => $r['expiry_date'] ?? null,
                'quantity'    => round($take, 3),
            ];
            $need = round($need - $take, 3);
        }

        return ['lines' => $lines, 'short' => max(0.0, $need)];
    }

    /** Založí vrstvu pri príjme. */
    private static function layerAdd(
        int $companyId,
        int $warehouseId,
        int $productId,
        string $batch,
        float $qty,
        float $unitCost,
        ?int $documentId,
        string $movementDate
    ): void {
        if ($qty <= 0) {
            return;
        }
        DB::insert('stock_layers', [
            'company_id'    => $companyId,
            'warehouse_id'  => $warehouseId,
            'product_id'    => $productId,
            'batch_no'      => $batch,
            'quantity'      => round($qty, 3),
            'orig_quantity' => round($qty, 3),
            'unit_cost'     => round($unitCost, 4),
            'received_at'   => $movementDate . ' ' . date('H:i:s'),
            'document_id'   => $documentId,
            'is_closed'     => 0,
        ]);
    }

    /**
     * Ubere množstvo z vrstiev od najstaršej a vráti priemernú cenu
     * toho, čo sa skutočne odobralo.
     *
     * Keď vrstvy nepokryjú celé množstvo (sklad sa rozbiehal bez nich,
     * alebo sa robila oprava), zvyšok sa ocení poslednou známou cenou –
     * výdaj sa kvôli chýbajúcej vrstve nezastaví, lebo tovar na sklade
     * preukázateľne je.
     *
     * @return float cena za mernú jednotku
     */
    /**
     * Uberie z vrstvy, ktorú založil práve tento doklad.
     *
     * Používa sa pri storne príjemky. Bežné `layerTake()` ide podľa FIFO
     * od najstaršej vrstvy, čo je pri výdaji správne, ale pri storne nie:
     * storno príjemky za 10 €/ks by zožralo starú vrstvu za 5 €/ks a
     * hodnota zásoby by sa rozišla s tým, čo je naozaj na sklade.
     *
     * Keď sa vrstva dokladu nenájde (už sa z nej stihlo vydať), zvyšok
     * doberie FIFO – lepšie než neubrať nič.
     */
    private static function layerTakeFromDocument(
        int $companyId,
        int $warehouseId,
        int $productId,
        string $batch,
        int $documentId,
        float $qty
    ): void {
        if ($qty <= 0) {
            return;
        }
        $rows = DB::all(
            'SELECT id, quantity FROM stock_layers
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND batch_no = :b AND document_id = :d AND quantity > 0
              ORDER BY id DESC
              FOR UPDATE',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId,
             'b' => $batch, 'd' => $documentId]
        );
        $left = $qty;
        foreach ($rows as $r) {
            if ($left <= 0.0000001) {
                break;
            }
            $take = min($left, (float)$r['quantity']);
            $rest = round((float)$r['quantity'] - $take, 3);
            DB::q('UPDATE stock_layers SET quantity = :q, is_closed = :cl WHERE id = :id',
                  ['q' => $rest, 'cl' => $rest <= 0.0000001 ? 1 : 0, 'id' => (int)$r['id']]);
            $left -= $take;
        }
        if ($left > 0.0000001) {
            /* Z vrstvy sa už medzitým vydávalo. Zvyšok zoberieme ako pri
               bežnom výdaji a poznačíme – rozdiel v ocenení je tým vidieť. */
            self::layerTake($companyId, $warehouseId, $productId, $batch, $left, 0.0);
            AppErrors::note(
                'Storno dokladu #' . $documentId . ': z prijatej vrstvy sa už vydalo, '
                . fmt_qty($left) . ' MJ sa odpísalo podľa FIFO.',
                'src/stock.php', 'WARNING'
            );
        }
    }

    private static function layerTake(
        int $companyId,
        int $warehouseId,
        int $productId,
        string $batch,
        float $qty,
        float $fallback
    ): float {
        if ($qty <= 0) {
            return $fallback;
        }
        $rows = DB::all(
            'SELECT id, quantity, unit_cost FROM stock_layers
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND batch_no = :b AND is_closed = 0 AND quantity > 0
              ORDER BY received_at, id
              FOR UPDATE',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId, 'b' => $batch]
        );

        $left  = $qty;
        $value = 0.0;
        foreach ($rows as $r) {
            if ($left <= 0.0000001) {
                break;
            }
            $take  = min($left, (float)$r['quantity']);
            $value += $take * (float)$r['unit_cost'];
            $left  -= $take;
            $rest   = round((float)$r['quantity'] - $take, 3);
            DB::q(
                'UPDATE stock_layers SET quantity = :q, is_closed = :cl WHERE id = :id',
                ['q' => $rest, 'cl' => $rest <= 0.0000001 ? 1 : 0, 'id' => (int)$r['id']]
            );
        }

        if ($left > 0.0000001) {
            $value += $left * $fallback;
        }
        return $qty > 0 ? $value / $qty : $fallback;
    }

    /**
     * Vráti zostatok vo vrstvách – na kontrolu konzistencie.
     * @return array{quantity:float,value:float}
     */
    public static function layerBalance(int $companyId, int $warehouseId, int $productId, string $batch = ''): array
    {
        $r = DB::one(
            'SELECT COALESCE(SUM(quantity),0) AS q, COALESCE(SUM(quantity * unit_cost),0) AS v
               FROM stock_layers
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND batch_no = :b AND is_closed = 0',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId, 'b' => $batch]
        );
        return ['quantity' => (float)($r['q'] ?? 0), 'value' => (float)($r['v'] ?? 0)];
    }

    private static function lockStockRow(int $companyId, int $warehouseId, int $productId, int $locationId, string $batch): array
    {
        $row = DB::one(
            'SELECT * FROM stock_items
             WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
               AND location_id = :l AND batch_no = :b FOR UPDATE',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId, 'l' => $locationId, 'b' => $batch]
        );
        if ($row) {
            return $row;
        }
        $id = DB::insert('stock_items', [
            'company_id'        => $companyId,
            'warehouse_id'      => $warehouseId,
            'product_id'        => $productId,
            'location_id'       => $locationId,
            'batch_no'          => $batch,
            'quantity'          => 0,
            'reserved_quantity' => 0,
            'avg_price'         => 0,
        ]);
        return DB::one('SELECT * FROM stock_items WHERE id = :id FOR UPDATE', ['id' => $id]) ?? [];
    }

    /* ==================================================================
     * PRESUN MEDZI LOKÁCIAMI V RÁMCI JEDNÉHO SKLADU
     *
     * Nie je to doklad – celkové množstvo na sklade sa nemení, len sa
     * prepíše umiestnenie. V histórii vzniknú dva pohyby typu PL
     * (výdaj zo zdrojovej a príjem na cieľovú lokáciu), takže je vždy
     * dohľadateľné, kto a kedy tovar presunul.
     * ================================================================== */

    /**
     * Presun konkrétneho množstva jednej položky.
     *
     * @return array{ok:bool, message:string}
     */
    public static function relocate(
        int $companyId,
        int $warehouseId,
        int $productId,
        int $fromLocation,
        int $toLocation,
        string $batch,
        float $qty,
        int $userId,
        string $note = ''
    ): array {
        if ($qty <= 0) {
            return ['ok' => false, 'message' => 'Množstvo musí byť väčšie ako nula.'];
        }
        if ($fromLocation === $toLocation) {
            return ['ok' => false, 'message' => 'Zdrojová a cieľová lokácia sú rovnaké.'];
        }
        foreach ([$fromLocation, $toLocation] as $loc) {
            if ($loc > 0 && !(int)DB::val(
                'SELECT COUNT(*) FROM locations WHERE id = :i AND warehouse_id = :w',
                ['i' => $loc, 'w' => $warehouseId])) {
                return ['ok' => false, 'message' => 'Lokácia nepatrí tomuto skladu.'];
            }
        }

        $fromCode = $fromLocation ? (string)DB::val('SELECT code FROM locations WHERE id = :i',
                                                   ['i' => $fromLocation], '') : 'bez lokácie';
        $toCode   = $toLocation ? (string)DB::val('SELECT code FROM locations WHERE id = :i',
                                                 ['i' => $toLocation], '') : 'bez lokácie';
        $src = DB::one(
            'SELECT * FROM stock_items WHERE company_id = :c AND warehouse_id = :w
               AND product_id = :p AND location_id = :l AND batch_no = :b',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId,
             'l' => $fromLocation, 'b' => $batch]
        );
        $price  = $src ? (float)$src['avg_price'] : 0.0;
        $expiry = $src['expiry_date'] ?? null;
        $text   = 'Presun ' . $fromCode . ' → ' . $toCode . ($note !== '' ? ' · ' . $note : '');
        $date   = date('Y-m-d');

        DB::begin();
        try {
            /* Presun v rámci skladu sa vrstiev nedotýka – inak by sa
               novou vrstvou pokazilo poradie FIFO. */
            self::applyMovement($companyId, $warehouseId, $productId, $fromLocation, $batch,
                'OUT', $qty, $price, 'PL', null, null, $date, $text, $userId, null, false);
            self::applyMovement($companyId, $warehouseId, $productId, $toLocation, $batch,
                'IN', $qty, $price, 'PL', null, null, $date, $text, $userId, $expiry, false);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        $pCode = (string)DB::val('SELECT code FROM products WHERE id = :i', ['i' => $productId], '');
        Audit::log('STOCK', $productId, 'RELOCATE',
                   $pCode . ' · ' . fmt_qty($qty) . ' · ' . $fromCode . ' → ' . $toCode, $companyId);

        return ['ok' => true, 'message' => 'Presunuté <b>' . fmt_qty($qty) . '</b> '
            . h($pCode) . ' z <b>' . h($fromCode) . '</b> na <b>' . h($toCode) . '</b>.'];
    }

    /**
     * Presun celého obsahu lokácie.
     * Rezervované kusy zostávajú na mieste – patria potvrdenému dokladu,
     * ktorý s nimi počíta na pôvodnej pozícii.
     *
     * @return array{ok:bool, message:string, moved:int, skipped:int}
     */
    public static function relocateAll(
        int $companyId,
        int $warehouseId,
        int $fromLocation,
        int $toLocation,
        int $userId
    ): array {
        if ($fromLocation === $toLocation) {
            return ['ok' => false, 'message' => 'Zdrojová a cieľová lokácia sú rovnaké.',
                    'moved' => 0, 'skipped' => 0];
        }
        $rows = DB::all(
            'SELECT * FROM stock_items WHERE company_id = :c AND warehouse_id = :w
               AND location_id = :l AND quantity > 0',
            ['c' => $companyId, 'w' => $warehouseId, 'l' => $fromLocation]
        );
        if (!$rows) {
            return ['ok' => false, 'message' => 'Lokácia je prázdna – niet čo presúvať.',
                    'moved' => 0, 'skipped' => 0];
        }

        $moved = 0;
        $skipped = 0;
        $partial = 0;
        foreach ($rows as $r) {
            /* blokované (karanténa) aj rezervované zostávajú – inak by presun
               celého riadku spadol na kontrole blokovanej zásoby a nepresunulo
               by sa ani to, čo voľné je */
            $free = (float)$r['quantity'] - (float)$r['reserved_quantity'] - (float)$r['blocked_quantity'];
            if ($free <= 0.0000001) {
                $skipped++;
                continue;
            }
            if ($free < (float)$r['quantity'] - 0.0000001) {
                $partial++;
            }
            $res = self::relocate($companyId, $warehouseId, (int)$r['product_id'],
                                  $fromLocation, $toLocation, (string)$r['batch_no'],
                                  $free, $userId, 'hromadný presun');
            if ($res['ok']) {
                $moved++;
            } else {
                $skipped++;
            }
        }

        $msg = 'Presunutých položiek: <b>' . $moved . '</b>.';
        if ($partial) {
            $msg .= ' Pri ' . $partial . ' položkách zostali rezervované alebo blokované kusy na pôvodnej lokácii.';
        }
        if ($skipped) {
            $msg .= ' Nepresunutých: ' . $skipped . '.';
        }
        return ['ok' => $moved > 0, 'message' => $msg, 'moved' => $moved, 'skipped' => $skipped];
    }

    /**
     * Koľko smie doklad ešte vziať z tovaru (a regála), aby výdaj prešiel.
     *
     * Voľné = stav − blokované − rezervácie iných dokladov. Vlastnú
     * rezerváciu dokladu sa vracia späť a odpočíta sa, čo už majú iné
     * riadky toho istého dokladu. Pri regáli platí menšie z dvoch: čo je
     * na regáli a čo je voľné na celom sklade.
     *
     * @return array{limit:float, blocked:float, reserved:float}
     */
    public static function issueAvailable(int $documentId, int $productId, int $locationId = 0,
                                          string $batch = '', int $excludeItemId = 0): array
    {
        $doc = DB::one('SELECT company_id, warehouse_id FROM documents WHERE id = :i', ['i' => $documentId]);
        if (!$doc) {
            return ['limit' => 0.0, 'blocked' => 0.0, 'reserved' => 0.0];
        }
        $par = ['c' => (int)$doc['company_id'], 'w' => (int)$doc['warehouse_id'], 'p' => $productId];
        $bSql = '';
        if ($batch !== '') {
            $bSql = ' AND batch_no = :b';
            $par['b'] = $batch;
        }
        $wh = DB::one('SELECT COALESCE(SUM(quantity),0) AS q, COALESCE(SUM(blocked_quantity),0) AS bl,
                              COALESCE(SUM(reserved_quantity),0) AS rs
                         FROM stock_items WHERE company_id = :c AND warehouse_id = :w AND product_id = :p' . $bSql, $par)
              ?: ['q' => 0, 'bl' => 0, 'rs' => 0];
        $own = (float)DB::val('SELECT COALESCE(SUM(reserved_quantity),0) FROM document_items
                                WHERE document_id = :d AND product_id = :p', ['d' => $documentId, 'p' => $productId], 0.0);
        $foreign = max(0.0, (float)$wh['rs'] - $own);
        $others = (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM document_items
                                   WHERE document_id = :d AND product_id = :p AND id <> :x',
                                 ['d' => $documentId, 'p' => $productId, 'x' => $excludeItemId], 0.0);
        $limit = (float)$wh['q'] - (float)$wh['bl'] - $foreign - $others;
        $blocked = (float)$wh['bl'];
        if ($locationId > 0) {
            $lp = $par + ['l' => $locationId];
            $lc = DB::one('SELECT COALESCE(SUM(quantity),0) AS q, COALESCE(SUM(blocked_quantity),0) AS bl,
                                  COALESCE(SUM(reserved_quantity),0) AS rs
                             FROM stock_items WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                              AND location_id = :l' . $bSql, $lp) ?: ['q' => 0, 'bl' => 0, 'rs' => 0];
            /* cudzia rezervácia na regáli sa pri výdaji presúva inam, ak je inde voľno –
               na regáli preto obmedzuje len stav bez blokovaného */
            $othersHere = (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM document_items
                                           WHERE document_id = :d AND product_id = :p AND location_id = :l AND id <> :x',
                                         ['d' => $documentId, 'p' => $productId, 'l' => $locationId, 'x' => $excludeItemId], 0.0);
            $limit = min($limit, (float)$lc['q'] - (float)$lc['bl'] - $othersHere);
            $blocked = (float)$lc['bl'];
        }
        return ['limit' => round(max(0.0, $limit), 3), 'blocked' => round($blocked, 3), 'reserved' => round($foreign, 3)];
    }

    /** Text chyby pri prekročení – s blokovaným a rezervovaným. */
    public static function issueLimitText(string $code, array $a, string $unit, string $loc = ''): string
    {
        return $code . ($loc !== '' ? ' na regáli ' . $loc : '') . ': na výdaj je voľných najviac ' . fmt_qty($a['limit']) . ' ' . $unit
            . ($a['blocked'] > 0 ? ' (blokované ' . fmt_qty($a['blocked']) . ')' : '')
            . ($a['reserved'] > 0 ? ' (rezervované inými dokladmi ' . fmt_qty($a['reserved']) . ')' : '') . '.';
    }

    /** Má karta zapnutý výdaj do mínusu? (Kým databáza stĺpec nemá, nie.) */
    public static function negativeOnCard(int $productId): bool
    {
        try {
            return (int)DB::val('SELECT allow_negative FROM products WHERE id = :i', ['i' => $productId], 0) === 1;
        } catch (Throwable) {
            return false;
        }
    }

    /** Smie aktuálny používateľ vydať tento tovar do mínusu? */
    public static function negativeAllowed(int $productId): bool
    {
        return class_exists('Auth', false) && Auth::can('stock.negative') && self::negativeOnCard($productId);
    }

    /* ------------------------------------------------------------------
     * Jeden pohyb (interné) – zapíše stock_items + stock_movements
     * ------------------------------------------------------------------ */
    private static function applyMovement(
        int $companyId,
        int $warehouseId,
        int $productId,
        int $locationId,
        string $batch,
        string $direction,        // IN | OUT
        float $qty,
        float $unitPrice,
        string $docType,
        ?int $documentId,
        ?int $documentItemId,
        string $movementDate,
        string $note,
        int $userId,
        ?string $expiry = null,
        bool $touchLayers = true
    ): float {
        if ($qty <= 0) {
            return $unitPrice;
        }
        $st     = self::lockStockRow($companyId, $warehouseId, $productId, $locationId, $batch);
        $before = (float)$st['quantity'];
        $avg    = (float)$st['avg_price'];

        $fifo = self::valuationMethod($companyId) === 'FIFO';

        if ($direction === 'IN') {
            $after = $before + $qty;
            /* Príjem po výdaji do mínusu: chýbajúce kusy sa „splatia" a do
               vrstiev ide len to, čo stav dostane nad nulu – inak by vrstvy
               ukazovali viac tovaru, než na sklade je. Priemer berie cenu
               tohto príjmu, záporný stav sa do neho nemieša. */
            $whBefore = $touchLayers ? (float)DB::val(
                'SELECT COALESCE(SUM(quantity),0) FROM stock_items
                  WHERE company_id = :c AND warehouse_id = :w AND product_id = :p AND batch_no = :b',
                ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId, 'b' => $batch], 0.0) : 0.0;
            /* Vážený priemer nákupnej ceny. Počíta sa aj s nulovou cenou:
               bezplatný príjem (vzorky, bonus, náhrada) je tovar, ktorý nič
               nestál, a priemer má preto klesnúť. Kedysi sa pri nule priemer
               nemenil a vrstva sa založila za doterajší priemer – tisíc
               vzoriek tak navýšilo hodnotu zásoby o desaťtisíce eur, ktoré
               firma nikdy nezaplatila, a v tejto podobe to išlo aj do
               podkladov pre účtovníctvo. */
            $avg = $before < 0 ? $unitPrice
                 : ($after > 0 ? (($before * $avg) + ($qty * $unitPrice)) / $after : $unitPrice);
            /* Vrstvu zakladáme vždy – aj pri váženom priemere. Vďaka tomu
               sa dá firma prepnúť na FIFO bez toho, aby sa musela história
               dopočítavať spätne. Presun v rámci jedného skladu vrstvy
               neberie ani nezakladá – tovar sklad neopustil a jeho
               obstarávacia cena sa meniť nemá. */
            if ($touchLayers) {
                $layerQty = $whBefore < 0 ? max(0.0, $whBefore + $qty) : $qty;
                self::layerAdd($companyId, $warehouseId, $productId, $batch,
                               $layerQty, $unitPrice, $documentId, $movementDate);
            }
        } else {
            $after    = $before - $qty;
            $reserved = (float)($st['reserved_quantity'] ?? 0);

            /* Do mínusu len výdaj dokladom (nie presun), len tovar, ktorý to
               má na karte povolené, a len používateľ s právom stock.negative. */
            if ($after < -0.0000001 && !($touchLayers && doc_type_dir($docType) === 'out' && self::negativeAllowed($productId))) {
                $pName = (string)DB::val('SELECT name FROM products WHERE id = :id', ['id' => $productId], '');
                throw new RuntimeException(
                    'Nedostatok zásoby: ' . $pName . ' – na sklade ' . fmt_qty($before)
                    . ', požadované ' . fmt_qty($qty) . '.'
                    . (self::negativeOnCard($productId) ? ' Karta výdaj do mínusu povoľuje, ale na to nemáte právo.' : '')
                );
            }
            if ($after < -0.0000001) {
                $pc = (string)DB::val('SELECT code FROM products WHERE id = :id', ['id' => $productId], '');
                $lc = $locationId ? (string)DB::val('SELECT code FROM locations WHERE id = :i', ['i' => $locationId], '') : 'bez lokácie';
                self::$negLog[] = $pc . ' (' . $lc . ') ' . fmt_qty($after);
            }

            /* Blokované kusy (karanténa, poškodené) sa nesmú vydať ani vtedy,
               keď sú fyzicky na sklade. Kto ich potrebuje vydať, musí najprv
               blokovanie uvoľniť alebo použiť odpis – aby bolo v histórii
               vidieť, že tovar odišiel z karantény, a nie len „zo skladu". */
            $blocked = (float)($st['blocked_quantity'] ?? 0);
            if ($blocked > 0 && $after < $blocked - 0.0000001) {
                $pName = (string)DB::val('SELECT name FROM products WHERE id = :id', ['id' => $productId], '');
                throw new RuntimeException(
                    'Blokovaná zásoba: ' . $pName . ' – z ' . fmt_qty($before)
                    . ' je ' . fmt_qty($blocked) . ' blokované (karanténa alebo poškodené). '
                    . 'K dispozícii je najviac ' . fmt_qty(max(0, $before - $blocked))
                    . '. Blokovanie uvoľnite v Sklad → Blokovaná zásoba.'
                );
            }

            /* Rezervované kusy patria inému potvrdenému dokladu. Vlastnú rezerváciu
               doklad uvoľní ešte pred realizáciou, takže tu už ide výhradne o cudzie.

               Rezervácia však nie je viazaná na konkrétny regál – drží
               „N kusov tejto šarže na sklade". Keď teda cudzia rezervácia
               leží práve tu, ale tá istá šarža je voľná na inej lokácii,
               rezervácia sa tam presunie a výdaj prejde. Chyba je len vtedy,
               keď voľný tovar naozaj nikde nie je. */
            if ($reserved > 0 && $after < $reserved - 0.0000001) {
                $deficit = round($reserved - max(0.0, $after), 3);
                $moved   = self::shiftReservation($companyId, $warehouseId, $productId,
                                                  $batch, $locationId, $deficit);
                if ($moved > 0) {
                    DB::q('UPDATE stock_items SET reserved_quantity = GREATEST(reserved_quantity - :q, 0)
                            WHERE id = :i', ['q' => $moved, 'i' => (int)$st['id']]);
                    $reserved = round($reserved - $moved, 3);
                }
            }
            if ($reserved > 0 && $after < $reserved - 0.0000001) {
                $pName = (string)DB::val('SELECT name FROM products WHERE id = :id', ['id' => $productId], '');
                $free  = max(0, $before - $reserved);
                $who   = DB::all(
                    "SELECT DISTINCT d.number FROM documents d
                     JOIN document_items di ON di.document_id = d.id
                     WHERE d.company_id = :c AND d.warehouse_id = :w AND d.is_reserved = 1
                       AND di.product_id = :p AND di.location_id = :l AND di.batch_no = :b
                     LIMIT 3",
                    ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId,
                     'l' => $locationId, 'b' => $batch]
                );
                $docs = [];
                foreach ($who as $x) {
                    $docs[] = (string)$x['number'];
                }
                throw new RuntimeException(
                    'Zásoba je rezervovaná: ' . $pName . ' – na sklade ' . fmt_qty($before)
                    . ', z toho rezervované ' . fmt_qty($reserved)
                    . ', voľné iba ' . fmt_qty($free) . ' (požadované ' . fmt_qty($qty) . ').'
                    . ($docs ? ' Rezervuje: ' . implode(', ', $docs) . '.' : '')
                );
            }
            /* Výdaj zo skladu uberie vrstvy. Pri FIFO je ich cena zároveň
               cenou výdaja; pri váženom priemere sa vrstvy len udržiavajú
               v súlade so skutočnosťou. */
            if ($touchLayers) {
                $taken = self::layerTake($companyId, $warehouseId, $productId, $batch, $qty, $avg);
                if ($fifo) {
                    $unitPrice = $taken;
                }
            }
            if ($unitPrice <= 0) {
                $unitPrice = $avg;
            }
        }

        /* Pri FIFO sa `avg_price` dopočíta z vrstiev, nie z priemeru.
        
           Výdaj pri FIFO odchádza za cenu vrstvy, ale `avg_price` sa
           pri výdaji nikdy neprepočítavala – a práve tú používajú všetky
           prehľady (ocenenie zásob, obrátkovosť, ležiaky, karta tovaru).
           Platilo preto „počiatočná zásoba + príjmy − výdaje ≠ konečná
           zásoba" a rozdiel sa kumuloval. Namiesto prepisovania dotazov
           v šiestich zostavách sa udržiava jedna hodnota, ktorá zodpovedá
           skutočnosti. */
        if ($fifo && $touchLayers) {
            $lay = DB::one(
                'SELECT COALESCE(SUM(quantity),0) AS qty,
                        COALESCE(SUM(quantity * unit_cost),0) AS val
                   FROM stock_layers
                  WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                    AND batch_no = :b AND is_closed = 0',
                ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId, 'b' => $batch]
            ) ?: ['qty' => 0, 'val' => 0];
            if ((float)$lay['qty'] > 0.0000001) {
                $avg = (float)$lay['val'] / (float)$lay['qty'];
            }
        }

        DB::q(
            'UPDATE stock_items SET quantity = :q, avg_price = :a, last_movement_at = NOW() WHERE id = :id',
            ['q' => round($after, 3), 'a' => round($avg, 4), 'id' => $st['id']]
        );
        /* expirácia patrí k šarži – doplní sa pri príjme, ak ju karta ešte nemá */
        if ($direction === 'IN' && $expiry) {
            DB::q('UPDATE stock_items SET expiry_date = :e WHERE id = :id AND (expiry_date IS NULL OR expiry_date > :e2)',
                  ['e' => $expiry, 'e2' => $expiry, 'id' => $st['id']]);
        }

        DB::insert('stock_movements', [
            'company_id'       => $companyId,
            'warehouse_id'     => $warehouseId,
            'product_id'       => $productId,
            'location_id'      => $locationId,
            'batch_no'         => $batch,
            'document_id'      => $documentId,
            'document_item_id' => $documentItemId,
            'doc_type'         => $docType,
            'movement_type'    => $direction,
            'quantity'         => round($qty, 3),
            'quantity_before'  => round($before, 3),
            'quantity_after'   => round($after, 3),
            'unit_price'       => round($unitPrice, 4),
            'total_value'      => round($qty * $unitPrice, 2),
            'movement_date'    => $movementDate,
            'note'             => mb_substr($note, 0, 255),
            'created_by'       => $userId,
        ]);

        return $unitPrice;
    }

    /* ------------------------------------------------------------------
     * REALIZÁCIA DOKLADU NA SKLAD
     * ------------------------------------------------------------------ */
    public static function postDocument(int $documentId, int $userId): array
    {
        self::$negLog = [];
        DB::begin();
        try {
            $doc = DB::one('SELECT * FROM documents WHERE id = :id FOR UPDATE', ['id' => $documentId]);
            if (!$doc) {
                throw new RuntimeException('Doklad neexistuje.');
            }
            if ($doc['status'] === 'POSTED') {
                throw new RuntimeException('Doklad je už realizovaný.');
            }
            if ($doc['status'] === 'CANCELLED') {
                throw new RuntimeException('Stornovaný doklad nie je možné realizovať.');
            }

            $items = DB::all('SELECT * FROM document_items WHERE document_id = :d ORDER BY line_no, id', ['d' => $documentId]);
            if (!$items) {
                throw new RuntimeException('Doklad neobsahuje žiadne položky.');
            }
            foreach ($items as $it) {
                if ((float)$it['quantity'] <= 0) {
                    throw new RuntimeException('Riadok č. ' . $it['line_no'] . ' má nulové alebo záporné množstvo.');
                }
            }
            if ($doc['doc_type'] === 'PP') {
                if (empty($doc['target_warehouse_id'])) {
                    throw new RuntimeException('Prevodka musí mať vyplnený cieľový sklad.');
                }
                if ((int)$doc['target_warehouse_id'] === (int)$doc['warehouse_id']) {
                    throw new RuntimeException('Zdrojový a cieľový sklad musia byť rôzne.');
                }
            }

            /* Kapacita lokácií: čo je nastavené na BLOCK, sa nad limit
               neuloží. WARN sa objaví v hláške po realizácii – obsluha
               má vedieť, že miesto je plné, ale doklad sa jej nezastaví. */
            $cap = Capacity::checkDocument($documentId);
            if ($cap['block']) {
                throw new RuntimeException(
                    'Doklad by prekročil kapacitu lokácií: ' . implode(' ', $cap['block'])
                    . ' Uložte tovar inam alebo limit upravte v číselníku lokácií.'
                );
            }

            /* Sériové čísla: počet musí sedieť s množstvom a kus, ktorý
               už odišiel, sa nesmie vydať druhýkrát. Kontroluje sa pred
               pohybom – po ňom by sa doklad musel stornovať. */
            $serial = Serials::validateDocument($documentId);
            if ($serial['errors']) {
                throw new RuntimeException(
                    'Sériové čísla: ' . implode(' ', $serial['errors'])
                );
            }

            $companyId = (int)$doc['company_id'];
            $whId      = (int)$doc['warehouse_id'];

            /* Výdajka k odberateľskej objednávke: tovar je na sklade
               odložený práve pre ňu. Rezerváciu treba uvoľniť ešte pred
               pohybom – inak by si doklad sám sebe zahatal cestu
               kontrolou „zásoba je rezervovaná". */
            if (!empty($doc['sales_order_id']) && $doc['doc_type'] === 'VY') {
                SalesOrders::release((int)$doc['sales_order_id']);
            }
            $date      = (string)$doc['doc_date'];
            $note      = 'Doklad ' . $doc['number'];

            self::assertPeriodOpen($companyId, $date);

            /* Odložená zásoba sa mení na skutočný pohyb. Musí to byť až
               tu, vnútri tejto transakcie a za všetkými kontrolami: keď
               realizácia spadne, musí sa rezervácia vrátiť spolu s ňou.
               Kedysi to bežalo pred transakciou a po neúspešnej
               realizácii zostal doklad potvrdený, ale bez odloženej
               zásoby – tovar bol voľný a odniesol ho prvý ďalší výdaj. */
            self::releaseDocument($documentId);

            /* Lokácia riadku musí patriť skladu dokladu (pri prevodke
               cieľová lokácia cieľovému skladu). Inak by zásoba vznikla
               „na sklade A, na regáli zo skladu B" – v hale ju nikto nenájde. */
            $tgtWh = (int)($doc['target_warehouse_id'] ?? 0);
            foreach ($items as $it) {
                foreach ([['location_id', $whId], ['target_location_id', $tgtWh]] as [$col, $w]) {
                    $l = (int)($it[$col] ?? 0);
                    if ($l > 0 && !(int)DB::val('SELECT COUNT(*) FROM locations WHERE id = :l AND warehouse_id = :w',
                                                ['l' => $l, 'w' => $w], 0)) {
                        throw new RuntimeException('Riadok č. ' . $it['line_no']
                            . ': lokácia nepatrí ' . ($col === 'location_id' ? 'skladu dokladu' : 'cieľovému skladu') . '.');
                    }
                }
            }

            /* Výdaj bez lokácie: keď tovar „bez lokácie" na sklade nie je,
               ale leží na regáloch, rozpíše sa riadok na lokácie sám
               (najskôr expirujúce). Inak by realizácia hlásila nedostatok
               zásoby, hoci tovar na sklade je. */
            if (in_array((string)$doc['doc_type'], ['VY', 'VD', 'IM', 'PP'], true)
                && self::autoAssignLocations($documentId, $companyId, $whId)) {
                $items = DB::all('SELECT * FROM document_items WHERE document_id = :d ORDER BY line_no, id',
                                 ['d' => $documentId]);
            }

            foreach ($items as $it) {
                $qty   = (float)$it['quantity'];
                $price = (float)$it['unit_price'];
                /* Najprv zľava, až potom doprava. Zľavu dáva dodávateľ
                   z ceny tovaru – na prepravcu ani na clo nedosiahne.
                   Opačné poradie znižovalo rabatom aj dopravu, takže sa
                   zásoba ocenila nižšie, než koľko tovar naozaj stál. */
                if ((float)($it['discount_pct'] ?? 0) > 0) {
                    $price = $price * (1 - (float)$it['discount_pct'] / 100);
                }
                /* Doprava, clo a balné patria do ceny tovaru. Rozpustené
                   sú už na riadku (LandedCosts::apply), tu sa len
                   pripočítajú – nech sú v priemere aj vo vrstvách FIFO. */
                if (in_array((string)$doc['doc_type'], ['PR', 'VO'], true)
                    && (float)($it['landed_cost'] ?? 0) > 0) {
                    $price += (float)$it['landed_cost'];
                }
                $loc   = (int)$it['location_id'];
                $batch = (string)$it['batch_no'];
                $pid   = (int)$it['product_id'];

                switch ($doc['doc_type']) {
                    case 'PR': // príjemka
                    case 'VO': // vratka od odberateľa – tovar sa vracia na sklad
                    case 'IP': // inventúrny prebytok
                        self::applyMovement($companyId, $whId, $pid, $loc, $batch, 'IN', $qty, $price, (string)$doc['doc_type'], $documentId, (int)$it['id'], $date, $note, $userId, $it['expiry_date']);
                        break;

                    case 'VY': // výdajka
                    case 'VD': // vratka dodávateľovi – tovar odchádza zo skladu
                    case 'IM': // inventúrne manko
                        self::applyMovement($companyId, $whId, $pid, $loc, $batch, 'OUT', $qty, $price, (string)$doc['doc_type'], $documentId, (int)$it['id'], $date, $note, $userId);
                        break;

                    case 'PP': // prevodka: výdaj zo zdroja + príjem do cieľa
                        $targetLoc = (int)($it['target_location_id'] ?? 0);
                        $targetWh  = (int)$doc['target_warehouse_id'];
                        /* Keď prevodka zostáva v tom istom sklade, je to len
                           presun medzi lokáciami – vrstvy sa nehýbu. Pri
                           prevode do iného skladu vrstva putuje s tovarom
                           aj so svojou obstarávacou cenou. */
                        $sameWh = $targetWh === $whId;
                        $outPrice = self::applyMovement($companyId, $whId, $pid, $loc, $batch, 'OUT', $qty, $price, 'PP', $documentId, (int)$it['id'], $date, $note . ' (výdaj)', $userId, null, !$sameWh);
                        self::applyMovement($companyId, $targetWh, $pid, $targetLoc, $batch, 'IN', $qty, $outPrice, 'PP', $documentId, (int)$it['id'], $date, $note . ' (príjem)', $userId, $it['expiry_date'], !$sameWh);
                        break;

                    default:
                        throw new RuntimeException('Neznámy typ dokladu: ' . $doc['doc_type']);
                }
            }

            /* Pohyb sériových čísel ide v tej istej transakcii ako pohyb
               zásoby – inak by sa evidencia kusov mohla rozísť so stavom
               skladu, keby zápis spadol na polceste. */
            Serials::applyDocument($documentId, $userId);

            DB::q(
                "UPDATE documents SET status = 'POSTED', posted_by = :u, posted_at = NOW(), updated_at = NOW() WHERE id = :id",
                ['u' => $userId, 'id' => $documentId]
            );
            self::recalcDocument($documentId);

            /* Objednávky sa dopočítavajú v tej istej transakcii. Keby to
               bolo za commitom, `FOR UPDATE` v SalesOrders::reserve() by
               bežalo v autocommite a zámok by padol hneď po SELECT-e –
               dve súbežné realizácie by rezervovali ten istý kus dvakrát. */
            if (!empty($doc['order_id'])) {
                Orders::refreshFulfillment((int)$doc['order_id']);
            }
            if (!empty($doc['sales_order_id'])) {
                /* Doplní objednávke, koľko už odišlo, a zvyšok si znova
                   odloží – aby na ďalšiu dodávku zostalo rezervované. */
                SalesOrders::refresh((int)$doc['sales_order_id']);
                SalesOrders::reserve((int)$doc['sales_order_id']);
            }
            DB::commit();

            Audit::log('DOCUMENT', $documentId, 'POST', 'Realizácia dokladu ' . $doc['number'] . ' na sklad');
            $msg = 'Doklad ' . $doc['number'] . ' bol úspešne realizovaný na sklad.';
            if ($cap['warn']) {
                $msg .= ' Upozornenie: ' . implode(' ', $cap['warn']);
            }
            if ($serial['warnings']) {
                $msg .= ' Upozornenie: ' . implode(' ', $serial['warnings']);
            }
            if (self::$negLog) {
                $msg .= ' POZOR – zásoba išla do mínusu: ' . implode(', ', self::$negLog)
                      . '. Vyrovnajte ju príjmom alebo inventúrou.';
                Audit::log('DOCUMENT', $documentId, 'NEGATIVE', 'Výdaj do mínusu: ' . implode(', ', self::$negLog));
            }
            return ['ok' => true, 'message' => $msg, 'negative' => self::$negLog];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /* ------------------------------------------------------------------
     * STORNO DOKLADU – vytvorí opačné pohyby
     * ------------------------------------------------------------------ */
    public static function cancelDocument(int $documentId, int $userId, string $reason = ''): array
    {
        DB::begin();
        try {
            $doc = DB::one('SELECT * FROM documents WHERE id = :id FOR UPDATE', ['id' => $documentId]);
            if (!$doc) {
                throw new RuntimeException('Doklad neexistuje.');
            }
            if ($doc['status'] === 'CANCELLED') {
                throw new RuntimeException('Doklad je už stornovaný.');
            }
            /* Uzávierka sa kontroluje proti dátumu dokladu, nie proti
               dnešku. Doklad z uzavretého decembra sa inak dal dnes
               stornovať a účtovníctvo sa so skladom rozišlo. */
            self::assertPeriodOpen((int)$doc['company_id'], (string)$doc['doc_date']);

            if ($doc['status'] === 'POSTED') {
                $movs = DB::all('SELECT * FROM stock_movements WHERE document_id = :d ORDER BY id', ['d' => $documentId]);
                if (!$movs) {
                    /* Pohyby sú zarchivované (tools/archive.php), takže sa
                       nedá zostaviť, čo presne vrátiť. Storno by prepísalo
                       stav dokladu a zásobu nechalo navýšenú – ticho a
                       nenávratne. Radšej sa nespraví nič. */
                    throw new RuntimeException(
                        'Doklad nemá v evidencii žiadne pohyby – zrejme sú zarchivované. '
                        . 'Stornovať sa nedá; vystavte opravný doklad.'
                    );
                }
                /* Presun v rámci jedného skladu vrstvy nebral ani nezakladal,
                   tak sa ich nesmie dotknúť ani jeho storno – inak by zožralo
                   najstaršiu skutočnú vrstvu a poradie FIFO by sa rozpadlo. */
                $sameWh = (string)$doc['doc_type'] === 'PP'
                       && (int)($doc['target_warehouse_id'] ?? 0) === (int)$doc['warehouse_id'];
                foreach ($movs as $m) {
                    $rev = $m['movement_type'] === 'IN' ? 'OUT' : 'IN';
                    /* Reverz príjmu musí ubrať z tej vrstvy, ktorú príjem
                       založil – nie od najstaršej, ako robí FIFO. Inak by
                       storno príjemky za 10 € zožralo starú vrstvu za 5 €
                       a hodnota zásoby by sa rozišla s realitou. */
                    if ($rev === 'OUT' && !$sameWh) {
                        self::layerTakeFromDocument(
                            (int)$m['company_id'], (int)$m['warehouse_id'],
                            (int)$m['product_id'], (string)$m['batch_no'],
                            $documentId, (float)$m['quantity']
                        );
                    }
                    self::applyMovement(
                        (int)$m['company_id'],
                        (int)$m['warehouse_id'],
                        (int)$m['product_id'],
                        (int)$m['location_id'],
                        (string)$m['batch_no'],
                        $rev,
                        (float)$m['quantity'],
                        (float)$m['unit_price'],
                        (string)$m['doc_type'],
                        $documentId,
                        $m['document_item_id'] !== null ? (int)$m['document_item_id'] : null,
                        date('Y-m-d'),
                        'STORNO dokladu ' . $doc['number'] . ($reason !== '' ? ' – ' . $reason : ''),
                        $userId,
                        null,
                        /* vrstvy sme pri reverze príjmu vybavili vyššie */
                        !$sameWh && $rev !== 'OUT'
                    );
                }
            }

            /* Sériové čísla sa vrátia tam, kde boli pred dokladom.
               Nič sa nemaže – história kusa musí zostať čitateľná. */
            Serials::revertDocument($documentId);

            $stornoNote = "\n[STORNO " . date('d.m.Y H:i') . '] ' . $reason;
            DB::q(
                "UPDATE documents SET status = 'CANCELLED', cancelled_by = :u, cancelled_at = NOW(),
                        note = CONCAT(COALESCE(note,''), :r), updated_at = NOW()
                 WHERE id = :id",
                ['u' => $userId, 'r' => $stornoNote, 'id' => $documentId]
            );

            /* Všetko, čo zo storna vyplýva, patrí do tej istej transakcie.
               Kedysi to bežalo za commitom: keď niečo z toho spadlo,
               doklad bol stornovaný, ale rezervácie a objednávky zostali
               v stave, ktorý mu už nezodpovedal. */
            self::releaseDocument($documentId);
            if (!empty($doc['order_id'])) {
                Orders::refreshFulfillment((int)$doc['order_id']);
            }
            if (!empty($doc['sales_order_id'])) {
                /* Storno vracia tovar na sklad – objednávka sa tým znova
                   otvára a tovar si odloží späť. */
                SalesOrders::refresh((int)$doc['sales_order_id']);
                SalesOrders::reserve((int)$doc['sales_order_id']);
            }
            DB::commit();
            Audit::log('DOCUMENT', $documentId, 'CANCEL', 'Storno dokladu ' . $doc['number'] . ' – ' . $reason);
            return ['ok' => true, 'message' => 'Doklad ' . $doc['number'] . ' bol stornovaný.'];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /* ------------------------------------------------------------------
     * MULTIPLIKÁCIA DOKLADU
     * Vytvorí N kópií dokladu (nové čísla, stav Rozpracovaný).
     * Voliteľne zmení typ dokladu (napr. z príjemky urobí výdajku)
     * a cieľový sklad.
     * ------------------------------------------------------------------ */
    /**
     * Vytvorí kópiu dokladu ako nový rozpracovaný doklad.
     *
     * Kopíruje sa hlavička aj riadky; nové je číslo, dnešný dátum a stav
     * DRAFT. Väzby na objednávku a na vlnu sa zámerne neprenášajú – nová
     * príjemka nie je dodávkou k tej istej objednávke a kópia výdajky by
     * inak objednávke nasčítala, čo ešte neodišlo.
     *
     * @return array{ok:bool,message:string,doc_id?:int}
     */
    public static function copyDocument(int $documentId, int $userId, bool $copyPrices = true): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = :d', ['d' => $documentId]);
        if (!$doc) {
            return ['ok' => false, 'message' => 'Doklad neexistuje.'];
        }
        $items = DB::all('SELECT * FROM document_items WHERE document_id = :d ORDER BY line_no, id',
                         ['d' => $documentId]);
        if (!$items) {
            return ['ok' => false, 'message' => 'Doklad nemá položky, kopírovať nie je čo.'];
        }

        $cid  = (int)$doc['company_id'];
        $type = (string)$doc['doc_type'];

        DB::begin();
        try {
            $series = Numbering::defaultSeriesId($cid, $type);
            $number = Numbering::nextDocumentNumber($cid, $series);
            $newId  = DB::insert('documents', [
                'company_id'          => $cid,
                'doc_type'            => $type,
                'series_id'           => $series,
                'number'              => $number,
                'doc_date'            => date('Y-m-d'),
                'warehouse_id'        => (int)$doc['warehouse_id'],
                'target_warehouse_id' => $doc['target_warehouse_id'] ?: null,
                'partner_id'          => $doc['partner_id'] ?: null,
                'currency_id'         => $doc['currency_id'] ?: null,
                'exchange_rate'       => (float)($doc['exchange_rate'] ?: 1),
                'status'              => 'DRAFT',
                'reference'           => (string)$doc['reference'],
                'note'                => trim('Kópia dokladu ' . $doc['number']
                                        . ((string)$doc['note'] !== '' ? "\n" . $doc['note'] : '')),
                'created_by'          => $userId,
            ]);

            $line = 1;
            foreach ($items as $it) {
                DB::insert('document_items', [
                    'document_id'        => $newId,
                    'line_no'            => $line++,
                    'product_id'         => (int)$it['product_id'],
                    'location_id'        => (int)$it['location_id'],
                    'target_location_id' => $it['target_location_id'] ?? null,
                    'batch_no'           => (string)$it['batch_no'],
                    'expiry_date'        => $it['expiry_date'] ?? null,
                    'quantity'           => (float)$it['quantity'],
                    'unit_id'            => (int)$it['unit_id'] ?: Units::baseFor((int)$it['product_id']),
                    'unit_factor'        => (float)($it['unit_factor'] ?: 1),
                    'unit_price'         => $copyPrices ? (float)$it['unit_price'] : 0,
                    'discount_pct'       => $copyPrices ? (float)($it['discount_pct'] ?? 0) : 0,
                    'vat_rate'           => (float)$it['vat_rate'],
                    'line_total'         => $copyPrices ? (float)$it['line_total'] : 0,
                    'note'               => (string)$it['note'],
                ]);
            }
            self::recalcDocument($newId);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Kópiu sa nepodarilo vytvoriť: ' . $e->getMessage()];
        }

        Audit::log('DOCUMENT', $newId, 'COPY',
                   'Kópia dokladu ' . $doc['number'] . ' ako ' . $number, $cid);
        return ['ok' => true, 'doc_id' => $newId,
                'message' => 'Vytvorená kópia <b>' . h($number) . '</b> s ' . count($items)
                           . ' položkami. Skontrolujte ju a zrealizujte.'];
    }

    public static function multiplyDocument(
        int $documentId,
        int $userId,
        int $copies = 1,
        ?string $newDocType = null,
        ?int $newWarehouseId = null,
        ?string $newDate = null,
        bool $copyPrices = true
    ): array {
        $copies = max(1, min(50, $copies));
        DB::begin();
        try {
            $doc = DB::one('SELECT * FROM documents WHERE id = :id', ['id' => $documentId]);
            if (!$doc) {
                throw new RuntimeException('Zdrojový doklad neexistuje.');
            }
            $items = DB::all('SELECT * FROM document_items WHERE document_id = :d ORDER BY line_no, id', ['d' => $documentId]);
            if (!$items) {
                throw new RuntimeException('Zdrojový doklad nemá položky.');
            }

            $docType   = $newDocType ?: (string)$doc['doc_type'];
            $companyId = (int)$doc['company_id'];
            $whId      = $newWarehouseId ?: (int)$doc['warehouse_id'];
            $date      = $newDate ? valid_date($newDate) : date('Y-m-d');
            if ($date === null) {
                throw new RuntimeException('Neplatný dátum nových dokladov.');
            }
            if (!in_array($docType, array_keys(doc_types()), true)) {
                throw new RuntimeException('Neznámy typ dokladu.');
            }
            /* Cieľový sklad musí patriť tej istej firme a používateľ naň
               musí mať prístup – inak by sa doklad dal založiť kamkoľvek. */
            if ((int)DB::val('SELECT COUNT(*) FROM warehouses WHERE id = :w AND company_id = :c AND is_active = 1',
                             ['w' => $whId, 'c' => $companyId], 0) === 0
                || !Auth::canWarehouse($whId)) {
                throw new RuntimeException('Na zvolený sklad nemáte prístup.');
            }
            /* Lokácie patria pôvodnému skladu – na inom sklade by ukazovali
               na cudzie regály. Pri zmene skladu sa preto vynulujú a doplnia
               sa na novom doklade (Doplniť lokácie alebo terminál). */
            $keepLoc   = $whId === (int)$doc['warehouse_id'];
            $targetWh  = $docType === 'PP' ? ($doc['target_warehouse_id'] ? (int)$doc['target_warehouse_id'] : null) : null;
            if ($targetWh !== null && $targetWh === $whId) {
                throw new RuntimeException('Prevodka nemôže ísť na ten istý sklad.');
            }
            $seriesId  = Numbering::defaultSeriesId($companyId, $docType);

            $created = [];
            for ($i = 0; $i < $copies; $i++) {
                $number = Numbering::nextDocumentNumber($companyId, $seriesId);
                $newId  = DB::insert('documents', [
                    'company_id'          => $companyId,
                    'doc_type'            => $docType,
                    'series_id'           => $seriesId,
                    'number'              => $number,
                    'doc_date'            => $date,
                    'warehouse_id'        => $whId,
                    'target_warehouse_id' => $targetWh,
                    'partner_id'          => $doc['partner_id'],
                    'status'              => 'DRAFT',
                    'external_number'     => $doc['external_number'],
                    'reference'           => 'Multiplikácia ' . $doc['number'],
                    'note'                => $doc['note'],
                    'source_document_id'  => $documentId,
                    'created_by'          => $userId,
                ]);

                foreach ($items as $it) {
                    $price = $copyPrices ? (float)$it['unit_price'] : 0.0;
                    DB::insert('document_items', [
                        'document_id' => $newId,
                        'line_no'     => (int)$it['line_no'],
                        'product_id'  => (int)$it['product_id'],
                        'location_id' => $keepLoc ? (int)$it['location_id'] : 0,
                        'target_location_id' => $docType === 'PP' ? (int)$it['target_location_id'] : 0,
                        'batch_no'    => (string)$it['batch_no'],
                        'expiry_date' => $it['expiry_date'],
                        /* Sériové číslo je jedinečný kus – kópia ho mať nemôže. */
                        'serial_no'   => '',
                        'quantity'    => (float)$it['quantity'],
                        'unit_id'     => (int)$it['unit_id'],
                        'unit_price'  => $price,
                        'vat_rate'    => (float)$it['vat_rate'],
                        'line_total'  => round((float)$it['quantity'] * $price, 2),
                        'note'        => (string)$it['note'],
                    ]);
                }
                self::recalcDocument($newId);
                $created[] = ['id' => $newId, 'number' => $number];
                Audit::log('DOCUMENT', $newId, 'MULTIPLY', 'Multiplikácia z dokladu ' . $doc['number'] . ' → ' . $number);
            }

            DB::commit();
            return ['ok' => true, 'created' => $created,
                    'message' => 'Vytvorených dokladov: ' . count($created) . ' (' . implode(', ', array_column($created, 'number')) . ')'];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => $e->getMessage(), 'created' => []];
        }
    }

    /* ------------------------------------------------------------------
     * Dostupné množstvo tovaru na sklade
     * ------------------------------------------------------------------ */
    public static function available(int $companyId, int $warehouseId, int $productId, int $locationId = 0, string $batch = ''): float
    {
        /* Blokované kusy (karanténa, poškodené) sú fyzicky na sklade, ale
           vydať sa nesmú – do voľnej zásoby teda nepatria. */
        return (float)DB::val(
            'SELECT COALESCE(SUM(quantity - reserved_quantity - blocked_quantity),0) FROM stock_items
             WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
               AND (:l = 0 OR location_id = :l2) AND (:b = \'\' OR batch_no = :b2)',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId,
             'l' => $locationId, 'l2' => $locationId, 'b' => $batch, 'b2' => $batch],
            0.0
        );
    }

    public static function totalOnHand(int $companyId, int $productId): float
    {
        return (float)DB::val(
            'SELECT COALESCE(SUM(quantity),0) FROM stock_items WHERE company_id = :c AND product_id = :p',
            ['c' => $companyId, 'p' => $productId],
            0.0
        );
    }
}
