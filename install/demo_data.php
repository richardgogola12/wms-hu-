<?php
/**
 * DEMO DÁTA – vygeneruje testovaciu spoločnosť s tisíckami položiek.
 *
 * Spustenie z príkazového riadka:
 *     php install/demo_data.php
 *
 * Vytvorí:
 *   - spoločnosť DEMO + používateľa admin / admin123
 *   - 2 sklady, lokácie, 12 partnerov
 *   - 3000 skladových kariet
 *   - príjemky a výdajky vrátane realizácie na sklad
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Tento skript spúšťajte z príkazového riadka: php install/demo_data.php');
}

require __DIR__ . '/../src/bootstrap.php';

$PRODUCTS = 3000;   // počet skladových kariet
$DOCS     = 60;     // počet dokladov

echo "=== Generovanie demo dát ===\n";

/* ---------------- spoločnosť + admin ---------------- */
$existing = DB::val("SELECT id FROM companies WHERE code = 'DEMO'");
if ($existing) {
    echo "Spoločnosť DEMO už existuje (id={$existing}). Najprv ju zmažte.\n";
    exit(1);
}

DB::begin();
$companyId = Auth::createCompany([
    'code' => 'DEMO', 'name' => 'Demo Sklady s.r.o.', 'ico' => '12345678',
    'dic'  => '2023456789', 'city' => 'Nové Zámky',
]);

$userId = DB::insert('users', [
    'username'      => 'admin',
    'email'         => 'admin@demo.local',
    'password_hash' => password_hash('admin123', PASSWORD_DEFAULT),
    'full_name'     => 'Demo Administrátor',
    'is_active'     => 1,
    'is_superadmin' => 0,
]);
$adminRole = (int)DB::val("SELECT id FROM roles WHERE code = 'ADMIN' AND company_id IS NULL");
DB::insert('user_companies', ['user_id' => $userId, 'company_id' => $companyId,
                              'role_id' => $adminRole, 'is_default' => 1]);
DB::commit();
echo "Spoločnosť DEMO vytvorená (id={$companyId}), používateľ admin / admin123\n";

$wh1 = (int)DB::val('SELECT id FROM warehouses WHERE company_id = :c ORDER BY id LIMIT 1', ['c' => $companyId]);
$wh2 = DB::insert('warehouses', ['company_id' => $companyId, 'code' => 'SKL02',
                                 'name' => 'Expedičný sklad', 'city' => 'Nitra', 'is_default' => 0, 'is_active' => 1]);
foreach (['B-01-01', 'B-01-02', 'B-02-01'] as $lc) {
    DB::insert('locations', ['warehouse_id' => $wh2, 'code' => $lc, 'name' => 'Regál B', 'zone' => 'B', 'is_active' => 1]);
}
$locations = array_column(DB::all(
    'SELECT l.id FROM locations l WHERE l.warehouse_id = :w', ['w' => $wh1]), 'id');

/* ---------------- partneri ---------------- */
$names = ['Alfa Trade', 'Beta Logistic', 'Cortex SK', 'Delta Metal', 'Elektro Plus', 'Fixum',
          'Gamma Nábytok', 'Helios Parts', 'Inox Group', 'Jantár', 'Kovex', 'Lumen'];
$partnerIds = [];
foreach ($names as $i => $n) {
    $partnerIds[] = DB::insert('partners', [
        'company_id'   => $companyId,
        'code'         => 'P' . str_pad((string)($i + 1), 3, '0', STR_PAD_LEFT),
        'name'         => $n . ' s.r.o.',
        'partner_type' => $i % 3 === 0 ? 'SUPPLIER' : ($i % 3 === 1 ? 'CUSTOMER' : 'BOTH'),
        'ico'          => (string)(10000000 + $i * 1111),
        'city'         => ['Bratislava', 'Nitra', 'Košice', 'Žilina'][$i % 4],
        'is_active'    => 1,
    ]);
}
echo 'Partnerov: ' . count($partnerIds) . "\n";

/* ---------------- tovar ---------------- */
$units = array_column(DB::all('SELECT id FROM units WHERE is_active = 1'), 'id');
$cats  = array_column(DB::all('SELECT id FROM product_categories WHERE company_id = :c', ['c' => $companyId]), 'id');
$groups = ['Skrutka', 'Matica', 'Podložka', 'Ložisko', 'Hriadeľ', 'Reťaz', 'Remeň', 'Tesnenie',
           'Ventil', 'Prevodovka', 'Motor', 'Kábel', 'Konektor', 'Relé', 'Snímač'];
