<?php
declare(strict_types=1);
/**
 * TEST OBRAZOVIEK SO ZLÝM VSTUPOM
 *
 * Každá obrazovka (routa z public/index.php) sa otvorí s nezmyselnými
 * parametrami v adrese (záporné a textové ID, pole namiesto čísla,
 * útočný text, nulový bajt, obrovské číslo) a každá akcia formulára
 * (`$act === '…'`) sa odošle s nezmyselnými hodnotami – tak, ako by to
 * urobil niekto s vypnutým JavaScriptom alebo upraveným prehliadačom.
 *
 * Chyba = varovanie PHP, nezachytená výnimka, stránka „Chyba aplikácie"
 * (HTTP 500). Presmerovanie s hlásením je v poriadku – to je kontrola vstupu.
 *
 *   php tools/test_inputs.php
 */
$root = dirname(__DIR__);
$tmp  = sys_get_temp_dir() . '/wms-inputs-' . getmypid();
require __DIR__ . '/lib_smoke.php';
putenv('WMS_SMOKE_STRICT=1');

smoke_copy($root, $tmp, ['storage', 'docs', '.git', 'android', 'portal']);
file_put_contents($tmp . '/src/db.php', smoke_db_stub());
$s = (string)file_get_contents($tmp . '/src/bootstrap.php');
file_put_contents($tmp . '/src/bootstrap.php', preg_replace('/^require (__DIR__)/m', 'require_once $1', $s));

$runner = $tmp . '/_in_runner.php';
file_put_contents($runner, <<<'RUN'
<?php
[$_, $page, $getJ, $tmp, $method, $postJ] = $argv;
$_GET  = (json_decode($getJ, true) ?: []) + ['p' => $page];
$_POST = json_decode($postJ, true) ?: [];
$_SERVER['REQUEST_METHOD'] = $method;
$_SERVER['SCRIPT_NAME']    = '/index.php';
$_SERVER['HTTP_HOST']      = 'localhost';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 test';
session_id('in' . getmypid());
chdir($tmp . '/public');
ob_start();
require_once $tmp . '/src/bootstrap.php';
$_SESSION['uid'] = 1;
$_SESSION['company_id'] = 1;
$_SESSION['company_name'] = 'Firma';
$_SESSION['full_name'] = 'Test';
$_SESSION['username'] = 'test';
$_SESSION['is_superadmin'] = 1;
$_SESSION['schema_ok'] = true;
$_SESSION['csrf'] = 'tok';
$_POST['csrf'] = 'tok';
register_shutdown_function(function () {
    $html = (string)ob_get_clean();
    $code = http_response_code();
    if ((is_int($code) && $code >= 500) || str_contains($html, 'Chyba aplikácie')) {
        echo "SMOKE-FATAL: chybová stránka (HTTP $code)\n";
        if (preg_match('/<pre[^>]*>(.*?)<\/pre>/s', $html, $m)) {
            echo 'SMOKE-DETAIL: ' . trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1])))) . "\n";
        }
    }
    echo 'LEN:' . strlen($html) . "\n";
});
require $tmp . '/public/index.php';
RUN);

/* routy */
$idx = (string)file_get_contents($root . '/public/index.php');
preg_match_all("/^\s+'([a-z_]+)'\s+=> \['([a-z_]+\.php)'/m", $idx, $m, PREG_SET_ORDER);
$routes = [];
foreach ($m as $r) {
    $routes[$r[1]] = $r[2];
}
unset($routes['update']);          /* spúšťa aktualizáciu z GitHubu */

