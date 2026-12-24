<?php
declare(strict_types=1);

/**
 * MONTÁŽ A ROZOBRANIE SÁD
 *
 * Sada je karta, ktorá sa skladá z iných kariet – darčekové balenie,
 * zostava náradia, stroj s príslušenstvom. Na sklade existujú obe
 * podoby: komponenty aj hotová sada, a medzi nimi sa prechádza.
 *
 * Bez tejto funkcie to sklad robí dvoma ručnými dokladmi – výdajkou na
 * komponenty a príjemkou na sadu – a pri každej montáži sa ručne
 * prepisuje cena. Chyba v jednej položke znamená, že zásoba aj ocenenie
 * sú zle a nikto nevie prečo.
 *
 * Ako to beží:
 *
 *   montáž       výdajka na komponenty  →  príjemka na sadu
 *   rozobranie   výdajka na sadu        →  príjemka na komponenty
 *
 * Cena sa nezadáva – preberá sa z pohybov. Sada sa prijíma presne za
 * to, čo komponenty pri výdaji stáli, takže montážou nevznikne ani
 * nezmizne hodnota. Pri rozobraní sa cena sady rozdelí medzi komponenty
 * podľa ich podielu na hodnote zostavy.
 *
 * Prečo nie jedna transakcia: realizácia dokladu si otvára vlastnú
 * transakciu. Doklady sa preto realizujú po sebe a keď druhý neprejde,
 * prvý sa stornuje – v histórii zostane vidieť, že sa montáž nepodarila,
 * čo je pre sklad užitočnejšie než ticho.
 */
final class Kits
{
    /** Zloženie sady. */
    public static function components(int $parentId, int $warehouseId = 0): array
    {
        $args = ['p' => $parentId];
        $sub  = 'COALESCE((SELECT SUM(si.quantity - si.reserved_quantity - si.blocked_quantity)
                             FROM stock_items si
                            WHERE si.product_id = pc.component_product_id';
        if ($warehouseId > 0) {
            $sub .= ' AND si.warehouse_id = :w';
            $args['w'] = $warehouseId;
        }
        $sub .= '),0) AS available';

        return DB::all(
            'SELECT pc.*, p.code AS component_code, p.name AS component_name,
                    u.code AS unit_code, ' . $sub . '
               FROM product_components pc
               JOIN products p ON p.id = pc.component_product_id
               LEFT JOIN units u ON u.id = p.unit_id
              WHERE pc.parent_product_id = :p
              ORDER BY pc.sort_order, pc.id',
            $args
        );
    }

    /** Karty, ktoré majú zloženie – teda sady. */
    public static function kitProducts(int $companyId): array
    {
        return DB::all(
            'SELECT p.id, p.code, p.name, u.code AS unit_code,
                    COUNT(pc.id) AS component_count
               FROM products p
               JOIN product_components pc ON pc.parent_product_id = p.id
               LEFT JOIN units u ON u.id = p.unit_id
              WHERE p.company_id = :c AND p.is_active = 1
              GROUP BY p.id, p.code, p.name, u.code
              ORDER BY p.code',
            ['c' => $companyId]
        );
    }

    public static function isKit(int $productId): bool
    {
        return (int)DB::val('SELECT COUNT(*) FROM product_components WHERE parent_product_id = :p',
                            ['p' => $productId], 0) > 0;
    }