$sizes  = ['M4', 'M5', 'M6', 'M8', 'M10', 'M12', '20mm', '30mm', '50mm', '100mm'];
$mats   = ['pozink', 'nerez', 'oceľ', 'plast', 'mosadz'];

DB::begin();
$productIds = [];
for ($i = 1; $i <= $PRODUCTS; $i++) {
    $productIds[] = DB::insert('products', [
        'company_id'     => $companyId,
        'code'           => 'TOV' . str_pad((string)$i, 6, '0', STR_PAD_LEFT),
        'ean'            => (string)(8590000000000 + $i),
        'name'           => $groups[$i % count($groups)] . ' ' . $sizes[$i % count($sizes)] . ' ' . $mats[$i % count($mats)],
        'category_id'    => $cats[$i % count($cats)],
        'unit_id'        => $units[$i % 3],
        'vat_rate'       => 23,
        'purchase_price' => round(0.5 + ($i % 400) * 0.37, 4),
        'sale_price'     => round((0.5 + ($i % 400) * 0.37) * 1.35, 4),
        'min_stock'      => $i % 7 === 0 ? 25 : 0,
        'max_stock'      => $i % 7 === 0 ? 300 : 0,
        'weight_kg'      => round(0.01 + ($i % 50) * 0.11, 3),
        'is_active'      => 1,
    ]);
    if ($i % 500 === 0) {
        DB::commit();
        DB::begin();
        echo "  ... kariet: $i\n";
    }
}
DB::commit();
echo 'Skladových kariet: ' . count($productIds) . "\n";

/* ---------------- doklady ---------------- */
$created = 0;
for ($d = 1; $d <= $DOCS; $d++) {
    $type   = $d <= $DOCS * 0.55 ? 'PR' : ($d <= $DOCS * 0.9 ? 'VY' : 'PP');
    $date   = date('Y-m-d', strtotime('-' . random_int(0, 170) . ' days'));
    $series = Numbering::defaultSeriesId($companyId, $type);

    DB::begin();
    $number = Numbering::nextDocumentNumber($companyId, $series);
    $docId  = DB::insert('documents', [
        'company_id'          => $companyId,
        'doc_type'            => $type,
        'series_id'           => $series,
        'number'              => $number,
        'doc_date'            => $date,
        'warehouse_id'        => $wh1,
        'target_warehouse_id' => $type === 'PP' ? $wh2 : null,
        'partner_id'          => $type === 'PP' ? null : $partnerIds[array_rand($partnerIds)],
        'status'              => 'DRAFT',
        'external_number'     => 'EXT-' . random_int(1000, 9999),
        'created_by'          => $userId,
    ]);

    $lines = random_int(3, 12);
    for ($l = 1; $l <= $lines; $l++) {
        $pid  = $productIds[array_rand($productIds)];
        $prod = DB::one('SELECT unit_id, purchase_price, sale_price, vat_rate FROM products WHERE id = :i', ['i' => $pid]);
        $qty  = $type === 'PR' ? random_int(20, 300) : random_int(1, 15);
        $pr   = $type === 'VY' ? (float)$prod['sale_price'] : (float)$prod['purchase_price'];
        DB::insert('document_items', [
            'document_id' => $docId,
            'line_no'     => $l,
            'product_id'  => $pid,
            'location_id' => $locations ? $locations[array_rand($locations)] : 0,
            'quantity'    => $qty,
            'unit_id'     => (int)$prod['unit_id'],
            'unit_price'  => $pr,
            'vat_rate'    => (float)$prod['vat_rate'],
            'line_total'  => round($qty * $pr, 2),
        ]);
    }
    Stock::recalcDocument($docId);
    DB::commit();

    // realizácia (výdaje môžu zlyhať pre nedostatok zásoby – to je v poriadku)
    if ($d % 8 !== 0) {
        $res = Stock::postDocument($docId, $userId);
        if ($res['ok']) {
            $created++;
        }
    }
}
echo "Dokladov vytvorených: {$DOCS}, z toho realizovaných: {$created}\n";

$val = DB::val('SELECT COALESCE(SUM(quantity * avg_price),0) FROM stock_items WHERE company_id = :c', ['c' => $companyId]);
echo 'Hodnota zásob: ' . number_format((float)$val, 2, ',', ' ') . " EUR\n";
echo "=== Hotovo. Prihláste sa ako admin / admin123 ===\n";
