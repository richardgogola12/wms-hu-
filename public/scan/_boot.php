<?php
/**
 * Spoločný boot pre terminálový skener.
 *
 * Terminál doklady NEVYTVÁRA – tie vznikajú v plnej verzii na PC.
 * Skener slúži na ich fyzické vybavenie: naskenovanie položiek proti
 * plánovanému množstvu a ukončenie (realizácia na sklad).
 */
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';

/** URL v rámci skenera */
function surl(string $page, array $params = []): string
{
    return 'index.php?' . http_build_query(array_merge(['p' => $page], $params));
}

/* ==================================================================
 * Aktívny sklad terminálu
 * ================================================================== */
function scan_wh(): int
{
    return (int)($_SESSION['scan_wh'] ?? 0);
}

function scan_wh_row(): ?array
{
    if (!scan_wh()) {
        return null;
    }
    return DB::one('SELECT * FROM warehouses WHERE id = :i AND company_id = :c',
                   ['i' => scan_wh(), 'c' => Auth::companyId()]);
}

function scan_set_wh(int $whId): bool
{
    if (!Auth::canWarehouse($whId)) {
        return false;
    }
    $ok = (int)DB::val('SELECT COUNT(*) FROM warehouses WHERE id = :i AND company_id = :c AND is_active = 1',
                       ['i' => $whId, 'c' => Auth::companyId()]);
    if ($ok) {
        $_SESSION['scan_wh'] = $whId;
        unset($_SESSION['scan_task']);
        return true;
    }
    return false;
}

function scan_ensure_wh(): void
{
    if (scan_wh() && scan_wh_row()) {
        return;
    }
    $list = wh_list();
    $_SESSION['scan_wh'] = $list ? (int)$list[0]['id'] : 0;
}

/* ==================================================================
 * Úloha = doklad pripravený na vybavenie
 * ================================================================== */

/**
 * Načíta doklad ako úlohu terminálu.
 * Overí spoločnosť, stav (rozpracovaný / potvrdený), sklad aj oprávnenie.
 */
function scan_load_task(int $docId): ?array
{
    $d = DB::one(
        "SELECT d.*, w.code AS wh_code, w.name AS wh_name,
                tw.code AS target_wh_code, tw.name AS target_wh_name,
                pa.name AS partner_name, pa.code AS partner_code,
                uc.full_name AS creator
         FROM documents d
         JOIN warehouses w ON w.id = d.warehouse_id
         LEFT JOIN warehouses tw ON tw.id = d.target_warehouse_id
         LEFT JOIN partners pa ON pa.id = d.partner_id
         JOIN users uc ON uc.id = d.created_by
         WHERE d.id = :i AND d.company_id = :c
           AND d.status IN ('DRAFT','CONFIRMED') AND d.warehouse_id = :w",
        ['i' => $docId, 'c' => Auth::companyId(), 'w' => scan_wh()]
    );
    if (!$d || !Auth::canDoc((string)$d['doc_type'], 'view')) {
        return null;
    }
    return $d;
}

/** Ako dlho (v minútach) drží terminál doklad obsadený bez aktivity */
const SCAN_LOCK_MINUTES = 30;

/**
 * Kto doklad práve vybavuje, ak to nie som ja a zámok ešte platí.
 * @return array{name:string, at:string}|null
 */
function scan_lock_holder(array $doc): ?array
{
    if (empty($doc['locked_by']) || (int)$doc['locked_by'] === Auth::id()) {
        return null;
    }
    $age = time() - strtotime((string)$doc['locked_at']);
    if ($age > SCAN_LOCK_MINUTES * 60) {
        return null;   // starý zámok po nečinnosti prepadol
    }
    $name = (string)DB::val('SELECT full_name FROM users WHERE id = :i', ['i' => (int)$doc['locked_by']], '');
    return ['name' => $name, 'at' => (string)$doc['locked_at']];
}

/** Prevezme doklad na seba (obnoví aj čas zámku) */
function scan_lock_take(int $docId): void
{
    DB::q('UPDATE documents SET locked_by = :u, locked_at = NOW() WHERE id = :i',
          ['u' => Auth::id(), 'i' => $docId]);
}

/** Uvoľní doklad, ak ho držím ja */
function scan_lock_release(int $docId): void
{
    DB::q('UPDATE documents SET locked_by = NULL, locked_at = NULL WHERE id = :i AND locked_by = :u',
          ['i' => $docId, 'u' => Auth::id()]);
}

function scan_task_id(): int
{
    return (int)($_SESSION['scan_task'] ?? 0);
}

function scan_task_set(int $id): void
{
    $_SESSION['scan_task'] = $id;
}

function scan_task_clear(): void
{
    unset($_SESSION['scan_task']);
}

/** Aktuálne otvorená úloha (alebo null) */
function scan_task(): ?array
{
    $id = scan_task_id();
    if (!$id) {
        return null;
    }
    $t = scan_load_task($id);
    if (!$t) {
        scan_task_clear();
    }
    return $t;
}

/** Priebeh vybavenia dokladu: naskenované vs. plánované */
function scan_progress(int $docId): array
{
    $r = DB::one(
        'SELECT COUNT(*) AS line_count,
                COALESCE(SUM(quantity),0) AS planned,
                COALESCE(SUM(picked_quantity),0) AS picked,
                COALESCE(SUM(CASE WHEN picked_quantity >= quantity THEN 1 ELSE 0 END),0) AS done_lines
         FROM document_items WHERE document_id = :d',
        ['d' => $docId]
    ) ?: ['line_count' => 0, 'planned' => 0, 'picked' => 0, 'done_lines' => 0];

    $planned = (float)$r['planned'];
    $picked  = (float)$r['picked'];
    $r['pct'] = $planned > 0 ? min(100, (int)round($picked / $planned * 100)) : 0;
    $r['complete'] = (int)$r['line_count'] > 0 && (int)$r['done_lines'] === (int)$r['line_count'];
    return $r;
}

/* ==================================================================
 * Vyhľadávanie
 * ================================================================== */