    /**
     * Pridá alebo zmení komponent.
     *
     * Sada nesmie obsahovať samu seba ani svojho „rodiča" – zacyklené
     * zloženie by pri montáži viedlo k nekonečnému rozbaleniu.
     */
    public static function setComponent(int $companyId, int $parentId, int $componentId,
                                         float $qty, string $note = ''): array
    {
        if ($parentId <= 0 || $componentId <= 0) {
            return ['ok' => false, 'message' => 'Vyberte sadu aj komponent.'];
        }
        if ($parentId === $componentId) {
            return ['ok' => false, 'message' => 'Sada nemôže obsahovať samu seba.'];
        }
        if ($qty <= 0) {
            return ['ok' => false, 'message' => 'Zadajte množstvo väčšie ako nula.'];
        }
        $own = (int)DB::val('SELECT COUNT(*) FROM products
                              WHERE id IN (:a, :b) AND company_id = :c',
                            ['a' => $parentId, 'b' => $componentId, 'c' => $companyId], 0);
        if ($own !== 2) {
            return ['ok' => false, 'message' => 'Karta nepatrí tejto spoločnosti.'];
        }
        if (self::wouldLoop($parentId, $componentId)) {
            return ['ok' => false, 'message' =>
                'Takto by zloženie viedlo do kruhu – komponent už sadu obsahuje.'];
        }

        $exists = DB::one('SELECT id FROM product_components
                            WHERE parent_product_id = :p AND component_product_id = :c',
                          ['p' => $parentId, 'c' => $componentId]);
        if ($exists) {
            DB::q('UPDATE product_components SET quantity = :q, note = :n WHERE id = :i',
                  ['q' => $qty, 'n' => mb_substr($note, 0, 120), 'i' => (int)$exists['id']]);
        } else {
            $sort = (int)DB::val('SELECT COALESCE(MAX(sort_order),0) + 10
                                    FROM product_components WHERE parent_product_id = :p',
                                 ['p' => $parentId], 10);
            DB::insert('product_components', [
                'company_id'           => $companyId,
                'parent_product_id'    => $parentId,
                'component_product_id' => $componentId,
                'quantity'             => $qty,
                'note'                 => mb_substr($note, 0, 120),
                'sort_order'           => $sort,
            ]);
        }
        Audit::log('PRODUCT', $parentId, 'KIT_BOM', 'Zmena zloženia sady', $companyId);
        return ['ok' => true, 'message' => 'Zloženie uložené.'];
    }

    public static function delComponent(int $companyId, int $parentId, int $componentId): array
    {
        DB::q('DELETE FROM product_components
                WHERE company_id = :co AND parent_product_id = :p AND component_product_id = :c',
              ['co' => $companyId, 'p' => $parentId, 'c' => $componentId]);
        return ['ok' => true, 'message' => 'Komponent odobraný.'];
    }

