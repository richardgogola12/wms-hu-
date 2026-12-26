<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   /* len z príkazového riadka */
/**
 * Dymový test terminálu – vykreslí každú obrazovku a spustí každú akciu.
 *
 * Nepotrebuje databázu. Urobí si dočasnú kópiu projektu, v ktorej nahradí
 * triedu DB náhradou vracajúcou vymyslené, ale správne tvarované riadky,
 * a potom pustí terminál tak, ako keby ho ovládal skladník.
 *
 * Odhalí to, čo kontrola zdrojového kódu nevidí: preklepy v názvoch polí,
 * chýbajúce premenné, volanie neexistujúcej funkcie, zle poskladané pole.
 * Nehovorí nič o správnosti SQL – to overí až `php tools/selftest.php`
 * nad skutočnou databázou.
 *
 * Použitie:
 *     php tools/smoke_scan.php            spustí všetko
 *     php tools/smoke_scan.php --keep     ponechá dočasnú kópiu
 */

$root = dirname(__DIR__);
$tmp  = sys_get_temp_dir() . '/wms-smoke-' . getmypid();
$keep = in_array('--keep', $argv, true);

/* Prísny režim: náhradná databáza vráti len tie stĺpce, ktoré si dotaz
   naozaj vyžiadal. Bez neho vracia každý známy stĺpec a zakryje tým
   chybu „stránka číta stĺpec, ktorý v SELECT nie je" – v ostrej
   databáze by to bola hláška uprostred obrazovky. Vypína sa --lax. */
$lax = in_array('--lax', $argv, true);
putenv('WMS_SMOKE_STRICT=' . ($lax ? '0' : '1'));

echo "==========================================================================\n";
echo " DYMOVÝ TEST TERMINÁLU (bez databázy)\n";
echo "==========================================================================\n";

/* ---------------------------------------------------------------- kópia */
rcopy($root, $tmp, ['storage', 'docs', '.git']);
file_put_contents($tmp . '/src/db.php', db_stub());
/* bootstrap sa v kópii načítava dvakrát (test + index.php), preto once */
foreach (['/src/bootstrap.php', '/public/scan/_boot.php'] as $f) {
    $s = (string)file_get_contents($tmp . $f);
    file_put_contents($tmp . $f, preg_replace('/^require (__DIR__)/m', 'require_once $1', $s));
}

/* ------------------------------------------------------------ obrazovky */
$screens = [
    ['menu', []], ['check', []], ['receipt', []], ['issue', []],
    ['stock', []], ['stock', ['pid' => 1]], ['stock', ['pid' => 1, 'umiest' => 1]],
    ['stock', ['pick' => 1]],
    ['find', []], ['find', ['pid' => 1]],
    ['loc', []], ['loc', ['id' => 1]],
    ['open', []], ['open', ['all' => 1]],
    ['inv', []], ['inv', ['v' => 'list']], ['inv', ['v' => 'list', 'm' => 'new']],
    ['inv', ['v' => 'scan']], ['inv', ['v' => 'func']], ['inv', ['v' => 'info']],
    ['inv', ['v' => 'lines']], ['inv', ['v' => 'lines', 'f' => 'open']],
    ['inv', ['v' => 'done']], ['inv', ['v' => 'sum']],
    ['inv', ['v' => 'qty', 'item' => 1]], ['inv', ['v' => 'extra', 'pid' => 1]],
    ['inv', ['v' => 'finish']], ['inv', ['v' => 'picloc']],
    ['tasks', ['t' => 'PR']], ['tasks', ['t' => 'VY', 'v' => 'all']],
    ['tasks', ['t' => 'VO']], ['tasks', ['t' => 'VD', 'v' => 'all']],
    ['tasks', ['t' => 'PP', 'v' => 'new']],
    ['task', ['v' => 'scan']], ['task', ['v' => 'func']], ['task', ['v' => 'info']],
    ['task', ['v' => 'lines']], ['task', ['v' => 'lines', 'f' => 'open']],
    ['task', ['v' => 'lines', 'f' => 'done']], ['task', ['v' => 'sum']],
    ['task', ['v' => 'finish']], ['task', ['v' => 'plan']],
    ['task', ['line' => 1]], ['task', ['line' => 1, 'pickloc' => 1]],
    ['task', ['line' => 1, 'pickloc' => 1, 'live' => 1]],
    ['move', []], ['move', ['item' => 1]], ['move', ['from' => 1]],
    /* vlna, odberateľské objednávky a palety */
    ['wave', []], ['wave', ['v' => 'step']], ['wave', ['v' => 'qty']],
    ['wave', ['v' => 'sum']],
    ['sorders', []],
    ['pallet', []],
    ['warehouse', []],
];

