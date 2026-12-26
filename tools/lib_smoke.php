<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   /* len z príkazového riadka */
/**
 * Spoločné časti dymových testov (tools/smoke_app.php, tools/smoke_scan.php).
 *
 * Náhradná databáza vracia vymyslené, ale správne tvarované riadky, takže
 * sa dá celá aplikácia vykresliť bez MySQL. O správnosti SQL to nehovorí
 * nič – to overí až `php tools/selftest.php` nad skutočnou databázou.
 */

/** Vykreslí jednu obrazovku kancelárskej časti v samostatnom procese */
function smoke_run_app(string $tmp, string $page, array $get, bool $dump = false): bool
{
    $label = $page . ($get ? '?' . http_build_query($get) : '');
    $runner = $tmp . '/_app_one.php';
    file_put_contents($runner, smoke_app_runner());

    $cmd = escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 '
         . escapeshellarg($runner) . ' '
         . escapeshellarg($page) . ' ' . escapeshellarg((string)json_encode($get)) . ' '
         . escapeshellarg($tmp) . ' ' . escapeshellarg($dump ? '1' : '0') . ' 2>&1';
    $out = (string)shell_exec($cmd);

    if (preg_match('/(Fatal error|Parse error|Warning:|Uncaught|SMOKE-FATAL|Undefined (variable|array key|method|function))/i', $out)) {
        echo "   CHYBA $label\n";
        /* Riadky vlastného hlásenia idú prvé – v HTML chybovej stránky sú
           slová ako „error.log", ktoré by inak to podstatné vytlačili. */
        $lines = array_map('trim', explode("\n", $out));
        $own = array_values(array_filter($lines,
            static fn($l) => str_starts_with($l, 'SMOKE-')));
        $php = array_values(array_filter($lines, static fn($l) =>
            $l !== '' && !str_starts_with($l, 'SMOKE-') && !str_starts_with($l, '<')
            && preg_match('/(Fatal error|Parse error|Warning:|Uncaught|Undefined )/i', $l)));

        $seen = [];
        foreach (array_merge($own, $php) as $l) {
            if (isset($seen[$l])) {
                continue;
            }
            $seen[$l] = true;
            echo '          ' . mb_strimwidth($l, 0, 300, '…') . "\n";
            if (count($seen) >= 6) {
                break;
            }
        }
        return false;
    }
    preg_match('/LEN:(\d+)/', $out, $m);
    if (preg_match('/XSSESC:(\d+)/', $out, $xe)) { $label .= ' [xss-escaped ' . $xe[1] . ']'; }
    echo '   OK    ' . str_pad($label, 34) . ' '
       . str_pad((string)($m[1] ?? '?'), 7, ' ', STR_PAD_LEFT) . " B\n";
    return true;
}

function smoke_app_runner(): string
{
    return <<<'RUN'
<?php
/* vykreslí jednu obrazovku kancelárskej časti */
$_GET  = json_decode($argv[2], true) + ['p' => $argv[1]];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME']    = '/index.php';
$_SERVER['HTTP_HOST']      = 'localhost';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
session_id('app' . getmypid());
chdir($argv[3] . '/public');
ob_start();
require_once $argv[3] . '/src/bootstrap.php';
$_SESSION['uid'] = 1;
$_SESSION['company_id'] = 1;
$_SESSION['company_name'] = 'Vzorová firma s.r.o.';
$_SESSION['full_name'] = 'Richard Gogola';
$_SESSION['username'] = 'rgogola';
/* kontrolu migrácií test preskakuje – overuje sa vykreslenie, nie schéma */
$_SESSION['schema_ok'] = true;
/* stránka môže skončiť cez exit, preto sa výstup zbiera pri ukončení */
register_shutdown_function(function () use ($argv) {
    $html = (string)ob_get_clean();
    /* Stránka „Chyba aplikácie" vzniká zo zachytenej výnimky, takže v
       výstupe nie je ani Fatal error, ani Warning – test by ju inak
       považoval za úspech. Preto sa hlási zvlášť, aj s kódom odpovede. */
    $code = http_response_code();
    /* Obrazovka, ktorá vložila hlavičku a zabudla na pätičku, sa
       vykreslí bez stavového riadka a bez </body>. Nič to nenahlási,
       len to v prehliadači vyzerá useknuté – preto sa to hľadá tu. */
    if (str_contains($html, 'hx-topbar') && !str_contains($html, 'hxWarehouseModal')) {
        echo "SMOKE-FATAL: obrazovka skončila bez pätičky (chýba views/footer.php)\n";
    }
    if ((is_int($code) && $code >= 400)
        || str_contains($html, 'Chyba aplikácie')
        || str_contains($html, 'Databázu treba aktualizovať')) {
        echo "SMOKE-FATAL: stránka skončila chybovou obrazovkou (HTTP $code)\n";
        if (preg_match('/<pre[^>]*>(.*?)<\/pre>/s', $html, $m)) {
            echo 'SMOKE-DETAIL: '
               . trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1])))) . "\n";
        }
    }
    if (($argv[4] ?? '0') === '1') {
        $name = preg_replace('/[^a-z0-9]+/i', '_',
            $argv[1] . '_' . http_build_query(json_decode($argv[2], true)));
        file_put_contents($argv[3] . '/public/_dump_' . $name . '.html', $html);
    }
    if (getenv('WMS_SMOKE_XSS') === '1' && preg_match_all('/.{0,60}<svg\/onload=xss>(\w+)/s', $html, $xm)) {
        foreach (array_unique($xm[0]) as $x) {
            echo 'SMOKE-FATAL: XSS – text sa vypísal bez escapovania: ' . preg_replace('/\s+/', ' ', $x) . "\n";
        }
    }
    if (getenv('WMS_SMOKE_XSS') === '1') { echo 'XSSESC:' . substr_count($html, '&lt;svg/onload=xss&gt;') . "\n"; }
    echo 'LEN:' . strlen($html) . "\n";
});
require $argv[3] . '/public/index.php';
RUN;
}