/**
 * Tovar podľa naskenovaného kódu.
 *
 * Poradie hľadania: tabuľka čiarových kódov (aj kód dodávateľa)
 * → EAN na karte → kód karty → začiatok kódu.
 *
 * Balenia terminál zámerne nerozlišuje: aj kód kartóna znamená jeden
 * naskenovaný tovar a množstvo zadáva skladník. Vyhne sa tak tichému
 * pripočítaniu dvanástich kusov tam, kde ich v kartóne bolo desať.
 */
function scan_find_product(string $code): ?array
{
    $code = trim($code);
    if ($code === '') {
        return null;
    }
    $cid = Auth::companyId();

    /* 0. čiarový kód mernej jednotky
       Kartón má vlastný kód. Keď sa načíta, nejde o jeden kus, ale
       o toľko kusov, koľko je v balení – a skladník to nemá prepisovať
       ručne. Prepočet nesie `scanned_factor`, ktorý si obrazovky
       zahrnú do množstva. */
    $uc = DB::one(
        'SELECT uc.product_id, uc.factor, uc.unit_id, u.code AS unit_code, u.name AS unit_name
           FROM unit_conversions uc
           JOIN units u ON u.id = uc.unit_id
          WHERE uc.company_id = :c AND uc.ean = :k AND uc.is_active = 1
            AND uc.product_id IS NOT NULL
          LIMIT 1',
        ['c' => $cid, 'k' => $code]
    );
    if ($uc) {
        $p = DB::one(
            'SELECT p.*, u.code AS unit_code FROM products p
             JOIN units u ON u.id = p.unit_id
             WHERE p.id = :i AND p.is_active = 1',
            ['i' => (int)$uc['product_id']]
        );
        if ($p) {
            $p['scanned_factor'] = (float)$uc['factor'];
            $p['scanned_unit']   = (string)$uc['unit_code'];
            $p['scanned_note']   = (string)$uc['unit_name'] . ' á ' . fmt_qty($uc['factor'])
                                 . ' ' . (string)$p['unit_code'];
            return $p;
        }
    }

    /* 1. čiarové kódy karty – tu je aj veľkosť balenia */
    $bc = DB::one(
        'SELECT pb.product_id, pb.note FROM product_barcodes pb
         WHERE pb.company_id = :c AND pb.code = :k LIMIT 1',
        ['c' => $cid, 'k' => $code]
    );
    if ($bc) {
        $p = DB::one(
            'SELECT p.*, u.code AS unit_code FROM products p
             JOIN units u ON u.id = p.unit_id
             WHERE p.id = :i AND p.is_active = 1',
            ['i' => (int)$bc['product_id']]
        );
        if ($p) {
            $p['scanned_note'] = (string)$bc['note'];
            return $p;
        }
    }

    /* 2. EAN alebo kód priamo na karte */
    $p = DB::one(
        'SELECT p.*, u.code AS unit_code FROM products p
         JOIN units u ON u.id = p.unit_id
         WHERE p.company_id = :c AND p.is_active = 1 AND (p.ean = :e OR p.code = :k)
         ORDER BY (p.ean = :e2) DESC LIMIT 1',
        ['c' => $cid, 'e' => $code, 'k' => $code, 'e2' => $code]
    );
    if ($p) {
        return $p;
    }
    $rows = DB::all(
        'SELECT p.*, u.code AS unit_code FROM products p
         JOIN units u ON u.id = p.unit_id
         WHERE p.company_id = :c AND p.is_active = 1 AND p.code LIKE :k LIMIT 2',
        ['c' => $cid, 'k' => $code . '%']
    );
    if (count($rows) === 1) {
        return $rows[0];
    }
    return null;
}

/** Doklad podľa naskenovaného čísla z tlačenej zostavy */
function scan_find_document(string $code): ?array
{
    $code = trim($code);
    if ($code === '') {
        return null;
    }
    return DB::one(
        'SELECT id, number, doc_type, status, warehouse_id FROM documents
         WHERE company_id = :c AND number = :n LIMIT 1',
        ['c' => Auth::companyId(), 'n' => $code]
    );
}

/* ==================================================================
 * Ostatné
 * ================================================================== */

/**
 * Dostupné množstvo tovaru na aktívnom sklade.
 * Rezervované kusy sa odpočítavajú – patria inému potvrdenému dokladu
 * a skladník ich vydať nesmie.
 */
function scan_on_hand(int $productId, ?int $whId = null): float
{
    $whId = $whId ?? scan_wh();
    return (float)DB::val(
        'SELECT COALESCE(SUM(GREATEST(0, quantity - reserved_quantity - blocked_quantity)),0) FROM stock_items
         WHERE company_id = :c AND product_id = :p AND warehouse_id = :w',
        ['c' => Auth::companyId(), 'p' => $productId, 'w' => $whId],
        0.0
    );
}

/**
 * Koľko z tovaru smie vydať konkrétny doklad: voľné (bez rezervácií
 * a blokovaného) + to, čo si doklad sám rezervoval – inak by si
 * potvrdená výdajka zablokovala vlastný tovar.
 */
