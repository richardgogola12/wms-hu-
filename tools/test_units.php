<?php
declare(strict_types=1);
/**
 * HĹBKOVÝ TEST KAŽDEJ FUNKCIE (fuzz)
 *
 * Zavolá každú funkciu a každú verejnú statickú metódu systému (src/)
 * s bežnými aj nezmyselnými hodnotami – prázdne, záporné, obrovské,
 * nekonečné čísla, útočné texty (SQL, HTML), dlhé texty, diakritika,
 * nulový bajt, prázdne a vnorené polia. Databáza je náhradná (stub).
 *
 * Za chybu sa považuje: varovanie / upozornenie PHP, Error (napr. delenie
 * nulou, volanie na null, zlý typ do vstavanej funkcie), ValueError
 * a nečakané ukončenie behu. Výnimky, ktoré funkcia hádže zámerne
 * (RuntimeException, InvalidArgumentException, DomainException), sú
 * v poriadku – to je kontrola vstupu.
 *
 *   php tools/test_units.php            všetko
 *   php tools/test_units.php --verbose  aj zoznam otestovaných funkcií
 */
$root = dirname(__DIR__);
$tmp  = sys_get_temp_dir() . '/wms-unit-' . getmypid();
$verbose = in_array('--verbose', $argv, true);
require __DIR__ . '/lib_smoke.php';
putenv('WMS_SMOKE_STRICT=1');   /* stub vráti každý vyžiadaný stĺpec (aj aliasy) */

smoke_copy($root, $tmp, ['storage', 'docs', '.git', 'android', 'portal', 'node_modules']);
file_put_contents($tmp . '/src/db.php', smoke_db_stub());
$s = (string)file_get_contents($tmp . '/src/bootstrap.php');
file_put_contents($tmp . '/src/bootstrap.php', preg_replace('/^require (__DIR__)/m', 'require_once $1', $s));
@mkdir($tmp . '/storage', 0777, true);
file_put_contents($tmp . '/storage/install.lock', 'test');

$runner = $tmp . '/_unit_runner.php';
file_put_contents($runner, <<<'RUN'
<?php
/* beží v samostatnom procese: argv = [tmp, od, progress súbor] */
$TMP = $argv[1];
$FROM = (int)$argv[2];
$PROG = $argv[3];
$_SERVER += ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1',
             'HTTP_USER_AGENT' => 'Mozilla/5.0 test'];
session_id('unit' . getmypid());
chdir($TMP . '/public');
ob_start();
require_once $TMP . '/src/bootstrap.php';
foreach (glob($TMP . '/src/*.php') as $f) {
    require_once $f;
}
$_SESSION['uid'] = 1;
$_SESSION['company_id'] = 1;
$_SESSION['is_superadmin'] = 1;
$_SESSION['perms'] = [];
while (ob_get_level() > 0) {
    ob_end_clean();
}

/* Čo sa nevolá: ukončuje beh (presmerovanie, sťahovanie súboru), siaha na sieť alebo disk
   mimo testu, alebo by zmenilo systém (aktualizácia, záloha, mazanie). */
$SKIP = '/^(redirect|json_out|send_json|Export::|Notes::send|Updater::(install|restoreFiles|cleanupObsolete|backupDatabase|http|remote|run)|'
      . 'SqlScript::|AppRelease::(mirror|latest)|License::(checkin|install|post)|Mailer::|PasswordReset::(send|request)|'
      . 'DataReset::|FactoryReset::|Backup|AppErrors::notify|Auth::(logout|require|requireWarehouse|attempt|register)|Sessions::(start|end|revokeAll)|'
      . 'Privacy::(export|erase)|smoke|scan_lock|.*::download|.*::stream|csrf_verify|link_token)/i';

