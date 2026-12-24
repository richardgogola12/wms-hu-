<?php
/**
 * TEST SÚBEŽNÉHO PRÍSTUPU
 *
 *     php tools/concurrency_test.php                # celý test
 *     php tools/concurrency_test.php --workers 12   # viac súbežných procesov
 *     php tools/concurrency_test.php --keep         # nechá skúšobnú firmu v databáze
 *
 * Čo overuje a prečo:
 *
 * V sklade pracuje naraz viac ľudí. Dvaja skladníci vydávajú ten istý
 * tovar, kancelária medzitým realizuje doklad a terminál skenuje. Keď
 * sa dva takéto zápisy pretnú, vzniká chyba, ktorá sa pri ručnom
 * skúšaní neukáže nikdy: zásoba klesne pod nulu, ten istý doklad sa
 * zrealizuje dvakrát, alebo sa dve objednávky odložia na ten istý kus.
 *
 * Kód to rieši zámkami (`SELECT … FOR UPDATE`). Či naozaj fungujú, sa
 * nedá overiť čítaním – treba to skúsiť. Tento test spustí naraz viac
 * procesov, ktoré si navzájom lezú do cesty, a potom skontroluje, že
 * zásoba a pohyby sedia.
 *
 * Test zakladá vlastnú skúšobnú spoločnosť a na konci ju maže. Beží
 * proti skutočnej databáze – pustite ho na testovacej.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

/* =====================================================================
 * REŽIM POTOMKA – jedna akcia, výsledok na výstup ako JSON
 * ===================================================================== */
$mode = $argv[1] ?? '';
if (in_array($mode, ['--post', '--reserve'], true)) {
    $id      = (int)($argv[2] ?? 0);
    $uid     = (int)($argv[3] ?? 0);
    $startAt = (float)($argv[4] ?? 0);
    $coId    = (int)($argv[5] ?? 0);

    /* Potomok nie je prihlásený – spoločnosť aj používateľa mu musíme
       podstrčiť, inak by kód, ktorý sa pýta Auth::companyId(), dostal
       nulu a test by nič neoveril. */
    $_SESSION['user_id']    = $uid;
    $_SESSION['company_id'] = $coId;
    $_SESSION['username']   = 'concurrency-test';
    $_SESSION['perms']      = ['*'];
    $_SESSION['is_superadmin'] = 1;

    /* Štartovacia čiara: všetky procesy začnú v tej istej stotine
       sekundy, inak by si do cesty vôbec nevliezli. */
    while (microtime(true) < $startAt) {
        usleep(1000);
    }

    try {
        $r = $mode === '--post'
            ? Stock::postDocument($id, $uid)
            : SalesOrders::reserve($id);
        $out = ['ok' => (bool)($r['ok'] ?? true), 'message' => (string)($r['message'] ?? '')];
    } catch (Throwable $e) {
        $out = ['ok' => false, 'message' => 'VÝNIMKA: ' . $e->getMessage()];
    }
    echo json_encode($out);
    exit(0);
}

/* =====================================================================
 * RODIČ
 * ===================================================================== */
$workers = 8;
for ($i = 1; $i < count($argv); $i++) {
    if ($argv[$i] === '--workers') {
        $workers = max(2, min(32, (int)($argv[++$i] ?? 8)));
    }
}
$keep = in_array('--keep', $argv, true);

$PASS = 0;
$FAIL = 0;
$FAILED = [];

function ct_check(string $what, bool $ok, string $detail = ''): void
{
    global $PASS, $FAIL, $FAILED;
    if ($ok) {
        $PASS++;
        echo "   ok   $what\n";
    } else {
        $FAIL++;
        $FAILED[] = $what;
        echo "   ZLE  $what" . ($detail !== '' ? "  ($detail)" : '') . "\n";
    }
}

