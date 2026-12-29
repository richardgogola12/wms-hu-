<?php
declare(strict_types=1);

/**
 * Ukážkové (demo) dáta – voliteľne pri inštalácii alebo v Správa systému.
 *
 * Založí dve vymyslené spoločnosti, tri sklady s lokáciami, 1000 kariet
 * tovaru, partnerov, ceny, doklady všetkých typov (príjemky, výdajky,
 * prevodky, vratky), objednávky u dodávateľa aj od odberateľa, inventúru
 * (uzavretú aj rozpracovanú), súpravy, reklamáciu, blokovanú zásobu,
 * zásielku, vlnu vychystávania a skladníkov. Doklady sa realizujú cez
 * bežnú logiku skladu (Stock::postDocument a ďalšie), takže zásoby,
 * pohyby, ocenenie aj prehľady sedia presne ako pri skutočnej práci.
 *
 * Všetky mená, firmy, IČO a EAN sú vymyslené. Generátor je deterministický
 * (rovnaké dáta pri každom spustení).
 */
final class DemoData
{
    /** @var string[] */
    private static array $log = [];
    /** @var string[] */
    private static array $warn = [];
    private static int $uid = 0;

    /** Sú v systéme už nejaké skladové karty? (demo patrí len do prázdneho systému) */
    public static function hasData(): bool
    {
        return (int)DB::val('SELECT COUNT(*) FROM products', [], 0) > 0
            || (int)DB::val('SELECT COUNT(*) FROM documents', [], 0) > 0;
    }

