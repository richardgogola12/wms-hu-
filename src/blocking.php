<?php
declare(strict_types=1);

/**
 * BLOKOVANÁ ZÁSOBA (karanténa)
 *
 * Tovar je fyzicky na sklade, ale vydať sa nesmie: čaká na reklamáciu,
 * je poškodený, po záruke alebo ho pozastavila kvalita.
 *
 * Prečo nie presun na „odkladaciu" lokáciu, ako sa to robí bez systému:
 * presun nikam nezapíše, prečo tovar odložili, kto to rozhodol a dokedy
 * to platí – a výdaju z tej lokácie nič nebráni. Blokovanie je oddelené
 * od umiestnenia: tovar zostáva tam, kde je, len sa z neho nedá brať.
 *
 * Množstvo sa drží na riadku zásoby (`stock_items`.`blocked_quantity`),
 * aby sa voľná zásoba dala spočítať jedným dotazom. Dôvod a história sú
 * v `stock_blocks` – ten riadok sa nikdy nemaže, len mení stav.
 *
 * Voľná zásoba = množstvo − rezervované − blokované.
 */
final class Blocking
{
    /** Dôvody blokovania. */
    public static function kinds(): array
    {
        return [
            'QUARANTINE' => 'Karanténa (čaká na posúdenie)',
            'DAMAGED'    => 'Poškodený tovar',
            'HOLD'       => 'Pozastavené kvalitou',
            'EXPIRED'    => 'Po dobe použiteľnosti',
            'RECALL'     => 'Stiahnutie z trhu',
        ];
    }

    public static function kindName(string $k): string
    {
        return self::kinds()[$k] ?? $k;
    }

    public static function statusName(string $s): string
    {
        return match ($s) {
            'ACTIVE'      => 'Blokované',
            'RELEASED'    => 'Uvoľnené',
            'WRITTEN_OFF' => 'Odpísané',
            default       => $s,
        };
    }

    public static function statusBadge(string $s): string
    {
        return match ($s) {
            'ACTIVE'      => 'st-draft',
            'RELEASED'    => 'st-posted',
            'WRITTEN_OFF' => 'st-cancelled',
            default       => 'st-draft',
        };
    }

