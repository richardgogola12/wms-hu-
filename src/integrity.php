<?php
declare(strict_types=1);

/**
 * Kontrola integrity skladových dát.
 *
 * Prepočíta stav zásob z histórie pohybov a porovná ho s tým, čo je
 * evidované na skladových kartách. Ak sa niekedy nedokončí transakcia
 * alebo sa objaví chyba v logike, sklad sa ticho rozíde s pohybmi –
 * bez takejto kontroly by sa to zistilo až pri inventúre.
 *
 * Používa sa z webu (Správa → Kontrola integrity) aj z príkazového riadka
 * (tools/check_integrity.php), preto je logika v triede.
 */
final class Integrity
{
    /**
     * Spustí všetky kontroly pre jednu spoločnosť.
     *
     * @return array{checks: array<int,array>, problems: int}
     */
    public static function run(int $companyId): array
    {
        $checks = [
            self::stockVsMovements($companyId),
            self::documentTotals($companyId),
            self::negativeStock($companyId),
            self::reservations($companyId),
            self::layers($companyId),
            self::orderFulfillment($companyId),
            self::orphanRows($companyId),
        ];
        $problems = 0;
        foreach ($checks as $c) {
            $problems += count($c['issues']);
        }
        return ['checks' => $checks, 'problems' => $problems];
    }

    /* ==================================================================
     * 1. Stav zásob vs. história pohybov
     * ================================================================== */
    private static function stockVsMovements(int $companyId): array
    {
        $rows = DB::all(
            "SELECT si.id, si.warehouse_id, si.product_id, si.location_id, si.batch_no,
                    si.quantity AS card_qty,
                    COALESCE((
                        SELECT SUM(CASE WHEN m.movement_type = 'IN' THEN m.quantity ELSE -m.quantity END)
                        FROM stock_movements m
                        WHERE m.company_id = si.company_id AND m.warehouse_id = si.warehouse_id
                          AND m.product_id = si.product_id AND m.location_id = si.location_id
                          AND m.batch_no = si.batch_no
                    ),0) AS mov_qty,
                    p.code AS product_code, p.name AS product_name,
                    w.code AS wh_code, l.code AS loc_code
             FROM stock_items si
             JOIN products p ON p.id = si.product_id
             JOIN warehouses w ON w.id = si.warehouse_id
             LEFT JOIN locations l ON l.id = si.location_id
             WHERE si.company_id = :c",
            ['c' => $companyId]
        );

        $issues = [];
        foreach ($rows as $r) {
            $diff = round((float)$r['card_qty'] - (float)$r['mov_qty'], 3);
            if (abs($diff) > 0.0005) {
                $issues[] = [
                    'id'    => (int)$r['id'],
                    'what'  => $r['product_code'] . ' · ' . $r['wh_code']
                               . ($r['loc_code'] ? ' · ' . $r['loc_code'] : '')
                               . ($r['batch_no'] ? ' · šarža ' . $r['batch_no'] : ''),
                    'detail' => 'karta ' . fmt_qty($r['card_qty']) . ', z pohybov '
                                . fmt_qty($r['mov_qty']) . ' → rozdiel ' . fmt_qty($diff),
                    'fix'   => ['stock_item' => (int)$r['id'], 'qty' => (float)$r['mov_qty']],
                ];
            }
        }
        return [
            'title' => 'Stav zásob vs. história pohybov',
            'desc'  => 'Množstvo na skladovej karte musí zodpovedať súčtu všetkých pohybov.',
            'count' => count($rows),
            'issues' => $issues,
            'fixable' => true,
        ];
    }

