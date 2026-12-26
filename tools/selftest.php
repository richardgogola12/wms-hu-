<?php
/**
 * TESTOVACIA SADA – overenie skladovej logiky proti skutočnej databáze
 *
 *     php tools/selftest.php
 *
 * Vytvorí dočasnú testovaciu spoločnosť, prebehne v nej reálne scenáre
 * (príjem, výdaj, prevod, storno, inventúra, objednávka, rezervácie…),
 * overí výsledky a nakoniec po sebe všetko upratá.
 *
 * Prečo to existuje: statická analýza overí, že kód odkazuje na existujúce
 * stĺpce a je syntakticky v poriadku, ale nepovie nič o tom, či čísla
 * vychádzajú. Tieto testy sú jediné, ktoré zachytia tichú chybu vo výpočte
 * stavu zásob alebo váženej ceny.
 *
 * BEZPEČNOSŤ: testy pracujú výhradne vo vlastnej spoločnosti, ktorú si
 * vytvoria, a na konci ju zmažú. Nedotýkajú sa ostrých dát. Napriek tomu
 * ich odporúčam púšťať na testovacej kópii databázy.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';
/* Pomocné funkcie terminálu – testujú sa aj tie, lebo skladník pracuje
   s nimi a nie s triedami v src/. */
require __DIR__ . '/../public/scan/_boot.php';

/* ====================================================================
 * Drobný testovací rámec
 * ==================================================================== */
$PASS = 0;
$FAIL = 0;
$FAILED_NAMES = [];
$currentGroup = '';

function group(string $name): void
{
    global $currentGroup;
    $currentGroup = $name;
    echo "\n" . $name . "\n" . str_repeat('-', mb_strlen($name)) . "\n";
}

function check(string $what, bool $ok, string $detail = ''): void
{
    global $PASS, $FAIL, $FAILED_NAMES, $currentGroup;
    if ($ok) {
        $PASS++;
        echo '  [OK]   ' . $what . ($detail !== '' ? '  (' . $detail . ')' : '') . "\n";
    } else {
        $FAIL++;
        $FAILED_NAMES[] = $currentGroup . ' → ' . $what;
        echo '  [CHYBA] ' . $what . ($detail !== '' ? '  (' . $detail . ')' : '') . "\n";
    }
}

function near(float $a, float $b, float $eps = 0.001): bool
{
    return abs($a - $b) < $eps;
}

/* ====================================================================
 * Príprava testovacieho prostredia
 * ==================================================================== */
echo "==========================================================\n";
echo " TESTOVACIA SADA – skladová logika\n";
echo "==========================================================\n";

$suffix = date('YmdHis') . '_' . random_int(100, 999);
$cid = 0;
$uid = 0;

