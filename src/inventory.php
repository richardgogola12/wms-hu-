<?php
declare(strict_types=1);

final class Inventory
{
    /**
     * Vygeneruje inventúrne položky zo stavu skladu.
     * $mode: 'stock' = len karty so stavom, 'all' = všetok aktívny tovar
     */


    /**
     * Patrí regál / tovar do rozsahu tejto inventúry? (zóna, regál, skupina, ABC)
     * Vráti text chyby alebo null. Kontroluje skener pri každom zápise.
     */
    public static function scopeError(array $inv, ?int $locationId, ?int $productId): ?string
    {
        $scope = (string)($inv['scope'] ?? 'FULL');
        $value = (string)($inv['scope_value'] ?? '');
        if ($value === '' || $scope === 'FULL') {
            return null;
        }
        if ($locationId !== null && ($scope === 'ZONE' || $scope === 'RACK')) {
            $col = $scope === 'ZONE' ? 'zone' : 'rack';
            $l = DB::one("SELECT code, $col AS v FROM locations WHERE id = :i", ['i' => $locationId]);
            if (!$l || (string)$l['v'] !== $value) {
                return 'Regál ' . ($l['code'] ?? '') . ' nepatrí do tejto inventúry ('
                     . ($scope === 'ZONE' ? 'zóna ' : 'regál ') . $value . ').';
            }
        }
        if ($productId !== null && ($scope === 'CATEGORY' || $scope === 'ABC')) {
            $in = $scope === 'CATEGORY'
                ? (int)DB::val('SELECT COUNT(*) FROM products WHERE id = :i AND category_id = :c',
                               ['i' => $productId, 'c' => (int)$value], 0) > 0
                : in_array($productId, self::abcProducts((int)$inv['company_id'], $value), false)
                  || (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE inventory_id = :v AND product_id = :p',
                                  ['v' => (int)$inv['id'], 'p' => $productId], 0) > 0;
            if (!$in) {
                return 'Tento tovar nepatrí do tejto inventúry ('
                     . ($scope === 'CATEGORY' ? 'iná skupina tovaru' : 'nie je v triede ' . $value) . ').';
            }
        }
        return null;
    }

    /**
     * Karty v danej triede ABC podľa hodnoty výdaja za posledných 12
     * mesiacov. A = prvých 80 % hodnoty, B = do 95 %, C = zvyšok
     * vrátane kariet, ktoré sa vôbec nehýbali.
     *
     * @return array<int,int> zoznam product_id
     */
    public static function abcProducts(int $companyId, string $class): array
    {
        $class = strtoupper($class) ?: 'A';
        $rows  = DB::all(
            "SELECT m.product_id, SUM(m.total_value) AS val
               FROM stock_movements m
              WHERE m.company_id = :c AND m.movement_type = 'OUT'
                AND m.movement_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
              GROUP BY m.product_id
              HAVING val > 0
              ORDER BY val DESC",
            ['c' => $companyId]
        );
        $total = 0.0;
        foreach ($rows as $r) {
            $total += (float)$r['val'];
        }

        if ($class === 'C') {
            /* Do C patrí aj všetko, čo sa za rok nepohlo. */
            $moved = array_map(static fn($r) => (int)$r['product_id'], $rows);
            $cum   = 0.0;
            $notC  = [];
            foreach ($rows as $r) {
                $cum += (float)$r['val'];
                if ($total > 0 && $cum / $total <= 0.95) {
                    $notC[] = (int)$r['product_id'];
                }
            }
            $all = array_column(DB::all(
                'SELECT id FROM products WHERE company_id = :c AND is_active = 1',
                ['c' => $companyId]
            ), 'id');
            return array_values(array_map('intval', array_diff($all, $notC)));
        }

        $cut = $class === 'A' ? 0.80 : 0.95;
        $low = $class === 'B' ? 0.80 : 0.0;
        $cum = 0.0;
        $out = [];
        foreach ($rows as $r) {
            $before = $total > 0 ? $cum / $total : 0.0;
            $cum   += (float)$r['val'];
            $after  = $total > 0 ? $cum / $total : 0.0;
            if ($before < $cut && $after > $low) {
                $out[] = (int)$r['product_id'];
            }
        }
        return $out;
    }

