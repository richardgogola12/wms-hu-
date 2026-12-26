<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

/* práva, deaktivácia účtu a licencia sa overia pri každej požiadavke */
Auth::refreshPermissions();
if (!Auth::check() || License::blocked() || !Auth::can('product.view')) {
    http_response_code(403);
    echo json_encode(['error' => 'Nemáte oprávnenie.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$q   = get_str('q');
$wh  = get_int('wh');
$cid = Auth::companyId();

/* Sklad z adresy sa musí overiť – inak by napovedanie prezradilo stavy
   skladu, na ktorý používateľ nemá právo. */
if ($wh > 0 && !own_warehouse($wh)) {
    $wh = 0;
}

if (mb_strlen($q) < 2) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$like = '%' . addcslashes($q, '%_\\') . '%';   /* % a _ z hľadania sú obyčajné znaky */
$rows = DB::all(
    'SELECT p.id, p.code, p.name, p.purchase_price, p.sale_price, u.code AS unit_code,
            COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                      WHERE si.product_id = p.id AND si.company_id = p.company_id
                        AND (:wh = 0 OR si.warehouse_id = :wh2)),0) AS on_hand
     FROM products p
     JOIN units u ON u.id = p.unit_id
     WHERE p.company_id = :cid AND p.is_active = 1
       AND (p.code LIKE :l1 OR p.name LIKE :l2 OR p.ean LIKE :l3)
     ORDER BY (p.code = :exact) DESC, p.code
     LIMIT 20',
    ['cid' => $cid, 'l1' => $like, 'l2' => $like, 'l3' => $like, 'exact' => $q, 'wh' => $wh, 'wh2' => $wh]
);

$items = [];
foreach ($rows as $r) {
    $items[] = [
        'id'    => (int)$r['id'],
        'code'  => $r['code'],
        'name'  => $r['name'],
        'unit'  => $r['unit_code'],
        /* Nákupná cena ide von len tomu, kto na ňu má právo. Celý
           zvyšok systému ju skrýva cez can_cost(); tu chodila otvorene,
           takže si ju obsluha prečítala z napovedacieho okienka. */
        'price' => can_cost() ? number_format((float)$r['purchase_price'], 4, '.', '') : null,
        'sale'  => number_format((float)$r['sale_price'], 4, '.', ''),
        'stock' => fmt_qty($r['on_hand']),
    ];
}
echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE);