/* ---------------------------------------------------------------- akcie */
$actions = [
    ['inv', ['v' => 'list'], ['act' => 'openinv', 'inv_id' => 1]],
    ['inv', [], ['act' => 'cancelcounts', 'inv_id' => 1]],
    ['inv', ['v' => 'scan'], ['act' => 'scanloc', 'code' => 'A-01-01']],
    ['inv', ['v' => 'scan'], ['act' => 'scanitem', 'code' => 'UVC_68B']],
    ['inv', ['v' => 'scan'], ['act' => 'count', 'item_id' => 1, 'qty' => '5']],
    ['inv', ['v' => 'scan'], ['act' => 'addextra', 'product_id' => 1, 'qty' => '2']],
    ['inv', ['v' => 'lines'], ['act' => 'cover', 'item_id' => 1]],
    ['inv', ['v' => 'lines'], ['act' => 'coverall']],
    ['inv', ['v' => 'done'], ['act' => 'clearline', 'item_id' => 1, 'back' => 'done']],
    ['inv', ['v' => 'func'], ['act' => 'park']],
    ['inv', ['v' => 'finish'], ['act' => 'close']],
    ['task', ['v' => 'lines'], ['act' => 'cover', 'item_id' => 1]],
    ['task', ['v' => 'lines'], ['act' => 'coverall']],
    ['task', ['v' => 'lines'], ['act' => 'reset', 'item_id' => 1]],
    ['task', ['v' => 'scan'], ['act' => 'clearall']],
    ['task', ['line' => 1], ['act' => 'pick', 'item_id' => 1, 'qty' => '3',
                             'mode' => 'set', 'location_id' => 1, 'doc_id' => 1]],
    ['tasks', ['t' => 'PR'], ['act' => 'opendoc', 'code' => '250021']],
    ['loc', [], ['code' => 'A-01-01']],
    ['stock', [], ['code' => 'UVC_68B']],
    ['find', [], ['code' => 'UVC_68B']],
];

$fail = 0;
echo "\nOBRAZOVKY\n";
foreach ($screens as [$p, $q]) {
    $fail += run($tmp, $p, $q, null) ? 0 : 1;
}

echo "\nVÝDAJ – RIADENÝ VÝBER\n";
foreach ([['task', ['v' => 'scan']], ['task', ['v' => 'plan']], ['task', ['v' => 'func']],
          ['task', ['v' => 'lines']], ['tasks', ['t' => 'VY']]] as [$p, $q]) {
    $fail += run($tmp, $p, $q, null, 'VY') ? 0 : 1;
}
echo "\nAKCIE\n";
foreach ($actions as [$p, $q, $post]) {
    $fail += run($tmp, $p, $q, $post) ? 0 : 1;
}

if (!$keep) {
    rrm($tmp);
} else {
    echo "\nDočasná kópia: $tmp\n";
}

echo "\n" . str_repeat('-', 74) . "\n";
if ($fail) {
    echo "VÝSLEDOK:  CHYBA – $fail obrazoviek alebo akcií skončilo chybou\n";
    echo str_repeat('-', 74) . "\n";
    exit(1);
}
$total = count($screens) + count($actions);
echo "VÝSLEDOK:  OK – $total obrazoviek a akcií prebehlo bez jedinej chyby\n";
echo str_repeat('-', 74) . "\n";

/* ==================================================================== */

function run(string $tmp, string $page, array $get, ?array $post, string $docType = 'PR'): bool
{
    $label = $page . ($get ? '?' . http_build_query($get) : '')
           . ($post ? '  [' . ($post['act'] ?? 'post') . ']' : '');
    $runner = $tmp . '/_one.php';
    file_put_contents($runner, runner_code());
    $cmd = escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 '
         . escapeshellarg($runner) . ' '
         . escapeshellarg($page) . ' ' . escapeshellarg((string)json_encode($get)) . ' '
         . escapeshellarg($tmp) . ' ' . escapeshellarg((string)json_encode($post ?? [])) . ' '
         . escapeshellarg($post === null ? 'GET' : 'POST') . ' '
         . escapeshellarg($docType) . ' 2>&1';
    $out = (string)shell_exec($cmd);

    $bad = preg_match(
        '/(Fatal error|Parse error|Warning:|Uncaught|Undefined (variable|array key|method|function))/i',
        $out
    );
    if ($bad) {
        echo "   CHYBA $label\n";
        $seen = [];
        foreach (explode("\n", $out) as $l) {
            $l = trim($l);
            if ($l === '' || isset($seen[$l])) {
                continue;
            }
            $seen[$l] = true;
            if (preg_match('/(error|warning|undefined)/i', $l)) {
                echo "          $l\n";
            }
            if (count($seen) > 12) {
                break;
            }
        }
        return false;
    }
    preg_match('/LEN:(\d+)/', $out, $m);
    echo '   OK    ' . str_pad($label, 34) . ' ' . str_pad((string)($m[1] ?? '?'), 6, ' ', STR_PAD_LEFT) . " B\n";
    return true;
}

