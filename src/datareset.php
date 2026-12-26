<?php
declare(strict_types=1);

/**
 * Vymazanie a reset dát skladu.
 *
 * Nástroj pre správcu (právo data.reset): vynulovať zásoby, vymazať
 * doklady a pohyby skladu „načisto", inventúry, objednávky, nepoužité
 * lokácie a zariadenia skenerov. Číselníky spoločnosti (tovar, partneri,
 * ceny, používatelia) zostávajú.
 *
 * Každé spustenie:
 *  - pracuje len s jedným skladom vybranej spoločnosti,
 *  - vyžaduje opísanie kódu skladu,
 *  - pred zmenou uloží zálohu celej databázy do storage/backups,
 *  - beží v jednej transakcii (buď prejde všetko, alebo nič),
 *  - zapíše sa do auditného denníka s počtami.
 */
final class DataReset
{
    /** Voľby v poradí, v akom sa vykonávajú. */
    public const SCOPES = [
        'zero'      => ['Vynulovať zásoby',
                        'Celý stav skladu sa odpíše dokladom inventúrneho manka. Doklady, pohyby a história zostanú – '
                        . 'v systéme je vidieť, kedy a kto sklad vynuloval.'],
        'wipe'      => ['Vymazať doklady, pohyby a zásoby',
                        'Čistý štart skladu: zmažú sa všetky doklady skladu (aj prevodky z neho a doň), pohyby, zásoby, '
                        . 'FIFO vrstvy, sériové čísla, blokácie, palety, vlny, zásielky a reklamácie skladu. Nedá sa vrátiť.'],
        'inv'       => ['Vymazať inventúry', 'Všetky inventúry skladu aj s napočítanými položkami.'],
        'orders'    => ['Vymazať objednávky', 'Objednávky u dodávateľov aj od odberateľov na tento sklad.'],
        'locations' => ['Vymazať lokácie', 'Regály skladu, na ktorých nie je zásoba ani pohyb. Pri tovare sa zruší predvolená lokácia.'],
        'devices'   => ['Vymazať zariadenia skenerov', 'Zaregistrované čítačky a prehliadače skladu – pri ďalšom prihlásení sa zaregistrujú znova.'],
        /* celá spoločnosť – karty sú spoločné pre všetky sklady */
        'products'  => ['Vymazať skladové karty',
                        'Celá spoločnosť: zmažú sa karty tovaru, na ktoré nič neukazuje na žiadnom sklade (doklad, pohyb, '
                        . 'objednávka, inventúra, zásoba, reklamácia) – aj s EAN kódmi, cenami, cenníkmi a prepočtami. '
                        . 'Zvoľte spolu s „Vymazať doklady…“, inventúrami a objednávkami a zmažú sa aj karty uvoľnené z tohto skladu.'],
        'products_off' => ['Deaktivovať zvyšné použité karty',
                        'Celá spoločnosť: karty, ktoré sa vymazať nedajú (majú históriu), sa skryjú z ponúk. História zostane.'],
        'categories' => ['Vymazať kategórie tovaru',
                        'Celá spoločnosť: zmažú sa všetky kategórie aj podkategórie. Karty, ktoré zostanú, budú bez kategórie '
                        . '(tovar ani jeho história sa nemažú).'],
    ];

    /** Voľby, ktoré sa týkajú celej spoločnosti, nie len vybraného skladu. */
    public const COMPANY_SCOPES = ['products', 'products_off', 'categories'];

