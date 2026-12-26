<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   /* len z príkazového riadka */
/**
 * Dymový test kancelárskej časti – vykreslí každú stránku bez databázy.
 *
 * Funguje rovnako ako tools/smoke_scan.php: urobí dočasnú kópiu projektu,
 * nahradí v nej triedu DB náhradou vracajúcou vymyslené riadky a potom
 * každú obrazovku skutočne vykreslí. Odhalí preklepy v názvoch stĺpcov,
 * chýbajúce premenné a volania neexistujúcich funkcií – teda presne to,
 * čo kontrola zdrojového kódu nevidí.
 *
 *     php tools/smoke_app.php            spustí všetko (prísny režim)
 *     php tools/smoke_app.php --lax      stub vracia všetky stĺpce
 *     php tools/smoke_app.php --keep     ponechá dočasnú kópiu
 *     php tools/smoke_app.php --dump     uloží HTML stránok do kópie
 *
 * V prísnom režime náhradná databáza vráti len tie stĺpce, ktoré si dotaz
 * vyžiadal – `SELECT t.*` sa rozbalí podľa tools/sql/schema.sql. Odhalí to
 * stránky, ktoré čítajú stĺpec, čo v dotaze nie je.
 */

$root = dirname(__DIR__);
$tmp  = sys_get_temp_dir() . '/wms-app-' . getmypid();
$keep = in_array('--keep', $argv, true);
$dump = in_array('--dump', $argv, true);

/* Prísny režim: náhradná databáza vráti len tie stĺpce, ktoré si dotaz
   naozaj vyžiadal. Bez neho vracia každý známy stĺpec a zakryje tým
   chybu „stránka číta stĺpec, ktorý v SELECT nie je" – v ostrej
   databáze by to bola hláška uprostred obrazovky. Vypína sa --lax. */
$lax = in_array('--lax', $argv, true);
putenv('WMS_SMOKE_STRICT=' . ($lax ? '0' : '1'));

echo "==========================================================================\n";
echo " DYMOVÝ TEST KANCELÁRSKEJ ČASTI (bez databázy)\n";
echo ' Režim: ' . ($lax ? "mierny (stub vracia všetky stĺpce)\n"
                        : "prísny (stub vracia len vyžiadané stĺpce)\n");
echo "==========================================================================\n";

require __DIR__ . '/lib_smoke.php';

smoke_copy($root, $tmp, ['storage', 'docs', '.git']);
file_put_contents($tmp . '/src/db.php', smoke_db_stub());
foreach (['/src/bootstrap.php'] as $f) {
    $s = (string)file_get_contents($tmp . $f);
    file_put_contents($tmp . $f, preg_replace('/^require (__DIR__)/m', 'require_once $1', $s));
}