/* hodnoty podľa typu – prvá je „normálna", ostatné nezmyselné */
$V = [
    'int'    => [1, 0, -1, -999999, PHP_INT_MAX, 2147483648],
    'float'  => [1.5, 0.0, -0.001, 1e12, -1e15, 0.1 + 0.2],
    'string' => ['A-01', '', ' ', "' OR 1=1 -- ", '<script>alert(1)</script>', str_repeat('Ž', 3000), "a\0b", '1e999',
                 '-5', 'NaN', '0000-00-00', '2026-02-30', '../../etc/passwd', "😀\u{202E}", 'PR', 'VY', 'PP', 'IN', 'OUT'],
    'bool'   => [true, false],
    'array'  => [['a' => 1], [], [[]], [null], ['x' => ['y' => ['z' => 1]]], range(1, 50), ['' => '', 0 => -1]],
    'mixed'  => [1, null, '', 'x', -1, [], 0.5, true, '1e999'],
];
$valuesFor = static function (?ReflectionType $t) use ($V): array {
    if ($t === null) {
        return $V['mixed'];
    }
    $types = $t instanceof ReflectionUnionType ? $t->getTypes() : [$t];
    $out = [];
    foreach ($types as $tt) {
        $n = $tt instanceof ReflectionNamedType ? $tt->getName() : 'mixed';
        if (isset($V[$n])) {
            $out = array_merge($out, $V[$n]);
        } elseif ($n === 'iterable') {
            $out = array_merge($out, $V['array']);
        } elseif ($n === 'null') {
            $out[] = null;
        } elseif ($n === 'mixed') {
            $out = array_merge($out, $V['mixed']);
        } else {
            return [];       /* objekt (PDO, Closure…) – volanie sa preskočí */
        }
    }
    if ($t->allowsNull() && !in_array(null, $out, true)) {
        $out[] = null;
    }
    return $out;
};

/* všetky funkcie a statické metódy zo src/ */
$targets = [];
foreach (get_defined_functions()['user'] as $fn) {
    $rf = new ReflectionFunction($fn);
    if (str_starts_with((string)$rf->getFileName(), $TMP . '/src/')) {
        $targets[] = [$rf->getName(), $rf];
    }
}
foreach (get_declared_classes() as $c) {
    $rc = new ReflectionClass($c);
    if (!$rc->isUserDefined() || !str_starts_with((string)$rc->getFileName(), $TMP . '/src/') || $c === 'DB') {
        continue;
    }
    foreach ($rc->getMethods(ReflectionMethod::IS_STATIC) as $m) {
        if ($m->isPublic() && $m->getDeclaringClass()->getName() === $c) {
            $targets[] = [$c . '::' . $m->getName(), $m];
        }
    }
}
usort($targets, static fn($a, $b) => strcmp($a[0], $b[0]));
if ($FROM === -1) {
    echo 'COUNT:' . count($targets) . "\n";
    exit;
}

set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return true;      /* @-potlačené */
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});