    public static function generateItems(int $inventoryId, string $mode = 'stock'): int
    {
        $inv = DB::one('SELECT * FROM inventories WHERE id = :id', ['id' => $inventoryId]);
        if (!$inv) {
            throw new RuntimeException('Inventúra neexistuje.');
        }
        if (in_array((string)$inv['status'], ['CLOSED', 'CANCELLED'], true)) {
            throw new RuntimeException('Uzavretú alebo zrušenú inventúru nie je možné meniť.');
        }

        DB::q('DELETE FROM inventory_items WHERE inventory_id = :id AND is_counted = 0', ['id' => $inventoryId]);

        /* Cyklická inventúra: zoznam sa zúži na zónu, regál, skupinu
           kariet alebo na triedu ABC. Vďaka tomu sa dá počítať priebežne
           po častiach namiesto raz ročne celý sklad naraz. */
        $arg = ['c' => $inv['company_id'], 'w' => $inv['warehouse_id'],
                'm' => $mode === 'all' ? 1 : 0];
        $scopeSql = '';
        $scope    = (string)($inv['scope'] ?? 'FULL');
        $value    = (string)($inv['scope_value'] ?? '');

        if ($value !== '') {
            switch ($scope) {
                case 'ZONE':
                    $scopeSql = ' AND l.zone = :sv';
                    $arg['sv'] = $value;
                    break;
                case 'RACK':
                    $scopeSql = ' AND l.rack = :sv';
                    $arg['sv'] = $value;
                    break;
                case 'CATEGORY':
                    $scopeSql = ' AND p.category_id = :sv';
                    $arg['sv'] = (int)$value;
                    break;
                case 'ABC':
                    /* Trieda A sú karty, ktoré tvoria prvých 80 % hodnoty
                       výdaja za posledný rok – tie sa počítajú najčastejšie,
                       lebo chyba v nich bolí najviac. Trieda sa počíta
                       načerstvo, aby sa neudržiaval stĺpec, ktorý by
                       postupne prestal sedieť. */
                    $ids = self::abcProducts((int)$inv['company_id'], $value);
                    if (!$ids) {
                        return 0;
                    }
                    $scopeSql = ' AND si.product_id IN (' . implode(',', $ids) . ')';
                    break;
            }
        }

        $rows = DB::all(
            'SELECT si.product_id, si.location_id, si.batch_no, si.quantity, si.avg_price, p.purchase_price
             FROM stock_items si
             JOIN products p ON p.id = si.product_id
             LEFT JOIN locations l ON l.id = si.location_id
             WHERE si.company_id = :c AND si.warehouse_id = :w
               AND (si.quantity <> 0 OR :m = 1)' . $scopeSql,
            $arg
        );

        $count = 0;
        foreach ($rows as $r) {
            $price = (float)$r['avg_price'] > 0 ? (float)$r['avg_price'] : (float)$r['purchase_price'];
            DB::q(
                'INSERT INTO inventory_items
                   (inventory_id, product_id, location_id, batch_no, system_quantity, counted_quantity,
                    difference_quantity, unit_price, difference_value, is_counted)
                 VALUES (:i, :p, :l, :b, :sq, 0, :dq, :up, 0, 0)
                 ON DUPLICATE KEY UPDATE system_quantity = VALUES(system_quantity), unit_price = VALUES(unit_price)',
                ['i' => $inventoryId, 'p' => $r['product_id'], 'l' => $r['location_id'], 'b' => $r['batch_no'],
                 'sq' => $r['quantity'], 'dq' => -(float)$r['quantity'], 'up' => $price]
            );
            $count++;
        }

        if ($mode === 'all') {
            // doplní tovar bez skladovej karty
            $missing = DB::all(
                'SELECT p.id, p.purchase_price FROM products p
                 WHERE p.company_id = :c AND p.is_active = 1
                   AND NOT EXISTS (SELECT 1 FROM inventory_items ii WHERE ii.inventory_id = :i AND ii.product_id = p.id)',
                ['c' => $inv['company_id'], 'i' => $inventoryId]
            );
            foreach ($missing as $m) {
                DB::insert('inventory_items', [
                    'inventory_id'        => $inventoryId,
                    'product_id'          => (int)$m['id'],
                    'location_id'         => 0,
                    'batch_no'            => '',
                    'system_quantity'     => 0,
                    'counted_quantity'    => 0,
                    'difference_quantity' => 0,
                    'unit_price'          => (float)$m['purchase_price'],
                    'difference_value'    => 0,
                    'is_counted'          => 0,
                ]);
                $count++;
            }
        }

        DB::q("UPDATE inventories SET status = 'COUNTING' WHERE id = :id AND status = 'OPEN'", ['id' => $inventoryId]);
        Audit::log('INVENTORY', $inventoryId, 'GENERATE', 'Vygenerovaných ' . $count . ' inventúrnych položiek');
        return $count;
    }

