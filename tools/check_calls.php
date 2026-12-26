<?php
declare(strict_types=1);
/**
 * STATICKÁ KONTROLA VOLANÍ
 *
 * Prejde všetky PHP súbory a pre každé volanie overí:
 *   - funkcia / statická metóda / metóda $this-> existuje (vlastná alebo vstavaná PHP),
 *   - počet argumentov sedí s definíciou (povinné ≤ n ≤ všetky, ak nie je variadická),
 *   - new Trieda(...) – trieda existuje a konštruktor dostane správny počet.
 * Pomenované argumenty a rozbaľovanie (...$x) sa počtom nekontrolujú.
 *
 *   php tools/check_calls.php          (aplikácia)
 *   php tools/check_calls.php portal   (licenčný portál – samostatná aplikácia)
 */
$ROOT = dirname(__DIR__);
$scope = $argv[1] ?? 'app';
$dirs = $scope === 'portal' ? [$ROOT . '/portal'] : [$ROOT . '/src', $ROOT . '/pages', $ROOT . '/public', $ROOT . '/views', $ROOT . '/install'];

$files = [];
foreach ($dirs as $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() === 'php' && !str_contains($f->getPathname(), '/vendor/')) {
            $files[] = $f->getPathname();
        }
    }
}
sort($files);

