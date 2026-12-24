<?php
declare(strict_types=1);

/**
 * Odberateľské objednávky.
 *
 * Opak objednávky u dodávateľa: tu si tovar pýta zákazník. Objednávka
 * prejde troma stavmi, ktoré majú jasný význam v sklade:
 *
 *   DRAFT      rozpracovaná, sklad sa jej zatiaľ netýka
 *   CONFIRMED  potvrdená – systém odloží tovar bokom (rezervácia), aby
 *              ho medzitým nevydal niekto iný
 *   PARTIAL    časť už odišla
 *   COMPLETED  odišlo všetko
 *   CANCELLED  zrušená, rezervácie sa vrátili
 *
 * Rezervácia sa nedrží v samostatnej tabuľke, ale v `stock_items`
 * v stĺpci `reserved_quantity` – rovnako ako pri potvrdených výdajkách.
 * Sklad tak má jedno jediné miesto, kde je vidieť, čo je voľné.
 *
 * Výdajka sa z objednávky vytvorí jedným krokom, predvyplnená tým, čo
 * ešte neodišlo a čo je naozaj na sklade.
 */
final class SalesOrders
{
    /** Ďalšie číslo v tvare OBO2026-0001 */
    public static function nextNumber(int $companyId): string
    {
        $prefix = 'OBO' . date('Y') . '-';
        $last   = DB::val(
            "SELECT number FROM orders
              WHERE company_id = :cid AND order_type = 'SALES' AND number LIKE :p
              ORDER BY number DESC LIMIT 1",
            ['cid' => $companyId, 'p' => $prefix . '%']
        );
        $n = $last ? ((int)substr((string)$last, strlen($prefix)) + 1) : 1;
        return $prefix . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
    }

    /** Rozpracovaná (nezrealizovaná) výdajka k objednávke, ak je. */
    public static function openIssue(int $orderId): ?array
    {
        return DB::one(
            "SELECT id, number FROM documents
              WHERE sales_order_id = :o AND status IN ('DRAFT','CONFIRMED') LIMIT 1",
            ['o' => $orderId]
        );
    }

    /** Hlavička objednávky aj s partnerom a skladom. */
    public static function get(int $orderId, ?int $companyId = null): ?array
    {
        /* Objednávka sa vždy hľadá v rámci firmy – bez toho by sa dala
           podvrhnutým číslom otvoriť (a prepísať) objednávka inej firmy. */
        $companyId = $companyId ?? Auth::companyId();
        $row = DB::one(
            "SELECT o.*, p.name AS partner_name, p.code AS partner_code,
                    w.name AS warehouse_name, w.code AS warehouse_code,
                    c.code AS currency_code
               FROM orders o
               LEFT JOIN partners   p ON p.id = o.partner_id
               LEFT JOIN warehouses w ON w.id = o.warehouse_id
               LEFT JOIN currencies c ON c.id = o.currency_id
              WHERE o.id = :o AND o.order_type = 'SALES'",
            ['o' => $orderId]
        );
        if (!$row || ($companyId > 0 && (int)$row['company_id'] !== $companyId)) {
            return null;
        }
        return $row;
    }

    /** Riadky objednávky aj s tým, čo je na sklade voľné. */
    public static function items(int $orderId, int $warehouseId = 0): array
    {
        $rows = DB::all(
            'SELECT oi.*, p.code AS product_code, p.name AS product_name,
                    p.unit_id AS base_unit_id, u.code AS unit_code
               FROM order_items oi
               JOIN products p ON p.id = oi.product_id
               LEFT JOIN units u ON u.id = COALESCE(oi.unit_id, p.unit_id)
              WHERE oi.order_id = :o
              ORDER BY oi.line_no, oi.id',
            ['o' => $orderId]
        );
        if ($warehouseId <= 0) {
            return $rows;
        }
        /* Spoločnosť sa berie z objednávky, nie z prihlásenia – inak by
           dávkové spracovanie (cron, test, import) bez prihláseného
           používateľa dostalo nulu a zásoba by vyšla prázdna. */
        $coId = (int)DB::val('SELECT company_id FROM orders WHERE id = :o',
                             ['o' => $orderId], 0) ?: Auth::companyId();
        foreach ($rows as &$r) {
            $r['on_hand'] = Stock::available(
                $coId, $warehouseId, (int)$r['product_id']
            ) + (float)$r['reserved_quantity'];
        }
        return $rows;
    }