function scan_avail_for_doc(int $productId, int $docId, ?int $whId = null): float
{
    $own = (float)DB::val('SELECT COALESCE(SUM(reserved_quantity),0) FROM document_items
                            WHERE document_id = :d AND product_id = :p', ['d' => $docId, 'p' => $productId], 0.0);
    return scan_on_hand($productId, $whId) + $own;
}

/** Blokované množstvo tovaru na sklade (karanténa, poškodené…). */
function scan_blocked_qty(int $productId, ?int $whId = null): float
{
    return (float)DB::val(
        'SELECT COALESCE(SUM(blocked_quantity),0) FROM stock_items
         WHERE company_id = :c AND product_id = :p AND warehouse_id = :w',
        ['c' => Auth::companyId(), 'p' => $productId, 'w' => $whId ?? scan_wh()],
        0.0
    );
}

/** Celkové množstvo vrátane rezervovaného (na zobrazenie) */
function scan_total_qty(int $productId, ?int $whId = null): float
{
    $whId = $whId ?? scan_wh();
    return (float)DB::val(
        'SELECT COALESCE(SUM(quantity),0) FROM stock_items
         WHERE company_id = :c AND product_id = :p AND warehouse_id = :w',
        ['c' => Auth::companyId(), 'p' => $productId, 'w' => $whId],
        0.0
    );
}

/* ==================================================================
 * Ochrana pred dvojitým započítaním skenu
 *
 * V hale býva slabý signál. Ak sa požiadavka nedokončí, terminál ju
 * pošle znova – server ju podľa jednorazového tokenu rozpozná
 * a nezapočíta druhýkrát.
 * ================================================================== */

/** Vygeneruje token pre jeden sken */
function scan_token_new(): string
{
    return bin2hex(random_bytes(8));
}

/**
 * Uplatní token. Vráti true, ak ide o nový (neopakovaný) sken.
 * Pri zopakovanom skene vráti false a volajúci ho má ignorovať.
 */
function scan_token_consume(string $token): bool
{
    if ($token === '' || !preg_match('/^[a-f0-9]{16}$/', $token)) {
        return true;   // bez tokenu (napr. staršia obrazovka) – spracuj bežne
    }
    try {
        DB::q('INSERT INTO scan_tokens (token, user_id) VALUES (:t, :u)',
              ['t' => $token, 'u' => Auth::id()]);
    } catch (Throwable $e) {
        return false;  // token už existuje = sken sa opakuje
    }
    /* občasné upratanie starých tokenov */
    if (random_int(1, 50) === 1) {
        DB::q('DELETE FROM scan_tokens WHERE created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)');
    }
    return true;
}

/* ==================================================================
 * Rýchly režim a krok späť
 * ================================================================== */

/**
 * V rýchlom režime sken položky rovno odpíše zostávajúce množstvo.
 * Obrazovka s číslom sa otvorí len keď treba iné množstvo.
 */
/**
 * Automat – sken rovno odpíše celé zostávajúce množstvo.
 * Predvolene vypnutý: bezpečnejšie je, keď sa terminál na množstvo opýta.
 */
function scan_fast(): bool
{
    return ($_SESSION['scan_fast'] ?? '0') === '1';
}

function scan_fast_set(bool $on): void
{
    $_SESSION['scan_fast'] = $on ? '1' : '0';
}

/**
 * Nájde nasledujúcu nevybavenú položku dokladu za daným riadkom.
 * Po dokončení položky sa terminál posunie na ňu, aby skladník
 * nemusel hľadať, čo ho čaká ďalej. Ak za ňou už nič nie je,
 * hľadá sa od začiatku dokladu.
 */
function scan_next_open(int $documentId, int $afterItemId = 0): int
{
    $rows = DB::all(
        'SELECT di.id, di.quantity, di.picked_quantity FROM document_items di
         LEFT JOIN locations l ON l.id = di.location_id
         WHERE di.document_id = :d
         ORDER BY (di.picked_quantity >= di.quantity), l.code, di.line_no',
        ['d' => $documentId]
    );
    $seen = $afterItemId === 0;
    $first = 0;
    foreach ($rows as $r) {
        $open = (float)$r['picked_quantity'] < (float)$r['quantity'];
        if ($open && !$first) {
            $first = (int)$r['id'];
        }
        if ((int)$r['id'] === $afterItemId) {
            $seen = true;
            continue;
        }
        if ($seen && $open) {
            return (int)$r['id'];
        }
    }
    return $first;
}

/** Na ktorom riadku dokladu terminál práve „stojí" (šípky v detaile) */
function scan_pos(): int
{
    return (int)($_SESSION['scan_pos'] ?? 0);
}

function scan_pos_set(int $itemId): void
{
    if ($itemId > 0) {
        $_SESSION['scan_pos'] = $itemId;
    } else {
        unset($_SESSION['scan_pos']);
    }
}

/* ===================================================================
 * Inventúra – otvorená inventúra, regál a položka, na ktorej terminál stojí
 * =================================================================== */
function scan_inv_id(): int
{
    return (int)($_SESSION['scan_inv'] ?? 0);
}

function scan_inv_set(int $id): void
{
    if ($id > 0) {
        $_SESSION['scan_inv'] = $id;
    } else {
        unset($_SESSION['scan_inv'], $_SESSION['scan_inv_loc'], $_SESSION['scan_inv_pos']);
    }
}

/** Otvorená inventúra; kontroluje spoločnosť, sklad aj stav */
function scan_inv(): ?array
{
    $id = scan_inv_id();
    if (!$id) {
        return null;
    }
    $inv = DB::one(
        "SELECT i.*, w.code AS wh_code, w.name AS wh_name
         FROM inventories i JOIN warehouses w ON w.id = i.warehouse_id
         WHERE i.id = :i AND i.company_id = :c AND i.warehouse_id = :w
           AND i.status IN ('OPEN','COUNTING')",
        ['i' => $id, 'c' => Auth::companyId(), 'w' => scan_wh()]
    );
    if (!$inv) {
        scan_inv_set(0);
        return null;
    }
    return $inv;
}

/** Regál, na ktorom sa práve počíta */
function scan_inv_loc(): int
{
    return (int)($_SESSION['scan_inv_loc'] ?? 0);
}

function scan_inv_loc_set(int $id): void
{
    if ($id > 0) {
        $_SESSION['scan_inv_loc'] = $id;
    } else {
        unset($_SESSION['scan_inv_loc']);
    }
    unset($_SESSION['scan_inv_pos']);
}

/** Položka inventúry, na ktorej terminál stojí (šípky) */
function scan_inv_pos(): int
{
    return (int)($_SESSION['scan_inv_pos'] ?? 0);
}

function scan_inv_pos_set(int $itemId): void
{
    if ($itemId > 0) {
        $_SESSION['scan_inv_pos'] = $itemId;
    } else {
        unset($_SESSION['scan_inv_pos']);
    }
}

/**
 * Je zapnutý riadený výber?
 *
 * Výdajka a prevodka sa otvárajú rovno v riadenom výbere. Keď si skladník
 * začne listovať položkami dokladu, riadenie sa vypne a vráti sa tlačidlom
 * *Späť na riadený výber*.
 */
function scan_guided(): bool
{
    return !empty($_SESSION['scan_guided']);
}

function scan_guided_set(bool $on): void
{
    if ($on) {
        $_SESSION['scan_guided'] = 1;
    } else {
        unset($_SESSION['scan_guided']);
    }
}

/* ===================================================================
 * VLNOVÉ VYCHYSTÁVANIE V TERMINÁLI
 *
 * Vlna je jedna obchôdzka pre viac výdajok. Terminál ju odkrokuje:
 * kroky sa počítajú z riadkov výdajok vo vlne, v poradí, ktoré vlne
 * určila kancelária, a zapisujú sa do `picked_quantity` – rovnako ako
 * pri bežnej kontrole výdaja.
 *
 * Vlna sama nič neodpisuje. Zásobu odpíše až realizácia výdajok, takže
 * obchôdzku možno kedykoľvek prerušiť a dokončiť neskôr alebo niekým
 * iným bez toho, aby zostal sklad v polovičnom stave.
 * =================================================================== */

/** Vlna, ktorú má obsluha práve otvorenú. */
function scan_wave_id(): int
{
    return (int)($_SESSION['scan_wave'] ?? 0);
}

function scan_wave_set(int $id): void
{
    if ($id > 0) {
        $_SESSION['scan_wave'] = $id;
    } else {
        unset($_SESSION['scan_wave'], $_SESSION['scan_wave_skip']);
    }
}

/** Kroky preskočené v tejto obchôdzke – aby sa nevracali dokola. */
function scan_wave_skip(int $itemId): void
{
    $_SESSION['scan_wave_skip'][$itemId] = true;
}

function scan_wave_skip_clear(): void
{
    unset($_SESSION['scan_wave_skip']);
}

/**
 * Kroky obchôdzky v poradí, ktoré má vlna nastavené.
 *
 * @return array<int,array>
 */
function scan_wave_steps(int $waveId): array
{
    $wave = DB::one('SELECT strategy, warehouse_id, company_id FROM pick_waves WHERE id = :i',
                    ['i' => $waveId]);
    if (!$wave) {
        return [];
    }

    $rows = DB::all(
        "SELECT di.id, di.document_id, di.product_id, di.quantity, di.picked_quantity,
                di.location_id, di.batch_no, di.line_no,
                d.number AS doc_number,
                p.code AS product_code, p.name AS product_name,
                u.code AS unit_code,
                l.code AS location_code
           FROM document_items di
           JOIN documents d ON d.id = di.document_id
           JOIN products  p ON p.id = di.product_id
           LEFT JOIN units u ON u.id = p.unit_id
           LEFT JOIN locations l ON l.id = di.location_id
          WHERE d.wave_id = :w AND d.status IN ('DRAFT','CONFIRMED')
          ORDER BY d.number, di.line_no",
        ['w' => $waveId]
    );

    /* Riadok bez určenej lokácie dostane tú, kde je tovaru najviac –
       obsluha nemá chodiť naslepo. */
    foreach ($rows as &$r) {
        if ((int)$r['location_id'] > 0) {
            continue;
        }
        $best = DB::one(
            'SELECT si.location_id, l.code
               FROM stock_items si
               JOIN locations l ON l.id = si.location_id
              WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p
                AND si.quantity > 0
              ORDER BY si.quantity DESC LIMIT 1',
            ['c' => (int)$wave['company_id'], 'w' => (int)$wave['warehouse_id'],
             'p' => (int)$r['product_id']]
        );
        $r['location_id']   = $best ? (int)$best['location_id'] : 0;
        $r['location_code'] = $best ? (string)$best['code'] : '';
    }
    unset($r);

    switch ((string)$wave['strategy']) {
        case 'BY_DOCUMENT':
            usort($rows, static fn($a, $b) =>
                [$a['doc_number'], $a['location_code']] <=> [$b['doc_number'], $b['location_code']]);
            break;
        case 'BY_PRODUCT':
            usort($rows, static fn($a, $b) =>
                [$a['product_code'], $a['location_code']] <=> [$b['product_code'], $b['location_code']]);
            break;
        default:
            usort($rows, static fn($a, $b) =>
                [$a['location_code'], $a['product_code']] <=> [$b['location_code'], $b['product_code']]);
    }
    return $rows;
}

/** Prvý nevybavený krok, ktorý obsluha nepreskočila. */
function scan_wave_step(int $waveId): ?array
{
    $skip = (array)($_SESSION['scan_wave_skip'] ?? []);
    foreach (scan_wave_steps($waveId) as $s) {
        if ((float)$s['picked_quantity'] + 0.0000001 >= (float)$s['quantity']) {
            continue;
        }
        if (isset($skip[(int)$s['id']])) {
            continue;
        }
        return $s;
    }
    return null;
}

/**
 * @return array{total:int,done:int}
 */
function scan_wave_progress(int $waveId): array
{
    $all  = scan_wave_steps($waveId);
    $done = 0;
    foreach ($all as $s) {
        if ((float)$s['picked_quantity'] + 0.0000001 >= (float)$s['quantity']) {
            $done++;
        }
    }
    return ['total' => count($all), 'done' => $done];
}

/**
 * Zapíše zobraté množstvo do riadku výdajky.
 *
 * `$absolute` rozlišuje dva prípady: načítanie tovaru pripočítava
 * (druhý sken = dva kusy), ručne zadané množstvo nastavuje (skladník
 * povedal, koľko ich tam naozaj bolo).
 */
function scan_wave_pick(array $step, float $qty, int $userId, bool $absolute = false): void
{
    $id   = (int)$step['id'];
    $want = (float)$step['quantity'];
    $have = (float)$step['picked_quantity'];
    $new  = $absolute ? $qty : $have + $qty;
    if ($new < 0) {
        $new = 0;
    }
    if ($new > $want) {
        $new = $want;   // viac, než je na doklade, sa vziať nedá
    }

    DB::q('UPDATE document_items
              SET picked_quantity = :q, picked_by = :u, picked_at = NOW()
            WHERE id = :i',
          ['q' => round($new, 3), 'u' => $userId, 'i' => $id]);

    if ($new + 0.0000001 >= $want) {
        flash('success', '<b>' . h((string)$step['product_code']) . '</b> hotové · '
            . fmt_qty($new, 0) . ' ' . h((string)$step['unit_code']));
    } else {
        /* Menej, než sa čakalo – krok zostáva otvorený, ale obsluha ho
           už nemá pred sebou dokola; preskočí sa. */
        scan_wave_skip($id);
        flash('warning', '<b>' . h((string)$step['product_code']) . '</b> · zobraté '
            . fmt_qty($new, 0) . ' z ' . fmt_qty($want, 0) . ' '
            . h((string)$step['unit_code']) . ' – zvyšok zostáva nevybavený.');
    }
}

/* ===================================================================
 * MAPA SKLADU PRE VÝDAJ (riadený výber)
 *
 * Pri výdaji nemá skladník hľadať, kde tovar leží – terminál mu povie,
 * na ktorý regál ísť, čo odtiaľ vziať a koľko. Plán sa počíta vždy nanovo
 * zo skutočných zásob, takže zohľadní aj to, čo sa medzitým zmenilo.
 *
 * Poradie zásob: najprv lokácia, ktorú predpísala kancelária, potom
 * najskôr expirujúca šarža (FEFO) a nakoniec najstarší príjem (FIFO).
 * Kroky sa zoradia podľa kódu regálu, aby sa hala prešla jedným ťahom.
 * =================================================================== */
function scan_pick_plan(int $docId): array
{
    $empty = ['steps' => [], 'cur' => -1, 'total' => 0, 'done' => 0, 'short' => []];

    $doc = DB::one('SELECT * FROM documents WHERE id = :i', ['i' => $docId]);
    if (!$doc || !in_array((string)$doc['doc_type'], ['VY', 'PP', 'IM'], true)) {
        return $empty;
    }
    $cid = (int)$doc['company_id'];
    $wh  = (int)$doc['warehouse_id'];

    $items = DB::all(
        'SELECT di.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code
         FROM document_items di
         JOIN products p ON p.id = di.product_id
         JOIN units u ON u.id = di.unit_id
         WHERE di.document_id = :d ORDER BY di.line_no, di.id',
        ['d' => $docId]
    );
    if (!$items) {
        return $empty;
    }

    /* Vlastnú rezerváciu dokladu musíme pri plánovaní vrátiť späť –
       inak by si doklad sám sebe zablokoval tovar, ktorý má vydať. */
    $own = [];
    if ((int)($doc['is_reserved'] ?? 0) === 1) {
        foreach ($items as $it) {
            $k = (int)$it['product_id'] . '|' . (int)$it['location_id'] . '|' . (string)$it['batch_no'];
            $own[$k] = ($own[$k] ?? 0) + (float)$it['quantity'];
        }
    }

    $steps = [];
    $short = [];
    foreach ($items as $it) {
        $need = round((float)$it['quantity'], 3);
        if ($need <= 0) {
            continue;
        }
        $params = ['c' => $cid, 'w' => $wh, 'p' => (int)$it['product_id']];
        $sql = 'SELECT si.id, si.location_id, si.batch_no, si.expiry_date,
                       si.quantity, si.reserved_quantity, si.blocked_quantity, l.code AS loc_code
                FROM stock_items si
                LEFT JOIN locations l ON l.id = si.location_id
                WHERE si.company_id = :c AND si.warehouse_id = :w
                  AND si.product_id = :p AND si.quantity > 0';
        if ((string)$it['batch_no'] !== '') {
            $sql .= ' AND si.batch_no = :b';
            $params['b'] = (string)$it['batch_no'];
        }
        $sql .= ' ORDER BY (si.expiry_date IS NULL), si.expiry_date, si.id';
        $rows = DB::all($sql, $params);

        /* lokácia predpísaná kanceláriou ide prvá */
        if ((int)$it['location_id'] > 0) {
            usort($rows, static function ($a, $b) use ($it) {
                $pa = (int)$a['location_id'] === (int)$it['location_id'] ? 0 : 1;
                $pb = (int)$b['location_id'] === (int)$it['location_id'] ? 0 : 1;
                return $pa <=> $pb;
            });
        }

        $lineSteps = [];
        foreach ($rows as $r) {
            if ($need <= 0.0001) {
                break;
            }
            $k = (int)$it['product_id'] . '|' . (int)$r['location_id'] . '|' . (string)$r['batch_no'];
            $avail = (float)$r['quantity'] - (float)$r['reserved_quantity'] + (float)($own[$k] ?? 0);
            $avail = min($avail, (float)$r['quantity'] - (float)$r['blocked_quantity']);   // blokované sa nevydáva
            if ($avail <= 0.0001) {
                continue;
            }
            $take = min($need, $avail);
            $lineSteps[] = [
                'item_id'    => (int)$it['id'],
                'product_id' => (int)$it['product_id'],
                'code'       => (string)$it['product_code'],
                'name'       => (string)$it['product_name'],
                'unit'       => (string)$it['unit_code'],
                'loc_id'     => (int)$r['location_id'],
                'loc_code'   => (string)($r['loc_code'] ?? ''),
                'batch'      => (string)$r['batch_no'],
                'expiry'     => $r['expiry_date'],
                'qty'        => round($take, 3),
                'done'       => false,
            ];
            $need -= $take;
        }
        if ($need > 0.0001) {
            $short[] = ['code' => (string)$it['product_code'],
                        'name' => (string)$it['product_name'],
                        'missing' => round($need, 3),
                        'unit' => (string)$it['unit_code']];
        }

        /* čo je už naskenované, to sa odčíta od prvých krokov riadku */
        $picked = (float)$it['picked_quantity'];
        foreach ($lineSteps as $i => $s) {
            if ($picked >= $s['qty'] - 0.0001) {
                $lineSteps[$i]['done'] = true;
                $picked -= $s['qty'];
            } else {
                break;
            }
        }
        foreach ($lineSteps as $s) {
            $steps[] = $s;
        }
    }

    /* prejsť halu jedným ťahom – kroky zoradíme podľa kódu regálu */
    usort($steps, static function ($a, $b) {
        if ($a['done'] !== $b['done']) {
            return $a['done'] ? 1 : -1;
        }
        $c = strnatcasecmp($a['loc_code'], $b['loc_code']);
        return $c !== 0 ? $c : strnatcasecmp($a['code'], $b['code']);
    });

    $cur = -1;
    $done = 0;
    foreach ($steps as $i => $s) {
        if ($s['done']) {
            $done++;
        } elseif ($cur < 0) {
            $cur = $i;
        }
    }
    return ['steps' => $steps, 'cur' => $cur, 'total' => count($steps),
            'done' => $done, 'short' => $short];
}

/** Zapamätá si posledný zápis, aby sa dal jedným ťuknutím vrátiť */
function scan_undo_store(int $itemId, float $prevQty, string $label): void
{
    $_SESSION['scan_undo'] = ['item' => $itemId, 'prev' => $prevQty, 'label' => $label];
}

function scan_undo_get(): ?array
{
    return $_SESSION['scan_undo'] ?? null;
}

function scan_undo_clear(): void
{
    unset($_SESSION['scan_undo']);
}

/** Krátky názov typu dokladu pre terminál */
function scan_type_label(string $t): string
{
    return ['PR' => 'PRÍJEM', 'VY' => 'VÝDAJ', 'PP' => 'PREVOD',
            'IP' => 'PREBYTOK', 'IM' => 'MANKO'][$t] ?? $t;
}

/** CSS trieda farebného odlíšenia podľa typu */
function scan_type_class(string $t): string
{
    return ['PR' => 't-pr', 'VY' => 't-vy', 'PP' => 't-pp'][$t] ?? 't-pp';
}

/**
 * Vykreslí jednotné zadávacie pole: naskenovať ALEBO vybrať zo zoznamu.
 * Nastavte $SC_CAMERA = true na stránke, aby sa pridal prekryv kamery.
 *
 * @param array{label?:string, hint?:string, act?:string, action?:string,
 *              pick_url?:string, hidden?:array<string,mixed>, queue?:bool,
 *              auto?:string} $o
 */
function scan_box(array $o = []): void
{
    $label  = $o['label']  ?? 'Čiarový kód';
    $hint   = $o['hint']   ?? '';
    $act    = $o['act']    ?? 'scan';
    $action = $o['action'] ?? '';
    ?>
    <form method="post"<?= $action !== '' ? ' action="' . h($action) . '"' : '' ?><?= !empty($o['queue']) ? ' data-queue' : '' ?>>
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="<?= h($act) ?>">
      <?php foreach (($o['hidden'] ?? []) as $hk => $hv): ?>
        <input type="hidden" name="<?= h((string)$hk) ?>" value="<?= h((string)$hv) ?>">
      <?php endforeach; ?>
      <?php if (!empty($o['queue'])): ?>
        <input type="hidden" name="scan_token" value="<?= h(scan_token_new()) ?>">
      <?php endif; ?>

      <div class="sc-lbl-row">
        <span class="lb"><?= h($label) ?></span>
        <?php if (!empty($o['auto'])): ?>
          <a class="sc-auto <?= scan_fast() ? 'on' : '' ?>"
             href="<?= h((string)$o['auto']) ?>" title="Automatické spracovanie skenu">
            <span class="dot"></span> Automat</a>
        <?php endif; ?>
      </div>
      <div class="sc-field">
        <input type="text" name="code" class="sc-input<?= !empty($o['found']) ? ' ok' : '' ?>"
               data-scan-input autocomplete="off"
               autocapitalize="off" autocorrect="off" spellcheck="false"
               inputmode="none">
        <button type="button" class="sc-sq" id="scCamBtn" title="Skenovať kamerou">&#128247;</button>
        <?php if (!empty($o['pick_url'])): ?>
          <a class="sc-sq" href="<?= h((string)$o['pick_url']) ?>"
             title="Vybrať zo zoznamu"><?= scan_icon('dots') ?></a>
        <?php endif; ?>
        <button type="submit" class="sc-sq" title="Vyhľadať"><?= scan_icon('search') ?></button>
      </div>
      <?php if ($hint !== ''): ?><div class="sc-hint"><?= h($hint) ?></div><?php endif; ?>
    </form>
    <?php
}

/**
 * Ikona do tlačidla alebo dlaždice.
 *
 * Kreslí sa priamo v stránke, aby terminál nenačítaval ďalšie súbory –
 * v hale býva signál slabý a každý request je zdržanie.
 */
function scan_icon(string $n): string
{
    static $p = [
        'in'      => '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/><path d="M12 7v-4M9 5l3-3 3 3"/>',
        'out'     => '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'order'   => '<path d="M3 6h18v4H3z"/><path d="M5 10v9h14v-9"/><path d="M9 14h6"/>',
        'inv'     => '<path d="M8 4h8a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/><path d="M9 3h6v3H9z"/><path d="M9 12l2 2 4-4"/>',
        'move'    => '<path d="M14 4h5a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-5"/><path d="M3 12h11"/><path d="M10 8l4 4-4 4"/>',
        'transfer' => '<path d="M3 4h2l2.5 11h10L20 7H6"/><circle cx="9" cy="19" r="1.6"/><circle cx="17" cy="19" r="1.6"/>',
        'check'   => '<path d="M4 4h12v16H4z"/><path d="M7 9l2 2 3-3"/><path d="M7 15h5"/><path d="M19 4v16"/>',
        'docs'    => '<path d="M6 3h8l5 5v13H6z"/><path d="M14 3v5h5"/><path d="M9 13h7M9 17h7"/>',
        'wh'      => '<path d="M3 10l9-6 9 6v10H3z"/><path d="M7 20v-7h10v7"/><path d="M7 16h10"/>',
        'logout'  => '<path d="M10 4H5a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h5"/><path d="M15 8l4 4-4 4"/><path d="M19 12H9"/>',
        'ok'      => '<path d="M4 12l6 6L20 6"/>',
        'back'    => '<path d="M15 5l-7 7 7 7"/>',
        'x'       => '<path d="M6 6l12 12M18 6L6 18"/>',
        'plus'    => '<path d="M12 5v14M5 12h14"/>',
        'menu'    => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'search'  => '<circle cx="11" cy="11" r="6"/><path d="M20 20l-4.3-4.3"/>',
        'edit'    => '<path d="M5 19h3l9-9-3-3-9 9z"/><path d="M14 6l3 3"/><path d="M15 4h5v5"/>',
        'camera'  => '<path d="M3 8h4l2-2h6l2 2h4v11H3z"/><circle cx="12" cy="13" r="3.4"/>',
        'gen'     => '<path d="M5 6l6 6-6 6"/><path d="M13 6l6 6-6 6"/>',
        'filter'  => '<path d="M3 5h18l-7 8v6l-4 2v-8z"/>',
        'nofilter' => '<path d="M3 5h18l-7 8v6l-4 2v-8z"/><path d="M3 3l18 18"/>',
        'left'    => '<path d="M19 12H5"/><path d="M11 6l-6 6 6 6"/>',
        'right'   => '<path d="M5 12h14"/><path d="M13 6l6 6-6 6"/>',
        'info'    => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/>',
        'warn'    => '<path d="M12 3 2 20h20z"/><path d="M12 10v5M12 17.5v.5"/>',
        'dots'    => '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
    ];
    if (!isset($p[$n])) {
        return '';
    }
    return '<svg class="sc-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
         . ' stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"'
         . ' aria-hidden="true">' . $p[$n] . '</svg>';
}

/**
 * Odkaz na rovnakú obrazovku s inými parametrami.
 * Používa sa pri triedení gridu a pri prepínaní filtrov, aby sa
 * nestratilo, kde sa používateľ práve nachádza.
 */
function scan_self(array $set = []): string
{
    $q = $_GET;
    foreach ($set as $k => $v) {
        if ($v === null) {
            unset($q[$k]);
        } else {
            $q[$k] = $v;
        }
    }
    return 'index.php?' . http_build_query($q);
}

/**
 * Zoradí riadky gridu podľa zvoleného stĺpca.
 * Čísla sa porovnávajú ako čísla, ostatné ako text bez diakritiky.
 */
function scan_grid_sort(array $rows, int $col, string $dir): array
{
    $key = static function (array $r) use ($col): string {
        $v = (string)($r['cells'][$col] ?? '');
        $v = html_entity_decode(strip_tags($v), ENT_QUOTES, 'UTF-8');
        return trim(str_replace("\u{00A0}", ' ', $v));
    };
    usort($rows, static function (array $a, array $b) use ($key, $dir) {
        $x = $key($a);
        $y = $key($b);
        $nx = str_replace([' ', ','], ['', '.'], $x);
        $ny = str_replace([' ', ','], ['', '.'], $y);
        $cmp = (is_numeric($nx) && is_numeric($ny))
            ? ((float)$nx <=> (float)$ny)
            : strcoll($x, $y);
        return $dir === 'desc' ? -$cmp : $cmp;
    });
    return $rows;
}

/**
 * Vykreslí jednotnú výberovú tabuľku (grid).
 *
 * Ovládanie je všade rovnaké: jedno ťuknutie riadok označí,
 * dvojité ťuknutie ho potvrdí. Rovnako funguje tlačidlo Výber dole.
 * Ťuknutím na hlavičku stĺpca sa zoznam zoradí (druhé ťuknutie obráti
 * poradie) – pri kontrole je praktické mať posledný záznam hore.
 *
 * @param array<int,array{label:string, class?:string, width?:string}> $cols
 * @param array<int,array{url:string, cells:array<int,string>, sel?:bool, class?:string}> $rows
 * @param array{empty?:string, back?:string, confirm?:string, extra?:string,
 *              head?:array, buttons?:array, sortable?:bool, hint?:string} $o
 */
function scan_grid(array $cols, array $rows, array $o = []): void
{
    /* ---------- triedenie ---------- */
    $sortable = $o['sortable'] ?? true;
    $gs = isset($_GET['gs']) ? (int)$_GET['gs'] : -1;
    $gd = (isset($_GET['gd']) && $_GET['gd'] === 'desc') ? 'desc' : 'asc';
    if ($sortable && $gs >= 0 && $gs < count($cols) && count($rows) > 1) {
        $rows = scan_grid_sort($rows, $gs, $gd);
    }

    $selUrl = '';
    $selId  = '';
    foreach ($rows as $r) {
        if (!empty($r['sel'])) {
            $selUrl = (string)$r['url'];
            $selId  = (string)($r['id'] ?? '');
            break;
        }
    }
    if ($selUrl === '' && $rows) {
        $selUrl = (string)$rows[0]['url'];
        $selId  = (string)($rows[0]['id'] ?? '');
        $rows[0]['sel'] = true;
    }

    /* ---------- hlavičková lišta nad tabuľkou ---------- */
    if (!empty($o['head'])) {
        $hd = $o['head'];
        $cnt = $hd['count'] ?? null;
        ?>
        <div class="sc-gh">
          <a class="sq<?= empty($hd['prev']) ? ' off' : '' ?>"
             href="<?= empty($hd['prev']) ? '#' : h((string)$hd['prev']) ?>"><?= scan_icon('left') ?></a>
          <div class="ti">
            <b><?= h((string)($hd['title'] ?? '')) ?></b>
            <?php if ($cnt !== null): ?><span><?= h((string)$cnt) ?></span><?php endif; ?>
          </div>
          <?php if (!empty($hd['filter'])): ?>
            <a class="sq<?= !empty($hd['filter_on']) ? ' on' : '' ?>"
               href="<?= h((string)$hd['filter']) ?>"
               title="<?= !empty($hd['filter_on']) ? 'Zrušiť filter' : 'Filter' ?>"><?=
               scan_icon(!empty($hd['filter_on']) ? 'nofilter' : 'filter') ?></a>
          <?php endif; ?>
          <a class="sq<?= empty($hd['next']) ? ' off' : '' ?>"
             href="<?= empty($hd['next']) ? '#' : h((string)$hd['next']) ?>"><?= scan_icon('right') ?></a>
        </div>
        <?php
    }
    ?>
    <?php if (!$rows): ?>
      <div class="sc-empty"><span class="ic">&#9634;</span><?= h($o['empty'] ?? 'Zoznam je prázdny.') ?></div>
    <?php else: ?>
      <div class="sc-tw">
        <table class="sc-tbl" data-grid>
          <thead>
            <tr>
              <?php foreach ($cols as $i => $c):
                  $on  = $sortable && $gs === $i;
                  $next = ($on && $gd === 'asc') ? 'desc' : 'asc'; ?>
                <th class="<?= h($c['class'] ?? '') ?><?= $on ? ' srt' : '' ?>"
                    <?= isset($c['width']) ? 'style="width:' . h($c['width']) . '"' : '' ?>>
                  <?php if ($sortable): ?>
                    <a href="<?= h(scan_self(['gs' => $i, 'gd' => $next])) ?>"><?= h($c['label']) ?><?=
                        $on ? ($gd === 'asc' ? ' &#9650;' : ' &#9660;') : '' ?></a>
                  <?php else: ?>
                    <?= h($c['label']) ?>
                  <?php endif; ?>
                </th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $r): ?>
            <tr data-url="<?= h((string)$r['url']) ?>"
                <?= isset($r['id']) ? 'data-sel="' . h((string)$r['id']) . '"' : '' ?>
                class="<?= !empty($r['sel']) ? 'sel ' : '' ?><?= h($r['class'] ?? '') ?>">
              <?php foreach ($r['cells'] as $i => $cell): ?>
                <td class="<?= h($cols[$i]['class'] ?? '') ?>"><?= $cell ?></td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="sc-hint" style="margin:-6px 0 10px">
        <?= h($o['hint'] ?? 'Ťuknutím riadok označíte, dvojitým ťuknutím potvrdíte. Hlavička stĺpca zoradí zoznam.') ?>
      </div>
    <?php endif; ?>

    <?php
    /* ---------- vlastné tlačidlá pod tabuľkou ---------- */
    if (!empty($o['buttons'])) {
        scan_buttons($o['buttons'], $selUrl, (bool)$rows, $selId);
    } elseif (!empty($o['bar'])) { ?>
      <div class="sc-bar">
        <?= $o['extra'] ?? '' ?>
        <a class="sc-btn green grow<?= $rows ? '' : ' off' ?>" data-grid-confirm
           href="<?= h($selUrl) ?>"><?= scan_icon('ok') ?><?= h($o['confirm'] ?? 'Výber') ?></a>
        <?php if (!empty($o['back'])): ?>
          <a class="sc-btn orange fix" href="<?= h((string)$o['back']) ?>"><?= scan_icon('back') ?>Späť</a>
        <?php endif; ?>
      </div>
    <?php }
}

