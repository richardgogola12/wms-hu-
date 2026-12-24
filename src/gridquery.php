<?php
declare(strict_types=1);

/**
 * Filtrovanie, triedenie a stránkovanie mriežok na serveri.
 *
 * Prečo to tu je: filter v prehliadači pracuje len s riadkami, ktoré sú
 * práve načítané. Keď je hľadaný tovar na tretej strane a človek stojí
 * na prvej, filter ho nenájde a stránka tvrdí, že nič také neexistuje.
 * To je horšie než žiadny filter – vyzerá to ako odpoveď.
 *
 * Preto každá mriežka posiela svoje podmienky na server, ten ich vloží
 * do dotazu a vráti správnu stranu správneho výsledku.
 *
 * Obrazovka si zadefinuje, ktoré stĺpce sa dajú filtrovať a čím sú
 * v SQL:
 *
 *     $grid = new GridQuery([
 *         'code'  => ['sql' => 'p.code',  'type' => 'text'],
 *         'name'  => ['sql' => 'p.name',  'type' => 'text'],
 *         'qty'   => ['sql' => 'si.quantity', 'type' => 'number'],
 *         'date'  => ['sql' => 'd.doc_date',  'type' => 'date'],
 *     ]);
 *     [$sqlWhere, $args] = $grid->where();
 *
 * Mapovanie je zámerne ručné. Pustiť do SQL názov stĺpca tak, ako prišiel
 * z prehliadača, by znamenalo otvoriť dvere k ľubovoľnému výrazu – tu sa
 * cudzí názov jednoducho zahodí.
 */
final class GridQuery
{
    /** Spôsoby porovnania. Kľúč chodí z prehliadača, musí sedieť so select.js. */
    public const OPS = [
        'contains' => 'obsahuje',
        'begins'   => 'začína na',
        'ends'     => 'končí na',
        'eq'       => 'sa rovná',
        'ne'       => 'nerovná sa',
        'gt'       => 'je väčšie ako',
        'ge'       => 'je väčšie alebo rovné',
        'lt'       => 'je menšie ako',
        'le'       => 'je menšie alebo rovné',
        'empty'    => 'je prázdne',
        'full'     => 'nie je prázdne',
    ];

    /** Ikony operátorov – aby sa dali rozoznať na prvý pohľad. */
    public const OP_ICONS = [
        'contains' => 'magnifying-glass',
        'begins'   => 'angles-right',
        'ends'     => 'angles-left',
        'eq'       => 'equals',
        'ne'       => 'not-equal',
        'gt'       => 'greater-than',
        'ge'       => 'greater-than-equal',
        'lt'       => 'less-than',
        'le'       => 'less-than-equal',
        'empty'    => 'ban',
        'full'     => 'circle-check',
    ];

    /** Operátory, ktoré dávajú zmysel pre daný typ stĺpca. */
    private const BY_TYPE = [
        'text'   => ['contains', 'begins', 'ends', 'eq', 'ne', 'empty', 'full'],
        'number' => ['eq', 'ne', 'gt', 'ge', 'lt', 'le', 'empty', 'full'],
        'date'   => ['eq', 'ne', 'gt', 'ge', 'lt', 'le', 'empty', 'full'],
        'enum'   => ['eq', 'ne', 'empty', 'full'],
    ];

    /** @var array<string,array{sql:string,type:string,enum?:array}> */
    private array $cols;

    /** @var array<int,array{col:string,op:string,val:string}> */
    private array $filters = [];

    private string $sortCol = '';
    private string $sortDir = 'ASC';
    private int $page = 1;
    private int $perPage = 50;

    /**
     * @param array<string,array{sql:string,type?:string,enum?:array}> $cols
     * @param array<string,mixed>|null $input odkiaľ čítať; predvolene $_GET
     */
    public function __construct(array $cols, ?array $input = null)
    {
        foreach ($cols as $k => $c) {
            $this->cols[$k] = [
                'sql'  => (string)$c['sql'],
                'type' => (string)($c['type'] ?? 'text'),
                'enum' => $c['enum'] ?? null,
                /* Dopočítaný stĺpec (súčet z podotázky) sa nedá filtrovať
                   vo WHERE – v tej chvíli ešte neexistuje. Patrí do HAVING. */
                'having' => !empty($c['having']),
            ];
        }
        $this->read($input ?? $_GET);
    }