function runner_code(): string
{
    return <<<'RUN'
<?php
/* spustí jednu obrazovku terminálu v izolovanom procese */
$_GET  = json_decode($argv[2], true) + ['p' => $argv[1]];
$_POST = json_decode($argv[4], true);
$_SERVER['REQUEST_METHOD'] = $argv[5];
$_SERVER['SCRIPT_NAME']    = '/scan/index.php';
$_SERVER['HTTP_HOST']      = 'localhost';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
putenv('SMOKE_DOCTYPE=' . ($argv[6] ?? 'PR'));
session_id('smoke' . getmypid());
chdir($argv[3] . '/public/scan');
ob_start();
require_once $argv[3] . '/src/bootstrap.php';
$_SESSION['uid'] = 1;
$_SESSION['company_id'] = 1;
$_SESSION['scan_wh'] = 1;
$_SESSION['scan_task'] = 1;
$_SESSION['scan_inv'] = 1;
$_SESSION['scan_inv_loc'] = 1;
$_SESSION['scan_inv_pos'] = 1;
$_SESSION['scan_guided'] = 1;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['csrf'] = 'smoke';
    $_SESSION['csrf_token'] = 'smoke';
    $_POST['csrf'] = $_POST['csrf_token'] = 'smoke';
}
register_shutdown_function(static function (): void {
    $html = (string)ob_get_clean();
    if (getenv('WMS_SMOKE_XSS') === '1' && preg_match_all('/.{0,60}<svg\/onload=xss>(\w+)/s', $html, $xm)) {
        foreach (array_unique($xm[0]) as $x) {
            echo 'Warning: XSS – text sa vypísal bez escapovania: ' . preg_replace('/\s+/', ' ', $x) . "\n";
        }
    }
    echo 'LEN:' . strlen($html) . "\n";
});
require $argv[3] . '/public/scan/index.php';
RUN;
}