    /**
     * Nahrá ukážkové dáta. $userId = správca, ktorý dostane prístup do
     * oboch firiem. Vracia ['ok', 'log' => [...], 'warn' => [...], 'users' => [...]].
     */
    public static function load(int $userId): array
    {
        self::$log = [];
        self::$warn = [];
        self::$uid = $userId;
        @set_time_limit(600);
        @ini_set('memory_limit', '512M');
        mt_srand(20261229);
        $saved = $_SESSION ?? [];
        $_SESSION['uid'] = $userId;
        $_SESSION['is_superadmin'] = 1;
        $_SESSION['username'] = (string)DB::val('SELECT username FROM users WHERE id = :u', ['u' => $userId], 'system');
        $users = [];
        try {
            $adminRole = (int)DB::val("SELECT id FROM roles WHERE code = 'ADMIN' AND company_id IS NULL");

            /* ---------------- firma 1: veľkoobchod, 2 sklady ---------------- */
            $c1 = self::company('HORIZONT', 'Horizont Distribúcia s.r.o.', '50123456', 'Mlynské nivy 48', 'Bratislava', '821 09',
                                'Centrálny sklad Bratislava', $adminRole, $userId);
            $w1 = (int)DB::val('SELECT id FROM warehouses WHERE company_id = :c ORDER BY id LIMIT 1', ['c' => $c1]);
            $w2 = DB::insert('warehouses', ['company_id' => $c1, 'code' => 'SKL02', 'name' => 'Pobočka Košice',
                                            'street' => 'Priemyselná 7', 'city' => 'Košice', 'zip' => '040 01', 'is_active' => 1, 'sort_order' => 2]);
            self::locations($w1, 'ABC', 6, 4);
            self::locations($w2, 'AB', 4, 3);

            /* ---------------- firma 2: servis, 1 sklad ---------------- */
            $c2 = self::company('TECHNO', 'Techno Servis a.s.', '50987654', 'Kragujevská 12', 'Žilina', '010 01',
                                'Servisný sklad Žilina', $adminRole, $userId);
            $w3 = (int)DB::val('SELECT id FROM warehouses WHERE company_id = :c ORDER BY id LIMIT 1', ['c' => $c2]);
            self::locations($w3, 'AB', 4, 3);
            self::$log[] = '2 spoločnosti, 3 sklady s lokáciami';

            /* ---------------- firma 1: číselníky ---------------- */
            self::ctx($c1);
            $cats1 = self::categories($c1, ['ELI' => 'Elektroinštalácia', 'KAB' => 'Káble a vodiče', 'OSV' => 'Osvetlenie',
                'NAR' => 'Ručné náradie', 'ELN' => 'Elektrické náradie', 'SPO' => 'Spojovací materiál', 'OOP' => 'Ochranné pomôcky',
                'CIS' => 'Čistiace prostriedky', 'KAN' => 'Kancelárske potreby', 'ZAH' => 'Záhrada', 'BAT' => 'Batérie a nabíjačky',
                'SAD' => 'Súpravy a sady']);
            $sup1 = self::partners($c1, 'SUPPLIER', 10);
            $cus1 = self::partners($c1, 'CUSTOMER', 16);
            $p1 = self::products($c1, 'HZ', $cats1, 800, $sup1);
            self::prices($c1, $p1, $sup1);
            $carrier = DB::insert('carriers', ['company_id' => $c1, 'code' => 'SPS', 'name' => 'Rýchla kuriérska služba (demo)',
                                               'tracking_url' => '', 'is_active' => 1]);
            self::currency($c1);
            self::$log[] = 'Horizont: 12 kategórií, 26 partnerov, 800 kariet tovaru, cenníky';

            /* počiatočné stavy – 3 príjemky od dodávateľov pred 75 dňami */
            $stockable = array_values(array_filter($p1, static fn($p) => !$p['kit'] && !$p['serial']));
            $chunks = array_chunk($stockable, (int)ceil(count($stockable) / 3));
            foreach ($chunks as $i => $chunk) {
                $lines = [];
                foreach ($chunk as $p) {
                    $lines[] = self::line($p, (float)mt_rand(20, 400), $p['buy'], self::loc($w1), $p['batch']);
                }
                self::doc($c1, 'PR', $w1, $sup1[$i]['id'], -75 + $i, $lines, 'Počiatočný stav – ukážkové dáta');
            }
            /* sériové čísla – príjem po kusoch so sériovými číslami */
            $ser = array_values(array_filter($p1, static fn($p) => $p['serial']));
            if ($ser) {
                $lines = [];
                foreach ($ser as $p) {
                    $lines[] = self::line($p, 5, $p['buy'], self::loc($w1), '') + ['serials' => self::serials($p['code'], 5)];
                }
                self::doc($c1, 'PR', $w1, $sup1[3]['id'], -70, $lines, 'Príjem prístrojov so sériovými číslami');
            }
            /* priebežné príjemky a výdajky (posledných ~60 dní) */
            for ($d = 0; $d < 8; $d++) {
                $lines = [];
                foreach (self::pick($stockable, mt_rand(6, 18)) as $p) {
                    $lines[] = self::line($p, (float)mt_rand(10, 120), $p['buy'], self::loc($w1), $p['batch']);
                }
                self::doc($c1, 'PR', $w1, $sup1[$d % count($sup1)]['id'], -60 + $d * 7, $lines, 'Doplnenie zásob');
            }
            for ($d = 0; $d < 12; $d++) {
                $lines = [];
                foreach (self::pick($stockable, mt_rand(4, 14)) as $p) {
                    $lines[] = self::line($p, (float)mt_rand(1, 12), $p['sell'], 0, '');
                }
                self::doc($c1, 'VY', $w1, $cus1[$d % count($cus1)]['id'], -55 + $d * 4, $lines, 'Predaj odberateľovi');
            }
            /* prevodky do pobočky Košice */
            $moved = [];
            for ($d = 0; $d < 2; $d++) {
                $lines = [];
                foreach (self::pick($stockable, 10) as $p) {
                    $moved[] = $p;
                    $lines[] = self::line($p, (float)mt_rand(5, 15), $p['buy'], 0, '') + ['target_location_id' => self::loc($w2)];
                }
                self::doc($c1, 'PP', $w1, null, -30 + $d * 10, $lines, 'Zásobovanie pobočky', $w2);
            }
            /* výdaj z pobočky – len tovar, ktorý tam prevodkami prišiel */
            $lines = [];
            foreach (self::pick($moved ?: $stockable, 3) as $p) {
                $lines[] = self::line($p, 1, $p['sell'], 0, '');
            }
            self::doc($c1, 'VY', $w2, $cus1[2]['id'], -3, $lines, 'Predaj na pobočke', null, true, true);
            /* vratky */
            $lines = [self::line($stockable[5], 2, $stockable[5]['sell'], self::loc($w1), $stockable[5]['batch'])];
            self::doc($c1, 'VO', $w1, $cus1[0]['id'], -12, $lines, 'Vrátený tovar – nesprávna objednávka');
            $lines = [self::line($stockable[9], 3, $stockable[9]['buy'], 0, '')];      /* šarža sa vezme zo skladu */
            self::doc($c1, 'VD', $w1, $sup1[1]['id'], -8, $lines, 'Vrátenie poškodeného tovaru dodávateľovi');

            /* rozpracované doklady – na vychystanie skenerom, prevod, vlnu */
            $drafts = [];
            for ($d = 0; $d < 3; $d++) {
                $lines = [];
                foreach (self::pick($stockable, mt_rand(3, 6)) as $p) {
                    $lines[] = self::line($p, (float)mt_rand(1, 5), $p['sell'], 0, '');
                }
                $drafts[] = self::doc($c1, 'VY', $w1, $cus1[($d + 5) % count($cus1)]['id'], -1, $lines, 'Čaká na vychystanie', null, false);
            }
            $lines = [];
            foreach (self::pick($stockable, 4) as $p) {
                $lines[] = self::line($p, 2, $p['buy'], 0, '') + ['target_location_id' => self::loc($w2)];
            }
            self::doc($c1, 'PP', $w1, null, 0, $lines, 'Prevod na pobočku – na vychystanie skenerom', $w2, false);
            $lines = [];
            foreach (self::pick($stockable, 5) as $p) {
                $lines[] = self::line($p, (float)mt_rand(5, 30), $p['buy'], self::loc($w1), $p['batch']);
            }
            self::doc($c1, 'PR', $w1, $sup1[4]['id'], 0, $lines, 'Očakávaná dodávka – na kontrolu príjmu skenerom', null, false);

            /* vlna vychystávania z dvoch rozpracovaných výdajok */
            self::tryRun('Vlna vychystávania', static function () use ($c1, $w1, $drafts) {
                $r = Waves::create($c1, $w1, array_slice($drafts, 0, 2), 'BY_LOCATION', self::$uid);
                if (!empty($r['ok']) && !empty($r['wave_id'])) {
                    Waves::start((int)$r['wave_id'], self::$uid);
                }
                return $r;
            });

            /* objednávky u dodávateľa */
            self::purchaseOrders($c1, $w1, $sup1, $stockable);
            /* objednávky od odberateľov */
            self::salesOrders($c1, $w1, $cus1, $stockable);
            /* súpravy */
            self::kits($c1, $w1, $p1, $stockable);
            /* reklamácia, blokovaná zásoba, zásielka */
            self::claimBlockShipment($c1, $w1, $cus1, $stockable, $carrier);
            /* inventúry: uzavretá (zóna B) a rozpracovaná (zóna C) */
            self::inventories($c1, $w1);

            /* ---------------- firma 2 ---------------- */
            self::ctx($c2);
            $cats2 = self::categories($c2, ['DIE' => 'Náhradné diely', 'ELK' => 'Elektronika', 'POC' => 'Počítače a príslušenstvo',
                'SIE' => 'Sieťové prvky', 'SPT' => 'Spotrebný materiál']);
            $sup2 = self::partners($c2, 'SUPPLIER', 4);
            $cus2 = self::partners($c2, 'CUSTOMER', 6);
            $p2 = self::products($c2, 'TS', $cats2, 200, $sup2);
            self::prices($c2, $p2, $sup2);
            $st2 = array_values(array_filter($p2, static fn($p) => !$p['kit'] && !$p['serial']));
            $lines = [];
            foreach ($st2 as $p) {
                $lines[] = self::line($p, (float)mt_rand(5, 80), $p['buy'], self::loc($w3), $p['batch']);
            }
            self::doc($c2, 'PR', $w3, $sup2[0]['id'], -40, $lines, 'Počiatočný stav – ukážkové dáta');
            for ($d = 0; $d < 5; $d++) {
                $lines = [];
                foreach (self::pick($st2, mt_rand(3, 8)) as $p) {
                    $lines[] = self::line($p, (float)mt_rand(1, 6), $p['sell'], 0, '');
                }
                self::doc($c2, 'VY', $w3, $cus2[$d % count($cus2)]['id'], -30 + $d * 6, $lines, 'Výdaj na servisnú zákazku');
            }
            $lines = [];
            foreach (self::pick($st2, 6) as $p) {
                $lines[] = self::line($p, (float)mt_rand(5, 20), $p['buy'], self::loc($w3), $p['batch']);
            }
            self::doc($c2, 'PR', $w3, $sup2[1]['id'], -5, $lines, 'Doplnenie dielov');
            self::$log[] = 'Techno Servis: 5 kategórií, 10 partnerov, 200 kariet tovaru, doklady';

            /* ---------------- ľudia ---------------- */
            $users = self::people($c1, $c2, $w1);

            self::ctx($c1);
            $_SESSION = $saved;
            return ['ok' => true, 'log' => self::$log, 'warn' => self::$warn, 'users' => $users];
        } catch (Throwable $e) {
            $_SESSION = $saved;
            self::$warn[] = 'Nahrávanie sa zastavilo: ' . $e->getMessage();
            return ['ok' => false, 'log' => self::$log, 'warn' => self::$warn, 'users' => $users];
        }
    }

