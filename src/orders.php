<?php
declare(strict_types=1);

/**
 * Objednávky u dodávateľa.
 *
 * Objednávka je predpis toho, čo má prísť. Príjemka sa z nej vytvorí
 * jedným krokom (predvyplnená zvyšnými množstvami) a po jej realizácii
 * sa objednávke automaticky doplní, koľko už reálne prišlo.
 */
final class Orders
{
    /** Ďalšie číslo objednávky v tvare OBJ2026-0001 */
    public static function nextNumber(int $companyId): string
    {
        $year   = (int)date('Y');
        $prefix = 'OBJ' . $year . '-';
        $last   = DB::val(
            'SELECT number FROM orders WHERE company_id = :cid AND number LIKE :p ORDER BY number DESC LIMIT 1',
            ['cid' => $companyId, 'p' => $prefix . '%']
        );
        $n = $last ? ((int)substr((string)$last, strlen($prefix)) + 1) : 1;
        return $prefix . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
    }

    /** Prepočíta súčty v hlavičke objednávky */
    public static function recalc(int $orderId): void
    {
        $sum = DB::one(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(quantity),0) AS qty, COALESCE(SUM(line_total),0) AS val
             FROM order_items WHERE order_id = :o', ['o' => $orderId]
        ) ?: ['cnt' => 0, 'qty' => 0, 'val' => 0];