    /** Čo by sa zmazalo – počty pre náhľad. */
    public static function preview(int $cid, int $wid): array
    {
        $p = ['c' => $cid, 'w' => $wid];
        $n = static fn(string $sql, array $par = []) => (int)DB::val($sql, $par ?: $p, 0);
        $docW = '(warehouse_id = :w OR target_warehouse_id = :w2)';
        return [
            'stock_rows'   => $n('SELECT COUNT(*) FROM stock_items WHERE company_id = :c AND warehouse_id = :w AND quantity <> 0'),
            'stock_qty'    => (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM stock_items WHERE company_id = :c AND warehouse_id = :w', $p, 0),
            'stock_value'  => (float)DB::val('SELECT COALESCE(SUM(quantity * avg_price),0) FROM stock_items WHERE company_id = :c AND warehouse_id = :w', $p, 0),
            'reserved'     => (float)DB::val('SELECT COALESCE(SUM(reserved_quantity),0) FROM stock_items WHERE company_id = :c AND warehouse_id = :w', $p, 0),
            'blocked'      => (float)DB::val('SELECT COALESCE(SUM(blocked_quantity),0) FROM stock_items WHERE company_id = :c AND warehouse_id = :w', $p, 0),
            'documents'    => $n("SELECT COUNT(*) FROM documents WHERE company_id = :c AND $docW", $p + ['w2' => $wid]),
            'movements'    => $n('SELECT COUNT(*) FROM stock_movements WHERE company_id = :c AND warehouse_id = :w'),
            'inventories'  => $n('SELECT COUNT(*) FROM inventories WHERE company_id = :c AND warehouse_id = :w'),
            'orders'       => $n('SELECT COUNT(*) FROM orders WHERE company_id = :c AND warehouse_id = :w'),
            'locations'    => $n('SELECT COUNT(*) FROM locations WHERE warehouse_id = :w', ['w' => $wid]),
            'devices'      => $n('SELECT COUNT(*) FROM scanner_devices WHERE warehouse_id = :w', ['w' => $wid]),
            'products'     => $n('SELECT COUNT(*) FROM products WHERE company_id = :c', ['c' => $cid]),
            'categories'   => $n('SELECT COUNT(*) FROM product_categories WHERE company_id = :c', ['c' => $cid]),
            'products_free' => $n('SELECT COUNT(*) FROM products p WHERE p.company_id = :c AND ' . self::unusedSql(), ['c' => $cid]),
        ];
    }

    /**
     * Spustí vybrané voľby.
     * @param string[] $scopes kľúče zo SCOPES
     * @return array{ok:bool, message:string, backup?:string}
     */
    public static function run(int $cid, int $wid, array $scopes, int $uid): array
    {
        $wh = DB::one('SELECT * FROM warehouses WHERE id = :w AND company_id = :c', ['w' => $wid, 'c' => $cid]);
        if (!$wh) {
            return ['ok' => false, 'message' => 'Sklad nepatrí tejto spoločnosti.'];
        }
        $scopes = array_values(array_intersect(array_keys(self::SCOPES), $scopes));
        if (!$scopes) {
            return ['ok' => false, 'message' => 'Vyberte, čo sa má vymazať.'];
        }
        if (in_array('zero', $scopes, true) && in_array('wipe', $scopes, true)) {
            $scopes = array_values(array_diff($scopes, ['zero']));   // vymazanie zásob obsahuje aj vynulovanie
        }

        /* záloha pred zmenou – bez nej sa nič nemaže */
        try {
            $backup = Updater::backupDatabase('reset-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$wh['code']));
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Záloha databázy sa nepodarila, nič sa nezmenilo: ' . $e->getMessage()];
        }

        $done = [];
        DB::begin();
        try {
            foreach ($scopes as $sc) {
                $done[] = match ($sc) {
                    'zero'      => self::zero($cid, $wid, $uid),
                    'wipe'      => self::wipe($cid, $wid),
                    'inv'       => self::inventories($cid, $wid),
                    'orders'    => self::orders($cid, $wid),
                    'locations' => self::locations($cid, $wid),
                    'devices'   => 'zariadenia skenerov: ' . DB::q('DELETE FROM scanner_devices WHERE warehouse_id = :w',
                                                                   ['w' => $wid])->rowCount(),
                    'products'  => self::products($cid),
                    'products_off' => 'deaktivované použité karty: ' . DB::q(
                        'UPDATE products SET is_active = 0 WHERE company_id = :c AND is_active = 1', ['c' => $cid])->rowCount(),
                    'categories' => self::categories($cid),
                };
            }
            Audit::log('SYSTEM', $wid, 'DATA_RESET', 'Sklad ' . $wh['code'] . ' – ' . implode('; ', $done)
                       . ' · záloha ' . basename($backup), $cid);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Nič sa nezmenilo: ' . $e->getMessage(), 'backup' => basename($backup)];
        }
        return ['ok' => true, 'message' => 'Sklad ' . $wh['code'] . ': ' . implode(', ', $done) . '.',
                'backup' => basename($backup)];
    }

    /** Vynulovanie zásob dokladom inventúrneho manka (história zostane). */
    private static function zero(int $cid, int $wid, int $uid): string
    {
        $p = ['c' => $cid, 'w' => $wid];
        $res = DB::all(
            'SELECT d.number, d.doc_type FROM documents d
              WHERE d.company_id = :c AND d.warehouse_id = :w AND d.status = \'CONFIRMED\' LIMIT 6', $p);
        if ((float)DB::val('SELECT COALESCE(SUM(reserved_quantity),0) FROM stock_items WHERE company_id = :c AND warehouse_id = :w', $p, 0) > 0) {
            throw new RuntimeException('Časť zásoby je odložená pre potvrdené doklady ('
                . implode(', ', array_map(static fn($r) => $r['number'], $res)) . '). Dokončite ich alebo vráťte '
                . 'do rozpracovania – alebo zvoľte „Vymazať doklady, pohyby a zásoby".');
        }
        if ((float)DB::val('SELECT COALESCE(SUM(blocked_quantity),0) FROM stock_items WHERE company_id = :c AND warehouse_id = :w', $p, 0) > 0) {
            throw new RuntimeException('Časť zásoby je blokovaná (karanténa). Najprv blokovanie uvoľnite v Sklad → Blokovaná zásoba.');
        }
        $rows = DB::all(
            'SELECT si.*, p.unit_id FROM stock_items si JOIN products p ON p.id = si.product_id
              WHERE si.company_id = :c AND si.warehouse_id = :w AND si.quantity > 0
              ORDER BY si.location_id, si.product_id', $p);
        if (!$rows) {
            return 'zásoby: nebolo čo vynulovať';
        }
        $seriesId = Numbering::defaultSeriesId($cid, 'IM');
        $number   = Numbering::nextDocumentNumber($cid, $seriesId);
        $docId = DB::insert('documents', [
            'company_id' => $cid, 'doc_type' => 'IM', 'series_id' => $seriesId, 'number' => $number,
            'doc_date' => date('Y-m-d'), 'warehouse_id' => $wid, 'status' => 'DRAFT',
            'reference' => 'Vynulovanie zásob', 'note' => 'Vynulovanie zásob skladu (Správa → Vymazanie a reset dát)',
            'created_by' => $uid,
        ]);
        $line = 1;
        foreach ($rows as $r) {
            $q = (float)$r['quantity'];
            DB::insert('document_items', [
                'document_id' => $docId, 'line_no' => $line++, 'product_id' => (int)$r['product_id'],
                'location_id' => (int)$r['location_id'], 'batch_no' => (string)$r['batch_no'], 'quantity' => $q,
                'unit_id' => (int)$r['unit_id'], 'unit_price' => (float)$r['avg_price'],
                'line_total' => round($q * (float)$r['avg_price'], 2), 'note' => 'Vynulovanie zásob',
            ]);
        }
        Stock::recalcDocument($docId);
        $post = Stock::postDocument($docId, $uid);
        if (!$post['ok']) {
            throw new RuntimeException('Doklad ' . $number . ' sa nepodarilo realizovať: ' . strip_tags((string)$post['message']));
        }
        return 'zásoby vynulované dokladom ' . $number . ' (' . count($rows) . ' riadkov)';
    }

    /** Čistý štart: doklady, pohyby, zásoby a všetko, čo na nich visí. */
    private static function wipe(int $cid, int $wid): string
    {
        $p = ['c' => $cid, 'w' => $wid];
        $docIds = array_map('intval', array_column(DB::all(
            'SELECT id FROM documents WHERE company_id = :c AND (warehouse_id = :w OR target_warehouse_id = :w2)',
            $p + ['w2' => $wid]), 'id'));
        $cnt = [];
        if ($docIds) {
            foreach (array_chunk($docIds, 500) as $chunk) {
                $in = implode(',', $chunk);
                DB::q("DELETE FROM attachments WHERE company_id = :c AND entity = 'DOCUMENT' AND entity_id IN ($in)", ['c' => $cid]);
                DB::q("DELETE FROM comments WHERE company_id = :c AND entity = 'DOCUMENT' AND entity_id IN ($in)", ['c' => $cid]);
                DB::q("UPDATE documents SET source_document_id = NULL WHERE source_document_id IN ($in)");
            }
        }
        $cnt['zásielky']     = self::del('DELETE FROM shipments WHERE company_id = :c AND warehouse_id = :w', $p);
        $cnt['palety']       = self::del('DELETE FROM pallets WHERE company_id = :c AND warehouse_id = :w', $p);
        $cnt['reklamácie']   = self::del('DELETE FROM claims WHERE company_id = :c AND warehouse_id = :w', $p);
        $cnt['blokácie']     = self::del('DELETE FROM stock_blocks WHERE company_id = :c AND warehouse_id = :w', $p);
        $cnt['montáže']      = self::del('DELETE FROM kit_operations WHERE company_id = :c AND warehouse_id = :w', $p);
        $cnt['sériové čísla'] = self::del('DELETE FROM serial_numbers WHERE company_id = :c AND warehouse_id = :w', $p);
        $cnt['doklady']      = 0;
        foreach (array_chunk($docIds, 500) as $chunk) {
            $cnt['doklady'] += DB::q('DELETE FROM documents WHERE id IN (' . implode(',', $chunk) . ')')->rowCount();
        }
        $cnt['vlny']         = self::del('DELETE FROM pick_waves WHERE warehouse_id = :w', ['w' => $wid]);
        $cnt['pohyby']       = self::del('DELETE FROM stock_movements WHERE company_id = :c AND warehouse_id = :w', $p);
        self::del('DELETE FROM stock_layers WHERE company_id = :c AND warehouse_id = :w', $p);
        $cnt['zásoby']       = self::del('DELETE FROM stock_items WHERE company_id = :c AND warehouse_id = :w', $p);
        $out = [];
        foreach ($cnt as $k => $v) {
            if ($v > 0 || in_array($k, ['doklady', 'pohyby', 'zásoby'], true)) {
                $out[] = $k . ' ' . $v;
            }
        }
        return 'vymazané ' . implode(', ', $out);
    }

    private static function inventories(int $cid, int $wid): string
    {
        return 'inventúry: ' . self::del('DELETE FROM inventories WHERE company_id = :c AND warehouse_id = :w',
                                         ['c' => $cid, 'w' => $wid]);
    }

    private static function orders(int $cid, int $wid): string
    {
        $ids = array_map('intval', array_column(DB::all('SELECT id FROM orders WHERE company_id = :c AND warehouse_id = :w',
                                                        ['c' => $cid, 'w' => $wid]), 'id'));
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            DB::q("DELETE FROM attachments WHERE company_id = :c AND entity = 'ORDER' AND entity_id IN ($in)", ['c' => $cid]);
            DB::q("DELETE FROM comments WHERE company_id = :c AND entity = 'ORDER' AND entity_id IN ($in)", ['c' => $cid]);
        }
        return 'objednávky: ' . self::del('DELETE FROM orders WHERE company_id = :c AND warehouse_id = :w',
                                          ['c' => $cid, 'w' => $wid]);
    }

    /** Lokácie bez zásoby a bez pohybov (po vymazaní pohybov všetky). */
    private static function locations(int $cid, int $wid): string
    {
        $free = array_map('intval', array_column(DB::all(
            'SELECT l.id FROM locations l
              WHERE l.warehouse_id = :w
                AND NOT EXISTS (SELECT 1 FROM stock_items si WHERE si.location_id = l.id AND si.quantity <> 0)
                AND NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.location_id = l.id)
                AND NOT EXISTS (SELECT 1 FROM document_items di WHERE di.location_id = l.id OR di.target_location_id = l.id)',
            ['w' => $wid]), 'id'));
        $total = (int)DB::val('SELECT COUNT(*) FROM locations WHERE warehouse_id = :w', ['w' => $wid], 0);
        $n = 0;
        foreach (array_chunk($free, 500) as $chunk) {
            $in = implode(',', $chunk);
            DB::q("UPDATE products SET default_location_id = NULL WHERE company_id = :c AND default_location_id IN ($in)", ['c' => $cid]);
            DB::q("DELETE FROM stock_items WHERE warehouse_id = :w AND location_id IN ($in) AND quantity = 0", ['w' => $wid]);
            $n += DB::q("DELETE FROM locations WHERE id IN ($in)")->rowCount();
        }
        $kept = $total - $n;
        return 'lokácie: ' . $n . ($kept > 0 ? ' (ponechaných ' . $kept . ' s pohybmi alebo zásobou)' : '');
    }

    /** Podmienka „na kartu p nič neukazuje" (tabuľky, ktoré mazanie karty nedovolia). */
    private static function unusedSql(): string
    {
        return 'NOT EXISTS (SELECT 1 FROM document_items x WHERE x.product_id = p.id)
            AND NOT EXISTS (SELECT 1 FROM stock_movements x WHERE x.product_id = p.id)
            AND NOT EXISTS (SELECT 1 FROM order_items x WHERE x.product_id = p.id)
            AND NOT EXISTS (SELECT 1 FROM inventory_items x WHERE x.product_id = p.id)
            AND NOT EXISTS (SELECT 1 FROM stock_layers x WHERE x.product_id = p.id)
            AND NOT EXISTS (SELECT 1 FROM claim_items x WHERE x.product_id = p.id)
            AND NOT EXISTS (SELECT 1 FROM stock_items x WHERE x.product_id = p.id
                              AND (x.quantity <> 0 OR x.reserved_quantity <> 0 OR x.blocked_quantity <> 0))';
    }

    /** Karty bez väzieb – zmažú sa aj s EAN, cenami a ďalším, čo na nich visí (cudzie kľúče CASCADE). */
    private static function products(int $cid): string
    {
        $ids = array_map('intval', array_column(DB::all(
            'SELECT p.id FROM products p WHERE p.company_id = :c AND ' . self::unusedSql(), ['c' => $cid]), 'id'));
        $n = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            DB::q("DELETE FROM attachments WHERE company_id = :c AND entity = 'PRODUCT' AND entity_id IN ($in)", ['c' => $cid]);
            DB::q("DELETE FROM comments WHERE company_id = :c AND entity = 'PRODUCT' AND entity_id IN ($in)", ['c' => $cid]);
            DB::q("DELETE FROM stock_items WHERE product_id IN ($in)");     // len prázdne riadky (podmienka vyššie)
            $n += DB::q("DELETE FROM products WHERE company_id = :c AND id IN ($in)", ['c' => $cid])->rowCount();
        }
        $left = (int)DB::val('SELECT COUNT(*) FROM products WHERE company_id = :c', ['c' => $cid], 0);
        return 'skladové karty: ' . $n . ($left > 0 ? ' (ponechaných ' . $left . ' s históriou)' : '');
    }

    /** Všetky kategórie spoločnosti; kartám sa kategória vyprázdni. */
    private static function categories(int $cid): string
    {
        $cards = DB::q('UPDATE products SET category_id = NULL WHERE company_id = :c AND category_id IS NOT NULL',
                       ['c' => $cid])->rowCount();
        DB::q('UPDATE product_categories SET parent_id = NULL WHERE company_id = :c', ['c' => $cid]);
        $n = DB::q('DELETE FROM product_categories WHERE company_id = :c', ['c' => $cid])->rowCount();
        return 'kategórie: ' . $n . ($cards > 0 ? ' (' . $cards . ' kariet je bez kategórie)' : '');
    }

    private static function del(string $sql, array $p): int
    {
        return DB::q($sql, $p)->rowCount();
    }
}