    /* ==================================================================
     * 1b. Nákladové vrstvy vs. skladová karta
     * ================================================================== */
    private static function layers(int $companyId): array
    {
        /* Pri FIFO je hodnota zásoby v `stock_layers`, nie na karte. Keď
           sa tieto dve rozídu, ocenenie v prehľadoch prestane sedieť a
           doteraz to nič nekontrolovalo – rozdiel sa dal vyrobiť bez
           akejkoľvek stopy (napr. výdajom, ktorý vrstvy nepokryli). */
        $rows = DB::all(
            "SELECT si.warehouse_id, si.product_id, si.batch_no,
                    SUM(si.quantity) AS karta,
                    p.code AS product_code, w.code AS wh_code,
                    COALESCE((SELECT SUM(sl.quantity) FROM stock_layers sl
                               WHERE sl.company_id   = si.company_id
                                 AND sl.warehouse_id = si.warehouse_id
                                 AND sl.product_id   = si.product_id
                                 AND sl.batch_no     = si.batch_no
                                 AND sl.is_closed = 0),0) AS vrstvy
               FROM stock_items si
               JOIN products p   ON p.id = si.product_id
               JOIN warehouses w ON w.id = si.warehouse_id
              WHERE si.company_id = :c
              GROUP BY si.company_id, si.warehouse_id, si.product_id, si.batch_no,
                       p.code, w.code
             HAVING ABS(karta - vrstvy) > 0.0005",
            ['c' => $companyId]
        );
        $issues = [];
        foreach ($rows as $r) {
            $issues[] = [
                'id'   => 0,
                'what' => $r['product_code'] . ' · ' . $r['wh_code']
                          . ((string)$r['batch_no'] !== '' ? ' · šarža ' . $r['batch_no'] : ''),
                'detail' => 'na karte ' . fmt_qty($r['karta'])
                            . ', vo vrstvách ' . fmt_qty($r['vrstvy']),
            ];
        }
        return [
            'title' => 'Nákladové vrstvy vs. skladová karta',
            'desc'  => 'Súčet otvorených vrstiev musí zodpovedať množstvu na karte. '
                     . 'Z vrstiev sa počíta hodnota zásoby pri metóde FIFO.',
            'count' => count($rows),
            'issues' => $issues,
            /* Opraviť sa to automaticky nedá: nedá sa uhádnuť, za akú
               cenu chýbajúce kusy prišli. Rozdiel treba doriešiť
               príjemkou alebo inventúrou. */
            'fixable' => false,
        ];
    }

    /* ==================================================================
     * 2. Súčty v hlavičkách dokladov
     * ================================================================== */
    private static function documentTotals(int $companyId): array
    {
        $rows = DB::all(
            'SELECT d.id, d.number, d.item_count, d.total_quantity, d.total_value,
                    COUNT(di.id) AS real_count,
                    COALESCE(SUM(di.quantity),0) AS real_qty,
                    COALESCE(SUM(di.line_total),0) AS real_val
             FROM documents d
             LEFT JOIN document_items di ON di.document_id = d.id
             WHERE d.company_id = :c
             GROUP BY d.id, d.number, d.item_count, d.total_quantity, d.total_value',
            ['c' => $companyId]
        );
        $issues = [];
        foreach ($rows as $r) {
            $bad = (int)$r['item_count'] !== (int)$r['real_count']
                || abs((float)$r['total_quantity'] - (float)$r['real_qty']) > 0.0005
                || abs((float)$r['total_value'] - (float)$r['real_val']) > 0.005;
            if ($bad) {
                $issues[] = [
                    'id'   => (int)$r['id'],
                    'what' => (string)$r['number'],
                    'detail' => 'hlavička: ' . (int)$r['item_count'] . ' pol. / ' . fmt_qty($r['total_quantity'])
                                . ' / ' . fmt_money($r['total_value']) . ' · položky: ' . (int)$r['real_count']
                                . ' pol. / ' . fmt_qty($r['real_qty']) . ' / ' . fmt_money($r['real_val']),
                    'fix'  => ['document' => (int)$r['id']],
                ];
            }
        }
        return [
            'title' => 'Súčty v hlavičkách dokladov',
            'desc'  => 'Počet položiek, množstvo a hodnota v hlavičke musia sedieť s riadkami.',
            'count' => count($rows),
            'issues' => $issues,
            'fixable' => true,
        ];
    }

