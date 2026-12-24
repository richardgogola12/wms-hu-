<?php
declare(strict_types=1);

/**
 * REKLAMÁCIE A VRATKY
 *
 * Reklamácia nie je doklad – je to prípad, ktorý trvá. Tovar príde,
 * leží, niekto ho posúdi a až potom sa rozhodne, čo s ním. Preto je
 * oddelená od dokladov a drží ich pohromade:
 *
 *   prijatie   → vratka od odberateľa (VO) prinesie tovar na sklad
 *   posúdenie  → tovar je zablokovaný, nikto ho omylom nevydá
 *   vybavenie  → podľa výsledku:
 *                  uznaná a tovar je v poriadku → uvoľní sa do zásoby
 *                  uznaná a tovar je zničený    → odpis výdajkou
 *                  vracia sa dodávateľovi       → vratka dodávateľovi (VD)
 *                  zamietnutá                   → späť odberateľovi (VY)
 *
 * Kľúčová vec, ktorú systém musí zabezpečiť: reklamovaný tovar nesmie
 * byť medzi tým, čo sa dá predať. Rieši sa to blokovaním zásoby –
 * tovar zostane na mieste, ale do výdaja ani vychystávania sa
 * nedostane. Bez toho sa poškodený tovar skôr či neskôr vydá
 * zákazníkovi a reklamácia sa vráti druhý raz.
 *
 * Reklamácia dodávateľovi (kind = SUPPLIER) ide opačne: tovar je už
 * na sklade, zablokuje sa a odchádza vratkou dodávateľovi.
 */
final class Claims
{
    public static function kinds(): array
    {
        return [
            'CUSTOMER' => 'Od odberateľa',
            'SUPPLIER' => 'Dodávateľovi',
        ];
    }

    public static function statuses(): array
    {
        return [
            'NEW'       => 'Prijatá',
            'REVIEW'    => 'Posudzuje sa',
            'APPROVED'  => 'Uznaná',
            'REJECTED'  => 'Zamietnutá',
            'CLOSED'    => 'Vybavená',
            'CANCELLED' => 'Zrušená',
        ];
    }

    public static function resolutions(): array
    {
        return [
            ''            => '—',
            'STOCK'       => 'Vrátené do zásoby',
            'WRITE_OFF'   => 'Odpísané',
            'TO_SUPPLIER' => 'Poslané dodávateľovi',
            'TO_CUSTOMER' => 'Vrátené odberateľovi',
            'CREDIT'      => 'Dobropis bez tovaru',
            'REPAIR'      => 'Oprava',
            'REPLACE'     => 'Výmena',
        ];
    }

    public static function statusName(string $s): string
    {
        return self::statuses()[$s] ?? $s;
    }

    public static function statusBadge(string $s): string
    {
        return match ($s) {
            'NEW'       => 'st-draft',
            'REVIEW'    => 'st-confirmed',
            'APPROVED'  => 'st-posted',
            'REJECTED'  => 'st-cancelled',
            'CLOSED'    => 'st-posted',
            'CANCELLED' => 'st-cancelled',
            default     => 'st-draft',
        };
    }

    public static function get(int $id): ?array
    {
        return DB::one(
            'SELECT c.*, p.name AS partner_name, p.code AS partner_code,
                    w.name AS warehouse_name, w.code AS warehouse_code,
                    u.full_name AS author, ru.full_name AS closer
               FROM claims c
               LEFT JOIN partners   p  ON p.id = c.partner_id
               LEFT JOIN warehouses w  ON w.id = c.warehouse_id
               LEFT JOIN users      u  ON u.id = c.created_by
               LEFT JOIN users      ru ON ru.id = c.closed_by
              WHERE c.id = :i',
            ['i' => $id]
        );
    }