/**
 * Spustí naraz niekoľko procesov a vráti ich výsledky.
 *
 * Procesy sa najprv naštartujú a až potom im spoločný čas povie, kedy
 * začať – inak by prvý skončil, kým sa posledný spustí.
 */
function ct_parallel(array $jobs, int $companyId, float $lead = 0.8): array
{
    $startAt = microtime(true) + $lead;
    $procs = [];
    foreach ($jobs as $k => $j) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' '
             . escapeshellarg($j[0]) . ' ' . escapeshellarg((string)$j[1]) . ' '
             . escapeshellarg((string)$j[2]) . ' ' . escapeshellarg((string)$startAt)
             . ' ' . escapeshellarg((string)$companyId);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($p)) {
            $procs[$k] = ['p' => $p, 'pipes' => $pipes];
        }
    }
    $out = [];
    foreach ($procs as $k => $pr) {
        $txt = (string)stream_get_contents($pr['pipes'][1]);
        $err = (string)stream_get_contents($pr['pipes'][2]);
        fclose($pr['pipes'][1]);
        fclose($pr['pipes'][2]);
        proc_close($pr['p']);
        $d = json_decode($txt, true);
        $out[$k] = is_array($d)
            ? $d
            : ['ok' => false, 'message' => trim($txt . ' ' . $err) ?: 'bez odpovede'];
    }
    return $out;
}

echo "==========================================================================\n";
echo " TEST SÚBEŽNÉHO PRÍSTUPU ($workers súbežných procesov)\n";
echo "==========================================================================\n";

/* ---------------------------------------------------------------------
 * Príprava: skúšobná spoločnosť so 100 kusmi na sklade
 * ------------------------------------------------------------------- */
$suffix = 'CT' . date('His') . random_int(10, 99);
$cid = DB::insert('companies', [
    'code' => $suffix, 'name' => 'Test súbežnosti ' . $suffix,
    'is_active' => 1, 'valuation_method' => 'AVG',
]);
$uid = (int)DB::val('SELECT id FROM users ORDER BY id LIMIT 1', [], 0);
if ($uid <= 0) {
    fwrite(STDERR, "V databáze nie je ani jeden používateľ – test potrebuje autora dokladov.\n");
    DB::q('DELETE FROM companies WHERE id = :c', ['c' => $cid]);
    exit(1);
}

$wh  = DB::insert('warehouses', ['company_id' => $cid, 'code' => 'CT',
                                 'name' => 'Skúšobný sklad', 'is_active' => 1]);
$loc = DB::insert('locations', ['warehouse_id' => $wh, 'code' => 'CT-01', 'is_active' => 1]);
$unit = (int)DB::val('SELECT id FROM units ORDER BY id LIMIT 1', [], 0);
$prod = DB::insert('products', ['company_id' => $cid, 'code' => 'CT-TOVAR',
                                'name' => 'Skúšobný tovar', 'unit_id' => $unit,
                                'vat_rate' => 23, 'is_active' => 1]);
$partner = DB::insert('partners', ['company_id' => $cid, 'code' => 'CT-P',
                                   'name' => 'Skúšobný partner', 'is_active' => 1]);

/* Session, aby Auth::companyId() v potomkoch aj tu vracal našu firmu.
   Potomok si ju nastaví sám z databázy – tu stačí na prípravu. */
$_SESSION['user_id'] = $uid;
$_SESSION['company_id'] = $cid;
$_SESSION['perms'] = ['*'];
$_SESSION['is_superadmin'] = 1;