        DB::q('UPDATE orders SET item_count = :c, total_quantity = :q, total_value = :v WHERE id = :o',
              ['c' => (int)$sum['cnt'], 'q' => (float)$sum['qty'], 'v' => (float)$sum['val'], 'o' => $orderId]);
    }

    /**
     * Prepočíta, koľko z objednávky už prišlo.
     * Sčíta množstvá zo všetkých zrealizovaných príjemok naviazaných na objednávku
     * a podľa toho nastaví stav objednávky.
     */
    public static function refreshFulfillment(int $orderId): void
    {
        $order = DB::one("SELECT * FROM orders WHERE id = :o AND order_type = 'PURCHASE'", ['o' => $orderId]);
        if (!$order || (string)$order['status'] === 'CANCELLED') {
            return;
        }

        $items = DB::all('SELECT id, product_id, quantity FROM order_items WHERE order_id = :o ORDER BY line_no, id',
                         ['o' => $orderId]);
        if (!$items) {
            return;
        }

        /* koľko prišlo podľa realizovaných príjemok viazaných na objednávku */
        $received = [];
        $rows = DB::all(
            "SELECT di.product_id, COALESCE(SUM(di.quantity),0) AS qty
             FROM document_items di
             JOIN documents d ON d.id = di.document_id
             WHERE d.order_id = :o AND d.status = 'POSTED' AND d.doc_type = 'PR'
             GROUP BY di.product_id",
            ['o' => $orderId]
        );
        foreach ($rows as $r) {
            $received[(int)$r['product_id']] = (float)$r['qty'];
        }

        $allDone  = true;
        $anyDone  = false;
        foreach ($items as $it) {
            $pid = (int)$it['product_id'];
            $got = $received[$pid] ?? 0.0;
            /* pri viacerých riadkoch s tým istým tovarom rozdelíme postupne */
            $take = min($got, (float)$it['quantity']);
            $received[$pid] = max(0, $got - $take);

            DB::q('UPDATE order_items SET received_quantity = :q WHERE id = :i',
                  ['q' => round($take, 3), 'i' => (int)$it['id']]);

            if ($take + 0.0000001 < (float)$it['quantity']) {
                $allDone = false;
            }
            if ($take > 0) {
                $anyDone = true;
            }
        }

        $cur = (string)$order['status'];
        /* Ručne uzavretá objednávka (Uzavrieť) zostáva uzavretá – zvyšok
           sa už nečaká. Inak sa stav riadi tým, čo naozaj prišlo, aj
           smerom späť: po storne príjemky sa vráti na Čiastočne/Odoslaná. */
        $manualClose = $cur === 'COMPLETED' && (int)DB::val(
            "SELECT COUNT(*) FROM audit_log WHERE entity_type = 'ORDER' AND entity_id = :o AND action = 'CLOSE'",
            ['o' => $orderId], 0) > 0;
        if ($manualClose) {
            return;
        }
        if ($allDone) {
            $status = 'COMPLETED';
        } elseif ($anyDone) {
            $status = 'PARTIAL';
        } else {
            $status = in_array($cur, ['PARTIAL', 'COMPLETED'], true) ? 'SENT' : $cur;
        }
        if ($status !== $cur) {
            DB::q('UPDATE orders SET status = :s, closed_at = :c WHERE id = :o',
                  ['s' => $status, 'c' => $status === 'COMPLETED' ? date('Y-m-d H:i:s') : null, 'o' => $orderId]);
            Audit::log('ORDER', $orderId, 'STATUS',
                       'Stav objednávky zmenený na ' . self::statusName($status),
                       (int)$order['company_id']);
        }
    }

    /**
     * Čo prišlo navyše oproti objednávke (podľa tovaru).
     * Na sklad sa to pripísalo, ale objednávka to nemá kam zapísať –
     * preto sa to aspoň ukáže na detaile.
     * @return array<int,array{code:string,name:string,qty:float}>
     */
    public static function overDelivered(int $orderId): array
    {
        return DB::all(
            "SELECT p.code, p.name, r.got - COALESCE(o.ord, 0) AS qty
               FROM (SELECT di.product_id, SUM(di.quantity) AS got
                       FROM document_items di JOIN documents d ON d.id = di.document_id
                      WHERE d.order_id = :o1 AND d.status = 'POSTED' AND d.doc_type = 'PR'
                      GROUP BY di.product_id) r
               LEFT JOIN (SELECT product_id, SUM(quantity) AS ord FROM order_items
                           WHERE order_id = :o2 GROUP BY product_id) o ON o.product_id = r.product_id
               JOIN products p ON p.id = r.product_id
              WHERE r.got - COALESCE(o.ord, 0) > 0.0000001",
            ['o1' => $orderId, 'o2' => $orderId]
        );
    }

    /**
     * Vytvorí príjemku z objednávky, predvyplnenú zostávajúcimi množstvami.
     * @return array{ok:bool, message:string, doc_id?:int}
     */
    public static function createReceipt(int $orderId, int $userId): array
    {
        $order = DB::one("SELECT * FROM orders WHERE id = :o AND order_type = 'PURCHASE'", ['o' => $orderId]);
        if (!$order || (int)$order['company_id'] !== Auth::companyId()) {
            return ['ok' => false, 'message' => 'Objednávka neexistuje.'];
        }
        /* Kým čaká rozpracovaná príjemka, druhá sa nezakladá – po realizácii
           oboch by bol ten istý tovar na sklade dvakrát. */
        $openDoc = DB::one(
            "SELECT id, number FROM documents WHERE order_id = :o AND status IN ('DRAFT','CONFIRMED') LIMIT 1",
            ['o' => $orderId]
        );
        if ($openDoc) {
            return ['ok' => false, 'message' => 'K objednávke už čaká príjemka <b>' . h((string)$openDoc['number'])
                . '</b> – dokončite ju, alebo ju stornujte.'];
        }
        if (in_array((string)$order['status'], ['CANCELLED', 'COMPLETED'], true)) {
            return ['ok' => false, 'message' => 'Z tejto objednávky sa už príjemka nevytvára – je '
                . mb_strtolower(self::statusName((string)$order['status'])) . '.'];
        }

        $items = DB::all(
            'SELECT oi.*, p.vat_rate AS product_vat
             FROM order_items oi JOIN products p ON p.id = oi.product_id
             WHERE oi.order_id = :o ORDER BY oi.line_no', ['o' => $orderId]
        );
        $pending = array_values(array_filter($items,
            static fn($i) => (float)$i['quantity'] - (float)$i['received_quantity'] > 0.0000001));

        if (!$pending) {
            return ['ok' => false, 'message' => 'Z objednávky už bolo prijaté všetko.'];
        }

        $cid = (int)$order['company_id'];
        DB::begin();
        try {
            /* Zámok na objednávku: dvaja naraz (alebo dvojklik) sa tu
               zoradia a druhý už uvidí príjemku prvého. */
            DB::val('SELECT id FROM orders WHERE id = :o FOR UPDATE', ['o' => $orderId]);
            if ((int)DB::val("SELECT COUNT(*) FROM documents WHERE order_id = :o AND status IN ('DRAFT','CONFIRMED')",
                             ['o' => $orderId], 0) > 0) {
                throw new RuntimeException('k objednávke už čaká iná príjemka.');
            }
            $series = Numbering::defaultSeriesId($cid, 'PR');
            $number = Numbering::nextDocumentNumber($cid, $series);
            $docId  = DB::insert('documents', [
                'company_id'   => $cid,
                'doc_type'     => 'PR',
                'series_id'    => $series,
                'number'       => $number,
                'doc_date'     => date('Y-m-d'),
                'warehouse_id' => (int)$order['warehouse_id'],
                'partner_id'   => $order['partner_id'] ? (int)$order['partner_id'] : null,
                'status'       => 'DRAFT',
                'reference'    => (string)$order['number'],
                'note'         => 'Príjem k objednávke ' . $order['number'],
                'order_id'     => $orderId,
                'created_by'   => $userId,
            ]);

            $line = 1;
            foreach ($pending as $it) {
                $qty = round((float)$it['quantity'] - (float)$it['received_quantity'], 3);
                DB::insert('document_items', [
                    'document_id' => $docId,
                    'line_no'     => $line++,
                    'product_id'  => (int)$it['product_id'],
                    'location_id' => 0,
                    'quantity'    => $qty,
                    'unit_id'     => (int)$it['unit_id'],
                    'unit_price'  => (float)$it['unit_price'],
                    'vat_rate'    => (float)$it['vat_rate'],
                    'line_total'  => round($qty * (float)$it['unit_price'], 2),
                    'note'        => (string)$it['note'],
                ]);
            }
            Stock::recalcDocument($docId);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Príjemku sa nepodarilo vytvoriť: ' . $e->getMessage()];
        }

        Audit::log('ORDER', $orderId, 'RECEIPT', 'Vytvorená príjemka ' . $number . ' k objednávke', $cid);
        return ['ok' => true, 'doc_id' => $docId,
                'message' => 'Vytvorená príjemka <b>' . h($number) . '</b> s ' . count($pending)
                             . ' položkami. Skontrolujte ju a zrealizujte.'];
    }

    /**
     * Návrh objednávky z podlimitných zásob – doplní po maximum
     * (alebo po minimum, ak maximum nie je nastavené).
     * @return array<int,array>
     */
    public static function suggest(int $companyId, int $warehouseId): array
    {
        /* Rozhoduje, čo bude naozaj k dispozícii:
             dostupné   = na sklade − odložené pre odberateľov − zablokované
             na ceste   = objednané u dodávateľov a ešte neprijaté
           Bez „na ceste" by druhý návrh objednal to isté ešte raz. */
        $avail = '(SELECT COALESCE(SUM(si.quantity - si.reserved_quantity - si.blocked_quantity),0)
                     FROM stock_items si WHERE si.product_id = p.id AND si.warehouse_id = %s)';
        $onWay = "(SELECT COALESCE(SUM(GREATEST(oi.quantity - oi.received_quantity, 0)),0)
                     FROM order_items oi JOIN orders o ON o.id = oi.order_id
                    WHERE oi.product_id = p.id AND o.company_id = p.company_id
                      AND o.order_type = 'PURCHASE' AND o.warehouse_id = %s
                      AND o.status IN ('DRAFT','SENT','PARTIAL'))";
        $rows = DB::all(
            'SELECT p.id, p.code, p.name, p.min_stock, p.max_stock, p.purchase_price,
                    p.unit_id, p.vat_rate, u.code AS unit_code,
                    p.default_supplier_id, pa.name AS supplier_name,
                    ' . sprintf($avail, ':w1') . ' AS on_hand,
                    ' . sprintf($onWay, ':w2') . ' AS on_order
             FROM products p
             JOIN units u ON u.id = p.unit_id
             LEFT JOIN partners pa ON pa.id = p.default_supplier_id
             WHERE p.company_id = :c AND p.is_active = 1 AND p.min_stock > 0
               AND ' . sprintf($avail, ':w3') . ' < p.min_stock
             ORDER BY p.code LIMIT 300',
            ['c' => $companyId, 'w1' => $warehouseId, 'w2' => $warehouseId, 'w3' => $warehouseId]
        );
        $out = [];
        foreach ($rows as $r) {
            $target = (float)$r['max_stock'] > 0 ? (float)$r['max_stock'] : (float)$r['min_stock'];
            $r['need'] = round(max(0, $target - (float)$r['on_hand'] - (float)$r['on_order']), 3);
            /* Čo je už objednané a pokryje minimum, sa znova nenavrhuje. */
            if ((float)$r['on_hand'] + (float)$r['on_order'] >= (float)$r['min_stock'] - 0.0000001) {
                continue;
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Platná nákupná cena od konkrétneho dodávateľa.
     * Berie sa najnovší platný záznam z cenníka; ak taký nie je,
     * použije sa nákupná cena z karty tovaru.
     */
    public static function priceFor(int $companyId, ?int $partnerId, int $productId, float $qty = 0): float
    {
        if ($partnerId) {
            $p = DB::val(
                'SELECT unit_price FROM supplier_prices
                 WHERE company_id = :c AND partner_id = :pa AND product_id = :p
                   AND valid_from <= CURDATE() AND (valid_to IS NULL OR valid_to >= CURDATE())
                   AND min_qty <= :q
                 ORDER BY min_qty DESC, valid_from DESC LIMIT 1',
                ['c' => $companyId, 'pa' => $partnerId, 'p' => $productId, 'q' => $qty]
            );
            if ($p !== null) {
                return (float)$p;
            }
        }
        return (float)DB::val('SELECT purchase_price FROM products WHERE id = :p', ['p' => $productId], 0.0);
    }

    /**
     * Návrh doplnenia zásob rozdelený podľa hlavného dodávateľa,
     * aby sa dali objednávky rozposlať jednotlivým firmám.
     * @return array<string,array{partner:?array, items:array}>
     */
    public static function suggestBySupplier(int $companyId, int $warehouseId): array
    {
        $rows = self::suggest($companyId, $warehouseId);
        $groups = [];
        foreach ($rows as $r) {
            $key = $r['default_supplier_id'] ? 'S' . (int)$r['default_supplier_id'] : 'none';
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'partner' => $r['default_supplier_id'] ? [
                        'id'   => (int)$r['default_supplier_id'],
                        'name' => (string)$r['supplier_name'],
                    ] : null,
                    'items' => [],
                ];
            }
            $groups[$key]['items'][] = $r;
        }
        /* položky bez dodávateľa až na koniec */
        uksort($groups, static fn($a, $b) => ($a === 'none' ? 1 : 0) <=> ($b === 'none' ? 1 : 0));
        return $groups;
    }

    /**
     * Odošle objednávku dodávateľovi e-mailom (čistý text).
     * Vyžaduje funkčné odosielanie pošty na serveri a zapnutú sekciu
     * 'mail' v config.php.
     *
     * @return array{ok:bool, message:string}
     */
    public static function sendByEmail(int $orderId, ?string $overrideTo = null): array
    {
        $cfg = cfg('mail', []);
        if (empty($cfg['enabled'])) {
            return ['ok' => false, 'message' => 'Odosielanie pošty je vypnuté – zapnite ho v config.php (sekcia mail).'];
        }
        $o = DB::one(
            'SELECT o.*, pa.name AS partner_name, pa.email AS partner_email,
                    w.code AS wh_code, w.name AS wh_name, w.street AS wh_street,
                    w.city AS wh_city, w.zip AS wh_zip, c.name AS company_name
             FROM orders o
             LEFT JOIN partners pa ON pa.id = o.partner_id
             JOIN warehouses w ON w.id = o.warehouse_id
             JOIN companies c ON c.id = o.company_id
             WHERE o.id = :i', ['i' => $orderId]
        );
        if (!$o) {
            return ['ok' => false, 'message' => 'Objednávka neexistuje.'];
        }
        $to = $overrideTo ?: (string)($o['partner_email'] ?? '');
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'message' => 'Dodávateľ nemá platnú e-mailovú adresu – doplňte ju v číselníku partnerov.'];
        }

        $items = DB::all(
            'SELECT oi.*, p.code, p.name, u.code AS unit_code,
                    (SELECT sp.supplier_code FROM supplier_prices sp
                      WHERE sp.product_id = oi.product_id AND sp.partner_id = :pa
                        AND sp.supplier_code <> \'\' ORDER BY sp.valid_from DESC LIMIT 1) AS supplier_code
             FROM order_items oi
             JOIN products p ON p.id = oi.product_id
             JOIN units u ON u.id = oi.unit_id
             WHERE oi.order_id = :o ORDER BY oi.line_no',
            ['o' => $orderId, 'pa' => (int)($o['partner_id'] ?? 0)]
        );

        $lines = [];
        foreach ($items as $i => $it) {
            $lines[] = sprintf('%2d. %-16s %-42s %10s %-5s  %10s',
                $i + 1,
                $it['supplier_code'] !== '' ? $it['supplier_code'] : $it['code'],
                mb_strimwidth((string)$it['name'], 0, 42, '…'),
                fmt_qty($it['quantity']), $it['unit_code'],
                fmt_money($it['unit_price'], 4));
        }

        $body = 'Dobrý deň,' . "\n\n"
              . 'posielame objednávku č. ' . $o['number'] . ' zo dňa ' . fmt_date($o['order_date']) . '.' . "\n\n"
              . str_repeat('-', 92) . "\n"
              . sprintf('%2s  %-16s %-42s %10s %-5s  %10s', '#', 'Kód', 'Názov', 'Množstvo', 'MJ', 'Cena/MJ') . "\n"
              . str_repeat('-', 92) . "\n"
              . implode("\n", $lines) . "\n"
              . str_repeat('-', 92) . "\n"
              . 'Celkom bez DPH: ' . fmt_money($o['total_value']) . " EUR\n\n"
              . ($o['expected_date'] ? 'Požadovaný termín dodania: ' . fmt_date($o['expected_date']) . "\n" : '')
              . "\nMiesto dodania:\n"
              . '  ' . $o['wh_name'] . "\n"
              . '  ' . $o['wh_street'] . "\n"
              . '  ' . $o['wh_zip'] . ' ' . $o['wh_city'] . "\n"
              . ($o['note'] ? "\nPoznámka:\n  " . $o['note'] . "\n" : '')
              . "\nS pozdravom\n" . $o['company_name'] . "\n";

        $subject = 'Objednávka ' . $o['number'] . ' – ' . $o['company_name'];
        $from = (string)($cfg['from'] ?? 'wms@localhost');
        $headers = 'From: ' . $from . "\r\n"
                 . 'Reply-To: ' . $from . "\r\n"
                 . "Content-Type: text/plain; charset=utf-8\r\n"
                 . "Content-Transfer-Encoding: 8bit\r\n";

        if (!@mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers)) {
            return ['ok' => false, 'message' => 'Odoslanie zlyhalo – server neprijal správu. Skontrolujte nastavenie pošty.'];
        }
        Audit::log('ORDER', $orderId, 'EMAIL', 'Objednávka odoslaná na ' . $to, (int)$o['company_id']);
        return ['ok' => true, 'message' => 'Objednávka odoslaná na <b>' . h($to) . '</b>.'];
    }

    public static function statusName(string $s): string
    {
        return [
            'DRAFT'     => 'Rozpracovaná',
            'SENT'      => 'Odoslaná',
            'PARTIAL'   => 'Čiastočne dodaná',
            'COMPLETED' => 'Dodaná',
            'CANCELLED' => 'Zrušená',
        ][$s] ?? $s;
    }

    public static function statusBadge(string $s): string
    {
        $cls = [
            'DRAFT'     => 'st-draft',
            'SENT'      => 'st-confirmed',
            'PARTIAL'   => 'st-confirmed',
            'COMPLETED' => 'st-posted',
            'CANCELLED' => 'st-cancelled',
        ][$s] ?? 'st-draft';
        return '<span class="hx-status ' . $cls . '">' . h(self::statusName($s)) . '</span>';
    }
}