try {
    $uid = (int)DB::val('SELECT id FROM users ORDER BY id LIMIT 1', [], 0);
    if (!$uid) {
        die("V databáze nie je žiadny používateľ – spustite najprv tools/sql/schema.sql.\n");
    }

    $cid = DB::insert('companies', [
        'code'     => 'TEST' . substr($suffix, -6),
        'name'     => 'TESTOVACIA SPOLOČNOSŤ (selftest)',
        'currency' => 'EUR',
        'is_active' => 1,
    ]);
    $_SESSION['user_id']    = $uid;
    $_SESSION['company_id'] = $cid;

    $whA = DB::insert('warehouses', ['company_id' => $cid, 'code' => 'TA', 'name' => 'Test sklad A', 'is_active' => 1]);
    $whB = DB::insert('warehouses', ['company_id' => $cid, 'code' => 'TB', 'name' => 'Test sklad B', 'is_active' => 1]);
    $locA1 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'A-01', 'is_active' => 1]);
    $locA2 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'A-02', 'is_active' => 1]);
    $locB1 = DB::insert('locations', ['warehouse_id' => $whB, 'code' => 'B-01', 'is_active' => 1]);

    $unit = (int)DB::val("SELECT id FROM units WHERE code = 'ks' LIMIT 1", [], 0)
         ?: (int)DB::val('SELECT id FROM units ORDER BY id LIMIT 1', [], 0);

    $p1 = DB::insert('products', ['company_id' => $cid, 'code' => 'T-001', 'name' => 'Testovací tovar 1',
        'unit_id' => $unit, 'vat_rate' => 23, 'purchase_price' => 10, 'min_stock' => 5, 'max_stock' => 100, 'is_active' => 1]);
    $p2 = DB::insert('products', ['company_id' => $cid, 'code' => 'T-002', 'name' => 'Testovací tovar 2',
        'unit_id' => $unit, 'vat_rate' => 23, 'purchase_price' => 4, 'is_active' => 1]);

    $partner = DB::insert('partners', ['company_id' => $cid, 'code' => 'TP1', 'name' => 'Testovací dodávateľ',
        'partner_type' => 'SUPPLIER', 'is_active' => 1]);

    /* pomocné funkcie ------------------------------------------------ */
    $mkDoc = function (string $type, int $wh, array $lines, ?int $targetWh = null, ?int $orderId = null)
                use ($cid, $uid, $partner): int {
        $series = Numbering::defaultSeriesId($cid, $type);
        $number = Numbering::nextDocumentNumber($cid, $series);
        $docId = DB::insert('documents', [
            'company_id' => $cid, 'doc_type' => $type, 'series_id' => $series, 'number' => $number,
            'doc_date' => date('Y-m-d'), 'warehouse_id' => $wh,
            'target_warehouse_id' => $targetWh, 'partner_id' => $partner,
            'status' => 'DRAFT', 'order_id' => $orderId, 'created_by' => $uid,
        ]);
        $n = 1;
        foreach ($lines as $l) {
            DB::insert('document_items', [
                'document_id' => $docId, 'line_no' => $n++,
                'product_id' => $l['p'], 'location_id' => $l['loc'] ?? 0,
                'target_location_id' => $l['tloc'] ?? 0,
                'batch_no' => $l['batch'] ?? '',
                'quantity' => $l['q'], 'unit_id' => $l['unit'] ?? 0,
                'unit_price' => $l['price'] ?? 0, 'vat_rate' => 23,
                'line_total' => round($l['q'] * ($l['price'] ?? 0), 2),
            ]);
        }
        DB::q('UPDATE document_items SET unit_id = :u WHERE document_id = :d AND unit_id = 0',
              ['u' => $GLOBALS['unitId'], 'd' => $docId]);
        Stock::recalcDocument($docId);
        return $docId;
    };
    $GLOBALS['unitId'] = $unit;

    $qtyAt = function (int $wh, int $pid, int $loc = 0, string $batch = '') use ($cid): float {
        return (float)DB::val(
            'SELECT COALESCE(SUM(quantity),0) FROM stock_items
             WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
               AND location_id = :l AND batch_no = :b',
            ['c' => $cid, 'w' => $wh, 'p' => $pid, 'l' => $loc, 'b' => $batch], 0.0);
    };
    $totalQty = function (int $pid) use ($cid): float {
        return (float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM stock_items
                               WHERE company_id = :c AND product_id = :p', ['c' => $cid, 'p' => $pid], 0.0);
    };
    $avgPrice = function (int $wh, int $pid, int $loc = 0) use ($cid): float {
        return (float)DB::val('SELECT avg_price FROM stock_items
                               WHERE company_id = :c AND warehouse_id = :w AND product_id = :p AND location_id = :l',
                              ['c' => $cid, 'w' => $wh, 'p' => $pid, 'l' => $loc], 0.0);
    };

    /* ================================================================
     * 1. PRÍJEM
     * ================================================================ */
    group('1. Príjem na sklad');
    $d1 = $mkDoc('PR', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 100, 'price' => 10]]);
    $r = Stock::postDocument($d1, $uid);
    check('príjemka sa zrealizovala', $r['ok'], $r['message'] ?? '');
    check('stav na lokácii je 100', near($qtyAt($whA, $p1, $locA1), 100), 'je ' . $qtyAt($whA, $p1, $locA1));
    check('vznikol jeden pohyb',
        (int)DB::val('SELECT COUNT(*) FROM stock_movements WHERE document_id = :d', ['d' => $d1], 0) === 1);
    check('doklad je v stave POSTED',
        DB::val('SELECT status FROM documents WHERE id = :d', ['d' => $d1]) === 'POSTED');

    /* ================================================================
     * 2. VÁŽENÁ PRIEMERNÁ CENA
     * ================================================================ */
    group('2. Vážená priemerná cena');
    $d2 = $mkDoc('PR', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 100, 'price' => 20]]);
    Stock::postDocument($d2, $uid);
    check('stav je 200', near($qtyAt($whA, $p1, $locA1), 200));
    check('priemerná cena je 15 (100×10 + 100×20)', near($avgPrice($whA, $p1, $locA1), 15),
        'je ' . $avgPrice($whA, $p1, $locA1));

    /* ================================================================
     * 3. VÝDAJ A OCHRANA PRED ZÁPORNOU ZÁSOBOU
     * ================================================================ */
    group('3. Výdaj a ochrana pred zápornou zásobou');
    $d3 = $mkDoc('VY', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 50, 'price' => 15]]);
    $r = Stock::postDocument($d3, $uid);
    check('výdajka prešla', $r['ok']);
    check('stav klesol na 150', near($qtyAt($whA, $p1, $locA1), 150));
    check('cena sa výdajom nezmenila', near($avgPrice($whA, $p1, $locA1), 15));

    $d4 = $mkDoc('VY', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 9999, 'price' => 15]]);
    $r = Stock::postDocument($d4, $uid);
    check('výdaj nad stav bol ODMIETNUTÝ', !$r['ok'], $r['message'] ?? '');
    check('stav zostal 150 (nič sa nezapísalo)', near($qtyAt($whA, $p1, $locA1), 150));
    check('odmietnutý doklad nie je POSTED',
        DB::val('SELECT status FROM documents WHERE id = :d', ['d' => $d4]) !== 'POSTED');

    /* ================================================================
     * 4. JEDEN TOVAR NA VIACERÝCH LOKÁCIÁCH
     * ================================================================ */
    group('4. Jeden tovar na viacerých lokáciách');
    $d5 = $mkDoc('PR', $whA, [
        ['p' => $p2, 'loc' => $locA1, 'q' => 60, 'price' => 4],
        ['p' => $p2, 'loc' => $locA2, 'q' => 40, 'price' => 4],
    ]);
    Stock::postDocument($d5, $uid);
    check('na A-01 je 60', near($qtyAt($whA, $p2, $locA1), 60));
    check('na A-02 je 40', near($qtyAt($whA, $p2, $locA2), 40));
    check('spolu 100', near($totalQty($p2), 100));

    $d6 = $mkDoc('VY', $whA, [['p' => $p2, 'loc' => $locA2, 'q' => 50, 'price' => 4]]);
    $r = Stock::postDocument($d6, $uid);
    check('výdaj 50 z lokácie, kde je len 40, ODMIETNUTÝ', !$r['ok']);
    check('kontrola je na úrovni lokácie, nie skladu', near($qtyAt($whA, $p2, $locA2), 40));

    /* ================================================================
     * 5. PREVOD MEDZI SKLADMI S LOKÁCIAMI
     * ================================================================ */
    group('5. Prevod medzi skladmi');
    $d7 = $mkDoc('PP', $whA, [['p' => $p2, 'loc' => $locA1, 'tloc' => $locB1, 'q' => 25, 'price' => 4]], $whB);
    $r = Stock::postDocument($d7, $uid);
    check('prevodka prešla', $r['ok'], $r['message'] ?? '');
    check('na zdroji ubudlo (60 → 35)', near($qtyAt($whA, $p2, $locA1), 35));
    check('na cieľovej lokácii pribudlo 25', near($qtyAt($whB, $p2, $locB1), 25));
    check('celkové množstvo sa nezmenilo', near($totalQty($p2), 100));
    check('vznikli dva pohyby (výdaj + príjem)',
        (int)DB::val('SELECT COUNT(*) FROM stock_movements WHERE document_id = :d', ['d' => $d7], 0) === 2);

    /* ================================================================
     * 6. STORNO
     * ================================================================ */
    group('6. Storno realizovaného dokladu');
    $before = $qtyAt($whA, $p1, $locA1);
    $r = Stock::cancelDocument($d3, $uid, 'test storna');
    check('storno prešlo', $r['ok'], $r['message'] ?? '');
    check('stav sa vrátil o vydaných 50 späť', near($qtyAt($whA, $p1, $locA1), $before + 50),
        'z ' . $before . ' na ' . $qtyAt($whA, $p1, $locA1));
    check('doklad je stornovaný',
        DB::val('SELECT status FROM documents WHERE id = :d', ['d' => $d3]) === 'CANCELLED');
    check('pôvodné pohyby zostali v histórii',
        (int)DB::val('SELECT COUNT(*) FROM stock_movements WHERE document_id = :d', ['d' => $d3], 0) >= 2);

    /* ================================================================
     * 7. REZERVÁCIE
     * ================================================================ */
    group('7. Rezervácie zásob');
    $d8 = $mkDoc('VY', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 30, 'price' => 15]]);
    DB::q("UPDATE documents SET status = 'CONFIRMED' WHERE id = :d", ['d' => $d8]);
    Stock::reserveDocument($d8);
    $res = (float)DB::val('SELECT reserved_quantity FROM stock_items
                           WHERE company_id = :c AND warehouse_id = :w AND product_id = :p AND location_id = :l',
                          ['c' => $cid, 'w' => $whA, 'p' => $p1, 'l' => $locA1], 0.0);
    check('potvrdením sa rezervovalo 30', near($res, 30), 'je ' . $res);
    check('dostupné = stav − rezervované', near(Stock::available($cid, $whA, $p1, $locA1),
        $qtyAt($whA, $p1, $locA1) - 30));
    /* výdaj nad voľné množstvo musí byť odmietnutý, kým rezervácia platí */
    $freeQty = Stock::available($cid, $whA, $p1, $locA1);
    $onHandQ = $qtyAt($whA, $p1, $locA1);
    $d8b = $mkDoc('VY', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => $onHandQ, 'price' => 15]]);
    $r = Stock::postDocument($d8b, $uid);
    check('výdaj celého stavu pri cudzej rezervácii ODMIETNUTÝ', !$r['ok'], $r['message'] ?? '');
    check('hláška vysvetlí, koľko je voľné',
        !$r['ok'] && str_contains(mb_strtolower((string)$r['message']), 'rezerv'));
    check('stav sa nezmenil', near($qtyAt($whA, $p1, $locA1), $onHandQ));

    /* voľná časť sa vydať dá */
    if ($freeQty > 1) {
        $d8c = $mkDoc('VY', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => $freeQty, 'price' => 15]]);
        $r = Stock::postDocument($d8c, $uid);
        check('výdaj voľnej časti prešiel', $r['ok'], $r['message'] ?? '');
        Stock::cancelDocument($d8c, $uid, 'test');
    }

    Stock::releaseDocument($d8);
    $res = (float)DB::val('SELECT reserved_quantity FROM stock_items
                           WHERE company_id = :c AND warehouse_id = :w AND product_id = :p AND location_id = :l',
                          ['c' => $cid, 'w' => $whA, 'p' => $p1, 'l' => $locA1], 0.0);
    check('uvoľnením sa rezervácia vynulovala', near($res, 0));

    /* ================================================================
     * 8. UZÁVIERKA OBDOBIA
     * ================================================================ */
    group('8. Uzávierka obdobia');
    DB::q('UPDATE companies SET locked_until = :d WHERE id = :c',
          ['d' => date('Y-m-d'), 'c' => $cid]);
    $d9 = $mkDoc('PR', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 5, 'price' => 10]]);
    $r = Stock::postDocument($d9, $uid);
    check('doklad v uzavretom období sa NEZAÚČTOVAL', !$r['ok'], $r['message'] ?? '');
    DB::q('UPDATE companies SET locked_until = NULL WHERE id = :c', ['c' => $cid]);
    $r = Stock::postDocument($d9, $uid);
    check('po odomknutí obdobia prešiel', $r['ok']);

    /* ================================================================
     * 9. OBJEDNÁVKA A JEJ PLNENIE
     * ================================================================ */
    group('9. Objednávka a jej plnenie');
    $ordId = DB::insert('orders', [
        'company_id' => $cid, 'warehouse_id' => $whA, 'partner_id' => $partner,
        'number' => Orders::nextNumber($cid), 'status' => 'SENT',
        'order_date' => date('Y-m-d'), 'created_by' => $uid,
    ]);
    DB::insert('order_items', ['order_id' => $ordId, 'line_no' => 1, 'product_id' => $p1,
        'quantity' => 100, 'unit_id' => $unit, 'unit_price' => 10, 'vat_rate' => 23, 'line_total' => 1000]);
    Orders::recalc($ordId);

    $dr1 = $mkDoc('PR', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 60, 'price' => 10]], null, $ordId);
    Stock::postDocument($dr1, $uid);
    $st = DB::val('SELECT status FROM orders WHERE id = :o', ['o' => $ordId]);
    $rec = (float)DB::val('SELECT received_quantity FROM order_items WHERE order_id = :o', ['o' => $ordId], 0.0);
    check('po prvej dodávke je stav PARTIAL', $st === 'PARTIAL', 'je ' . $st);
    check('evidované dodané 60', near($rec, 60), 'je ' . $rec);

    $dr2 = $mkDoc('PR', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 40, 'price' => 10]], null, $ordId);
    Stock::postDocument($dr2, $uid);
    $st = DB::val('SELECT status FROM orders WHERE id = :o', ['o' => $ordId]);
    check('po druhej dodávke je COMPLETED', $st === 'COMPLETED', 'je ' . $st);

    Stock::cancelDocument($dr2, $uid, 'test');
    $st = DB::val('SELECT status FROM orders WHERE id = :o', ['o' => $ordId]);
    $rec = (float)DB::val('SELECT received_quantity FROM order_items WHERE order_id = :o', ['o' => $ordId], 0.0);
    check('storno príjemky vrátilo objednávku na PARTIAL', $st === 'PARTIAL', 'je ' . $st);
    check('evidované dodané kleslo späť na 60', near($rec, 60), 'je ' . $rec);

    /* ================================================================
     * 10. ČÍSLOVANIE
     * ================================================================ */
    group('10. Číslovanie dokladov');
    $series = Numbering::defaultSeriesId($cid, 'PR');
    $n1 = Numbering::nextDocumentNumber($cid, $series);
    $n2 = Numbering::nextDocumentNumber($cid, $series);
    check('dve po sebe idúce čísla sú rôzne', $n1 !== $n2, $n1 . ' vs ' . $n2);
    $dup = (int)DB::val('SELECT COUNT(*) FROM (SELECT number FROM documents WHERE company_id = :c
                         GROUP BY number HAVING COUNT(*) > 1) t', ['c' => $cid], 0);
    check('žiadne duplicitné číslo dokladu', $dup === 0);

    /* ================================================================
     * 11. INVENTÚRA
     * ================================================================ */
    group('11. Inventúra');
    $invId = DB::insert('inventories', [
        'company_id' => $cid, 'warehouse_id' => $whA, 'number' => Numbering::nextInventoryNumber($cid),
        'name' => 'Test inventúra', 'status' => 'OPEN', 'inventory_date' => date('Y-m-d'),
        'created_by' => $uid,
    ]);
    Inventory::generateItems($invId);
    $cnt = (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE inventory_id = :i', ['i' => $invId], 0);
    check('inventúra sa naplnila položkami', $cnt > 0, $cnt . ' položiek');

    $item = DB::one('SELECT * FROM inventory_items WHERE inventory_id = :i AND product_id = :p LIMIT 1',
                    ['i' => $invId, 'p' => $p2]);
    if ($item) {
        $sys = (float)$item['system_quantity'];
        Inventory::saveCount((int)$item['id'], $sys - 5, $uid, 'test manko');
        $diff = (float)DB::val('SELECT difference_quantity FROM inventory_items WHERE id = :i',
                               ['i' => (int)$item['id']], 0.0);
        check('rozdiel sa vypočítal ako −5', near($diff, -5), 'je ' . $diff);
    } else {
        check('nájdená položka inventúry pre tovar 2', false);
    }

    /* ================================================================
     * 12. KONTROLA INTEGRITY
     * ================================================================ */
    group('12. Kontrola integrity nad testovacími dátami');
    $res = Integrity::run($cid);
    $stockCheck = $res['checks'][0];
    check('stav zásob sedí s históriou pohybov', count($stockCheck['issues']) === 0,
        count($stockCheck['issues']) . ' rozdielov');
    $docCheck = $res['checks'][1];
    check('súčty dokladov sedia s riadkami', count($docCheck['issues']) === 0,
        count($docCheck['issues']) . ' rozdielov');

    /* umelo rozbijeme stav a overíme, že to kontrola nájde */
    DB::q('UPDATE stock_items SET quantity = quantity + 7
           WHERE company_id = :c AND product_id = :p LIMIT 1', ['c' => $cid, 'p' => $p1]);
    $res = Integrity::run($cid);
    check('úmyselne rozbitý stav kontrola ODHALILA', count($res['checks'][0]['issues']) > 0);
    $rep = Integrity::repair($cid);
    $res = Integrity::run($cid);
    check('oprava rozdiel odstránila', count($res['checks'][0]['issues']) === 0, $rep['message']);

    /* ================================================================
     * 13. CENNÍK DODÁVATEĽOV
     * ================================================================ */
    group('13. Cenník dodávateľov');
    DB::insert('supplier_prices', ['company_id' => $cid, 'partner_id' => $partner, 'product_id' => $p1,
        'unit_price' => 8.5, 'min_qty' => 0, 'valid_from' => date('Y-m-d', strtotime('-30 days')),
        'created_by' => $uid]);
    DB::insert('supplier_prices', ['company_id' => $cid, 'partner_id' => $partner, 'product_id' => $p1,
        'unit_price' => 7.2, 'min_qty' => 100, 'valid_from' => date('Y-m-d', strtotime('-30 days')),
        'created_by' => $uid]);
    check('cena od dodávateľa pri malom množstve je 8,50',
        near(Orders::priceFor($cid, $partner, $p1, 10), 8.5),
        'je ' . Orders::priceFor($cid, $partner, $p1, 10));
    check('množstevná cena od 100 ks je 7,20',
        near(Orders::priceFor($cid, $partner, $p1, 150), 7.2),
        'je ' . Orders::priceFor($cid, $partner, $p1, 150));
    check('bez dodávateľa sa použije cena z karty (10)',
        near(Orders::priceFor($cid, null, $p1, 10), 10));

    /* ================================================================
     * 14. VIAC ČIAROVÝCH KÓDOV NA KARTU
     * ================================================================ */
    group('14. Čiarové kódy a balenia');
    DB::insert('product_barcodes', ['company_id' => $cid, 'product_id' => $p1,
        'code' => 'TESTEAN' . substr($suffix, -5), 'pack_qty' => 1, 'note' => 'kus']);
    DB::insert('product_barcodes', ['company_id' => $cid, 'product_id' => $p1,
        'code' => 'TESTKART' . substr($suffix, -5), 'pack_qty' => 12, 'note' => 'kartón']);
    $found = DB::one('SELECT product_id, pack_qty FROM product_barcodes
                      WHERE company_id = :c AND code = :k',
                     ['c' => $cid, 'k' => 'TESTKART' . substr($suffix, -5)]);
    check('kód kartónu je priradený správnemu tovaru', $found && (int)$found['product_id'] === $p1);
    check('kartón predstavuje 12 MJ', $found && near((float)$found['pack_qty'], 12));
    $dupOk = false;
    try {
        DB::insert('product_barcodes', ['company_id' => $cid, 'product_id' => $p2,
            'code' => 'TESTKART' . substr($suffix, -5), 'pack_qty' => 1]);
    } catch (Throwable $e) {
        $dupOk = true;
    }
    check('rovnaký kód sa nedá priradiť dvom tovarom', $dupOk);

    /* ================================================================
     * 15. PRÍSTUP NA KONKRÉTNE SKLADY
     * ================================================================ */
    group('15. Prístup na sklady');
    DB::insert('user_companies', ['user_id' => $uid, 'company_id' => $cid,
        'role_id' => (int)DB::val("SELECT id FROM roles WHERE code = 'ADMIN' LIMIT 1", [], 1),
        'is_default' => 0, 'restrict_warehouses' => 0]);
    Auth::clearWarehouseCache();
    check('bez pridelenia vidí všetky sklady', Auth::warehouseIds() === null);
    check('má prístup na oba testovacie sklady',
        Auth::canWarehouse($whA) && Auth::canWarehouse($whB));

    DB::insert('user_warehouses', ['user_id' => $uid, 'company_id' => $cid, 'warehouse_id' => $whA]);
    DB::q('UPDATE user_companies SET restrict_warehouses = 1 WHERE user_id = :u AND company_id = :c',
          ['u' => $uid, 'c' => $cid]);
    Auth::clearWarehouseCache();
    check('po pridelení vidí len sklad A', Auth::canWarehouse($whA) && !Auth::canWarehouse($whB));
    check('filter do SQL obsahuje len povolený sklad',
        str_contains(wh_filter('d.warehouse_id'), (string)$whA)
        && !str_contains(wh_filter('d.warehouse_id'), (string)$whB));

    /* zmazanie prideleného skladu nesmie otvoriť ostatné */
    DB::q('DELETE FROM user_warehouses WHERE user_id = :u AND company_id = :c', ['u' => $uid, 'c' => $cid]);
    Auth::clearWarehouseCache();
    check('po strate pridelenia nevidí NIČ (bezpečné zlyhanie)',
        !Auth::canWarehouse($whA) && !Auth::canWarehouse($whB));

    DB::q('UPDATE user_companies SET restrict_warehouses = 0 WHERE user_id = :u AND company_id = :c',
          ['u' => $uid, 'c' => $cid]);
    Auth::clearWarehouseCache();
    check('vedomé zrušenie obmedzenia vráti plný prístup', Auth::warehouseIds() === null);

    /* ================================================================
     * 16. SLEPÁ INVENTÚRA
     * ================================================================ */
    group('16. Slepá inventúra');
    $invB = DB::insert('inventories', [
        'company_id' => $cid, 'warehouse_id' => $whA, 'number' => Numbering::nextInventoryNumber($cid),
        'name' => 'Slepá test', 'status' => 'OPEN', 'is_blind' => 1,
        'inventory_date' => date('Y-m-d'), 'created_by' => $uid,
    ]);
    Inventory::generateItems($invB);
    $blind = (int)DB::val('SELECT is_blind FROM inventories WHERE id = :i', ['i' => $invB], 0);
    check('inventúra je označená ako slepá', $blind === 1);
    $itB = DB::one('SELECT * FROM inventory_items WHERE inventory_id = :i LIMIT 1', ['i' => $invB]);
    check('systémový stav je uložený (len sa nezobrazuje)',
        $itB && (float)$itB['system_quantity'] >= 0);
    if ($itB) {
        Inventory::saveCount((int)$itB['id'], 7, $uid, 'test');
        $after = DB::one('SELECT is_counted, counted_quantity FROM inventory_items WHERE id = :i',
                         ['i' => (int)$itB['id']]);
        check('po zápise je položka označená ako spočítaná',
            $after && (int)$after['is_counted'] === 1 && near((float)$after['counted_quantity'], 7));
    }

    /* ================================================================
     * 17. OBNOVA PRÁV BEZ ODHLÁSENIA
     * ================================================================ */
    group('17. Okamžitá platnosť zmeny práv');
    $roleId = (int)DB::val("SELECT id FROM roles WHERE code = 'SKLADNIK' LIMIT 1", [], 0);
    if ($roleId) {
        $v1 = (int)DB::val('SELECT perms_version FROM roles WHERE id = :r', ['r' => $roleId], 0);
        DB::q('UPDATE roles SET perms_version = perms_version + 1 WHERE id = :r', ['r' => $roleId]);
        $v2 = (int)DB::val('SELECT perms_version FROM roles WHERE id = :r', ['r' => $roleId], 0);
        check('verzia práv sa pri zmene zvýši', $v2 === $v1 + 1, "$v1 → $v2");
        DB::q('UPDATE roles SET perms_version = :v WHERE id = :r', ['v' => $v1, 'r' => $roleId]);
    } else {
        check('nájdená systémová rola SKLADNIK', false);
    }

    /* ================================================================
     * 18. OBMEDZENIE PRIHLASOVANIA PODĽA IP
     * ================================================================ */
    group('18. Obmedzenie prihlasovania podľa IP');
    $testIp = '203.0.113.' . random_int(10, 250);   // rozsah vyhradený na dokumentáciu
    for ($i = 0; $i < 3; $i++) {
        DB::insert('login_attempts', ['ip_address' => $testIp, 'login' => 'skuska', 'success' => 0]);
    }
    $n = (int)DB::val(
        'SELECT COUNT(*) FROM login_attempts WHERE ip_address = :ip AND success = 0
           AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)', ['ip' => $testIp], 0);
    check('neúspešné pokusy sa evidujú', $n === 3, "$n záznamov");
    check('3 pokusy ešte neblokujú (hranica je ' . Auth::IP_MAX_FAILS . ')', $n < Auth::IP_MAX_FAILS);
    DB::q('DELETE FROM login_attempts WHERE ip_address = :ip', ['ip' => $testIp]);

    /* ================================================================
     * 19. PRESUN MEDZI LOKÁCIAMI
     * ================================================================ */
    group('19. Presun medzi lokáciami');
    $beforeA1 = $qtyAt($whA, $p2, $locA1);
    $beforeA2 = $qtyAt($whA, $p2, $locA2);
    $totalBefore = $totalQty($p2);

    $r = Stock::relocate($cid, $whA, $p2, $locA1, $locA2, '', 10, $uid, 'test');
    check('presun 10 ks prešiel', $r['ok'], $r['message'] ?? '');
    check('na zdroji ubudlo', near($qtyAt($whA, $p2, $locA1), $beforeA1 - 10));
    check('na cieli pribudlo', near($qtyAt($whA, $p2, $locA2), $beforeA2 + 10));
    check('celkové množstvo sa NEZMENILO', near($totalQty($p2), $totalBefore),
        'pred ' . $totalBefore . ', po ' . $totalQty($p2));
    check('vznikli dva pohyby typu PL',
        (int)DB::val("SELECT COUNT(*) FROM stock_movements
                      WHERE company_id = :c AND doc_type = 'PL' AND product_id = :p",
                     ['c' => $cid, 'p' => $p2], 0) >= 2);

    $r = Stock::relocate($cid, $whA, $p2, $locA1, $locA1, '', 5, $uid);
    check('presun na tú istú lokáciu odmietnutý', !$r['ok']);
    $r = Stock::relocate($cid, $whA, $p2, $locA1, $locA2, '', 99999, $uid);
    check('presun nad stav odmietnutý', !$r['ok']);

    $r = Stock::relocateAll($cid, $whA, $locA1, $locA2, $uid);
    check('presun celého obsahu lokácie prešiel', $r['ok'], $r['message'] ?? '');
    check('zdrojová lokácia je prázdna', near($qtyAt($whA, $p2, $locA1), 0),
        'zostalo ' . $qtyAt($whA, $p2, $locA1));
    check('celkové množstvo stále nezmenené', near($totalQty($p2), $totalBefore));

    /* ================================================================
     * 20. MENY A KURZY
     * ================================================================ */
    group('20. Meny a kurzy');

    $curH = DB::insert('currencies', [
        'company_id' => $cid, 'code' => 'TEU', 'name' => 'Test domáca', 'symbol' => '€',
        'decimals' => 2, 'unit' => 1, 'is_home' => 1, 'is_active' => 1,
    ]);
    $curF = DB::insert('currencies', [
        'company_id' => $cid, 'code' => 'TCZ', 'name' => 'Test cudzia', 'symbol' => 'Kč',
        'decimals' => 2, 'unit' => 1, 'is_home' => 0, 'is_active' => 1,
    ]);
    DB::q('UPDATE companies SET home_currency_id = :h WHERE id = :c', ['h' => $curH, 'c' => $cid]);
    Money::forget();

    check('domáca mena má kurz 1', near(Money::rate($curH, '2026-03-15'), 1.0),
        'je ' . Money::rate($curH, '2026-03-15'));
    check('bez lístka sa kurz nenájde', !Money::hasRate($curF, '2026-03-15'));

    DB::insert('exchange_rates', ['company_id' => $cid, 'currency_id' => $curF,
        'valid_from' => '2026-01-01', 'rate' => 0.040]);
    DB::insert('exchange_rates', ['company_id' => $cid, 'currency_id' => $curF,
        'valid_from' => '2026-06-01', 'rate' => 0.041]);
    Money::forget();

    check('k marcu platí januárový kurz', near(Money::rate($curF, '2026-03-15'), 0.040),
        'je ' . Money::rate($curF, '2026-03-15'));
    check('k júlu platí júnový kurz', near(Money::rate($curF, '2026-07-15'), 0.041),
        'je ' . Money::rate($curF, '2026-07-15'));
    check('pred prvým lístkom kurz nie je', !Money::hasRate($curF, '2025-12-31'));
    check('prepočet do domácej meny', near(Money::toHome(1000, $curF, '2026-03-15'), 40.0),
        'je ' . Money::toHome(1000, $curF, '2026-03-15'));

    /* Kurz za 100 jednotiek – forint, jen. Ocenenie sa tým nesmie
       pomýliť o dva rády. */
    DB::q('UPDATE currencies SET unit = 100 WHERE id = :i', ['i' => $curF]);
    Money::forget();
    check('kurz za 100 jednotiek sa delí', near(Money::rate($curF, '2026-03-15'), 0.0004),
        'je ' . Money::rate($curF, '2026-03-15'));
    DB::q('UPDATE currencies SET unit = 1 WHERE id = :i', ['i' => $curF]);
    Money::forget();

    /* ================================================================
     * 21. MERNÉ JEDNOTKY A PREPOČET
     * ================================================================ */
    group('21. Merné jednotky a prepočet');

    $unitBox = (int)DB::val("SELECT id FROM units WHERE code = 'bal' LIMIT 1", [], 0)
            ?: (int)DB::val('SELECT id FROM units WHERE id <> :u ORDER BY id LIMIT 1', ['u' => $unit], 0);
    check('je z čoho prepočítavať', $unitBox > 0 && $unitBox !== $unit);

    DB::insert('unit_conversions', [
        'company_id' => $cid, 'product_id' => $p1, 'unit_id' => $unitBox,
        'base_unit_id' => $unit, 'factor' => 24, 'ean' => '9990000000017',
        'use_purchase' => 1, 'use_sale' => 0, 'use_stock' => 0, 'is_active' => 1,
    ]);

    check('balenie je 24 ks', near(Units::factor($p1, $unitBox), 24.0),
        'je ' . Units::factor($p1, $unitBox));
    check('evidenčná jednotka má prepočet 1', near(Units::factor($p1, $unit), 1.0));
    check('bez jednotky sa počíta s 1', near(Units::factor($p1, null), 1.0));
    check('prepočet platí len pre svoju kartu', near(Units::factor($p2, $unitBox), 1.0),
        'je ' . Units::factor($p2, $unitBox));
    check('evidenčnú jednotku vráti baseFor', Units::baseFor($p1) === $unit,
        'je ' . Units::baseFor($p1) . ', čakané ' . $unit);

    check('prepočet na evidenčné množstvo', near(Units::toBase($p1, 2, $unitBox), 48.0),
        'je ' . Units::toBase($p1, 2, $unitBox));
    check('prepočet z evidenčného množstva', near(Units::fromBase($p1, 48, $unitBox), 2.0),
        'je ' . Units::fromBase($p1, 48, $unitBox));
    check('balenie je predvolené pri objednávaní',
        Units::defaultFor($p1, 'purchase') === $unitBox);
    check('pri skladovaní zostáva evidenčná jednotka',
        Units::defaultFor($p1, 'stock') === $unit);

    /* Objednávka v baleniach: na sklade sa musí odložiť a vydať
       v kusoch. Toto je miesto, kde sa prepočet naozaj používa –
       doklady samotné sú vždy v evidenčných jednotkách. */
    $pU = DB::insert('products', ['company_id' => $cid, 'code' => 'T-MJ', 'name' => 'Tovar v baleniach',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $locU = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'U-01', 'is_active' => 1]);
    DB::insert('unit_conversions', [
        'company_id' => $cid, 'product_id' => $pU, 'unit_id' => $unitBox,
        'base_unit_id' => $unit, 'factor' => 24, 'use_sale' => 1, 'is_active' => 1,
    ]);
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $pU, 'loc' => $locU, 'q' => 100, 'price' => 1]]), $uid);

    $soU = DB::insert('orders', [
        'company_id' => $cid, 'order_type' => 'SALES', 'number' => 'TMJ-' . substr($suffix, -6),
        'status' => 'DRAFT', 'partner_id' => $partner, 'warehouse_id' => $whA,
        'order_date' => date('Y-m-d'), 'created_by' => $uid,
    ]);
    DB::insert('order_items', [
        'order_id' => $soU, 'line_no' => 1, 'product_id' => $pU, 'quantity' => 2,
        'unit_id' => $unitBox, 'unit_factor' => Units::factor($pU, $unitBox),
        'unit_price' => 240, 'vat_rate' => 23, 'line_total' => 480,
    ]);
    SalesOrders::recalc($soU);
    check('riadok objednávky si uložil prepočet 24',
        near((float)DB::val('SELECT unit_factor FROM order_items WHERE order_id = :o',
                            ['o' => $soU], 0), 24));

    $r = SalesOrders::confirm($soU, $uid);
    check('objednávka v baleniach sa potvrdila', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    check('2 balenia odložili 48 kusov',
        near((float)DB::val('SELECT reserved_quantity FROM order_items WHERE order_id = :o',
                            ['o' => $soU], 0), 48),
        'je ' . DB::val('SELECT reserved_quantity FROM order_items WHERE order_id = :o', ['o' => $soU]));

    $r = SalesOrders::createIssue($soU, $uid);
    check('výdajka z objednávky v baleniach vznikla', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    check('výdajka je v kusoch, nie v baleniach',
        near((float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM document_items WHERE document_id = :d',
                            ['d' => (int)($r['doc_id'] ?? 0)], 0), 48),
        'je ' . DB::val('SELECT COALESCE(SUM(quantity),0) FROM document_items WHERE document_id = :d',
                        ['d' => (int)($r['doc_id'] ?? 0)]));
    $issU = (int)($r['doc_id'] ?? 0);
    check('jednotka na výdajke je evidenčná, nie balenie',
        (int)DB::val('SELECT unit_id FROM document_items WHERE document_id = :d', ['d' => $issU], 0) === $unit);
    check('cena sa prepočítala na kus (240 / 24 = 10)',
        near((float)DB::val('SELECT unit_price FROM document_items WHERE document_id = :d',
                            ['d' => $issU], 0), 10.0),
        'je ' . DB::val('SELECT unit_price FROM document_items WHERE document_id = :d', ['d' => $issU]));
    check('hodnota výdajky je 480, nie 11 520',
        near((float)DB::val('SELECT COALESCE(SUM(line_total),0) FROM document_items WHERE document_id = :d',
                            ['d' => $issU], 0), 480.0),
        'je ' . DB::val('SELECT COALESCE(SUM(line_total),0) FROM document_items WHERE document_id = :d',
                        ['d' => $issU]));
    check('riadok má doplnenú lokáciu',
        (int)DB::val('SELECT location_id FROM document_items WHERE document_id = :d', ['d' => $issU], 0) === $locU);
    check('výdajka sa dá zrealizovať aj po prepočte',
        Stock::postDocument($issU, $uid)['ok']);
    check('zo skladu odišlo 48 kusov', near($qtyAt($whA, $pU, $locU), 52),
        'je ' . $qtyAt($whA, $pU, $locU));

    /* ================================================================
     * 22. CENOVÉ ÚROVNE
     * ================================================================ */
    group('22. Cenové úrovne');

    DB::q('UPDATE products SET sale_price = 100, purchase_price = 60 WHERE id = :p', ['p' => $p1]);
    $lvl = DB::insert('price_levels', [
        'company_id' => $cid, 'code' => 'TZL', 'name' => 'Testovacia zľava',
        'kind' => 'DISCOUNT', 'value' => 10, 'is_default' => 1, 'is_active' => 1,
    ]);
    DB::q('UPDATE partners SET price_level_id = :l WHERE id = :p', ['l' => $lvl, 'p' => $partner]);
    Pricing::forget();

    $px = Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 1]);
    check('zľavová úroveň dá 90 zo 100', near($px['price'], 90.0),
        'je ' . $px['price'] . ' (' . $px['source'] . ')');

    DB::insert('product_prices', [
        'company_id' => $cid, 'product_id' => $p1, 'price_level_id' => $lvl,
        'price' => 80, 'min_quantity' => 10, 'is_action' => 0,
    ]);
    check('pod hranicou platí úroveň',
        near(Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 9])['price'], 90.0),
        'je ' . Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 9])['price']);
    check('od 10 ks platí cenník',
        near(Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 10])['price'], 80.0),
        'je ' . Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 10])['price']);

    /* Akcia prebije aj cenník. */
    DB::insert('product_prices', [
        'company_id' => $cid, 'product_id' => $p1, 'price_level_id' => $lvl,
        'price' => 70, 'min_quantity' => 0, 'is_action' => 1,
        'valid_from' => date('Y-m-d', strtotime('-1 day')),
        'valid_to'   => date('Y-m-d', strtotime('+1 day')),
    ]);
    $px = Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 10]);
    check('akcia prebije cenník', near($px['price'], 70.0), 'je ' . $px['price'] . ' (' . $px['source'] . ')');
    check('po skončení akcie cena vyprší',
        near(Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 10,
                                 'date' => date('Y-m-d', strtotime('+5 days'))])['price'], 80.0));

    /* Individuálna zľava partnera sa odpočíta nakoniec. */
    DB::q('UPDATE partners SET discount_pct = 50 WHERE id = :p', ['p' => $partner]);
    $px = Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 10]);
    check('zľava partnera sa odpočíta z akcie', near($px['price'], 35.0), 'je ' . $px['price']);
    DB::q('UPDATE partners SET discount_pct = 0 WHERE id = :p', ['p' => $partner]);

    /* Cena v balení = cena za kus × prepočet. */
    $px = Pricing::sale($p1, ['partner_id' => $partner, 'quantity' => 1, 'unit_id' => $unitBox]);
    check('cena za balenie je 24× cena za kus', near($px['price'], 90.0 * 24), 'je ' . $px['price']);

    /* ================================================================
     * 23. FIFO OCENENIE
     * ================================================================ */
    group('23. FIFO ocenenie');

    $pF = DB::insert('products', ['company_id' => $cid, 'code' => 'T-FIFO', 'name' => 'FIFO tovar',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $locF = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'F-01', 'is_active' => 1]);

    $r = Stock::postDocument($mkDoc('PR', $whA, [['p' => $pF, 'loc' => $locF, 'q' => 100, 'price' => 10]]), $uid);
    check('prvý príjem za 10 prešiel', $r['ok'], (string)($r['message'] ?? ''));
    $r = Stock::postDocument($mkDoc('PR', $whA, [['p' => $pF, 'loc' => $locF, 'q' => 100, 'price' => 20]]), $uid);
    check('druhý príjem za 20 prešiel', $r['ok'], (string)($r['message'] ?? ''));

    $bal = Stock::layerBalance($cid, $whA, $pF);
    check('vo vrstvách je 200 ks', near($bal['quantity'], 200), 'je ' . $bal['quantity']);
    check('hodnota vrstiev je 3000', near($bal['value'], 3000), 'je ' . $bal['value']);
    check('vrstvy sedia so stavom zásob', near($bal['quantity'], $qtyAt($whA, $pF, $locF)));

    /* vážený priemer: výdaj za 15 */
    DB::q("UPDATE companies SET valuation_method = 'AVG' WHERE id = :c", ['c' => $cid]);
    Stock::forgetValuation();
    $d = $mkDoc('VY', $whA, [['p' => $pF, 'loc' => $locF, 'q' => 50, 'price' => 0]]);
    check('výdaj pri váženom priemere prešiel', Stock::postDocument($d, $uid)['ok']);
    $out = (float)DB::val("SELECT unit_price FROM stock_movements
                            WHERE document_id = :d AND movement_type = 'OUT' LIMIT 1", ['d' => $d], 0);
    check('vážený priemer vydáva za 15', near($out, 15.0), 'je ' . $out);
    check('vrstvy ubudli aj pri váženom priemere',
        near(Stock::layerBalance($cid, $whA, $pF)['quantity'], 150),
        'je ' . Stock::layerBalance($cid, $whA, $pF)['quantity']);

    /* FIFO: výdaj za cenu najstaršej vrstvy */
    DB::q("UPDATE companies SET valuation_method = 'FIFO' WHERE id = :c", ['c' => $cid]);
    Stock::forgetValuation();
    check('firma je prepnutá na FIFO', Stock::valuationMethod($cid) === 'FIFO');

    $d = $mkDoc('VY', $whA, [['p' => $pF, 'loc' => $locF, 'q' => 30, 'price' => 0]]);
    check('prvý FIFO výdaj prešiel', Stock::postDocument($d, $uid)['ok']);
    $out = (float)DB::val("SELECT unit_price FROM stock_movements
                            WHERE document_id = :d AND movement_type = 'OUT' LIMIT 1", ['d' => $d], 0);
    check('FIFO vydáva za najstaršiu cenu 10', near($out, 10.0), 'je ' . $out);

    /* Zo starej vrstvy zostalo 20 ks, výdaj 50 ide cez hranicu. */
    $d = $mkDoc('VY', $whA, [['p' => $pF, 'loc' => $locF, 'q' => 50, 'price' => 0]]);
    check('druhý FIFO výdaj prešiel', Stock::postDocument($d, $uid)['ok']);
    $out = (float)DB::val("SELECT unit_price FROM stock_movements
                            WHERE document_id = :d AND movement_type = 'OUT' LIMIT 1", ['d' => $d], 0);
    $want = (20 * 10 + 30 * 20) / 50;
    check('výdaj cez dve vrstvy má zmiešanú cenu', near($out, $want, 0.01),
        'je ' . $out . ', čakané ' . $want);
    check('zostatok vrstiev je 70 ks',
        near(Stock::layerBalance($cid, $whA, $pF)['quantity'], 70),
        'je ' . Stock::layerBalance($cid, $whA, $pF)['quantity']);
    check('zostatok vrstiev má hodnotu 70×20',
        near(Stock::layerBalance($cid, $whA, $pF)['value'], 1400),
        'je ' . Stock::layerBalance($cid, $whA, $pF)['value']);

    DB::q("UPDATE companies SET valuation_method = 'AVG' WHERE id = :c", ['c' => $cid]);
    Stock::forgetValuation();

    /* ================================================================
     * 24. SÚVISIACE NÁKLADY
     * ================================================================ */
    group('24. Súvisiace náklady');

    $pL = DB::insert('products', ['company_id' => $cid, 'code' => 'T-LC', 'name' => 'Tovar s dopravou',
        'unit_id' => $unit, 'vat_rate' => 23, 'weight_kg' => 1, 'is_active' => 1]);
    $locL = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'L-01', 'is_active' => 1]);
    $lcDoc = $mkDoc('PR', $whA, [['p' => $pL, 'loc' => $locL, 'q' => 100, 'price' => 10]]);

    $r = LandedCosts::add($lcDoc, ['kind' => 'TRANSPORT', 'description' => 'doprava',
        'amount' => 200, 'split_by' => 'VALUE'], $uid);
    check('náklad sa pridal', $r['ok'], (string)($r['message'] ?? ''));
    $perUnit = (float)DB::val('SELECT landed_cost FROM document_items WHERE document_id = :d',
                              ['d' => $lcDoc], 0);
    check('200 na 100 ks je 2 na kus', near($perUnit, 2.0), 'je ' . $perUnit);
    check('rozpustené sa rovná sume nákladu', near(LandedCosts::total($lcDoc), 200.0),
        'je ' . LandedCosts::total($lcDoc));

    $r = Stock::postDocument($lcDoc, $uid);
    check('príjemka s nákladom sa zrealizovala', $r['ok'], (string)($r['message'] ?? ''));
    check('obstarávacia cena je 12 (10 + doprava 2)', near($avgPrice($whA, $pL, $locL), 12.0),
        'je ' . $avgPrice($whA, $pL, $locL));

    $r = LandedCosts::add($lcDoc, ['kind' => 'CUSTOMS', 'amount' => 50, 'split_by' => 'VALUE'], $uid);
    check('do realizovanej príjemky sa náklad nepridá', !$r['ok'], (string)($r['message'] ?? ''));

    /* Rozpustenie podľa hmotnosti: dva riadky, 1 kg a 3 kg. */
    $pL2 = DB::insert('products', ['company_id' => $cid, 'code' => 'T-LC2', 'name' => 'Ťažší tovar',
        'unit_id' => $unit, 'vat_rate' => 23, 'weight_kg' => 3, 'is_active' => 1]);
    $lcDoc2 = $mkDoc('PR', $whA, [
        ['p' => $pL,  'loc' => $locL, 'q' => 10, 'price' => 10],
        ['p' => $pL2, 'loc' => $locL, 'q' => 10, 'price' => 10],
    ]);
    $r = LandedCosts::add($lcDoc2, ['kind' => 'TRANSPORT', 'amount' => 400,
        'split_by' => 'WEIGHT'], $uid);
    check('náklad podľa hmotnosti sa pridal', $r['ok'], (string)($r['message'] ?? ''));
    $w1 = (float)DB::val('SELECT landed_cost FROM document_items
                           WHERE document_id = :d AND product_id = :p', ['d' => $lcDoc2, 'p' => $pL], 0);
    $w2 = (float)DB::val('SELECT landed_cost FROM document_items
                           WHERE document_id = :d AND product_id = :p', ['d' => $lcDoc2, 'p' => $pL2], 0);
    check('ľahší riadok nesie štvrtinu (10 na kus)', near($w1, 10.0), 'je ' . $w1);
    check('ťažší riadok nesie tri štvrtiny (30 na kus)', near($w2, 30.0), 'je ' . $w2);
    check('súčet rozpusteného je presne 400', near($w1 * 10 + $w2 * 10, 400.0),
        'je ' . ($w1 * 10 + $w2 * 10));

    /* ================================================================
     * 25. KAPACITA LOKÁCIÍ
     * ================================================================ */
    group('25. Kapacita lokácií');

    $locCap = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'CAP-01',
        'is_active' => 1, 'capacity' => 50, 'capacity_mode' => 'BLOCK']);
    $locFree = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'CAP-02',
        'is_active' => 1, 'capacity' => 0, 'capacity_mode' => 'BLOCK']);

    check('30 ks pod limit 50 prejde', Capacity::check($locCap, $p1, 30)['ok']);
    $c = Capacity::check($locCap, $p1, 80);
    check('80 ks nad limit neprejde', !$c['ok']);
    check('režim BLOCK to naozaj blokuje', $c['block']);
    check('lokácia bez limitu nebráni ničomu', Capacity::check($locFree, $p1, 99999)['ok']);

    $capDoc = $mkDoc('PR', $whA, [['p' => $p1, 'loc' => $locCap, 'q' => 80, 'price' => 10]]);
    $r = Stock::postDocument($capDoc, $uid);
    check('doklad nad kapacitu sa nezrealizoval', !$r['ok'], (string)($r['message'] ?? ''));
    check('na lokácii nič nepribudlo', near($qtyAt($whA, $p1, $locCap), 0),
        'je ' . $qtyAt($whA, $p1, $locCap));
    check('doklad zostal rozpracovaný',
        DB::val('SELECT status FROM documents WHERE id = :d', ['d' => $capDoc]) === 'DRAFT');

    DB::q("UPDATE locations SET capacity_mode = 'WARN' WHERE id = :l", ['l' => $locCap]);
    $r = Stock::postDocument($capDoc, $uid);
    check('pri režime „upozorniť" doklad prejde', $r['ok'], (string)($r['message'] ?? ''));
    check('hláška obsahuje upozornenie',
        str_contains((string)($r['message'] ?? ''), 'Upozornenie'), (string)($r['message'] ?? ''));
    check('tovar je na lokácii', near($qtyAt($whA, $p1, $locCap), 80));

    /* ================================================================
     * 26. ODBERATEĽSKÉ OBJEDNÁVKY A REZERVÁCIE
     * ================================================================ */
    group('26. Odberateľské objednávky a rezervácie');

    $pS = DB::insert('products', ['company_id' => $cid, 'code' => 'T-SO', 'name' => 'Tovar na objednávku',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $locS = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'S-01', 'is_active' => 1]);
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $pS, 'loc' => $locS, 'q' => 100, 'price' => 10]]), $uid);
    check('na sklade je 100 ks', near($qtyAt($whA, $pS, $locS), 100));

    $soId = DB::insert('orders', [
        'company_id' => $cid, 'order_type' => 'SALES', 'number' => 'TOBO-' . substr($suffix, -6),
        'status' => 'DRAFT', 'partner_id' => $partner, 'warehouse_id' => $whA,
        'order_date' => date('Y-m-d'), 'required_date' => date('Y-m-d'), 'created_by' => $uid,
    ]);
    DB::insert('order_items', [
        'order_id' => $soId, 'line_no' => 1, 'product_id' => $pS, 'quantity' => 20,
        'unit_id' => $unit, 'unit_factor' => 1, 'unit_price' => 100, 'vat_rate' => 23,
        'line_total' => 2000,
    ]);
    SalesOrders::recalc($soId);

    $freeBefore = Stock::available($cid, $whA, $pS);
    check('voľná zásoba je 100', near($freeBefore, 100), 'je ' . $freeBefore);

    $r = SalesOrders::confirm($soId, $uid);
    check('objednávka sa potvrdila', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    check('stav je CONFIRMED',
        DB::val('SELECT status FROM orders WHERE id = :o', ['o' => $soId]) === 'CONFIRMED',
        'je „' . DB::val('SELECT status FROM orders WHERE id = :o', ['o' => $soId]) . '"');
    check('potvrdením ubudlo z voľnej zásoby 20',
        near(Stock::available($cid, $whA, $pS), 80), 'je ' . Stock::available($cid, $whA, $pS));
    check('fyzická zásoba sa potvrdením nezmenila', near($qtyAt($whA, $pS, $locS), 100));
    check('v riadku objednávky je rezervované 20',
        near((float)DB::val('SELECT reserved_quantity FROM order_items WHERE order_id = :o',
                            ['o' => $soId], 0), 20));

    /* Rezervovaný tovar nesmie odísť na cudzí doklad. */
    $steal = $mkDoc('VY', $whA, [['p' => $pS, 'loc' => $locS, 'q' => 90, 'price' => 0]]);
    $r = Stock::postDocument($steal, $uid);
    check('cudzia výdajka nedostane rezervovaný tovar', !$r['ok'], (string)($r['message'] ?? ''));

    $r = SalesOrders::createIssue($soId, $uid);
    check('výdajka z objednávky vznikla', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    $issueId = (int)($r['doc_id'] ?? 0);
    check('výdajka má väzbu na objednávku',
        (int)DB::val('SELECT sales_order_id FROM documents WHERE id = :d', ['d' => $issueId], 0) === $soId);
    check('výdajka má 20 ks',
        near((float)DB::val('SELECT COALESCE(SUM(quantity),0) FROM document_items WHERE document_id = :d',
                            ['d' => $issueId], 0), 20));

    $r = Stock::postDocument($issueId, $uid);
    check('výdajka k objednávke sa zrealizovala', $r['ok'], (string)($r['message'] ?? ''));
    check('fyzická zásoba klesla na 80', near($qtyAt($whA, $pS, $locS), 80),
        'je ' . $qtyAt($whA, $pS, $locS));
    check('rezervácia sa po výdaji uvoľnila',
        near((float)DB::val('SELECT reserved_quantity FROM order_items WHERE order_id = :o',
                            ['o' => $soId], 0), 0));
    check('voľná zásoba je opäť celý stav', near(Stock::available($cid, $whA, $pS), 80),
        'je ' . Stock::available($cid, $whA, $pS));

    SalesOrders::refresh($soId);
    $st = (string)DB::val('SELECT status FROM orders WHERE id = :o', ['o' => $soId]);
    check('objednávka je vybavená', $st === 'COMPLETED', 'je ' . $st);
    check('objednávka má dodané 20', near(SalesOrders::deliveredQty($soId), 20),
        'je ' . SalesOrders::deliveredQty($soId));

    $r = SalesOrders::cancel($soId, $uid, 'skúška');
    check('vybavenú objednávku nemožno zrušiť', !$r['ok'], (string)($r['message'] ?? ''));

    /* Zrušenie potvrdenej objednávky vráti rezervácie. */
    $so2 = DB::insert('orders', [
        'company_id' => $cid, 'order_type' => 'SALES', 'number' => 'TOBO2-' . substr($suffix, -6),
        'status' => 'DRAFT', 'partner_id' => $partner, 'warehouse_id' => $whA,
        'order_date' => date('Y-m-d'), 'created_by' => $uid,
    ]);
    DB::insert('order_items', [
        'order_id' => $so2, 'line_no' => 1, 'product_id' => $pS, 'quantity' => 30,
        'unit_id' => $unit, 'unit_factor' => 1, 'unit_price' => 100, 'vat_rate' => 23,
        'line_total' => 3000,
    ]);
    SalesOrders::recalc($so2);
    SalesOrders::confirm($so2, $uid);
    check('druhá objednávka odložila 30', near(Stock::available($cid, $whA, $pS), 50),
        'je ' . Stock::available($cid, $whA, $pS));
    $r = SalesOrders::cancel($so2, $uid, 'odberateľ odvolal');
    check('nedotknutú objednávku možno zrušiť', $r['ok'], (string)($r['message'] ?? ''));
    check('zrušením sa rezervácia vrátila', near(Stock::available($cid, $whA, $pS), 80),
        'je ' . Stock::available($cid, $whA, $pS));

    /* Tovar na dvoch lokáciách: výdajka musí mať dva riadky, inak sa
       nedá zrealizovať. FEFO poradie určuje, z ktorej sa berie prvá. */
    $pM = DB::insert('products', ['company_id' => $cid, 'code' => 'T-2LOC', 'name' => 'Tovar na dvoch miestach',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $locM1 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'M-01', 'is_active' => 1]);
    $locM2 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'M-02', 'is_active' => 1]);
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $pM, 'loc' => $locM1, 'q' => 6, 'price' => 10]]), $uid);
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $pM, 'loc' => $locM2, 'q' => 10, 'price' => 10]]), $uid);

    $plan = Stock::pickLocations($cid, $whA, $pM, 9);
    check('rozpis na 9 ks má dva riadky', count($plan['lines']) === 2, 'má ' . count($plan['lines']));
    check('nič nechýba', near($plan['short'], 0));
    check('rozpis dáva presne 9 ks',
        near(array_sum(array_column($plan['lines'], 'quantity')), 9));
    $planBig = Stock::pickLocations($cid, $whA, $pM, 100);
    check('nad stav sa ohlási, čo chýba', near($planBig['short'], 84), 'chýba ' . $planBig['short']);

    $so4 = DB::insert('orders', [
        'company_id' => $cid, 'order_type' => 'SALES', 'number' => 'TOBO4-' . substr($suffix, -6),
        'status' => 'DRAFT', 'partner_id' => $partner, 'warehouse_id' => $whA,
        'order_date' => date('Y-m-d'), 'created_by' => $uid,
    ]);
    DB::insert('order_items', [
        'order_id' => $so4, 'line_no' => 1, 'product_id' => $pM, 'quantity' => 9,
        'unit_id' => $unit, 'unit_factor' => 1, 'unit_price' => 20, 'vat_rate' => 23,
        'line_total' => 180,
    ]);
    SalesOrders::recalc($so4);
    SalesOrders::confirm($so4, $uid);
    $r = SalesOrders::createIssue($so4, $uid);
    check('výdajka cez dve lokácie vznikla', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    $iss4 = (int)($r['doc_id'] ?? 0);
    check('má dva riadky',
        (int)DB::val('SELECT COUNT(*) FROM document_items WHERE document_id = :d', ['d' => $iss4], 0) === 2,
        'má ' . DB::val('SELECT COUNT(*) FROM document_items WHERE document_id = :d', ['d' => $iss4]));
    check('žiadny riadok nie je bez lokácie',
        (int)DB::val('SELECT COUNT(*) FROM document_items WHERE document_id = :d AND location_id = 0',
                     ['d' => $iss4], 0) === 0);
    $r = Stock::postDocument($iss4, $uid);
    check('výdajka cez dve lokácie sa zrealizovala', $r['ok'], (string)($r['message'] ?? ''));
    check('celkovo odišlo 9 ks',
        near($qtyAt($whA, $pM, $locM1) + $qtyAt($whA, $pM, $locM2), 7),
        'zostalo ' . ($qtyAt($whA, $pM, $locM1) + $qtyAt($whA, $pM, $locM2)));

    /* Objednávka na viac, než je na sklade – potvrdí sa a nahlási chýbajúce. */
    $so3 = DB::insert('orders', [
        'company_id' => $cid, 'order_type' => 'SALES', 'number' => 'TOBO3-' . substr($suffix, -6),
        'status' => 'DRAFT', 'partner_id' => $partner, 'warehouse_id' => $whA,
        'order_date' => date('Y-m-d'), 'created_by' => $uid,
    ]);
    DB::insert('order_items', [
        'order_id' => $so3, 'line_no' => 1, 'product_id' => $pS, 'quantity' => 500,
        'unit_id' => $unit, 'unit_factor' => 1, 'unit_price' => 100, 'vat_rate' => 23,
        'line_total' => 50000,
    ]);
    SalesOrders::recalc($so3);
    $r = SalesOrders::confirm($so3, $uid);
    check('objednávka nad stav sa potvrdí', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    check('chýbajúce množstvo sa nahlási', !empty($r['missing']));
    check('odložilo sa len to, čo bolo (80)',
        near((float)DB::val('SELECT reserved_quantity FROM order_items WHERE order_id = :o',
                            ['o' => $so3], 0), 80),
        'je ' . DB::val('SELECT reserved_quantity FROM order_items WHERE order_id = :o', ['o' => $so3]));
    /* Pripravenosť na vychystanie sa počíta jedným dotazom – terminál
       aj kancelária sa pozerajú na to isté číslo. */
    $ready = SalesOrders::readyToPick($cid, $whA);
    $r3 = null;
    foreach ($ready as $x) {
        if ((int)$x['id'] === $so3) {
            $r3 = $x;
        }
    }
    check('objednávka je v zozname na vychystanie', $r3 !== null);
    check('má jeden otvorený riadok', $r3 !== null && (int)$r3['open_lines'] === 1,
        'je ' . ($r3['open_lines'] ?? '?'));
    check('riadok nie je pripravený – tovar nie je',
        $r3 !== null && (int)$r3['ready_lines'] === 0 && $r3['ready'] === false,
        'pripravených ' . ($r3['ready_lines'] ?? '?'));

    SalesOrders::cancel($so3, $uid, 'test');

    /* ================================================================
     * 27. VLNOVÉ VYCHYSTÁVANIE
     * ================================================================ */
    group('27. Vlnové vychystávanie');

    $locW1 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'W-09', 'is_active' => 1]);
    $locW2 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'W-01', 'is_active' => 1]);
    Stock::postDocument($mkDoc('PR', $whA, [
        ['p' => $pS, 'loc' => $locW1, 'q' => 50, 'price' => 10],
        ['p' => $pF, 'loc' => $locW2, 'q' => 50, 'price' => 10],
    ]), $uid);

    $w1 = $mkDoc('VY', $whA, [['p' => $pS, 'loc' => $locW1, 'q' => 5, 'price' => 0]]);
    $w2 = $mkDoc('VY', $whA, [['p' => $pF, 'loc' => $locW2, 'q' => 3, 'price' => 0]]);

    $r = Waves::create($cid, $whA, [$w1, $w2], 'BY_LOCATION', $uid);
    check('vlna sa založila', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    $waveId = (int)($r['wave_id'] ?? 0);
    check('vlna má dva doklady',
        (int)DB::val('SELECT doc_count FROM pick_waves WHERE id = :w', ['w' => $waveId], 0) === 2,
        'je ' . DB::val('SELECT doc_count FROM pick_waves WHERE id = :w', ['w' => $waveId]));
    check('výdajky vedia o svojej vlne',
        (int)DB::val('SELECT COUNT(*) FROM documents WHERE wave_id = :w', ['w' => $waveId], 0) === 2);

    $plan = Waves::plan($waveId);
    check('obchôdzka má dva kroky', count($plan) === 2, 'má ' . count($plan));
    check('kroky idú podľa lokácie, nie podľa dokladu',
        count($plan) === 2 && (string)$plan[0]['location_code'] === 'W-01',
        'prvý je ' . ($plan[0]['location_code'] ?? '?'));
    check('kroky sú očíslované od jednotky',
        count($plan) === 2 && (int)$plan[0]['step'] === 1 && (int)$plan[1]['step'] === 2);

    $r = Waves::create($cid, $whA, [$w1], 'BY_LOCATION', $uid);
    check('doklad sa do druhej vlny nedostane', !$r['ok'], (string)($r['message'] ?? ''));

    /* Terminálové kroky musia vidieť to isté, čo kancelária. */
    $steps = scan_wave_steps($waveId);
    check('terminál vidí rovnaké kroky', count($steps) === count($plan),
        'terminál ' . count($steps) . ', kancelária ' . count($plan));
    $step = scan_wave_step($waveId);
    check('terminál ponúkne prvý nevychystaný krok', $step !== null
        && (string)$step['location_code'] === 'W-01',
        'ponúka ' . ($step['location_code'] ?? '—'));

    scan_wave_pick($step, 5.0, $uid);
    $prog = scan_wave_progress($waveId);
    check('po vychystaní je jeden krok hotový', $prog['done'] === 1,
        'hotových ' . $prog['done'] . ' z ' . $prog['total']);
    check('vychystanie nezmenilo zásobu', near($qtyAt($whA, $pF, $locW2), 50),
        'je ' . $qtyAt($whA, $pF, $locW2));
    check('vychystanie sa zapísalo do riadku',
        near((float)DB::val('SELECT picked_quantity FROM document_items WHERE id = :i',
                            ['i' => (int)$step['id']], 0), 5));
    check('ďalší krok je ten druhý',
        (($n = scan_wave_step($waveId)) !== null) && (int)$n['id'] !== (int)$step['id']);

    $r = Waves::cancel($waveId, $uid);
    check('zrušenie vlny prešlo', $r['ok'], (string)($r['message'] ?? ''));
    check('výdajky sú opäť samostatné',
        (int)DB::val('SELECT COUNT(*) FROM documents WHERE wave_id = :w', ['w' => $waveId], 0) === 0);

    /* ================================================================
     * 28. BLOKOVANÁ ZÁSOBA (KARANTÉNA)
     * ================================================================ */
    group('28. Blokovaná zásoba');

    $pB = DB::insert('products', ['company_id' => $cid, 'code' => 'T-BLOK', 'name' => 'Tovar na blokovanie',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $locB = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'B-01', 'is_active' => 1]);
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $pB, 'loc' => $locB, 'q' => 100, 'price' => 10]]), $uid);
    check('na sklade je 100 ks', near($qtyAt($whA, $pB, $locB), 100));
    check('voľné je všetko', near(Stock::available($cid, $whA, $pB), 100));

    $r = Blocking::block($cid, $whA, ['product_id' => $pB, 'location_id' => $locB,
        'quantity' => 30, 'kind' => 'DAMAGED', 'reason' => 'poškodené pri vykládke'], $uid);
    check('blokovanie prešlo', $r['ok'], (string)($r['message'] ?? ''));
    check('fyzická zásoba sa nezmenila', near($qtyAt($whA, $pB, $locB), 100));
    check('voľná zásoba klesla na 70', near(Stock::available($cid, $whA, $pB), 70),
        'je ' . Stock::available($cid, $whA, $pB));
    check('na riadku zásoby je blokovaných 30',
        near((float)DB::val('SELECT blocked_quantity FROM stock_items
                              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                                AND location_id = :l AND batch_no = \'\'',
                            ['c' => $cid, 'w' => $whA, 'p' => $pB, 'l' => $locB], 0), 30));

    $r = Blocking::block($cid, $whA, ['product_id' => $pB, 'location_id' => $locB,
        'quantity' => 30, 'kind' => 'DAMAGED', 'reason' => ''], $uid);
    check('blokovanie bez dôvodu neprejde', !$r['ok'], (string)($r['message'] ?? ''));
    $r = Blocking::block($cid, $whA, ['product_id' => $pB, 'location_id' => $locB,
        'quantity' => 999, 'kind' => 'HOLD', 'reason' => 'skúška'], $uid);
    check('viac, než je voľné, sa zablokovať nedá', !$r['ok'], (string)($r['message'] ?? ''));

    /* Výdaj do blokovaného množstva nesmie prejsť. */
    $dB = $mkDoc('VY', $whA, [['p' => $pB, 'loc' => $locB, 'q' => 80, 'price' => 0]]);
    $r = Stock::postDocument($dB, $uid);
    check('výdaj nad voľnú zásobu neprejde', !$r['ok'], (string)($r['message'] ?? ''));
    check('hláška vysvetľuje, že je to blokované',
        str_contains((string)($r['message'] ?? ''), 'lokovan'), (string)($r['message'] ?? ''));

    $dB2 = $mkDoc('VY', $whA, [['p' => $pB, 'loc' => $locB, 'q' => 70, 'price' => 0]]);
    $r = Stock::postDocument($dB2, $uid);
    check('výdaj do výšky voľnej zásoby prejde', $r['ok'], (string)($r['message'] ?? ''));
    check('na sklade zostalo 30 blokovaných', near($qtyAt($whA, $pB, $locB), 30));
    check('voľná zásoba je nula', near(Stock::available($cid, $whA, $pB), 0));

    /* Blokovaný tovar sa nesmie dať ani presunúť na inú lokáciu. */
    $r = Stock::relocate($cid, $whA, $pB, $locB, $locA1, '', 10, $uid);
    check('blokovaný tovar sa nepresunie', !$r['ok'], (string)($r['message'] ?? ''));

    /* Ani vychystávanie ho nesmie navrhnúť. */
    $plan = Stock::pickLocations($cid, $whA, $pB, 10);
    check('vychystávanie blokované kusy neponúkne', $plan['lines'] === [] && near($plan['short'], 10),
        'ponúklo ' . count($plan['lines']) . ' riadkov');

    $blockId = (int)DB::val("SELECT id FROM stock_blocks
                              WHERE company_id = :c AND product_id = :p AND status = 'ACTIVE'",
                            ['c' => $cid, 'p' => $pB], 0);
    check('blokovanie je v histórii', $blockId > 0);
    check('prehľad blokovaní ho vidí', count(Blocking::forProduct($cid, $pB)) === 1);
    check('súčet blokovaného sedí', near(Blocking::blocked($cid, $whA, $pB), 30));

    $r = Blocking::release($blockId, $uid, 'dodávateľ uznal reklamáciu');
    check('uvoľnenie prešlo', $r['ok'], (string)($r['message'] ?? ''));
    check('po uvoľnení je zásoba voľná', near(Stock::available($cid, $whA, $pB), 30),
        'je ' . Stock::available($cid, $whA, $pB));
    check('záznam zostal v histórii ako uvoľnený',
        DB::val('SELECT status FROM stock_blocks WHERE id = :i', ['i' => $blockId]) === 'RELEASED');
    $r = Blocking::release($blockId, $uid);
    check('uvoľniť dvakrát sa nedá', !$r['ok'], (string)($r['message'] ?? ''));

    /* Odpis pripraví výdajku a zásobu podrží. */
    $r = Blocking::block($cid, $whA, ['product_id' => $pB, 'location_id' => $locB,
        'quantity' => 30, 'kind' => 'EXPIRED', 'reason' => 'po dobe použiteľnosti'], $uid);
    check('druhé blokovanie prešlo', $r['ok'], (string)($r['message'] ?? ''));
    $blockId2 = (int)($r['block_id'] ?? 0);

    $r = Blocking::writeOff($blockId2, $uid);
    check('odpis pripravil výdajku', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    $offDoc = (int)($r['doc_id'] ?? 0);
    check('výdajka je rozpracovaná',
        DB::val('SELECT status FROM documents WHERE id = :d', ['d' => $offDoc]) === 'DRAFT');
    check('výdajka má 30 ks z tej istej lokácie',
        near((float)DB::val('SELECT quantity FROM document_items WHERE document_id = :d',
                            ['d' => $offDoc], 0), 30)
        && (int)DB::val('SELECT location_id FROM document_items WHERE document_id = :d',
                        ['d' => $offDoc], 0) === $locB);
    check('blokovanie je uzavreté ako odpis',
        DB::val('SELECT status FROM stock_blocks WHERE id = :i', ['i' => $blockId2]) === 'WRITTEN_OFF');
    check('odpis drží zásobu rezervovanú',
        near((float)DB::val('SELECT reserved_quantity FROM stock_items
                              WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                                AND location_id = :l AND batch_no = \'\'',
                            ['c' => $cid, 'w' => $whA, 'p' => $pB, 'l' => $locB], 0), 30),
        'je ' . DB::val('SELECT reserved_quantity FROM stock_items
                          WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                            AND location_id = :l AND batch_no = \'\'',
                        ['c' => $cid, 'w' => $whA, 'p' => $pB, 'l' => $locB]));
    $r = Stock::postDocument($offDoc, $uid);
    check('odpisová výdajka sa dá zrealizovať', $r['ok'], (string)($r['message'] ?? ''));
    check('po odpise je lokácia prázdna', near($qtyAt($whA, $pB, $locB), 0),
        'je ' . $qtyAt($whA, $pB, $locB));

    /* ================================================================
     * 29. RIADENÉ ZAKLADANIE
     * ================================================================ */
    group('29. Riadené zakladanie');

    $pP = DB::insert('products', ['company_id' => $cid, 'code' => 'T-PUT', 'name' => 'Tovar na zakladanie',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $locP1 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'P-01',
        'is_active' => 1, 'zone' => 'P']);
    $locP2 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'P-02',
        'is_active' => 1, 'zone' => 'P']);
    $locP3 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'P-03',
        'is_active' => 1, 'zone' => 'P', 'capacity' => 5, 'capacity_mode' => 'BLOCK']);

    /* Prázdny sklad: navrhne sa čokoľvek voľné. */
    $sug = Putaway::suggest($cid, $whA, $pP, 10);
    check('na prázdnom sklade sa nájde kam', count($sug) > 0, 'návrhov ' . count($sug));
    check('lokácia s malou kapacitou sa neponúkne',
        !in_array($locP3, array_column($sug, 'location_id'), true));

    /* Tovar už niekde leží – návrh má ísť tam. */
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $pP, 'loc' => $locP2, 'q' => 20, 'price' => 10]]), $uid);
    $sug = Putaway::suggest($cid, $whA, $pP, 10);
    check('prvý návrh je tam, kde tovar už je',
        count($sug) > 0 && (int)$sug[0]['location_id'] === $locP2,
        'navrhuje ' . ($sug[0]['code'] ?? '—'));
    check('dôvod návrhu je vysvetlený',
        count($sug) > 0 && str_contains((string)$sug[0]['reason'], 'už je'),
        (string)($sug[0]['reason'] ?? ''));

    /* Predvolená lokácia karty prebije všetko. */
    DB::q('UPDATE products SET default_location_id = :l WHERE id = :p',
          ['l' => $locP1, 'p' => $pP]);
    $sug = Putaway::suggest($cid, $whA, $pP, 10);
    check('predvolená lokácia karty ide prvá',
        count($sug) > 0 && (int)$sug[0]['location_id'] === $locP1,
        'navrhuje ' . ($sug[0]['code'] ?? '—'));
    check('best() vráti to isté', Putaway::best($cid, $whA, $pP, 10) === $locP1);

    /* Doplnenie lokácií do dokladu. */
    $putDoc = $mkDoc('PR', $whA, [
        ['p' => $pP, 'loc' => 0,      'q' => 10, 'price' => 10],
        ['p' => $pP, 'loc' => $locP2, 'q' => 5,  'price' => 10],
    ]);
    $r = Putaway::fillDocument($putDoc);
    check('doplnil sa jeden riadok', $r['filled'] === 1, 'doplnených ' . $r['filled']);
    check('nič nechýba', $r['missing'] === 0);
    check('prázdny riadok dostal predvolenú lokáciu',
        (int)DB::val('SELECT location_id FROM document_items
                       WHERE document_id = :d AND quantity = 10', ['d' => $putDoc], 0) === $locP1);
    check('riadok so zadanou lokáciou sa nezmenil',
        (int)DB::val('SELECT location_id FROM document_items
                       WHERE document_id = :d AND quantity = 5', ['d' => $putDoc], 0) === $locP2);
    check('doplnený doklad sa dá zrealizovať', Stock::postDocument($putDoc, $uid)['ok']);

    /* Blokovaná lokácia bez kapacity: doklad sa nedoplní násilím. */
    $pQ = DB::insert('products', ['company_id' => $cid, 'code' => 'T-PUT2', 'name' => 'Objemný tovar',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    DB::q("UPDATE locations SET capacity = 1, capacity_mode = 'BLOCK'
            WHERE warehouse_id = :w AND code LIKE 'P-%'", ['w' => $whA]);
    $sug = Putaway::suggest($cid, $whA, $pQ, 500);
    check('keď sa nikam nezmestí, návrh je prázdny alebo mimo zóny P',
        !in_array($locP1, array_column($sug, 'location_id'), true)
        && !in_array($locP2, array_column($sug, 'location_id'), true));


    /* ================================================================
     * 30. PRÁVO NA NÁKUPNÉ CENY
     * ================================================================ */
    group('30. Právo na nákupné ceny');

    check('právo price.purchase je v zozname práv',
        (int)DB::val("SELECT COUNT(*) FROM permissions WHERE code = 'price.purchase'", [], 0) === 1,
        'bez neho treba spustiť migráciu 014');
    check('administrátor ho má',
        (int)DB::val("SELECT COUNT(*) FROM role_permissions rp
                       JOIN roles r ON r.id = rp.role_id
                       JOIN permissions p ON p.id = rp.permission_id
                      WHERE r.code = 'ADMIN' AND p.code = 'price.purchase'", [], 0) === 1);
    check('skladník ho predvolene nemá',
        (int)DB::val("SELECT COUNT(*) FROM role_permissions rp
                       JOIN roles r ON r.id = rp.role_id
                       JOIN permissions p ON p.id = rp.permission_id
                      WHERE r.code = 'SKLADNIK' AND p.code = 'price.purchase'", [], 0) === 0);

    /* Zakrytie ceny sa testuje priamo na session – presne tak sa na to
       pozerá aj aplikácia. */
    $permsBackup = $_SESSION['perms'] ?? [];
    $superBackup = $_SESSION['is_superadmin'] ?? null;
    unset($_SESSION['is_superadmin']);

    $_SESSION['perms'] = ['stock.view', 'price.purchase'];
    check('s právom sa cena vypíše', fmt_cost(12.3456, 4) === fmt_money(12.3456, 4),
        'je ' . fmt_cost(12.3456, 4));
    check('can_cost() je true', can_cost());

    $_SESSION['perms'] = ['stock.view'];
    check('bez práva sa cena zakryje', fmt_cost(12.3456, 4) === '•••',
        'je ' . fmt_cost(12.3456, 4));
    check('zakryje sa aj nula, nie len číslo', fmt_cost(0) === '•••');
    check('can_cost() je false', !can_cost());
    check('množstvo zostáva viditeľné', fmt_qty(12.5) !== '•••');

    $_SESSION['perms'] = $permsBackup;
    if ($superBackup !== null) {
        $_SESSION['is_superadmin'] = $superBackup;
    }


    /* ================================================================
     * 31. ETIKETY PRE TERMOTLAČIAREŇ (ZPL)
     * ================================================================ */
    group('31. Etikety pre termotlačiareň');

    $z = Zpl::productLabel(['code' => 'ABC-123', 'name' => 'Skrutka M8',
        'ean' => '8594001234561', 'unit_code' => 'ks', 'sale_price' => 2.45],
        ['w' => 50, 'h' => 30, 'copies' => 3, 'price' => true]);
    check('etiketa začína ^XA', str_starts_with($z, "^XA\n"));
    check('etiketa končí ^XZ', str_ends_with(trim($z), '^XZ'));
    check('má nastavené UTF-8 (^CI28)', str_contains($z, '^CI28'));
    check('šírka 50 mm pri 203 dpi je 394 bodov', str_contains($z, '^PW394'),
        'je ' . (preg_match('/\^PW(\d+)/', $z, $m) ? $m[1] : '?'));
    check('počet kusov sa prenesie', str_contains($z, '^PQ3'));
    check('platný EAN sa tlačí ako EAN-13 (^BEN)', str_contains($z, '^BEN,'));
    check('v EAN kóde je 12 číslic, kontrolnú dopočíta tlačiareň',
        str_contains($z, '^FD859400123456^FS'));
    check('cena je na etikete', str_contains($z, '2,45 EUR / ks'));

    $z2 = Zpl::productLabel(['code' => 'XYZ-9', 'name' => 'Tovar', 'ean' => '123'], []);
    check('neplatný EAN sa tlačí ako Code 128', str_contains($z2, '^BCN,'));
    check('cena sa bez vyžiadania netlačí', !str_contains($z2, 'EUR'));

    /* Riadiace znaky ZPL v texte by tlačiarni rozhodili celú etiketu. */
    $z3 = Zpl::productLabel(['code' => 'A^XZ~CD', 'name' => "prvý\nriadok"], []);
    check('striešky a vlnovky z textu zmiznú',
        substr_count($z3, '^XZ') === 1, 'výskytov ^XZ: ' . substr_count($z3, '^XZ'));
    check('v čiarovom kóde nie sú medzery namiesto znakov',
        str_contains($z3, '^FDAXZCD^FS'));

    /* Dlhý kód lokácie nesmie pretiecť mimo etikety. */
    $zl = Zpl::locationLabel(['code' => 'A-01-02-03-04-05', 'zone' => 'A',
        'warehouse_code' => 'SKL1'], ['w' => 70, 'h' => 40]);
    preg_match('/\^A0N,(\d+),/', $zl, $m);
    $fontH = (int)($m[1] ?? 0);
    $fits  = $fontH * 0.55 * 16;                 /* 16 znakov */
    $avail = (70 - 6) * Zpl::dotsPerMm(203);
    check('písmo sa zmenší, aby sa dlhý kód zmestil', $fits <= $avail,
        'potrebuje ' . round($fits) . ' bodov, k dispozícii ' . round($avail));
    check('krátky kód dostane veľké písmo',
        preg_match('/\^A0N,(\d+),/', Zpl::locationLabel(['code' => 'A-1'], ['h' => 40]), $m2)
        && (int)$m2[1] > $fontH);

    /* Paletová etiketa – SSCC musí mať identifikátor (00) aj FNC1. */
    $zp = Zpl::palletLabel(['sscc' => '003456789012345675', 'sender' => 'Firma'], []);
    check('SSCC je v kóde s identifikátorom 00',
        str_contains($zp, '^FD>;>800003456789012345675^FS'));
    check('pod kódom je čitateľný zápis SSCC', str_contains($zp, '(00) 0034 5678 9012 3456 75'));
    check('100×150 mm pri 203 dpi je 787×1181 bodov',
        str_contains($zp, '^PW787') && str_contains($zp, '^LL1181'));

    check('300 dpi má 11,811 bodov na mm', near(Zpl::dotsPerMm(300), 11.811, 0.001));
    check('neznáme rozlíšenie sa berie ako 203 dpi',
        near(Zpl::dotsPerMm(150), Zpl::dotsPerMm(203), 0.001));


    /* ================================================================
     * 32. REKLAMÁCIE A VRATKY
     * ================================================================ */
    group('32. Reklamácie a vratky');

    $pR = DB::insert('products', ['company_id' => $cid, 'code' => 'T-REK', 'name' => 'Reklamovaný tovar',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $locR = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'R-01', 'is_active' => 1]);

    $r = Claims::create($cid, ['kind' => 'CUSTOMER', 'partner_id' => $partner,
        'warehouse_id' => $whA, 'reason' => 'prasknutý kryt'], $uid);
    check('reklamácia sa založila', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    $clId = (int)($r['id'] ?? 0);
    $cl = Claims::get($clId);
    check('číslo má tvar rok/poradie',
        (bool)preg_match('/^\d{4}\/\d{3}$/', (string)($cl['number'] ?? '')),
        'je ' . ($cl['number'] ?? '?'));
    check('nová reklamácia je v stave Prijatá', (string)$cl['status'] === 'NEW');

    $r = Claims::create($cid, ['kind' => 'CUSTOMER', 'partner_id' => $partner,
        'warehouse_id' => $whA, 'reason' => ''], $uid);
    check('bez dôvodu sa reklamácia nezaloží', !$r['ok'], (string)($r['message'] ?? ''));

    $r = Claims::createReturn($clId, $uid);
    check('bez položiek vratka nevznikne', !$r['ok'], (string)($r['message'] ?? ''));

    $r = Claims::addItem($clId, ['product_id' => $pR, 'quantity' => 4,
        'unit_price' => 25, 'defect' => 'prasknutý kryt']);
    check('položka sa pridala', $r['ok'], (string)($r['message'] ?? ''));
    $cl = Claims::get($clId);
    check('prepočet položiek sedí',
        (int)$cl['item_count'] === 1 && near((float)$cl['total_quantity'], 4)
        && near((float)$cl['total_value'], 100),
        'položiek ' . $cl['item_count'] . ', hodnota ' . $cl['total_value']);

    $r = Claims::createReturn($clId, $uid);
    check('vratka od odberateľa vznikla', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    $voDoc = (int)($r['doc_id'] ?? 0);
    check('doklad je typu VO',
        DB::val('SELECT doc_type FROM documents WHERE id = :d', ['d' => $voDoc]) === 'VO');
    check('doklad vie, ku ktorej reklamácii patrí',
        (int)DB::val('SELECT claim_id FROM documents WHERE id = :d', ['d' => $voDoc], 0) === $clId);
    check('reklamácia prešla do posudzovania',
        DB::val('SELECT status FROM claims WHERE id = :i', ['i' => $clId]) === 'REVIEW');

    $r = Claims::createReturn($clId, $uid);
    check('druhá vratka k tej istej reklamácii nevznikne', !$r['ok'], (string)($r['message'] ?? ''));

    $r = Claims::blockReceived($clId, $uid);
    check('kým nie je vratka zrealizovaná, nie je čo blokovať', !$r['ok'],
        (string)($r['message'] ?? ''));

    DB::q('UPDATE document_items SET location_id = :l WHERE document_id = :d',
          ['l' => $locR, 'd' => $voDoc]);
    $r = Stock::postDocument($voDoc, $uid);
    check('vratka sa zrealizovala a tovar je na sklade', $r['ok'], (string)($r['message'] ?? ''));
    check('na sklade sú 4 ks', near($qtyAt($whA, $pR, $locR), 4),
        'je ' . $qtyAt($whA, $pR, $locR));
    check('zatiaľ je celá zásoba voľná', near(Stock::available($cid, $whA, $pR), 4));

    $r = Claims::blockReceived($clId, $uid);
    check('reklamovaný tovar sa zablokoval', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    check('voľná zásoba je nula – nikto to omylom nevydá',
        near(Stock::available($cid, $whA, $pR), 0),
        'je ' . Stock::available($cid, $whA, $pR));
    check('fyzicky tovar na sklade zostal', near($qtyAt($whA, $pR, $locR), 4));
    check('blokovanie sa odvoláva na číslo reklamácie',
        (int)DB::val("SELECT COUNT(*) FROM stock_blocks
                       WHERE company_id = :c AND status = 'ACTIVE' AND reason = :r",
                     ['c' => $cid, 'r' => 'Reklamácia ' . (string)$cl['number']], 0) === 1);

    /* Reklamáciu so zrealizovaným dokladom nemožno len tak zrušiť. */
    $r = Claims::cancel($clId, $uid, 'omyl');
    check('reklamáciu so zrealizovaným dokladom nemožno zrušiť', !$r['ok'],
        (string)($r['message'] ?? ''));

    /* Vybavenie: tovar je v poriadku, vracia sa do zásoby. */
    $r = Claims::close($clId, 'STOCK', $uid, 'dodávateľ uznal, tovar v poriadku');
    check('reklamácia sa vybavila', $r['ok'], (string)($r['message'] ?? ''));
    check('tovar je opäť voľný', near(Stock::available($cid, $whA, $pR), 4),
        'je ' . Stock::available($cid, $whA, $pR));
    check('stav je Vybavená',
        DB::val('SELECT status FROM claims WHERE id = :i', ['i' => $clId]) === 'CLOSED');
    check('výsledok je zapísaný',
        DB::val('SELECT resolution FROM claims WHERE id = :i', ['i' => $clId]) === 'STOCK');
    $r = Claims::close($clId, 'STOCK', $uid);
    check('vybaviť dvakrát sa nedá', !$r['ok'], (string)($r['message'] ?? ''));
    $r = Claims::addItem($clId, ['product_id' => $pR, 'quantity' => 1]);
    check('do vybavenej reklamácie sa položky nepridávajú', !$r['ok'], (string)($r['message'] ?? ''));

    /* Vybavenie odpisom – pripraví výdajku. */
    $r = Claims::create($cid, ['kind' => 'CUSTOMER', 'partner_id' => $partner,
        'warehouse_id' => $whA, 'reason' => 'rozbité pri doprave'], $uid);
    $cl2 = (int)($r['id'] ?? 0);
    Claims::addItem($cl2, ['product_id' => $pR, 'quantity' => 2, 'unit_price' => 25]);
    $r = Claims::createReturn($cl2, $uid);
    $voDoc2 = (int)($r['doc_id'] ?? 0);
    DB::q('UPDATE document_items SET location_id = :l WHERE document_id = :d',
          ['l' => $locR, 'd' => $voDoc2]);
    Stock::postDocument($voDoc2, $uid);
    Claims::blockReceived($cl2, $uid);
    $r = Claims::close($cl2, 'WRITE_OFF', $uid, 'neopraviteľné');
    check('odpis sa vybavil', $r['ok'], (string)($r['message'] ?? ''));
    $offDocs = DB::all("SELECT id FROM documents
                         WHERE claim_id = :c AND doc_type = 'VY'", ['c' => $cl2]);
    check('na odpis je pripravená výdajka', count($offDocs) === 1,
        'dokladov ' . count($offDocs));
    check('odpisová výdajka je napojená na reklamáciu',
        count($offDocs) === 1
        && (int)DB::val('SELECT claim_id FROM documents WHERE id = :d',
                        ['d' => (int)$offDocs[0]['id']], 0) === $cl2);

    /* Reklamácia dodávateľovi – tovar odchádza. */
    $r = Claims::create($cid, ['kind' => 'SUPPLIER', 'partner_id' => $partner,
        'warehouse_id' => $whA, 'reason' => 'vadná séria'], $uid);
    $cl3 = (int)($r['id'] ?? 0);
    check('reklamácia dodávateľovi sa založila', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    $r = Claims::createReturn($cl3, $uid);
    check('reklamácia dodávateľovi nedostane vratku od odberateľa', !$r['ok'],
        (string)($r['message'] ?? ''));

    Stock::postDocument($mkDoc('PR', $whA, [['p' => $pR, 'loc' => $locR, 'q' => 10, 'price' => 20]]), $uid);
    Claims::addItem($cl3, ['product_id' => $pR, 'location_id' => $locR,
        'quantity' => 3, 'unit_price' => 20, 'defect' => 'vadná séria']);
    $r = Claims::createSupplierReturn($cl3, $uid);
    check('vratka dodávateľovi vznikla', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    $vdDoc = (int)($r['doc_id'] ?? 0);
    check('doklad je typu VD',
        DB::val('SELECT doc_type FROM documents WHERE id = :d', ['d' => $vdDoc]) === 'VD');
    check('riadky majú doplnenú lokáciu',
        (int)DB::val('SELECT COUNT(*) FROM document_items
                       WHERE document_id = :d AND location_id = 0', ['d' => $vdDoc], 0) === 0);
    $before = $qtyAt($whA, $pR, $locR);
    $r = Stock::postDocument($vdDoc, $uid);
    check('vratka dodávateľovi sa zrealizovala', $r['ok'], (string)($r['message'] ?? ''));
    check('zo skladu odišli 3 ks', near($qtyAt($whA, $pR, $locR), $before - 3),
        'je ' . $qtyAt($whA, $pR, $locR) . ', pred ' . $before);
    check('pohyb je zapísaný ako VD',
        (int)DB::val("SELECT COUNT(*) FROM stock_movements
                       WHERE document_id = :d AND doc_type = 'VD'", ['d' => $vdDoc], 0) > 0);

    /* Zrušenie reklamácie bez dokladov uvoľní blokovanie. */
    $r = Claims::create($cid, ['kind' => 'CUSTOMER', 'partner_id' => $partner,
        'warehouse_id' => $whA, 'reason' => 'omyl'], $uid);
    $cl4 = (int)($r['id'] ?? 0);
    $r = Claims::cancel($cl4, $uid, 'odberateľ si to rozmyslel');
    check('reklamáciu bez dokladov možno zrušiť', $r['ok'], (string)($r['message'] ?? ''));
    check('stav je Zrušená',
        DB::val('SELECT status FROM claims WHERE id = :i', ['i' => $cl4]) === 'CANCELLED');

    check('otvorené reklamácie sa počítajú',
        Claims::openCount($cid, $whA) === 1,
        'je ' . Claims::openCount($cid, $whA));

    /* ================================================================
     * 33. REGISTER TYPOV DOKLADOV
     * ================================================================ */
    group('33. Register typov dokladov');

    check('register pozná sedem typov', count(doc_types()) === 7,
        'je ' . count(doc_types()));
    check('vratka od odberateľa je príjem', doc_type_dir('VO') === 'in');
    check('vratka dodávateľovi je výdaj', doc_type_dir('VD') === 'out');
    check('prevodka je prevod', doc_type_dir('PP') === 'transfer');
    check('inventúrne doklady nezakladá obsluha',
        !in_array('IP', doc_type_manual(), true) && !in_array('IM', doc_type_manual(), true));
    check('vratky obsluha zakladá',
        in_array('VO', doc_type_manual(), true) && in_array('VD', doc_type_manual(), true));
    check('každý typ má názov aj ikonu', (function (): bool {
        foreach (doc_types() as $c => $i) {
            if (doc_type_name($c) === $c || doc_type_icon($c) === 'file'
                || ($i['plural'] ?? '') === '') {
                return false;
            }
        }
        return true;
    })());
    check('číselný rad pre vratku sa vytvorí sám',
        Numbering::defaultSeriesId($cid, 'VO') > 0);
    check('práva vratiek idú podľa smeru',
        Auth::canDoc('VO', 'view') === Auth::canDoc('PR', 'view')
        && Auth::canDoc('VD', 'view') === Auth::canDoc('VY', 'view'));


    /* ================================================================
     * 34. SÉRIOVÉ ČÍSLA
     * ================================================================ */
    group('34. Sériové čísla');

    check('text sa rozoberie na čísla',
        Serials::parse("SN1, SN2;SN3\nSN4\tSN5  SN1") === ['SN1', 'SN2', 'SN3', 'SN4', 'SN5']);
    check('prázdny vstup nedá nič', Serials::parse('   ') === []);

    $pS2 = DB::insert('products', ['company_id' => $cid, 'code' => 'T-SER', 'name' => 'Stroj so sériovým číslom',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1, 'serial_tracked' => 1]);
    $locS2 = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'S-09', 'is_active' => 1]);
    check('karta sleduje sériové čísla', Serials::tracked($pS2));
    check('iná karta ich nesleduje', !Serials::tracked($p1));

    /* Príjem troch kusov – doklad bez čísel sa nesmie zrealizovať. */
    $snDoc = $mkDoc('PR', $whA, [['p' => $pS2, 'loc' => $locS2, 'q' => 3, 'price' => 500]]);
    $snItem = (int)DB::val('SELECT id FROM document_items WHERE document_id = :d',
                           ['d' => $snDoc], 0);
    $v = Serials::validateDocument($snDoc);
    check('bez čísel kontrola hlási chybu', count($v['errors']) === 1,
        implode(' | ', $v['errors']));
    $r = Stock::postDocument($snDoc, $uid);
    check('doklad bez sériových čísel sa nezrealizuje', !$r['ok'], (string)($r['message'] ?? ''));
    check('hláška hovorí o sériových číslach',
        str_contains((string)($r['message'] ?? ''), 'ériové'), (string)($r['message'] ?? ''));
    check('na sklade nič nepribudlo', near($qtyAt($whA, $pS2, $locS2), 0));

    $r = Serials::attach($snItem, 'SN-A1 SN-A2', $cid);
    check('dve čísla sa pridali', $r['ok'] && $r['added'] === 2, (string)($r['message'] ?? ''));
    $v = Serials::validateDocument($snDoc);
    check('dve z troch stále nestačia', count($v['errors']) === 1);

    $r = Serials::attach($snItem, 'SN-A2', $cid);
    check('to isté číslo sa nepridá dvakrát', !$r['ok'], (string)($r['message'] ?? ''));

    $r = Serials::attach($snItem, 'SN-A3 SN-A4', $cid);
    check('nad množstvo riadku sa pridá len to, čo sa zmestí',
        $r['added'] === 1, 'pridaných ' . $r['added']);
    check('prebytočné je v preskočených', count($r['skipped']) === 1);

    check('riadok má tri čísla', count(Serials::forItem($snItem)) === 3);
    check('staré pole na riadku sa doplnilo',
        str_contains((string)DB::val('SELECT serial_no FROM document_items WHERE id = :i',
                                     ['i' => $snItem], ''), 'SN-A1'));

    $r = Stock::postDocument($snDoc, $uid);
    check('s číslami sa doklad zrealizoval', $r['ok'], (string)($r['message'] ?? ''));
    check('na sklade sú 3 ks', near($qtyAt($whA, $pS2, $locS2), 3));
    check('v evidencii sú tri kusy na sklade',
        (int)DB::val("SELECT COUNT(*) FROM serial_numbers
                       WHERE company_id = :c AND product_id = :p AND status = 'IN_STOCK'",
                     ['c' => $cid, 'p' => $pS2], 0) === 3);
    $sn1 = DB::one('SELECT * FROM serial_numbers
                     WHERE company_id = :c AND serial_no = :s', ['c' => $cid, 's' => 'SN-A1']);
    check('kus vie, kde je',
        $sn1 && (int)$sn1['warehouse_id'] === $whA && (int)$sn1['location_id'] === $locS2);
    check('kus vie, ktorým dokladom prišiel',
        $sn1 && (int)$sn1['in_document_id'] === $snDoc);

    /* Výdaj jedného kusa. */
    $snOut = $mkDoc('VY', $whA, [['p' => $pS2, 'loc' => $locS2, 'q' => 1, 'price' => 0]]);
    $snOutItem = (int)DB::val('SELECT id FROM document_items WHERE document_id = :d',
                              ['d' => $snOut], 0);
    $r = Serials::attach($snOutItem, 'SN-A1', $cid);
    check('číslo zo skladu sa dá vydať', $r['ok'], (string)($r['message'] ?? ''));
    $r = Stock::postDocument($snOut, $uid);
    check('výdaj so sériovým číslom prešiel', $r['ok'], (string)($r['message'] ?? ''));
    $sn1 = DB::one('SELECT * FROM serial_numbers
                     WHERE company_id = :c AND serial_no = :s', ['c' => $cid, 's' => 'SN-A1']);
    check('kus je označený ako odídený', $sn1 && (string)$sn1['status'] === 'SHIPPED');
    check('kus vie, ktorým dokladom odišiel',
        $sn1 && (int)$sn1['out_document_id'] === $snOut);
    check('kus už nemá lokáciu', $sn1 && (int)$sn1['location_id'] === 0);

    /* Ten istý kus druhýkrát vydať nemožno – to je najdôležitejšia
       vlastnosť celej evidencie. */
    $snOut2 = $mkDoc('VY', $whA, [['p' => $pS2, 'loc' => $locS2, 'q' => 1, 'price' => 0]]);
    $snOutItem2 = (int)DB::val('SELECT id FROM document_items WHERE document_id = :d',
                               ['d' => $snOut2], 0);
    $r = Serials::attach($snOutItem2, 'SN-A1', $cid);
    check('odídený kus sa znova priradiť nedá', !$r['ok'], (string)($r['message'] ?? ''));
    check('v preskočených je dôvod',
        count($r['skipped']) === 1 && str_contains($r['skipped'][0], 'odišlo'),
        implode(' ', $r['skipped']));

    /* Neznáme číslo prejde s upozornením – sledovanie sa zapína kedykoľvek. */
    $r = Serials::attach($snOutItem2, 'SN-NEZNAME', $cid);
    check('neznáme číslo sa priradiť dá', $r['ok'], (string)($r['message'] ?? ''));
    $v = Serials::validateDocument($snOut2);
    check('neznáme číslo je len upozornenie, nie chyba',
        $v['errors'] === [] && count($v['warnings']) === 1,
        'chýb ' . count($v['errors']) . ', upozornení ' . count($v['warnings']));
    $r = Stock::postDocument($snOut2, $uid);
    check('doklad s neznámym číslom prejde', $r['ok'], (string)($r['message'] ?? ''));
    check('upozornenie je v hláške',
        str_contains((string)($r['message'] ?? ''), 'nie je v evidencii'),
        (string)($r['message'] ?? ''));
    check('neznáme číslo sa dostalo do evidencie ako odídené',
        DB::val("SELECT status FROM serial_numbers
                  WHERE company_id = :c AND serial_no = 'SN-NEZNAME'", ['c' => $cid]) === 'SHIPPED');

    /* Storno vráti kus na sklad. */
    $r = Stock::cancelDocument($snOut, $uid, 'skúška storna');
    check('storno výdaja prešlo', $r['ok'], (string)($r['message'] ?? ''));
    $sn1 = DB::one('SELECT * FROM serial_numbers
                     WHERE company_id = :c AND serial_no = :s', ['c' => $cid, 's' => 'SN-A1']);
    check('po storne je kus opäť na sklade', $sn1 && (string)$sn1['status'] === 'IN_STOCK');
    check('vrátil sa na svoju lokáciu', $sn1 && (int)$sn1['location_id'] === $locS2);
    check('väzba na výdajku je zrušená', $sn1 && $sn1['out_document_id'] === null);

    /* Na realizovanom doklade sa čísla nemenia. */
    $r = Serials::attach($snItem, 'SN-A9', $cid);
    check('na realizovanom doklade sa čísla nepridávajú', !$r['ok'], (string)($r['message'] ?? ''));
    $r = Serials::detach($snItem, 'SN-A1', $cid);
    check('ani neodoberajú', !$r['ok'], (string)($r['message'] ?? ''));

    /* História a doklady kusa. */
    $h = Serials::history($cid, 'SN-A1');
    check('história kusa sa nájde', count($h) === 1);
    check('história pozná kartu',
        count($h) === 1 && (string)$h[0]['product_code'] === 'T-SER');
    $hd = Serials::documents($cid, 'SN-A1');
    check('kus pozná svoje doklady', count($hd) >= 2, 'dokladov ' . count($hd));

    /* Vyradenie. */
    $r = Serials::scrap((int)$sn1['id'], $uid, 'zničené pri servise');
    check('kus sa dá vyradiť', $r['ok'], (string)($r['message'] ?? ''));
    check('stav je vyradené',
        DB::val('SELECT status FROM serial_numbers WHERE id = :i',
                ['i' => (int)$sn1['id']]) === 'SCRAPPED');
    $snOut3 = $mkDoc('VY', $whA, [['p' => $pS2, 'loc' => $locS2, 'q' => 1, 'price' => 0]]);
    $snOutItem3 = (int)DB::val('SELECT id FROM document_items WHERE document_id = :d',
                               ['d' => $snOut3], 0);
    $r = Serials::attach($snOutItem3, 'SN-A1', $cid);
    check('vyradený kus sa vydať nedá', !$r['ok'], (string)($r['message'] ?? ''));

    /* Karta bez sledovania nič nevynucuje. */
    $plain = $mkDoc('PR', $whA, [['p' => $p1, 'loc' => $locA1, 'q' => 5, 'price' => 10]]);
    $v = Serials::validateDocument($plain);
    check('karta bez sledovania nič nevyžaduje',
        $v['errors'] === [] && $v['warnings'] === []);
    check('taký doklad sa zrealizuje', Stock::postDocument($plain, $uid)['ok']);


    /* ================================================================
     * 35. MONTÁŽ A ROZOBRANIE SÁD
     * ================================================================ */
    group('35. Montáž a rozobranie sád');

    $kit = DB::insert('products', ['company_id' => $cid, 'code' => 'T-SADA', 'name' => 'Darčeková sada',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $cA  = DB::insert('products', ['company_id' => $cid, 'code' => 'T-KOMP-A', 'name' => 'Komponent A',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $cB  = DB::insert('products', ['company_id' => $cid, 'code' => 'T-KOMP-B', 'name' => 'Komponent B',
        'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $locK = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'K-01', 'is_active' => 1]);

    check('karta zatiaľ nie je sada', !Kits::isKit($kit));
    $r = Kits::setComponent($cid, $kit, $cA, 2, 'dve kusy A');
    check('komponent sa pridal', $r['ok'], (string)($r['message'] ?? ''));
    $r = Kits::setComponent($cid, $kit, $cB, 3);
    check('druhý komponent sa pridal', $r['ok'], (string)($r['message'] ?? ''));
    check('karta je sada', Kits::isKit($kit));
    check('zloženie má dva komponenty', count(Kits::components($kit)) === 2);

    $r = Kits::setComponent($cid, $kit, $kit, 1);
    check('sada nemôže obsahovať samu seba', !$r['ok'], (string)($r['message'] ?? ''));
    $r = Kits::setComponent($cid, $cA, $kit, 1);
    check('zacyklené zloženie sa odmietne', !$r['ok'], (string)($r['message'] ?? ''));
    $r = Kits::setComponent($cid, $kit, $cA, 0);
    check('nulové množstvo sa odmietne', !$r['ok'], (string)($r['message'] ?? ''));

    $r = Kits::setComponent($cid, $kit, $cA, 2);
    check('zmena množstva prepíše, nepridá',
        $r['ok'] && count(Kits::components($kit)) === 2);

    /* Bez zásoby sa montovať nedá. */
    $chk = Kits::canAssemble($cid, $whA, $kit, 1);
    check('bez komponentov sa nedá zmontovať nič', near($chk['max'], 0),
        'max ' . $chk['max']);
    check('chýbajúce komponenty sú vymenované', count($chk['missing']) === 2);
    $r = Kits::assemble($cid, $whA, $kit, 1, $locK, $uid);
    check('montáž bez zásoby neprejde', !$r['ok'], (string)($r['message'] ?? ''));

    /* Príjem komponentov: A za 10, B za 5. */
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $cA, 'loc' => $locK, 'q' => 100, 'price' => 10]]), $uid);
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $cB, 'loc' => $locK, 'q' => 100, 'price' => 5]]), $uid);

    $chk = Kits::canAssemble($cid, $whA, $kit, 1);
    check('z 100 A (2 na sadu) a 100 B (3 na sadu) je 33 sád', near($chk['max'], 33),
        'max ' . $chk['max']);
    check('nič nechýba', $chk['missing'] === []);

    $chk = Kits::canAssemble($cid, $whA, $kit, 50);
    check('na 50 sád zásoba nestačí', count($chk['missing']) > 0);

    /* Montáž 10 sád: 20× A po 10 + 30× B po 5 = 200 + 150 = 350. */
    $r = Kits::assemble($cid, $whA, $kit, 10, $locK, $uid, 'skúšobná montáž');
    check('montáž prešla', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    check('ubudlo 20 kusov A', near($qtyAt($whA, $cA, $locK), 80),
        'je ' . $qtyAt($whA, $cA, $locK));
    check('ubudlo 30 kusov B', near($qtyAt($whA, $cB, $locK), 70),
        'je ' . $qtyAt($whA, $cB, $locK));
    check('na sklade je 10 sád', near($qtyAt($whA, $kit, $locK), 10),
        'je ' . $qtyAt($whA, $kit, $locK));
    check('sada sa prijala za cenu komponentov (35 za kus)',
        near($avgPrice($whA, $kit, $locK), 35.0),
        'je ' . $avgPrice($whA, $kit, $locK));

    $op = DB::one('SELECT * FROM kit_operations WHERE id = :i', ['i' => (int)($r['op_id'] ?? 0)]);
    check('operácia je zapísaná', $op !== null);
    check('hodnota operácie je 350', $op && near((float)$op['total_value'], 350.0),
        'je ' . ($op['total_value'] ?? '?'));
    check('operácia drží oba doklady',
        $op && (int)$op['out_document_id'] === (int)$r['out_doc']
            && (int)$op['in_document_id'] === (int)$r['in_doc']);
    check('výdajka komponentov je realizovaná',
        DB::val('SELECT status FROM documents WHERE id = :d',
                ['d' => (int)$r['out_doc']]) === 'POSTED');
    check('príjemka sady je realizovaná',
        DB::val('SELECT status FROM documents WHERE id = :d',
                ['d' => (int)$r['in_doc']]) === 'POSTED');
    check('montážou nevznikla ani nezmizla hodnota',
        near(10 * $avgPrice($whA, $kit, $locK), 350.0, 0.05));

    /* Rozobranie 4 sád: hodnota 4 × 35 = 140 sa rozdelí medzi A a B
       v pomere ich podielu (2×10 = 20 : 3×5 = 15, teda 20/35 : 15/35). */
    $aBefore = $qtyAt($whA, $cA, $locK);
    $bBefore = $qtyAt($whA, $cB, $locK);
    $r = Kits::disassemble($cid, $whA, $kit, 4, 0, $uid, 'skúšobné rozobranie');
    check('rozobranie prešlo', $r['ok'], strip_tags((string)($r['message'] ?? '')));
    check('sád zostalo 6', near($qtyAt($whA, $kit, $locK), 6),
        'je ' . $qtyAt($whA, $kit, $locK));
    check('pribudlo 8 kusov A', near($qtyAt($whA, $cA, $locK), $aBefore + 8),
        'je ' . $qtyAt($whA, $cA, $locK) . ', pred ' . $aBefore);
    check('pribudlo 12 kusov B', near($qtyAt($whA, $cB, $locK), $bBefore + 12),
        'je ' . $qtyAt($whA, $cB, $locK) . ', pred ' . $bBefore);

    $op2 = DB::one("SELECT * FROM kit_operations WHERE company_id = :c
                     AND direction = 'DISASSEMBLE' ORDER BY id DESC LIMIT 1", ['c' => $cid]);
    check('rozobranie je zapísané ako opačná operácia', $op2 !== null);
    check('hodnota rozobrania je 140', $op2 && near((float)$op2['total_value'], 140.0),
        'je ' . ($op2['total_value'] ?? '?'));
    $inVal = (float)DB::val('SELECT COALESCE(SUM(line_total),0) FROM document_items
                              WHERE document_id = :d',
                            ['d' => (int)($r['in_doc'] ?? 0)], 0);
    check('rozdelená hodnota sa presne rovná hodnote sád', near($inVal, 140.0, 0.01),
        'je ' . $inVal);

    /* Rozobrať viac, než je na sklade, nemožno. */
    $r = Kits::disassemble($cid, $whA, $kit, 999, 0, $uid);
    check('rozobrať viac než je na sklade nemožno', !$r['ok'], (string)($r['message'] ?? ''));

    /* Karta bez zloženia sa montovať nedá. */
    $r = Kits::assemble($cid, $whA, $p1, 1, $locA1, $uid);
    check('karta bez zloženia sa montovať nedá', !$r['ok'], (string)($r['message'] ?? ''));

    check('sada je v zozname sád',
        in_array($kit, array_map(static fn($k) => (int)$k['id'], Kits::kitProducts($cid)), true));
    check('história montáží má dve operácie',
        count(array_filter(Kits::operations($cid, $whA),
              static fn($o) => (int)$o['product_id'] === $kit)) === 2);

    $r = Kits::delComponent($cid, $kit, $cB);
    check('komponent sa dá odobrať', $r['ok']);
    check('zloženie má už len jeden komponent', count(Kits::components($kit)) === 1);


    /* ================================================================
     * 36. BALENIE A EXPEDÍCIA
     * ================================================================ */
    group('36. Balenie a expedícia');

    $carrier = DB::insert('carriers', ['company_id' => $cid, 'code' => 'TCR',
        'name' => 'Testovací prepravca', 'is_active' => 1,
        'tracking_url' => 'https://priklad.sk/sledovanie?c={t}']);

    $pZ = DB::insert('products', ['company_id' => $cid, 'code' => 'T-EXP', 'name' => 'Tovar na expedíciu',
        'unit_id' => $unit, 'vat_rate' => 23, 'weight_kg' => 2, 'is_active' => 1]);
    $locZ = DB::insert('locations', ['warehouse_id' => $whA, 'code' => 'Z-01', 'is_active' => 1]);
    Stock::postDocument($mkDoc('PR', $whA, [['p' => $pZ, 'loc' => $locZ, 'q' => 100, 'price' => 10]]), $uid);

    $r = Shipments::create($cid, ['warehouse_id' => $whA, 'partner_id' => $partner,
        'carrier_id' => $carrier], $uid);
    check('zásielka sa založila', $r['ok'], (string)($r['message'] ?? ''));
    $zid = (int)($r['id'] ?? 0);
    $z = Shipments::get($zid);
    check('číslo má tvar Zrok/poradie',
        (bool)preg_match('/^Z\d{4}\/\d{4}$/', (string)($z['number'] ?? '')),
        'je ' . ($z['number'] ?? '?'));
    check('nová zásielka sa chystá', (string)$z['status'] === 'NEW');

    $r = Shipments::create($cid, ['warehouse_id' => $whA, 'partner_id' => 0], $uid);
    check('bez odberateľa sa zásielka nezaloží', !$r['ok'], (string)($r['message'] ?? ''));

    /* Prázdnu zásielku nemožno zabaliť ani odoslať. */
    $r = Shipments::pack($zid, 1, 10, $uid);
    check('prázdnu zásielku nemožno zabaliť', !$r['ok'], (string)($r['message'] ?? ''));
    $r = Shipments::ship($zid, 'X1', $uid);
    check('prázdnu zásielku nemožno odoslať', !$r['ok'], (string)($r['message'] ?? ''));

    /* Výdajka – zatiaľ rozpracovaná. */
    $vy1 = $mkDoc('VY', $whA, [['p' => $pZ, 'loc' => $locZ, 'q' => 5, 'price' => 20]]);
    DB::q('UPDATE documents SET partner_id = :p WHERE id = :d',
          ['p' => $partner, 'd' => $vy1]);

    $r = Shipments::addDocument($zid, $vy1, $cid);
    check('výdajka sa pridala do zásielky', $r['ok'], (string)($r['message'] ?? ''));
    $z = Shipments::get($zid);
    check('zásielka vie, že má jeden doklad', (int)$z['doc_count'] === 1,
        'je ' . $z['doc_count']);
    check('dopočítaná hmotnosť je 10 kg (5 × 2)',
        near((float)$z['calc_weight_kg'], 10.0), 'je ' . $z['calc_weight_kg']);
    check('dopočítaná hodnota je 100', near((float)$z['total_value'], 100.0),
        'je ' . $z['total_value']);

    $r = Shipments::addDocument($zid, $vy1, $cid);
    check('ten istý doklad sa nepridá dvakrát', !$r['ok'], (string)($r['message'] ?? ''));

    /* Príjemka do zásielky nepatrí. */
    $prX = $mkDoc('PR', $whA, [['p' => $pZ, 'loc' => $locZ, 'q' => 1, 'price' => 10]]);
    $r = Shipments::addDocument($zid, $prX, $cid);
    check('príjemka do zásielky nepatrí', !$r['ok'], (string)($r['message'] ?? ''));

    /* Doklad iného odberateľa nepatrí do tej istej zásielky. */
    $partner2 = DB::insert('partners', ['company_id' => $cid, 'code' => 'T-P2',
        'name' => 'Druhý odberateľ', 'is_active' => 1]);
    $vyOther = $mkDoc('VY', $whA, [['p' => $pZ, 'loc' => $locZ, 'q' => 1, 'price' => 20]]);
    DB::q('UPDATE documents SET partner_id = :p WHERE id = :d',
          ['p' => $partner2, 'd' => $vyOther]);
    $r = Shipments::addDocument($zid, $vyOther, $cid);
    check('doklad iného odberateľa sa nepridá', !$r['ok'], (string)($r['message'] ?? ''));

    /* Zabalenie. */
    $r = Shipments::pack($zid, 2, 12.5, $uid, 'volať pred doručením');
    check('zásielka sa zabalila', $r['ok'], (string)($r['message'] ?? ''));
    $z = Shipments::get($zid);
    check('stav je zabalené', (string)$z['status'] === 'PACKED');
    check('balíky a hmotnosť sú zapísané',
        (int)$z['package_count'] === 2 && near((float)$z['weight_kg'], 12.5));

    /* Odoslanie s nezrealizovanou výdajkou nesmie prejsť – tovar by
       odišiel a v systéme by stále bol na sklade. */
    $r = Shipments::ship($zid, 'TRACK-1', $uid);
    check('s nezrealizovanou výdajkou zásielka neodíde', !$r['ok'],
        (string)($r['message'] ?? ''));
    check('hláška vymenuje, čo treba zrealizovať',
        str_contains((string)($r['message'] ?? ''), 'zrealizujte'), (string)($r['message'] ?? ''));

    check('výdajka sa zrealizovala', Stock::postDocument($vy1, $uid)['ok']);
    $r = Shipments::ship($zid, 'TRACK-1', $uid);
    check('po realizácii zásielka odíde', $r['ok'], (string)($r['message'] ?? ''));
    $z = Shipments::get($zid);
    check('stav je odoslané', (string)$z['status'] === 'SHIPPED');
    check('číslo od prepravcu je zapísané', (string)$z['tracking_no'] === 'TRACK-1');
    check('odkaz na sledovanie sa poskladá',
        Shipments::trackingUrl($z) === 'https://priklad.sk/sledovanie?c=TRACK-1',
        Shipments::trackingUrl($z));

    /* Do odoslanej zásielky sa už nepridáva ani sa z nej neodoberá. */
    $vy2 = $mkDoc('VY', $whA, [['p' => $pZ, 'loc' => $locZ, 'q' => 2, 'price' => 20]]);
    DB::q('UPDATE documents SET partner_id = :p WHERE id = :d',
          ['p' => $partner, 'd' => $vy2]);
    $r = Shipments::addDocument($zid, $vy2, $cid);
    check('do odoslanej zásielky sa nepridáva', !$r['ok'], (string)($r['message'] ?? ''));
    $r = Shipments::removeDocument($zid, $vy1, $cid);
    check('z odoslanej zásielky sa neodoberá', !$r['ok'], (string)($r['message'] ?? ''));
    $r = Shipments::cancel($zid, $uid, 'omyl');
    check('odoslanú zásielku nemožno zrušiť', !$r['ok'], (string)($r['message'] ?? ''));

    /* Číslo od prepravcu sa dá doplniť aj potom. */
    $r = Shipments::setTracking($zid, 'TRACK-2', $uid);
    check('číslo zásielky sa dá opraviť', $r['ok']);
    check('nové číslo je uložené',
        (string)DB::val('SELECT tracking_no FROM shipments WHERE id = :i',
                        ['i' => $zid]) === 'TRACK-2');

    /* Obsah a podklad pre prepravcu. */
    $items = Shipments::items($zid);
    check('obsah zásielky je zoskupený po kartách', count($items) === 1,
        'položiek ' . count($items));
    check('v obsahu je 5 kusov',
        count($items) === 1 && near((float)$items[0]['quantity'], 5));

    $ex = Shipments::exportRows($cid, [$zid]);
    check('podklad pre prepravcu má jeden riadok', count($ex['rows']) === 1);
    check('podklad nesie adresu aj hmotnosť',
        count($ex['rows']) === 1 && $ex['rows'][0]['packages'] === 2
        && near((float)$ex['rows'][0]['weight_kg'], 12.5));
    check('podklad nesie čísla dokladov',
        count($ex['rows']) === 1 && str_contains((string)$ex['rows'][0]['documents'], 'VY'),
        (string)($ex['rows'][0]['documents'] ?? ''));

    /* Doklad už v zásielke nie je kandidátom na ďalšiu. */
    $cands = Shipments::candidates($cid, $whA, $partner);
    check('doklad v zásielke sa druhýkrát nenabíza',
        !in_array($vy1, array_map(static fn($c) => (int)$c['id'], $cands), true));

    /* Zrušenie nedotknutej zásielky uvoľní doklady. */
    $r = Shipments::create($cid, ['warehouse_id' => $whA, 'partner_id' => $partner], $uid);
    $z2 = (int)($r['id'] ?? 0);
    Shipments::addDocument($z2, $vy2, $cid);
    $r = Shipments::cancel($z2, $uid, 'odberateľ odložil odvoz');
    check('nedotknutú zásielku možno zrušiť', $r['ok'], (string)($r['message'] ?? ''));
    $cands = Shipments::candidates($cid, $whA, $partner);
    check('doklad zo zrušenej zásielky je opäť k dispozícii',
        in_array($vy2, array_map(static fn($c) => (int)$c['id'], $cands), true));

    check('otvorené zásielky sa počítajú', Shipments::openCount($cid, $whA) === 0,
        'je ' . Shipments::openCount($cid, $whA));

    /* Vzor adresy bez {t} nemá odkaz z čoho poskladať. */
    check('bez vzoru adresy sa odkaz nevytvorí',
        Shipments::trackingUrl(['tracking_url' => '', 'tracking_no' => 'X']) === '');
    check('bez čísla zásielky sa odkaz nevytvorí',
        Shipments::trackingUrl(['tracking_url' => 'https://a.sk/{t}', 'tracking_no' => '']) === '');

    /* ==================================================================
     * 37. Opravy z revízie 11. 11. 2026
     *
     * Každý test tu zodpovedá jednej chybe, ktorá sa v systéme naozaj
     * stala. Keby sa niektorá vrátila, prejaví sa to tu, nie u zákazníka.
     * ================================================================== */
    group('37. Opravy z revízie');

    /* --- vnorené transakcie ---------------------------------------- */
    DB::begin();
    DB::begin();
    DB::rollback();            // vnútorná vrstva späť
    $vnorene = DB::inTransaction();
    DB::commit();
    check('vnútorný rollback nezruší vonkajšiu transakciu', $vnorene);
    check('po vonkajšom commite už transakcia nebeží', !DB::inTransaction());

    /* --- opakovaný :parameter v dotaze ------------------------------ */
    $dvojity = DB::val(
        'SELECT COUNT(*) FROM products
          WHERE company_id = :c AND (:c IS NULL OR company_id = :c)',
        ['c' => $cid]
    );
    check('ten istý :parameter sa dá v dotaze použiť viackrát', $dvojity !== null);

    /* --- bezplatný príjem priemer zníži, nie zvýši ------------------ */
    $pz = DB::insert('products', ['company_id' => $cid, 'code' => 'ZDARMA-1',
        'name' => 'Tovar na skúšku bezplatného príjmu', 'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $dz1 = $mkDoc('PR', $whA, [['p' => $pz, 'loc' => $locA1, 'q' => 100, 'price' => 10]]);
    Stock::postDocument($dz1, $uid);
    $dz2 = $mkDoc('PR', $whA, [['p' => $pz, 'loc' => $locA1, 'q' => 100, 'price' => 0]]);
    Stock::postDocument($dz2, $uid);
    $avgZ = (float)DB::val('SELECT avg_price FROM stock_items
                             WHERE product_id = :p AND warehouse_id = :w',
                           ['p' => $pz, 'w' => $whA], 0);
    check('bezplatný príjem zníži priemernú cenu', near($avgZ, 5.0),
          'priemer ' . fmt_money($avgZ) . ' (očakávané 5,00)');

    /* --- storno príjemky vezme svoju vrstvu, nie najstaršiu --------- */
    $pv = DB::insert('products', ['company_id' => $cid, 'code' => 'VRSTVY-1',
        'name' => 'Tovar na skúšku symetrie storna', 'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $dv1 = $mkDoc('PR', $whA, [['p' => $pv, 'loc' => $locA1, 'q' => 100, 'price' => 5]]);
    Stock::postDocument($dv1, $uid);
    $dv2 = $mkDoc('PR', $whA, [['p' => $pv, 'loc' => $locA1, 'q' => 100, 'price' => 20]]);
    Stock::postDocument($dv2, $uid);
    Stock::cancelDocument($dv2, $uid, 'skúška');
    $hodn = (float)DB::val(
        'SELECT COALESCE(SUM(quantity * unit_cost),0) FROM stock_layers
          WHERE product_id = :p AND warehouse_id = :w AND is_closed = 0',
        ['p' => $pv, 'w' => $whA], 0
    );
    check('storno príjemky vráti svoju vrstvu, nie najstaršiu', near($hodn, 500.0),
          'hodnota vrstiev ' . fmt_money($hodn) . ' (očakávané 500,00)');

    /* --- rezervácia bez lokácie naozaj drží zásobu ------------------ */
    $pr = DB::insert('products', ['company_id' => $cid, 'code' => 'REZERV-1',
        'name' => 'Tovar na skúšku rezervácie bez lokácie', 'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $dr1 = $mkDoc('PR', $whA, [['p' => $pr, 'loc' => $locA1, 'q' => 50, 'price' => 1]]);
    Stock::postDocument($dr1, $uid);
    $dr2 = $mkDoc('VY', $whA, [['p' => $pr, 'loc' => 0, 'q' => 20, 'price' => 2]]);
    Stock::reserveDocument($dr2);
    $odlozene = (float)DB::val('SELECT COALESCE(SUM(reserved_quantity),0) FROM stock_items
                                 WHERE product_id = :p AND warehouse_id = :w',
                               ['p' => $pr, 'w' => $whA], 0);
    check('riadok bez lokácie zásobu naozaj odloží', near($odlozene, 20.0),
          'odložené ' . fmt_qty($odlozene) . ' (očakávané 20)');

    /* --- a vráti presne toľko, koľko odložil ------------------------ */
    Stock::releaseDocument($dr2);
    $poUvolneni = (float)DB::val('SELECT COALESCE(SUM(reserved_quantity),0) FROM stock_items
                                   WHERE product_id = :p AND warehouse_id = :w',
                                 ['p' => $pr, 'w' => $whA], 0);
    check('uvoľnenie vráti presne odloženú zásobu', near($poUvolneni, 0.0),
          'zostalo ' . fmt_qty($poUvolneni));

    /* --- neúspešná realizácia nesmie zožrať rezerváciu -------------- */
    $dr3 = $mkDoc('VY', $whA, [['p' => $pr, 'loc' => $locA1, 'q' => 10, 'price' => 2]]);
    Stock::reserveDocument($dr3);
    DB::q('UPDATE document_items SET quantity = 999999 WHERE document_id = :d', ['d' => $dr3]);
    $zly = Stock::postDocument($dr3, $uid);
    $stale = (float)DB::val('SELECT COALESCE(SUM(reserved_quantity),0) FROM stock_items
                              WHERE product_id = :p AND warehouse_id = :w',
                            ['p' => $pr, 'w' => $whA], 0);
    check('neúspešná realizácia rezerváciu nestratí',
          !$zly['ok'] && near($stale, 10.0),
          'odložené ' . fmt_qty($stale) . ' (očakávané 10)');

    /* --- uzávierka chráni aj pred stornom --------------------------- */
    $ps = DB::insert('products', ['company_id' => $cid, 'code' => 'UZAVER-1',
        'name' => 'Tovar na skúšku uzávierky', 'unit_id' => $unit, 'vat_rate' => 23, 'is_active' => 1]);
    $ds = $mkDoc('PR', $whA, [['p' => $ps, 'loc' => $locA1, 'q' => 10, 'price' => 1]]);
    Stock::postDocument($ds, $uid);
    $povodny = DB::val('SELECT locked_until FROM companies WHERE id = :c', ['c' => $cid]);
    DB::q('UPDATE companies SET locked_until = :d WHERE id = :c',
          ['d' => date('Y-m-d'), 'c' => $cid]);
    $storno = Stock::cancelDocument($ds, $uid, 'skúška uzávierky');
    DB::q('UPDATE companies SET locked_until = :d WHERE id = :c',
          ['d' => $povodny, 'c' => $cid]);
    check('doklad v uzavretom období sa nedá stornovať', !$storno['ok'],
          (string)($storno['message'] ?? ''));



} catch (Throwable $e) {
    echo "\n!!! VÝNIMKA: " . $e->getMessage() . "\n";
    echo $e->getFile() . ':' . $e->getLine() . "\n";
    $FAIL++;
    $FAILED_NAMES[] = 'Neočakávaná výnimka: ' . $e->getMessage();
} finally {
    /* ================================================================
     * Upratanie – zmaže sa celá testovacia spoločnosť
     * ================================================================ */
    if ($cid > 0) {
        try {
            DB::q('DELETE FROM shipment_documents WHERE shipment_id IN (SELECT id FROM shipments WHERE company_id = :c)', ['c' => $cid]);
            DB::q('DELETE FROM shipments WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM carriers WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM kit_operations WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM product_components WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM document_item_serials WHERE document_id IN (SELECT id FROM documents WHERE company_id = :c)', ['c' => $cid]);
            DB::q('DELETE FROM serial_numbers WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM claim_items WHERE claim_id IN (SELECT id FROM claims WHERE company_id = :c)', ['c' => $cid]);
            DB::q('DELETE FROM claims WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM stock_blocks WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM landed_costs WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM stock_layers WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM stock_movements WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM stock_items WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM document_items WHERE document_id IN
                   (SELECT id FROM documents WHERE company_id = :c)', ['c' => $cid]);
            DB::q('DELETE FROM documents WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM order_items WHERE order_id IN
                   (SELECT id FROM orders WHERE company_id = :c)', ['c' => $cid]);
            DB::q('DELETE FROM orders WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM inventory_items WHERE inventory_id IN
                   (SELECT id FROM inventories WHERE company_id = :c)', ['c' => $cid]);
            DB::q('DELETE FROM inventories WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM locations WHERE warehouse_id IN
                   (SELECT id FROM warehouses WHERE company_id = :c)', ['c' => $cid]);
            DB::q('DELETE FROM document_series WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM supplier_prices WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM product_prices WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM unit_conversions WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM product_barcodes WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM products WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM partners WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM price_levels WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM pick_waves WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM exchange_rates WHERE company_id = :c', ['c' => $cid]);
            DB::q('UPDATE companies SET home_currency_id = NULL WHERE id = :c', ['c' => $cid]);
            DB::q('DELETE FROM currencies WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM warehouses WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM audit_log WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM user_warehouses WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM user_companies WHERE company_id = :c', ['c' => $cid]);
            DB::q('DELETE FROM companies WHERE id = :c', ['c' => $cid]);
            echo "\nTestovacie dáta upratané.\n";
        } catch (Throwable $e) {
            echo "\nPOZOR: upratanie zlyhalo (" . $e->getMessage() . ").\n";
            echo "Zmažte ručne spoločnosť s ID $cid.\n";
        }
    }
}

/* ====================================================================
 * Súhrn
 * ==================================================================== */
echo "\n==========================================================\n";
printf(" VÝSLEDOK: %d prešlo, %d zlyhalo\n", $PASS, $FAIL);
echo "==========================================================\n";
if ($FAIL > 0) {
    echo "\nZlyhané testy:\n";
    foreach ($FAILED_NAMES as $n) {
        echo '  · ' . $n . "\n";
    }
    exit(1);
}
echo "\nSkladová logika sa správa podľa očakávania.\n";
exit(0);