    /**
     * Viedlo by pridanie komponentu do kruhu?
     *
     * Hľadá sa, či sa `$parentId` nevyskytuje v zložení komponentu – aj
     * nepriamo. Hĺbka je zhora obmedzená, aby sa kontrola sama
     * nezacyklila na poškodených dátach.
     */
    private static function wouldLoop(int $parentId, int $componentId, int $depth = 0): bool
    {
        if ($depth > 10) {
            return true;
        }
        foreach (DB::all('SELECT component_product_id FROM product_components
                           WHERE parent_product_id = :p', ['p' => $componentId]) as $r) {
            $c = (int)$r['component_product_id'];
            if ($c === $parentId || self::wouldLoop($parentId, $c, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Koľko sád sa dá z aktuálnej zásoby zmontovať a čo chýba.
     *
     * @return array{max:float,missing:array<int,string>}
     */
    public static function canAssemble(int $companyId, int $warehouseId, int $productId,
                                        float $qty): array
    {
        $comps = self::components($productId, $warehouseId);
        if (!$comps) {
            return ['max' => 0.0, 'missing' => ['Karta nemá zadané zloženie.']];
        }
        $max = null;
        $missing = [];
        foreach ($comps as $c) {
            $per  = (float)$c['quantity'];
            $free = (float)$c['available'];
            if ($per <= 0) {
                continue;
            }
            $can = floor($free / $per);
            $max = $max === null ? $can : min($max, $can);
            $need = $per * $qty;
            if ($free + 0.0000001 < $need) {
                $missing[] = (string)$c['component_code'] . ' (treba ' . fmt_qty($need)
                    . ', voľné ' . fmt_qty($free) . ')';
            }
        }
        return ['max' => (float)($max ?? 0), 'missing' => $missing];
    }

    /**
     * Zmontuje sadu.
     *
     * @param int $locationId kam sa hotová sada uloží (0 = navrhne systém)
     * @return array{ok:bool,message:string,out_doc?:int,in_doc?:int}
     */
    public static function assemble(int $companyId, int $warehouseId, int $productId,
                                    float $qty, int $locationId, int $userId,
                                    string $note = ''): array
    {
        return self::run($companyId, $warehouseId, $productId, $qty, $locationId,
                         $userId, $note, 'ASSEMBLE');
    }

    /** Rozoberie sadu na komponenty. */
    public static function disassemble(int $companyId, int $warehouseId, int $productId,
                                       float $qty, int $locationId, int $userId,
                                       string $note = ''): array
    {
        return self::run($companyId, $warehouseId, $productId, $qty, $locationId,
                         $userId, $note, 'DISASSEMBLE');
    }

    /**
     * Spoločný priebeh montáže aj rozobrania.
     *
     * Obe operácie sú to isté v inom smere, preto sú v jednej metóde –
     * dva takmer rovnaké kusy kódu by sa rozišli pri prvej oprave.
     */
    private static function run(int $companyId, int $warehouseId, int $productId,
                                 float $qty, int $locationId, int $userId,
                                 string $note, string $dir): array
    {
        $qty = round($qty, 3);
        if ($qty <= 0) {
            return ['ok' => false, 'message' => 'Zadajte množstvo väčšie ako nula.'];
        }
        $comps = self::components($productId, $warehouseId);
        if (!$comps) {
            return ['ok' => false, 'message' =>
                'Karta nemá zadané zloženie. Doplňte ho na karte tovaru.'];
        }
        $kit = DB::one('SELECT id, code, name, vat_rate FROM products
                         WHERE id = :p AND company_id = :c',
                       ['p' => $productId, 'c' => $companyId]);
        if (!$kit) {
            return ['ok' => false, 'message' => 'Karta sady neexistuje.'];
        }
        if (!Auth::canWarehouse($warehouseId)) {
            return ['ok' => false, 'message' => 'Na tento sklad nemáte prístup.'];
        }

        $assembling = $dir === 'ASSEMBLE';
        $label = $assembling ? 'Montáž sady ' : 'Rozobranie sady ';
        $label .= (string)$kit['code'] . ($note !== '' ? ' – ' . $note : '');

        /* Celá operácia v jednej transakcii. Kedysi to boli štyri
           samostatne potvrdené kroky: výdajka komponentov → realizácia →
           príjemka sady → realizácia. Keď proces skončil uprostred
           (vypršaný čas, prerušené spojenie), komponenty boli odpísané,
           sada nevznikla a v `kit_operations` o tom nebol ani záznam.
           Teraz prejde buď všetko, alebo nič. */
        DB::begin();
        try {

        /* ------------------------------------------------------------
         * 1. Čo zo skladu odchádza
         * ---------------------------------------------------------- */
        if ($assembling) {
            $chk = self::canAssemble($companyId, $warehouseId, $productId, $qty);
            if ($chk['missing']) {
                throw new RuntimeException(
                    'Na sklade nie je dosť komponentov: ' . implode(', ', $chk['missing'])
                    . '. Zmontovať sa dá najviac ' . fmt_qty($chk['max']) . '.');
            }
            $outLines = [];
            foreach ($comps as $c) {
                $outLines[] = [
                    'product_id' => (int)$c['component_product_id'],
                    'quantity'   => round((float)$c['quantity'] * $qty, 3),
                ];
            }
        } else {
            $free = Stock::available($companyId, $warehouseId, $productId);
            if ($free + 0.0000001 < $qty) {
                throw new RuntimeException(
                    'Na sklade je voľných len ' . fmt_qty($free) . ' sád.');
            }
            $outLines = [['product_id' => $productId, 'quantity' => $qty]];
        }

        /* ------------------------------------------------------------
         * 2. Výdajka
         * ---------------------------------------------------------- */
        $outDoc = self::makeDocument($companyId, $warehouseId, 'VY', $userId, $label);
        if (!$outDoc) {
            throw new RuntimeException('Výdajku sa nepodarilo založiť.');
        }
        $line = 1;
        foreach ($outLines as $l) {
            $plan = Stock::pickLocations($companyId, $warehouseId,
                                         (int)$l['product_id'], (float)$l['quantity']);
            if (!$plan['lines']) {
                throw new RuntimeException(
                    'Pre jednu z položiek sa nenašla zásoba na žiadnej lokácii.');
            }
            foreach ($plan['lines'] as $pl) {
                DB::insert('document_items', [
                    'document_id' => $outDoc,
                    'line_no'     => $line++,
                    'product_id'  => (int)$l['product_id'],
                    'location_id' => (int)$pl['location_id'],
                    'batch_no'    => (string)$pl['batch_no'],
                    'expiry_date' => $pl['expiry_date'] ?? null,
                    'quantity'    => (float)$pl['quantity'],
                    'unit_id'     => Units::baseFor((int)$l['product_id']),
                    'unit_factor' => 1,
                    'unit_price'  => 0,
                    'vat_rate'    => (float)DB::val('SELECT vat_rate FROM products WHERE id = :p',
                                                    ['p' => (int)$l['product_id']], 0),
                    'line_total'  => 0,
                    'note'        => $assembling ? 'Komponent sady' : 'Rozoberaná sada',
                ]);
            }
        }
        Stock::recalcDocument($outDoc);

        $r = Stock::postDocument($outDoc, $userId);
        if (!$r['ok']) {
            throw new RuntimeException('výdaj sa nepodarilo zrealizovať – ' . (string)$r['message']);
        }

        /* Hodnota, ktorá zo skladu odišla – za ňu sa druhá strana prijme.
           Berie sa z pohybov, nie zo zadania: pohyb nesie skutočnú
           obstarávaciu cenu podľa spôsobu ocenenia firmy. */
        $outValue = (float)DB::val(
            "SELECT COALESCE(SUM(quantity * unit_price),0) FROM stock_movements
              WHERE document_id = :d AND movement_type = 'OUT'",
            ['d' => $outDoc], 0.0
        );

        /* ------------------------------------------------------------
         * 3. Príjemka
         * ---------------------------------------------------------- */
        $inDoc = self::makeDocument($companyId, $warehouseId, 'PR', $userId, $label);
        if (!$inDoc) {
            Stock::cancelDocument($outDoc, $userId, 'Montáž sa nedokončila');
            throw new RuntimeException('Príjemku sa nepodarilo založiť.');
        }

        if ($assembling) {
            $loc = $locationId > 0
                ? $locationId
                : Putaway::best($companyId, $warehouseId, $productId, $qty);
            if ($loc <= 0) {
                throw new RuntimeException(
                    'nenašla sa lokácia, kam hotovú sadu uložiť – vyberte ju ručne');
            }
            DB::insert('document_items', [
                'document_id' => $inDoc,
                'line_no'     => 1,
                'product_id'  => $productId,
                'location_id' => $loc,
                'quantity'    => $qty,
                'unit_id'     => Units::baseFor($productId),
                'unit_factor' => 1,
                'unit_price'  => $qty > 0 ? round($outValue / $qty, 4) : 0,
                'vat_rate'    => (float)$kit['vat_rate'],
                'line_total'  => round($outValue, 2),
                'note'        => 'Zmontovaná sada',
            ]);
        } else {
            /* Cena sady sa rozdelí medzi komponenty podľa ich podielu na
               hodnote zostavy. Keby sa komponenty prijali za svoju
               aktuálnu cenu, hodnota zásob by sa rozobraním zmenila. */
            $weights = [];
            $sum = 0.0;
            foreach ($comps as $c) {
                /* Cena sa berie zo skladu, na ktorom sa rozoberá – ten istý
                   tovar môže mať na inom sklade inú obstarávaciu cenu. */
                $cost = (float)DB::val(
                    'SELECT COALESCE(AVG(NULLIF(avg_price,0)),0) FROM stock_items
                      WHERE company_id = :c AND warehouse_id = :w AND product_id = :p',
                    ['c' => $companyId, 'w' => $warehouseId,
                     'p' => (int)$c['component_product_id']], 0.0
                );
                $w = $cost * (float)$c['quantity'];
                $weights[(int)$c['component_product_id']] = $w;
                $sum += $w;
            }

            $line = 1;
            $spent = 0.0;
            $last  = count($comps);
            foreach ($comps as $i => $c) {
                $pid  = (int)$c['component_product_id'];
                $cQty = round((float)$c['quantity'] * $qty, 3);
                /* Zaokrúhľovací zbytok dostane posledný riadok, aby sa
                   súčet presne rovnal hodnote rozobranej sady. */
                $share = $sum > 0 ? $weights[$pid] / $sum : 1 / max(1, $last);
                $val = ($i + 1 === $last)
                    ? round($outValue - $spent, 2)
                    : round($outValue * $share, 2);
                $spent += $val;

                $loc = Putaway::best($companyId, $warehouseId, $pid, $cQty);
                DB::insert('document_items', [
                    'document_id' => $inDoc,
                    'line_no'     => $line++,
                    'product_id'  => $pid,
                    'location_id' => $loc,
                    'quantity'    => $cQty,
                    'unit_id'     => Units::baseFor($pid),
                    'unit_factor' => 1,
                    'unit_price'  => $cQty > 0 ? round($val / $cQty, 4) : 0,
                    'vat_rate'    => (float)DB::val('SELECT vat_rate FROM products WHERE id = :p',
                                                    ['p' => $pid], 0),
                    'line_total'  => $val,
                    'note'        => 'Z rozobranej sady',
                ]);
            }
        }
        Stock::recalcDocument($inDoc);

        $r = Stock::postDocument($inDoc, $userId);
        if (!$r['ok']) {
            /* Príjem neprešiel – výdaj treba vrátiť, inak by zásoba
               komponentov zmizla bez toho, aby vznikla sada. */
            /* Transakcia vráti aj výdaj, stornovať ho netreba. */
            throw new RuntimeException((string)$r['message']);
        }

        $opId = DB::insert('kit_operations', [
            'company_id'    => $companyId,
            'warehouse_id'  => $warehouseId,
            'product_id'    => $productId,
            'quantity'      => $qty,
            'direction'     => $dir,
            'out_document_id' => $outDoc,
            'in_document_id'  => $inDoc,
            'total_value'   => round($outValue, 2),
            'note'          => mb_substr($note, 0, 200),
            'created_by'    => $userId,
        ]);

        Audit::log('PRODUCT', $productId, $assembling ? 'KIT_ASSEMBLE' : 'KIT_DISASSEMBLE',
                   $label . ' – ' . fmt_qty($qty), $companyId);

        $outNum = (string)DB::val('SELECT number FROM documents WHERE id = :d', ['d' => $outDoc], '');
        $inNum  = (string)DB::val('SELECT number FROM documents WHERE id = :d', ['d' => $inDoc], '');

        DB::commit();

        return [
            'ok' => true,
            'op_id'   => $opId,
            'out_doc' => $outDoc,
            'in_doc'  => $inDoc,
            'message' => ($assembling ? 'Zmontované ' : 'Rozobrané ') . fmt_qty($qty)
                . ' – výdajka <b>' . h($outNum) . '</b>, príjemka <b>' . h($inNum) . '</b>'
                . ' v hodnote ' . fmt_money($outValue) . ' EUR.',
        ];
        } catch (Throwable $e) {
            DB::rollback();
            AppErrors::note('Operácia so sadou zlyhala: ' . $e->getMessage(), 'src/kits.php');
            return ['ok' => false, 'message' =>
                ($assembling ? 'Montáž' : 'Rozobranie') . ' sa nepodarilo: ' . $e->getMessage()
                . ' Nič sa nezmenilo.'];
        }
    }

    /** Založí rozpracovaný doklad daného typu. */
    private static function makeDocument(int $companyId, int $warehouseId, string $type,
                                          int $userId, string $note): int
    {
        try {
            $series = Numbering::defaultSeriesId($companyId, $type);
            $number = Numbering::nextDocumentNumber($companyId, $series);
            return DB::insert('documents', [
                'company_id'   => $companyId,
                'doc_type'     => $type,
                'series_id'    => $series,
                'number'       => $number,
                'doc_date'     => date('Y-m-d'),
                'warehouse_id' => $warehouseId,
                'status'       => 'DRAFT',
                'note'         => mb_substr($note, 0, 255),
                'created_by'   => $userId,
            ]);
        } catch (Throwable $e) {
            AppErrors::note('Doklad montáže sa nepodarilo založiť: ' . $e->getMessage(),
                            'src/kits.php');
            return 0;
        }
    }

    /** História montáží – čo sa kedy zmontovalo a za akú hodnotu. */
    public static function operations(int $companyId, int $warehouseId = 0, int $limit = 100): array
    {
        $args = ['c' => $companyId];
        $sql = 'SELECT ko.*, p.code AS product_code, p.name AS product_name,
                       w.code AS wh_code, u.full_name AS author,
                       dout.number AS out_number, din.number AS in_number,
                       dout.status AS out_status, din.status AS in_status
                  FROM kit_operations ko
                  JOIN products p ON p.id = ko.product_id
                  LEFT JOIN warehouses w ON w.id = ko.warehouse_id
                  LEFT JOIN users u ON u.id = ko.created_by
                  LEFT JOIN documents dout ON dout.id = ko.out_document_id
                  LEFT JOIN documents din  ON din.id = ko.in_document_id
                 WHERE ko.company_id = :c';
        if ($warehouseId > 0) {
            $sql .= ' AND ko.warehouse_id = :w';
            $args['w'] = $warehouseId;
        } else {
            $sql .= wh_filter('ko.warehouse_id');
        }
        $sql .= ' ORDER BY ko.id DESC LIMIT ' . max(1, min(500, $limit));
        return DB::all($sql, $args);
    }
}
