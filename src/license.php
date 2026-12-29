<?php
declare(strict_types=1);

require_once __DIR__ . '/license_key.php';

/**
 * Licencia inštalácie.
 *
 * Licenčný kód vydáva licenčný portál predajcu. Je to
 *     WMS1.<údaje v base64url>.<podpis RSA-SHA256 v base64url>
 * a WMS ho overí verejným kľúčom bez internetu – zmeniť v ňom čokoľvek
 * (modul, počet používateľov, dátum) podpis rozbije.
 *
 * Údaje v kóde:
 *   lic       číslo licencie (WMS-2026-0001)
 *   cust      zákazník (názov)
 *   mod       zoznam modulov (kľúče z MODULES)
 *   users, scanners, warehouses, companies   limity (0 = bez obmedzenia)
 *   until     platnosť do (YYYY-MM-DD) alebo null = trvalá
 *   domain    doména, na ktorej smie bežať (nepovinné)
 *   srv       adresa licenčného portálu na online hlásenie (nepovinné)
 *   issued    dátum vydania
 *
 * Bez licencie beží inštalácia 5 dní v skúšobnom režime so všetkými
 * modulmi. Po skončení platnosti je ešte 14 dní lehota s upozornením,
 * potom sa systém zastaví na stránke licencie.
 */
final class License
{
    public const TRIAL_DAYS = 5;
    public const GRACE_DAYS = 14;

    /** Moduly systému: kľúč => [názov, popis]. CORE je vždy. */
    public const MODULES = [
        'CORE'       => ['Základ', 'Číselníky, príjem, výdaj, prevodky, stav skladu, pohyby, lokácie, import, správa používateľov a rolí'],
        'SCANNER'    => ['Skener', 'Mobilný skener – aplikácia pre Android a skener v prehliadači'],
        'INVENTORY'  => ['Inventúra', 'Inventúry, prepočítanie rozdielov, inventúra v skeneri'],
        'PURCHASE'   => ['Nákup', 'Objednávky u dodávateľa, návrh objednávky, cenník dodávateľov'],
        'SALES'      => ['Predaj', 'Odberateľské objednávky, rezervácie, výdajky z objednávok'],
        'EXPEDITION' => ['Expedícia', 'Zásielky, prepravcovia, vlnové vychystávanie, palety a SSCC'],
        'QUALITY'    => ['Kvalita', 'Reklamácie a vratky, blokovaná zásoba (karanténa), sériové čísla'],
        'KITS'       => ['Súpravy', 'Kompletizácia a rozobratie súprav'],
        'PRICING'    => ['Cenníky a meny', 'Cenové hladiny, cenníky, meny a kurzy'],
        'REPORTS'    => ['Prehľady', 'Analýzy, obrátkovosť, ležiaky, ABC, hodnota zásob'],
        'ACCOUNTING' => ['Účtovníctvo', 'Export do účtovníctva, uzávierka obdobia'],
    ];

    /** Skúšobný režim: všetky moduly, tieto limity. */
    private const TRIAL_LIMITS = ['users' => 5, 'scanners' => 3, 'warehouses' => 2, 'companies' => 1];

    private static ?array $cur = null;

    /** Ako často sa inštalácia sama ozve portálu (zmenu licencie portál
        navyše pošle hneď – pozri public/license_push.php). */
    public const CHECKIN_EVERY = 300;      /* hlásenie portálu každých 5 minút (len stav a počty) */
    public const STATS_EVERY = 10;         /* po udalosti (sken, doklad…) štatistika hneď – najviac raz za 10 s */

    /* ============================ MODULY A PRÁVA ============================ */

    /** Do ktorého modulu patrí právo. */
    public static function moduleOfPerm(string $perm): string
    {
        static $map = [
            'inventory.' => 'INVENTORY',
            'order.'     => 'PURCHASE',
            'sales.'     => 'SALES',
            'shipment.'  => 'EXPEDITION', 'wave.' => 'EXPEDITION', 'pallet.' => 'EXPEDITION',
            'claim.'     => 'QUALITY', 'serial.' => 'QUALITY', 'stock.block' => 'QUALITY',
            'kit.'       => 'KITS',
            'price.edit' => 'PRICING', 'price.view' => 'PRICING', 'currency.' => 'PRICING',
            'report.'    => 'REPORTS',
            'export.accounting' => 'ACCOUNTING',
            'scan.'      => 'SCANNER',
        ];
        foreach ($map as $prefix => $mod) {
            if (str_starts_with($perm, $prefix)) {
                return $mod;
            }
        }
        return 'CORE';
    }