    /** Prepočíta súčty v hlavičke. */
    public static function recalc(int $orderId): void
    {
        $s = DB::one(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(quantity),0) AS qty,
                    COALESCE(SUM(line_total),0) AS val
               FROM order_items WHERE order_id = :o',
            ['o' => $orderId]
        ) ?: ['cnt' => 0, 'qty' => 0, 'val' => 0];

        DB::q('UPDATE orders SET item_count = :c, total_quantity = :q, total_value = :v WHERE id = :o',
              ['c' => (int)$s['cnt'], 'q' => (float)$s['qty'], 'v' => (float)$s['val'], 'o' => $orderId]);
    }

    /* ==================================================================
     * REZERVÁCIA
     * ================================================================== */

    /**
     * Odloží tovar bokom pre túto objednávku.
     *
     * Rezervuje sa len to, čo je naozaj voľné – keď tovar nie je,
     * objednávka sa potvrdí aj tak a chýbajúce množstvo sa vypíše.
     * Odmietnuť potvrdenie by nepomohlo: zákazník si objednal a sklad
     * má vidieť, že mu to dlhuje.
     *
     * @return array{reserved:float,missing:array<int,array{product:string,missing:float}>}
     */
    public static function reserve(int $orderId): array
    {
        $o = self::get($orderId);
        if (!$o) {
            throw new RuntimeException('Objednávka neexistuje.');
        }
        $cid = (int)$o['company_id'];
        $wh  = (int)$o['warehouse_id'];

        $done    = 0.0;
        $missing = [];

        foreach (self::items($orderId) as $it) {
            $need = round((float)$it['quantity'] * (float)($it['unit_factor'] ?: 1)
                        - (float)$it['delivered_quantity']
                        - (float)$it['reserved_quantity'], 3);
            if ($need <= 0.0000001) {
                continue;
            }
            $got = self::reserveProduct($cid, $wh, (int)$it['product_id'], $need);
            if ($got > 0) {
                DB::q('UPDATE order_items SET reserved_quantity = reserved_quantity + :q WHERE id = :i',
                      ['q' => round($got, 3), 'i' => (int)$it['id']]);
                $done += $got;
            }
            if ($got + 0.0000001 < $need) {
                $missing[] = [
                    'product' => (string)$it['product_code'] . ' – ' . (string)$it['product_name'],
                    'missing' => round($need - $got, 3),
                ];
            }
        }
        return ['reserved' => round($done, 3), 'missing' => $missing];
    }

    /**
     * Odloží množstvo jednej karty. Berie od lokácie, kde je najviac
     * voľného – nech sa vychystáva z jedného miesta a nie po omrvinkách.
     *
     * @return float koľko sa skutočne podarilo odložiť
     */
    private static function reserveProduct(int $cid, int $wh, int $productId, float $need): float
    {
        $rows = DB::all(
            /* Zablokovaný tovar (karanténa, poškodené) sa zákazníkovi
               neodkladá – nedá sa vydať, takže by rezervácia len klamala. */
            'SELECT id, quantity, reserved_quantity, blocked_quantity FROM stock_items
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND quantity > reserved_quantity + blocked_quantity
              ORDER BY (quantity - reserved_quantity - blocked_quantity) DESC, id
              FOR UPDATE',
            ['c' => $cid, 'w' => $wh, 'p' => $productId]
        );

        $left = $need;
        foreach ($rows as $r) {
            if ($left <= 0.0000001) {
                break;
            }
            $free = (float)$r['quantity'] - (float)$r['reserved_quantity'] - (float)$r['blocked_quantity'];
            $take = min($left, $free);
            if ($take <= 0) {
                continue;
            }
            DB::q('UPDATE stock_items SET reserved_quantity = reserved_quantity + :q WHERE id = :i',
                  ['q' => round($take, 3), 'i' => (int)$r['id']]);
            $left -= $take;
        }
        return round($need - $left, 3);
    }

    /** Vráti odloženú zásobu späť medzi voľnú. */
    public static function release(int $orderId): void
    {
        $o = self::get($orderId);
        if (!$o) {
            return;
        }
        $cid = (int)$o['company_id'];
        $wh  = (int)$o['warehouse_id'];

        foreach (self::items($orderId) as $it) {
            $qty = (float)$it['reserved_quantity'];
            if ($qty <= 0.0000001) {
                continue;
            }
            self::releaseProduct($cid, $wh, (int)$it['product_id'], $qty);
            DB::q('UPDATE order_items SET reserved_quantity = 0 WHERE id = :i', ['i' => (int)$it['id']]);
        }
    }

    /** Uvoľní množstvo jednej karty; začína tam, kde je rezervované najviac. */
    private static function releaseProduct(int $cid, int $wh, int $productId, float $qty): void
    {
        $rows = DB::all(
            'SELECT id, reserved_quantity FROM stock_items
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND reserved_quantity > 0
              ORDER BY reserved_quantity DESC, id
              FOR UPDATE',
            ['c' => $cid, 'w' => $wh, 'p' => $productId]
        );
        $left = $qty;
        foreach ($rows as $r) {
            if ($left <= 0.0000001) {
                break;
            }
            $take = min($left, (float)$r['reserved_quantity']);
            DB::q('UPDATE stock_items SET reserved_quantity = GREATEST(0, reserved_quantity - :q) WHERE id = :i',
                  ['q' => round($take, 3), 'i' => (int)$r['id']]);
            $left -= $take;
        }
    }

    /* ==================================================================
     * STAVY
     * ================================================================== */

    /** Potvrdí objednávku a odloží tovar. */
    public static function confirm(int $orderId, int $userId): array
    {
        $o = self::get($orderId);
        if (!$o) {
            return ['ok' => false, 'message' => 'Objednávka neexistuje.'];
        }
        if ((string)$o['status'] !== 'DRAFT') {
            return ['ok' => false, 'message' => 'Potvrdiť sa dá len rozpracovaná objednávka.'];
        }
        if ((int)$o['item_count'] === 0) {
            return ['ok' => false, 'message' => 'Objednávka nemá ani jednu položku.'];
        }

        DB::begin();
        try {
            $r = self::reserve($orderId);
            DB::q("UPDATE orders SET status = 'CONFIRMED', confirmed_at = NOW() WHERE id = :o",
                  ['o' => $orderId]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Potvrdenie zlyhalo: ' . $e->getMessage()];
        }

        Audit::log('SALESORDER', $orderId, 'CONFIRM',
                   'Potvrdená objednávka ' . $o['number'], (int)$o['company_id']);

        $msg = 'Objednávka <b>' . h((string)$o['number']) . '</b> je potvrdená a tovar odložený.';
        if ($r['missing']) {
            $list = [];
            foreach (array_slice($r['missing'], 0, 5) as $m) {
                $list[] = h($m['product']) . ' (chýba ' . fmt_qty($m['missing']) . ')';
            }
            $msg .= ' <b>Nie všetko je na sklade:</b> ' . implode(', ', $list)
                  . (count($r['missing']) > 5 ? ' a ďalšie…' : '');
        }
        return ['ok' => true, 'message' => $msg, 'missing' => $r['missing']];
    }

    /** Zruší objednávku a vráti rezervácie. */
    public static function cancel(int $orderId, int $userId, string $reason = ''): array
    {
        $o = self::get($orderId);
        if (!$o) {
            return ['ok' => false, 'message' => 'Objednávka neexistuje.'];
        }
        if ((string)$o['status'] === 'CANCELLED') {
            return ['ok' => false, 'message' => 'Objednávka je už zrušená.'];
        }
        $openDoc = self::openIssue($orderId);
        if ($openDoc) {
            return ['ok' => false, 'message' => 'K objednávke je rozpracovaná výdajka <b>'
                . h((string)$openDoc['number']) . '</b>. Najprv ju stornujte, inak by tovar '
                . 'po jej realizácii odišiel k zrušenej objednávke.'];
        }
        if ((float)$o['total_quantity'] > 0 && self::deliveredQty($orderId) > 0) {
            return ['ok' => false, 'message' =>
                'Z objednávky už časť tovaru odišla – zrušiť sa nedá. '
                . 'Odstráňte nedodané riadky alebo ju nechajte dobehnúť.'];
        }

        DB::begin();
        try {
            self::release($orderId);
            DB::q("UPDATE orders SET status = 'CANCELLED', closed_at = NOW(),
                          note = TRIM(CONCAT(COALESCE(note,''), :r))
                    WHERE id = :o",
                  ['r' => $reason !== '' ? "\nZrušené: " . $reason : '', 'o' => $orderId]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Zrušenie zlyhalo: ' . $e->getMessage()];
        }

        Audit::log('SALESORDER', $orderId, 'CANCEL',
                   'Zrušená objednávka ' . $o['number'] . ($reason !== '' ? ' – ' . $reason : ''),
                   (int)$o['company_id']);
        return ['ok' => true, 'message' => 'Objednávka bola zrušená a odložený tovar sa vrátil medzi voľný.'];
    }

    /** Koľko z objednávky už naozaj odišlo (zrealizované výdajky). */
    public static function deliveredQty(int $orderId): float
    {
        return (float)DB::val(
            "SELECT COALESCE(SUM(di.quantity),0)
               FROM document_items di
               JOIN documents d ON d.id = di.document_id
              WHERE d.sales_order_id = :o AND d.status = 'POSTED' AND d.doc_type = 'VY'",
            ['o' => $orderId],
            0
        );
    }

    /**
     * Prepočíta, koľko z objednávky už odišlo, a podľa toho posunie stav.
     * Volá sa po zrealizovaní aj po stornovaní výdajky.
     */
    public static function refresh(int $orderId): void
    {
        $o = self::get($orderId);
        if (!$o || (string)$o['status'] === 'CANCELLED') {
            return;
        }

        $sent = [];
        foreach (DB::all(
            "SELECT di.product_id, COALESCE(SUM(di.quantity),0) AS qty
               FROM document_items di
               JOIN documents d ON d.id = di.document_id
              WHERE d.sales_order_id = :o AND d.status = 'POSTED' AND d.doc_type = 'VY'
              GROUP BY di.product_id",
            ['o' => $orderId]
        ) as $r) {
            $sent[(int)$r['product_id']] = (float)$r['qty'];
        }

        $all  = true;
        $some = false;
        foreach (self::items($orderId) as $it) {
            $pid  = (int)$it['product_id'];
            $need = (float)$it['quantity'] * (float)($it['unit_factor'] ?: 1);
            $take = min($sent[$pid] ?? 0.0, $need);
            $sent[$pid] = max(0, ($sent[$pid] ?? 0.0) - $take);

            DB::q('UPDATE order_items SET delivered_quantity = :q WHERE id = :i',
                  ['q' => round($take, 3), 'i' => (int)$it['id']]);

            if ($take + 0.0000001 < $need) {
                $all = false;
            }
            if ($take > 0) {
                $some = true;
            }
        }

        /* Keď sa jediná výdajka stornuje, `$all` aj `$some` sú false.
           Kedysi sa vtedy ponechal doterajší stav, takže objednávka
           zostala COMPLETED a novú výdajku už nebolo možné vytvoriť –
           objednávka sa nedala vybaviť vôbec. */
        $status = $all ? 'COMPLETED' : ($some ? 'PARTIAL' : 'CONFIRMED');
        if ($status !== (string)$o['status']) {
            DB::q('UPDATE orders SET status = :s, closed_at = :c WHERE id = :o',
                  ['s' => $status, 'c' => $status === 'COMPLETED' ? date('Y-m-d H:i:s') : null,
                   'o' => $orderId]);
            Audit::log('SALESORDER', $orderId, 'STATUS',
                       'Stav objednávky zmenený na ' . Orders::statusName($status),
                       (int)$o['company_id']);
        }
        /* Dodaný tovar už netreba držať odložený. */
        if ($status === 'COMPLETED') {
            self::release($orderId);
        }
    }

    /* ==================================================================
     * VÝDAJKA Z OBJEDNÁVKY
     * ================================================================== */

    /**
     * Vytvorí výdajku na to, čo ešte neodišlo.
     *
     * Predvyplní len množstvá, ktoré sú naozaj na sklade – výdajka,
     * ktorú by sklad nevedel zrealizovať, nikomu nepomôže. Keď niečo
     * chýba, vypíše sa to a objednávka zostane otvorená.
     *
     * @return array{ok:bool,message:string,doc_id?:int}
     */
    public static function createIssue(int $orderId, int $userId): array
    {
        $o = self::get($orderId);
        if (!$o) {
            return ['ok' => false, 'message' => 'Objednávka neexistuje.'];
        }
        /* Výdajka sa robí len z potvrdenej objednávky – rozpracovaná
           ešte nemá odložený tovar a môže sa meniť. */
        if (!in_array((string)$o['status'], ['CONFIRMED', 'PARTIAL'], true)) {
            return ['ok' => false, 'message' => 'Výdajka sa vytvára len z potvrdenej objednávky (teraz je '
                . mb_strtolower(status_name((string)$o['status'])) . ').'];
        }
        /* Kým čaká rozpracovaná výdajka, druhá sa nezakladá – po realizácii
           oboch by tovar odišiel dvakrát. */
        $openDoc = self::openIssue($orderId);
        if ($openDoc) {
            return ['ok' => false, 'message' => 'K objednávke už čaká výdajka <b>' . h((string)$openDoc['number'])
                . '</b> – dokončite ju, alebo ju stornujte.'];
        }

        $cid = (int)$o['company_id'];
        $wh  = (int)$o['warehouse_id'];

        $lines  = [];
        $short  = [];
        foreach (self::items($orderId) as $it) {
            $need = round((float)$it['quantity'] * (float)($it['unit_factor'] ?: 1)
                        - (float)$it['delivered_quantity'], 3);
            if ($need <= 0.0000001) {
                continue;
            }
            /* Voľné + to, čo drží táto objednávka – vlastná rezervácia
               nesmie brániť vlastnému výdaju. */
            $free = Stock::available($cid, $wh, (int)$it['product_id'])
                  + (float)$it['reserved_quantity'];
            $take = min($need, max(0.0, $free));
            if ($take > 0.0000001) {
                /* Rozpis po lokáciách – bez neho by riadok zostal na
                   lokácii 0 a doklad by sa nedal zrealizovať. */
                $plan = Stock::pickLocations($cid, $wh, (int)$it['product_id'], $take);
                foreach ($plan['lines'] as $pl) {
                    $lines[] = ['item' => $it, 'qty' => $pl['quantity'],
                                'location_id' => $pl['location_id'],
                                'batch_no' => $pl['batch_no'],
                                'expiry_date' => $pl['expiry_date']];
                }
                $take = round($take - $plan['short'], 3);
            }
            if ($take + 0.0000001 < $need) {
                $short[] = (string)$it['product_code'] . ' (chýba ' . fmt_qty($need - $take) . ')';
            }
        }

        if (!$lines) {
            return ['ok' => false, 'message' => $short
                ? 'Na sklade nie je nič z toho, čo ešte neodišlo: ' . implode(', ', array_slice($short, 0, 5)) . '.'
                : 'Z objednávky už odišlo všetko.'];
        }

        DB::begin();
        try {
            /* Zámok na objednávku – dvojklik alebo dvaja ľudia naraz sa
               zoradia a druhý už nájde výdajku prvého. */
            DB::val('SELECT id FROM orders WHERE id = :o FOR UPDATE', ['o' => $orderId]);
            if (self::openIssue($orderId)) {
                throw new RuntimeException('k objednávke už čaká iná výdajka.');
            }
            $series = Numbering::defaultSeriesId($cid, 'VY');
            $number = Numbering::nextDocumentNumber($cid, $series);
            $docId  = DB::insert('documents', [
                'company_id'     => $cid,
                'doc_type'       => 'VY',
                'series_id'      => $series,
                'number'         => $number,
                'doc_date'       => date('Y-m-d'),
                'warehouse_id'   => $wh,
                'partner_id'     => $o['partner_id'] ? (int)$o['partner_id'] : null,
                'currency_id'    => $o['currency_id'] ? (int)$o['currency_id'] : null,
                'exchange_rate'  => (float)($o['exchange_rate'] ?: 1),
                'status'         => 'DRAFT',
                'reference'      => (string)$o['number'],
                'note'           => 'Výdaj k objednávke ' . $o['number'],
                'sales_order_id' => $orderId,
                'created_by'     => $userId,
            ]);

            $line = 1;
            foreach ($lines as $l) {
                $it  = $l['item'];
                $vat = (float)DB::val('SELECT vat_rate FROM products WHERE id = :p',
                                      ['p' => (int)$it['product_id']], 0);
                /* Cena na objednávke je za objednávaciu jednotku (balenie).
                   Doklad je v evidenčných jednotkách, takže cena sa musí
                   prepočítať na kus – inak by sa 2 balenia po 240 vydali
                   ako 48 kusov po 240. */
                $f     = max(0.000001, (float)($it['unit_factor'] ?: 1));
                $price = round((float)$it['unit_price'] / $f, 4);
                DB::insert('document_items', [
                    'document_id'  => $docId,
                    'line_no'      => $line++,
                    'product_id'   => (int)$it['product_id'],
                    'location_id'  => (int)($l['location_id'] ?? 0),
                    'batch_no'     => (string)($l['batch_no'] ?? ''),
                    'expiry_date'  => $l['expiry_date'] ?? null,
                    'quantity'     => $l['qty'],
                    /* Množstvo je už prepočítané na evidenčné jednotky,
                       takže aj jednotka na doklade musí byť evidenčná –
                       inak by doklad hovoril „48 balení" namiesto kusov. */
                    'unit_id'      => Units::baseFor((int)$it['product_id'])
                                      ?: (int)$it['unit_id'],
                    'unit_factor'  => 1,
                    'unit_price'   => $price,
                    'discount_pct' => (float)($it['discount_pct'] ?? 0),
                    'vat_rate'     => $vat,
                    'line_total'   => round($l['qty'] * $price, 2),
                    'note'         => (string)$it['note'],
                ]);
            }
            Stock::recalcDocument($docId);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Výdajku sa nepodarilo vytvoriť: ' . $e->getMessage()];
        }

        Audit::log('SALESORDER', $orderId, 'ISSUE',
                   'Vytvorená výdajka ' . $number . ' k objednávke', $cid);

        $msg = 'Vytvorená výdajka <b>' . h($number) . '</b> s ' . count($lines) . ' položkami.';
        if ($short) {
            $msg .= ' <b>Nevyšlo celé:</b> ' . implode(', ', array_slice($short, 0, 5))
                  . (count($short) > 5 ? ' a ďalšie…' : '')
                  . ' Objednávka zostáva otvorená.';
        }
        return ['ok' => true, 'doc_id' => $docId, 'message' => $msg];
    }

    /**
     * Čo sa dá expedovať: potvrdené objednávky, ktoré majú celý tovar
     * na sklade. Podklad pre vlnové vychystávanie.
     *
     * @return array<int,array>
     */
    public static function readyToPick(int $companyId, int $warehouseId = 0): array
    {
        /* Všetko sa počíta jedným dotazom.
           Predtým sa pre každú objednávku ťahali riadky a pre každý
           riadok sa samostatne zisťovala voľná zásoba – pri dvesto
           objednávkach to bolo tisíce dotazov a obrazovka sa otvárala
           sekundy. Voľná zásoba je tu podotázka, ktorá si vystačí
           s indexom (company_id, warehouse_id, product_id). */
        $sql = "SELECT o.id, o.number, o.required_date, o.item_count, o.total_quantity,
                       o.status, o.warehouse_id,
                       p.name AS partner_name, w.name AS warehouse_name,
                       COUNT(oi.id) AS open_lines,
                       SUM(CASE WHEN COALESCE((
                                      SELECT SUM(si.quantity - si.reserved_quantity
                                                 - si.blocked_quantity)
                                        FROM stock_items si
                                       WHERE si.company_id = o.company_id
                                         AND si.warehouse_id = o.warehouse_id
                                         AND si.product_id = oi.product_id), 0)
                                  + oi.reserved_quantity + 0.0000001
                                  >= oi.quantity * COALESCE(NULLIF(oi.unit_factor, 0), 1)
                                     - oi.delivered_quantity
                                THEN 1 ELSE 0 END) AS ready_lines
                  FROM orders o
                  JOIN order_items oi ON oi.order_id = o.id
                                     AND oi.quantity * COALESCE(NULLIF(oi.unit_factor, 0), 1)
                                         - oi.delivered_quantity > 0.0000001
                  LEFT JOIN partners   p ON p.id = o.partner_id
                  LEFT JOIN warehouses w ON w.id = o.warehouse_id
                 WHERE o.company_id = :c AND o.order_type = 'SALES'
                   AND o.status IN ('CONFIRMED','PARTIAL')";
        $arg = ['c' => $companyId];
        if ($warehouseId > 0) {
            $sql .= ' AND o.warehouse_id = :w';
            $arg['w'] = $warehouseId;
        }
        $sql .= ' GROUP BY o.id, o.number, o.required_date, o.item_count, o.total_quantity,
                           o.status, o.warehouse_id, p.name, w.name
                  ORDER BY (o.required_date IS NULL), o.required_date, o.id';

        $out = [];
        foreach (DB::all($sql, $arg) as $o) {
            $o['open_lines']    = (int)$o['open_lines'];
            $o['ready_lines']   = (int)$o['ready_lines'];
            $o['missing_lines'] = $o['open_lines'] - $o['ready_lines'];
            $o['ready']         = $o['missing_lines'] === 0;
            $out[] = $o;
        }
        return $out;
    }
}