    /** Výsledok pre obrazovku (inštalátor aj Správa systému). Heslá a PINy sa ukážu len raz. */
    public static function reportHtml(array $r): string
    {
        $e = static fn(string $x): string => htmlspecialchars($x, ENT_QUOTES, 'UTF-8');
        $o = '<div class="' . ($r['ok'] ? 'okb' : 'err') . '">' . ($r['ok'] ? 'Ukážkové dáta sú nahrané.' : 'Ukážkové dáta sa nahrali len čiastočne.') . '</div>';
        if (!empty($r['log'])) {
            $o .= '<ul style="margin:6px 0 10px 18px;padding:0">';
            foreach ($r['log'] as $l) {
                $o .= '<li>' . $e((string)$l) . '</li>';
            }
            $o .= '</ul>';
        }
        if (!empty($r['warn'])) {
            $o .= '<details style="margin:6px 0"><summary>Upozornenia (' . count($r['warn']) . ')</summary><ul style="margin:6px 0 0 18px;padding:0">';
            foreach (array_slice($r['warn'], 0, 50) as $w) {
                $o .= '<li>' . $e((string)$w) . '</li>';
            }
            $o .= '</ul></details>';
        }
        if (!empty($r['users'])) {
            $o .= '<p style="margin:12px 0 4px"><b>Ukážkoví používatelia</b> – heslo a PIN do skenera sa zobrazujú <b>len teraz</b>, '
                . 'zapíšte si ich (alebo ich neskôr zmeňte v Používateľoch):</p>'
                . '<table style="border-collapse:collapse;width:100%;font-size:13px"><tr style="text-align:left"><th>Meno</th><th>Prihlasovacie meno</th>'
                . '<th>Rola</th><th>Heslo</th><th>PIN</th></tr>';
            foreach ($r['users'] as $u) {
                $o .= '<tr style="border-top:1px solid #e3e8ee"><td>' . $e($u['name']) . '</td><td><code>' . $e($u['login']) . '</code></td><td>'
                    . $e($u['role']) . '</td><td><code>' . $e($u['password']) . '</code></td><td><code>' . $e($u['pin']) . '</code></td></tr>';
            }
            $o .= '</table>';
        }
        return $o;
    }

    /* ======================================================================= */

    private static function ctx(int $cid): void
    {
        $_SESSION['company_id'] = $cid;
        Auth::clearWarehouseCache();
        if (method_exists('Stock', 'forgetValuation')) {
            Stock::forgetValuation();
        }
    }

    private static function company(string $code, string $name, string $ico, string $street, string $city, string $zip,
                                    string $whName, int $role, int $uid): int
    {
        $code = self::freeCode('companies', 'code', $code);
        $cid = Auth::createCompany(['code' => $code, 'name' => $name, 'ico' => $ico, 'dic' => '20' . $ico,
                                    'ic_dph' => 'SK20' . $ico, 'street' => $street, 'city' => $city, 'zip' => $zip]);
        DB::q('UPDATE warehouses SET name = :n, city = :c WHERE company_id = :i', ['n' => $whName, 'c' => $city, 'i' => $cid]);
        DB::q("UPDATE companies SET email = :e, phone = '+421 2 000 000 00' WHERE id = :i",
              ['e' => 'info@' . strtolower($code) . '.example', 'i' => $cid]);
        if (!DB::val('SELECT id FROM user_companies WHERE user_id = :u AND company_id = :c', ['u' => $uid, 'c' => $cid])) {
            DB::insert('user_companies', ['user_id' => $uid, 'company_id' => $cid, 'role_id' => $role, 'is_default' => 0]);
        }
        return $cid;
    }

    private static function freeCode(string $table, string $col, string $code): string
    {
        $c = $code;
        for ($i = 2; $i < 100 && DB::val("SELECT COUNT(*) FROM $table WHERE $col = :c", ['c' => $c], 0) > 0; $i++) {
            $c = $code . $i;
        }
        return $c;
    }

    /** @var array<int,int[]> */
    private static array $locs = [];

    private static function locations(int $wh, string $zones, int $racks, int $levels): void
    {
        foreach (str_split($zones) as $z) {
            for ($r = 1; $r <= $racks; $r++) {
                for ($l = 1; $l <= $levels; $l++) {
                    $code = sprintf('%s-%02d-%02d', $z, $r, $l);
                    if (DB::val('SELECT id FROM locations WHERE warehouse_id = :w AND code = :c', ['w' => $wh, 'c' => $code])) {
                        continue;
                    }
                    DB::insert('locations', ['warehouse_id' => $wh, 'code' => $code, 'name' => 'Regál ' . $z . $r . ', poschodie ' . $l,
                                             'zone' => $z, 'rack' => $z . sprintf('%02d', $r), 'shelf_level' => (string)$l, 'is_active' => 1]);
                }
            }
        }
        self::$locs[$wh] = array_map('intval', array_column(
            DB::all("SELECT id FROM locations WHERE warehouse_id = :w AND code NOT IN ('PRIJEM','EXPED') ORDER BY code", ['w' => $wh]), 'id'));
    }

    private static function loc(int $wh): int
    {
        $l = self::$locs[$wh] ?? [];
        return $l ? $l[mt_rand(0, count($l) - 1)] : 0;
    }

    private static function categories(int $cid, array $list): array
    {
        $out = [];
        foreach ($list as $code => $name) {
            $out[$code] = DB::insert('product_categories', ['company_id' => $cid, 'code' => $code, 'name' => $name, 'is_active' => 1]);
        }
        return $out;
    }

