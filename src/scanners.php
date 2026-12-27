<?php
declare(strict_types=1);

/**
 * SKENERY – zariadenia terminálu a čo na nich smie kto robiť.
 *
 *  1. Funkcie skenera (Príjem, Výdaj, Zmena umiestnenia, Kontrola,
 *     Inventúra) sa dajú povoliť každému používateľovi zvlášť
 *     (user_companies.scan_rights). NULL = podľa roly, '' = skener nesmie.
 *     Rola platí vždy – nastavenie skenera ju môže len zúžiť.
 *  2. Každé zariadenie má trvalý identifikátor: aplikácia pre Android ho
 *     posiela v hlavičke User-Agent, prehliadač dostane cookie wms_dev.
 *     Sklad môže mať limit zariadení (warehouses.max_scanners).
 *
 * Kým databáza nové stĺpce nemá, všetko je povolené ako doteraz.
 */
final class Scanners
{
    /** kód => [názov, popis] */
    public const FUNCTIONS = [
        'PR'  => ['Príjem',            'kontrola príjmu, vratky od odberateľov, objednávky'],
        'VY'  => ['Výdaj',             'vychystávanie výdajok, vlny, objednávky odberateľov, palety'],
        'PP'  => ['Prevod a zmena umiestnenia', 'prevodky (aj do iného skladu) a presun tovaru medzi lokáciami'],
        'KO'  => ['Kontrola',          'čo je na lokácii, kde je tovar'],
        'INV' => ['Inventúra',         'počítanie – dlaždica sa ukáže, len keď beží inventúra'],
        'MAN' => ['Ručné zadanie',     'keď sa kód nedá naskenovať – vyhľadanie tovaru alebo regálu podľa názvu'],
    ];

    public const COOKIE = 'wms_dev';
    /** cookie zo starších verzií – už zaregistrovaný prehliadač sa nemá registrovať znova */
    public const COOKIE_OLD = 'rga_dev';

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                DB::val('SELECT max_scanners FROM warehouses LIMIT 1');
                DB::val('SELECT scan_rights FROM user_companies LIMIT 1');
                DB::val('SELECT 1 FROM scanner_devices LIMIT 1');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /* ------------------------------ PRÁVA ------------------------------ */

    /** Povolené funkcie podľa nastavenia skenera (bez ohľadu na rolu). */
    public static function rightsOf(int $userId, int $companyId): array
    {
        if (!self::ready()) {
            return array_keys(self::FUNCTIONS);
        }
        $r = DB::val('SELECT scan_rights FROM user_companies WHERE user_id = :u AND company_id = :c',
                     ['u' => $userId, 'c' => $companyId], null);
        if ($r === null) {
            return array_keys(self::FUNCTIONS);
        }
        $list = explode(',', (string)$r);
        // Ručné zadanie je povolené, kým ho správca výslovne nevypne (uložené ako „-MAN").
        if ($r !== '' && !in_array('-MAN', $list, true) && !in_array('MAN', $list, true)) {
            $list[] = 'MAN';
        }
        return array_values(array_intersect(array_keys(self::FUNCTIONS), $list));
    }

    /** Právo roly, ktoré funkcia skenera potrebuje (prvé = hlavné). */
    public const ROLE_PERMS = [
        'PR'  => ['doc.in.view'],
        'VY'  => ['doc.out.view'],
        'PP'  => ['doc.transfer.edit'],
        'KO'  => ['stock.view'],
        'INV' => ['inventory.edit'],
        'MAN' => [],
    ];