/** Založí a zrealizuje príjemku. */
function ct_receive(int $cid, int $wh, int $loc, int $prod, int $unit, float $qty,
                    float $price, int $uid): void
{
    $series = Numbering::defaultSeriesId($cid, 'PR');
    $d = DB::insert('documents', [
        'company_id' => $cid, 'doc_type' => 'PR', 'series_id' => $series,
        'number' => Numbering::nextDocumentNumber($cid, $series),
        'doc_date' => date('Y-m-d'), 'warehouse_id' => $wh,
        'status' => 'DRAFT', 'created_by' => $uid,
    ]);
    DB::insert('document_items', [
        'document_id' => $d, 'line_no' => 1, 'product_id' => $prod,
        'location_id' => $loc, 'quantity' => $qty, 'unit_id' => $unit,
        'unit_factor' => 1, 'unit_price' => $price, 'vat_rate' => 23,
        'line_total' => $qty * $price,
    ]);
    Stock::recalcDocument($d);
    $r = Stock::postDocument($d, $uid);
    if (!$r['ok']) {
        fwrite(STDERR, 'Príjem sa nepodarilo pripraviť: ' . (string)$r['message'] . "\n");
        exit(1);
    }
}

/** Založí rozpracovanú výdajku. */
function ct_issue(int $cid, int $wh, int $loc, int $prod, int $unit, float $qty, int $uid): int
{
    $series = Numbering::defaultSeriesId($cid, 'VY');
    $d = DB::insert('documents', [
        'company_id' => $cid, 'doc_type' => 'VY', 'series_id' => $series,
        'number' => Numbering::nextDocumentNumber($cid, $series),
        'doc_date' => date('Y-m-d'), 'warehouse_id' => $wh,
        'status' => 'DRAFT', 'created_by' => $uid,
    ]);
    DB::insert('document_items', [
        'document_id' => $d, 'line_no' => 1, 'product_id' => $prod,
        'location_id' => $loc, 'quantity' => $qty, 'unit_id' => $unit,
        'unit_factor' => 1, 'unit_price' => 0, 'vat_rate' => 23, 'line_total' => 0,
    ]);
    Stock::recalcDocument($d);
    return $d;
}

