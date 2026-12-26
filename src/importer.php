<?php
declare(strict_types=1);

/**
 * Import údajov z tabuľkových súborov.
 *
 * Podporované typy:
 *   products    – skladové karty (tovar)
 *   partners    – dodávatelia a odberatelia
 *   stock_init  – počiatočné stavy zásob (vytvorí príjemku a zrealizuje ju)
 *   docitems    – položky do rozpracovaného dokladu
 *   inventory   – napočítané množstvá do otvorenej inventúry
 */
final class Importer
{
    /** Definícia stĺpcov jednotlivých typov importu */
    public static function definitions(): array
    {
        return [
            'products' => [
                'title'  => 'Skladové karty (tovar)',
                'icon'   => 'box',
                'perm'   => 'product.edit',
                'desc'   => 'Založí nové karty alebo aktualizuje existujúce podľa kódu.',
                'fields' => [
                    'code'           => ['Kód tovaru', true,  ['kod', 'code', 'katalog', 'katalogove cislo', 'produkt']],
                    'name'           => ['Názov', true,  ['nazov', 'name', 'popis tovaru', 'tovar']],
                    'ean'            => ['EAN / čiarový kód', false, ['ean', 'ciarovy kod', 'barcode', 'kod ean']],
                    'category'       => ['Kategória (kód alebo názov)', false, ['kategoria', 'category', 'skupina']],
                    'unit'           => ['Merná jednotka (kód)', false, ['mj', 'jednotka', 'unit', 'merna jednotka']],
                    'vat_rate'       => ['DPH %', false, ['dph', 'vat', 'sadzba dph']],
                    'purchase_price' => ['Nákupná cena', false, ['nakupna cena', 'nakup', 'purchase', 'cena nakup']],
                    'sale_price'     => ['Predajná cena', false, ['predajna cena', 'predaj', 'sale', 'cena predaj']],
                    'min_stock'      => ['Minimálna zásoba', false, ['min', 'minimum', 'min zasoba', 'minimalna zasoba']],
                    'max_stock'      => ['Maximálna zásoba', false, ['max', 'maximum', 'max zasoba', 'maximalna zasoba']],
                    'pack_size'      => ['Balenie (MJ v balení)', false, ['balenie', 'pack', 'kartón', 'karton']],
                    'weight_kg'      => ['Hmotnosť (kg)', false, ['hmotnost', 'vaha', 'weight', 'kg']],
                    'volume_m3'      => ['Objem (m³)', false, ['objem', 'volume', 'm3']],
                    'batch_tracked'  => ['Sledovať šarže (1/0)', false, ['sarza', 'sarze', 'batch']],
                    'serial_tracked' => ['Sledovať sériové čísla (1/0)', false, ['seriove', 'serial']],
                    'allow_negative' => ['Výdaj do mínusu (1/0)', false, ['minus', 'zaporne', 'negative']],
                    'is_active'      => ['Aktívna karta (1/0)', false, ['aktivna', 'aktivny', 'active']],
                ],
            ],
            'partners' => [
                'title'  => 'Partneri (dodávatelia / odberatelia)',
                'icon'   => 'users',
                'perm'   => 'partner.edit',
                'desc'   => 'Založí alebo aktualizuje partnerov podľa kódu.',
                'fields' => [
                    'code'           => ['Kód partnera', true,  ['kod', 'code', 'cislo']],
                    'name'           => ['Názov / meno', true,  ['nazov', 'name', 'firma', 'obchodne meno']],
                    'partner_type'   => ['Typ (SUPPLIER/CUSTOMER/BOTH)', false, ['typ', 'type']],
                    'ico'            => ['IČO', false, ['ico']],
                    'dic'            => ['DIČ', false, ['dic']],
                    'ic_dph'         => ['IČ DPH', false, ['ic dph', 'icdph', 'ic_dph']],
                    'street'         => ['Ulica', false, ['ulica', 'adresa', 'street']],
                    'city'           => ['Mesto', false, ['mesto', 'city', 'obec']],
                    'zip'            => ['PSČ', false, ['psc', 'zip', 'postal']],
                    'country'        => ['Štát', false, ['stat', 'krajina', 'country']],
                    'email'          => ['E-mail', false, ['email', 'mail', 'e-mail']],
                    'phone'          => ['Telefón', false, ['telefon', 'phone', 'mobil', 'tel']],
                    'contact_person' => ['Kontaktná osoba', false, ['kontakt', 'kontaktna osoba', 'contact']],
                ],
            ],
            'stock_init' => [
                'title'  => 'Počiatočné stavy zásob',
                'icon'   => 'clipboard-list',
                'perm'   => 'doc.in.edit',
                'desc'   => 'Vytvorí príjemku s uvedenými množstvami a zrealizuje ju na zvolený sklad.',
                'fields' => [
                    'product'    => ['Kód tovaru alebo EAN', true,  ['kod', 'code', 'tovar', 'ean', 'produkt']],
                    'quantity'   => ['Množstvo', true,  ['mnozstvo', 'quantity', 'ks', 'pocet', 'qty']],
                    'unit_price' => ['Cena za MJ', false, ['cena', 'price', 'nakupna cena', 'jednotkova cena']],
                    'location'   => ['Lokácia (kód)', false, ['lokacia', 'location', 'pozicia', 'regal']],
                    'batch_no'   => ['Šarža', false, ['sarza', 'batch', 'lot']],
                    'expiry_date' => ['Expirácia (dátum)', false, ['expiracia', 'expiry', 'trvanlivost', 'datum spotreby']],
                ],
            ],
            'docitems' => [
                'title'  => 'Položky do rozpracovaného dokladu',
                'icon'   => 'list-ol',
                'perm'   => null,   // kontroluje sa podľa typu dokladu
                'desc'   => 'Naimportuje riadky do existujúceho rozpracovaného dokladu.',
                'fields' => [
                    'product'    => ['Kód tovaru alebo EAN', true,  ['kod', 'code', 'tovar', 'ean', 'produkt']],
                    'quantity'   => ['Množstvo', true,  ['mnozstvo', 'quantity', 'ks', 'pocet', 'qty']],
                    'unit_price' => ['Cena za MJ', false, ['cena', 'price', 'jednotkova cena']],
                    'location'   => ['Lokácia (kód)', false, ['lokacia', 'location', 'pozicia']],
                    'batch_no'   => ['Šarža', false, ['sarza', 'batch', 'lot']],
                    'note'       => ['Poznámka', false, ['poznamka', 'note']],
                ],
            ],
            'inventory' => [
                'title'  => 'Napočítané množstvá do inventúry',
                'icon'   => 'list-check',
                'perm'   => 'inventory.edit',
                'desc'   => 'Zapíše napočítané množstvá do otvorenej inventúry.',
                'fields' => [
                    'product'          => ['Kód tovaru alebo EAN', true, ['kod', 'code', 'tovar', 'ean']],
                    'counted_quantity' => ['Napočítané množstvo', true, ['mnozstvo', 'napocitane', 'quantity', 'stav', 'pocet']],
                    'location'         => ['Lokácia (kód)', false, ['lokacia', 'location']],
                    'batch_no'         => ['Šarža', false, ['sarza', 'batch']],
                    'note'             => ['Poznámka', false, ['poznamka', 'note']],
                ],
            ],
        ];
    }