    public static function items(int $claimId): array
    {
        return DB::all(
            'SELECT ci.*, p.code AS product_code, p.name AS product_name,
                    un.code AS unit_code, l.code AS location_code
               FROM claim_items ci
               JOIN products p ON p.id = ci.product_id
               LEFT JOIN units     un ON un.id = p.unit_id
               LEFT JOIN locations l  ON l.id = ci.location_id
              WHERE ci.claim_id = :c
              ORDER BY ci.line_no, ci.id',
            ['c' => $claimId]
        );
    }

    /** Doklady, ktoré k reklamácii vznikli. */
    public static function documents(int $claimId): array
    {
        return DB::all(
            'SELECT d.id, d.doc_type, d.number, d.doc_date, d.status, d.total_value
               FROM documents d
              WHERE d.claim_id = :c
              ORDER BY d.id',
            ['c' => $claimId]
        );
    }

    /**
     * Nová reklamácia.
     *
     * Číslo sa tvorí z roku a poradia v roku – reklamácia 2026/14 je
     * zrozumiteľnejšia než poradové číslo od začiatku prevádzky, a tak
     * sa o nej aj hovorí po telefóne.
     */
    public static function create(int $companyId, array $in, int $userId): array
    {
        $kind = (string)($in['kind'] ?? 'CUSTOMER');
        if (!isset(self::kinds()[$kind])) {
            $kind = 'CUSTOMER';
        }
        $partner = (int)($in['partner_id'] ?? 0);
        $wh      = (int)($in['warehouse_id'] ?? 0);
        $reason  = trim(mb_substr((string)($in['reason'] ?? ''), 0, 200));

        if (!$partner) {
            return ['ok' => false, 'message' => $kind === 'CUSTOMER'
                ? 'Vyberte odberateľa, ktorý tovar reklamuje.'
                : 'Vyberte dodávateľa, ktorému sa reklamuje.'];
        }
        if (!$wh) {
            return ['ok' => false, 'message' => 'Vyberte sklad, ktorý reklamáciu rieši.'];
        }
        if (!Auth::canWarehouse($wh)) {
            return ['ok' => false, 'message' => 'Na tento sklad nemáte prístup.'];
        }
        if ($reason === '') {
            return ['ok' => false, 'message' =>
                'Napíšte, čo odberateľ vytýka. Bez toho sa reklamácia po týždni nedá posúdiť.'];
        }

        /* Číslo sa odvodzuje z MAX()+1. Pri súbehu dostanú dvaja
           to isté a unikátny kľúč druhý zápis odmietne – vtedy sa
           to jednoducho skúsi znova, namiesto chyby 500. */
        $id = retry_unique(static function () use ($companyId, $kind, $partner, $wh, $reason, $in, $userId) {
            $year = (int)date('Y');
            $seq  = (int)DB::val(
                'SELECT COALESCE(MAX(year_seq),0) + 1 FROM claims
                  WHERE company_id = :c AND year_part = :y',
                ['c' => $companyId, 'y' => $year],
                1
            );

            $newId = DB::insert('claims', [
                'company_id'   => $companyId,
                'number'       => $year . '/' . str_pad((string)$seq, 3, '0', STR_PAD_LEFT),
                'year_part'    => $year,
                'year_seq'     => $seq,
                'kind'         => $kind,
                'partner_id'   => $partner,
                'warehouse_id' => $wh,
                'status'       => 'NEW',
                'reason'       => $reason,
                'claim_date'   => (string)($in['claim_date'] ?? date('Y-m-d')),
                'ext_number'   => mb_substr((string)($in['ext_number'] ?? ''), 0, 40),
                'note'         => mb_substr((string)($in['note'] ?? ''), 0, 500),
                'created_by'   => $userId,
            ]);
            return $newId;
        });

        Audit::log('CLAIM', $id, 'CREATE', 'Reklamácia založená: ' . $reason, $companyId);
        return ['ok' => true, 'id' => $id,
                'message' => 'Reklamácia je založená. Doplňte položky a potom tovar prevezmite.'];
    }

