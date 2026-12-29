<?php
declare(strict_types=1);

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cfg(string $path, mixed $default = null): mixed
{
    global $CONFIG;
    $parts = explode('.', $path);
    $val   = $CONFIG;
    foreach ($parts as $p) {
        if (!is_array($val) || !array_key_exists($p, $val)) {
            return $default;
        }
        $val = $val[$p];
    }
    return $val;
}

/**
 * Beží stránka ako útržok do modálneho okna?
 *
 * Útržok je tá istá stránka bez hlavičky, stromu a pätičky. Vďaka tomu
 * sa formulár v okne správa presne ako na samostatnej stránke – beží ten
 * istý kód, tá istá kontrola aj to isté poradie krokov.
 */
function is_fragment(): bool
{
    /* Pretypovanie preto, lebo parameter môže doraziť ako číslo aj ako
       reťazec podľa toho, kto stránku volá. */
    return (string)($_GET['frag'] ?? '') === '1'
        || (string)($_POST['__frag'] ?? '') === '1';
}

/**
 * Tlačidlo Uložiť pre formulár otvorený v okne.
 *
 * Na celej stránke je Uložiť v páse kariet (a F2). Okno pás kariet nemá,
 * preto sa tam tlačidlo vykreslí priamo do formulára – inak by sa nedalo
 * uložiť. Na celej stránke vráti prázdny reťazec, aby nebolo dvakrát.
 */
function modal_save_button(string $label = 'Uložiť'): string
{
    if (!is_fragment()) {
        return '';
    }
    return '<div class="hx-toolbar"><button class="btn btn-success" data-hotkey-save>'
         . '<i class="fa-solid fa-check"></i> ' . h($label) . '</button></div>';
}

/**
 * Presmerovanie po uložení.
 *
 * V modálnom okne nemá presmerovanie kam viesť – prehliadač by nasledoval
 * hlavičku na pozadí a okno by zostalo visieť. Preto sa v útržku namiesto
 * presmerovania vráti adresa a skript si s ňou poradí sám: buď okno zavrie
 * a zoznam načíta znova, alebo v okne otvorí ďalší krok.
 */
function redirect(string $url): never
{
    if (is_fragment()) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('X-Fragment-Redirect: 1');
        }
        echo json_encode(['redirect' => $url, 'flash' => flash_take()],
                         JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . $url);
    exit;
}

function url(string $page, array $params = []): string
{
    $params = array_merge(['p' => $page], $params);
    return 'index.php?' . http_build_query($params);
}

/* ------------------------------ CSRF ------------------------------ */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Odkaz na prepnutie spoločnosti – s tokenom, aby sa nedal podstrčiť. */
function switch_company_url(int $companyId, string $base = 'index.php'): string
{
    return $base . '?switch_company=' . $companyId . '&t=' . urlencode(csrf_token());
}