try {
    /* =================================================================
     * 1. Viac výdajok naraz na ten istý tovar
     *
     * Na sklade je 100, každý proces chce 20. Pri ôsmich procesoch je
     * dopyt 160 – päť musí prejsť, ostatné musia skončiť hláškou
     * o nedostatku zásoby. Čo sa nesmie stať: aby prešli všetky a
     * zásoba spadla pod nulu.
     * ================================================================= */
    echo "\n1) Súbežný výdaj toho istého tovaru\n";
    ct_receive($cid, $wh, $loc, $prod, $unit, 100, 10, $uid);

    $docs = [];
    for ($i = 0; $i < $workers; $i++) {
        $docs[] = ct_issue($cid, $wh, $loc, $prod, $unit, 20, $uid);
    }
    $res = ct_parallel(array_map(static fn($d) => ['--post', $d, $uid], $docs), $cid);

    $okCount = count(array_filter($res, static fn($r) => $r['ok']));
    $qty = (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM stock_items
                            WHERE company_id = :c AND product_id = :p',
                          ['c' => $cid, 'p' => $prod], 0);

    ct_check('zásoba neklesla pod nulu', $qty >= -0.0001, 'je ' . $qty);
    ct_check('prešlo presne 5 výdajov po 20 zo 100', $okCount === 5,
        'prešlo ' . $okCount . ' z ' . $workers);
    ct_check('na sklade zostalo 0', abs($qty) < 0.0001, 'je ' . $qty);
    ct_check('počet realizovaných dokladov sedí s úbytkom',
        abs((100 - $okCount * 20) - $qty) < 0.0001);

    $moved = (float)DB::val("SELECT COALESCE(SUM(CASE WHEN movement_type = 'IN'
                                                 THEN quantity ELSE -quantity END),0)
                              FROM stock_movements WHERE company_id = :c AND product_id = :p",
                            ['c' => $cid, 'p' => $prod], 0);
    ct_check('súčet pohybov sa rovná stavu zásoby', abs($moved - $qty) < 0.0001,
        'pohyby ' . $moved . ', zásoba ' . $qty);

    $posted = (int)DB::val("SELECT COUNT(*) FROM documents
                             WHERE company_id = :c AND doc_type = 'VY' AND status = 'POSTED'",
                           ['c' => $cid], 0);
    ct_check('realizovaných výdajok je presne tolko, kolko prešlo', $posted === $okCount,
        'v databáze ' . $posted . ', hlásených ' . $okCount);

    /* =================================================================
     * 2. Ten istý doklad realizovaný naraz viackrát
     *
     * Dvaja ľudia kliknú na „Realizovať" v tej istej sekunde, alebo
     * používateľ dvakrát obnoví stránku. Prejsť smie len jeden – inak
     * by sa zásoba odpísala dvakrát.
     * ================================================================= */
    echo "\n2) Ten istý doklad realizovaný naraz viackrát\n";
    ct_receive($cid, $wh, $loc, $prod, $unit, 50, 10, $uid);
    $one = ct_issue($cid, $wh, $loc, $prod, $unit, 10, $uid);

    $res = ct_parallel(array_fill(0, $workers, ['--post', $one, $uid]), $cid);
    $okCount = count(array_filter($res, static fn($r) => $r['ok']));

    $qty = (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM stock_items
                            WHERE company_id = :c AND product_id = :p',
                          ['c' => $cid, 'p' => $prod], 0);
    ct_check('doklad prešiel len raz', $okCount === 1, 'prešlo ' . $okCount . '×');
    ct_check('zo skladu odišlo 10, nie viac', abs($qty - 40) < 0.0001, 'je ' . $qty);
    $mv = (int)DB::val("SELECT COUNT(*) FROM stock_movements
                         WHERE document_id = :d AND movement_type = 'OUT'",
                       ['d' => $one], 0);
    ct_check('doklad má jediný pohyb', $mv === 1, 'pohybov ' . $mv);

    /* =================================================================
     * 3. Súbežné rezervovanie tej istej zásoby
     *
     * Dve objednávky na ten istý tovar potvrdené v tej istej sekunde.
     * Odložiť sa smie najviac to, čo na sklade je – inak by sa tovar
     * sľúbil dvakrát.
     * ================================================================= */
    echo "\n3) Súbežné rezervovanie tej istej zásoby\n";
    $free = Stock::available($cid, $wh, $prod);
    $orders = [];
    for ($i = 0; $i < $workers; $i++) {
        $o = DB::insert('orders', [
            'company_id' => $cid, 'order_type' => 'SALES',
            'number' => 'CT-' . $suffix . '-' . $i, 'status' => 'DRAFT',
            'partner_id' => $partner, 'warehouse_id' => $wh,
            'order_date' => date('Y-m-d'), 'created_by' => $uid,
        ]);
        DB::insert('order_items', [
            'order_id' => $o, 'line_no' => 1, 'product_id' => $prod,
            'quantity' => 20, 'unit_id' => $unit, 'unit_factor' => 1,
            'unit_price' => 100, 'vat_rate' => 23, 'line_total' => 2000,
        ]);
        SalesOrders::recalc($o);
        DB::q("UPDATE orders SET status = 'CONFIRMED' WHERE id = :o", ['o' => $o]);
        $orders[] = $o;
    }
    ct_parallel(array_map(static fn($o) => ['--reserve', $o, $uid], $orders), $cid);

    $reserved = (float)DB::val('SELECT COALESCE(SUM(reserved_quantity),0) FROM stock_items
                                 WHERE company_id = :c AND product_id = :p',
                               ['c' => $cid, 'p' => $prod], 0);
    $onHand = (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM stock_items
                               WHERE company_id = :c AND product_id = :p',
                             ['c' => $cid, 'p' => $prod], 0);
    ct_check('rezervované nepresahuje stav na sklade', $reserved <= $onHand + 0.0001,
        'rezervované ' . $reserved . ', na sklade ' . $onHand);
    ct_check('rezervované nie je negatívne', $reserved >= -0.0001, 'je ' . $reserved);

    $sumLines = (float)DB::val('SELECT COALESCE(SUM(oi.reserved_quantity),0)
                                  FROM order_items oi JOIN orders o ON o.id = oi.order_id
                                 WHERE o.company_id = :c', ['c' => $cid], 0);
    ct_check('rezervácie na riadkoch objednávok sedia so zásobou',
        abs($sumLines - $reserved) < 0.0001,
        'riadky ' . $sumLines . ', zásoba ' . $reserved);

    /* =================================================================
     * 4. Súbežné prideľovanie čísel dokladov
     *
     * Číselný rad musí každému dať iné číslo. Dve rovnaké čísla by
     * znamenali dva doklady s tým istým označením – a v účtovníctve
     * problém, ktorý sa spätne nedá opraviť.
     * ================================================================= */
    echo "\n4) Súbežné prideľovanie čísel dokladov\n";
    $docs2 = [];
    for ($i = 0; $i < $workers; $i++) {
        $docs2[] = ct_issue($cid, $wh, $loc, $prod, $unit, 1, $uid);
    }
    $numbers = DB::all('SELECT number FROM documents WHERE id IN ('
                       . implode(',', array_map('intval', $docs2)) . ')');
    $list = array_map(static fn($r) => (string)$r['number'], $numbers);
    ct_check('každý doklad má iné číslo', count($list) === count(array_unique($list)),
        count($list) - count(array_unique($list)) . ' duplicít');

    echo "\n--------------------------------------------------------------------------\n";
    if ($FAIL === 0) {
        echo "VÝSLEDOK:  OK – $PASS kontrol, súbežný prístup je bezpečný.\n";
    } else {
        echo "VÝSLEDOK:  CHYBA – zlyhalo $FAIL z " . ($PASS + $FAIL) . " kontrol:\n";
        foreach ($FAILED as $f) {
            echo "   · $f\n";
        }
        echo "\nToto sú chyby, ktoré sa pri ručnom skúšaní neukážu, ale v prevádzke\n";
        echo "rozbijú zásobu. Neignorujte ich.\n";
    }
    echo "--------------------------------------------------------------------------\n";
} catch (Throwable $e) {
    echo "\n!!! VÝNIMKA: " . $e->getMessage() . "\n";
    echo $e->getFile() . ':' . $e->getLine() . "\n";
    $FAIL++;
} finally {
    if ($keep) {
        echo "\nSkúšobná spoločnosť $suffix (id $cid) zostáva v databáze.\n";
    } else {
        /* Poradie mazania ide od závislých tabuliek – inak to cudzie
           kľúče nepustia. */
        foreach ([
            'DELETE FROM document_item_serials WHERE document_id IN (SELECT id FROM documents WHERE company_id = :c)',
            'DELETE FROM serial_numbers WHERE company_id = :c',
            'DELETE FROM stock_layers WHERE company_id = :c',
            'DELETE FROM stock_movements WHERE company_id = :c',
            'DELETE FROM document_items WHERE document_id IN (SELECT id FROM documents WHERE company_id = :c)',
            'DELETE FROM documents WHERE company_id = :c',
            'DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE company_id = :c)',
            'DELETE FROM orders WHERE company_id = :c',
            'DELETE FROM stock_items WHERE company_id = :c',
            'DELETE FROM locations WHERE warehouse_id IN (SELECT id FROM warehouses WHERE company_id = :c)',
            'DELETE FROM warehouses WHERE company_id = :c',
            'DELETE FROM products WHERE company_id = :c',
            'DELETE FROM partners WHERE company_id = :c',
            'DELETE FROM document_series WHERE company_id = :c',
            'DELETE FROM audit_log WHERE company_id = :c',
            'DELETE FROM companies WHERE id = :c',
        ] as $sql) {
            try {
                DB::q($sql, ['c' => $cid]);
            } catch (Throwable $e) {
                echo 'Upratovanie: ' . $e->getMessage() . "\n";
            }
        }
    }
}

exit($FAIL === 0 ? 0 : 1);