$pages = [
    ['dashboard', []],
    ['products', []],
    ['products', ['a' => 'edit', 'id' => 1]],
    ['product_card', ['id' => 1]],
    ['categories', []],
    ['units', []],
    ['units', ['edit' => 1]],
    ['currencies', []],
    ['currencies', ['cur' => 1]],
    ['currencies', ['edit' => 1]],
    ['pricelevels', []],
    ['pricelevels', ['edit' => 1]],
    ['partners', []],
    ['warehouses', []],
    ['locations', []],
    ['relocate', []],
    ['location_labels', []],
    ['product_labels', []],
    ['documents', []],
    ['documents', ['type' => 'PR']],
    ['documents', ['type' => 'VY']],
    ['document_form', ['type' => 'PR']],
    /* Vratky majú vlastný typ dokladu a vlastný smer – keď sa niečo
       pokazí len im, na príjemke sa to neukáže. */
    ['document_form', ['type' => 'VO']],
    ['document_form', ['type' => 'VD']],
    ['documents',     ['type' => 'VO']],
    ['documents',     ['type' => 'VD']],
    ['document_view', ['id' => 1]],
    ['stock', []],
    ['movements', []],
    ['inventory', []],
    ['inventory_form', ['id' => 1]],
    ['orders', []],
    ['order_form', []],
    ['order_view', ['id' => 1]],
    ['order_print', ['id' => 1]],
    ['sales', []],
    ['sales_form', []],
    ['sales_form', ['id' => 1]],
    ['sales_view', ['id' => 1]],
    ['sales_print', ['id' => 1]],
    ['waves', []],
    ['waves', ['a' => 'new']],
    ['waves', ['a' => 'view', 'id' => 1]],
    ['wave_print', ['id' => 1]],
    ['errors', []],
    ['shipments', []],
    ['shipments', ['a' => 'new']],
    ['shipment_view', ['id' => 1]],
    ['shipment_print', ['id' => 1]],
    ['carriers', []],
    ['carriers', ['id' => 1]],
    ['kits', []],
    ['kits', ['product' => 1]],
    ['serials', []],
    ['serials', ['q' => 'SN00123']],
    ['serials_item', ['item' => 1]],
    ['claims', []],
    ['claims', ['a' => 'new']],
    ['claim_view', ['id' => 1]],
    ['blocked', []],
    ['blocked', ['a' => 'new']],
    ['pallets', []],
    ['pallets', ['a' => 'view', 'id' => 1]],
    ['pallet_label', ['id' => 1]],
    ['accounting', []],
    /* Exporty zostavujú vlastné dotazy – rozpis po položkách dokonca
       pripája ďalšie tabuľky. Práve tam sa JOIN raz dostal za WHERE. */
    ['documents',  ['export' => 'xlsx']],
    ['documents',  ['export' => 'xlsx', 'detail' => '1']],
    ['documents',  ['export' => 'xlsx', 'type' => 'PR', 'detail' => '1']],
    ['products',   ['export' => 'xlsx']],
    ['stock',      ['export' => 'xlsx']],
    ['movements',  ['export' => 'xlsx']],
    ['orders',     ['export' => 'xlsx']],
    ['shipments',  ['a' => 'export']],
    ['movements',  ['export' => 'xlsx']],
    ['orders',     ['export' => 'xlsx']],
    ['reports',    ['export' => 'xlsx', 'r' => 'valuation']],
    /* útržky do modálnych okien – tá istá stránka bez hlavičky */
    ['products', ['a' => 'edit', 'id' => 1, 'frag' => 1]],
    ['partners', ['a' => 'new', 'frag' => 1]],
    ['categories', ['edit' => 1, 'frag' => 1]],
    ['locations', ['edit' => 1, 'frag' => 1]],
    ['reports', ['r' => 'capacity']],
    ['reports', []],
    ['reports', ['r' => 'valuation']],
    ['reports', ['r' => 'lowstock']],
    ['reports', ['r' => 'abc']],
    ['import', []],
    ['users', []],
    ['roles', []],
    ['company', []],
    ['series', []],
    ['audit', []],
    ['integrity', []],
    ['data_reset', []],
    ['license', []],
    ['sessions', []],
    ['sessions', ['all' => '1']],
    ['profile', []],
    ['update', []],
    ['scanners', []],
    ['inventory_print', ['id' => 1, 't' => 'count']],
    ['inventory_print', ['id' => 1, 't' => 'result']],
    ['guide', []],
    ['prirucka', []],
];

$fail = 0;
foreach ($pages as [$p, $q]) {
    $fail += smoke_run_app($tmp, $p, $q, $dump) ? 0 : 1;
}

/* ---------------------------------------------------------------------
   Zoznamy s filtrom na každom stĺpci

   Filter stĺpca pridáva do dotazu vlastné podmienky aj parametre. Keď
   ich stránka pošle aj do ďalšieho dotazu (súčet, počet, export), ostrá
   databáza spadne – a bez filtra sa to neukáže. Preto sa každá stránka
   vykreslí ešte raz so zapnutým filtrom na všetkých stĺpcoch naraz.
   --------------------------------------------------------------------- */