/* ---------------- 1. definície ---------------- */
$funcs = [];      // name(lower) => [min, max(-1 = variadic), file]
$classes = [];    // class(lower) => ['methods' => [name(lower) => [min,max,static]], 'parent' => ?]
$toks = [];
foreach ($files as $f) {
    $t = token_get_all((string)file_get_contents($f));
    $toks[$f] = $t;
    $n = count($t);
    $cls = null;
    $depth = 0;
    $clsDepth = -1;
    for ($i = 0; $i < $n; $i++) {
        $tk = $t[$i];
        if ($tk === '{' || (is_array($tk) && in_array($tk[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        } elseif ($tk === '}') {
            $depth--;
            if ($cls !== null && $depth === $clsDepth) {
                $cls = null;
            }
        }
        if (!is_array($tk)) {
            continue;
        }
        if (in_array($tk[0], [T_CLASS, T_TRAIT, T_INTERFACE], true)) {
            /* anonymná trieda (new class) sa preskočí */
            $j = $i - 1;
            while ($j >= 0 && is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
                $j--;
            }
            if ($j >= 0 && is_array($t[$j]) && $t[$j][0] === T_NEW) {
                continue;
            }
            $j = $i + 1;
            while (is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (is_array($t[$j]) && $t[$j][0] === T_STRING) {
                $cls = strtolower($t[$j][1]);
                $classes[$cls] ??= ['methods' => [], 'parent' => null, 'file' => $f];
                $clsDepth = $depth;
                /* extends */
                for ($k = $j + 1; $k < $n && $t[$k] !== '{'; $k++) {
                    if (is_array($t[$k]) && $t[$k][0] === T_EXTENDS) {
                        for ($m = $k + 1; $m < $n; $m++) {
                            if (is_array($t[$m]) && in_array($t[$m][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                                $classes[$cls]['parent'] = strtolower(ltrim($t[$m][1], '\\'));
                                break;
                            }
                        }
                    }
                }
            }
        }
        if ($tk[0] === T_FUNCTION) {
            $j = $i + 1;
            while (is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if ($t[$j] === '&') {
                $j++;
                while (is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
                    $j++;
                }
            }
            if (!is_array($t[$j]) || $t[$j][0] !== T_STRING) {
                continue;   // closure
            }
            $name = strtolower($t[$j][1]);
            /* parametre */
            $k = $j + 1;
            while ($t[$k] !== '(') {
                $k++;
            }
            $lvl = 0;
            $params = 0;
            $req = 0;
            $variadic = false;
            $cur = ['has' => false, 'def' => false, 'var' => false];
            for ($k2 = $k; $k2 < $n; $k2++) {
                $x = $t[$k2];
                if ($x === '(' || $x === '[') {
                    $lvl++;
                    if ($lvl === 1 && $x === '(') {
                        continue;
                    }
                } elseif ($x === ')' || $x === ']') {
                    $lvl--;
                    if ($lvl === 0) {
                        if ($cur['has']) {
                            $params++;
                            if (!$cur['def'] && !$cur['var']) {
                                $req++;
                            }
                            $variadic = $variadic || $cur['var'];
                        }
                        break;
                    }
                }
                if ($lvl === 1) {
                    if ($x === ',') {
                        if ($cur['has']) {
                            $params++;
                            if (!$cur['def'] && !$cur['var']) {
                                $req++;
                            }
                            $variadic = $variadic || $cur['var'];
                        }
                        $cur = ['has' => false, 'def' => false, 'var' => false];
                    } elseif (is_array($x) && $x[0] === T_VARIABLE) {
                        $cur['has'] = true;
                    } elseif ($x === '=') {
                        $cur['def'] = true;
                    } elseif (is_array($x) && $x[0] === T_ELLIPSIS) {
                        $cur['var'] = true;
                    }
                }
            }
            $static = false;
            for ($b = $i - 1; $b >= max(0, $i - 8); $b--) {
                if (is_array($t[$b]) && $t[$b][0] === T_STATIC) {
                    $static = true;
                }
                if ($t[$b] === ';' || $t[$b] === '{' || $t[$b] === '}') {
                    break;
                }
            }
            $def = [$req, $variadic ? -1 : $params, $f, $static];
            if ($cls !== null && $depth === $clsDepth + 1) {
                $classes[$cls]['methods'][$name] = $def;
            } elseif ($cls === null) {
                $funcs[$name] ??= $def;
            }
        }
    }
}

/* ---------------- 2. volania ---------------- */
$errors = [];
$checked = 0;
$argCount = static function (array $t, int $open, int $n): array {
    $lvl = 0;
    $args = 0;
    $any = false;
    $named = false;
    $spread = false;
    for ($k = $open; $k < $n; $k++) {
        $x = $t[$k];
        if ($x === '(' || $x === '[' || $x === '{' || (is_array($x) && in_array($x[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $lvl++;
            if ($lvl === 1) {
                continue;
            }
        } elseif ($x === ')' || $x === ']' || $x === '}') {
            $lvl--;
            if ($lvl === 0) {
                return [$any ? $args + 1 : 0, $named, $spread];
            }
        }
        if ($lvl === 1) {
            if ($x === ',') {
                /* koncová čiarka f(a, b,) sa nepočíta */
                $m = $k + 1;
                while (is_array($t[$m]) && in_array($t[$m][0], [T_WHITESPACE, T_COMMENT], true)) {
                    $m++;
                }
                if ($t[$m] !== ')') {
                    $args++;
                }
            } elseif (!(is_array($x) && in_array($x[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                $any = true;
                if (is_array($x) && $x[0] === T_ELLIPSIS) {
                    $spread = true;
                }
                if ($x === ':' ) {
                    $named = true;     /* aj ternárny ?: – vtedy radšej nekontrolovať */
                }
            }
        }
    }
    return [$args, true, true];
};
$findMethod = static function (string $cls, string $m) use (&$classes): ?array {
    $guard = 0;
    while ($cls !== '' && isset($classes[$cls]) && $guard++ < 10) {
        if (isset($classes[$cls]['methods'][$m])) {
            return $classes[$cls]['methods'][$m];
        }
        $cls = (string)$classes[$cls]['parent'];
    }
    return null;
};
$report = static function (string $f, int $line, string $msg) use (&$errors, $ROOT): void {
    $errors[] = str_replace($ROOT . '/', '', $f) . ':' . $line . '  ' . $msg;
};
$checkCount = static function (string $f, int $line, string $what, array $def, array $ac) use ($report): void {
    [$cnt, $named, $spread] = $ac;
    if ($named || $spread) {
        return;
    }
    [$min, $max] = $def;
    if ($cnt < $min || ($max >= 0 && $cnt > $max)) {
        $report($f, $line, "$what: $cnt argumentov, očakáva " . ($max < 0 ? "aspoň $min" : ($min === $max ? (string)$min : "{$min}–{$max}")));
    }
};

foreach ($toks as $f => $t) {
    $n = count($t);
    $cls = null;
    $depth = 0;
    $clsDepth = -1;
    for ($i = 0; $i < $n; $i++) {
        $tk = $t[$i];
        if ($tk === '{' || (is_array($tk) && in_array($tk[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        } elseif ($tk === '}') {
            $depth--;
            if ($cls !== null && $depth === $clsDepth) {
                $cls = null;
            }
        }
        if (!is_array($tk)) {
            continue;
        }
        if ($tk[0] === T_CLASS) {
            $j = $i + 1;
            while (is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (is_array($t[$j]) && $t[$j][0] === T_STRING) {
                $cls = strtolower($t[$j][1]);
                $clsDepth = $depth;
            }
        }
        $isName = in_array($tk[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true);
        if (!$isName) {
            continue;
        }
        /* nasledujúci token */
        $j = $i + 1;
        while ($j < $n && is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if ($j >= $n || $t[$j] !== '(') {
            /* Trieda::metoda( */
            if ($j < $n && is_array($t[$j]) && $t[$j][0] === T_DOUBLE_COLON) {
                $k = $j + 1;
                while (is_array($t[$k]) && $t[$k][0] === T_WHITESPACE) {
                    $k++;
                }
                $m = $k + 1;
                while ($m < $n && is_array($t[$m]) && $t[$m][0] === T_WHITESPACE) {
                    $m++;
                }
                if (is_array($t[$k]) && $t[$k][0] === T_STRING && $t[$m] === '(') {
                    $c = strtolower(ltrim($tk[1], '\\'));
                    if (in_array($c, ['self', 'static'], true)) {
                        $c = (string)$cls;
                    } elseif ($c === 'parent') {
                        $c = (string)($classes[(string)$cls]['parent'] ?? '');
                    }
                    $meth = strtolower($t[$k][1]);
                    $checked++;
                    if (isset($classes[$c])) {
                        $def = $findMethod($c, $meth);
                        if ($def === null) {
                            if (!$findMethod($c, '__callstatic')) {
                                $report($f, $tk[2], "neexistujúca metóda {$tk[1]}::{$t[$k][1]}()");
                            }
                        } else {
                            $checkCount($f, $tk[2], "{$tk[1]}::{$t[$k][1]}()", $def, $argCount($t, $m, $n));
                        }
                    } elseif (class_exists($c) || interface_exists($c)) {
                        if (!method_exists($c, $meth)) {
                            $report($f, $tk[2], "neexistujúca metóda {$tk[1]}::{$t[$k][1]}()");
                        }
                    } elseif ($c !== '') {
                        $report($f, $tk[2], "neznáma trieda {$tk[1]}");
                    }
                }
            }
            continue;
        }
        /* predchádzajúci token */
        $p = $i - 1;
        while ($p >= 0 && is_array($t[$p]) && $t[$p][0] === T_WHITESPACE) {
            $p--;
        }
        $prev = $t[$p] ?? null;
        if (is_array($prev) && in_array($prev[0], [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST], true)) {
            /* $this->metoda( */
            if (is_array($prev) && $prev[0] === T_OBJECT_OPERATOR && $cls !== null) {
                $q = $p - 1;
                while ($q >= 0 && is_array($t[$q]) && $t[$q][0] === T_WHITESPACE) {
                    $q--;
                }
                if (is_array($t[$q]) && $t[$q][0] === T_VARIABLE && $t[$q][1] === '$this') {
                    $checked++;
                    $def = $findMethod($cls, strtolower($tk[1]));
                    if ($def === null && !$findMethod($cls, '__call')) {
                        $report($f, $tk[2], "neexistujúca metóda \$this->{$tk[1]}()");
                    } elseif ($def !== null) {
                        $checkCount($f, $tk[2], "\$this->{$tk[1]}()", $def, $argCount($t, $j, $n));
                    }
                }
            }
            continue;
        }
        if (is_array($prev) && $prev[0] === T_NEW) {
            $c = strtolower(ltrim($tk[1], '\\'));
            $checked++;
            if (isset($classes[$c])) {
                $def = $findMethod($c, '__construct');
                if ($def !== null) {
                    $checkCount($f, $tk[2], "new {$tk[1]}()", $def, $argCount($t, $j, $n));
                }
            } elseif (!class_exists($c)) {
                $report($f, $tk[2], "neznáma trieda new {$tk[1]}");
            }
            continue;
        }
        $name = strtolower(ltrim($tk[1], '\\'));
        if (in_array($name, ['isset', 'empty', 'unset', 'list', 'array', 'exit', 'die', 'eval', 'match', 'fn', 'echo', 'print',
                             'include', 'require', 'include_once', 'require_once', 'declare', 'self', 'static', 'parent'], true)) {
            continue;
        }
        $checked++;
        if (isset($funcs[$name])) {
            $checkCount($f, $tk[2], $tk[1] . '()', $funcs[$name], $argCount($t, $j, $n));
        } elseif (function_exists($name)) {
            $rf = new ReflectionFunction($name);
            $max = $rf->isVariadic() ? -1 : $rf->getNumberOfParameters();
            $checkCount($f, $tk[2], $tk[1] . '()', [$rf->getNumberOfRequiredParameters(), $max], $argCount($t, $j, $n));
        } elseif (!in_array($name, ['http_get_last_response_headers', 'fastcgi_finish_request', 'getallheaders', 'opcache_reset', 'apcu_fetch',
                                    'apcu_store', 'sodium_crypto_secretbox'], true)) {
            $report($f, $tk[2], "neznáma funkcia {$tk[1]}()");
        }
    }
}

echo str_repeat('=', 74) . "\n KONTROLA VOLANÍ ($scope): " . count($files) . " súborov, " . count($funcs) . ' funkcií, '
   . count($classes) . " tried, $checked volaní\n" . str_repeat('=', 74) . "\n";
foreach (array_unique($errors) as $e) {
    echo "  ✗ $e\n";
}
echo str_repeat('-', 74) . "\n" . ($errors ? 'VÝSLEDOK:  CHYBA – ' . count(array_unique($errors)) . " nálezov\n" : "VÝSLEDOK:  OK – všetky volania sedia\n");
exit($errors ? 1 : 0);