/** Kópia projektu bez priečinkov, ktoré test nepotrebuje */
function smoke_copy(string $src, string $dst, array $skip = []): void
{
    @mkdir($dst, 0777, true);
    foreach (scandir($src) ?: [] as $f) {
        if ($f === '.' || $f === '..' || in_array($f, $skip, true)) {
            continue;
        }
        $a = $src . '/' . $f;
        $b = $dst . '/' . $f;
        if (is_dir($a)) {
            smoke_copy($a, $b, $skip);
        } else {
            copy($a, $b);
        }
    }
}

function smoke_rm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        is_dir($p) ? smoke_rm($p) : @unlink($p);
    }
    @rmdir($dir);
}

/** Náhradná trieda DB – nikdy sa nedostane do prevádzky */
/**
 * Stĺpce tabuliek zo `tools/sql/schema.sql`.
 *
 * Náhradná databáza ich potrebuje, aby vedela rozbaliť `SELECT t.*` na
 * skutočné stĺpce tabuľky. Bez toho by v prísnom režime každý taký dotaz
 * vrátil všetko a kontrola by sa minula účinku – a práve `t.*` je
 * najčastejší tvar dotazu v aplikácii.
 */
function smoke_schema_columns(): array
{
    $sql = (string)@file_get_contents(__DIR__ . '/sql/schema.sql');
    $out = [];
    if (preg_match_all('/CREATE TABLE `(\w+)`\s*\((.*?)\n\)\s*ENGINE/s', $sql, $m, PREG_SET_ORDER)) {
        foreach ($m as $t) {
            $cols = [];
            foreach (explode("\n", $t[2]) as $line) {
                if (preg_match('/^\s*`(\w+)`\s+\S/', $line, $cm)) {
                    $cols[] = $cm[1];
                }
            }
            if ($cols) {
                $out[$t[1]] = $cols;
            }
        }
    }
    return $out;
}