/**
 * Lišta tlačidiel pod gridom.
 *
 * Každé tlačidlo je pole:
 *   label    text (môže obsahovať &lt;br&gt;)
 *   url      odkaz, alebo post = názov akcie formulára
 *   selurl   odkaz s miestom __SEL__ – doplní sa ID označeného riadku
 *            a prepíše sa aj pri ťuknutí na iný riadok
 *   hidden   skryté polia; hodnota __SEL__ sa správa rovnako
 *   sel      odkaz má smerovať priamo na označený riadok
 *   class, confirm, off
 */
function scan_buttons(array $btns, string $selUrl = '', bool $hasRows = true,
                      string $selId = ''): void
{
    $fill = static function (string $tpl) use ($selId): string {
        return str_replace('__SEL__', rawurlencode($selId), $tpl);
    };
    ?>
    <div class="sc-bar sc-bar-w">
      <?php foreach ($btns as $b):
          $cls = 'sc-btn ' . ($b['class'] ?? 'third');
          $needSel = !empty($b['sel']) || isset($b['selurl']);
          $off = !empty($b['off']) || ($needSel && (!$hasRows || $selId === '' && isset($b['selurl'])));
          if ($off) {
              $cls .= ' off';
          }
          $attr = '';
          if (!empty($b['confirm'])) {
              $attr .= ' data-confirm="' . h((string)$b['confirm']) . '"';
          }
          if (!empty($b['sel'])) {
              $attr .= ' data-grid-confirm';
          }
          if (isset($b['selurl'])) {
              $attr .= ' data-sel-url="' . h((string)$b['selurl']) . '"';
          }
          if (isset($b['post'])): ?>
            <form method="post" style="<?= str_contains($cls, 'fix') ? 'flex:0 1 32%' : 'flex:1 1 0' ?>;margin:0">
              <?= csrf_field() ?>
              <input type="hidden" name="act" value="<?= h((string)$b['post']) ?>">
              <?php foreach (($b['hidden'] ?? []) as $k => $v):
                  $isSel = (string)$v === '__SEL__'; ?>
                <input type="hidden" name="<?= h((string)$k) ?>"
                       value="<?= h($isSel ? $selId : (string)$v) ?>"
                       <?= $isSel ? 'data-sel-input' : '' ?>>
              <?php endforeach; ?>
              <button class="<?= h($cls) ?>" style="width:100%;margin:0"
                      <?= $off ? 'disabled' : '' ?><?= $attr ?>><?= $b['label'] ?></button>
            </form>
          <?php else: ?>
            <a class="<?= h($cls) ?>"
               href="<?= h((string)(!empty($b['sel'])
                   ? ($selUrl ?: '#')
                   : (isset($b['selurl']) ? $fill((string)$b['selurl']) : ($b['url'] ?? '#')))) ?>"<?= $attr ?>><?= $b['label'] ?></a>
          <?php endif;
      endforeach; ?>
    </div>
    <?php
}