    /**
     * Presný dôvod, prečo funkcia skenera nie je dostupná – prázdny
     * reťazec, keď dostupná je. Poradie zodpovedá tomu, čo treba opraviť
     * ako prvé: licencia → nastavenie skenera používateľa → právo roly.
     */
    public static function why(string $fn): string
    {
        $acc = ['PR' => 'príjem', 'VY' => 'výdaj', 'PP' => 'prevod a zmenu umiestnenia',
                'KO' => 'kontrolu', 'INV' => 'inventúru', 'MAN' => 'ručné zadanie kódu'][$fn] ?? 'túto činnosť';
        if (License::blocked()) {
            return 'Licencia systému neplatí: ' . License::current()['warn'];
        }
        if (!License::has('SCANNER')) {
            return License::denyReason('SCANNER');
        }
        if ($fn === 'INV' && !License::has('INVENTORY')) {
            return License::denyReason('INVENTORY');
        }
        if (!in_array($fn, self::rightsOf(Auth::id(), Auth::companyId()), true)) {
            return 'Na ' . $acc . ' v skeneri nemáte povolenie – správca ho vypol vo vašom nastavení skenera '
                 . '(Správa systému → Používatelia → Skener).';
        }
        if (!self::can($fn)) {
            $perm = self::ROLE_PERMS[$fn][0] ?? '';
            $name = $perm !== '' ? (string)DB::val('SELECT name FROM permissions WHERE code = :c', ['c' => $perm], $perm) : '';
            return 'Na ' . $acc . ' v skeneri nemáte povolenie – vaša rola „' . Auth::roleName() . '“ nemá právo'
                 . ($name !== '' ? ' „' . $name . '“ (' . $perm . ')' : '') . '. Pridá ho správca v Správa systému → Roly.';
        }
        return '';
    }

    /** Spätná kompatibilita – text zamietnutia. */
    public static function denyText(string $fn): string
    {
        return self::why($fn) ?: 'Na túto činnosť v skeneri nemáte povolenie.';
    }

    /** Je nastavenie „podľa roly" (NULL)? */
    public static function byRole(int $userId, int $companyId): bool
    {
        if (!self::ready()) {
            return true;
        }
        return DB::val('SELECT scan_rights FROM user_companies WHERE user_id = :u AND company_id = :c',
                       ['u' => $userId, 'c' => $companyId], null) === null;
    }

    /** Smie prihlásený používateľ túto funkciu skenera? (nastavenie skenera ∧ rola) */
    public static function can(string $fn): bool
    {
        if (!License::scannerFunctionAllowed($fn) || License::blocked()) {
            return false;       // modul Skener / Inventúra nie je v licencii
        }
        static $mine = null;
        if ($mine === null) {
            $mine = self::rightsOf(Auth::id(), Auth::companyId());
        }
        if (!in_array($fn, $mine, true)) {
            return false;
        }
        return match ($fn) {
            'PR'  => Auth::canDoc('PR', 'view') || Auth::canDoc('VO', 'view'),
            'VY'  => Auth::canDoc('VY', 'view'),
            'PP'  => Auth::canDoc('PP', 'edit'),
            'KO'  => Auth::can('stock.view'),
            'INV' => Auth::can('inventory.edit'),
            'MAN' => true,
            default => false,
        };
    }

    /** Smie vôbec používať skener? */
    public static function anyRight(): bool
    {
        foreach (array_keys(self::FUNCTIONS) as $fn) {
            if ($fn !== 'MAN' && self::can($fn)) {
                return true;
            }
        }
        return false;
    }

    /** Ktorej funkcii patrí stránka terminálu (null = spoločná, bez obmedzenia). */
    public static function pageFunction(string $page): ?string
    {
        return [
            'receipt' => 'PR', 'orders' => 'PR',
            'issue'   => 'VY', 'sorders' => 'VY', 'wave' => 'VY', 'pallet' => 'VY',
            'move'    => 'PP',
            'check'   => 'KO',
            'inv'     => 'INV',
        ][$page] ?? null;
    }

    /** Ktorej funkcii patrí doklad podľa typu (úlohy terminálu). */
    public static function docFunction(string $docType): string
    {
        return match (doc_type_dir($docType)) {
            'in'       => 'PR',
            'transfer' => 'PP',
            default    => 'VY',
        };
    }