    /* ==================================================================
     * 3. Záporné zásoby
     * ================================================================== */
    private static function negativeStock(int $companyId): array
    {
        $rows = DB::all(
            'SELECT si.id, si.quantity, p.code AS product_code, w.code AS wh_code, l.code AS loc_code,
                    p.allow_negative
             FROM stock_items si
             JOIN products p ON p.id = si.product_id
             JOIN warehouses w ON w.id = si.warehouse_id
             LEFT JOIN locations l ON l.id = si.location_id
             WHERE si.company_id = :c AND si.quantity < -0.0005',
            ['c' => $companyId]
        );
        $issues = [];
        foreach ($rows as $r) {
            $issues[] = [
                'id'   => (int)$r['id'],
                'what' => $r['product_code'] . ' · ' . $r['wh_code'] . ($r['loc_code'] ? ' · ' . $r['loc_code'] : ''),
                'detail' => 'záporný stav ' . fmt_qty($r['quantity'])
                          . ((int)($r['allow_negative'] ?? 0) === 1 ? ' (karta výdaj do mínusu povoľuje – vyrovná príjem alebo inventúra)' : ' – karta mínus nepovoľuje'),
                'fix'  => null,
            ];
        }
        return [
            'title' => 'Záporné zásoby',
            'desc'  => 'Záporná zásoba vzniká len pri karte s povoleným výdajom do mínusu (právo stock.negative). '
                     . 'Pri ostatných kartách ide o zásah mimo aplikácie.',
            'count' => count($rows),
            'issues' => $issues,
            'fixable' => false,
        ];
    }

    /* ==================================================================
     * 4. Rezervácie
     * ================================================================== */
    private static function reservations(int $companyId): array
    {
        /* Odložené množstvo musí zodpovedať tomu, čo si odložili
           potvrdené doklady A potvrdené objednávky odberateľov – obe
           píšu do toho istého stĺpca `stock_items.reserved_quantity`.
           Kedysi sa počítali len doklady, takže každá objednávka bola
           hlásená ako chyba a „oprava" jej rezerváciu zmazala; tovar sa
           stal voľným a predal sa inému zákazníkovi.

           Porovnáva sa po skupinách (sklad, tovar, šarža), nie po
           riadkoch zásoby: rezervácia sa rozdeľuje medzi riadky podľa
           toho, kde je voľné miesto, takže na jednotlivom riadku nemá
           „správna hodnota" zmysel. */
        $rows = DB::all(
            "SELECT si.warehouse_id, si.product_id, si.batch_no,
                    SUM(si.reserved_quantity) AS reserved,
                    p.code AS product_code, w.code AS wh_code
               FROM stock_items si
               JOIN products p   ON p.id = si.product_id
               JOIN warehouses w ON w.id = si.warehouse_id
              WHERE si.company_id = :c
              GROUP BY si.warehouse_id, si.product_id, si.batch_no, p.code, w.code",
            ['c' => $companyId]
        );

        /* Čo si odložili doklady */
        $docRes = [];
        foreach (DB::all(
            "SELECT d.warehouse_id, di.product_id, di.batch_no,
                    SUM(di.reserved_quantity) AS q
               FROM document_items di
               JOIN documents d ON d.id = di.document_id
              WHERE d.company_id = :c AND d.is_reserved = 1
              GROUP BY d.warehouse_id, di.product_id, di.batch_no",
            ['c' => $companyId]
        ) as $r) {
            $docRes[$r['warehouse_id'] . '|' . $r['product_id'] . '|' . $r['batch_no']]
                = (float)$r['q'];
        }

        /* Čo si odložili objednávky odberateľov. Tie lokáciu ani šaržu
           neriešia, preto padnú do skupiny s prázdnou šaržou. */
        $ordRes = [];
        foreach (DB::all(
            "SELECT o.warehouse_id, oi.product_id, SUM(oi.reserved_quantity) AS q
               FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
              WHERE o.company_id = :c AND o.order_type = 'SALES'
                AND o.status IN ('CONFIRMED','PARTIAL')
              GROUP BY o.warehouse_id, oi.product_id",
            ['c' => $companyId]
        ) as $r) {
            $ordRes[$r['warehouse_id'] . '|' . $r['product_id']] = (float)$r['q'];
        }

        $issues = [];
        foreach ($rows as $r) {
            $key   = $r['warehouse_id'] . '|' . $r['product_id'] . '|' . $r['batch_no'];
            $okey  = $r['warehouse_id'] . '|' . $r['product_id'];
            $should = ($docRes[$key] ?? 0.0)
                    + ((string)$r['batch_no'] === '' ? ($ordRes[$okey] ?? 0.0) : 0.0);
            $diff = round((float)$r['reserved'] - $should, 3);
            if (abs($diff) > 0.0005) {
                $issues[] = [
                    'id'   => 0,
                    'what' => $r['product_code'] . ' · ' . $r['wh_code']
                              . ((string)$r['batch_no'] !== '' ? ' · šarža ' . $r['batch_no'] : ''),
                    'detail' => 'odložené ' . fmt_qty($r['reserved'])
                                . ', podľa dokladov a objednávok ' . fmt_qty($should),
                    'fix'  => ['reserved_group' => [
                        'wh' => (int)$r['warehouse_id'], 'product' => (int)$r['product_id'],
                        'batch' => (string)$r['batch_no'], 'company' => $companyId,
                    ], 'qty' => $should],
                ];
            }
        }
        return [
            'title' => 'Rezervácie zásob',
            'desc'  => 'Rezervované množstvo musí zodpovedať potvrdeným výdajkám a prevodkám.',
            'count' => count($rows),
            'issues' => $issues,
            'fixable' => true,
        ];
    }