echo "\nZOZNAMY S FILTROM NA KAŽDOM STĹPCI\n";
$g = (string)file_get_contents($tmp . '/src/gridquery.php');
$g = str_replace('$this->read($input ?? $_GET);',
    '$this->read($input ?? (getenv(\'WMS_SMOKE_ALLF\') === \'1\' ? self::smokeAll($this->cols) : $_GET));', $g);
$g = preg_replace('/\}\s*$/', <<<'GQ'

    /** Dymový test: filter na každý stĺpec podľa typu. */
    private static function smokeAll(array $cols): array
    {
        $f = $o = [];
        foreach ($cols as $k => $c) {
            switch ($c['type']) {
                case 'number': $f[$k] = '1'; $o[$k] = 'eq'; break;
                case 'date':   $f[$k] = '2026-01-01'; $o[$k] = 'eq'; break;
                case 'enum':   $f[$k] = (string)array_key_first((array)$c['enum']); $o[$k] = 'eq'; break;
                default:       $f[$k] = 'x'; $o[$k] = 'eq';
            }
        }
        return ['f' => $f, 'o' => $o] + $_GET;
    }
}
GQ, $g, 1);
file_put_contents($tmp . '/src/gridquery.php', $g);
putenv('WMS_SMOKE_ALLF=1');
$seenPage = [];
foreach ($pages as [$p, $q]) {
    $fail += smoke_run_app($tmp, $p, $q, false) ? 0 : 1;
}
putenv('WMS_SMOKE_ALLF=0');

/* ---------------------------------------------------------------------
   Opakovaný :parameter v dotaze

   Pripojenie beží bez napodobňovania príkazov, kde PDO ten istý
   pomenovaný parameter dvakrát neznesie („Invalid parameter number").
   DB::q() to preto rozpisuje samo. Keby sa to pokazilo, prejavilo by sa
   to až na obrazovke, kde taký dotaz je – preto sa to overuje tu.
   --------------------------------------------------------------------- */
echo "\nOPAKOVANÝ :PARAMETER V DOTAZE\n";
$pfail = 0;
$pfile = $tmp . '/_param_test.php';
/* Pozor: v kópii je `src/db.php` prepísaný náhradou pre dymový test,
   preto sa berie skutočný súbor z projektu. */
file_put_contents($pfile, "<?php require " . var_export($root . '/src/db.php', true) . ";\n" . <<<'PT'
$m = new ReflectionMethod('DB', 'uniqueParams');
$m->setAccessible(true);
$pripady = [
    ['SELECT * FROM t WHERE a <= :d AND (b IS NULL OR b >= :d)', ['d' => 1]],
    ['SELECT * FROM t WHERE a = :a AND b = :b',                  ['a' => 1, 'b' => 2]],
    ["SELECT * FROM t WHERE x = :d OR n = ':d' OR y = :d",        ['d' => 1]],
    ["SELECT :d, /* :d */ c FROM t WHERE z = :d",                 ['d' => 1]],
];
foreach ($pripady as $i => [$sql, $par]) {
    [$s2, $p2] = $m->invoke(null, $sql, $par);
    echo $i, '|', preg_replace('/\s+/', ' ', $s2), '|', implode(',', array_keys($p2)), "\n";
}
PT);
$pout = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($pfile) . ' 2>&1');
$pwant = [
    'rozpísaný druhý výskyt'
        => "0|SELECT * FROM t WHERE a <= :d AND (b IS NULL OR b >= :d_r2)|d,d_r2",
    'dotaz bez opakovania zostane nedotknutý'
        => "1|SELECT * FROM t WHERE a = :a AND b = :b|a,b",
    'dvojbodka v reťazci nie je parameter'
        => "2|SELECT * FROM t WHERE x = :d OR n = ':d' OR y = :d_r2|d,d_r2",
    'dvojbodka v komentári nie je parameter'
        => "3|SELECT :d, /* :d */ c FROM t WHERE z = :d_r2|d,d_r2",
];
foreach ($pwant as $co => $riadok) {
    if (!str_contains($pout, $riadok)) {
        echo "   CHYBA  $co\n";
        $pfail++;
    }
}
if ($pfail === 0) {
    echo "   OK    opakovaný parameter sa rozpíše, ostatné dotazy zostanú nedotknuté\n";
}
$fail += $pfail;