    /** Uloží nastavenie skenera používateľa. null = podľa roly. */
    public static function saveRights(int $userId, int $companyId, ?array $fns): void
    {
        if ($fns !== null) {
            $fns = array_values(array_intersect(array_keys(self::FUNCTIONS), array_filter($fns, 'is_string')));
            if ($fns && !in_array('MAN', $fns, true)) {
                $fns[] = '-MAN';
            }
        }
        $val = $fns === null ? null : implode(',', $fns);
        DB::q('UPDATE user_companies SET scan_rights = :r WHERE user_id = :u AND company_id = :c',
              ['r' => $val, 'u' => $userId, 'c' => $companyId]);
    }

    /* ---------------------------- ZARIADENIA ---------------------------- */

    /** Údaje z hlavičky aplikácie: „… WMSAPP/1.4.0 (dev:…; model:…)" (staršie verzie posielajú RGAWMS/…). */
    public static function appInfo(): ?array
    {
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (!preg_match('#(?:WMSAPP|RGAWMS)/([0-9][0-9.]{0,15}) \(dev:([a-f0-9]{32})(?:; model:([^;)]{0,100}))?#', $ua, $m)) {
            return null;
        }
        return ['version' => $m[1], 'uid' => $m[2], 'model' => trim($m[3] ?? '')];
    }

    public static function isApp(): bool
    {
        return self::appInfo() !== null;
    }