/**
 * Lokácia podľa naskenovaného kódu na aktívnom sklade.
 * Podporuje aj tvar "SKL01/A-01-01" z etikety.
 */
function scan_find_location(string $code): ?array
{
    $code = trim($code);
    if ($code === '' || !scan_wh()) {
        return null;
    }
    if (str_contains($code, '/')) {
        $parts = explode('/', $code, 2);
        $code  = trim($parts[1]);
    }
    return DB::one(
        'SELECT l.*, w.code AS wh_code FROM locations l
         JOIN warehouses w ON w.id = l.warehouse_id
         WHERE l.warehouse_id = :w AND l.code = :k AND l.is_active = 1',
        ['w' => scan_wh(), 'k' => $code]
    );
}

/** Aktuálna pracovná lokácia (kontext skenovania) */
function scan_ctx_loc(): ?array
{
    $id = (int)($_SESSION['scan_ctx_loc'] ?? 0);
    if (!$id) {
        return null;
    }
    $l = DB::one('SELECT * FROM locations WHERE id = :i AND warehouse_id = :w',
                 ['i' => $id, 'w' => scan_wh()]);
    if (!$l) {
        unset($_SESSION['scan_ctx_loc']);
        return null;
    }
    return $l;
}

function scan_ctx_loc_set(int $id): void
{
    if ($id > 0) {
        $_SESSION['scan_ctx_loc'] = $id;
    } else {
        unset($_SESSION['scan_ctx_loc']);
    }
}