    /**
     * Koľko sa z daného riadku zásoby dá ešte zablokovať.
     *
     * Rezervované kusy sa odpočítavajú: patria potvrdenému dokladu alebo
     * objednávke a zablokovať ich znamená, že by sa doklad nedal
     * zrealizovať. Kto chce zablokovať aj tie, musí najprv doklad zrušiť.
     */
    public static function blockable(int $companyId, int $warehouseId, int $productId,
                                     int $locationId, string $batch = ''): float
    {
        return (float)DB::val(
            'SELECT COALESCE(quantity - reserved_quantity - blocked_quantity, 0)
               FROM stock_items
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND location_id = :l AND batch_no = :b',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId,
             'l' => $locationId, 'b' => $batch],
            0.0
        );
    }

    /**
     * Zablokuje množstvo na konkrétnom riadku zásoby.
     *
     * @param array $in  product_id, location_id, batch_no, quantity, kind, reason
     * @return array{ok:bool,message:string,block_id?:int}
     */
    public static function block(int $companyId, int $warehouseId, array $in, int $userId): array
    {
        $pid   = (int)($in['product_id'] ?? 0);
        $loc   = (int)($in['location_id'] ?? 0);
        $batch = (string)($in['batch_no'] ?? '');
        $qty   = round((float)($in['quantity'] ?? 0), 3);
        $kind  = in_array((string)($in['kind'] ?? ''), array_keys(self::kinds()), true)
               ? (string)$in['kind'] : 'QUARANTINE';
        $reason = trim(mb_substr((string)($in['reason'] ?? ''), 0, 200));

        if (!$pid) {
            return ['ok' => false, 'message' => 'Vyberte skladovú kartu.'];
        }
        if ($qty <= 0) {
            return ['ok' => false, 'message' => 'Zadajte množstvo väčšie ako nula.'];
        }
        if ($reason === '') {
            return ['ok' => false, 'message' =>
                'Napíšte dôvod. Bez dôvodu nikto po týždni nevie, prečo tovar leží zablokovaný.'];
        }

        $free = self::blockable($companyId, $warehouseId, $pid, $loc, $batch);
        if ($qty > $free + 0.0000001) {
            return ['ok' => false, 'message' =>
                'Zablokovať sa dá najviac ' . fmt_qty($free) . ' – zvyšok je rezervovaný '
                . 'pre potvrdený doklad alebo už blokovaný.'];
        }

        DB::begin();
        try {
            $id = DB::insert('stock_blocks', [
                'company_id'   => $companyId,
                'warehouse_id' => $warehouseId,
                'product_id'   => $pid,
                'location_id'  => $loc,
                'batch_no'     => $batch,
                'quantity'     => $qty,
                'kind'         => $kind,
                'reason'       => $reason,
                'status'       => 'ACTIVE',
                /* Väzba na reklamáciu, keď blokovanie vzniklo z nej. */
                'claim_id'     => (int)($in['claim_id'] ?? 0) ?: null,
                'created_by'   => $userId,
            ]);
            self::sync($companyId, $warehouseId, $pid, $loc, $batch);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Blokovanie zlyhalo: ' . $e->getMessage()];
        }

        Audit::log('STOCK', $pid, 'BLOCK',
                   'Zablokované ' . fmt_qty($qty) . ' – ' . self::kindName($kind) . ': ' . $reason,
                   $companyId);
        return ['ok' => true, 'block_id' => $id,
                'message' => 'Zablokované ' . fmt_qty($qty) . '. Tovar zostáva na mieste, '
                           . 'ale do výdaja sa nedostane.'];
    }

    /** Uvoľní blokovanie – tovar sa vráti medzi voľnú zásobu. */
    public static function release(int $blockId, int $userId, string $note = ''): array
    {
        /* own_row() overí, že blokovanie patrí prihlásenej spoločnosti.
           Bez toho sa dalo cez upravenú požiadavku odpísať zásoby cudzej
           firmy – aj s výdajkou z jej číselného radu. */
        try {
            $b = own_row('stock_blocks', $blockId);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        if ((string)$b['status'] !== 'ACTIVE') {
            return ['ok' => false, 'message' => 'Toto blokovanie je už uzavreté ('
                . mb_strtolower(self::statusName((string)$b['status'])) . ').'];
        }

        DB::begin();
        try {
            DB::q("UPDATE stock_blocks
                      SET status = 'RELEASED', closed_by = :u, closed_at = NOW(), close_note = :n
                    WHERE id = :i",
                  ['u' => $userId, 'n' => mb_substr($note, 0, 200), 'i' => $blockId]);
            self::sync((int)$b['company_id'], (int)$b['warehouse_id'], (int)$b['product_id'],
                       (int)$b['location_id'], (string)$b['batch_no']);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Uvoľnenie zlyhalo: ' . $e->getMessage()];
        }

        Audit::log('STOCK', (int)$b['product_id'], 'UNBLOCK',
                   'Uvoľnené ' . fmt_qty((float)$b['quantity'])
                   . ($note !== '' ? ' – ' . $note : ''), (int)$b['company_id']);
        return ['ok' => true, 'message' => 'Blokovanie bolo uvoľnené, tovar je opäť voľný.'];
    }

    /**
     * Odpíše blokovaný tovar zo skladu.
     *
     * Odpis nie je iba zmena stavu – tovar musí zo skladu odísť dokladom,
     * inak by zásoba nesúhlasila a nemal by sa ako zaúčtovať. Preto sa
     * založí výdajka a rovno sa na nej zásoba potvrdí (rezervuje), aby ju
     * medzitým nikto nevydal. Realizáciu robí obsluha na doklade – tam
     * sa robí aj kontrola uzávierky obdobia.
     */
    public static function writeOff(int $blockId, int $userId): array
    {
        /* own_row() overí, že blokovanie patrí prihlásenej spoločnosti.
           Bez toho sa dalo cez upravenú požiadavku odpísať zásoby cudzej
           firmy – aj s výdajkou z jej číselného radu. */
        try {
            $b = own_row('stock_blocks', $blockId);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        if ((string)$b['status'] !== 'ACTIVE') {
            return ['ok' => false, 'message' => 'Toto blokovanie je už uzavreté.'];
        }

        $cid = (int)$b['company_id'];
        $wh  = (int)$b['warehouse_id'];
        $pid = (int)$b['product_id'];
        $qty = (float)$b['quantity'];

        DB::begin();
        try {
            /* Blokovanie sa uvoľní ako prvé – inak by si doklad sám sebe
               zahatal cestu kontrolou „množstvo je blokované". */
            DB::q("UPDATE stock_blocks SET status = 'WRITTEN_OFF', closed_by = :u,
                          closed_at = NOW(), close_note = 'Odpis výdajkou'
                    WHERE id = :i", ['u' => $userId, 'i' => $blockId]);
            self::sync($cid, $wh, $pid, (int)$b['location_id'], (string)$b['batch_no']);

            $series = Numbering::defaultSeriesId($cid, 'VY');
            $number = Numbering::nextDocumentNumber($cid, $series);
            $avg    = (float)DB::val(
                'SELECT avg_price FROM stock_items
                  WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                    AND location_id = :l AND batch_no = :b',
                ['c' => $cid, 'w' => $wh, 'p' => $pid,
                 'l' => (int)$b['location_id'], 'b' => (string)$b['batch_no']], 0.0);

            $docId = DB::insert('documents', [
                'company_id'   => $cid,
                'doc_type'     => 'VY',
                'series_id'    => $series,
                'number'       => $number,
                'doc_date'     => date('Y-m-d'),
                'warehouse_id' => $wh,
                'status'       => 'DRAFT',
                'note'         => 'Odpis blokovaného tovaru – ' . self::kindName((string)$b['kind'])
                                . ': ' . (string)$b['reason'],
                'created_by'   => $userId,
            ]);
            DB::insert('document_items', [
                'document_id' => $docId,
                'line_no'     => 1,
                'product_id'  => $pid,
                'location_id' => (int)$b['location_id'],
                'batch_no'    => (string)$b['batch_no'],
                'quantity'    => $qty,
                'unit_id'     => Units::baseFor($pid),
                'unit_factor' => 1,
                'unit_price'  => $avg,
                'vat_rate'    => (float)DB::val('SELECT vat_rate FROM products WHERE id = :p',
                                                ['p' => $pid], 0),
                'line_total'  => round($qty * $avg, 2),
                'note'        => 'Odpis blokovaného tovaru',
            ]);
            Stock::recalcDocument($docId);
            DB::q('UPDATE stock_blocks SET document_id = :d WHERE id = :i',
                  ['d' => $docId, 'i' => $blockId]);

            /* Zásobu treba podržať ešte v tej istej transakcii, v ktorej
               sa karanténa uzavrela. Kedysi sa rezervovalo až za
               commitom: medzi uzavretím karantény a odložením zásoby bol
               poškodený tovar voľný a `pickLocations()` ho normálne
               ponúkol ďalšiemu odberateľovi. */
            DB::q('UPDATE documents SET status = :s WHERE id = :i',
                  ['s' => 'CONFIRMED', 'i' => $docId]);
            Stock::reserveDocument($docId);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Odpis sa nepodarilo pripraviť: ' . $e->getMessage()];
        }

        Audit::log('STOCK', $pid, 'WRITEOFF',
                   'Odpis blokovaného tovaru ' . fmt_qty($qty) . ' výdajkou ' . $number, $cid);
        return ['ok' => true, 'doc_id' => $docId,
                'message' => 'Pripravená výdajka <b>' . h($number) . '</b> na odpis '
                           . fmt_qty($qty) . '. Zostáva ju zrealizovať.'];
    }

    /**
     * Dopočíta blokované množstvo na riadku zásoby zo živých blokovaní.
     *
     * Je to jediné miesto, ktoré `blocked_quantity` zapisuje – súčet sa
     * tak nikdy nerozíde s dôvodmi, hoci by blokovaní bolo na jednom
     * riadku viac.
     */
    public static function sync(int $companyId, int $warehouseId, int $productId,
                                int $locationId, string $batch = ''): void
    {
        $sum = (float)DB::val(
            "SELECT COALESCE(SUM(quantity),0) FROM stock_blocks
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND location_id = :l AND batch_no = :b AND status = 'ACTIVE'",
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId,
             'l' => $locationId, 'b' => $batch],
            0.0
        );
        DB::q(
            'UPDATE stock_items SET blocked_quantity = :q
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                AND location_id = :l AND batch_no = :b',
            ['q' => $sum, 'c' => $companyId, 'w' => $warehouseId, 'p' => $productId,
             'l' => $locationId, 'b' => $batch]
        );
    }

    /** Koľko je na sklade blokované – pre prehľady. */
    public static function blocked(int $companyId, int $warehouseId, int $productId): float
    {
        return (float)DB::val(
            'SELECT COALESCE(SUM(blocked_quantity),0) FROM stock_items
              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId],
            0.0
        );
    }

    /** Živé blokovania na karte – ukazuje sa na karte tovaru. */
    public static function forProduct(int $companyId, int $productId): array
    {
        return DB::all(
            "SELECT sb.*, l.code AS location_code, w.name AS warehouse_name
               FROM stock_blocks sb
               LEFT JOIN locations  l ON l.id = sb.location_id
               LEFT JOIN warehouses w ON w.id = sb.warehouse_id
              WHERE sb.company_id = :c AND sb.product_id = :p AND sb.status = 'ACTIVE'
              ORDER BY sb.created_at DESC",
            ['c' => $companyId, 'p' => $productId]
        );
    }
}