    /* ==================================================================
     * 5. Plnenie objednávok
     * ================================================================== */
    private static function orderFulfillment(int $companyId): array
    {
        $orders = DB::all(
            "SELECT o.id, o.number FROM orders o
             WHERE o.company_id = :c AND o.order_type = 'PURCHASE'
               AND o.status IN ('SENT','PARTIAL','COMPLETED')",
            ['c' => $companyId]
        );
        $issues = [];
        foreach ($orders as $o) {
            $sum = DB::one(
                "SELECT COALESCE(SUM(oi.received_quantity),0) AS evid,
                        COALESCE((SELECT SUM(di.quantity) FROM document_items di
                                  JOIN documents d ON d.id = di.document_id
                                  WHERE d.order_id = :o2 AND d.status = 'POSTED'),0) AS real_qty
                 FROM order_items oi WHERE oi.order_id = :o",
                ['o' => (int)$o['id'], 'o2' => (int)$o['id']]
            ) ?: ['evid' => 0, 'real_qty' => 0];

            /* Prijať sa môže aj viac, než bolo objednané – evidované dodané sa stropí
               objednaným množstvom, takže vyššie „real_qty" chybou nie je.
               Chybou je len opak: evidujeme viac, než reálne prišlo. */
            $evid = (float)$sum['evid'];
            $real = (float)$sum['real_qty'];
            $ordered = (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM order_items WHERE order_id = :o',
                                      ['o' => (int)$o['id']], 0.0);
            $expected = min($real, $ordered);
            if (abs($evid - $expected) > 0.0005) {
                $issues[] = [
                    'id'   => (int)$o['id'],
                    'what' => (string)$o['number'],
                    'detail' => 'evidované dodané ' . fmt_qty($evid) . ', malo by byť '
                                . fmt_qty($expected) . ' (z príjemok ' . fmt_qty($real)
                                . ', objednané ' . fmt_qty($ordered) . ')',
                    'fix'  => ['order' => (int)$o['id']],
                ];
            }
        }
        return [
            'title' => 'Plnenie objednávok',
            'desc'  => 'Dodané množstvá na objednávke musia zodpovedať zrealizovaným príjemkám.',
            'count' => count($orders),
            'issues' => $issues,
            'fixable' => true,
        ];
    }

