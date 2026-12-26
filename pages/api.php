<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Malé JSON rozhranie pre obrazovky.
 *
 * Sem patria len drobnosti, ktoré stránka potrebuje bez prekreslenia –
 * vygenerovať kód, uložiť zostavu mriežky, zistiť cenu. Nič, čo mení
 * sklad; tie operácie idú cez bežné formuláre, aby po nich zostala
 * stopa v audite a aby sa dali potvrdiť.
 *
 * Každá akcia, ktorá zapisuje, overuje CSRF token rovnako ako formulár.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/** Odošle odpoveď a skončí. */
$send = static function (array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

/**
 * Prepíše zoznam ľudí, ktorí smú vidieť uloženú zostavu.
 *
 * Zoznam sa vždy postaví nanovo – rozdielové ukladanie by pri súbežnej
 * úprave nechalo v tabuľke niekoho, kto už prístup mať nemá. Mimo režimu
 * „vybraní" sa zoznam len vyprázdni, aby sa pri prepnutí späť neobjavili
 * staré mená.
 *
 * @param string $csv  id používateľov oddelené čiarkou (z formulára)
 */
$setAccess = static function (int $viewId, int $cid, int $shared, string $csv): void {
    DB::q('DELETE FROM saved_view_users WHERE view_id = :v', ['v' => $viewId]);
    if ($shared !== 2 || trim($csv) === '') {
        return;
    }
    $ids = array_values(array_unique(array_filter(
        array_map('intval', explode(',', $csv)),
        static fn($i) => $i > 0
    )));
    if (!$ids) {
        return;
    }
    /* Pustiť sa dá len na toho, kto do tejto spoločnosti patrí – inak by
       sa dalo cez upravenú požiadavku sprístupniť komukoľvek v systéme. */
    $ok = DB::all(
        'SELECT uc.user_id FROM user_companies uc
          WHERE uc.company_id = :c
            AND uc.user_id IN (' . implode(',', $ids) . ')',
        ['c' => $cid]
    );
    foreach ($ok as $r) {
        DB::insert('saved_view_users', [
            'view_id' => $viewId,
            'user_id' => (int)$r['user_id'],
        ]);
    }
};

$act   = get_str('act') ?: post_str('act');
$write = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($write) {
    csrf_verify();
}
$cid = Auth::companyId();

switch ($act) {

    /* ---------------- vygenerovanie EAN-13 ---------------- */
    case 'ean':
        Auth::require('product.edit');
        if (!$write) {
            $send(['error' => 'Kód sa generuje odoslaním formulára.'], 405);
        }
        $code = Barcode::nextEan13($cid);
        Audit::log('PRODUCT', 0, 'EAN_GEN', 'Vygenerovaný EAN ' . $code);
        $send(['ean' => $code]);

    /* ---------------- vygenerovanie SSCC ---------------- */
    case 'sscc':
        Auth::require('pallet.edit');
        if (!$write) {
            $send(['error' => 'Kód sa generuje odoslaním formulára.'], 405);
        }
        $code = Barcode::nextSscc($cid);
        $send(['sscc' => $code, 'human' => Barcode::ssccHuman($code)]);

    /* ---------------- cena karty ----------------
       Doklad si pýta cenu po výbere tovaru a partnera. */
    case 'price':
        Auth::require('product.view');
        $pid = get_int('product') ?: post_int('product');
        if ($pid <= 0) {
            $send(['error' => 'Chýba karta.'], 400);
        }
        $r = Pricing::sale($pid, [
            'partner_id' => get_int('partner') ?: post_int('partner'),
            'quantity'   => (float)(get_str('qty') ?: post_str('qty') ?: '1'),
            'unit_id'    => get_int('unit') ?: post_int('unit'),
        ]);
        $send([
            'price'  => $r['price'],
            'source' => $r['source'],
            'level'  => $r['level']['code'] ?? null,
        ]);

    /* ---------------- nastavenie mriežok ----------------
       Ktoré stĺpce vidieť, podľa čoho triediť, zoskupenie. Chodí
       zhromaždené po dávkach, nie po jednej zmene. */
    case 'gridstate':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $send(['error' => 'Nastavenie sa ukladá metódou POST.'], 405);
        }
        csrf_verify();
        $raw = json_decode(post_str('state'), true);
        if (!is_array($raw)) {
            $send(['error' => 'Nečitateľné nastavenie.'], 400);
        }
        $n = 0;
        foreach ($raw as $k => $v) {
            if (!is_string($k) || $n >= 60) {
                continue;
            }
            /* Kľúč chodí z prehliadača – pustiť doň čokoľvek by znamenalo
               nechať si zaplniť tabuľku nastavení. */
            if (!preg_match('/^[A-Za-z0-9_:.\-]{1,110}$/', $k)) {
                continue;
            }
            Settings::set('grid:' . $k, $v);
            $n++;
        }
        $send(['ok' => true, 'saved' => $n]);

    /* ---------------- pracovný sklad ----------------
       Zoznam do okna v pätičke a jeho prepnutie. Prepnutie musí byť
       POST s tokenom – je to zmena stavu, nie čítanie. */
    /* ---------------- rýchle hľadanie (Ctrl+K) ----------------
       Jedno políčko pre celý systém. Hľadá len v prihlásenej firme
       a len v tom, na čo má používateľ právo; doklady a objednávky len
       na skladoch, ktoré má pridelené. Z každej skupiny najviac 6. */
    case 'search':
        $q = trim(get_str('q'));
        if (mb_strlen($q) < 2) {
            $send(['groups' => []]);
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $pre  = addcslashes($q, '%_\\') . '%';
        $whs  = Auth::warehouseIds();
        $whIn = static function (string $col) use ($whs): string {
            if ($whs === null) {
                return '';
            }
            return $whs ? " AND $col IN (" . implode(',', array_map('intval', $whs)) . ')' : ' AND 1 = 0';
        };
        $groups = [];
        $add = static function (string $title, string $icon, array $items) use (&$groups): void {
            if ($items) {
                $groups[] = ['title' => $title, 'icon' => $icon, 'items' => $items];
            }
        };

        if (Auth::can('product.view')) {
            $rows = DB::all(
                "SELECT id, code, name, ean FROM products
                  WHERE company_id = :c AND (code LIKE :l OR name LIKE :l2 OR ean LIKE :p)
                  ORDER BY (code = :q) DESC, (code LIKE :p2) DESC, is_active DESC, code LIMIT 6",
                ['c' => $cid, 'l' => $like, 'l2' => $like, 'p' => $pre, 'q' => $q, 'p2' => $pre]);
            $add('Tovar', 'box', array_map(static fn($r) => [
                'label' => $r['code'] . ' – ' . $r['name'],
                'sub'   => $r['ean'] !== null && $r['ean'] !== '' ? 'EAN ' . $r['ean'] : '',
                'url'   => url('product_card', ['id' => (int)$r['id']]),
            ], $rows));
        }

        $types = array_values(array_filter(array_keys(doc_types()), static fn($t) => Auth::canDoc($t, 'view')));
        if ($types) {
            $in = implode(',', array_map(static fn($t) => "'" . preg_replace('/[^A-Z]/', '', (string)$t) . "'", $types));
            $rows = DB::all(
                "SELECT d.id, d.doc_type, d.number, d.doc_date, d.status, p.name AS partner
                   FROM documents d LEFT JOIN partners p ON p.id = d.partner_id
                  WHERE d.company_id = :c AND d.doc_type IN ($in)
                    AND (d.number LIKE :l OR d.external_number LIKE :l2 OR d.reference LIKE :l3)" . $whIn('d.warehouse_id') . "
                  ORDER BY (d.number = :q) DESC, d.doc_date DESC, d.id DESC LIMIT 6",
                ['c' => $cid, 'l' => $like, 'l2' => $like, 'l3' => $like, 'q' => $q]);
            $dt = doc_types();
            $add('Doklady', 'file-lines', array_map(static fn($r) => [
                'label' => ($dt[$r['doc_type']]['name'] ?? $r['doc_type']) . ' ' . $r['number'],
                'sub'   => fmt_date((string)$r['doc_date']) . ($r['partner'] ? ' · ' . $r['partner'] : '')
                         . ' · ' . status_name((string)$r['status']),
                'url'   => url('document_view', ['id' => (int)$r['id']]),
            ], $rows));
        }

        foreach ([['PURCHASE', 'order.view', 'Objednávky u dodávateľov', 'order_view', 'cart-shopping'],
                  ['SALES', 'sales.view', 'Objednávky odberateľov', 'sales_view', 'cart-arrow-down']] as [$ot, $perm, $title, $view, $ico]) {
            if (!Auth::can($perm)) {
                continue;
            }
            $rows = DB::all(
                "SELECT o.id, o.number, o.order_date, o.status, p.name AS partner
                   FROM orders o LEFT JOIN partners p ON p.id = o.partner_id
                  WHERE o.company_id = :c AND o.order_type = :t
                    AND (o.number LIKE :l OR o.reference LIKE :l2)" . $whIn('o.warehouse_id') . "
                  ORDER BY (o.number = :q) DESC, o.order_date DESC, o.id DESC LIMIT 6",
                ['c' => $cid, 't' => $ot, 'l' => $like, 'l2' => $like, 'q' => $q]);
            $add($title, $ico, array_map(static fn($r) => [
                'label' => (string)$r['number'],
                'sub'   => fmt_date((string)$r['order_date']) . ($r['partner'] ? ' · ' . $r['partner'] : '')
                         . ' · ' . status_name((string)$r['status']),
                'url'   => url($view, ['id' => (int)$r['id']]),
            ], $rows));
        }

        if (Auth::can('partner.view')) {
            $rows = DB::all(
                "SELECT id, code, name, ico, city FROM partners
                  WHERE company_id = :c AND (name LIKE :l OR code LIKE :l2 OR ico LIKE :p)
                  ORDER BY is_active DESC, (name LIKE :p2) DESC, name LIMIT 6",
                ['c' => $cid, 'l' => $like, 'l2' => $like, 'p' => $pre, 'p2' => $pre]);
            $add('Partneri', 'handshake', array_map(static fn($r) => [
                'label' => (string)$r['name'],
                'sub'   => trim(($r['ico'] ? 'IČO ' . $r['ico'] : '') . ($r['city'] ? ' · ' . $r['city'] : ''), ' ·'),
                'url'   => url('partners', ['a' => 'edit', 'id' => (int)$r['id']]),
            ], $rows));
        }

        $wh = Context::warehouseId();
        if ($wh && Auth::can('stock.view') && Auth::canWarehouse($wh)) {
            $rows = DB::all(
                "SELECT l.code, l.name FROM locations l
                  WHERE l.warehouse_id = :w AND l.code LIKE :p AND l.is_active = 1
                  ORDER BY l.code LIMIT 6",
                ['w' => $wh, 'p' => $pre]);
            $add('Lokácie v pracovnom sklade', 'location-dot', array_map(static fn($r) => [
                'label' => (string)$r['code'],
                'sub'   => (string)($r['name'] ?? '') !== '' ? (string)$r['name'] . ' · zásoba na lokácii' : 'zásoba na lokácii',
                'url'   => url('stock', ['q' => (string)$r['code']]),
            ], $rows));
        }

        if (Auth::can('inventory.view')) {
            $rows = DB::all(
                "SELECT id, number, name, status FROM inventories
                  WHERE company_id = :c AND (number LIKE :l OR name LIKE :l2)" . $whIn('warehouse_id') . "
                  ORDER BY id DESC LIMIT 6",
                ['c' => $cid, 'l' => $like, 'l2' => $like]);
            $add('Inventúry', 'clipboard-check', array_map(static fn($r) => [
                'label' => $r['number'] . ' – ' . $r['name'],
                'sub'   => status_name((string)$r['status']),
                'url'   => url('inventory_form', ['id' => (int)$r['id']]),
            ], $rows));
        }

        if (Auth::can('shipment.view')) {
            $rows = DB::all(
                "SELECT s.id, s.number, s.tracking_no, s.status, p.name AS partner
                   FROM shipments s LEFT JOIN partners p ON p.id = s.partner_id
                  WHERE s.company_id = :c AND (s.number LIKE :l OR s.tracking_no LIKE :l2)" . $whIn('s.warehouse_id') . "
                  ORDER BY s.id DESC LIMIT 6",
                ['c' => $cid, 'l' => $like, 'l2' => $like]);
            $add('Zásielky', 'truck-fast', array_map(static fn($r) => [
                'label' => (string)$r['number'],
                'sub'   => trim(($r['partner'] ?? '') . ($r['tracking_no'] ? ' · ' . $r['tracking_no'] : ''), ' ·'),
                'url'   => url('shipment_view', ['id' => (int)$r['id']]),
            ], $rows));
        }

        if (Auth::can('claim.view')) {
            $rows = DB::all(
                "SELECT c.id, c.number, c.status, p.name AS partner
                   FROM claims c LEFT JOIN partners p ON p.id = c.partner_id
                  WHERE c.company_id = :c AND (c.number LIKE :l OR c.ext_number LIKE :l2)" . $whIn('c.warehouse_id') . "
                  ORDER BY c.id DESC LIMIT 6",
                ['c' => $cid, 'l' => $like, 'l2' => $like]);
            $add('Reklamácie', 'triangle-exclamation', array_map(static fn($r) => [
                'label' => (string)$r['number'],
                'sub'   => trim(($r['partner'] ?? '') . ' · ' . status_name((string)$r['status']), ' ·'),
                'url'   => url('claim_view', ['id' => (int)$r['id']]),
            ], $rows));
        }

        $send(['groups' => $groups]);

    case 'warehouses':
        $send([
            'current'    => Context::warehouseId(),
            'warehouses' => array_map(static fn($w) => [
                'id'        => (int)$w['id'],
                'code'      => (string)$w['code'],
                'name'      => (string)$w['name'],
                'city'      => (string)($w['city'] ?? ''),
                'loc_count' => (int)$w['loc_count'],
                'qty'       => (float)$w['qty'],
            ], Context::available()),
        ]);

    case 'setwarehouse':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $send(['error' => 'Prepnutie skladu sa posiela metódou POST.'], 405);
        }
        csrf_verify();
        $whNew = post_int('warehouse');
        if (!Context::setWarehouse($whNew)) {
            $send(['error' => 'Na tento sklad nemáte prístup.'], 403);
        }
        $send(['ok' => true, 'warehouse' => Context::warehouseId(),
               'label' => Context::label()]);

    /* ---------------- merné jednotky karty ----------------
       Doklad sa po výbere tovaru pýta, v čom sa dá vydávať:
       v kusoch, v balení, na palety… aj s prepočtom na základnú MJ. */
    /* ---------------- znamenie „stránka je otvorená" (drží miesto v licencii) ---------------- */
    case 'ping':
        Sessions::beat(get_str('s'));
        $send(['ok' => true]);

    /* ---------------- zmenili sa prihlásenia? (Skenery, Kto je prihlásený) ---------------- */
    case 'seats':
        $send(['ok' => true, 'sig' => Sessions::signature()]);

    /* ---------------- hľadanie lokácie (výbery pri veľkých skladoch) ---------------- */
    case 'locsearch':
        $lwh = get_int('wh');
        if ($lwh <= 0 || !Auth::canWarehouse($lwh)
            || !(int)DB::val('SELECT COUNT(*) FROM warehouses WHERE id = :w AND company_id = :c',
                             ['w' => $lwh, 'c' => Auth::companyId()], 0)) {
            $send(['items' => []]);
        }
        $lq = mb_substr(get_str('q'), 0, 40);
        $lrows = DB::all(
            "SELECT id, code, name FROM locations
              WHERE warehouse_id = :w AND is_active = 1 AND (code LIKE :l OR name LIKE :l2)
              ORDER BY (code = :ex) DESC, code LIMIT 30",
            ['w' => $lwh, 'l' => addcslashes($lq, '%_\\') . '%', 'l2' => '%' . addcslashes($lq, '%_\\') . '%', 'ex' => $lq]
        );
        $send(['items' => array_map(static fn($r) => ['id' => (int)$r['id'], 'code' => (string)$r['code'],
                                                       'name' => (string)$r['name']], $lrows)]);

    case 'units':
        Auth::require('product.view');
        $pid = get_int('product') ?: post_int('product');
        if ($pid <= 0) {
            $send(['error' => 'Chýba karta.'], 400);
        }
        $purpose = get_str('purpose') ?: post_str('purpose');
        $def     = Units::defaultFor($pid, $purpose !== '' ? $purpose : 'SALE');
        $out     = [];
        foreach (Units::options($pid) as $uid => $label) {
            $out[] = [
                'id'      => (int)$uid,
                'label'   => (string)$label,
                'factor'  => Units::factor($pid, (int)$uid),
                'default' => (int)$uid === (int)$def,
            ];
        }
        $send(['units' => $out]);

    /* ---------------- uložené zostavy mriežky ---------------- */
    case 'views':
        $page = get_str('page') ?: post_str('page');
        $grid = get_int('grid') ?: post_int('grid');
        if ($page === '') {
            $send(['error' => 'Chýba obrazovka.'], 400);
        }

        if (!$write) {
            /* Prístup: vlastná zostava, zostava pre celú firmu, alebo
               zostava, do ktorej ma vlastník menovite pustil. */
            $rows = DB::all(
                'SELECT v.id, v.name, v.config, v.is_shared, v.is_default, v.owner_id,
                        u.full_name AS owner_name
                   FROM saved_views v
                   LEFT JOIN users u ON u.id = v.owner_id
                  WHERE v.company_id = :c AND v.page = :p AND v.grid_index = :g
                    AND (v.owner_id = :u OR v.is_shared = 1
                         OR (v.is_shared = 2 AND EXISTS (
                               SELECT 1 FROM saved_view_users a
                                WHERE a.view_id = v.id AND a.user_id = :u2)))
                  ORDER BY v.is_default DESC, v.name',
                ['c' => $cid, 'p' => $page, 'g' => $grid,
                 'u' => Auth::id(), 'u2' => Auth::id()]
            );

            /* Komu je ktorá moja zostava sprístupnená – aby sa to dalo
               v ponuke upraviť bez druhého dotazu na každú zostavu. */
            $mine = array_values(array_map(
                static fn($r) => (int)$r['id'],
                array_filter($rows, static fn($r) => (int)$r['owner_id'] === Auth::id())
            ));
            $acc = [];
            if ($mine) {
                foreach (DB::all(
                    'SELECT view_id, user_id FROM saved_view_users
                      WHERE view_id IN (' . implode(',', array_map('intval', $mine)) . ')'
                ) as $a) {
                    $acc[(int)$a['view_id']][] = (int)$a['user_id'];
                }
            }

            /* Zoznam kolegov pre okno „komu sprístupniť". Len tí, ktorí
               do tejto spoločnosti patria a nie sú vypnutí. */
            $people = DB::all(
                'SELECT u.id, u.full_name, u.username
                   FROM users u
                   JOIN user_companies uc ON uc.user_id = u.id AND uc.company_id = :c
                  WHERE u.is_active = 1 AND u.id <> :me
                  ORDER BY u.full_name',
                ['c' => $cid, 'me' => Auth::id()]
            );

            $send([
                'views' => array_map(static fn($r) => [
                    'id'      => (int)$r['id'],
                    'name'    => (string)$r['name'],
                    'config'  => json_decode((string)$r['config'], true) ?: [],
                    'shared'  => (int)$r['is_shared'],
                    'default' => (int)$r['is_default'] === 1,
                    'mine'    => (int)$r['owner_id'] === Auth::id(),
                    'owner'   => (string)($r['owner_name'] ?? ''),
                    'users'   => $acc[(int)$r['id']] ?? [],
                ], $rows),
                'people' => array_map(static fn($p) => [
                    'id'   => (int)$p['id'],
                    'name' => (string)($p['full_name'] ?: $p['username']),
                ], $people),
            ]);
        }

        $sub = post_str('op');

        if ($sub === 'save') {
            $name = trim(post_str('name'));
            if ($name === '') {
                $send(['error' => 'Zadajte názov zostavy.'], 400);
            }
            $cfg = post_str('config');
            if (json_decode($cfg, true) === null) {
                $send(['error' => 'Nastavenie zostavy sa nepodarilo prečítať.'], 400);
            }
            $id = DB::val(
                'SELECT id FROM saved_views
                  WHERE company_id = :c AND page = :p AND grid_index = :g
                    AND name = :n AND owner_id = :u',
                ['c' => $cid, 'p' => $page, 'g' => $grid, 'n' => $name, 'u' => Auth::id()]
            );
            /* 0 len ja, 1 všetci, 2 vybraní – iné číslo neprijímame, aby
               sa do stĺpca nedostala hodnota, ktorú čítanie nepozná. */
            $shared = post_int('shared');
            if (!in_array($shared, [0, 1, 2], true)) {
                $shared = 0;
            }
            $data = [
                'config'     => $cfg,
                'is_shared'  => $shared,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($id) {
                DB::update('saved_views', $data, 'id = :i AND owner_id = :u',
                           ['i' => (int)$id, 'u' => Auth::id()]);
            } else {
                $id = DB::insert('saved_views', $data + [
                    'company_id' => $cid,
                    'page'       => $page,
                    'grid_index' => $grid,
                    'name'       => $name,
                    'is_default' => 0,
                    'owner_id'   => Auth::id(),
                ]);
            }
            $setAccess((int)$id, $cid, $shared, post_str('users'));
            $send(['ok' => true, 'id' => (int)$id]);
        }

        /* Zmena prístupu bez prepisovania nastavenia mriežky – na to je
           v ponuke samostatná voľba „Komu sprístupniť". */
        if ($sub === 'access') {
            $vid    = post_int('id');
            $shared = post_int('shared');
            if (!in_array($shared, [0, 1, 2], true)) {
                $send(['error' => 'Neznámy spôsob sprístupnenia.'], 400);
            }
            $own = (int)DB::val(
                'SELECT COUNT(*) FROM saved_views
                  WHERE id = :i AND company_id = :c AND owner_id = :u',
                ['i' => $vid, 'c' => $cid, 'u' => Auth::id()], 0
            );
            if ($own === 0) {
                $send(['error' => 'Prístup mení len ten, kto zostavu vytvoril.'], 403);
            }
            DB::update('saved_views', ['is_shared' => $shared],
                       'id = :i AND owner_id = :u', ['i' => $vid, 'u' => Auth::id()]);
            $setAccess($vid, $cid, $shared, post_str('users'));
            $send(['ok' => true]);
        }

        if ($sub === 'delete') {
            /* zmazať smie len vlastník – zdieľanú zostavu kolegovi nezmažeme */
            DB::q('DELETE FROM saved_views WHERE id = :i AND company_id = :c AND owner_id = :u',
                  ['i' => post_int('id'), 'c' => $cid, 'u' => Auth::id()]);
            $send(['ok' => true]);
        }

        if ($sub === 'default') {
            DB::q('UPDATE saved_views SET is_default = 0
                    WHERE company_id = :c AND page = :p AND grid_index = :g AND owner_id = :u',
                  ['c' => $cid, 'p' => $page, 'g' => $grid, 'u' => Auth::id()]);
            DB::q('UPDATE saved_views SET is_default = 1
                    WHERE id = :i AND company_id = :c AND owner_id = :u',
                  ['i' => post_int('id'), 'c' => $cid, 'u' => Auth::id()]);
            $send(['ok' => true]);
        }

        $send(['error' => 'Neznáma operácia so zostavou.'], 400);

    default:
        $send(['error' => 'Neznáma akcia.'], 404);
}