    /** Trvalý identifikátor zariadenia. */
    public static function deviceUid(): string
    {
        $app = self::appInfo();
        if ($app) {
            return $app['uid'];
        }
        $c = (string)($_COOKIE[self::COOKIE] ?? ($_COOKIE[self::COOKIE_OLD] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $c)) {
            $c = bin2hex(random_bytes(16));
            setcookie(self::COOKIE, $c, [
                'expires'  => time() + 2 * 365 * 86400,
                'path'     => '/',
                'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $_COOKIE[self::COOKIE] = $c;
        }
        return $c;
    }

    /**
     * Pustí toto zariadenie na sklad? Pri prvom použití ho zaregistruje.
     * Vráti '' = áno, inak text pre obsluhu.
     */
    /** Druh poslednej chyby z admit(): device_blocked, wh_limit, license_limit, ''. */
    public static string $admitCode = '';

    public static function admit(int $warehouseId): string
    {
        self::$admitCode = '';
        if (!self::ready() || $warehouseId <= 0) {
            return '';
        }
        $uid = self::deviceUid();
        $app = self::appInfo();
        $row = DB::one('SELECT id, is_blocked, name FROM scanner_devices WHERE device_uid = :d AND warehouse_id = :w',
                       ['d' => $uid, 'w' => $warehouseId]);
        if ($row) {
            if ((int)($row['is_blocked'] ?? 0) === 1) {
                self::$admitCode = 'device_blocked';
                return 'Toto zariadenie (' . $row['name'] . ') má správca na tomto sklade zablokované '
                     . '(Sklad → Skenery).';
            }
            /* zápis „naposledy" stačí raz za minútu */
            if (time() - (int)($_SESSION['scd_seen'][$warehouseId] ?? 0) >= 60) {
                DB::q('UPDATE scanner_devices SET last_seen_at = NOW(), last_user_id = :u, kind = :k,
                              app_version = :v, model = IF(:m = \'\', model, :m2)
                        WHERE id = :i',
                      ['u' => Auth::id(), 'k' => $app ? 'APP' : 'WEB', 'v' => $app['version'] ?? '',
                       'm' => $app['model'] ?? '', 'm2' => $app['model'] ?? '', 'i' => (int)$row['id']]);
                $_SESSION['scd_seen'][$warehouseId] = time();
            }
            return '';
        }
        $wh = DB::one('SELECT company_id, max_scanners, code FROM warehouses WHERE id = :w', ['w' => $warehouseId]);
        if (!$wh) {
            return 'Sklad neexistuje.';
        }
        if ($wh['max_scanners'] !== null) {
            $count = (int)DB::val('SELECT COUNT(*) FROM scanner_devices WHERE warehouse_id = :w', ['w' => $warehouseId], 0);
            if ($count >= (int)$wh['max_scanners']) {
                self::$admitCode = 'wh_limit';
                return 'Sklad ' . $wh['code'] . ' má povolených ' . (int)$wh['max_scanners'] . ' skenerov a všetky sú obsadené. '
                     . 'Správca môže v systéme (Sklad → Skenery) uvoľniť miesto alebo limit zvýšiť.';
            }
        }
        /* licencia: celkový počet skenerov inštalácie */
        /* do licencie sa nerátajú zariadenia, ale súčasne pracujúci ľudia (License::seatAllowed) */
        $n = (int)DB::val('SELECT COUNT(*) FROM scanner_devices WHERE warehouse_id = :w', ['w' => $warehouseId], 0) + 1;
        DB::insert('scanner_devices', [
            'company_id'   => (int)$wh['company_id'],
            'warehouse_id' => $warehouseId,
            'device_uid'   => $uid,
            'name'         => 'Skener ' . $n,
            'kind'         => $app ? 'APP' : 'WEB',
            'model'        => mb_substr($app['model'] ?? Sessions::describe((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 120),
            'app_version'  => $app['version'] ?? '',
            'last_user_id' => Auth::id(),
        ]);
        Audit::log('SCANNER', 0, 'REGISTER', 'Nový skener na sklade ' . $wh['code']);
        return '';
    }

    /**
     * Pustí toto zariadenie aspoň na jeden sklad používateľa? Kontroluje sa už
     * pri prihlásení – kto by sa aj tak nikam nedostal, sa ani neprihlási.
     * Nič neregistruje. '' = áno, inak dôvod.
     */
    public static function anyWarehouse(int $userId): string
    {
        if (!self::ready() || Auth::companyId() <= 0) {
            return '';
        }
        $uid = self::deviceUid();
        $err = '';
        foreach (wh_list() as $w) {
            if (!Auth::canWarehouse((int)$w['id'])) {
                continue;
            }
            $r = DB::one('SELECT w.code, w.max_scanners,
                                 (SELECT COUNT(*) FROM scanner_devices d WHERE d.warehouse_id = w.id) AS used,
                                 (SELECT d2.is_blocked FROM scanner_devices d2 WHERE d2.warehouse_id = w.id AND d2.device_uid = :d) AS blocked
                            FROM warehouses w WHERE w.id = :w', ['d' => $uid, 'w' => (int)$w['id']]);
            if (!$r) {
                continue;
            }
            if ($r['blocked'] !== null) {
                if ((int)$r['blocked'] === 0) {
                    return '';
                }
                $err = $err ?: 'Toto zariadenie má správca zablokované (Sklad → Skenery).';
            } elseif ($r['max_scanners'] === null || (int)$r['used'] < (int)$r['max_scanners']) {
                return '';
            } else {
                $err = $err ?: 'Sklad ' . $r['code'] . ' má povolených ' . (int)$r['max_scanners'] . ' skenerov a všetky sú obsadené. '
                     . 'Správca môže v systéme (Sklad → Skenery) uvoľniť miesto alebo limit zvýšiť.';
            }
        }
        return $err;     // bez skladu ostáva '' – presný dôvod povie až skener
    }

    /** Zariadenia firmy (pre správu), voliteľne len jeden sklad. */
    public static function devices(int $companyId, ?int $warehouseId = null): array
    {
        if (!self::ready()) {
            return [];
        }
        return DB::all(
            'SELECT d.*, w.code AS wh_code, w.name AS wh_name, u.full_name AS user_name
               FROM scanner_devices d
               JOIN warehouses w ON w.id = d.warehouse_id
               LEFT JOIN users u ON u.id = d.last_user_id
              WHERE d.company_id = :c' . ($warehouseId ? ' AND d.warehouse_id = ' . (int)$warehouseId : '') . '
              ORDER BY w.code, d.name',
            ['c' => $companyId]
        );
    }
}