    /** Zápis nameraného množstva */
    public static function saveCount(int $itemId, float $countedQty, int $userId, string $note = '',
                                     bool $fromScanner = false): void
    {
        $it = DB::one(
            'SELECT ii.*, i.status, i.recount_other FROM inventory_items ii
             JOIN inventories i ON i.id = ii.inventory_id
             WHERE ii.id = :id',
            ['id' => $itemId]
        );
        if (!$it) {
            throw new RuntimeException('Položka inventúry neexistuje.');
        }
        if (in_array($it['status'], ['CLOSED', 'CANCELLED'], true)) {
            throw new RuntimeException('Inventúra je uzavretá.');
        }
        $recount = (int)($it['recount'] ?? 0);
        if ($recount === 1) {
            /* Prepočítanie rozdielu: druhý počet má urobiť iný človek, inak
               by len potvrdil vlastnú chybu. Vedúci na webe to smie prepísať. */
            if ($fromScanner && (int)($it['recount_other'] ?? 1) === 1 && (int)$it['first_by'] === $userId) {
                throw new RuntimeException('Tento rozdiel ste počítali vy – prepočítať ho musí iný skladník.');
            }
            $first = DB::val('SELECT full_name FROM users WHERE id = :u', ['u' => (int)$it['first_by']], '');
            $note = trim('1. počet ' . fmt_qty((float)$it['first_quantity']) . ($first ? ' (' . $first . ')' : '')
                    . ', prepočítané ' . fmt_qty($countedQty) . ($note !== '' ? ' · ' . $note : ''));
        }
        $diff = round($countedQty - (float)$it['system_quantity'], 3);
        DB::q(
            'UPDATE inventory_items
             SET counted_quantity = :cq, difference_quantity = :dq, difference_value = :dv,
                 is_counted = 1, counted_by = :u, counted_at = NOW(), note = :n,
                 recount = IF(recount = 1, 2, recount)
             WHERE id = :id',
            ['cq' => round($countedQty, 3), 'dq' => $diff, 'dv' => round($diff * (float)$it['unit_price'], 2),
             'u' => $userId, 'n' => mb_substr($note, 0, 255), 'id' => $itemId]
        );
    }