function smoke_db_stub(): string
{
    $schema = var_export(smoke_schema_columns(), true);
    return str_replace('/*SCHEMA_COLS*/[]', $schema, <<<'STUB'
<?php
declare(strict_types=1);
/** NÁHRADA DB len pre dymové testy. */
final class DB
{
    public static function init(array $cfg): void {}
    public static function pdo(): ?PDO { return null; }
    public static function q(string $sql, array $p = []): mixed
    {
        self::sqlSanity($sql);
        self::paramCheck($sql, $p);
        /* ako PDOStatement – kód smie volať rowCount(), fetch() … */
        return new class {
            public function rowCount(): int { return 1; }
            public function fetch(...$a): mixed { return false; }
            public function fetchAll(...$a): array { return []; }
            public function fetchColumn(...$a): mixed { return false; }
            public function closeCursor(): bool { return true; }
        };
    }
    public static function begin(): void {}
    public static function commit(): void {}
    public static function rollback(): void {}
    public static function abortAll(): void {}
    public static function insert(string $t, array $d): int { return 1; }
    public static function update(string $t, array $d, string $w, array $wp = []): int { return 1; }

    /** Stĺpce tabuliek podľa tools/sql/schema.sql (vkladá sa pri generovaní). */
    private static function schemaCols(): array
    {
        static $c = null;
        if ($c === null) {
            $c = /*SCHEMA_COLS*/[];
        }
        return $c;
    }

    /**
     * Mapa alias → tabuľka z klauzúl FROM a JOIN.
     *
     * Potrebné na rozbalenie `di.*` – bez aliasu sa nedá povedať, ktorej
     * tabuľky sa hviezdička týka.
     */
    private static function aliasMap(string $sql): array
    {
        $map = [];
        if (preg_match_all('/\b(?:FROM|JOIN)\s+`?(\w+)`?(?:\s+(?:AS\s+)?`?(\w+)`?)?/i',
                           $sql, $m, PREG_SET_ORDER)) {
            foreach ($m as $r) {
                $tbl = $r[1];
                if (!isset(self::schemaCols()[$tbl])) {
                    continue;
                }
                $map[$tbl] = $tbl;
                $alias = $r[2] ?? '';
                if ($alias !== '' && !preg_match('/^(ON|WHERE|SET|LEFT|RIGHT|INNER|GROUP|ORDER|LIMIT|USING|AND|OR)$/i', $alias)) {
                    $map[$alias] = $tbl;
                }
            }
        }
        return $map;
    }

    private static function tables(): array
    {
        return ['audit_log', 'companies', 'document_items', 'document_series', 'documents',
                'inventories', 'inventory_items', 'locations', 'login_attempts', 'order_items',
                'orders', 'partners', 'password_resets', 'permissions', 'product_barcodes',
                'product_categories', 'products', 'role_permissions', 'roles', 'scan_tokens',
                'stock_items', 'stock_movements', 'supplier_prices', 'units', 'user_companies',
                'user_warehouses', 'users', 'warehouses'];
    }

    private static function row(): array
    {
        $r = self::baseRow();
        /* Bezpečnostný test (WMS_SMOKE_XSS=1): všetky texty, ktoré môže zadať
           používateľ, obsahujú útočný kód. Stránka, ktorá ho vypíše bez
           escapovania, sa ohlási ako chyba. */
        if (getenv('WMS_SMOKE_XSS') === '1') {
            foreach (['name', 'title', 'description', 'note', 'code', 'number', 'product_code', 'product_name', 'partner_name',
                      'full_name', 'username', 'category_name', 'company_name', 'reference', 'external_number', 'creator',
                      'unit_name', 'wh_name', 'warehouse_name', 'role_name', 'picker', 'owner_name', 'message', 'body',
                      'defect', 'file_name', 'delivery_address', 'ext_number', 'resolve_note', 'last_message', 'batch_no',
                      'serial_no', 'loc_code', 'wh_code', 'location_code', 'unit_code', 'doc_number', 'in_number',
                      'ean', 'email', 'zone'] as $k) {
                if (array_key_exists($k, $r)) {
                    $r[$k] = 'X"\'></script><svg/onload=xss>' . $k;
                }
            }
        }
        return $r;
    }

    private static function baseRow(): array
    {
        return [
            'id' => 1, 'company_id' => 1, 'warehouse_id' => 1, 'product_id' => 1,
            'location_id' => 1, 'document_id' => 1, 'inventory_id' => 1, 'unit_id' => 1,
            'order_id' => 1, 'partner_id' => 1, 'category_id' => 1, 'role_id' => 1,
            'user_id' => 1, 'series_id' => 1, 'supplier_id' => 1,
            'number' => '2026/000123', 'name' => 'Vzorová položka', 'code' => 'A-01-01',
            'title' => 'Vzorový názov', 'description' => 'Popis',
            'status' => 'DRAFT', 'doc_type' => 'PR', 'doc_date' => '2026-03-01',
            'inventory_date' => '2026-03-01', 'created_at' => '2026-03-01 08:00:00',
            'updated_at' => '2026-03-01 09:00:00', 'posted_at' => null, 'expiry_date' => null,
            'is_blind' => 0, 'is_active' => 1, 'is_counted' => 0, 'is_reserved' => 1,
            'is_superadmin' => 1, 'batch_tracked' => 0, 'serial_tracked' => 0,
            'quantity' => 10, 'picked_quantity' => 3, 'counted_quantity' => 0,
            'system_quantity' => 10, 'difference_quantity' => 0, 'difference_value' => 0,
            'reserved_quantity' => 0, 'received_quantity' => 0, 'free' => 7,
            'min_stock' => 2, 'max_stock' => 50, 'pack_size' => 0, 'line_no' => 1,
            'unit_price' => 1.5, 'purchase_price' => 1.5, 'sale_price' => 2.4,
            'avg_price' => 1.5, 'line_total' => 15.0, 'total' => 3, 'total_value' => 1250.5,
            'vat_rate' => 23, 'batch_no' => '', 'note' => '', 'zone' => 'A',
            'product_code' => 'UVC_68B', 'product_name' => 'Front Hub', 'ean' => '8591234567890',
            'unit_code' => 'ks', 'loc_code' => 'A-01-01', 'wh_code' => '110',
            'wh_name' => 'Hlavný sklad', 'warehouse_name' => 'Hlavný sklad',
            'category_name' => 'Spojovací materiál', 'partner_name' => 'Dodávateľ s.r.o.',
            'full_name' => 'Richard Gogola', 'username' => 'rgogola', 'email' => 'a@b.sk',
            'role_name' => 'Skladník', 'company_name' => 'Vzorová firma s.r.o.',
            'reference' => 'OZ 104 250021', 'external_number' => 'OZ 104 250021',
            'creator' => 'Richard Gogola',
            /* nastavenia používateľa a kontext skladu */
            'skey' => 'products:0:sort', 'svalue' => 'null',
            /* prepočet merných jednotiek pri snímaní */
            'factor' => 24, 'unit_name' => 'Kartón', 'base_unit_id' => 1,
            /* vlny, objednávky odberateľov a palety v termináli */
            'strategy' => 'BY_LOCATION', 'location_code' => 'A-01-01',
            'doc_count' => 2, 'line_count' => 5, 'picked_quantity' => 3,
            'doc_number' => '2026/000123', 'sscc' => '995123456789012345',
            'weight_kg' => 12.5, 'cnt' => 3, 'picker' => 'Richard Gogola',
            'last_warehouse_id' => 1, 'sort_order' => 0, 'loc_count' => 12,
            /* pripravenosť objednávok na vychystanie */
            'open_lines' => 2, 'ready_lines' => 2,
            /* sériové čísla */
            'serial_no' => 'SN00123', 'in_stock' => 2, 'shipped' => 1,
            'document_item_id' => 1,
            'scrapped' => 0, 'serial_id' => 1, 'serial_tracked' => 0,
            'serial_count' => 0, 'in_number' => 'PR-2026-00001',
            'out_number' => null, 'in_date' => '2026-02-01', 'out_date' => null,
            'doc_status' => 'DRAFT', 'in_document_id' => 1, 'out_document_id' => null,
            /* reklamácie a vratky */
            'ext_number' => 'REK-2026-7', 'resolution' => 'STOCK',
            'claim_date' => '2026-03-01', 'defect' => 'prasknutý kryt',
            'year_part' => 2026, 'year_seq' => 7, 'claim_id' => 1,
            /* chyby aplikácie */
            'open_cnt' => 0, 'today_cnt' => 0, 'hits' => 0,
            'error_hash' => 'abc', 'hit_count' => 1, 'line_no' => 12,
            'file_path' => 'src/stock.php', 'trace' => '', 'last_page' => 'stock',
            'message' => 'Nedostatok zásoby', 'last_message' => 'Chyba',
            'is_resolved' => 0, 'resolve_note' => '',
            /* prihlásenie skenera (rozhranie aplikácie) */
            'revoked_at' => null, 'last_seen_at' => date('Y-m-d H:i:s'), 'scan_rights' => null, 'key_hash' => str_repeat('a', 64),
            'resolved_at' => null, 'resolver' => null, 'first_seen' => '2026-03-01 08:00:00',
            'last_seen' => '2026-03-01 09:00:00', 'company_name' => 'Firma s.r.o.',
            /* blokovaná zásoba */
            'blocked_quantity' => 2, 'reason' => 'reklamácia 2026/114',
            'kind' => 'QUARANTINE', 'close_note' => '', 'closed_at' => null,
            'closer' => 'Richard Gogola', 'default_location_id' => 1,
            /* naplnenosť lokácií */
            'weight' => 120.5, 'volume' => 1.25, 'products' => 4, 'fill_pct' => 62.0,
            'max_weight_kg' => 400, 'max_volume_m3' => 2.5, 'capacity_mode' => 'WARN',
            'zone' => 'A', 'has_limit' => true, 'created_name' => 'Richard Gogola',
            'entity' => 'DOCUMENT', 'action' => 'CREATE', 'detail' => 'Vytvorenie dokladu',
            'ip_address' => '10.0.0.5', 'entity_id' => 1,
            'item_count' => 3, 'line_count' => 3, 'done_lines' => 1, 'done' => 1,
            'counted' => 1, 'open' => 1, 'picked' => 3, 'planned' => 10, 'cards' => 2,
            'lines' => 1, 'n' => 1, 'cnt' => 3, 'val' => 45.0, 'qty' => 10, 'sum_qty' => 10,
            'plus' => 1, 'minus' => 0, 'pct' => 50, 'on_loc' => 5, 'si_id' => 1,
            'restrict_warehouses' => 0, 'perms_version' => 1, 'tasks' => 0, 'uid' => 1,
            'prefix' => 'PR', 'suffix' => '', 'next_number' => 124, 'year' => 2026,
            'locked_by' => null, 'locked_at' => null, 'locked_name' => null,
            'picked_by' => 1, 'picked_at' => null, 'counted_by' => null, 'counted_at' => null,
            'first_in' => '2026-02-01', 'last_move' => '2026-03-01', 'days' => 30,
            'turnover' => 4.2, 'share' => 12.5, 'cum_share' => 42.0, 'abc' => 'A',
            'month' => '2026-03', 'in_qty' => 100, 'out_qty' => 80, 'balance' => 20,
            'on_hand' => 12, 'total_quantity' => 12, 'stock_value' => 1850.40,
            'val_in' => 5200.00, 'val_out' => 3100.00, 'vin' => 5200.00, 'vout' => 3100.00,
            'qty_in' => 100, 'qty_out' => 80, 'qin' => 100, 'qout' => 80,
            'ym' => '2026-03', 'year_part' => 2026, 'v' => 1250.50, 'q' => 10,
            'doc_count' => 4, 'docs' => 4, 'mov_count' => 9, 'card_count' => 7,
            'loc_count' => 12, 'product_count' => 120, 'user_count' => 5,
            'perm_count' => 36, 'counted_count' => 3, 'diff_count' => 1,
            'diff_total' => -2.0, 'diff_value' => -3.0, 'surplus' => 1.0, 'shortage' => 2.0,
            'posted' => 1, 'received' => 5, 'sent_at' => '2026-03-01 10:00:00',
            /* odberateľské objednávky */
            'delivered' => 3, 'reserved' => 2, 'order_type' => 'SALES',
            'delivered_quantity' => 3, 'reserved_quantity' => 2, 'required_date' => '2026-03-20',
            'delivery_address' => 'Hlavná 1, Bratislava', 'currency_code' => 'EUR',
            /* adresa partnera na tlačových zostavách */
            'partner_street' => 'Hlavná 1', 'partner_city' => 'Bratislava',
            'partner_zip' => '81101', 'partner_country' => 'SK',
            'partner_ico' => '12345678', 'partner_dic' => '1020304050',
            'partner_ic_dph' => 'SK1020304050', 'partner_contact' => 'Ján Novák',
            'partner_email' => 'jan@example.sk', 'partner_phone' => '+421900000000',
            'wh_street' => 'Skladová 7', 'wh_city' => 'Trnava', 'wh_zip' => '91701',
            'creator' => 'Richard Gogola',
            /* nastavenia používateľa a kontext skladu */
            'skey' => 'products:0:sort', 'svalue' => 'null',
            /* prepočet merných jednotiek pri snímaní */
            'factor' => 24, 'unit_name' => 'Kartón', 'base_unit_id' => 1,
            /* vlny, objednávky odberateľov a palety v termináli */
            'strategy' => 'BY_LOCATION', 'location_code' => 'A-01-01',
            'doc_count' => 2, 'line_count' => 5, 'picked_quantity' => 3,
            'doc_number' => '2026/000123', 'sscc' => '995123456789012345',
            'weight_kg' => 12.5, 'cnt' => 3, 'picker' => 'Richard Gogola',
            'last_warehouse_id' => 1, 'sort_order' => 0, 'loc_count' => 12,
            /* blokovaná zásoba */
            'blocked_quantity' => 2, 'reason' => 'reklamácia 2026/114',
            'kind' => 'QUARANTINE', 'close_note' => '', 'closed_at' => null,
            'closer' => 'Richard Gogola', 'default_location_id' => 1,
            /* naplnenosť lokácií */
            'weight' => 120.5, 'volume' => 1.25, 'products' => 4, 'fill_pct' => 62.0,
            'max_weight_kg' => 400, 'max_volume_m3' => 2.5, 'capacity_mode' => 'WARN',
            'zone' => 'A', 'has_limit' => true,
            'exchange_rate' => 1, 'currency_id' => 1, 'unit_factor' => 1, 'discount_pct' => 0,
            'on_hand' => 12, 'valuation_method' => 'AVG', 'home_currency_id' => 1,
            'order_date' => '2026-03-01', 'expected_date' => '2026-03-10',
            'movement_date' => '2026-03-01 08:30:00', 'movement_type' => 'IN',
            'last_date' => '2026-03-01', 'last_movement_at' => '2026-03-01 08:30:00',
            'last_login_at' => '2026-03-01 07:45:00', 'cancelled_at' => null,
            'failed_logins' => 0, 'is_default' => 1, 'is_system' => 0,
            'default_location_id' => 1, 'default_supplier_id' => 1,
            'source_document_id' => null, 'doc_id' => 1, 'target_wh_code' => null,
            'entity_type' => 'DOCUMENT', 'module' => 'Sklad',
            'partner_code' => 'D001', 'partner_type' => 'SUPPLIER',
            'partner_email' => 'dodavatel@example.sk', 'partner_phone' => '+421 900 000 000',
            'ico' => '12345678', 'dic' => '1020304050', 'ic_dph' => 'SK1020304050',
            'street' => 'Hlavná 1', 'city' => 'Nitra', 'zip' => '949 01',
            'country' => 'SK', 'phone' => '+421 900 000 000',
            'series_code' => 'PR', 'number_length' => 6, 'pos_code' => 'A-01-01',
            'rack' => 'A-01', 'shelf_level' => 1, 'capacity' => 100,
            'weight_kg' => 1.2, 'volume_m3' => 0.004, 'unit_name' => 'kus',
            'doc_number' => '2026/000123', 'quantity_before' => 10, 'quantity_after' => 20,
            'user_name' => 'Richard Gogola', 'currency' => 'EUR',
            'wh_count' => 2, 'prod_count' => 120,
            'pack_qty' => 12, 'valid_from' => '2026-01-01', 'valid_to' => null,
            'supplier_code' => 'D001', 'supplier_name' => 'Dodávateľ s.r.o.', 'min_qty' => 1,
            /* 011 – meny, jednotky, cenotvorba, FIFO, prílohy, palety */
            'symbol' => '€', 'decimals' => 2, 'unit' => 1, 'is_home' => 1,
            'sort_order' => 1, 'rate' => 25.35, 'cur_rate' => 25.35,
            'cur_rate_from' => '2026-01-01', 'rate_count' => 3,
            'currency_code' => 'EUR', 'level_code' => 'ZAKL', 'level_name' => 'Základná predajná cena', 'home_currency_id' => 1, 'currency_id' => 1,
            'exchange_rate' => 1.0, 'valuation_method' => 'AVG',
            'factor' => 12, 'base_unit_id' => 1, 'base_code' => 'ks',
            'use_purchase' => 0, 'use_sale' => 0, 'use_stock' => 0,
            'unit_factor' => 1, 'kind' => 'FIXED', 'value' => 0,
            'with_vat' => 0, 'rounding' => 0, 'price_count' => 4,
            'action_count' => 1, 'partner_count' => 2, 'price_level_id' => 1,
            'discount_pct' => 0, 'price' => 2.4, 'min_quantity' => 0,
            'is_action' => 0, 'order_type' => 'PURCHASE', 'sales_order_id' => null,
            'reserved_qty' => 0, 'delivered_quantity' => 0, 'landed_cost' => 0,
            'unit_cost' => 1.5, 'orig_quantity' => 10, 'is_closed' => 0,
            'received_at' => '2026-03-01 08:00:00', 'split_by' => 'VALUE',
            'is_applied' => 0, 'amount' => 120.0, 'file_name' => 'dodaci-list.pdf',
            'stored_name' => 'a1b2c3.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 48210, 'body' => 'Poznámka k dokladu', 'is_pinned' => 0,
            'page' => 'products', 'grid_index' => 0, 'config' => '{}',
            'is_shared' => 0, 'owner_id' => 1, 'owner_name' => 'Richard Gogola',
            'scope' => 'FULL', 'scope_value' => '', 'cycle_days' => 0,
            'capacity_mode' => 'OFF', 'max_weight_kg' => 0, 'max_volume_m3' => 0,
            'sscc' => '385123450000000018', 'strategy' => 'BY_LOCATION',
            'assigned_to' => null, 'gs1_prefix' => '8591234', 'ean_counter' => 5,
            'sscc_counter' => 3, 'delivery_address' => '', 'required_date' => null,
        ];
    }
    /**
     * Prísny režim: riadok obsahuje len to, čo si dotaz vyžiadal.
     *
     * Bez neho stub vracia každý známy stĺpec, takže sa nikdy neukáže,
     * že stránka čita stĺpec, ktorý v SELECT nie je – v ostrej databáze
     * by to bolo „Undefined array key" uprostred obrazovky. Zapína sa
     * premennou WMS_SMOKE_STRICT=1.
     */
    private static function project(string $sql, array $row): array
    {
        if (getenv('WMS_SMOKE_STRICT') !== '1') {
            return $row;
        }
        $cols = self::selectCols($sql);
        if ($cols === null) {
            return $row;          /* SELECT * alebo nerozlúštiteľné – radšej všetko */
        }
        $out = [];
        foreach ($cols as $c) {
            $out[$c] = array_key_exists($c, $row) ? $row[$c] : '';
        }
        return $out;
    }

    /**
     * Názvy stĺpcov, ktoré dotaz vracia.
     *
     * Vracia null, keď sa to nedá určiť – vtedy sa prísny režim pre ten
     * dotaz vypne. Lepšie nič nepovedať než tvrdiť nepravdu.
     *
     * @return array<int,string>|null
     */
    private static function selectCols(string $sql): ?array
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
        if (!preg_match('/^SELECT\s+(?:DISTINCT\s+)?/i', $sql, $m)) {
            return null;
        }
        $i = strlen($m[0]);
        $n = strlen($sql);
        $depth = 0;
        $parts = [];
        $cur = '';
        for (; $i < $n; $i++) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"') {
                $q = $ch;
                $cur .= $ch;
                for ($i++; $i < $n && $sql[$i] !== $q; $i++) {
                    $cur .= $sql[$i];
                }
                $cur .= $q;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($depth === 0 && $ch === ',') {
                $parts[] = $cur;
                $cur = '';
                continue;
            } elseif ($depth === 0 && preg_match('/^ FROM /i', substr($sql, $i, 6))) {
                break;
            }
            $cur .= $ch;
        }
        $parts[] = $cur;

        $out = [];
        foreach ($parts as $expr) {
            $expr = trim($expr);
            if ($expr === '') {
                continue;
            }
            if (preg_match('/\bAS\s+`?(\w+)`?$/i', $expr, $mm)) {
                $out[] = $mm[1];
                continue;
            }
            /* `t.*` – rozbalíme podľa schémy */
            if (preg_match('/^`?(\w+)`?\.\*$/', $expr, $mm)) {
                $tbl = self::aliasMap($sql)[$mm[1]] ?? '';
                if ($tbl === '' || !isset(self::schemaCols()[$tbl])) {
                    return null;
                }
                foreach (self::schemaCols()[$tbl] as $c) {
                    $out[] = $c;
                }
                continue;
            }
            /* holé `*` – len keď je v dotaze jediná tabuľka */
            if ($expr === '*') {
                $tabs = array_unique(array_values(self::aliasMap($sql)));
                if (count($tabs) !== 1) {
                    return null;
                }
                foreach (self::schemaCols()[$tabs[0]] as $c) {
                    $out[] = $c;
                }
                continue;
            }
            /* holý stĺpec, prípadne s aliasom tabuľky */
            if (preg_match('/^`?\w+`?\.`?(\w+)`?$/', $expr, $mm)) {
                $out[] = $mm[1];
                continue;
            }
            if (preg_match('/^`?(\w+)`?$/', $expr, $mm)) {
                $out[] = $mm[1];
                continue;
            }
            /* hviezdička alebo výraz bez názvu – nevieme, čo vráti */
            return null;
        }
        return $out ?: null;
    }

    /**
     * Hrubá kontrola, či dotaz vôbec dáva zmysel.
     *
     * Stub dotaz nevykonáva, takže rozsypané SQL by prešlo bez slova a
     * padlo až na ostrej databáze. Toto nie je parser – hľadá len
     * zjavné stopy po zle zlepenom reťazci, ktoré vznikajú pri skladaní
     * podmienok z kúskov: dve spojky za sebou, prázdne WHERE, visiaca
     * spojka na konci, spojenie pripojené až za WHERE. Presne takto
     * vznikla chyba v Blokovanej zásobe (dvakrát `AND`) aj v exporte
     * dokladov s položkami (JOIN za WHERE).
     */
    /**
     * Vyhodí všetko v zátvorkách – podzapytania majú vlastné WHERE aj
     * vlastné JOINy a do kontroly vonkajšieho dotazu nepatria.
     */
    private static function sqlTopLevel(string $sql): string
    {
        $out = '';
        $d   = 0;
        for ($i = 0, $n = strlen($sql); $i < $n; $i++) {
            $c = $sql[$i];
            if ($c === '(') { $d++; continue; }
            if ($c === ')') { $d = max(0, $d - 1); $out .= ' '; continue; }
            if ($d === 0) { $out .= $c; }
        }
        return $out;
    }

    /**
     * Pomenované parametre v dotaze a v poli musia sedieť. Ostrá databáza
     * (bez napodobňovania príkazov) inak hlási „Invalid parameter number:
     * parameter was not defined" – takto spadol zoznam blokovanej zásoby
     * s filtrom, keď súčet dostal parametre filtra, ale nie jeho podmienku.
     */
    private static function paramCheck(string $sql, array $p): void
    {
        $clean = preg_replace(["/'(?:[^'\\\\]|\\\\.)*'/s", '/"(?:[^"\\\\]|\\\\.)*"/s', '/`[^`]*`/',
                               '#/\*.*?\*/#s', '/--[^\n]*/'], ' ', $sql) ?? $sql;
        preg_match_all('/(?<![:\w]):([A-Za-z_]\w*)/', $clean, $m);
        $inSql = array_unique($m[1]);
        $keys  = array_map(static fn($k) => ltrim((string)$k, ':'),
                           array_filter(array_keys($p), static fn($k) => is_string($k)));
        $extra = array_diff($keys, $inSql);
        $miss  = array_diff($inSql, $keys);
        if ($extra || $miss) {
            throw new RuntimeException('SMOKE-SQL: parametre nesedia'
                . ($extra ? ' – navyše :' . implode(', :', $extra) : '')
                . ($miss ? ' – chýba :' . implode(', :', $miss) : '')
                . ' – ' . mb_strimwidth(preg_replace('/\s+/', ' ', $sql) ?? $sql, 0, 200, '…'));
        }
    }

    private static function sqlSanity(string $sql): void
    {
        $n = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;

        /* Spojenie pripojené až za hotovú podmienku. Takto sa rozbil
           export dokladov s položkami: `$base` už obsahoval WHERE a
           ďalšie JOINy sa prilepili za neho. Pozerá sa len na vonkajšiu
           úroveň a každú časť UNION zvlášť. */
        foreach (preg_split('/\bUNION(?:\s+ALL)?\b/i', self::sqlTopLevel($n)) ?: [] as $cast) {
            if (preg_match('/\bWHERE\b(.*)$/is', $cast, $m)
                && preg_match('/\b(?:LEFT|RIGHT|INNER|OUTER|CROSS|STRAIGHT_JOIN)?\s*JOIN\b/i', $m[1])
                && !preg_match('/\bSELECT\b/i', $m[1])) {
                throw new RuntimeException(
                    'SMOKE-SQL: JOIN až za WHERE – ' . mb_strimwidth($n, 0, 220, '…'));
            }
        }
        $bad = [
            '/\b(AND|OR)\s+(AND|OR)\b/i'        => 'dve spojky za sebou',
            '/\bWHERE\s+(AND|OR)\b/i'           => 'WHERE začína spojkou',
            '/\bWHERE\s+(ORDER|GROUP|LIMIT|HAVING)\b/i' => 'prázdne WHERE',
            '/\b(AND|OR)\s+(ORDER|GROUP|LIMIT|HAVING|UNION)\b/i' => 'spojka bez podmienky',
            '/\b(AND|OR)\s*\)/i'                => 'spojka pred zátvorkou',
            '/\b(AND|OR|WHERE)\s*$/i'            => 'dotaz končí spojkou',

            '/,\s*,/'                             => 'dve čiarky za sebou',
            '/\bSET\s+WHERE\b/i'                => 'UPDATE bez hodnôt',
            /* Prázdne zátvorky sa nekontrolujú: NOW(), CURDATE() a ďalšie
               funkcie ich majú oprávnene. */
        ];
        foreach ($bad as $rx => $why) {
            if (preg_match($rx, $n)) {
                throw new RuntimeException(
                    'Chybne zložené SQL (' . $why . '): ' . mb_substr($n, 0, 200)
                );
            }
        }
    }

    public static function each(string $sql, array $p = []): Generator { yield from self::all($sql, $p); }
    public static bool $soft = false;
    public static function all(string $sql, array $p = []): array
    {
        self::sqlSanity($sql);
        self::paramCheck($sql, $p);
        /* kontrola schémy sa pýta, ktoré tabuľky a stĺpce existujú –
           povieme jej, že sú všetky, inak by sa stránky nevykreslili */
        if (stripos($sql, 'information_schema.TABLES') !== false) {
            return array_map(fn($t) => ['TABLE_NAME' => $t], self::tables());
        }
        if (stripos($sql, 'information_schema.COLUMNS') !== false) {
            $out = [];
            foreach (self::tables() as $t) {
                foreach (array_keys(self::row()) as $c) {
                    $out[] = ['TABLE_NAME' => $t, 'COLUMN_NAME' => $c];
                }
            }
            return $out;
        }
        $a = self::row();
        $b = self::row();
        $b['id'] = 2; $b['code'] = 'A-01-02'; $b['number'] = '2026/000124';
        $b['product_code'] = 'UVC_6C8'; $b['status'] = 'POSTED'; $b['abc'] = 'B';
        return [self::project($sql, $a), self::project($sql, $b)];
    }
    public static function one(string $sql, array $p = []): ?array
    {
        self::sqlSanity($sql);
        self::paramCheck($sql, $p);
        return self::project($sql, self::row());
    }
    public static function val(string $sql, array $p = [], mixed $d = null): mixed
    {
        self::sqlSanity($sql);
        self::paramCheck($sql, $p);
        if (str_contains($sql, 'SELECT scan_rights')) {
            return null;      /* nastavenie skenera „podľa roly" */
        }
        return (is_numeric($d) || $d === null) ? 2 : $d;
    }
}
STUB);
}