    private static function partners(int $cid, string $type, int $n): array
    {
        $first = ['Elektro', 'Tech', 'Stavmat', 'Domov', 'Profi', 'Servis', 'Market', 'Trade', 'Montáže', 'Dielne', 'Agro', 'Kovo',
                  'Svetlo', 'Energo', 'Infra', 'Logis', 'Mega', 'Nova', 'Sever', 'Juh', 'Západ', 'Východ', 'Alfa', 'Beta'];
        $second = ['Plus', 'Centrum', 'Partner', 'Expert', 'Group', 'Slovakia', 'Shop', 'Pro', 'Line', 'Point'];
        $cities = [['Bratislava', '811 01'], ['Trnava', '917 01'], ['Nitra', '949 01'], ['Trenčín', '911 01'], ['Žilina', '010 01'],
                   ['Banská Bystrica', '974 01'], ['Prešov', '080 01'], ['Košice', '040 01'], ['Nové Zámky', '940 01'], ['Komárno', '945 01']];
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $name = $first[mt_rand(0, count($first) - 1)] . $second[mt_rand(0, count($second) - 1)] . ($type === 'SUPPLIER' ? ' s.r.o.' : ($i % 3 ? ' s.r.o.' : ' a.s.'));
            [$city, $zip] = $cities[$i % count($cities)];
            $ico = (string)mt_rand(30000000, 59999999);
            $code = ($type === 'SUPPLIER' ? 'D' : 'O') . sprintf('%03d', $i + 1);
            $id = DB::insert('partners', [
                'company_id' => $cid, 'code' => $code, 'name' => $name, 'partner_type' => $type,
                'ico' => $ico, 'dic' => '20' . substr($ico, 0, 8), 'ic_dph' => 'SK20' . substr($ico, 0, 8),
                'street' => ['Hlavná', 'Priemyselná', 'Školská', 'Záhradná', 'Nová', 'Dlhá'][$i % 6] . ' ' . mt_rand(1, 120),
                'city' => $city, 'zip' => $zip, 'country' => 'Slovensko',
                'email' => 'objednavky@' . strtolower(preg_replace('/[^A-Za-z]/', '', $name)) . '.example',
                'phone' => '+421 9' . mt_rand(10, 49) . ' ' . mt_rand(100, 999) . ' ' . mt_rand(100, 999),
                'contact_person' => ['Ján Novák', 'Mária Kováčová', 'Peter Horváth', 'Eva Szabóová', 'Martin Varga'][$i % 5],
                'discount_pct' => $type === 'CUSTOMER' ? [0, 0, 3, 5, 10][$i % 5] : 0,
                'note' => 'Vymyslený partner – ukážkové dáta', 'is_active' => 1,
            ]);
            $out[] = ['id' => $id, 'name' => $name];
        }
        return $out;
    }

    private static function ean(string $base12): string
    {
        $s = 0;
        for ($i = 0; $i < 12; $i++) {
            $s += (int)$base12[$i] * ($i % 2 ? 3 : 1);
        }
        return $base12 . ((10 - $s % 10) % 10);
    }

    /** Karty tovaru. Vracia [[id, code, unit, buy, sell, batch, serial, kit, cat], …] */
    private static function products(int $cid, string $prefix, array $cats, int $n, array $sup): array
    {
        $units = [];
        foreach (DB::all('SELECT id, code FROM units') as $u) {
            $units[$u['code']] = (int)$u['id'];
        }
        if (!isset($units['ks'])) {
            $units['ks'] = $units ? (int)reset($units) : (int)DB::insert('units', ['code' => 'ks', 'name' => 'Kus', 'decimals' => 0]);
        }
        $catalog = [
            'ELI' => [['Zásuvka', ['jednoduchá', 'dvojitá', 's krytom', 'IP44'], 'ks'], ['Vypínač', ['č. 1', 'č. 5', 'č. 6', 'č. 7'], 'ks'],
                      ['Istič', ['B6', 'B10', 'B16', 'C16', 'C25'], 'ks'], ['Krabica inštalačná', ['KU 68', 'KO 97', 'KR 97'], 'ks'],
                      ['Svorka', ['WAGO 2x', 'WAGO 3x', 'WAGO 5x'], 'bal']],
            'KAB' => [['Kábel CYKY', ['3x1,5', '3x2,5', '5x2,5', '5x4'], 'm'], ['Vodič CY', ['1,5 modrý', '2,5 čierny', '4 zeleno-žltý'], 'm'],
                      ['Kábel UTP', ['Cat5e', 'Cat6', 'Cat6a'], 'm'], ['Predlžovací kábel', ['3 m', '5 m', '10 m', '25 m'], 'ks']],
            'OSV' => [['LED žiarovka', ['E27 9W', 'E27 13W', 'E14 5W', 'GU10 6W'], 'ks'], ['LED panel', ['30x30', '60x60', '30x120'], 'ks'],
                      ['Svietidlo', ['stropné', 'nástenné', 'priemyselné', 'vonkajšie'], 'ks'], ['LED pásik', ['2 m', '5 m', '10 m'], 'ks']],
            'NAR' => [['Skrutkovač', ['PH1', 'PH2', 'plochý 4', 'plochý 6', 'torx T20'], 'ks'], ['Kliešte', ['kombinované', 'štípacie', 'odizolovacie'], 'ks'],
                      ['Kladivo', ['300 g', '500 g', '1000 g'], 'ks'], ['Kľúč očko-vidlicový', ['10', '13', '17', '19'], 'ks'],
                      ['Meter zvinovací', ['3 m', '5 m', '8 m'], 'ks']],
            'ELN' => [['Vŕtačka akumulátorová', ['12 V', '18 V'], 'ks'], ['Uhlová brúska', ['125 mm', '230 mm'], 'ks'],
                      ['Priamočiara píla', ['550 W', '750 W'], 'ks'], ['Vrták do betónu', ['6 mm', '8 mm', '10 mm', '12 mm'], 'ks']],
            'SPO' => [['Skrutka do dreva', ['3,5x30', '4x40', '5x60', '6x80'], 'bal'], ['Hmoždinka', ['6 mm', '8 mm', '10 mm'], 'bal'],
                      ['Matica M', ['6', '8', '10', '12'], 'bal'], ['Podložka', ['M6', 'M8', 'M10'], 'bal']],
            'OOP' => [['Pracovné rukavice', ['S', 'M', 'L', 'XL'], 'ks'], ['Ochranné okuliare', ['číre', 'tónované'], 'ks'],
                      ['Respirátor', ['FFP2', 'FFP3'], 'bal'], ['Reflexná vesta', ['M', 'L', 'XL'], 'ks']],
            'CIS' => [['Čistič na podlahy', ['1 l', '5 l'], 'ks'], ['Dezinfekcia', ['0,5 l', '1 l', '5 l'], 'ks'],
                      ['Odmasťovač', ['0,5 l', '1 l'], 'ks'], ['Mydlo tekuté', ['0,5 l', '5 l'], 'ks']],
            'KAN' => [['Papier A4', ['80 g', '100 g'], 'bal'], ['Pero guľôčkové', ['modré', 'čierne', 'červené'], 'ks'],
                      ['Zakladač', ['5 cm', '7,5 cm'], 'ks'], ['Lepiaca páska', ['19 mm', '48 mm'], 'ks']],
            'ZAH' => [['Záhradná hadica', ['1/2" 20 m', '3/4" 25 m'], 'ks'], ['Rýľ', ['špicatý', 'rovný'], 'ks'],
                      ['Hnojivo', ['univerzálne 5 kg', 'trávnikové 10 kg'], 'ks'], ['Postrekovač', ['5 l', '8 l'], 'ks']],
            'BAT' => [['Batéria', ['AA', 'AAA', '9V', 'CR2032'], 'bal'], ['Nabíjačka', ['AA/AAA', 'USB-C 20 W', 'autonabíjačka'], 'ks'],
                      ['Powerbanka', ['10 000 mAh', '20 000 mAh'], 'ks']],
            'SAD' => [['Sada', ['montážna', 'elektrikárska'], 'ks']],
            'DIE' => [['Ložisko', ['6201', '6202', '6203', '6204', '6205'], 'ks'], ['Remeň klinový', ['A30', 'A40', 'B40', 'B50'], 'ks'],
                      ['Tesnenie', ['O-krúžok 10', 'O-krúžok 20', 'gufero 30'], 'ks'], ['Filter', ['olejový', 'vzduchový', 'palivový'], 'ks']],
            'ELK' => [['Napájací zdroj', ['12 V 2 A', '24 V 5 A'], 'ks'], ['Relé', ['12 V', '24 V', '230 V'], 'ks'],
                      ['Senzor', ['teploty', 'pohybu', 'vlhkosti'], 'ks'], ['Multimeter', ['digitálny', 'kliešťový'], 'ks']],
            'POC' => [['Notebook', ['14"', '15,6"'], 'ks'], ['Monitor', ['24"', '27"'], 'ks'], ['Myš', ['drôtová', 'bezdrôtová'], 'ks'],
                      ['Klávesnica', ['SK', 'CZ', 'US'], 'ks'], ['SSD disk', ['500 GB', '1 TB', '2 TB'], 'ks']],
            'SIE' => [['Switch', ['8 portov', '16 portov', '24 portov'], 'ks'], ['Router', ['domáci', 'firemný'], 'ks'],
                      ['Prístupový bod Wi-Fi', ['interiér', 'exteriér'], 'ks'], ['Patch kábel', ['0,5 m', '1 m', '2 m', '5 m'], 'ks']],
            'SPT' => [['Termopasta', ['4 g', '20 g'], 'ks'], ['Čistiaci sprej', ['400 ml'], 'ks'], ['Sťahovacie pásky', ['100 ks', '500 ks'], 'bal'],
                      ['Spájkovací cín', ['100 g', '250 g'], 'ks']],
        ];
        $brands = ['Profi', 'Basic', 'Max', 'Eco', 'Pro', 'Industrial', 'Home'];
        $items = [];
        foreach ($cats as $ck => $catId) {
            foreach ($catalog[$ck] ?? [] as [$base, $vars, $unit]) {
                foreach ($vars as $v) {
                    foreach ($brands as $b) {
                        $items[] = [$ck, $catId, $base . ' ' . $v . ' ' . $b, $unit];
                    }
                }
            }
        }
        /* rovnomerne zo všetkých kategórií, presne $n kusov */
        $pickN = [];
        $step = count($items) / max(1, $n);
        for ($i = 0; $i < $n && $items; $i++) {
            $pickN[] = $items[(int)floor($i * $step) % count($items)];
        }
        $seen = [];
        $out = [];
        $num = 0;
        foreach ($pickN as [$ck, $catId, $name, $unit]) {
            $num++;
            if (isset($seen[$name])) {
                $name .= ' (' . $num . ')';
            }
            $seen[$name] = 1;
            $code = sprintf('%s-%05d', $prefix, $num);
            $buy = round(mt_rand(30, 25000) / 100 * ($ck === 'POC' || $ck === 'ELN' ? 4 : 1), 2);
            $sell = round($buy * (1.25 + mt_rand(0, 40) / 100), 2);
            $batch = in_array($ck, ['CIS', 'ZAH', 'SPT'], true) && $num % 2 === 0;
            $serial = in_array($ck, ['ELN', 'POC'], true) && $num % 9 === 0;
            $kit = $ck === 'SAD';
            $id = DB::insert('products', [
                'company_id' => $cid, 'code' => $code, 'ean' => self::ean('858' . sprintf('%04d', $cid % 10000) . sprintf('%05d', $num)),
                'name' => mb_substr($name, 0, 200), 'description' => 'Ukážková karta tovaru (vymyslená).',
                'category_id' => $catId, 'unit_id' => $units[$unit] ?? $units['ks'], 'vat_rate' => 23,
                'purchase_price' => $buy, 'sale_price' => $sell,
                'min_stock' => $num % 5 === 0 ? mt_rand(10, 60) : 0, 'max_stock' => $num % 5 === 0 ? mt_rand(200, 600) : 0,
                'default_supplier_id' => $sup[$num % count($sup)]['id'], 'pack_size' => $unit === 'bal' ? 10 : 1,
                'weight_kg' => round(mt_rand(5, 5000) / 1000, 3), 'volume_m3' => round(mt_rand(1, 500) / 100000, 4),
                'batch_tracked' => $batch ? 1 : 0, 'serial_tracked' => $serial ? 1 : 0, 'allow_negative' => 0, 'is_active' => 1,
            ]);
            if ($unit === 'bal') {
                DB::insert('product_barcodes', ['company_id' => $cid, 'product_id' => $id,
                                                'code' => self::ean('859' . sprintf('%04d', $cid % 10000) . sprintf('%05d', $num)),
                                                'pack_qty' => 10, 'note' => 'Kartón 10 bal.']);
            }
            $out[] = ['id' => $id, 'code' => $code, 'unit' => $units[$unit] ?? $units['ks'], 'buy' => $buy, 'sell' => $sell,
                      'batch' => $batch, 'serial' => $serial, 'kit' => $kit, 'cat' => $ck];
        }
        return $out;
    }

    private static function prices(int $cid, array $prods, array $sup): void
    {
        $lvl = DB::insert('price_levels', ['company_id' => $cid, 'code' => 'VOC', 'name' => 'Veľkoobchod', 'kind' => 'FIXED',
                                           'value' => 0, 'is_default' => 0, 'is_active' => 1, 'sort_order' => 2]);
        foreach (array_slice($prods, 0, 120) as $i => $p) {
            DB::insert('product_prices', ['company_id' => $cid, 'product_id' => $p['id'], 'price_level_id' => $lvl,
                                          'price' => round($p['sell'] * 0.9, 2), 'min_quantity' => 0, 'is_action' => 0, 'created_by' => self::$uid]);
            if ($i % 4 === 0) {
                DB::insert('supplier_prices', ['company_id' => $cid, 'partner_id' => $sup[$i % count($sup)]['id'], 'product_id' => $p['id'],
                                               'unit_price' => round($p['buy'] * 0.97, 4), 'min_qty' => 10, 'valid_from' => date('Y-m-d', strtotime('-90 days')),
                                               'supplier_code' => 'SUP-' . $p['code'], 'note' => 'Cena pri odbere od 10 ks', 'created_by' => self::$uid]);
            }
        }
        /* akcia na 10 tovarov (zľava 15 %, platí mesiac) */
        $base = (int)DB::val("SELECT id FROM price_levels WHERE company_id = :c AND is_default = 1", ['c' => $cid], 0);
        if ($base) {
            foreach (array_slice($prods, 200, 10) as $p) {
                DB::insert('product_prices', ['company_id' => $cid, 'product_id' => $p['id'], 'price_level_id' => $base,
                                              'price' => round($p['sell'] * 0.85, 2), 'min_quantity' => 0, 'is_action' => 1,
                                              'valid_from' => date('Y-m-d'), 'valid_to' => date('Y-m-d', strtotime('+30 days')),
                                              'note' => 'Akcia – ukážka', 'created_by' => self::$uid]);
            }
        }
    }

    private static function currency(int $cid): void
    {
        if (DB::val("SELECT id FROM currencies WHERE company_id = :c AND code = 'CZK'", ['c' => $cid])) {
            return;
        }
        $id = DB::insert('currencies', ['company_id' => $cid, 'code' => 'CZK', 'name' => 'Česká koruna', 'symbol' => 'Kč',
                                        'decimals' => 2, 'unit' => 1, 'is_home' => 0, 'is_active' => 1, 'sort_order' => 2]);
        DB::insert('exchange_rates', ['company_id' => $cid, 'currency_id' => $id, 'valid_from' => date('Y-m-d', strtotime('-90 days')),
                                      'rate' => 0.0398, 'note' => 'Ukážkový kurz', 'created_by' => self::$uid]);
    }

    private static function pick(array $list, int $n): array
    {
        $out = [];
        $n = min($n, count($list));
        $keys = array_rand($list, max(1, $n));
        foreach ((array)$keys as $k) {
            $out[] = $list[$k];
        }
        return $out;
    }

    private static function line(array $p, float $qty, float $price, int $loc, bool|string $batch): array
    {
        $b = '';
        $exp = null;
        if ($batch === true) {
            $b = 'L' . date('ym', strtotime('-' . mt_rand(1, 6) . ' months')) . '-' . mt_rand(10, 99);
            $exp = date('Y-m-d', strtotime('+' . mt_rand(60, 700) . ' days'));
        } elseif (is_string($batch)) {
            $b = $batch;
        }
        return ['p' => $p, 'qty' => $qty, 'price' => $price, 'loc' => $loc, 'batch' => $b, 'exp' => $exp];
    }

    private static function serials(string $code, int $n): string
    {
        $s = [];
        for ($i = 1; $i <= $n; $i++) {
            $s[] = 'SN' . preg_replace('/\D/', '', $code) . sprintf('%03d', mt_rand(100, 999)) . $i;
        }
        return implode("\n", $s);
    }

    /** Doklad: založí, naplní a (keď $post) zrealizuje bežnou logikou skladu. */
    private static function doc(int $cid, string $type, int $wh, ?int $partner, int $dayOffset, array $lines, string $note,
                                ?int $targetWh = null, bool $post = true, bool $outFromAny = false): int
    {
        $open = false;
        try {
            $series = Numbering::defaultSeriesId($cid, $type);
            $cur = (int)DB::val('SELECT home_currency_id FROM companies WHERE id = :c', ['c' => $cid], 0);
            DB::begin();
            $open = true;
            $id = DB::insert('documents', [
                'company_id' => $cid, 'doc_type' => $type, 'series_id' => $series,
                'number' => Numbering::nextDocumentNumber($cid, $series),
                'doc_date' => date('Y-m-d', strtotime(($dayOffset >= 0 ? '+' : '') . $dayOffset . ' days')),
                'warehouse_id' => $wh, 'target_warehouse_id' => $targetWh, 'partner_id' => $partner,
                'currency_id' => $cur ?: null, 'exchange_rate' => 1, 'status' => 'DRAFT', 'note' => $note,
                'created_by' => self::$uid,
            ]);
            $n = 0;
            $serialLines = [];
            foreach ($lines as $l) {
                $p = $l['p'];
                $out = in_array($type, ['VY', 'VD', 'PP'], true);
                /* výdaj šarže: zoberie sa šarža, ktorá je na sklade */
                $batch = $l['batch'];
                if ($out && $p['batch'] && $batch === '') {
                    $batch = (string)DB::val('SELECT batch_no FROM stock_items WHERE company_id = :c AND warehouse_id = :w AND product_id = :p
                                               AND quantity > 0 ORDER BY quantity DESC LIMIT 1', ['c' => $cid, 'w' => $wh, 'p' => $p['id']], '');
                }
                $itemId = DB::insert('document_items', [
                    'document_id' => $id, 'line_no' => ++$n, 'product_id' => $p['id'],
                    /* 0 = bez lokácie (stĺpce sú NOT NULL) */
                    'location_id' => (int)$l['loc'], 'target_location_id' => (int)($l['target_location_id'] ?? 0),
                    'batch_no' => (string)$batch, 'expiry_date' => $l['exp'],
                    'quantity' => $l['qty'], 'unit_id' => $p['unit'], 'unit_factor' => 1, 'unit_price' => $l['price'],
                    'vat_rate' => 23, 'line_total' => round($l['qty'] * $l['price'], 2),
                ]);
                if (!empty($l['serials'])) {
                    $serialLines[$itemId] = $l['serials'];
                }
            }
            DB::commit();
            $open = false;
            foreach ($serialLines as $itemId => $sn) {
                Serials::attach((int)$itemId, $sn, $cid);
            }
            Stock::recalcDocument($id);
            if ($post) {
                $r = Stock::postDocument($id, self::$uid);
                if (empty($r['ok'])) {
                    self::$warn[] = doc_type_name($type) . ' sa nezrealizovala: ' . ($r['message'] ?? $r['error'] ?? '?');
                }
            }
            return $id;
        } catch (Throwable $e) {
            if ($open) {
                DB::rollback();
            }
            self::$warn[] = doc_type_name($type) . ': ' . $e->getMessage();
            return 0;
        }
    }

    private static function tryRun(string $what, callable $fn): void
    {
        try {
            $r = $fn();
            if (is_array($r) && array_key_exists('ok', $r) && !$r['ok']) {
                self::$warn[] = $what . ': ' . ($r['message'] ?? $r['error'] ?? 'nepodarilo sa');
            } else {
                self::$log[] = $what;
            }
        } catch (Throwable $e) {
            self::$warn[] = $what . ': ' . $e->getMessage();
        }
    }

    private static function order(int $cid, string $type, int $wh, int $partner, string $status, int $dayOffset, array $lines, string $note): int
    {
        $num = $type === 'PURCHASE' ? Orders::nextNumber($cid) : SalesOrders::nextNumber($cid);
        $id = DB::insert('orders', [
            'company_id' => $cid, 'order_type' => $type, 'warehouse_id' => $wh, 'partner_id' => $partner,
            'currency_id' => (int)DB::val('SELECT home_currency_id FROM companies WHERE id = :c', ['c' => $cid], 0) ?: null,
            'exchange_rate' => 1, 'number' => $num, 'status' => $status,
            'order_date' => date('Y-m-d', strtotime($dayOffset . ' days')),
            'expected_date' => date('Y-m-d', strtotime(($dayOffset + 7) . ' days')),
            'required_date' => date('Y-m-d', strtotime(($dayOffset + 5) . ' days')),
            'note' => $note, 'created_by' => self::$uid,
            'sent_at' => $status === 'SENT' ? date('Y-m-d H:i:s', strtotime($dayOffset . ' days')) : null,
        ]);
        $n = 0;
        foreach ($lines as [$p, $q, $price]) {
            DB::insert('order_items', ['order_id' => $id, 'line_no' => ++$n, 'product_id' => $p['id'], 'quantity' => $q,
                                       'unit_id' => $p['unit'], 'unit_factor' => 1, 'unit_price' => $price, 'vat_rate' => 23,
                                       'line_total' => round($q * $price, 2)]);
        }
        if ($type === 'PURCHASE') {
            Orders::recalc($id);
        } else {
            SalesOrders::recalc($id);
        }
        return $id;
    }

    private static function purchaseOrders(int $cid, int $wh, array $sup, array $prods): void
    {
        self::tryRun('Objednávky u dodávateľov (3)', static function () use ($cid, $wh, $sup, $prods) {
            $mk = static fn(int $n) => array_map(static fn($p) => [$p, (float)mt_rand(20, 100), $p['buy']], self::pick($prods, $n));
            self::order($cid, 'PURCHASE', $wh, $sup[0]['id'], 'DRAFT', -1, $mk(6), 'Návrh objednávky');
            self::order($cid, 'PURCHASE', $wh, $sup[1]['id'], 'SENT', -4, $mk(8), 'Odoslaná – čaká na dodávku');
            $o3 = self::order($cid, 'PURCHASE', $wh, $sup[2]['id'], 'SENT', -14, $mk(5), 'Dodaná – príjemka z objednávky');
            $r = Orders::createReceipt($o3, self::$uid);
            $docId = (int)($r['doc_id'] ?? $r['id'] ?? 0);
            if ($docId) {
                DB::q('UPDATE document_items SET location_id = :l WHERE document_id = :d AND location_id = 0',
                      ['l' => self::loc($wh), 'd' => $docId]);
                $p = Stock::postDocument($docId, self::$uid);
                if (!empty($p['ok'])) {
                    Orders::refreshFulfillment($o3);
                }
                return $p;
            }
            return $r;
        });
    }

    private static function salesOrders(int $cid, int $wh, array $cus, array $prods): void
    {
        self::tryRun('Objednávky od odberateľov (3)', static function () use ($cid, $wh, $cus, $prods) {
            $mk = static fn(int $n) => array_map(static fn($p) => [$p, (float)mt_rand(1, 6), $p['sell']], self::pick($prods, $n));
            self::order($cid, 'SALES', $wh, $cus[3]['id'], 'DRAFT', 0, $mk(4), 'Rozpracovaná objednávka');
            $o2 = self::order($cid, 'SALES', $wh, $cus[4]['id'], 'DRAFT', -2, $mk(5), 'Potvrdená – tovar rezervovaný');
            SalesOrders::confirm($o2, self::$uid);
            $o3 = self::order($cid, 'SALES', $wh, $cus[6]['id'], 'DRAFT', -6, $mk(4), 'Vybavená – výdajka z objednávky');
            $c = SalesOrders::confirm($o3, self::$uid);
            if (empty($c['ok'])) {
                return $c;
            }
            $r = SalesOrders::createIssue($o3, self::$uid);
            $docId = (int)($r['doc_id'] ?? $r['id'] ?? 0);
            if ($docId) {
                $p = Stock::postDocument($docId, self::$uid);
                SalesOrders::refresh($o3);
                return $p;
            }
            return $r;
        });
    }

    private static function kits(int $cid, int $wh, array $all, array $stock): void
    {
        self::tryRun('Súpravy (zloženie a montáž)', static function () use ($cid, $wh, $all, $stock) {
            $kits = array_values(array_filter($all, static fn($p) => $p['kit']));
            $last = ['ok' => true];
            foreach (array_slice($kits, 0, 3) as $k) {
                foreach (self::pick($stock, 3) as $comp) {
                    Kits::setComponent($cid, $k['id'], $comp['id'], (float)mt_rand(1, 3), 'Ukážka');
                }
                $last = Kits::assemble($cid, $wh, $k['id'], 2, self::loc($wh), self::$uid, 'Montáž súpravy – ukážka');
            }
            return $last;
        });
    }

    private static function claimBlockShipment(int $cid, int $wh, array $cus, array $stock, int $carrier): void
    {
        self::tryRun('Reklamácia od odberateľa', static function () use ($cid, $wh, $cus, $stock) {
            $r = Claims::create($cid, ['kind' => 'CUSTOMER', 'partner_id' => $cus[1]['id'], 'warehouse_id' => $wh,
                                       'reason' => 'Nefunkčný výrobok', 'ext_number' => 'RK-2026-015',
                                       'note' => 'Ukážková reklamácia'], self::$uid);
            $id = (int)($r['id'] ?? 0);
            if ($id) {
                $p = $stock[11];
                return Claims::addItem($id, ['product_id' => $p['id'], 'quantity' => 1, 'unit_price' => $p['sell'],
                                             'defect' => 'Nejde zapnúť']);
            }
            return $r;
        });
        self::tryRun('Blokovaná zásoba (karanténa)', static function () use ($cid, $wh, $stock) {
            foreach ($stock as $p) {
                $row = DB::one('SELECT location_id, batch_no, quantity FROM stock_items WHERE company_id = :c AND warehouse_id = :w
                                 AND product_id = :p AND quantity >= 5 ORDER BY quantity DESC LIMIT 1', ['c' => $cid, 'w' => $wh, 'p' => $p['id']]);
                if ($row) {
                    return Blocking::block($cid, $wh, ['product_id' => $p['id'], 'location_id' => (int)$row['location_id'],
                                                      'batch_no' => (string)$row['batch_no'], 'quantity' => 2,
                                                      'kind' => array_key_first(Blocking::kinds()),
                                                      'reason' => 'Poškodený obal – čaká na posúdenie'], self::$uid);
                }
            }
            return ['ok' => false, 'message' => 'nebola zásoba'];
        });
        self::tryRun('Zásielka (zabalená a odoslaná)', static function () use ($cid, $wh, $carrier) {
            $doc = DB::one("SELECT id, partner_id FROM documents WHERE company_id = :c AND warehouse_id = :w AND doc_type = 'VY'
                             AND status = 'POSTED' AND partner_id IS NOT NULL ORDER BY doc_date DESC LIMIT 1", ['c' => $cid, 'w' => $wh]);
            if (!$doc) {
                return ['ok' => false, 'message' => 'chýba výdajka'];
            }
            $r = Shipments::create($cid, ['warehouse_id' => $wh, 'partner_id' => (int)$doc['partner_id'], 'carrier_id' => $carrier,
                                          'note' => 'Ukážková zásielka'], self::$uid);
            $sid = (int)($r['id'] ?? 0);
            if (!$sid) {
                return $r;
            }
            Shipments::addDocument($sid, (int)$doc['id'], $cid);
            Shipments::pack($sid, 2, 14.5, self::$uid, 'Dve krabice');
            return Shipments::ship($sid, 'DEMO' . mt_rand(100000, 999999), self::$uid);
        });
    }

    private static function inventories(int $cid, int $wh): void
    {
        self::tryRun('Inventúra – uzavretá (zóna B) s rozdielmi', static function () use ($cid, $wh) {
            $id = DB::insert('inventories', ['company_id' => $cid, 'warehouse_id' => $wh, 'number' => Numbering::nextInventoryNumber($cid),
                                             'name' => 'Čiastková inventúra – zóna B', 'status' => 'OPEN', 'is_blind' => 0,
                                             'scope' => 'ZONE', 'scope_value' => 'B', 'cycle_days' => 0,
                                             'inventory_date' => date('Y-m-d', strtotime('-20 days')), 'created_by' => self::$uid]);
            Inventory::generateItems($id, 'stock');
            foreach (DB::all('SELECT id, system_quantity FROM inventory_items WHERE inventory_id = :i', ['i' => $id]) as $k => $it) {
                $q = (float)$it['system_quantity'];
                $c = $k % 9 === 0 ? max(0, $q - mt_rand(1, 3)) : ($k % 13 === 0 ? $q + mt_rand(1, 2) : $q);
                Inventory::saveCount((int)$it['id'], $c, self::$uid, $c !== $q ? 'Rozdiel – ukážka' : '');
            }
            return Inventory::close($id, self::$uid);
        });
        self::tryRun('Inventúra – rozpracovaná (zóna C)', static function () use ($cid, $wh) {
            $id = DB::insert('inventories', ['company_id' => $cid, 'warehouse_id' => $wh, 'number' => Numbering::nextInventoryNumber($cid),
                                             'name' => 'Inventúra zóny C – prebieha', 'status' => 'OPEN', 'is_blind' => 1,
                                             'scope' => 'ZONE', 'scope_value' => 'C', 'cycle_days' => 90,
                                             'inventory_date' => date('Y-m-d'), 'created_by' => self::$uid]);
            Inventory::generateItems($id, 'stock');
            foreach (DB::all('SELECT id, system_quantity FROM inventory_items WHERE inventory_id = :i LIMIT 25', ['i' => $id]) as $it) {
                Inventory::saveCount((int)$it['id'], (float)$it['system_quantity'], self::$uid);
            }
            return ['ok' => true];
        });
    }

    /** Ukážkoví ľudia: vedúci, dvaja skladníci, čitateľ. Heslo a PIN sú náhodné (ukážu sa raz). */
    private static function people(int $c1, int $c2, int $w1): array
    {
        $roles = [];
        foreach (DB::all('SELECT id, code FROM roles WHERE company_id IS NULL') as $r) {
            $roles[$r['code']] = (int)$r['id'];
        }
        $out = [];
        foreach ([['veduci.demo', 'Jana Vedúca', 'MANAZER', [$c1, $c2]], ['skladnik1.demo', 'Peter Skladník', 'SKLADNIK', [$c1]],
                  ['skladnik2.demo', 'Lucia Skladníčka', 'SKLADNIK', [$c1]], ['servis.demo', 'Marek Servisný', 'SKLADNIK', [$c2]],
                  ['citatel.demo', 'Ivan Čitateľ', 'CITATEL', [$c1]]] as [$login, $name, $role, $cos]) {
            if (DB::val('SELECT id FROM users WHERE username = :u', ['u' => $login])) {
                continue;
            }
            $pass = 'Demo' . bin2hex(random_bytes(3)) . random_int(10, 99);
            do {
                $pin = (string)random_int(2000, 9899);
            } while (preg_match('/^(\d)\1{3}$/', $pin) || $pin === '1234');
            $uid = DB::insert('users', ['username' => $login, 'email' => $login . '@demo.example', 'full_name' => $name,
                                        'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'is_active' => 1, 'is_superadmin' => 0]);
            if (ScanPin::ready()) {
                DB::q('UPDATE users SET scan_pin_hash = :h WHERE id = :i', ['h' => password_hash($pin, PASSWORD_DEFAULT), 'i' => $uid]);
            }
            foreach ($cos as $i => $cid) {
                DB::insert('user_companies', ['user_id' => $uid, 'company_id' => $cid, 'role_id' => $roles[$role] ?? $roles['SKLADNIK'],
                                              'is_default' => $i === 0 ? 1 : 0, 'last_warehouse_id' => $cid === $c1 ? $w1 : null]);
            }
            $out[] = ['login' => $login, 'name' => $name, 'role' => $role, 'password' => $pass, 'pin' => $pin];
        }
        self::$log[] = count($out) . ' ukážkoví používatelia (vedúci, skladníci, čitateľ)';
        return $out;
    }
}