    /** Je modul v licencii (alebo v skúšobnom režime)? */
    public static function has(string $module): bool
    {
        if ($module === 'CORE') {
            return true;
        }
        $c = self::current();
        return in_array($module, $c['modules'], true);
    }

    /** Smie sa právo vôbec použiť – je jeho modul v licencii? */
    public static function permAllowed(string $perm): bool
    {
        return self::has(self::moduleOfPerm($perm));
    }

    /** Stránky, ktoré patria modulu, hoci sa otvárajú bežným právom. */
    public const PAGE_MODULES = [
        'blocked' => 'QUALITY', 'serials_item' => 'QUALITY', 'serials' => 'QUALITY', 'claims' => 'QUALITY',
        'claim_view' => 'QUALITY', 'kits' => 'KITS', 'orders' => 'PURCHASE', 'order_form' => 'PURCHASE',
        'order_view' => 'PURCHASE', 'order_print' => 'PURCHASE', 'sales' => 'SALES', 'sales_form' => 'SALES',
        'sales_view' => 'SALES', 'sales_print' => 'SALES', 'waves' => 'EXPEDITION', 'wave_print' => 'EXPEDITION',
        'pallets' => 'EXPEDITION', 'pallet_label' => 'EXPEDITION', 'shipments' => 'EXPEDITION',
        'shipment_view' => 'EXPEDITION', 'shipment_print' => 'EXPEDITION', 'carriers' => 'EXPEDITION',
        'inventory' => 'INVENTORY', 'inventory_form' => 'INVENTORY', 'pricelevels' => 'PRICING',
        'currencies' => 'PRICING', 'reports' => 'REPORTS', 'accounting' => 'ACCOUNTING',
    ];

    public static function moduleName(string $module): string
    {
        return self::MODULES[$module][0] ?? $module;
    }

    /** Smie sa stránka otvoriť podľa licencie? */
    public static function pageAllowed(string $page): bool
    {
        return self::has(self::PAGE_MODULES[$page] ?? 'CORE');
    }

    /** Prečo licencia nepustí: text pre používateľa (prázdny = pustí). */
    public static function denyReason(string $module): string
    {
        if (self::blocked()) {
            return 'Licencia systému neplatí: ' . self::current()['warn'];
        }
        if (!self::has($module)) {
            return 'Táto funkcia patrí do modulu „' . self::moduleName($module) . '“, ktorý licencia systému neobsahuje. '
                 . 'Modul sa dá dokúpiť u predajcu.';
        }
        return '';
    }

    /** Funkcia skenera (PR/VY/PP/KO/INV/MAN) → potrebné moduly. */
    public static function scannerFunctionAllowed(string $fn): bool
    {
        if (!self::has('SCANNER')) {
            return false;
        }
        return $fn !== 'INV' || self::has('INVENTORY');
    }

    /* ============================ KÓD LICENCIE ============================ */