/* ---------------------------------------------------------------------
   Export do Excelu

   Zošit sa skladá ručne z XML a chybu v ňom Excel neohlási vetou, ale
   hláškou „súbor je poškodený" – a to až u používateľa. Preto sa tu
   jeden vyrobí a hneď aj rozoberie: musí mať všetky časti, hlavičku,
   čísla ako čísla a dátum ako dátum.
   --------------------------------------------------------------------- */
echo "\nEXPORT DO EXCELU\n";
$xfail = 0;
$xout  = $tmp . '/_export_test.xlsx';

$cmd = escapeshellarg(PHP_BINARY) . ' -r '
     . escapeshellarg(
         'require ' . var_export($tmp . '/src/export.php', true) . ';'
       . 'function h($s){return $s;} function fmt_date($s){return $s;}'
       . 'function fmt_datetime($s){return $s;} function url($p,$q=[]){return "";}'
       . 'Export::xlsx("t",["Kód","Počet","Cena","Dátum","Čas"],'
       . '[["A-001",12,3.45,"2026-03-01","2026-03-01 14:22:05"]]);'
     ) . ' > ' . escapeshellarg($xout) . ' 2>/dev/null';
shell_exec($cmd);

if (!is_file($xout) || filesize($xout) < 500) {
    echo "   CHYBA  zošit sa nevyrobil\n";
    $xfail++;
} else {
    $zip  = new ZipArchive();
    $need = ['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml',
             'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'];
    if ($zip->open($xout) !== true) {
        echo "   CHYBA  zošit sa nedá otvoriť ako ZIP\n";
        $xfail++;
    } else {
        foreach ($need as $part) {
            if ($zip->locateName($part) === false) {
                echo "   CHYBA  v zošite chýba $part\n";
                $xfail++;
            }
        }
        $sheet = (string)$zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        /* XML musí byť platné – inak Excel súbor odmietne celý. */
        $prev = libxml_use_internal_errors(true);
        if (simplexml_load_string($sheet) === false) {
            echo "   CHYBA  hárok nie je platné XML\n";
            $xfail++;
        }
        libxml_use_internal_errors($prev);

        $overit = [
            'hlavička je textom'      => '<c r="A1" s="1" t="inlineStr">',
            'celé číslo je číslom'    => '<c r="B2"><v>12</v></c>',
            'desatinné je číslom'     => '<c r="C2" s="4"><v>3.45</v></c>',
            'dátum má štýl dátumu'    => '<c r="D2" s="2">',
            'dátum s časom má svoj štýl' => '<c r="E2" s="3">',
            'zapnutý filter'          => '<autoFilter',
            'zamrznutá hlavička'      => 'state="frozen"',
        ];
        foreach ($overit as $co => $kus) {
            if (!str_contains($sheet, $kus)) {
                echo "   CHYBA  $co\n";
                $xfail++;
            }
        }
    }
    if ($xfail === 0) {
        echo '   OK    zošit má všetky časti, čísla sú čísla a dátumy dátumy ('
           . filesize($xout) . " B)\n";
    }
}
$fail += $xfail;

if ($keep || $dump) {
    echo "\nDočasná kópia: $tmp\n";
} else {
    smoke_rm($tmp);
}

echo "\n" . str_repeat('-', 74) . "\n";
if ($fail) {
    echo "VÝSLEDOK:  CHYBA – $fail obrazoviek skončilo chybou\n";
    echo str_repeat('-', 74) . "\n";
    exit(1);
}
echo 'VÝSLEDOK:  OK – ' . count($pages) . " obrazoviek sa vykreslilo bez jedinej chyby\n";
echo str_repeat('-', 74) . "\n";