    /**
     * Tovar nájdený navyše na inom regáli doplní pôvodné regály samo.
     *
     * Skladník naskenuje kliešte na regáli B, ale systém ich vedie na A.
     * Regál A netreba chodiť zapisovať nulou: pre NEZAPÍSANÉ položky toho
     * istého tovaru na iných regáloch sa napočítané množstvo zníži o to,
     * čo sa našlo navyše inde (najviac na nulu). Pri uzavretí potom systém
     * tovar presunie z A na B namiesto manka a prebytku. Čo sa skladník
     * spočítal sám, sa nemení. Vráti počet doplnených položiek.
     */
    public static function resolveFound(int $inventoryId, int $userId): int
    {
        $surplus = DB::all(
            'SELECT product_id, SUM(counted_quantity - system_quantity) AS s
               FROM inventory_items
              WHERE inventory_id = :i AND is_counted = 1 AND counted_quantity > system_quantity
              GROUP BY product_id', ['i' => $inventoryId]);
        $done = 0;
        foreach ($surplus as $sp) {
            $left = round((float)$sp['s'], 3);
            /* odkiaľ sa tovar „stratil“: nezapísané regály s najväčším stavom ako prvé */
            $rows = DB::all(
                'SELECT ii.id, ii.system_quantity, ii.unit_price
                   FROM inventory_items ii
                  WHERE ii.inventory_id = :i AND ii.product_id = :p AND ii.is_counted = 0 AND ii.system_quantity > 0
                  ORDER BY ii.system_quantity DESC', ['i' => $inventoryId, 'p' => (int)$sp['product_id']]);
            $where = DB::all(
                'SELECT l.code FROM inventory_items ii LEFT JOIN locations l ON l.id = ii.location_id
                  WHERE ii.inventory_id = :i AND ii.product_id = :p AND ii.is_counted = 1
                    AND ii.counted_quantity > ii.system_quantity', ['i' => $inventoryId, 'p' => (int)$sp['product_id']]);
            $to = implode(', ', array_filter(array_map(static fn($w) => (string)$w['code'], $where)));
            foreach ($rows as $r) {
                if ($left <= 0.0000001) {
                    break;
                }
                $sys = (float)$r['system_quantity'];
                $take = round(min($sys, $left), 3);
                $cq = round($sys - $take, 3);
                $diff = round($cq - $sys, 3);
                DB::q('UPDATE inventory_items
                          SET counted_quantity = :cq, difference_quantity = :dq, difference_value = :dv,
                              is_counted = 1, counted_by = :u, counted_at = NOW(),
                              note = LEFT(:n, 255)
                        WHERE id = :id AND is_counted = 0',
                      ['cq' => $cq, 'dq' => $diff, 'dv' => round($diff * (float)$r['unit_price'], 2), 'u' => $userId,
                       'n' => 'nájdené na inom regáli' . ($to !== '' ? ' (' . $to . ')' : '') . ' – doplnené automaticky',
                       'id' => (int)$r['id']]);
                $left = round($left - $take, 3);
                $done++;
            }
        }
        return $done;
    }

    /**
     * Pošle všetky zapísané položky s rozdielom na prepočítanie. Prvý počet
     * sa odloží (first_quantity), položka čaká, kým ju niekto spočíta znova.
     * $other = 1 → prepočítať musí iný človek než ten, kto počítal prvýkrát.
     */
    public static function startRecount(int $inventoryId, bool $other): int
    {
        DB::q('UPDATE inventories SET recount_other = :o WHERE id = :i', ['o' => $other ? 1 : 0, 'i' => $inventoryId]);
        return DB::q(
            'UPDATE inventory_items
                SET recount = 1, first_quantity = counted_quantity, first_by = counted_by
              WHERE inventory_id = :i AND is_counted = 1 AND difference_quantity <> 0 AND recount = 0',
            ['i' => $inventoryId]
        )->rowCount();
    }

    /** Zruší čakajúce prepočítanie – platí prvý počet. */
    public static function cancelRecount(int $inventoryId): int
    {
        return DB::q('UPDATE inventory_items SET recount = 0 WHERE inventory_id = :i AND recount = 1',
                     ['i' => $inventoryId])->rowCount();
    }

    public static function recountPending(int $inventoryId): int
    {
        try {
            return (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE inventory_id = :i AND recount = 1',
                                ['i' => $inventoryId], 0);
        } catch (Throwable $e) {
            return 0;   // databáza ešte bez stĺpca – do najbližšej aktualizácie
        }
    }

    /**
     * Uzavretie inventúry – vygeneruje doklady IP (prebytok) a IM (manko)
     * a zrealizuje ich na sklad.
     */
    public static function close(int $inventoryId, int $userId): array
    {
        DB::begin();
        try {
            $inv = DB::one('SELECT * FROM inventories WHERE id = :id FOR UPDATE', ['id' => $inventoryId]);
            if (!$inv) {
                throw new RuntimeException('Inventúra neexistuje.');
            }
            if ($inv['status'] === 'CLOSED') {
                throw new RuntimeException('Inventúra je už uzavretá.');
            }
            if ($inv['status'] === 'CANCELLED') {
                throw new RuntimeException('Zrušenú inventúru nemožno uzavrieť.');
            }
            /* nájdený tovar doplní svoje pôvodné (nezapísané) regály sám */
            $autoFound = self::resolveFound($inventoryId, $userId);
            $uncounted = (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE inventory_id = :i AND is_counted = 0', ['i' => $inventoryId]);
            if ($uncounted > 0) {
                $ex = DB::all('SELECT p.code, l.code AS loc FROM inventory_items ii JOIN products p ON p.id = ii.product_id
                                 LEFT JOIN locations l ON l.id = ii.location_id
                                WHERE ii.inventory_id = :i AND ii.is_counted = 0 LIMIT 5', ['i' => $inventoryId]);
                throw new RuntimeException('Inventúra obsahuje ' . $uncounted . ' nezapísaných položiek ('
                    . implode(', ', array_map(static fn($r) => $r['code'] . ' na ' . ($r['loc'] ?: 'bez lokácie'), $ex))
                    . ($uncounted > 5 ? ' …' : '') . '). Zapíšte ich alebo použite hromadné potvrdenie.');
            }
            $pend = self::recountPending($inventoryId);
            if ($pend > 0) {
                throw new RuntimeException($pend . ' položiek s rozdielom čaká na prepočítanie. Prepočítajte ich v skeneri '
                    . 'alebo prepočítanie zrušte – potom sa dá inventúra uzavrieť.');
            }

            $companyId = (int)$inv['company_id'];
            $whId      = (int)$inv['warehouse_id'];

            /* Rozdiel sa prepočíta proti SKUTOČNEJ zásobe, nie proti
               stavu odfotenému pri generovaní súpisu.
            
               Kedysi sa bral uložený `difference_quantity`, ktorý vznikol
               pri zapisovaní počtu. Medzi vygenerovaním súpisu a jeho
               uzavretím však sklad beží ďalej: keď sa vydalo 20 ks,
               systém urobil manko na tých istých 20 ks a odpísal ich
               druhýkrát. Fyzicky napočítané množstvo je to jediné, čo
               platí – oproti nemu sa porovnáva zásoba v okamihu
               uzávierky. Riadky zásoby sa tu zamknú, takže sa medzi
               prepočtom a dokladmi už nepohnú. */
            DB::all('SELECT id FROM stock_items WHERE company_id = :c AND warehouse_id = :w FOR UPDATE',
                    ['c' => $companyId, 'w' => $whId]);
            DB::q(
                'UPDATE inventory_items ii
                   LEFT JOIN stock_items si
                          ON si.company_id = :c AND si.warehouse_id = :w
                         AND si.product_id = ii.product_id
                         AND si.location_id = ii.location_id
                         AND si.batch_no = ii.batch_no
                    SET ii.system_quantity     = COALESCE(si.quantity, 0),
                        ii.difference_quantity = ii.counted_quantity - COALESCE(si.quantity, 0),
                        ii.difference_value    = (ii.counted_quantity - COALESCE(si.quantity, 0))
                                               * ii.unit_price
                  WHERE ii.inventory_id = :i',
                ['i' => $inventoryId, 'c' => $companyId, 'w' => $whId]
            );

            $diffs     = DB::all(
                'SELECT ii.*, p.unit_id FROM inventory_items ii
                 JOIN products p ON p.id = ii.product_id
                 WHERE ii.inventory_id = :i AND ii.difference_quantity <> 0',
                ['i' => $inventoryId]
            );

            /* Manko zablokovaného tovaru sa nedá odpísať bežným dokladom –
               kontrola blokovania by ho zastavila s hláškou, ktorej pri
               inventúre nikto nerozumie. Povieme to rovno a s návodom. */
            $blk = DB::all(
                "SELECT p.code, l.code AS loc, si.blocked_quantity, ii.counted_quantity
                   FROM inventory_items ii
                   JOIN stock_items si ON si.company_id = :c AND si.warehouse_id = :w
                                      AND si.product_id = ii.product_id AND si.location_id = ii.location_id
                                      AND si.batch_no = ii.batch_no
                   JOIN products p ON p.id = ii.product_id
                   LEFT JOIN locations l ON l.id = ii.location_id
                  WHERE ii.inventory_id = :i AND ii.difference_quantity < 0
                    AND ii.counted_quantity < si.blocked_quantity - 0.0000001",
                ['c' => $companyId, 'w' => $whId, 'i' => $inventoryId]
            );
            if ($blk) {
                $names = array_map(static fn($b) => $b['code'] . ' (' . ($b['loc'] ?: 'bez lokácie') . ', blokované '
                    . fmt_qty($b['blocked_quantity']) . ', napočítané ' . fmt_qty($b['counted_quantity']) . ')', $blk);
                throw new RuntimeException('Chýba tovar, ktorý je zablokovaný (karanténa/poškodené): '
                    . implode(', ', array_slice($names, 0, 5))
                    . '. Najprv v Sklad → Blokovaná zásoba blokovanie uvoľnite alebo odpíšte, potom inventúru uzavrite.');
            }

            /* TOVAR NA SPRÁVNE MIESTO
               Keď tovar chýba na jednom regáli a ten istý (aj šarža) je
               navyše na inom regáli toho istého skladu, nejde o manko
               a prebytok, ale o tovar položený inde. Systém ho presunie
               tam, kde naozaj leží (pohyb „presun“), a len zvyšok rozdielu
               ide do inventúrneho manka/prebytku. Hodnota zásoby sa tým
               nemení a súpis ukazuje skutočnú stratu, nie presuny. */
            $moved = 0;
            $short = [];
            $plus  = [];
            foreach ($diffs as $k => $d) {
                $key = (int)$d['product_id'] . '|' . (string)$d['batch_no'];
                if ((float)$d['difference_quantity'] < 0) {
                    $short[$key][] = $k;
                } else {
                    $plus[$key][] = $k;
                }
            }
            /* Nález zo skenera nemá šaržu – môže pokryť manko tovaru
               s ktoroukoľvek šaržou (šarža sa pri presune zachová).
               Najprv sa párujú presné šarže, potom nálezy bez šarže. */
            $plusAny = [];
            foreach ($diffs as $k => $d) {
                if ((float)$d['difference_quantity'] > 0 && (string)$d['batch_no'] === '') {
                    $plusAny[(int)$d['product_id']][] = $k;
                }
            }
            foreach ($short as $key => $sIdx) {
                $pid0 = (int)explode('|', $key)[0];
                $cands = array_merge($plus[$key] ?? [],
                                     array_values(array_diff($plusAny[$pid0] ?? [], $plus[$key] ?? [])));
                foreach ($sIdx as $si) {
                    foreach ($cands as $pi) {
                        $need = -(float)$diffs[$si]['difference_quantity'];
                        $have = (float)$diffs[$pi]['difference_quantity'];
                        $m = round(min($need, $have), 3);
                        if ($m <= 0 || (int)$diffs[$si]['location_id'] === (int)$diffs[$pi]['location_id']) {
                            continue;
                        }
                        $res = Stock::relocate($companyId, $whId, (int)$diffs[$si]['product_id'],
                            (int)$diffs[$si]['location_id'], (int)$diffs[$pi]['location_id'],
                            (string)$diffs[$si]['batch_no'], $m, $userId, 'Inventúra ' . $inv['number']);
                        if (!$res['ok']) {
                            continue;   /* napr. odložený tovar – rozdiel zostane ako manko/prebytok */
                        }
                        $moved++;
                        foreach ([[$si, $m], [$pi, -$m]] as [$i, $delta]) {
                            $diffs[$i]['difference_quantity'] = round((float)$diffs[$i]['difference_quantity'] + $delta, 3);
                            DB::q('UPDATE inventory_items SET difference_quantity = :dq,
                                          difference_value = :dq2 * unit_price,
                                          note = LEFT(CONCAT(note, IF(note = \'\', \'\', \' · \'), :n), 255)
                                    WHERE id = :i',
                                  ['dq' => $diffs[$i]['difference_quantity'], 'dq2' => $diffs[$i]['difference_quantity'],
                                   'n' => ($delta > 0 ? 'presunuté odtiaľto ' : 'presunuté sem ') . fmt_qty($m),
                                   'i' => (int)$diffs[$i]['id']]);
                        }
                    }
                }
            }
            $diffs = array_values(array_filter($diffs, static fn($d) => abs((float)$d['difference_quantity']) > 0.0000001));

            $createdDocs = [];
            foreach (['IP' => 1, 'IM' => -1] as $type => $sign) {
                $rows = array_filter($diffs, static fn($d) => $sign > 0 ? (float)$d['difference_quantity'] > 0 : (float)$d['difference_quantity'] < 0);
                if (!$rows) {
                    continue;
                }
                $seriesId = Numbering::defaultSeriesId($companyId, $type);
                $number   = Numbering::nextDocumentNumber($companyId, $seriesId);
                $docId    = DB::insert('documents', [
                    'company_id'   => $companyId,
                    'doc_type'     => $type,
                    'series_id'    => $seriesId,
                    'number'       => $number,
                    'doc_date'     => $inv['inventory_date'],
                    'warehouse_id' => $whId,
                    'status'       => 'DRAFT',
                    'reference'    => 'Inventúra ' . $inv['number'],
                    'note'         => ($type === 'IP' ? 'Inventúrny prebytok' : 'Inventúrne manko') . ' – ' . $inv['name'],
                    'created_by'   => $userId,
                ]);
                $line = 1;
                foreach ($rows as $d) {
                    $qty = abs((float)$d['difference_quantity']);
                    DB::insert('document_items', [
                        'document_id' => $docId,
                        'line_no'     => $line++,
                        'product_id'  => (int)$d['product_id'],
                        'location_id' => (int)$d['location_id'],
                        'batch_no'    => (string)$d['batch_no'],
                        'quantity'    => $qty,
                        'unit_id'     => (int)$d['unit_id'],
                        'unit_price'  => (float)$d['unit_price'],
                        'line_total'  => round($qty * (float)$d['unit_price'], 2),
                        'note'        => 'Inventúrny rozdiel',
                    ]);
                }
                Stock::recalcDocument($docId);
                $createdDocs[] = ['id' => $docId, 'number' => $number, 'type' => $type];
            }

            DB::q(
                "UPDATE inventories SET status = 'CLOSED', closed_by = :u, closed_at = NOW(), document_id = :d WHERE id = :id",
                ['u' => $userId, 'd' => $createdDocs[0]['id'] ?? null, 'id' => $inventoryId]
            );

            /* Doklady sa realizujú v tej istej transakcii. Kedysi sa
               inventúra zavrela a commitla ešte pred ich realizáciou:
               keď potom realizácia zlyhala (uzavreté obdobie, zmenená
               zásoba), inventúra bola CLOSED, znovu sa uzavrieť nedala,
               manko ležalo ako rozpracovaný doklad a zásoba zostala
               neopravená. Teraz buď prejde všetko, alebo nič. */
            $msgs = [];
            foreach ($createdDocs as $cd) {
                $res = Stock::postDocument((int)$cd['id'], $userId);
                if (!$res['ok']) {
                    throw new RuntimeException(
                        'Doklad ' . $cd['number'] . ' sa nepodarilo realizovať: '
                        . $res['message'] . ' Inventúra zostáva otvorená.'
                    );
                }
                $msgs[] = $cd['number'] . ': realizovaný';
            }

            Audit::log('INVENTORY', $inventoryId, 'CLOSE', 'Uzavretie inventúry ' . $inv['number']);
            DB::commit();
            if ($moved > 0) {
                $msgs[] = 'na správne miesto presunutých položiek: ' . $moved;
            }
            return ['ok' => true, 'message' => 'Inventúra uzavretá. ' . ($msgs ? implode('; ', $msgs) : 'Bez rozdielov.')];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