    /** Pridá položku. Množstvo je v evidenčných jednotkách. */
    public static function addItem(int $claimId, array $in): array
    {
        $c = self::get($claimId);
        if (!$c) {
            return ['ok' => false, 'message' => 'Reklamácia neexistuje.'];
        }
        if (!in_array((string)$c['status'], ['NEW', 'REVIEW'], true)) {
            return ['ok' => false, 'message' =>
                'Do vybavenej reklamácie sa položky nepridávajú. Založte novú.'];
        }
        $pid = (int)($in['product_id'] ?? 0);
        $qty = round((float)($in['quantity'] ?? 0), 3);
        if (!$pid || $qty <= 0) {
            return ['ok' => false, 'message' => 'Vyberte tovar a zadajte množstvo.'];
        }

        $line = (int)DB::val('SELECT COALESCE(MAX(line_no),0) + 1 FROM claim_items WHERE claim_id = :c',
                             ['c' => $claimId], 1);
        DB::insert('claim_items', [
            'claim_id'    => $claimId,
            'line_no'     => $line,
            'product_id'  => $pid,
            'location_id' => (int)($in['location_id'] ?? 0),
            'batch_no'    => mb_substr((string)($in['batch_no'] ?? ''), 0, 50),
            'quantity'    => $qty,
            'unit_price'  => round((float)($in['unit_price'] ?? 0), 4),
            'defect'      => mb_substr((string)($in['defect'] ?? ''), 0, 200),
        ]);
        self::recalc($claimId);
        return ['ok' => true, 'message' => 'Položka pridaná.'];
    }

    public static function delItem(int $claimId, int $itemId): array
    {
        $c = self::get($claimId);
        if (!$c || !in_array((string)$c['status'], ['NEW', 'REVIEW'], true)) {
            return ['ok' => false, 'message' => 'Z tejto reklamácie sa už položky nemažú.'];
        }
        DB::q('DELETE FROM claim_items WHERE id = :i AND claim_id = :c',
              ['i' => $itemId, 'c' => $claimId]);
        self::recalc($claimId);
        return ['ok' => true, 'message' => 'Položka zmazaná.'];
    }