    /* ==================================================================
     * 6. Osirené záznamy
     * ================================================================== */
    private static function orphanRows(int $companyId): array
    {
        $issues = [];

        $n = (int)DB::val(
            'SELECT COUNT(*) FROM document_items di
             LEFT JOIN documents d ON d.id = di.document_id
             WHERE d.id IS NULL', [], 0);
        if ($n > 0) {
            $issues[] = ['id' => 0, 'what' => 'document_items',
                         'detail' => $n . ' riadkov bez existujúceho dokladu', 'fix' => null];
        }

        $n = (int)DB::val(
            'SELECT COUNT(*) FROM stock_items si
             LEFT JOIN products p ON p.id = si.product_id
             WHERE si.company_id = :c AND p.id IS NULL', ['c' => $companyId], 0);
        if ($n > 0) {
            $issues[] = ['id' => 0, 'what' => 'stock_items',
                         'detail' => $n . ' skladových kariet bez tovaru', 'fix' => null];
        }

        $n = (int)DB::val(
            "SELECT COUNT(*) FROM documents d
             WHERE d.company_id = :c AND d.status = 'POSTED'
               AND NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.document_id = d.id)",
            ['c' => $companyId], 0);
        if ($n > 0) {
            $issues[] = ['id' => 0, 'what' => 'documents',
                         'detail' => $n . ' zrealizovaných dokladov bez jediného pohybu', 'fix' => null];
        }

        return [
            'title' => 'Osirené a nekonzistentné záznamy',
            'desc'  => 'Riadky bez nadradeného záznamu alebo doklady bez pohybov.',
            'count' => 3,
            'issues' => $issues,
            'fixable' => false,
        ];
    }

    /* ==================================================================
     * Oprava nájdených rozdielov
     * ================================================================== */
    public static function repair(int $companyId): array
    {
        $fixed = 0;
        DB::begin();
        try {
            /* Merať sa musí až vnútri transakcie. Kedysi sa `run()`
               volalo pred ňou a medzitým stihol skladník zrealizovať
               výdajku – oprava potom zapísala absolútnu hodnotu zistenú
               pred tým výdajom a nekonzistenciu práve vyrobila. */
            $res = self::run($companyId);
            foreach ($res['checks'] as $check) {
                if (empty($check['fixable'])) {
                    continue;
                }
                foreach ($check['issues'] as $iss) {
                    $fix = $iss['fix'] ?? null;
                    if (!$fix) {
                        continue;
                    }
                    if (isset($fix['stock_item'])) {
                        DB::q('UPDATE stock_items SET quantity = :q WHERE id = :i',
                              ['q' => round((float)$fix['qty'], 3), 'i' => (int)$fix['stock_item']]);
                        $fixed++;
                    } elseif (isset($fix['reserved_group'])) {
                        self::fixReservedGroup($fix['reserved_group'], (float)$fix['qty']);
                        $fixed++;
                    } elseif (isset($fix['document'])) {
                        Stock::recalcDocument((int)$fix['document']);
                        $fixed++;
                    } elseif (isset($fix['order'])) {
                        Orders::refreshFulfillment((int)$fix['order']);
                        $fixed++;
                    }
                }
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'fixed' => 0, 'message' => $e->getMessage()];
        }
        Audit::log('SYSTEM', 0, 'INTEGRITY_FIX', 'Oprava integrity: ' . $fixed . ' záznamov', $companyId);
        return ['ok' => true, 'fixed' => $fixed, 'message' => 'Opravených záznamov: ' . $fixed];
    }

    /**
     * Zrovná odložené množstvo v skupine (sklad, tovar, šarža) na cieľ.
     *
     * Rezervácia je rozložená medzi riadky zásoby, preto sa nedá zapísať
     * jedno absolútne číslo. Prebytok sa uberá od riadkov, ktoré niečo
     * držia; nedostatok sa dopĺňa tam, kde je voľné miesto.
     *
     * @param array{company:int,wh:int,product:int,batch:string} $g
     */
    private static function fixReservedGroup(array $g, float $target): void
    {
        $rows = DB::all(
            'SELECT id, quantity, reserved_quantity, blocked_quantity
               FROM stock_items
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND batch_no = :b
              ORDER BY id
              FOR UPDATE',
            ['c' => $g['company'], 'w' => $g['wh'], 'p' => $g['product'], 'b' => $g['batch']]
        );
        $now = 0.0;
        foreach ($rows as $r) {
            $now += (float)$r['reserved_quantity'];
        }
        $diff = round($target - $now, 3);

        if ($diff < 0) {                      // odložené je viac, než má byť
            $left = -$diff;
            foreach ($rows as $r) {
                if ($left <= 0.0000001) {
                    break;
                }
                $give = min($left, (float)$r['reserved_quantity']);
                if ($give <= 0) {
                    continue;
                }
                DB::q('UPDATE stock_items SET reserved_quantity = reserved_quantity - :q
                        WHERE id = :i', ['q' => round($give, 3), 'i' => (int)$r['id']]);
                $left -= $give;
            }
            return;
        }

        $left = $diff;                        // odložené je menej, než má byť
        foreach ($rows as $r) {
            if ($left <= 0.0000001) {
                break;
            }
            $free = (float)$r['quantity'] - (float)$r['reserved_quantity']
                  - (float)$r['blocked_quantity'];
            $take = min($left, $free);
            if ($take <= 0) {
                continue;
            }
            DB::q('UPDATE stock_items SET reserved_quantity = reserved_quantity + :q
                    WHERE id = :i', ['q' => round($take, 3), 'i' => (int)$r['id']]);
            $left -= $take;
        }
    }
}