    /** Prečíta filtre z adresy. Neznáme stĺpce a operátory sa zahodia. */
    private function read(array $in): void
    {
        $f  = (array)($in['f'] ?? []);     // f[kod] = text
        $o  = (array)($in['o'] ?? []);     // o[kod] = contains
        foreach ($f as $col => $val) {
            $col = (string)$col;
            if (!isset($this->cols[$col])) {
                continue;
            }
            $op = (string)($o[$col] ?? 'contains');
            if (!isset(self::OPS[$op])) {
                $op = 'contains';
            }
            $val = is_array($val) ? '' : trim((string)$val);
            if ($val === '' && $op !== 'empty' && $op !== 'full') {
                continue;
            }
            $this->filters[] = ['col' => $col, 'op' => $op, 'val' => mb_substr($val, 0, 100)];
        }
        /* Operátor bez hodnoty má zmysel len pri „je prázdne". */
        foreach ($o as $col => $op) {
            $col = (string)$col;
            $op  = (string)$op;
            if (!isset($this->cols[$col]) || !in_array($op, ['empty', 'full'], true)) {
                continue;
            }
            if (isset($f[$col]) && trim((string)$f[$col]) !== '') {
                continue;   // už pridané vyššie
            }
            $has = false;
            foreach ($this->filters as $x) {
                if ($x['col'] === $col) {
                    $has = true;
                    break;
                }
            }
            if (!$has) {
                $this->filters[] = ['col' => $col, 'op' => $op, 'val' => ''];
            }
        }

        $sc = (string)($in['sc'] ?? '');
        if ($sc !== '' && isset($this->cols[$sc])) {
            $this->sortCol = $sc;
            $this->sortDir = strtoupper((string)($in['sd'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
        }

        $this->page    = max(1, (int)($in['page'] ?? 1));
        $per           = (int)($in['per'] ?? 0);
        $this->perPage = in_array($per, [25, 50, 100, 200, 500], true) ? $per : 50;
    }

    /**
     * Podmienky do WHERE.
     *
     * @return array{0:array<int,string>,1:array<string,mixed>}
     */
    public function where(bool $having = false): array
    {
        $sql  = [];
        $args = [];

        /* Číslo parametra je poradie filtra v zozname, nie poradie v tomto
           prechode. WHERE a HAVING sa skladajú zvlášť a keby si každý
           počítal od nuly, obe vetvy by siahli po rovnakom `:gq1`
           a jedna hodnota by prebila druhú. */
        foreach ($this->filters as $i => $f) {
            $c = $this->cols[$f['col']];
            if ((bool)$c['having'] !== $having) {
                continue;
            }
            $expr = $c['sql'];
            $p    = 'gq' . $i;
            $v    = $f['val'];

            switch ($f['op']) {
                case 'empty':
                    $sql[] = "($expr IS NULL OR $expr = '')";
                    break;

                case 'full':
                    $sql[] = "($expr IS NOT NULL AND $expr <> '')";
                    break;

                case 'contains':
                    $sql[]     = "$expr LIKE :$p";
                    $args[$p]  = '%' . self::escapeLike($v) . '%';
                    break;

                case 'begins':
                    $sql[]     = "$expr LIKE :$p";
                    $args[$p]  = self::escapeLike($v) . '%';
                    break;

                case 'ends':
                    $sql[]     = "$expr LIKE :$p";
                    $args[$p]  = '%' . self::escapeLike($v);
                    break;

                case 'ne':
                    /* Pri nerovnosti musia prejsť aj prázdne hodnoty –
                       NULL <> 'x' je v SQL NULL, teda nepravda, a riadok
                       by vypadol, hoci sa naozaj nerovná. */
                    $sql[]     = "($expr IS NULL OR $expr <> :$p)";
                    $args[$p]  = $this->cast($c['type'], $v);
                    break;

                case 'gt':
                case 'ge':
                case 'lt':
                case 'le':
                    $cmp = ['gt' => '>', 'ge' => '>=', 'lt' => '<', 'le' => '<='][$f['op']];
                    $sql[]     = "$expr $cmp :$p";
                    $args[$p]  = $this->cast($c['type'], $v);
                    break;

                default:  /* eq */
                    $sql[]     = "$expr = :$p";
                    $args[$p]  = $this->cast($c['type'], $v);
            }
        }
        return [$sql, $args];
    }

    /**
     * Podmienky ako hotový kus SQL, pripravený za `AND`.
     * Vráti prázdny reťazec, keď sa nefiltruje.
     */
    public function whereSql(array &$args): string
    {
        [$sql, $a] = $this->where(false);
        if (!$sql) {
            return '';
        }
        $args += $a;
        return ' AND ' . implode(' AND ', $sql);
    }

    /**
     * Podmienky pre dopočítané stĺpce, pripravené za `HAVING`.
     * Keď obrazovka už nejaké HAVING má, pripoja sa k nemu cez AND.
     */
    public function havingSql(array &$args, string $existing = ''): string
    {
        [$sql, $a] = $this->where(true);
        if (!$sql) {
            return $existing;
        }
        $args += $a;
        $all = $existing !== ''
            ? preg_replace('/^\s*HAVING\s+/i', '', $existing) . ' AND ' . implode(' AND ', $sql)
            : implode(' AND ', $sql);
        return ' HAVING ' . $all;
    }

    /** `ORDER BY` podľa zvoleného stĺpca, alebo `$default`, keď sa netriedi. */
    public function orderSql(string $default): string
    {
        if ($this->sortCol === '') {
            return $default;
        }
        return $this->cols[$this->sortCol]['sql'] . ' ' . $this->sortDir;
    }

    public function limitSql(): string
    {
        return ' LIMIT ' . $this->perPage . ' OFFSET ' . (($this->page - 1) * $this->perPage);
    }

    public function page(): int
    {
        return $this->page;
    }

    public function perPage(): int
    {
        return $this->perPage;
    }

    public function sortColumn(): string
    {
        return $this->sortCol;
    }

    public function sortDir(): string
    {
        return $this->sortDir;
    }

    public function isFiltered(): bool
    {
        return $this->filters !== [];
    }

    /**
     * Filtruje sa podľa tohto stĺpca?
     *
     * Používa sa tam, kde stránka sama niečo predfiltruje (napríklad
     * ukazuje len živé záznamy) a musí to prestať robiť, keď si
     * používateľ nastaví vlastný filter toho istého stĺpca.
     */
    public function hasFilter(string $col): bool
    {
        foreach ($this->filters as $f) {
            if ($f['col'] === $col) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int,array{col:string,op:string,val:string}> */
    public function activeFilters(): array
    {
        return $this->filters;
    }

    /** Nastavenie filtra pre jeden stĺpec – na predvyplnenie formulára. */
    public function valueOf(string $col): string
    {
        foreach ($this->filters as $f) {
            if ($f['col'] === $col) {
                return $f['val'];
            }
        }
        return '';
    }

    public function opOf(string $col): string
    {
        foreach ($this->filters as $f) {
            if ($f['col'] === $col) {
                return $f['op'];
            }
        }
        return 'contains';
    }

    /** Typ stĺpca – podľa neho sa ponúkajú operátory. */
    public function typeOf(string $col): string
    {
        return $this->cols[$col]['type'] ?? 'text';
    }

    /** @return array<int,string> operátory vhodné pre tento stĺpec */
    public function opsFor(string $col): array
    {
        return self::BY_TYPE[$this->typeOf($col)] ?? self::BY_TYPE['text'];
    }

    /** Hodnoty číselníka, keď stĺpec nejaký má. */
    public function enumOf(string $col): ?array
    {
        return $this->cols[$col]['enum'] ?? null;
    }

    /** @return array<int,string> názvy filtrovateľných stĺpcov */
    public function columns(): array
    {
        return array_keys($this->cols);
    }

    /**
     * Všetko, čo treba preniesť do odkazu na ďalšiu stranu alebo do
     * exportu, aby zobrazoval presne to isté.
     *
     * @return array<string,mixed>
     */
    public function queryArgs(): array
    {
        $out = [];
        foreach ($this->filters as $f) {
            $out['f'][$f['col']] = $f['val'];
            $out['o'][$f['col']] = $f['op'];
        }
        if ($this->sortCol !== '') {
            $out['sc'] = $this->sortCol;
            $out['sd'] = $this->sortDir;
        }
        if ($this->perPage !== 50) {
            $out['per'] = $this->perPage;
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Pri LIKE majú `%` a `_` zvláštny význam. Keď ich človek napíše ako
     * text, musia sa správať ako text – inak by `100%` našlo všetko.
     */
    private static function escapeLike(string $v): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $v);
    }

    /** Hodnotu prevedie na to, s čím sa v danom stĺpci dá porovnávať. */
    private function cast(string $type, string $v)
    {
        if ($type === 'number') {
            return (float)str_replace([' ', ','], ['', '.'], $v);
        }
        if ($type === 'date') {
            /* Prijmeme aj slovenský zápis 31.12.2026. */
            if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $v, $m)) {
                return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
            }
        }
        return $v;
    }
}