    public static function recalc(int $claimId): void
    {
        $s = DB::one('SELECT COUNT(*) AS cnt, COALESCE(SUM(quantity),0) AS qty,
                             COALESCE(SUM(quantity * unit_price),0) AS val
                        FROM claim_items WHERE claim_id = :c', ['c' => $claimId]);
        DB::q('UPDATE claims SET item_count = :n, total_quantity = :q, total_value = :v
                WHERE id = :i',
              ['n' => (int)($s['cnt'] ?? 0), 'q' => (float)($s['qty'] ?? 0),
               'v' => (float)($s['val'] ?? 0), 'i' => $claimId]);
    }

    /**
     * Prevzatie tovaru od odberateľa – vratka (VO) a hneď blokovanie.
     *
     * Doklad sa nerealizuje automaticky. Realizáciu robí obsluha na
     * doklade, pretože tam sa kontroluje uzávierka obdobia a tam sa
     * dopisuje lokácia, kam tovar skutočne položili. Blokovanie preto
     * nasleduje až po realizácii (`blockReceived`).
     */
    public static function createReturn(int $claimId, int $userId): array
    {
        $c = self::get($claimId);
        if (!$c) {
            return ['ok' => false, 'message' => 'Reklamácia neexistuje.'];
        }
        if ((string)$c['kind'] !== 'CUSTOMER') {
            return ['ok' => false, 'message' =>
                'Vratku od odberateľa má len reklamácia od odberateľa.'];
        }
        $items = self::items($claimId);
        if (!$items) {
            return ['ok' => false, 'message' => 'Reklamácia nemá ani jednu položku.'];
        }
        $existing = DB::val("SELECT number FROM documents
                              WHERE claim_id = :c AND doc_type = 'VO' AND status <> 'CANCELLED'
                              LIMIT 1", ['c' => $claimId]);
        if ($existing) {
            return ['ok' => false, 'message' =>
                'K tejto reklamácii už vratka existuje (' . h((string)$existing) . ').'];
        }

        $cid = (int)$c['company_id'];
        $wh  = (int)$c['warehouse_id'];

        DB::begin();
        try {
            $series = Numbering::defaultSeriesId($cid, 'VO');
            $number = Numbering::nextDocumentNumber($cid, $series);
            $docId = DB::insert('documents', [
                'company_id'   => $cid,
                'doc_type'     => 'VO',
                'series_id'    => $series,
                'number'       => $number,
                'doc_date'     => date('Y-m-d'),
                'warehouse_id' => $wh,
                'partner_id'   => (int)$c['partner_id'],
                'claim_id'     => $claimId,
                'status'       => 'DRAFT',
                'note'         => 'Reklamácia ' . (string)$c['number'] . ' – ' . (string)$c['reason'],
                'created_by'   => $userId,
            ]);
            $line = 1;
            foreach ($items as $it) {
                DB::insert('document_items', [
                    'document_id' => $docId,
                    'line_no'     => $line++,
                    'product_id'  => (int)$it['product_id'],
                    'location_id' => (int)$it['location_id'],
                    'batch_no'    => (string)$it['batch_no'],
                    'quantity'    => (float)$it['quantity'],
                    'unit_id'     => Units::baseFor((int)$it['product_id']),
                    'unit_factor' => 1,
                    'unit_price'  => (float)$it['unit_price'],
                    'vat_rate'    => (float)DB::val('SELECT vat_rate FROM products WHERE id = :p',
                                                    ['p' => (int)$it['product_id']], 0),
                    'line_total'  => round((float)$it['quantity'] * (float)$it['unit_price'], 2),
                    'note'        => (string)$it['defect'],
                ]);
            }
            Stock::recalcDocument($docId);
            DB::q("UPDATE claims SET status = 'REVIEW' WHERE id = :i AND status = 'NEW'",
                  ['i' => $claimId]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Vratku sa nepodarilo založiť: ' . $e->getMessage()];
        }

        Audit::log('CLAIM', $claimId, 'RETURN', 'Vratka od odberateľa ' . $number, $cid);
        return ['ok' => true, 'doc_id' => $docId, 'number' => $number,
                'message' => 'Pripravená vratka <b>' . h($number) . '</b>. Doplňte lokáciu, '
                           . 'zrealizujte ju a tovar sa zablokuje do posúdenia.'];
    }

    /**
     * Zablokuje prevzatý reklamovaný tovar.
     *
     * Volá sa po realizácii vratky. Bez blokovania by sa reklamovaný
     * tovar zamiešal do voľnej zásoby a skôr či neskôr by ho niekto
     * vydal ďalšiemu zákazníkovi.
     */
    public static function blockReceived(int $claimId, int $userId): array
    {
        $c = self::get($claimId);
        if (!$c) {
            return ['ok' => false, 'message' => 'Reklamácia neexistuje.'];
        }
        $doc = DB::one("SELECT id, number FROM documents
                         WHERE claim_id = :c AND doc_type = 'VO' AND status = 'POSTED'
                         ORDER BY id DESC LIMIT 1", ['c' => $claimId]);
        if (!$doc) {
            return ['ok' => false, 'message' =>
                'Najprv zrealizujte vratku – kým tovar nie je na sklade, nie je čo blokovať.'];
        }

        $blocked = 0;
        $skipped = [];
        foreach (DB::all('SELECT product_id, location_id, batch_no, quantity
                            FROM document_items WHERE document_id = :d',
                         ['d' => (int)$doc['id']]) as $it) {
            $r = Blocking::block((int)$c['company_id'], (int)$c['warehouse_id'], [
                'product_id'  => (int)$it['product_id'],
                'location_id' => (int)$it['location_id'],
                'batch_no'    => (string)$it['batch_no'],
                'quantity'    => (float)$it['quantity'],
                'kind'        => 'QUARANTINE',
                'reason'      => 'Reklamácia ' . (string)$c['number'],
                'claim_id'    => (int)$c['id'],
            ], $userId);
            if ($r['ok']) {
                $blocked++;
            } else {
                $skipped[] = (string)$r['message'];
            }
        }

        if ($blocked === 0) {
            return ['ok' => false, 'message' => 'Nepodarilo sa zablokovať nič. '
                . implode(' ', array_unique($skipped))];
        }
        return ['ok' => true,
                'message' => 'Reklamovaný tovar je zablokovaný (' . $blocked . ' '
                           . zaznamy($blocked) . '). Do výdaja sa nedostane.'
                           . ($skipped ? ' Pozor: ' . implode(' ', array_unique($skipped)) : '')];
    }

    /**
     * Vratka dodávateľovi – tovar odchádza zo skladu.
     *
     * Blokovanie sa najprv uvoľní, inak by si doklad sám zahatal cestu
     * kontrolou „množstvo je blokované".
     */
    public static function createSupplierReturn(int $claimId, int $userId): array
    {
        $c = self::get($claimId);
        if (!$c) {
            return ['ok' => false, 'message' => 'Reklamácia neexistuje.'];
        }
        $items = self::items($claimId);
        if (!$items) {
            return ['ok' => false, 'message' => 'Reklamácia nemá ani jednu položku.'];
        }
        $existing = DB::val("SELECT number FROM documents
                              WHERE claim_id = :c AND doc_type = 'VD' AND status <> 'CANCELLED'
                              LIMIT 1", ['c' => $claimId]);
        if ($existing) {
            return ['ok' => false, 'message' =>
                'K tejto reklamácii už vratka dodávateľovi existuje (' . h((string)$existing) . ').'];
        }

        $cid = (int)$c['company_id'];
        $wh  = (int)$c['warehouse_id'];

        DB::begin();
        try {
            /* Uvoľnenie karantény patrí do tej istej transakcie ako
               založenie vratky. Kedysi bežalo pred ňou a bolo hneď
               potvrdené: keď sa vratka nepodarila založiť, blokovania sa
               už nevrátili a reklamovaný – teda vadný – tovar bol voľný
               a odišiel prvému ďalšiemu odberateľovi.

               Blokovania sa hľadajú podľa `claim_id`, nie podľa textu
               dôvodu. Ten sa dal v Blokovanej zásobe prepísať a väzba na
               reklamáciu sa tým natrvalo stratila. */
            foreach (DB::all(
                "SELECT id FROM stock_blocks
                  WHERE company_id = :c AND status = 'ACTIVE' AND claim_id = :cl",
                ['c' => $cid, 'cl' => (int)$c['id']]
            ) as $b) {
                Blocking::release((int)$b['id'], $userId, 'Odchod vratkou dodávateľovi');
            }
            $series = Numbering::defaultSeriesId($cid, 'VD');
            $number = Numbering::nextDocumentNumber($cid, $series);
            $docId = DB::insert('documents', [
                'company_id'   => $cid,
                'doc_type'     => 'VD',
                'series_id'    => $series,
                'number'       => $number,
                'doc_date'     => date('Y-m-d'),
                'warehouse_id' => $wh,
                'partner_id'   => (int)$c['partner_id'],
                'claim_id'     => $claimId,
                'status'       => 'DRAFT',
                'note'         => 'Reklamácia ' . (string)$c['number'] . ' – vratka dodávateľovi',
                'created_by'   => $userId,
            ]);
            $line = 1;
            foreach ($items as $it) {
                /* Lokácie doplní rozpis podľa FEFO – riadok bez lokácie
                   by sa nedal zrealizovať. */
                $plan = Stock::pickLocations($cid, $wh, (int)$it['product_id'],
                                             (float)$it['quantity'], (string)$it['batch_no'],
                                             (int)$it['location_id']);
                $rows = $plan['lines'] ?: [[
                    'location_id' => (int)$it['location_id'],
                    'batch_no'    => (string)$it['batch_no'],
                    'quantity'    => (float)$it['quantity'],
                ]];
                foreach ($rows as $pl) {
                    DB::insert('document_items', [
                        'document_id' => $docId,
                        'line_no'     => $line++,
                        'product_id'  => (int)$it['product_id'],
                        'location_id' => (int)$pl['location_id'],
                        'batch_no'    => (string)$pl['batch_no'],
                        'quantity'    => (float)$pl['quantity'],
                        'unit_id'     => Units::baseFor((int)$it['product_id']),
                        'unit_factor' => 1,
                        'unit_price'  => (float)$it['unit_price'],
                        'vat_rate'    => (float)DB::val('SELECT vat_rate FROM products WHERE id = :p',
                                                        ['p' => (int)$it['product_id']], 0),
                        'line_total'  => round((float)$pl['quantity'] * (float)$it['unit_price'], 2),
                        'note'        => (string)$it['defect'],
                    ]);
                }
            }
            Stock::recalcDocument($docId);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Vratku sa nepodarilo založiť: ' . $e->getMessage()];
        }

        Audit::log('CLAIM', $claimId, 'SUPPLIER_RETURN', 'Vratka dodávateľovi ' . $number, $cid);
        return ['ok' => true, 'doc_id' => $docId, 'number' => $number,
                'message' => 'Pripravená vratka dodávateľovi <b>' . h($number) . '</b>. '
                           . 'Zostáva ju zrealizovať.'];
    }

    /**
     * Uzavretie reklamácie s výsledkom.
     *
     * Výsledok nie je len poznámka – podľa neho sa s tovarom naozaj
     * niečo stane, aby na sklade nezostal visieť v karanténe navždy.
     */
    public static function close(int $claimId, string $resolution, int $userId,
                                 string $note = ''): array
    {
        $c = self::get($claimId);
        if (!$c) {
            return ['ok' => false, 'message' => 'Reklamácia neexistuje.'];
        }
        if (in_array((string)$c['status'], ['CLOSED', 'CANCELLED'], true)) {
            return ['ok' => false, 'message' => 'Reklamácia je už uzavretá.'];
        }
        if (!array_key_exists($resolution, self::resolutions()) || $resolution === '') {
            return ['ok' => false, 'message' => 'Vyberte, ako sa reklamácia vybavila.'];
        }

        $cid    = (int)$c['company_id'];
        $reason = 'Reklamácia ' . (string)$c['number'];
        $extra  = '';

        /* Čo sa stane s tovarom v karanténe. */
        $blocks = DB::all("SELECT id FROM stock_blocks
                            WHERE company_id = :c AND status = 'ACTIVE' AND claim_id = :cl",
                          ['c' => $cid, 'cl' => (int)$c['id']]);

        if ($resolution === 'STOCK') {
            foreach ($blocks as $b) {
                Blocking::release((int)$b['id'], $userId, 'Reklamácia uznaná, tovar v poriadku');
            }
            $extra = $blocks ? ' Tovar je uvoľnený do zásoby.' : '';
        } elseif ($resolution === 'WRITE_OFF') {
            $docs = [];
            foreach ($blocks as $b) {
                $r = Blocking::writeOff((int)$b['id'], $userId);
                if ($r['ok'] && !empty($r['doc_id'])) {
                    $docs[] = (int)$r['doc_id'];
                    DB::q('UPDATE documents SET claim_id = :c WHERE id = :d',
                          ['c' => $claimId, 'd' => (int)$r['doc_id']]);
                }
            }
            $extra = $docs
                ? ' Na odpis je pripravená výdajka – zostáva ju zrealizovať.'
                : ' Nebolo čo odpísať.';
        } elseif ($resolution === 'TO_SUPPLIER') {
            $r = self::createSupplierReturn($claimId, $userId);
            $extra = ' ' . strip_tags((string)$r['message']);
        } elseif ($resolution === 'TO_CUSTOMER') {
            foreach ($blocks as $b) {
                Blocking::release((int)$b['id'], $userId, 'Zamietnuté, vracia sa odberateľovi');
            }
            $extra = ' Tovar je uvoľnený – vydajte ho výdajkou odberateľovi.';
        }
        /* CREDIT, REPAIR, REPLACE: tovar zostáva tam, kde je. Dobropis
           ani oprava sa v sklade neprejavia a výmena sa vydáva bežnou
           výdajkou, takže systém nemá čo prekvapivo robiť. */

        $status = in_array($resolution, ['TO_CUSTOMER'], true) ? 'REJECTED' : 'CLOSED';
        DB::q('UPDATE claims SET status = :s, resolution = :r, close_note = :n,
                      closed_by = :u, closed_at = NOW()
                WHERE id = :i',
              ['s' => $status, 'r' => $resolution, 'n' => mb_substr($note, 0, 500),
               'u' => $userId, 'i' => $claimId]);

        Audit::log('CLAIM', $claimId, 'CLOSE',
                   'Vybavené: ' . (self::resolutions()[$resolution] ?? $resolution)
                   . ($note !== '' ? ' – ' . $note : ''), $cid);

        return ['ok' => true, 'message' => 'Reklamácia je vybavená.' . $extra];
    }

    /** Zrušenie reklamácie – tovar sa uvoľní, doklady treba stornovať zvlášť. */
    public static function cancel(int $claimId, int $userId, string $note = ''): array
    {
        $c = self::get($claimId);
        if (!$c) {
            return ['ok' => false, 'message' => 'Reklamácia neexistuje.'];
        }
        if ((string)$c['status'] === 'CANCELLED') {
            return ['ok' => false, 'message' => 'Reklamácia je už zrušená.'];
        }
        $posted = (int)DB::val("SELECT COUNT(*) FROM documents
                                 WHERE claim_id = :c AND status = 'POSTED'", ['c' => $claimId], 0);
        if ($posted > 0) {
            return ['ok' => false, 'message' =>
                'K reklamácii existujú zrealizované doklady. Najprv ich stornujte – '
                . 'inak by zásoba nesúhlasila.'];
        }

        foreach (DB::all("SELECT id FROM stock_blocks
                           WHERE company_id = :c AND status = 'ACTIVE' AND claim_id = :cl",
                         ['c' => (int)$c['company_id'], 'cl' => (int)$c['id']]) as $b) {
            Blocking::release((int)$b['id'], $userId, 'Reklamácia zrušená');
        }
        DB::q("UPDATE claims SET status = 'CANCELLED', close_note = :n,
                      closed_by = :u, closed_at = NOW() WHERE id = :i",
              ['n' => mb_substr($note, 0, 500), 'u' => $userId, 'i' => $claimId]);

        Audit::log('CLAIM', $claimId, 'CANCEL', 'Zrušená' . ($note !== '' ? ': ' . $note : ''),
                   (int)$c['company_id']);
        return ['ok' => true, 'message' => 'Reklamácia je zrušená.'];
    }

    /** Koľko reklamácií čaká na vybavenie – pre prehľad na úvodnej obrazovke. */
    public static function openCount(int $companyId, int $warehouseId = 0): int
    {
        $sql = "SELECT COUNT(*) FROM claims
                 WHERE company_id = :c AND status IN ('NEW','REVIEW','APPROVED')";
        $arg = ['c' => $companyId];
        if ($warehouseId > 0) {
            $sql .= ' AND warehouse_id = :w';
            $arg['w'] = $warehouseId;
        }
        return (int)DB::val($sql, $arg, 0);
    }
}