$EVIL = "<svg/onload=1>' OR 1=1 -- \u{202E}";
$gets = [
    ['id' => '-1'], ['id' => 'abc'], ['id' => ['1']], ['id' => '99999999999999999999'],
    ['q' => $EVIL, 'type' => 'XX', 'status' => $EVIL, 'from' => "2026\x0001-01", 'to' => '9999-99-99', 'page' => '-5',
     'sort' => '../../x', 'dir' => 'DROP', 'wh' => 'x', 'f' => ['code' => ['x']], 'o' => 'zzz', 'export' => 'xlsx'],
];
$garbage = static function (string $act) use ($EVIL): array {
    $v = ['act' => $act, 'id' => '-1', 'code' => $EVIL, 'name' => str_repeat('Ž', 400), 'quantity' => '1e999', 'qty' => ['5' => '-3', 'x' => ['y']],
          'product_id' => 'abc', 'location_id' => '-7', 'warehouse_id' => '0', 'partner_id' => ['1'], 'note' => "a\0b",
          'date' => '2026-02-30', 'doc_date' => '', 'price' => 'NaN', 'unit_id' => '999999', 'email' => 'x@', 'password' => '',
          'role_id' => '-1', 'perm' => ['x', ['y']], 'item_id' => '-1', 'pick' => 'x', 'sel' => [['a']], 'scope' => ['zzz'],
          'factor' => '0', 'rate' => '-1', 'part_qty' => '1e308', 'max_scanners' => 'abc', 'brand_name' => $EVIL,
          'confirm' => 'x', 'reason' => $EVIL, 'status' => 'XX', 'type' => 'XX', 'level' => '-1', 'sid' => '-1'];
    return $v;
};

$tests = [];
foreach ($routes as $route => $file) {
    foreach ($gets as $g) {
        $tests[] = [$route, $g, 'GET', []];
    }
    $src = (string)@file_get_contents($root . '/pages/' . $file);
    preg_match_all("/\\\$act\s*===\s*'([a-z_0-9]+)'|case\s+'([a-z_0-9]+)'\s*:/", $src, $am, PREG_SET_ORDER);
    $acts = [];
    foreach ($am as $a) {
        $acts[$a[1] !== '' ? $a[1] : $a[2]] = true;
    }
    foreach (array_keys($acts) as $act) {
        $tests[] = [$route, ['id' => '1', 'act' => $act], 'POST', $garbage($act)];
    }
}

/* rozhranie skenera (aplikácia aj skener v prehliadači) – každá akcia s nezmyselným telom */
$apiRunner = $tmp . '/_api_runner.php';
file_put_contents($apiRunner, <<<'RUN'
<?php
[$_, $act, $tmp, $method, $bodyJ] = $argv;
$_GET = ['a' => $act, 'id' => '-1', 'code' => "x' OR 1=1"];
$_SERVER['REQUEST_METHOD'] = $method;
$_SERVER['SCRIPT_NAME'] = '/scan/api.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 WMSAPP/1.0.200 (dev:0123456789abcdef0123456789abcdef; model:test)';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('a', 64);
$_SERVER['HTTP_X_COMPANY'] = '1';
$_SERVER['HTTP_X_WAREHOUSE'] = '1';
$GLOBALS['__wms_body'] = $bodyJ;
chdir($tmp . '/public/scan');
ob_start();
register_shutdown_function(function () {
    $out = (string)ob_get_clean();
    if (http_response_code() >= 500 || ($out !== '' && json_decode($out) === null)) {
        echo 'SMOKE-FATAL: neplatná odpoveď (' . http_response_code() . '): ' . mb_strimwidth(strip_tags($out), 0, 200, '…') . "\n";
    }
    if (getenv('WMS_API_SHOW')) { echo 'OUT:' . mb_strimwidth($out, 0, 160, '…') . "\n"; }
    echo 'LEN:' . strlen($out) . "\n";
});
require $tmp . '/public/scan/api.php';
RUN);
/* api.php číta telo z php://input – v teste ho podstrčíme cez premennú */
$api = (string)file_get_contents($tmp . '/public/scan/api.php');
$api = str_replace("\$raw = (string)file_get_contents('php://input');", "\$raw = (string)(\$GLOBALS['__wms_body'] ?? file_get_contents('php://input'));", $api);
file_put_contents($tmp . '/public/scan/api.php', $api);
preg_match_all("/(?:case\s+'([a-z_]+)'\s*:|\\\$a\s*===\s*'([a-z_]+)')/", $api, $am, PREG_SET_ORDER);
$apiActs = [];
foreach ($am as $x) {
    $apiActs[($x[1] ?? '') !== '' ? $x[1] : $x[2]] = true;
}
unset($apiActs['logout'], $apiActs['release']);
$apiBody = (string)json_encode(['id' => -1, 'code' => $EVIL, 'qty' => 1e308, 'item_id' => 'x', 'token' => ['x'], 'loc' => $EVIL,
    'product_id' => [1], 'location_id' => -5, 'batch' => str_repeat('Ž', 300), 'unit_id' => 'abc', 'force' => 1, 'text' => $EVIL,
    'log' => ['a' => ['b']], 'info' => 7, 'login' => $EVIL, 'password' => '', 'from' => 'x', 'to' => -1, 'si' => -1,
    'name' => $EVIL, 'category_id' => -1, 'kind' => 'XX', 'confirm' => 'x', 'value' => null], JSON_INVALID_UTF8_SUBSTITUTE);