/** Náhradná databáza – vracia riadky so všetkými stĺpcami, ktoré kód číta. */
function db_stub(): string
{
    return <<<'STUB'
<?php
declare(strict_types=1);
/** NÁHRADA DB len pre tools/smoke_scan.php – nikdy sa nedostane do prevádzky. */
final class DB
{
    public static function init(array $cfg): void {}
    public static function pdo(): ?PDO { return null; }
    public static function q(string $sql, array $p = []): mixed { return null; }
    public static function begin(): void {}
    public static function commit(): void {}
    public static function rollback(): void {}
    public static function insert(string $t, array $d): int { return 1; }
    public static function update(string $t, array $d, string $w, array $wp = []): int { return 1; }

    private static function row(): array
    {
        $r = self::baseRow();
        if (getenv('WMS_SMOKE_XSS') === '1') {   /* bezpečnostný test – texty s útočným kódom */
            foreach ($r as $k => $v) {
                if (is_string($v) && $v !== '' && !preg_match('/(_at|_date|status|type|kind|strategy|sscc|mode)$/', $k)
                    && !preg_match('/^\d{4}-\d\d-\d\d/', $v)) {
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
            /* prepočet merných jednotiek pri snímaní */
            'factor' => 24, 'unit_name' => 'Kartón', 'base_unit_id' => 1,
            /* vlny, objednávky odberateľov a palety v termináli */
            'strategy' => 'BY_LOCATION', 'location_code' => 'A-01-01',
            'doc_count' => 2, 'line_count' => 5, 'picked_quantity' => 3,
            'doc_number' => '2026/000123', 'sscc' => '995123456789012345',
            'weight_kg' => 12.5, 'cnt' => 3, 'picker' => 'Richard Gogola',
            'unit_factor' => 1, 'delivered_quantity' => 0, 'reserved_quantity' => 2,
            'required_date' => '2026-03-20', 'partner_name' => 'Odberateľ s.r.o.',
            'item_count' => 3, 'order_type' => 'SALES',
            'number' => '250021', 'name' => 'Inventúra marec', 'code' => 'A-01-01',
            'status' => 'COUNTING', 'is_blind' => 0, 'is_active' => 1, 'is_counted' => 0,
            'inventory_date' => '2026-03-01', 'doc_date' => '2026-03-01',
            'doc_type' => (getenv('SMOKE_DOCTYPE') ?: 'PR'), 'is_reserved' => 1,
            'quantity' => 10, 'picked_quantity' => 3, 'counted_quantity' => 0,
            'system_quantity' => 10, 'difference_quantity' => 0, 'difference_value' => 0,
            'reserved_quantity' => 0, 'unit_price' => 1.5, 'purchase_price' => 1.5,
            'avg_price' => 1.5, 'min_stock' => 0, 'pack_size' => 0, 'pack_qty' => 0,
            'line_no' => 1, 'batch_no' => '', 'expiry_date' => null, 'note' => '',
            'zone' => 'A', 'product_code' => 'UVC_68B', 'product_name' => 'Front Hub',
            'product_ean' => '123', 'ean' => '123', 'unit_code' => 'ks',
            'loc_code' => 'A-01-01', 'wh_code' => '110', 'wh_name' => 'Sklad materiálu NZ',
            'partner_name' => 'Dodávateľ s.r.o.', 'partner_id' => 1,
            'target_wh_code' => null, 'target_warehouse_id' => null,
            'locked_by' => null, 'locked_at' => null, 'locked_name' => null,
            'picked_by' => 1, 'picked_at' => null, 'line_total' => 15, 'vat_rate' => 23,
            'received_quantity' => 0, 'order_id' => 1,
            'full_name' => 'Richard Gogola', 'username' => 'rgogola', 'email' => 'a@b.sk',
            'reference' => 'OZ 104 250021', 'external_number' => 'OZ 104 250021',
            'creator' => 'Richard Gogola', 'created_at' => '2026-03-01 08:00:00',
            'item_count' => 3, 'total' => 3, 'done' => 1, 'counted' => 1, 'open' => 1,
            'picked' => 3, 'planned' => 10, 'cards' => 2, 'lines' => 1, 'n' => 1,
            'plus' => 1, 'minus' => 0, 'cq' => 5, 'sq' => 10, 'dq' => -5,
            'si_id' => 1, 'free' => 7, 'qty' => 10, 'sum_qty' => 10, 'total_quantity' => 10,
            'line_count' => 3, 'done_lines' => 1, 'complete' => false, 'pct' => 50,
            'cnt' => 3, 'val' => 45.0, 'role_id' => 1, 'is_superadmin' => 1,
            'batch_tracked' => 1, 'serial_tracked' => 0, 'on_loc' => 5,
            'is_reserved' => 1, 'first_in' => '2026-02-01',
            'role_name' => 'Skladník', 'restrict_warehouses' => 0, 'perms_version' => 1,
            'tasks' => 0, 'uid' => 1,
            /* kapacita lokácií a riadené zakladanie */
            'capacity' => 100, 'capacity_mode' => 'OFF',
            'max_weight_kg' => 0, 'max_volume_m3' => 0,
            'volume_m3' => 0.004, 'w' => 0, 'v' => 0, 'q' => 0,
            'on_hand' => 0, 'default_location_id' => null,
            /* pripravenosť objednávok na vychystanie */
            'open_lines' => 2, 'ready_lines' => 2,
            /* blokovaná zásoba */
            'blocked_quantity' => 0, 'reason' => '', 'kind' => 'QUARANTINE',
            'close_note' => '', 'closed_at' => null,
        ];
    }
    public static function each(string $sql, array $p = []): Generator { yield from self::all($sql, $p); }
    public static function all(string $sql, array $p = []): array
    {
        $a = self::row();
        $b = self::row();
        $b['id'] = 2; $b['si_id'] = 2; $b['code'] = 'A-01-02'; $b['loc_code'] = 'A-01-02';
        $b['product_code'] = 'UVC_6C8'; $b['is_counted'] = 1; $b['counted_quantity'] = 10;
        $b['picked_quantity'] = 10; $b['number'] = '250022';
        return [$a, $b];
    }
    public static function one(string $sql, array $p = []): ?array { return self::row(); }
    public static function val(string $sql, array $p = [], mixed $d = null): mixed
    {
        return (is_numeric($d) || $d === null) ? 2 : $d;
    }
}
STUB;
}

function rcopy(string $src, string $dst, array $skip = []): void
{
    @mkdir($dst, 0777, true);
    foreach (scandir($src) ?: [] as $f) {
        if ($f === '.' || $f === '..' || in_array($f, $skip, true)) {
            continue;
        }
        $a = $src . '/' . $f;
        $b = $dst . '/' . $f;
        if (is_dir($a)) {
            rcopy($a, $b, $skip);
        } else {
            copy($a, $b);
        }
    }
}

function rrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        is_dir($p) ? rrm($p) : @unlink($p);
    }
    @rmdir($dir);
}