    /**
     * Rozbalí a overí licenčný kód.
     *
     * @return array{ok:bool, error:string, data:array}
     */
    public static function decode(string $code): array
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        $parts = explode('.', $code);
        if (count($parts) !== 3 || $parts[0] !== 'WMS1') {
            return ['ok' => false, 'error' => 'Toto nie je licenčný kód WMS.', 'data' => []];
        }
        $json = self::b64d($parts[1]);
        $sig  = self::b64d($parts[2]);
        if ($json === '' || $sig === '') {
            return ['ok' => false, 'error' => 'Licenčný kód je poškodený (neúplne skopírovaný?).', 'data' => []];
        }
        if (!self::verify('WMS1.' . $parts[1], $sig)) {
            return ['ok' => false, 'error' => 'Licenčný kód nie je platný – podpis nesedí. Buď sa kód pri kopírovaní zmenil '
                    . '(kopírujte ho z textového poľa v licenčnom portáli, nie z PDF), alebo portál podpisuje iným kľúčom, '
                    . 'než pozná tento systém: odtlačok kľúča v portáli (Nastavenia → Podpisový kľúč) musí byť '
                    . self::keyFingerprint() . '.', 'data' => []];
        }
        $d = json_decode($json, true);
        if (!is_array($d) || empty($d['lic'])) {
            return ['ok' => false, 'error' => 'Licenčný kód má neznámy obsah.', 'data' => []];
        }
        return ['ok' => true, 'error' => '', 'data' => $d];
    }

    /** Odtlačok verejného kľúča predajcu – musí sa zhodovať s odtlačkom v licenčnom portáli. */
    public static function keyFingerprint(): string
    {
        $k = function_exists('openssl_pkey_get_public') ? openssl_pkey_get_public(WMS_LICENSE_PUBLIC_KEY) : false;
        if ($k === false) {
            return '';
        }
        $pem = (string)(openssl_pkey_get_details($k)['key'] ?? '');
        $der = (string)base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem) ?? '');
        return implode(':', str_split(substr(hash('sha256', $der), 0, 16), 4));
    }

    /** Overenie podpisu verejným kľúčom (RSA-SHA256). */
    public static function verify(string $message, string $signature): bool
    {
        if (!function_exists('openssl_verify')) {
            return false;
        }
        $key = openssl_pkey_get_public(WMS_LICENSE_PUBLIC_KEY);
        return $key !== false && openssl_verify($message, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public static function b64d(string $s): string
    {
        $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        return $r === false ? '' : $r;
    }

    /* ============================ AKTUÁLNY STAV ============================ */

    /**
     * Stav licencie tejto inštalácie.
     *
     * @return array{mode:string, valid:bool, blocked:bool, warn:string, error:string, lic:string, cust:string,
     *               modules:array, limits:array, until:?string, days_left:?int, domain:string, srv:string, data:array}
     *   mode: trial | licensed | expired | invalid
     */
    public static function current(): array
    {
        if (self::$cur !== null) {
            return self::$cur;
        }
        $all = array_keys(self::MODULES);
        $code = SysConf::get('license.code');
        $today = date('Y-m-d');

        if ($code === '') {
            $start = SysConf::get('install.date') ?: $today;
            if (SysConf::get('install.date') === '') {
                SysConf::installId();     // zapíše dátum inštalácie
            }
            $until = date('Y-m-d', strtotime($start . ' +' . self::TRIAL_DAYS . ' days'));
            $left  = (int)floor((strtotime($until) - strtotime($today)) / 86400);
            $over  = $left < 0;
            return self::$cur = [
                'mode' => $over ? 'expired' : 'trial', 'valid' => !$over, 'blocked' => $over,
                'warn' => $over ? 'Skúšobná doba skončila. Zadajte licenčný kód.'
                                : 'Skúšobná verzia – zostáva ' . $left . ' ' . self::days($left) . '. Zadajte licenčný kód.',
                'error' => '', 'lic' => '', 'cust' => '', 'modules' => $all, 'limits' => self::TRIAL_LIMITS,
                'until' => $until, 'days_left' => $left, 'domain' => '', 'srv' => '', 'data' => [],
            ];
        }

        $dec = self::decode($code);
        if (!$dec['ok']) {
            return self::$cur = [
                'mode' => 'invalid', 'valid' => false, 'blocked' => true, 'warn' => $dec['error'], 'error' => $dec['error'],
                'lic' => '', 'cust' => '', 'modules' => [], 'limits' => [], 'until' => null, 'days_left' => null,
                'domain' => '', 'srv' => '', 'data' => [],
            ];
        }
        $d = $dec['data'];
        $mods = array_values(array_unique(array_merge(['CORE'], array_intersect((array)($d['mod'] ?? []), $all))));
        $limits = [];
        foreach (['users', 'scanners', 'warehouses', 'companies'] as $k) {
            $limits[$k] = max(0, (int)($d[$k] ?? 0));
        }
        $until = !empty($d['until']) ? (string)$d['until'] : null;
        $left  = $until ? (int)floor((strtotime($until) - strtotime($today)) / 86400) : null;
        $warn  = '';
        $blocked = false;
        $error = '';

        /* doména */
        $dom = strtolower(trim((string)($d['domain'] ?? '')));
        if ($dom !== '' && !self::domainMatches($dom)) {
            $error = 'Licencia je vydaná pre doménu ' . $dom . ', systém beží na ' . self::host() . '.';
            $blocked = true;
        }

        /* platnosť */
        if ($until && $left !== null && $left < 0) {
            if (-$left > self::GRACE_DAYS) {
                $blocked = true;
                $error = $error ?: 'Licencia vypršala ' . fmt_date($until) . '.';
            } else {
                $warn = 'Licencia vypršala ' . fmt_date($until) . '. Systém pobeží ešte '
                      . (self::GRACE_DAYS + $left) . ' ' . self::days(self::GRACE_DAYS + $left) . ' – obnovte ju.';
            }
        } elseif ($until && $left !== null && $left <= 30) {
            $warn = 'Licencia platí do ' . fmt_date($until) . ' (ešte ' . $left . ' ' . self::days($left) . ').';
        }

        /* zrušenie z licenčného portálu (online hlásenie) */
        $rs = SysConf::get('license.remote_status');
        if ($rs === 'revoked' || $rs === 'install_limit') {
            $what = $rs === 'revoked' ? 'Licenciu zrušil predajca. ' : 'Licencia je použitá na viac inštaláciách, než dovoľuje. ';
            $since = SysConf::get('license.revoked_at') ?: $today;
            $gr = 7 - (int)floor((strtotime($today) - strtotime($since)) / 86400);
            if ($gr < 0) {
                $blocked = true;
                $error = $error ?: $what . SysConf::get('license.remote_msg');
            } else {
                $warn = $what . 'Systém pobeží ešte ' . $gr . ' ' . self::days($gr) . '. '
                      . SysConf::get('license.remote_msg');
            }
        }

        return self::$cur = [
            'mode' => $blocked ? 'expired' : 'licensed', 'valid' => !$blocked, 'blocked' => $blocked,
            'warn' => $error ?: $warn, 'error' => $error, 'lic' => (string)$d['lic'], 'cust' => (string)($d['cust'] ?? ''),
            'modules' => $blocked ? ['CORE'] : $mods, 'limits' => $limits, 'until' => $until, 'days_left' => $left,
            'domain' => $dom, 'srv' => (string)($d['srv'] ?? ''), 'data' => $d,
        ];
    }

    public static function forget(): void
    {
        self::$cur = null;
    }

    /** Je systém zastavený (licencia neplatná / vypršaná)? */
    public static function blocked(): bool
    {
        return self::current()['blocked'];
    }

    /** Uloží nový kód (po overení). */
    public static function install(string $code): array
    {
        $dec = self::decode($code);
        if (!$dec['ok']) {
            return ['ok' => false, 'message' => $dec['error']];
        }
        $dom = strtolower(trim((string)($dec['data']['domain'] ?? '')));
        if ($dom !== '' && !self::domainMatches($dom)) {
            return ['ok' => false, 'message' => 'Licencia je vydaná pre doménu ' . $dom . ', tento systém beží na ' . self::host() . '.'];
        }
        $keys = ['license.code', 'license.remote_status', 'license.revoked_at', 'license.remote_msg'];
        $before = array_map(static fn($k) => SysConf::get($k), array_combine($keys, $keys));
        SysConf::set('license.code', preg_replace('/\s+/', '', $code));
        SysConf::set('license.remote_status', null);
        SysConf::set('license.revoked_at', null);
        SysConf::set('license.remote_msg', null);
        self::forget();
        $chk = self::checkin(true);
        /* licencia už beží na povolenom počte inštalácií – neaktivuje sa, platí to, čo predtým */
        if (($chk['status'] ?? '') === 'install_limit') {
            $msg = SysConf::get('license.remote_msg');
            foreach ($before as $k => $v) {
                SysConf::set($k, $v !== '' ? $v : null);
            }
            self::forget();
            Audit::log('SYSTEM', 0, 'LICENSE', 'Licencia ' . $dec['data']['lic'] . ' sa neaktivovala – vyčerpaný počet inštalácií');
            return ['ok' => false, 'message' => 'Licencia ' . $dec['data']['lic'] . ' sa neaktivovala. ' . $msg];
        }
        Audit::log('SYSTEM', 0, 'LICENSE', 'Licencia ' . $dec['data']['lic'] . ' (' . ($dec['data']['cust'] ?? '') . ')');
        return ['ok' => true, 'message' => 'Licencia ' . $dec['data']['lic'] . ' je aktivovaná.'
            . ($chk['ok'] ? '' : ' Portál predajcu zatiaľ neodpovedal, počet inštalácií overí pri najbližšom spojení.')];
    }

    /* ============================ LIMITY ============================ */

    /**
     * Počty pre portál: koľko sa pracovalo od posledného hlásenia. Žiadne
     * mená, tovar, množstvá ani obsah dokladov – len čísla.
     */
    private static function stats(string $since): array
    {
        $out = Usage::take();
        $sc = Usage::liveScannerClients();
        $out['live_app'] = $sc['app'];
        $out['live_web'] = $sc['web'];
        try {
            $out['docs'] = (int)DB::val('SELECT COUNT(*) FROM documents WHERE status = \'POSTED\' AND posted_at > :s',
                                        ['s' => $since !== '' ? $since : date('Y-m-d H:i:s', time() - self::CHECKIN_EVERY)], 0);
        } catch (Throwable) {
            $out['docs'] = 0;
        }
        $out['products'] = 0;
        try {
            $out['products'] = (int)DB::val('SELECT COUNT(*) FROM products WHERE is_active = 1', [], 0);
        } catch (Throwable) {
        }
        $out['since'] = $since;
        /* sekundy od predošlého hlásenia – nezávislé od časového pásma servera */
        $out['gap'] = $since !== '' && strtotime($since) ? max(0, time() - (int)strtotime($since)) : self::CHECKIN_EVERY;
        return $out;
    }

    /** Aktuálne využitie: koľko čoho inštalácia má. */
    public static function usage(): array
    {
        $n = static function (string $sql): int {
            try {
                return (int)DB::val($sql, [], 0);
            } catch (Throwable) {
                return 0;
            }
        };
        return [
            /* súčasne pracujúci ľudia (nie účty ani zariadenia) – pozri seatAllowed() */
            'users'      => count(Sessions::liveUsers('PC')),
            'scanners'   => count(Sessions::liveUsers('TERMINAL')),
            'warehouses' => $n('SELECT COUNT(*) FROM warehouses WHERE is_active = 1'),
            'companies'  => $n('SELECT COUNT(*) FROM companies'),
        ];
    }

    /**
     * Dá sa pridať ďalší kus (používateľ, skener, sklad, spoločnosť)?
     * Vracia prázdny reťazec, keď áno, inak text pre používateľa.
     */
    public static function canAdd(string $what): string
    {
        $c = self::current();
        $lim = (int)($c['limits'][$what] ?? 0);
        if ($lim <= 0) {
            return '';
        }
        $used = self::usage()[$what] ?? 0;
        if ($used < $lim) {
            return '';
        }
        $names = ['users' => 'aktívnych používateľov', 'scanners' => 'skenerov (zariadení)',
                  'warehouses' => 'aktívnych skladov', 'companies' => 'spoločností'];
        return 'Licencia dovoľuje najviac ' . $lim . ' ' . ($names[$what] ?? $what) . ' a toľko ich už je. '
             . 'Rozšírte licenciu alebo niektoré deaktivujte.';
    }

    /**
     * Je pre používateľa voľné miesto v licencii?
     *
     * Limity „používatelia" a „skenery" sú SÚČASNÉ: ráta sa, koľko rôznych
     * ľudí práve pracuje na počítači (PC) a koľko v skeneri (TERMINAL –
     * aplikácia aj skener v prehliadači). Jeden človek na viacerých
     * zariadeniach je jedno miesto. Odhlásenie a zatvorenie aplikácie miesto
     * uvoľnia hneď. Správca systému sa prihlási vždy.
     * Vracia prázdny reťazec, keď áno, inak presný dôvod.
     */
    public static function seatAllowed(int $userId, string $kind): string
    {
        $key = $kind === 'TERMINAL' ? 'scanners' : 'users';
        $lim = (int)(self::current()['limits'][$key] ?? 0);
        if ($lim <= 0 || $userId <= 0) {
            return '';
        }
        try {
            if ((int)DB::val('SELECT is_superadmin FROM users WHERE id = :u', ['u' => $userId], 0) === 1) {
                return '';
            }
        } catch (Throwable) {
            return '';
        }
        $others = Sessions::liveUsers($kind, $userId);
        if (count($others) < $lim) {
            return '';
        }
        $names = implode(', ', array_slice($others, 0, 8)) . (count($others) > 8 ? ' …' : '');
        return ($kind === 'TERMINAL'
                ? 'Licencia dovoľuje ' . $lim . ' súčasne pracujúcich v skeneri a všetky miesta sú obsadené'
                : 'Licencia dovoľuje ' . $lim . ' súčasne prihlásených používateľov a všetky miesta sú obsadené')
             . ' (prihlásení: ' . $names . '). Miesto sa uvoľní hneď, ako sa niekto z nich odhlási, '
             . 'alebo ho odhlási správca (' . ($kind === 'TERMINAL' ? 'Sklad → Skenery' : 'Správa systému → Kto je prihlásený') . ').';
    }

    /**
     * Udrží miesto prihláseniu, ktoré už beží. Kto miesto má, nepríde oň, kým
     * sa ozýva; kto sa odmlčal (vybitý telefón, výpadok siete) a miesto mu
     * medzitým obsadil iný, dostane dôvod a má sa odhlásiť.
     * Po znížení licencie zostanú tí, ktorí sú prihlásení najdlhšie.
     */
    public static function holdSeat(int $sessionId, int $userId, string $kind, int $hold): string
    {
        $lim = (int)(self::current()['limits'][$kind === 'TERMINAL' ? 'scanners' : 'users'] ?? 0);
        if ($lim > 0) {
            $holders = Sessions::liveUsers($kind);
            if (!isset($holders[$userId])) {
                return (string)Sessions::locked(static function () use ($sessionId, $userId, $kind, $hold): string {
                    $err = self::seatAllowed($userId, $kind);
                    if ($err === '') {
                        Sessions::touch($sessionId, $hold);
                    }
                    return $err;
                });
            }
            if (count($holders) > $lim) {
                /* správca systému sa prihlási aj nad limit – skladníka tým nevyhodí */
                $pos = array_search($userId, array_keys(Sessions::liveUsers($kind, 0, false)), true);
                if ($pos !== false && $pos >= $lim) {
                    return self::seatAllowed($userId, $kind);
                }
            }
        }
        Sessions::touch($sessionId, $hold);
        return '';
    }

    /** Prekročené limity (napr. po znížení licencie) – pre správcu. */
    public static function overLimits(): array
    {
        $c = self::current();
        $u = self::usage();
        $names = ['users' => 'súčasne prihlásených používateľov', 'scanners' => 'súčasne pracujúcich v skeneri', 'warehouses' => 'aktívnych skladov',
                  'companies' => 'spoločností'];
        $out = [];
        foreach ($names as $k => $n) {
            $lim = (int)($c['limits'][$k] ?? 0);
            if ($lim > 0 && ($u[$k] ?? 0) > $lim) {
                $out[$k] = 'Licencia dovoľuje ' . $lim . ' ' . $n . ', je ich ' . $u[$k] . '.';
            }
        }
        return $out;
    }

    /* ============================ ONLINE HLÁSENIE ============================ */

    /**
     * Nahlási sa licenčnému portálu (najviac raz za deň, ak nie je $force).
     * Portál vráti stav licencie a prípadne obnovený kód. Bez internetu sa
     * nič nedeje – licencia platí offline.
     */
    public static function checkin(bool $force = false, bool $uninstall = false): array
    {
        $c = self::current();
        /* adresa zadaná správcom má prednosť pred adresou v licencii
           (portál sa mohol presťahovať, alebo licencia nesie vzorovú adresu) */
        $srv = SysConf::get('license.portal') ?: $c['srv'];
        if ($srv === '' || !preg_match('#^https?://#i', $srv)) {
            return ['ok' => false, 'message' => 'Licenčný portál nie je nastavený (adresa chýba).'];
        }
        if (!function_exists('curl_init') && !(ini_get('allow_url_fopen') && (stripos($srv, 'https://') !== 0 || extension_loaded('openssl')))) {
            return ['ok' => false, 'message' => 'Server nevie odoslať hlásenie: v PHP chýba rozšírenie curl (a allow_url_fopen s openssl). '
                . 'Zapnite v php.ini extension=curl a reštartujte server.'];
        }
        $last = SysConf::get('license.last_checkin');
        /* keď sa práve niečo udialo (sken, doklad, prihlásenie, stránka), štatistika
           ide hneď – najviac raz za STATS_EVERY sekúnd; inak hlásenie každých 5 minút */
        Usage::flush();
        /* po neúspešnom spojení len raz za 5 minút – nedostupný portál nesmie brzdiť prácu */
        $failed = (int)SysConf::get('license.checkin_fail', '0') > time() - self::CHECKIN_EVERY;
        $every = Usage::pending() && !$failed ? self::STATS_EVERY : self::CHECKIN_EVERY;
        if (!$force && $last !== '' && strtotime($last) > time() - $every) {
            return ['ok' => true, 'message' => 'Hlásenie prebehlo ' . $last . '.'];
        }
        try {
            SysConf::set('license.last_checkin', date('Y-m-d H:i:s'));
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Databáza nie je aktualizovaná.'];
        }
        $stats = self::stats($last);
        $payload = json_encode([
            'lic' => $c['lic'], 'install' => SysConf::installId(), 'host' => self::host(),
            'version' => app_version(), 'brand' => app_name(), 'usage' => self::usage(),
            /* štatistika používania – len počty za čas od posledného hlásenia (src/usage.php) */
            'stats' => $stats,
            'modules' => $c['modules'], 'mode' => $c['mode'], 'php' => PHP_VERSION,
            'push' => self::pushUrl(),
            'uninstall' => $uninstall,      /* úplný reset – portál uvoľní miesto inštalácie v licencii */
            /* dôkaz, že licenciu naozaj máme – bez neho portál nový kód nevydá */
            'code' => preg_match('#^(https://|http://(localhost|127\.0\.0\.1)[:/])#i', $srv) ? SysConf::get('license.code') : '',
        ], JSON_UNESCAPED_UNICODE);
        [$http, $body, $netErr] = self::post(rtrim($srv, '/') . '/api/checkin.php', (string)$payload);
        if ($http !== 200 || $body === '') {
            Usage::giveBack($stats);      /* počty sa pošlú pri ďalšom hlásení */
            SysConf::set('license.checkin_fail', (string)time());
            return ['ok' => false, 'message' => 'Licenčný portál ' . $srv . ' neodpovedá ('
                . ($http ?: $netErr ?: 'bez spojenia') . '). Skontrolujte adresu portálu a pripojenie na internet.'];
        }
        $r = json_decode($body, true);
        if (!is_array($r) || empty($r['sig']) || empty($r['data'])) {
            return ['ok' => false, 'message' => 'Licenčný portál odpovedal neočakávane.'];
        }
        /* odpoveď je podpísaná – falošný server licenciu nezruší ani nepridá */
        if (!self::verify((string)$r['data'], self::b64d((string)$r['sig']))) {
            return ['ok' => false, 'message' => 'Odpoveď licenčného portálu nemá platný podpis.'];
        }
        $d = json_decode((string)$r['data'], true) ?: [];
        if (($d['install'] ?? '') !== SysConf::installId() || abs(time() - (int)($d['ts'] ?? 0)) > 3600) {
            return ['ok' => false, 'message' => 'Odpoveď licenčného portálu nepatrí tejto inštalácii.'];
        }
        if ($uninstall) {
            return ['ok' => true, 'message' => 'Inštalácia je z licencie odhlásená.'];
        }
        if (SysConf::get('license.checkin_fail', '') !== '') {
            SysConf::set('license.checkin_fail', null);
        }
        $status = self::applyRemote($d);
        self::forget();
        $sr = (string)($d['stats'] ?? '');
        $statsMsg = $sr === 'ok'
            ? ' Štatistika odoslaná (skeny ' . (int)$stats['scans'] . ', stránky ' . (int)$stats['web_views'] . ', doklady ' . (int)$stats['docs'] . ').'
            : ($sr === 'error' ? ' Portál štatistiku nezapísal (chyba je na portáli v Štatistikách).'
            : ' Portál štatistiku neprijíma – aktualizujte licenčný portál na 1.2.0.');
        if ($sr !== 'ok') {
            Usage::giveBack($stats);
        }
        return ['ok' => true, 'status' => $status, 'message' => 'Hlásenie prebehlo, stav: '
            . (['active' => 'aktívna', 'revoked' => 'zrušená', 'install_limit' => 'prekročený počet inštalácií', 'other' => 'odpoveď patrí inej licencii',
                'unknown' => 'portál túto licenciu nepozná'][$status] ?? $status) . '.' . $statsMsg];
    }

    /**
     * Prevezme stav licencie z portálu (odpoveď na hlásenie alebo okamžité
     * oznámenie po zmene licencie). Údaje musia byť už overené podpisom.
     * Vracia stav (active / revoked / install_limit / unknown).
     */
    public static function applyRemote(array $d): string
    {
        /* správa o inej licencii, než akú inštalácia práve používa (napr. starú
           licenciu predajca zrušil po prechode na novú) – nič sa nemení */
        $forLic = (string)($d['lic'] ?? '');
        $cur = (string)(self::decode((string)SysConf::get('license.code'))['data']['lic'] ?? '');
        if ($forLic !== '' && $cur !== '' && !hash_equals($cur, $forLic)) {
            return 'other';
        }
        $status = (string)($d['status'] ?? 'active');
        if ($status === 'revoked' || $status === 'install_limit') {
            if (SysConf::get('license.revoked_at') === '') {
                SysConf::set('license.revoked_at', date('Y-m-d'));
                Audit::log('SYSTEM', 0, 'LICENSE', ($status === 'revoked' ? 'Predajca licenciu zrušil: ' : 'Prekročený počet inštalácií: ')
                    . (string)($d['message'] ?? ''));
            }
            SysConf::set('license.remote_status', $status);
        } else {
            SysConf::set('license.remote_status', $status);
            SysConf::set('license.revoked_at', null);
        }
        SysConf::set('license.remote_msg', mb_substr((string)($d['message'] ?? ''), 0, 300));
        /* zmenená / obnovená / rozšírená licencia príde sama */
        $code = preg_replace('/\s+/', '', (string)($d['code'] ?? '')) ?? '';
        if ($code !== '' && $code !== SysConf::get('license.code')) {
            $new = self::decode($code);
            $dom = strtolower(trim((string)($new['data']['domain'] ?? '')));
            if ($new['ok'] && ($dom === '' || self::domainMatches($dom))) {
                $old = self::current();
                SysConf::set('license.code', $code);
                self::forget();
                Audit::log('SYSTEM', 0, 'LICENSE', 'Licencia zmenená z portálu: ' . $new['data']['lic']
                    . ' (moduly ' . implode(', ', (array)($new['data']['mod'] ?? [])) . ')'
                    . ($old['lic'] !== '' && $old['lic'] !== $new['data']['lic'] ? ', predtým ' . $old['lic'] : ''));
            }
        }
        self::forget();
        return $status;
    }

    /**
     * POST s JSON telom: cez curl, a keď v PHP nie je (napr. lokálna inštalácia),
     * cez prúdy PHP. Vždy s overením certifikátu.
     *
     * @return array{0:int,1:string,2:string}  [HTTP kód, telo, chyba]
     */
    private static function post(string $url, string $json): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true,
                                    CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false,
                                    CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
            $body = (string)curl_exec($ch);
            return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $body, curl_error($ch)];
        }
        $ctx = stream_context_create([
            'http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $json,
                       'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0],
            'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $err = '';
        set_error_handler(static function (int $n, string $m) use (&$err): bool {
            $err = $m;
            return true;
        });
        $body = file_get_contents($url, false, $ctx, 0, 65536);
        restore_error_handler();
        $code = 0;
        $hdrs = function_exists('http_get_last_response_headers') ? (array)http_get_last_response_headers()
                                                                  : (array)($http_response_header ?? []);
        foreach ($hdrs as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$h, $m)) {
                $code = (int)$m[1];
            }
        }
        return [$code, $body === false ? '' : $body, $err];
    }

    /** Adresa, na ktorú portál pošle zmenu licencie hneď (bez čakania na hlásenie). */
    public static function pushUrl(): string
    {
        try {
            $base = PasswordReset::baseUrl();
        } catch (Throwable) {
            return '';
        }
        /* volá sa z public/index.php alebo public/install.php – obe ležia vedľa license_push.php */
        $base = preg_replace('#/(scan|api)$#', '', rtrim($base, '/')) ?? $base;
        /* koreňový .htaccess prepisuje /wms/x na /wms/public/x – adresa bez „/public“ funguje vždy */
        $base = preg_replace('#/public$#', '', $base) ?? $base;
        return $base . '/license_push.php';
    }

    /* ============================ POMOCNÉ ============================ */

    public static function host(): string
    {
        $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($h === '') {
            $h = strtolower((string)parse_url((string)cfg('app.base_url', ''), PHP_URL_HOST));
        }
        return preg_replace('/:\d+$/', '', $h) ?? $h;
    }

    public static function domainMatches(string $dom): bool
    {
        $h = self::host();
        if ($h === '' || $h === 'localhost' || $h === '127.0.0.1' || PHP_SAPI === 'cli') {
            return true;
        }
        $dom = ltrim($dom, '.');
        return $h === $dom || str_ends_with($h, '.' . $dom);
    }

    private static function days(int $n): string
    {
        $n = abs($n);
        return $n === 1 ? 'deň' : ($n >= 2 && $n <= 4 ? 'dni' : 'dní');
    }

    /** Text pre stav (na stránku licencie a hlavičku). */
    public static function modeLabel(string $mode): string
    {
        return ['trial' => 'Skúšobná verzia', 'licensed' => 'Licencovaná', 'expired' => 'Neplatná / vypršaná',
                'invalid' => 'Neplatný kód'][$mode] ?? $mode;
    }
}