echo str_repeat('=', 74) . "\n TEST OBRAZOVIEK SO ZLÝM VSTUPOM – " . count($routes) . ' obrazoviek, ' . count($tests) . " pokusov\n"
   . str_repeat('=', 74) . "\n";
$fail = 0;
$n = 0;
foreach ($tests as [$route, $get, $method, $post]) {
    $n++;
    $cmd = escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 ' . escapeshellarg($runner) . ' '
         . escapeshellarg($route) . ' ' . escapeshellarg((string)json_encode($get)) . ' ' . escapeshellarg($tmp) . ' '
         . $method . ' ' . escapeshellarg((string)json_encode($post, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    $out = (string)shell_exec($cmd . ' 2>&1');
    if (preg_match('/(Fatal error|Parse error|Warning:|Deprecated:|Uncaught|SMOKE-FATAL|Undefined (variable|array key|index|offset))/i', $out)) {
        $fail++;
        $label = $method . ' ' . $route . ($method === 'POST' ? ' act=' . $post['act'] : ' ' . mb_strimwidth(http_build_query($get), 0, 50, '…'));
        echo "   CHYBA $label\n";
        $seen = [];
        foreach (explode("\n", $out) as $l) {
            $l = trim(strip_tags($l));
            if ($l !== '' && !isset($seen[$l]) && preg_match('/(error|warning|deprecated|undefined|uncaught|SMOKE-)/i', $l)) {
                $seen[$l] = true;
                echo '          ' . mb_strimwidth($l, 0, 260, '…') . "\n";
                if (count($seen) >= 3) {
                    break;
                }
            }
        }
    }
}
echo "\nROZHRANIE SKENERA – " . count($apiActs) . " akcií\n";
foreach (array_keys($apiActs) as $act) {
    foreach (['GET', 'POST'] as $method) {
        $n++;
        $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 ' . escapeshellarg($apiRunner)
             . ' ' . escapeshellarg($act) . ' ' . escapeshellarg($tmp) . ' ' . $method . ' ' . escapeshellarg($apiBody) . ' 2>&1');
        if (getenv('WMS_API_SHOW') && preg_match('/OUT:(.*)/', $out, $om)) {
            echo "   $method $act → {$om[1]}\n";
        }
        if (preg_match('/(Fatal error|Parse error|Warning:|Deprecated:|Uncaught|SMOKE-FATAL|Undefined (variable|array key|index|offset))/i', $out)) {
            $fail++;
            echo "   CHYBA api $method a=$act\n";
            foreach (array_slice(array_values(array_filter(array_map('trim', explode("\n", $out)),
                         static fn($l) => preg_match('/(error|warning|undefined|uncaught|SMOKE-)/i', $l))), 0, 3) as $l) {
                echo '          ' . mb_strimwidth(strip_tags($l), 0, 260, '…') . "\n";
            }
        }
    }
}

echo str_repeat('-', 74) . "\n" . ($fail ? "VÝSLEDOK:  CHYBA – $fail z $n pokusov spadlo\n" : "VÝSLEDOK:  OK – $n pokusov, žiadna obrazovka nespadla\n");
smoke_rm($tmp);
exit($fail ? 1 : 0);