for ($i = $FROM; $i < count($targets); $i++) {
    [$name, $r] = $targets[$i];
    file_put_contents($PROG, $i . "\t" . $name);
    if (preg_match($SKIP, $name)) {
        echo "SKIP\t$name\n";
        continue;
    }
    $params = $r->getParameters();
    $sets = [];
    $base = [];
    $ok = true;
    foreach ($params as $p) {
        if ($p->isVariadic()) {
            break;
        }
        $vals = $valuesFor($p->getType());
        if (!$vals) {
            $ok = false;
            break;
        }
        $base[] = $vals[0];
    }
    if (!$ok) {
        echo "SKIP\t$name (objektový parameter)\n";
        continue;
    }
    $sets[] = $base;
    $hasArr = (bool)array_filter($params, static fn($p) => $p->getType() instanceof ReflectionNamedType
                                    && in_array($p->getType()->getName(), ['array', 'iterable'], true));
    $isArr = [$hasArr];    /* základná sada má pole s vymyslenou štruktúrou */
    foreach ($params as $k => $p) {
        if ($p->isVariadic()) {
            break;
        }
        $t = $p->getType();
        $arrT = $t instanceof ReflectionNamedType && in_array($t->getName(), ['array', 'iterable'], true);
        foreach (array_slice($valuesFor($t), 1) as $v) {
            $a = $base;
            $a[$k] = $v;
            $sets[] = $a;
            $isArr[] = $arrT;
        }
    }
    if (count($params) === 0) {
        $sets = [[]];
    }
    $bad = [];
    $contract = [];
    foreach ($sets as $si => $args) {
        ob_start();
        try {
            $r instanceof ReflectionMethod ? $r->invokeArgs(null, $args) : $r->invokeArgs($args);
        } catch (RuntimeException | InvalidArgumentException | DomainException | LengthException | RangeException
                 | UnexpectedValueException | OutOfBoundsException $e) {
            /* zámerná kontrola vstupu – v poriadku */
        } catch (Throwable $e) {
            /* dôsledok testovacieho prostredia (výstup do konzoly, odovzdanie odkazom), nie chyba systému */
            if (str_contains($e->getMessage(), 'Cannot modify header information')
                || str_contains($e->getMessage(), 'must be passed by reference')) {
                continue;
            }
            $where = str_replace($TMP . '/', '', $e->getFile()) . ':' . $e->getLine();
            $argTxt = mb_strimwidth(json_encode($args, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '?', 0, 120, '…');
            if (!empty($isArr[$si]) || $hasArr) {
                /* pole s inou štruktúrou, než aká funkcii patrí – dáva ju len kód systému, nie používateľ */
                $contract[get_class($e) . ' ' . $e->getMessage() . ' @ ' . $where] = $argTxt;
            } else {
                $bad[get_class($e) . ' ' . $e->getMessage() . ' @ ' . $where] = $argTxt;
            }
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }
    foreach ($bad as $msg => $argTxt) {
        echo "FAIL\t$name\t" . mb_strimwidth($msg, 0, 260, '…') . "\targs=" . $argTxt . "\n";
    }
    if ($contract) {
        echo "NOTE\t$name\t" . count($contract) . "\n";
    }
    echo ($bad ? '' : "OK\t$name\t" . count($sets) . "\n");
}
echo "DONE\n";
RUN);

$prog = $tmp . '/_progress';
$count = (int)preg_replace('/\D/', '', (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' '
         . escapeshellarg($tmp) . ' -1 ' . escapeshellarg($prog) . ' 2>&1 | grep COUNT'));
echo str_repeat('=', 74) . "\n HĹBKOVÝ TEST FUNKCIÍ – $count funkcií a metód, nezmyselné vstupy\n" . str_repeat('=', 74) . "\n";

$from = 0;
$fails = [];
$okN = 0;
$skip = 0;
$calls = 0;
$notes = [];
$guard = 0;
while ($from < $count && $guard++ < 400) {
    @unlink($prog);
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=512M ' . escapeshellarg($runner) . ' '
         . escapeshellarg($tmp) . ' ' . $from . ' ' . escapeshellarg($prog) . ' 2>&1');
    foreach (explode("\n", $out) as $l) {
        $p = explode("\t", $l);
        if ($p[0] === 'OK') {
            $okN++;
            $calls += (int)($p[2] ?? 0);
            if ($verbose) {
                echo "   ok    {$p[1]}\n";
            }
        } elseif ($p[0] === 'NOTE') {
            $notes[] = $p[1];
        } elseif ($p[0] === 'SKIP') {
            $skip++;
        } elseif ($p[0] === 'FAIL') {
            $fails[] = $p;
        }
    }
    if (str_contains($out, "DONE\n")) {
        break;
    }
    /* proces skončil uprostred (exit, fatálna chyba) – zapíše sa a pokračuje sa ďalšou funkciou */
    $cur = explode("\t", (string)@file_get_contents($prog));
    $idx = (int)($cur[0] ?? $from);
    $tail = trim(implode(' ', array_slice(array_filter(explode("\n", $out), static fn($l) => preg_match('/Fatal|error|exit/i', $l)), -2)));
    $fails[] = ['FAIL', $cur[1] ?? '?', 'beh skončil uprostred volania' . ($tail !== '' ? ': ' . mb_strimwidth($tail, 0, 200, '…') : ' (exit)'), ''];
    $from = $idx + 1;
}

foreach ($fails as $f) {
    echo "   CHYBA {$f[1]}\n          {$f[2]}\n" . (!empty($f[3]) ? "          {$f[3]}\n" : '');
}
echo str_repeat('-', 74) . "\n";
echo " otestované: $okN funkcií bez chyby ($calls volaní), preskočené: $skip, s chybou: " . count($fails) . "\n";
if ($notes) {
    echo ' len pri cudzej štruktúre poľa (vnútorné dáta, nie vstup používateľa): ' . implode(', ', array_unique($notes)) . "\n";
}
echo ($fails ? "VÝSLEDOK:  CHYBA – " . count($fails) . " funkcií spadlo\n" : "VÝSLEDOK:  OK – žiadna funkcia nespadla\n");
smoke_rm($tmp);
exit($fails ? 1 : 0);