    public static function definition(string $type): ?array
    {
        return self::definitions()[$type] ?? null;
    }

    /** Normalizácia hlavičky pre automatické priradenie stĺpcov */
    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $from = ['á','ä','č','ď','é','í','ĺ','ľ','ň','ó','ô','ŕ','š','ť','ú','ý','ž','ě','ř','ů'];
        $to   = ['a','a','c','d','e','i','l','l','n','o','o','r','s','t','u','y','z','e','r','u'];
        $s = str_replace($from, $to, $s);
        $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s) ?? '';
        return trim(preg_replace('/\s+/', ' ', $s) ?? '');
    }

    /**
     * Automatické priradenie stĺpcov podľa hlavičky.
     * @return array<string,int> pole  pole => index stĺpca (-1 = nepriradené)
     */
    public static function autoMap(string $type, array $header): array
    {
        $def = self::definition($type);
        if ($def === null) {
            throw new InvalidArgumentException('Neznámy druh importu.');
        }
        $map = [];
        $normHeader = [];
        foreach ($header as $i => $h) {
            $normHeader[$i] = self::norm(is_scalar($h) ? (string)$h : '');
        }
        foreach ($def['fields'] as $key => $f) {
            $found = -1;
            $aliases = array_merge([self::norm($f[0]), $key], $f[2] ?? []);
            // presná zhoda
            foreach ($normHeader as $i => $h) {
                if ($h !== '' && in_array($h, $aliases, true)) {
                    $found = $i;
                    break;
                }
            }
            // čiastočná zhoda
            if ($found < 0) {
                foreach ($normHeader as $i => $h) {
                    if ($h === '') {
                        continue;
                    }
                    foreach ($aliases as $a) {
                        if ($a !== '' && (str_contains($h, $a) || str_contains($a, $h))) {
                            $found = $i;
                            break 2;
                        }
                    }
                }
            }
            $map[$key] = $found;
        }
        return $map;
    }

    /* ================================================================
     * Pomocné konverzie
     * ================================================================ */
    public static function num(string $v): float
    {
        $v = str_replace([' ', "\xC2\xA0", ','], ['', '', '.'], trim($v));
        $v = preg_replace('/[^0-9.\-]/', '', $v) ?? '';
        return is_numeric($v) ? (float)$v : 0.0;
    }

    public static function bool(string $v): int
    {
        $v = mb_strtolower(trim($v));
        return in_array($v, ['1', 'ano', 'áno', 'yes', 'y', 'true', 'x', 'a'], true) ? 1 : 0;
    }

    public static function date(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return $v;
        }
        if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})$/', $v, $m)) {
            return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
        }
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : null;
    }

    /**
     * Validácia riadkov a príprava dát.
     * @return array{ok:array<int,array>, errors:array<int,array{row:int,msg:string}>, stats:array}
     */
    public static function validate(string $type, array $rows, array $map, array $opt): array
    {
        $cid = Auth::companyId();
        $def = self::definition($type);
        if ($def === null) {
            throw new InvalidArgumentException('Neznámy druh importu.');
        }
        $ok = [];
        $errors = [];
        $stats = ['new' => 0, 'update' => 0, 'skip' => 0];
        $seen = [];

        $get = static function (array $row, int $idx): string {
            return $idx >= 0 ? trim((string)($row[$idx] ?? '')) : '';
        };

        /* predpripravené číselníky (aby sme nedotazovali v cykle) */
        $units = [];
        foreach (DB::all('SELECT id, code FROM units') as $u) {
            $units[mb_strtolower((string)$u['code'])] = (int)$u['id'];
        }
        $defaultUnit = $units['ks'] ?? (int)DB::val('SELECT id FROM units ORDER BY id LIMIT 1', [], 0);

        $cats = [];
        foreach (DB::all('SELECT id, code, name FROM product_categories WHERE company_id = :c', ['c' => $cid]) as $c) {
            $cats[mb_strtolower((string)$c['code'])] = (int)$c['id'];
            $cats[mb_strtolower((string)$c['name'])] = (int)$c['id'];
        }

        $locs = [];
        if (!empty($opt['warehouse_id'])) {
            foreach (DB::all('SELECT id, code FROM locations WHERE warehouse_id = :w',
                             ['w' => (int)$opt['warehouse_id']]) as $l) {
                $locs[mb_strtolower((string)$l['code'])] = (int)$l['id'];
            }
        }

        foreach ($rows as $i => $row) {
            $lineNo = $i + (int)($opt['first_data_row'] ?? 2);
            $rec = [];
            foreach ($def['fields'] as $key => $f) {
                $rec[$key] = $get($row, $map[$key] ?? -1);
            }

            /* povinné polia */
            $missing = [];
            foreach ($def['fields'] as $key => $f) {
                if ($f[1] && $rec[$key] === '') {
                    $missing[] = $f[0];
                }
            }
            if ($missing) {
                $errors[] = ['row' => $lineNo, 'msg' => 'Chýba povinný údaj: ' . implode(', ', $missing)];
                continue;
            }

            /* ---------------- podľa typu ---------------- */
            if ($type === 'products') {
                $code = mb_strtoupper($rec['code']);
                if (isset($seen[$code])) {
                    $errors[] = ['row' => $lineNo, 'msg' => 'Kód ' . $code . ' sa v súbore opakuje (riadok ' . $seen[$code] . ')'];
                    continue;
                }
                $seen[$code] = $lineNo;

                $exist = DB::one('SELECT id FROM products WHERE company_id = :c AND code = :k',
                                 ['c' => $cid, 'k' => $code]);
                if ($exist && empty($opt['update_existing'])) {
                    $stats['skip']++;
                    continue;
                }
                $unitCode = mb_strtolower($rec['unit']);
                $unitId = $units[$unitCode] ?? $defaultUnit;
                if ($rec['unit'] !== '' && !isset($units[$unitCode])) {
                    $errors[] = ['row' => $lineNo, 'msg' => 'Neznáma merná jednotka „' . $rec['unit']
                        . '" (dostupné: ' . implode(', ', array_keys($units)) . ')'];
                    continue;
                }
                $catId = null;
                if ($rec['category'] !== '') {
                    $ck = mb_strtolower($rec['category']);
                    if (isset($cats[$ck])) {
                        $catId = $cats[$ck];
                    } elseif (empty($opt['create_categories'])) {
                        $errors[] = ['row' => $lineNo, 'msg' => 'Neznáma kategória „' . $rec['category']
                            . '" – zapnite možnosť vytvárania kategórií'];
                        continue;
                    }
                }
                $ok[] = ['line' => $lineNo, 'id' => $exist ? (int)$exist['id'] : 0, 'code' => $code,
                         'unit_id' => $unitId, 'category_id' => $catId, 'raw' => $rec];
                $exist ? $stats['update']++ : $stats['new']++;
                continue;
            }

            if ($type === 'partners') {
                $code = mb_strtoupper($rec['code']);
                if (isset($seen[$code])) {
                    $errors[] = ['row' => $lineNo, 'msg' => 'Kód ' . $code . ' sa v súbore opakuje'];
                    continue;
                }
                $seen[$code] = $lineNo;
                $exist = DB::one('SELECT id FROM partners WHERE company_id = :c AND code = :k',
                                 ['c' => $cid, 'k' => $code]);
                if ($exist && empty($opt['update_existing'])) {
                    $stats['skip']++;
                    continue;
                }
                $pt = mb_strtoupper($rec['partner_type']);
                if (!in_array($pt, ['SUPPLIER', 'CUSTOMER', 'BOTH'], true)) {
                    $pt = 'BOTH';
                }
                $ok[] = ['line' => $lineNo, 'id' => $exist ? (int)$exist['id'] : 0, 'code' => $code,
                         'partner_type' => $pt, 'raw' => $rec];
                $exist ? $stats['update']++ : $stats['new']++;
                continue;
            }

            /* typy pracujúce s tovarom a množstvom */
            $prod = DB::one(
                'SELECT p.*, u.code AS unit_code FROM products p JOIN units u ON u.id = p.unit_id
                 WHERE p.company_id = :c AND (p.code = :k OR p.ean = :e) LIMIT 1',
                ['c' => $cid, 'k' => $rec['product'], 'e' => $rec['product']]
            );
            if (!$prod) {
                $errors[] = ['row' => $lineNo, 'msg' => 'Tovar „' . $rec['product'] . '" neexistuje'];
                continue;
            }
            $qtyKey = $type === 'inventory' ? 'counted_quantity' : 'quantity';
            $qty = self::num($rec[$qtyKey]);
            if ($type !== 'inventory' && $qty <= 0) {
                $errors[] = ['row' => $lineNo, 'msg' => 'Množstvo musí byť väčšie ako nula'];
                continue;
            }
            if ($type === 'inventory' && $qty < 0) {
                $errors[] = ['row' => $lineNo, 'msg' => 'Napočítané množstvo nesmie byť záporné'];
                continue;
            }

            $locId = 0;
            if (($rec['location'] ?? '') !== '') {
                $lk = mb_strtolower($rec['location']);
                if (!isset($locs[$lk])) {
                    $errors[] = ['row' => $lineNo, 'msg' => 'Lokácia „' . $rec['location'] . '" na zvolenom sklade neexistuje'];
                    continue;
                }
                $locId = $locs[$lk];
            }

            $ok[] = ['line' => $lineNo, 'product_id' => (int)$prod['id'], 'product' => $prod,
                     'qty' => $qty, 'location_id' => $locId, 'raw' => $rec];
            $stats['new']++;
        }

        return ['ok' => $ok, 'errors' => $errors, 'stats' => $stats];
    }

    /* ================================================================
     * Zápis do databázy
     * ================================================================ */
    public static function commit(string $type, array $valid, array $opt): array
    {
        $cid = Auth::companyId();
        $uid = Auth::id();

        if ($type === 'products') {
            return self::commitProducts($valid, $opt, $cid);
        }
        if ($type === 'partners') {
            return self::commitPartners($valid, $cid);
        }
        if ($type === 'stock_init') {
            return self::commitStockInit($valid, $opt, $cid, $uid);
        }
        if ($type === 'docitems') {
            return self::commitDocItems($valid, $opt, $cid);
        }
        if ($type === 'inventory') {
            return self::commitInventory($valid, $opt, $uid);
        }
        return ['ok' => false, 'message' => 'Neznámy typ importu.'];
    }

    private static function commitProducts(array $valid, array $opt, int $cid): array
    {
        $new = $upd = 0;
        $catCache = [];
        DB::begin();
        try {
            foreach ($valid as $v) {
                $r = $v['raw'];
                $catId = $v['category_id'];
                if ($catId === null && $r['category'] !== '' && !empty($opt['create_categories'])) {
                    $ck = mb_strtolower($r['category']);
                    if (isset($catCache[$ck])) {
                        $catId = $catCache[$ck];
                    } else {
                        $found = DB::one('SELECT id FROM product_categories WHERE company_id = :c AND (code = :k OR name = :n)',
                                         ['c' => $cid, 'k' => $r['category'], 'n' => $r['category']]);
                        if ($found) {
                            $catId = (int)$found['id'];
                        } else {
                            $nextCode = (int)DB::val(
                                'SELECT COUNT(*) + 900 FROM product_categories WHERE company_id = :c', ['c' => $cid], 900);
                            $catId = DB::insert('product_categories', [
                                'company_id' => $cid,
                                'code'       => (string)$nextCode,
                                'name'       => mb_substr($r['category'], 0, 120),
                                'is_active'  => 1,
                            ]);
                        }
                        $catCache[$ck] = $catId;
                    }
                }

                $data = [
                    'name'        => mb_substr($r['name'], 0, 200),
                    'ean'         => $r['ean'] !== '' ? mb_substr($r['ean'], 0, 20) : null,
                    'category_id' => $catId,
                    'unit_id'     => $v['unit_id'],
                ];
                foreach ([['vat_rate', 23.0], ['purchase_price', 0.0], ['sale_price', 0.0],
                          ['min_stock', 0.0], ['max_stock', 0.0], ['pack_size', 0.0],
                          ['weight_kg', 0.0], ['volume_m3', 0.0]] as [$k, $dflt]) {
                    if ($r[$k] !== '') {
                        $data[$k] = self::num($r[$k]);
                    } elseif ($v['id'] === 0) {
                        $data[$k] = $dflt;
                    }
                }
                foreach (['batch_tracked', 'serial_tracked', 'allow_negative'] as $k) {
                    if ($r[$k] !== '') {
                        $data[$k] = self::bool($r[$k]);
                    } elseif ($v['id'] === 0) {
                        $data[$k] = 0;
                    }
                }
                if ($r['is_active'] !== '') {
                    $data['is_active'] = self::bool($r['is_active']);
                } elseif ($v['id'] === 0) {
                    $data['is_active'] = 1;
                }

                if ($v['id'] > 0) {
                    $data['updated_at'] = date('Y-m-d H:i:s');
                    DB::update('products', $data, 'id = :id AND company_id = :c', ['id' => $v['id'], 'c' => $cid]);
                    $upd++;
                } else {
                    $data['code'] = $v['code'];
                    $data['company_id'] = $cid;
                    DB::insert('products', $data);
                    $new++;
                }
            }
            DB::commit();
            Audit::log('PRODUCT', 0, 'IMPORT', "Import kariet: nových $new, aktualizovaných $upd");
            return ['ok' => true, 'message' => "Import dokončený – nových kariet: <b>$new</b>, aktualizovaných: <b>$upd</b>."];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Chyba pri zápise: ' . $e->getMessage()];
        }
    }

    private static function commitPartners(array $valid, int $cid): array
    {
        $new = $upd = 0;
        DB::begin();
        try {
            foreach ($valid as $v) {
                $r = $v['raw'];
                $data = ['name' => mb_substr($r['name'], 0, 150), 'partner_type' => $v['partner_type']];
                foreach (['ico', 'dic', 'ic_dph', 'street', 'city', 'zip', 'email', 'phone', 'contact_person'] as $k) {
                    if ($r[$k] !== '') {
                        $data[$k] = $r[$k];
                    }
                }
                $data['country'] = $r['country'] !== '' ? $r['country'] : 'Slovensko';
                if ($v['id'] > 0) {
                    DB::update('partners', $data, 'id = :id AND company_id = :c', ['id' => $v['id'], 'c' => $cid]);
                    $upd++;
                } else {
                    $data['code'] = $v['code'];
                    $data['company_id'] = $cid;
                    $data['is_active'] = 1;
                    DB::insert('partners', $data);
                    $new++;
                }
            }
            DB::commit();
            Audit::log('PARTNER', 0, 'IMPORT', "Import partnerov: nových $new, aktualizovaných $upd");
            return ['ok' => true, 'message' => "Import dokončený – nových partnerov: <b>$new</b>, aktualizovaných: <b>$upd</b>."];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Chyba pri zápise: ' . $e->getMessage()];
        }
    }

    private static function commitStockInit(array $valid, array $opt, int $cid, int $uid): array
    {
        $whId = (int)($opt['warehouse_id'] ?? 0);
        if (!$whId) {
            return ['ok' => false, 'message' => 'Nie je zvolený sklad.'];
        }
        /* Sklad príde z formulára, takže sa dá podvrhnúť. Bez tejto
           kontroly sa dali importom nasypať zásoby do skladu cudzej
           firmy – a pri zapnutom automatickom zaúčtovaní rovno naostro. */
        if (!own_warehouse($whId)) {
            return ['ok' => false, 'message' => 'Na zvolený sklad nemáte prístup.'];
        }
        DB::begin();
        try {
            $series = Numbering::defaultSeriesId($cid, 'PR');
            $number = Numbering::nextDocumentNumber($cid, $series);
            $docId  = DB::insert('documents', [
                'company_id'   => $cid,
                'doc_type'     => 'PR',
                'series_id'    => $series,
                'number'       => $number,
                'doc_date'     => $opt['doc_date'] ?? date('Y-m-d'),
                'warehouse_id' => $whId,
                'status'       => 'DRAFT',
                'reference'    => 'Import počiatočných stavov',
                'note'         => 'Vytvorené importom zo súboru ' . ($opt['file_name'] ?? ''),
                'created_by'   => $uid,
            ]);
            $line = 1;
            foreach ($valid as $v) {
                $r = $v['raw'];
                $price = $r['unit_price'] !== '' ? self::num($r['unit_price']) : (float)$v['product']['purchase_price'];
                DB::insert('document_items', [
                    'document_id' => $docId,
                    'line_no'     => $line++,
                    'product_id'  => $v['product_id'],
                    'location_id' => $v['location_id'],
                    'batch_no'    => mb_substr($r['batch_no'], 0, 50),
                    'expiry_date' => self::date($r['expiry_date'] ?? ''),
                    'quantity'    => $v['qty'],
                    'unit_id'     => (int)$v['product']['unit_id'],
                    'unit_price'  => $price,
                    'vat_rate'    => (float)$v['product']['vat_rate'],
                    'line_total'  => round($v['qty'] * $price, 2),
                    'note'        => 'Import',
                ]);
            }
            Stock::recalcDocument($docId);
            DB::commit();

            $msg = 'Vytvorená príjemka <b>' . h($number) . '</b> s ' . count($valid) . ' položkami. ';
            if (!empty($opt['auto_post'])) {
                $res = Stock::postDocument($docId, $uid);
                $msg .= $res['ok'] ? 'Doklad bol zrealizovaný na sklad.' : 'CHYBA pri realizácii: ' . h($res['message']);
                return ['ok' => $res['ok'], 'message' => $msg, 'doc_id' => $docId];
            }
            $msg .= 'Doklad je rozpracovaný – skontrolujte ho a zrealizujte.';
            return ['ok' => true, 'message' => $msg, 'doc_id' => $docId];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Chyba pri zápise: ' . $e->getMessage()];
        }
    }

    private static function commitDocItems(array $valid, array $opt, int $cid): array
    {
        $docId = (int)($opt['document_id'] ?? 0);
        $doc = DB::one("SELECT * FROM documents WHERE id = :i AND company_id = :c AND status = 'DRAFT'",
                       ['i' => $docId, 'c' => $cid]);
        if (!$doc) {
            return ['ok' => false, 'message' => 'Doklad neexistuje alebo už nie je rozpracovaný.'];
        }
        /* Právo na stránku importu ešte neznamená právo na tento druh
           dokladu ani na jeho sklad. */
        if (!Auth::canDoc((string)$doc['doc_type'], 'edit')) {
            return ['ok' => false, 'message' => 'Na tento druh dokladu nemáte oprávnenie.'];
        }
        if (!own_warehouse((int)$doc['warehouse_id'])) {
            return ['ok' => false, 'message' => 'Na sklad dokladu nemáte prístup.'];
        }
        DB::begin();
        try {
            $line = (int)DB::val('SELECT COALESCE(MAX(line_no),0) FROM document_items WHERE document_id = :d',
                                 ['d' => $docId], 0);
            foreach ($valid as $v) {
                $r = $v['raw'];
                $price = $r['unit_price'] !== ''
                    ? self::num($r['unit_price'])
                    : ($doc['doc_type'] === 'VY' ? (float)$v['product']['sale_price'] : (float)$v['product']['purchase_price']);
                DB::insert('document_items', [
                    'document_id' => $docId,
                    'line_no'     => ++$line,
                    'product_id'  => $v['product_id'],
                    'location_id' => $v['location_id'],
                    'batch_no'    => mb_substr($r['batch_no'], 0, 50),
                    'quantity'    => $v['qty'],
                    'unit_id'     => (int)$v['product']['unit_id'],
                    'unit_price'  => $price,
                    'vat_rate'    => (float)$v['product']['vat_rate'],
                    'line_total'  => round($v['qty'] * $price, 2),
                    'note'        => mb_substr($r['note'] ?? '', 0, 255),
                ]);
            }
            Stock::recalcDocument($docId);
            DB::commit();
            Audit::log('DOCUMENT', $docId, 'IMPORT', 'Import ' . count($valid) . ' položiek zo súboru');
            return ['ok' => true, 'doc_id' => $docId,
                    'message' => 'Do dokladu <b>' . h((string)$doc['number']) . '</b> bolo pridaných '
                                 . count($valid) . ' položiek.'];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Chyba pri zápise: ' . $e->getMessage()];
        }
    }

    private static function commitInventory(array $valid, array $opt, int $uid): array
    {
        $invId = (int)($opt['inventory_id'] ?? 0);
        $inv = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c AND status IN ('OPEN','COUNTING')",
                       ['i' => $invId, 'c' => Auth::companyId()]);
        if (!$inv) {
            return ['ok' => false, 'message' => 'Inventúra neexistuje alebo už nie je otvorená.'];
        }
        $done = 0;
        $notFound = 0;
        DB::begin();
        try {
            foreach ($valid as $v) {
                $item = DB::one(
                    'SELECT id FROM inventory_items
                     WHERE inventory_id = :i AND product_id = :p AND location_id = :l AND batch_no = :b LIMIT 1',
                    ['i' => $invId, 'p' => $v['product_id'], 'l' => $v['location_id'],
                     'b' => mb_substr($v['raw']['batch_no'] ?? '', 0, 50)]
                );
                if (!$item) {
                    if (empty($opt['add_missing'])) {
                        $notFound++;
                        continue;
                    }
                    $item = ['id' => DB::insert('inventory_items', [
                        'inventory_id'        => $invId,
                        'product_id'          => $v['product_id'],
                        'location_id'         => $v['location_id'],
                        'batch_no'            => mb_substr($v['raw']['batch_no'] ?? '', 0, 50),
                        'system_quantity'     => 0,
                        'counted_quantity'    => 0,
                        'difference_quantity' => 0,
                        'unit_price'          => (float)$v['product']['purchase_price'],
                        'difference_value'    => 0,
                        'is_counted'          => 0,
                    ])];
                }
                Inventory::saveCount((int)$item['id'], $v['qty'], $uid, mb_substr($v['raw']['note'] ?? 'Import', 0, 255));
                $done++;
            }
            DB::commit();
            Audit::log('INVENTORY', $invId, 'IMPORT', "Import zápisu: $done položiek");
            $msg = "Zapísaných <b>$done</b> položiek do inventúry " . h((string)$inv['number']) . '.';
            if ($notFound > 0) {
                $msg .= " Nenájdených v inventúre: $notFound (zapnite dopĺňanie chýbajúcich).";
            }
            return ['ok' => true, 'message' => $msg, 'inventory_id' => $invId];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Chyba pri zápise: ' . $e->getMessage()];
        }
    }

    /* ================================================================
     * Vzorové súbory (CSV šablóny)
     * ================================================================ */
    public static function template(string $type): string
    {
        $def = self::definition($type);
        if ($def === null) {
            throw new InvalidArgumentException('Neznámy druh importu.');
        }
        $head = [];
        $sample = [];
        foreach ($def['fields'] as $key => $f) {
            $head[] = $f[0];
        }
        $samples = [
            'products'   => [['TOV000001', 'Skrutka M8 nerez', '8590000000001', 'Materiál', 'ks', '23', '0.35', '0.55', '50', '500', '12', '0.012', '0', '0', '0', '1']],
            'partners'   => [['P001', 'Alfa Trade s.r.o.', 'SUPPLIER', '12345678', '2023456789', 'SK2023456789', 'Hlavná 1', 'Nitra', '94901', 'Slovensko', 'info@alfa.sk', '+421900000000', 'Ján Novák']],
            'stock_init' => [['TOV000001', '150', '0.35', 'A-01-01', '', '']],
            'docitems'   => [['TOV000001', '25', '0.35', 'A-01-01', '', 'poznámka']],
            'inventory'  => [['TOV000001', '148', 'A-01-01', '', 'prepočítané']],
        ];
        $out = "\xEF\xBB\xBF" . implode(';', $head) . "\r\n";
        foreach ($samples[$type] ?? [] as $row) {
            $out .= implode(';', $row) . "\r\n";
        }
        return $out;
    }
}