/** Overí token v odkaze (GET) – pre akcie, ktoré sa robia odkazom. */
function link_token_ok(): bool
{
    $t = $_GET['t'] ?? '';
    return is_string($t) && $t !== '' && ($_SESSION['csrf'] ?? '') !== '' && hash_equals((string)$_SESSION['csrf'], $t);
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/** Názov cookie relácie: z config.php + odtlačok cesty inštalácie na serveri. */
function wms_session_name(): string
{
    $base = preg_replace('/[^A-Za-z0-9_]/', '', (string)cfg('app.session_name', 'WMSSESSID')) ?: 'WMSSESSID';
    return $base . '_' . substr(hash('sha256', dirname(__DIR__)), 0, 8);
}

function csrf_verify(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $t = $_POST['csrf'] ?? '';
    $s = (string)($_SESSION['csrf'] ?? '');
    /* Prázdny token v relácii aj vo formulári by sa „zhodoval" – preto
       sa prázdna hodnota nikdy neprijme. */
    if (!is_string($t) || $t === '' || $s === '' || !hash_equals($s, $t)) {
        http_response_code(419);
        die('Neplatný bezpečnostný token (CSRF). Obnovte stránku a skúste znova.');
    }
}

/* ------------------------------ FLASH ------------------------------ */
function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function flash_take(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* --------------------------- FORMÁTOVANIE --------------------------- */
function fmt_qty(mixed $n, int $dec = 3): string
{
    return number_format(is_scalar($n) ? (float)$n : 0.0, max(0, min(10, $dec)), ',', ' ');
}

function fmt_money(mixed $n, int $dec = 2): string
{
    return number_format(is_scalar($n) ? (float)$n : 0.0, max(0, min(10, $dec)), ',', ' ');
}

/**
 * Smie prihlásený vidieť nákupné a obstarávacie ceny?
 *
 * V sklade je bežné, že obsluha vidí stavy, doklady aj predajné ceny,
 * ale nákupné ceny a ocenenie zásob nie – to je informácia pre vedenie.
 * Doteraz ich videl každý, kto videl stav skladu.
 */
function can_cost(): bool
{
    return Auth::can('price.purchase');
}

/**
 * Suma obstarávacej ceny – komu nepatrí, ten namiesto nej uvidí „•••".
 *
 * Zámerne sa nevypisuje nula: nula je tiež údaj a vyzerala by ako
 * „tovar nič nestál". Zástupný znak jasne hovorí, že číslo existuje,
 * len ho tento používateľ vidieť nemá.
 */
function fmt_cost(mixed $n, int $dec = 2): string
{
    return can_cost() ? fmt_money($n, $dec) : '•••';
}

function fmt_date(?string $d): string
{
    if (!$d || str_starts_with($d, '0000')) {
        return '';
    }
    $ts = strtotime($d);
    return $ts ? date(cfg('app.date_format', 'd.m.Y'), $ts) : '';
}

function fmt_datetime(?string $d): string
{
    if (!$d || str_starts_with($d, '0000')) {
        return '';
    }
    $ts = strtotime($d);
    return $ts ? date(cfg('app.datetime_format', 'd.m.Y H:i'), $ts) : '';
}

function post_num(string $key, float $default = 0.0): float
{
    $v = $_POST[$key] ?? $default;
    if (is_string($v)) {
        $v = str_replace([' ', ','], ['', '.'], trim($v));
    }
    if (!is_numeric($v)) {
        return $default;
    }
    $f = (float)$v;
    /* „1e999" je pre PHP číslo, ale nekonečné – do databázy ani výpočtov sa nesmie dostať */
    return is_finite($f) && abs($f) <= 1e12 ? $f : $default;
}

/**
 * Číslo z formulára (aj z poľa riadkov): čiarka aj medzery povolené,
 * pole, text či „1e999" (nekonečno) dajú 0. Strop 1e12 – nič rozumné
 * v sklade nie je väčšie a výpočty sa nepretečú.
 */
function num_in(mixed $v): float
{
    if (!is_scalar($v)) {
        return 0.0;
    }
    $v = str_replace([' ', ',', "\u{00A0}"], ['', '.', ''], trim((string)$v));
    if (!is_numeric($v)) {
        return 0.0;
    }
    $f = (float)$v;
    return is_finite($f) && abs($f) <= 1e12 ? $f : 0.0;
}

function post_str(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function post_int(string $key, int $default = 0): int
{
    $v = $_POST[$key] ?? $default;
    return is_numeric($v) ? (int)$v : $default;
}

function get_int(string $key, int $default = 0): int
{
    $v = $_GET[$key] ?? $default;
    return is_numeric($v) ? (int)$v : $default;
}

function get_str(string $key, string $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

/* --------------------------- ČÍSELNÍKY UI --------------------------- */

/**
 * Typy dokladov na jednom mieste.
 *
 * Zoznam bol predtým opísaný v ôsmich súboroch. Pri pridaní typu sa
 * vždy na niektorý zabudlo a doklad potom v tom zozname chýbal bez
 * jedinej chybovej hlášky – napríklad sa nedal nastaviť číselný rad.
 *
 * Kľúče:
 *   name   názov v jednotnom čísle
 *   plural názov v množnom čísle (nadpisy zoznamov)
 *   icon   ikona Font Awesome
 *   dir    in | out | transfer – ktorým smerom hýbe zásobou
 *   manual true = doklad zakladá obsluha; false = vzniká sám
 *          (inventúrne doklady robí uzávierka inventúry)
 */
function doc_types(): array
{
    return [
        'PR' => ['name' => 'Príjemka',  'plural' => 'Príjemky',
                 'icon' => 'inbox',     'dir' => 'in',  'manual' => true],
        'VY' => ['name' => 'Výdajka',   'plural' => 'Výdajky',
                 'icon' => 'arrow-up-from-bracket', 'dir' => 'out', 'manual' => true],
        'PP' => ['name' => 'Prevodka',  'plural' => 'Prevodky',
                 'icon' => 'right-left', 'dir' => 'transfer', 'manual' => true],
        'VO' => ['name' => 'Vratka od odberateľa', 'plural' => 'Vratky od odberateľov',
                 'icon' => 'rotate-left', 'dir' => 'in',  'manual' => true],
        'VD' => ['name' => 'Vratka dodávateľovi',  'plural' => 'Vratky dodávateľom',
                 'icon' => 'rotate-right', 'dir' => 'out', 'manual' => true],
        'IP' => ['name' => 'Inventúrny prebytok', 'plural' => 'Inventúrne prebytky',
                 'icon' => 'square-plus',  'dir' => 'in',  'manual' => false],
        'IM' => ['name' => 'Inventúrne manko',    'plural' => 'Inventúrne manká',
                 'icon' => 'square-minus', 'dir' => 'out', 'manual' => false],
    ];
}

/** Kódy všetkých typov dokladov. */
function doc_type_codes(): array
{
    return array_keys(doc_types());
}

/** Kódy typov, ktoré zakladá obsluha (bez inventúrnych). */
function doc_type_manual(): array
{
    return array_keys(array_filter(doc_types(), static fn($d) => $d['manual']));
}

function doc_type_name(string $t): string
{
    return doc_types()[$t]['name'] ?? $t;
}

function doc_type_plural(string $t): string
{
    return doc_types()[$t]['plural'] ?? $t;
}

function doc_type_icon(string $t): string
{
    return doc_types()[$t]['icon'] ?? 'file';
}

/** in | out | transfer – ktorým smerom doklad hýbe zásobou. */
function doc_type_dir(string $t): string
{
    return doc_types()[$t]['dir'] ?? 'in';
}

function status_name(string $s): string
{
    return [
        'DRAFT'     => 'Rozpracovaný',
        'CONFIRMED' => 'Potvrdený',
        'POSTED'    => 'Realizovaný',
        'CANCELLED' => 'Stornovaný',
        'OPEN'      => 'Otvorená',
        'COUNTING'  => 'Prebieha zápis',
        'CLOSED'    => 'Uzavretá',
    ][$s] ?? $s;
}

function status_badge(string $s): string
{
    $cls = [
        'DRAFT'     => 'st-draft',
        'CONFIRMED' => 'st-confirmed',
        'POSTED'    => 'st-posted',
        'CANCELLED' => 'st-cancelled',
        'OPEN'      => 'st-draft',
        'COUNTING'  => 'st-confirmed',
        'CLOSED'    => 'st-posted',
    ][$s] ?? 'st-draft';
    return '<span class="hx-status ' . $cls . '">' . h(status_name($s)) . '</span>';
}

/* -------------------------- STRÁNKOVANIE -------------------------- */
/**
 * Skloňovanie počtu záznamov: 1 záznam, 2 záznamy, 5 záznamov.
 * Pri číslach nad 20 rozhoduje posledná číslica, 11–14 sú výnimka.
 */
function zaznamy(int $n): string
{
    $a = abs($n) % 100;
    if ($a >= 11 && $a <= 14) {
        return 'záznamov';
    }
    $b = $a % 10;
    if ($b === 1) {
        return 'záznam';
    }
    if ($b >= 2 && $b <= 4) {
        return 'záznamy';
    }
    return 'záznamov';
}

function paginator(int $total, int $page, int $perPage, string $pageKey, array $params = []): string
{
    $pages = max(1, (int)ceil($total / max(1, $perPage)));
    $page  = max(1, min($page, $pages));
    if ($pages <= 1) {
        return '<div class="hx-pager"><span class="text-muted">Spolu ' . number_format($total, 0, ',', ' ') . ' ' . zaznamy($total) . '</span></div>';
    }
    $mk = static function (int $p) use ($pageKey, $params): string {
        $params['page'] = $p;
        return url($pageKey, $params);
    };
    $out  = '<div class="hx-pager"><span class="text-muted me-3">Spolu ' . number_format($total, 0, ',', ' ')
          . ' ' . zaznamy($total) . ' &middot; strana ' . $page . ' z ' . $pages . '</span><ul class="pagination pagination-sm mb-0">';
    $out .= '<li class="page-item ' . ($page <= 1 ? 'disabled' : '') . '"><a class="page-link" href="' . h($mk(1)) . '">&laquo;</a></li>';
    $out .= '<li class="page-item ' . ($page <= 1 ? 'disabled' : '') . '"><a class="page-link" href="' . h($mk($page - 1)) . '">&lsaquo;</a></li>';
    $from = max(1, $page - 3);
    $to   = min($pages, $from + 6);
    for ($i = $from; $i <= $to; $i++) {
        $out .= '<li class="page-item ' . ($i === $page ? 'active' : '') . '"><a class="page-link" href="' . h($mk($i)) . '">' . $i . '</a></li>';
    }
    $out .= '<li class="page-item ' . ($page >= $pages ? 'disabled' : '') . '"><a class="page-link" href="' . h($mk($page + 1)) . '">&rsaquo;</a></li>';
    $out .= '<li class="page-item ' . ($page >= $pages ? 'disabled' : '') . '"><a class="page-link" href="' . h($mk($pages)) . '">&raquo;</a></li>';
    return $out . '</ul></div>';
}

function sort_link(string $page, string $col, string $label, string $currentSort, string $currentDir, array $params = []): string
{
    $dir = ($currentSort === $col && $currentDir === 'ASC') ? 'desc' : 'asc';
    $params = array_merge($params, ['sort' => $col, 'dir' => $dir]);
    $arrow = '';
    if ($currentSort === $col) {
        $arrow = $currentDir === 'ASC' ? ' <i class="fa-solid fa-caret-up"></i>' : ' <i class="fa-solid fa-caret-down"></i>';
    }
    return '<a class="hx-sort" href="' . h(url($page, $params)) . '">' . h($label) . $arrow . '</a>';
}

/** Bezpečné ošetrenie smeru radenia */
function sort_dir(string $v): string
{
    return strtoupper($v) === 'DESC' ? 'DESC' : 'ASC';
}

/**
 * Sklady, ktoré smie aktuálny používateľ vidieť.
 * Používa sa všade, kde sa ponúka výber skladu.
 *
 * @return array<int,array{id:int,code:string,name:string}>
 */
function wh_list(bool $onlyActive = true): array
{
    $sql = 'SELECT id, code, name FROM warehouses WHERE company_id = :c'
         . ($onlyActive ? ' AND is_active = 1' : '');
    $ids = Auth::warehouseIds();
    if ($ids !== null) {
        if (!$ids) {
            return [];
        }
        $sql .= ' AND id IN (' . implode(',', array_map('intval', $ids)) . ')';
    }
    return DB::all($sql . ' ORDER BY code', ['c' => Auth::companyId()]);
}

/**
 * Podmienka do WHERE, ktorá obmedzí dotaz na povolené sklady.
 * Vráti prázdny reťazec, ak používateľ nie je obmedzený.
 * IDčka sú celé čísla z databázy, preto sa vkladajú priamo.
 */
function wh_filter(string $column): string
{
    $ids = Auth::warehouseIds();
    if ($ids === null) {
        return '';
    }
    if (!$ids) {
        return ' AND 1 = 0';
    }
    return ' AND ' . $column . ' IN (' . implode(',', array_map('intval', $ids)) . ')';
}

/**
 * Popis typu pohybu v histórii.
 * Okrem typov dokladov pozná aj presun medzi lokáciami (PL),
 * ktorý dokladom nie je – ide o priamu operáciu na sklade.
 */
function movement_doc_label(string $t): string
{
    if ($t === 'PL') {
        return 'Presun lokácie';
    }
    return doc_type_name($t);
}

/** Písmenové označenie stĺpca tabuľky (A, B, ... AA, AB) */
function col_letter(int $i): string
{
    $s = '';
    $i = max(0, min($i, 1000000)) + 1;
    while ($i > 0) {
        $m = ($i - 1) % 26;
        $s = chr(65 + $m) . $s;
        $i = (int)(($i - $m) / 26);
    }
    return $s;
}

/** Bezpečný výber stĺpca radenia z whitelistu */
function sort_col(string $v, array $allowed, string $default): string
{
    return in_array($v, $allowed, true) ? $v : $default;
}

/**
 * Lišta prepínacích kariet formulára.
 *
 * Dlhý formulár sa rozdelí na karty, aby bol na obrazovke naraz jeden
 * okruh údajov. Stránka vypíše lištu a pod ňu stránky kariet:
 *
 *   <div class="hx-sheet" data-sheet="product">
 *     <?= sheet_tabs(['basic' => ['Základné', 'circle-info'], …]) ?>
 *     <div class="hx-sheet-body">
 *       <div class="hx-sheet-page active" data-sheet-page="basic"> … </div>
 *       <div class="hx-sheet-page" data-sheet-page="prices"> … </div>
 *     </div>
 *   </div>
 *
 * Prepínanie, zapamätanie poslednej karty aj odhalenie karty s chybou
 * rieši `public/assets/js/sheet.php` – tu sa len vypisuje značkovanie,
 * takže formulár funguje aj v modálnom okne a pri tlači.
 *
 * @param array<string,array{0:string,1?:string}> $tabs kľúč => [názov, ikona]
 */
function sheet_tabs(array $tabs): string
{
    $out   = '<div class="hx-sheet-tabs" role="tablist">';
    $first = true;
    foreach ($tabs as $key => $tab) {
        $name = (string)($tab[0] ?? $key);
        $icon = (string)($tab[1] ?? 'circle');
        $out .= '<button type="button" role="tab"'
              . ' class="hx-sheet-tab' . ($first ? ' active' : '') . '"'
              . ' data-sheet-tab="' . h((string)$key) . '">'
              . '<i class="fa-solid fa-' . h($icon) . '"></i>'
              . '<span>' . h($name) . '</span></button>';
        $first = false;
    }
    return $out . '</div>';
}

/**
 * Načíta riadok, ktorý patrí prihlásenej spoločnosti – alebo skončí.
 *
 * Triedy v `src/` dostávali `int $id` a riadok si načítali bez
 * `company_id`, lebo sa spoliehali, že firmu overila stránka. Vo
 * vetvách POST to ale často nerobil nikto, a tak sa dalo cudzej firme
 * zmazať lokáciu, odpísať zásobu, zošrotovať sériové čísla alebo
 * prepísať kurz. Namiesto opravy ôsmich miest je tu jedno: bez neho sa
 * k riadku nedostaneš, takže sa naň nedá zabudnúť.
 *
 * @param  string $table tabuľka so stĺpcom `company_id`
 * @return array<string,mixed>
 * @throws RuntimeException keď riadok neexistuje alebo patrí inej firme
 */
function own_row(string $table, int $id, ?int $companyId = null): array
{
    /* Názov tabuľky je vždy literál z kódu, nikdy nie zo vstupu –
       ale radšej to aj tak overíme, nech sa to nedá obísť omylom. */
    if (!preg_match('/^[a-z_]+$/', $table)) {
        throw new RuntimeException('Neplatná tabuľka.');
    }
    $cid = $companyId ?? Auth::companyId();
    $row = DB::one("SELECT * FROM `$table` WHERE id = :i AND company_id = :c",
                   ['i' => $id, 'c' => $cid]);
    if (!$row) {
        throw new RuntimeException('Záznam neexistuje alebo nepatrí tejto spoločnosti.');
    }
    return $row;
}

/** Patrí sklad prihlásenej spoločnosti a smie naň používateľ? */
function own_warehouse(int $warehouseId): bool
{
    if ($warehouseId <= 0) {
        return false;
    }
    $ok = (int)DB::val('SELECT COUNT(*) FROM warehouses WHERE id = :i AND company_id = :c',
                       ['i' => $warehouseId, 'c' => Auth::companyId()], 0);
    return $ok > 0 && Auth::canWarehouse($warehouseId);
}

/** Vynúti, že sklad patrí spoločnosti a používateľ naň smie. */
function require_own_warehouse(int $warehouseId): void
{
    if (!own_warehouse($warehouseId)) {
        throw new RuntimeException('Na tento sklad nemáte prístup.');
    }
}

/**
 * Verzia nainštalovaného systému – zo súboru VERSION v koreni.
 * Ten prepisuje aktualizácia, takže verzia vždy sedí s kódom. Keď súbor
 * chýba (staršia inštalácia), vezme sa hodnota z config.php.
 */
/* app_name() a logo sú v src/sysconf.php – nastavuje ich správca. */

function app_version(): string
{
    static $v = null;
    if ($v === null) {
        $f = dirname(__DIR__) . '/VERSION';
        $v = is_file($f) ? trim((string)file_get_contents($f)) : '';
        if ($v === '') {
            $v = (string)cfg('app.version', '1.0.0');
        }
    }
    return $v;
}

/**
 * Dátum z formulára v tvare RRRR-MM-DD, alebo null, keď nie je platný.
 *
 * Zlý dátum by inak skončil chybou databázy (prísny režim MySQL)
 * namiesto zrozumiteľnej hlášky – alebo by sa uložil ako 0000-00-00.
 */
function valid_date(?string $v): ?string
{
    $v = trim((string)$v);
    /* len tvar RRRR-MM-DD – nulový bajt či dlhý text z adresy by inak zhodili výpočet */
    if ($v === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : null;
}

/**
 * Zopakuje zápis, ktorý zlyhal na duplicitnom čísle.
 *
 * Čísla reklamácií, zásielok, inventúr a vĺn sa odvodzujú z `MAX()+1`.
 * Unikátny kľúč duplicitu nepustí – to je správne – ale používateľ
 * dovtedy videl chybu 500 a nerozumel jej. Tu sa to jednoducho skúsi
 * znova s ďalším číslom.
 *
 * @template T
 * @param  callable():T $fn
 * @return T
 */
function retry_unique(callable $fn, int $pokusov = 5)
{
    for ($i = 1; ; $i++) {
        try {
            return $fn();
        } catch (PDOException $e) {
            /* 23000 = porušenie unikátneho kľúča. Čokoľvek iné je
               skutočná chyba a nemá sa opakovať. */
            if ($e->getCode() !== '23000' || $i >= $pokusov) {
                throw $e;
            }
            usleep(random_int(10000, 60000));
        }
    }
}

/* =====================================================================
 * SKLAD Z PÄTIČKY
 *
 * Sklad sa vyberá na jednom mieste – v pätičke – a riadi sa ním celý
 * systém: zoznamy, prehľady aj zakladanie nových záznamov. Kedysi mala
 * každá obrazovka vlastný výber skladu, takže človek mal v pätičke
 * vybraný sklad A, v Stave skladu B a nový doklad založil na C.
 * ===================================================================== */

/**
 * Podmienka na sklad pre zoznamy: zvolený sklad z pätičky, a keď nie je
 * zvolený žiadny, všetky sklady, na ktoré má používateľ právo.
 *
 * Vracia reťazec, ktorý začína „ AND", alebo prázdny reťazec.
 */
function wh_cond(string $column): string
{
    $wh = Context::warehouseId();
    return $wh > 0 ? ' AND ' . $column . ' = ' . (int)$wh : wh_filter($column);
}

/**
 * Sklad pre zakladanie nového záznamu.
 *
 * Nový doklad, inventúra či zásielka musí patriť konkrétnemu skladu.
 * Keď v pätičke nie je vybraný žiadny („všetky sklady"), nedá sa
 * uhádnuť, ktorý myslel – preto sa to povie a vráti sa späť.
 */
function require_context_wh(string $backUrl): int
{
    $wh = Context::warehouseId();
    if ($wh <= 0 || !own_warehouse($wh)) {
        flash('warning', 'Najprv vyberte sklad v pätičke dole – nový záznam '
            . 'sa zakladá vždy na sklade, ktorý je tam zvolený.');
        redirect($backUrl);
    }
    return $wh;
}

/**
 * Riadok do formulára: na akom sklade sa záznam zakladá.
 *
 * Nie je to výber, len informácia s odkazom na pätičku – aby bolo jasné,
 * odkiaľ sa sklad vzal a kde sa mení.
 */
function wh_badge(?int $warehouseId = null): string
{
    $id  = $warehouseId ?? Context::warehouseId();
    $row = $id > 0 ? DB::one('SELECT code, name FROM warehouses WHERE id = :i', ['i' => $id]) : null;
    if (!$row) {
        return '<div class="hx-wh-badge none"><i class="fa-solid fa-warehouse"></i> '
             . 'Sklad nie je vybraný – zvoľte ho v pätičke dole.</div>';
    }
    return '<div class="hx-wh-badge"><i class="fa-solid fa-warehouse"></i> Sklad '
         . '<b>' . h((string)$row['code']) . '</b> ' . h((string)$row['name'])
         . ($warehouseId === null ? ' <span>· mení sa v pätičke</span>' : '') . '</div>';
}

/**
 * Adresa súboru z public/assets s otlačkom zmeny (?v=čas úpravy).
 * Po aktualizácii si tak prehliadač nenechá starý skript z vyrovnávacej
 * pamäte – inak by používateľ videl opravu až po Ctrl+F5.
 */
function asset(string $path): string
{
    $file = dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) . '/' . $path;
    $v = is_file($file) ? (string)filemtime($file) : app_version();
    return $path . '?v=' . $v;
}

/**
 * Ikona systému ako vložené SVG – tlačí sa vždy, aj keď prehliadač pri
 * tlači vynecháva obrázky na pozadí. Rovnaká kresba ako assets/img/icon.svg.
 */
function app_logo_svg(string $size = '24px', bool $background = true): string
{
    /* vlastné logo inštalácie – vložené priamo, aby sa vytlačilo aj offline */
    $own = SysConf::get('brand.logo');
    if ($own !== '' && str_contains($own, ';')) {
        [$mime, $b64] = explode(';', $own, 2);
        return '<img src="data:' . h($mime) . ';base64,' . h($b64) . '" alt="" style="height:' . h($size)
             . ';width:auto;max-width:calc(' . h($size) . ' * 4);flex:0 0 auto;vertical-align:middle;object-fit:contain">';
    }
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="' . h($size) . '" height="' . h($size)
         . '" aria-hidden="true" focusable="false" style="flex:0 0 auto;vertical-align:middle">'
         . '<rect width="64" height="64" rx="14" fill="#16324f"/>  <path d="M32 11 53 22.5 32 34 11 22.5Z" fill="#f8d65a"/>  <path d="M11 22.5 32 34V56L11 44.5Z" fill="#f3c316"/>  <path d="M53 22.5 32 34V56L53 44.5Z" fill="#cf9f06"/>  <path d="M21.5 16.75 42.5 28.25V50.25" fill="none" stroke="#16324f" stroke-width="3.2" stroke-linejoin="round"/></svg>';
    /* Na papieri bez tmavého štvorca – len samotná krabica na priehľadnom
       pozadí, aby na bielom doklade nepôsobila ako pečiatka. */
    if (!$background) {
        $svg = preg_replace('#<rect width="64" height="64" rx="14" fill="\#16324f"/>#', '', $svg, 1);
        $svg = str_replace('viewBox="0 0 64 64"', 'viewBox="9 9 46 49"', $svg);
    }
    return $svg;
}

/** Malá značka systému na tlačové doklady: ikona + názov. */
function print_brand(): string
{
    return '<div class="wms-brand" style="display:flex;align-items:center;gap:1.6mm;font:600 8.5pt/1 Arial,sans-serif;'
         . 'color:#16324f;margin-bottom:2mm;-webkit-print-color-adjust:exact;print-color-adjust:exact">'
         . app_logo_svg('6.5mm', false) . '<span>' . h(app_name()) . '</span></div>';
}

/** Ikona prehliadača (favicon) – vkladá sa do <head> každej stránky. */
function favicon_tags(string $base = ''): string
{
    $b = h($base);
    if (brand_has_logo()) {
        return '<link rel="icon" href="' . h(app_logo_url($base)) . '">'
             . '<link rel="apple-touch-icon" href="' . h(app_logo_url($base)) . '">';
    }
    return '<link rel="icon" href="' . $b . 'assets/img/icon.svg" type="image/svg+xml">'
         . '<link rel="icon" href="' . $b . 'assets/img/favicon-32.png" sizes="32x32" type="image/png">'
         . '<link rel="apple-touch-icon" href="' . $b . 'assets/img/apple-touch-icon.png">';
}

/**
 * Smie sa niekto zaregistrovať sám? Len pri prvom spustení – keď v systéme
 * ešte nie je ani jeden používateľ. Potom už nikto zvonka účet nezaloží;
 * nové firmy a používateľov zakladá správca systému. Nastavenie
 * allow_register v config.php to nemôže obísť.
 */
function registration_open(): bool
{
    try {
        return (int)DB::val('SELECT COUNT(*) FROM users', [], 0) === 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** Adresa súboru terminálu (scan/assets) s otlačkom zmeny – po aktualizácii netreba mazať vyrovnávaciu pamäť. */
function scan_asset(string $file): string
{
    $f = dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) . '/assets/' . $file;
    return 'assets/' . $file . '?v=' . (is_file($f) ? (string)filemtime($f) : app_version());
}
