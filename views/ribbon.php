<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Ovládanie obrazovky – akcie v hlavičke stránky a nástroje nad zoznamom.
 *
 * (Kedysi pás kariet. Register nižšie – čo je Nový, kam vedie export,
 * súvisiace obrazovky – zostal; mení sa len to, kde sa tlačidlá ukážu.)
 *
 * Pôvodný popis pásu kariet:
 *
 * Usporiadanie: vodorovné karty, v každej skupiny
 * tlačidiel oddelené zvislou čiarou a každá skupina má dole svoj názov.
 * Prvé tlačidlo skupiny je veľké s ikonou nad textom, ostatné sú malé
 * v dvoch radoch vedľa seba.
 *
 * Karty sú štyri, vždy v rovnakom poradí:
 *
 *   Domov    program sám – nástenka, terminál, profil, odhlásenie
 *   Prehľad  ovládanie otvorenej mriežky; na každej obrazovke rovnaké
 *            (Nový, Oprava, Zrušiť, Nastav, filtre, Tlač, Export, Nájsť)
 *   Akcie    to, čo vie práve táto obrazovka – mení sa podľa routy
 *   Systém   nastavenia a dohľad; len pre správcu
 *
 * Po otvorení obrazovky je aktívna karta „Prehľad", pretože používateľ
 * najčastejšie pracuje s mriežkou pred sebou.
 *
 * Tvar definície:
 *   'Názov karty' => [
 *       ['Názov skupiny', [
 *           ['ikona', 'Popis', url, 'veľké|malé', právo, 'off' => …],
 *       ]],
 *   ]
 *
 * Kľúč 'grid' => 'edit' znamená, že tlačidlo neodkazuje na stránku, ale
 * ovláda mriežku v prehliadači – obsluhuje ho public/assets/js/grid.js.
 */

/**
 * Vyhodí z karty tlačidlá, ktoré by na nej boli dvakrát.
 *
 * Stránka posiela svoje akcie a register kontextu pridáva svoje – „Nová
 * zásielka" by sa tak objavila dvakrát. Rovnaké je to, čo vedie na tú
 * istú adresu alebo robí tú istú akciu. Prázdne skupiny zmiznú.
 */
function ribbon_dedupe(array $groups): array
{
    $videne = [];
    $out    = [];
    foreach ($groups as [$gname, $btns]) {
        $nove = [];
        foreach ($btns as $b) {
            $kluc = ($b['grid'] ?? '') . '|' . json_encode($b['post'] ?? null)
                  . '|' . ($b['submit'] ?? '') . '|' . ($b['toggle'] ?? '')
                  . '|' . ((string)($b[2] ?? '#') !== '#' ? (string)$b[2] : (string)$b[1]);
            if (isset($videne[$kluc])) {
                continue;
            }
            $videne[$kluc] = true;
            $nove[] = $b;
        }
        if ($nove) {
            $out[] = [$gname, $nove];
        }
    }
    return $out;
}

/**
 * Akého druhu je obrazovka – podľa toho sa skladá karta obrazovky.
 *
 *   'grid'   hlavným obsahom je zoznam, s ktorým sa pracuje: záznamy
 *            sa zakladajú a opravujú, k tomu filtre, uložené zostavy,
 *            zoskupenia, grafy a Master x Detail
 *   'report' zoznam len na čítanie (história, denník, prehľady):
 *            to isté, ale bez Nový / Oprava / Zrušiť – meniť sa nedá nič
 *   'list'   krátky číselník: zoznam vľavo, formulár vpravo. Stačí
 *            Nastav, filter, Nájsť, Oprava a Zrušiť
 *   'plain'  formulár, detail alebo nástroj – mriežka tam buď nie je,
 *            alebo je len pomocná tabuľka pod formulárom
 *
 * Register je napísaný ručne naschvál. Odvodzovať to z kódu stránky sa
 * nedá: `product_card` má desať tabuliek a ani jedna nie je zoznam, s
 * ktorým by sa dalo pracovať. Nová obrazovka sa doplní sem; keby sa na
 * to zabudlo, `tools/check_app.py` to ohlási.
 */
function ribbon_screen_kind(string $page): string
{
    /* Zoznamy so serverovým filtrovaním aj číselníky, kde je mriežka
       tým hlavným, čo na obrazovke je. */
    static $grid = [
        'blocked', 'claims', 'documents', 'inventory', 'locations', 'orders',
        'pallets', 'partners', 'products', 'sales', 'serials', 'shipments',
        'stock', 'users', 'waves',
    ];
    /* Len na čítanie – história a denníky sa neopravujú, ale zoskupiť
       a vykresliť do grafu ich treba často. */
    static $report = [
        'audit', 'errors', 'movements', 'reports',
    ];
    /* Krátke číselníky: zoznam vľavo, formulár vpravo. Uložené zostavy
       ani grafy tu nikto nepotrebuje. */
    static $list = [
        'carriers', 'categories', 'currencies', 'kits', 'pricelevels',
        'series', 'units', 'warehouses',
    ];

    /* Formulár tej istej routy (?a=new, ?a=edit) žiadnu mriežku nemá –
       zoznam je preč a na obrazovke je rozpísaný záznam. Nástroje
       mriežky by tam nemali čo ovládať. */
    if (in_array(get_str('a'), ['new', 'edit', 'view'], true)) {
        return 'plain';
    }

    if (in_array($page, $grid, true)) {
        return 'grid';
    }
    if (in_array($page, $report, true)) {
        return 'report';
    }
    if (in_array($page, $list, true)) {
        return 'list';
    }
    return 'plain';
}

/**
 * Doplní karte „Prehľad" odkazy, ktoré sa na každej obrazovke volajú inak:
 * kam vedie Nový a odkiaľ sa berie export. Keď obrazovka takú možnosť
 * nemá, tlačidlo zostane zosvetlené.
 *
 * Stránka môže čokoľvek z toho prebiť cez `$RIBBON` (kľúče new, export,
 * export2, self).
 *
 * @return array{new?:string,export?:string,export2?:string,self?:string}
 */
function ribbon_grid_ctx(string $page, array $ctx): array
{
    $out = [];

    /* Nový záznam */
    switch ($page) {
        case 'products':
            if (Auth::can('product.edit')) {
                $out['new'] = url('products', ['a' => 'new']);
            }
            break;
        case 'partners':
            if (Auth::can('partner.edit')) {
                $out['new'] = url('partners', ['a' => 'new']);
            }
            break;
        case 'locations':
        case 'warehouses':
            if (Auth::can('warehouse.edit')) {
                $out['new'] = url('locations', ['a' => 'new']);
            }
            break;
        case 'inventory':
            if (Auth::can('inventory.edit')) {
                $out['new']   = url('inventory', ['a' => 'new']);
                $out['modal'] = 'Nová inventúra';
            }
            break;
        case 'orders':
            if (Auth::can('order.edit')) {
                $out['new'] = url('order_form');
            }
            break;
        case 'sales':
        case 'sales_view':
            if (Auth::can('sales.edit')) {
                $out['new'] = url('sales_form');
            }
            break;
        case 'users':
            if (Auth::can('admin.users')) {
                $out['new'] = url('users', ['a' => 'new']);
            }
            break;
        case 'documents':
            $type = (string)($ctx['type'] ?? get_str('type'));
            if ($type !== '' && Auth::canDoc($type, 'edit')) {
                $out['new'] = url('document_form', ['type' => $type]);
            }
            break;
        /* Obrazovky, ktoré svoj „nový záznam" majú, len sa naň doteraz
           nedalo kliknúť z karty Prehľad – tlačidlo Nový tam ostávalo
           zosvetlené, hoci akcia existuje. */
        case 'blocked':
            if (Auth::can('stock.block')) {
                $out['new'] = url('blocked', ['a' => 'new']);
            }
            break;
        case 'claims':
        case 'claim_view':
            if (Auth::can('claim.edit')) {
                $out['new'] = url('claims', ['a' => 'new']);
            }
            break;
        case 'shipments':
        case 'shipment_view':
            if (Auth::can('shipment.edit')) {
                $out['new'] = url('shipments', ['a' => 'new']);
            }
            break;
        case 'waves':
            if (Auth::can('wave.edit')) {
                $out['new'] = url('waves', ['a' => 'new']);
            }
            break;
        case 'pallets':
            if (Auth::can('pallet.edit')) {
                $out['new'] = url('pallets', ['a' => 'new']);
            }
            break;
    }

    /* Export – obrazovky ho robia jednotne cez `export=xlsx` a výsledok
       je zošit Excelu: tučná hlavička, zapnutý filter, čísla číslami. */
    $csv = ['products', 'stock', 'movements', 'documents', 'orders', 'sales', 'reports'];
    if (in_array($page, $csv, true)) {
        $q = ['export' => 'xlsx'] + array_filter([
            'type' => (string)($ctx['type'] ?? get_str('type')),
            'r'    => (string)get_str('r'),
        ], static fn($v) => $v !== '');
        $out['export'] = url($page, $q);
    }

    /* Krátky formulár (karta, partner, číselník) sa otvára v okne;
       doklad a objednávka majú položky a patria na celú stránku. */
    $modalPages = ['products' => 'Nová skladová karta', 'partners' => 'Nový partner',
                   'users' => 'Nový používateľ', 'locations' => 'Nová lokácia',
                   'inventory' => 'Nová inventúra', 'blocked' => 'Zablokovať zásobu',
                   'claims' => 'Nová reklamácia', 'shipments' => 'Nová zásielka',
                   'pallets' => 'Nová paleta'];
    if (isset($out['new'], $modalPages[$page])) {
        $out['modal'] = $modalPages[$page];
    }

    foreach (['new', 'export', 'export2', 'self', 'modal'] as $k) {
        if (!empty($ctx[$k])) {
            $out[$k] = $ctx[$k];
        }
    }
    /* Stránka môže všeobecné „Nový" vypnúť: $RIBBON['new'] = ''. */
    if (array_key_exists('new', $ctx) && (string)$ctx['new'] === '') {
        unset($out['new'], $out['modal']);
    }
    return $out;
}

/**
 * Kontextová karta pre konkrétnu obrazovku.
 * @return array{0:string,1:array}|null
 */
function ribbon_context(string $page, array $ctx): ?array
{
    switch ($page) {
        case 'products':
        case 'product_card':
            return ['Skladové karty', [
                ['Tlač a výstup', [
                    ['print', "Etikety\ntovaru", $ctx['labels'] ?? url('product_labels'), 'big', 'product.view', 'target' => '_blank'],
                    ['file-arrow-up', 'Import z Excelu', url('import'), 'small', 'product.edit'],
                ]],
                ['Súvisiace', [
                    ['boxes-stacked', "Stav\nkarty", url('stock'), 'big', 'stock.view'],
                    ['arrows-up-down', 'Pohyby karty', url('movements'), 'small', 'movement.view'],
                    ['tags', 'Skupiny kariet', url('categories'), 'small', 'product.view'],
                ]],
            ]];

        case 'documents':
        case 'document_form':
        case 'document_view':
            $type = (string)($ctx['type'] ?? get_str('type'));
            /* V prehľade všetkých typov sa nedá povedať, aký doklad
               znamená „Nový" – preto sú tu tri samostatné tlačidlá. */
            $novy = [];
            if ($type === '' && $page === 'documents') {
                if (Auth::can('doc.in.edit')) {
                    $novy[] = ['inbox', "Nová\npríjemka", url('document_form', ['type' => 'PR']), 'big', null];
                }
                if (Auth::can('doc.out.edit')) {
                    $novy[] = ['arrow-up-from-bracket', 'Nová výdajka', url('document_form', ['type' => 'VY']), 'small', null];
                }
                if (Auth::can('doc.transfer.edit')) {
                    $novy[] = ['right-left', 'Nová prevodka', url('document_form', ['type' => 'PP']), 'small', null];
                }
            }
            return ['Doklady', array_merge($novy ? [['Nový doklad', $novy]] : [], [
                ['Doklad', [
                    ['print', "Tlač\ndokladu", $ctx['print'] ?? '#', 'big', null, 'off' => empty($ctx['print']), 'target' => '_blank'],
                    ['file-pdf', 'Dodací list', $ctx['delivery'] ?? '#', 'small', null, 'off' => empty($ctx['delivery']), 'target' => '_blank'],
                    ['copy', 'Prehľad všetkých typov', url('documents'), 'small', null],
                ]],
                ['Prenos', [
                    ['barcode', "Otvoriť\nterminál", 'scan/index.php', 'big', null],
                    ['right-left', 'Prevodka medzi skladmi', url('documents', ['type' => 'PP']), 'small', 'doc.transfer.view'],
                ]],
                ['Súvisiace', [
                    ['arrows-up-down', "História\npohybov", url('movements', $type !== '' ? ['dtype' => $type] : []), 'big', 'movement.view'],
                ]],
            ])];

        case 'errors':
            return ['Chyby aplikácie', [
                ['Súvisiace', [
                    ['clipboard-list', "Auditný\ndenník", url('audit'), 'big', 'admin.audit'],
                    ['shield-halved', 'Kontrola integrity', url('integrity'), 'small', 'admin.company'],
                ]],
            ]];

        case 'shipments':
            return ['Expedícia', [
                ['Zásielka', [
                    ['plus', "Nová\nzásielka", url('shipments', ['a' => 'new']), 'big', 'shipment.edit'],
                ]],
                ['Súvisiace', [
                    ['file-csv', 'Podklad pre prepravcu', url('shipments', ['a' => 'export']), 'small', 'shipment.view'],
                    ['truck-fast', 'Prepravcovia', url('carriers'), 'small', 'shipment.view'],
                    ['pallet', 'Palety a SSCC', url('pallets'), 'small', 'pallet.edit'],
                ]],
            ]];

        case 'shipment_view':
            return ['Zásielka', [
                ['Tlač', [
                    ['print', "Baliaci\nlist", url('shipment_print', ['id' => get_int('id')]), 'big', 'shipment.view', 'target' => '_blank'],
                ]],
                ['Súvisiace', [
                    ['truck', 'Zoznam zásielok', url('shipments'), 'small', 'shipment.view'],
                    ['truck-fast', 'Prepravcovia', url('carriers'), 'small', 'shipment.view'],
                ]],
            ]];

        case 'carriers':
            return ['Prepravcovia', [
                ['Súvisiace', [
                    ['truck', "Expedícia", url('shipments'), 'big', 'shipment.view'],
                ]],
            ]];

        case 'kits':
            return ['Montáž sád', [
                ['Súvisiace', [
                    ['boxes-stacked', "Stav\nskladu", url('stock'), 'big', 'stock.view'],
                    ['inbox', 'Príjemky', url('documents', ['type' => 'PR']), 'small', 'doc.in.view'],
                    ['arrow-up-from-bracket', 'Výdajky', url('documents', ['type' => 'VY']), 'small', 'doc.out.view'],
                ]],
            ]];

        case 'serials':
            return ['Sériové čísla', [
                ['Súvisiace', [
                    ['boxes-stacked', "Stav\nskladu", url('stock'), 'big', 'stock.view'],
                    ['rotate-left', 'Reklamácie', url('claims'), 'small', 'claim.view'],
                    ['arrows-up-down', 'História pohybov', url('movements'), 'small', 'movement.view'],
                ]],
            ]];

        case 'claims':
            return ['Reklamácie a vratky', [
                ['Reklamácia', [
                    ['plus', "Nová\nreklamácia", url('claims', ['a' => 'new']), 'big', 'claim.edit'],
                ]],
                ['Súvisiace', [
                    ['rotate-left', 'Vratky od odberateľov', url('documents', ['type' => 'VO']), 'small', 'doc.in.view'],
                    ['rotate-right', 'Vratky dodávateľom', url('documents', ['type' => 'VD']), 'small', 'doc.out.view'],
                    ['ban', 'Blokovaná zásoba', url('blocked'), 'small', 'stock.view'],
                ]],
            ]];

        case 'claim_view':
            return ['Reklamácia', [
                ['Súvisiace', [
                    ['rotate-left', "Zoznam\nreklamácií", url('claims'), 'big', 'claim.view'],
                    ['ban', 'Blokovaná zásoba', url('blocked'), 'small', 'stock.view'],
                ]],
            ]];

        case 'blocked':
            return ['Blokovaná zásoba', [
                ['Blokovanie', [
                    ['ban', "Zablokovať\nzásobu", url('blocked', ['a' => 'new']), 'big', 'stock.block'],
                ]],
                ['Súvisiace', [
                    ['boxes-stacked', "Stav\nskladu", url('stock'), 'big', 'stock.view'],
                    ['arrows-up-down', 'História pohybov', url('movements'), 'small', 'movement.view'],
                    ['arrow-up-from-bracket', 'Výdajky', url('documents', ['type' => 'VY']), 'small', 'doc.out.view'],
                ]],
            ]];

        case 'stock':
            return ['Stav skladu', [
                ['Súvisiace', [
                    ['arrows-up-down', "História\npohybov", url('movements'), 'big', 'movement.view'],
                    ['ban', 'Blokovaná zásoba', url('blocked'), 'small', 'stock.view'],
                    ['list-check', 'Inventúry', url('inventory'), 'small', 'inventory.view'],
                    ['triangle-exclamation', 'Čo treba objednať', url('reports', ['r' => 'lowstock']), 'small', 'report.view'],
                ]],
                ['Ocenenie', [
                    ['money-bill-wave', "Ocenenie\nzásob", url('reports', ['r' => 'valuation']), 'big', 'report.view'],
                ]],
            ]];

        case 'inventory':
        case 'inventory_form':
            return ['Inventúra', [
                ['Počítanie', [
                    ['barcode', "Počítanie\nv hale", 'scan/index.php?p=inv', 'big', null],
                ]],
                ['Súvisiace', [
                    ['boxes-stacked', "Stav\nskladu", url('stock'), 'big', 'stock.view'],
                    ['arrows-up-down', 'Pohyby z inventúry', url('movements', ['dtype' => 'IP']), 'small', 'movement.view'],
                ]],
            ]];

        case 'orders':
        case 'order_form':
        case 'order_view':
            $novy = [];
            if (Auth::can('order.edit')) {
                $novy[] = ['wand-magic-sparkles', "Návrh z\npodlimitných", url('order_form', ['a' => 'new', 'suggest' => 1]), 'big', null];
            }
            return ['Objednávky', array_merge($novy ? [['Vytvorenie', $novy]] : [], [
                ['Objednávka', [
                    ['print', 'Tlač objednávky', $ctx['print'] ?? '#', 'small', null, 'off' => empty($ctx['print']), 'target' => '_blank'],
                ]],
                ['Podklady', [
                    ['triangle-exclamation', "Čo treba\nobjednať", url('reports', ['r' => 'lowstock']), 'big', 'report.view'],
                    ['users', 'Dodávatelia', url('partners'), 'small', 'partner.view'],
                ]],
            ])];

        case 'sales':
        case 'sales_form':
        case 'sales_view':
            return ['Objednávky odberateľov', [
                ['Objednávka', [
                    ['print', "Tlač\nobjednávky", $ctx['print'] ?? '#', 'big', null, 'off' => empty($ctx['print']), 'target' => '_blank'],
                    ['layer-group', 'Vlnové vychystávanie', url('waves'), 'small', 'wave.view'],
                ]],
                ['Súvisiace', [
                    ['boxes-stacked', "Stav\nskladu", url('stock'), 'big', 'stock.view'],
                    ['arrow-up-from-bracket', 'Výdajky', url('documents', ['type' => 'VY']), 'small', 'doc.out.view'],
                    ['users', 'Odberatelia', url('partners'), 'small', 'partner.view'],
                ]],
            ]];

        case 'partners':
            return ['Partneri', [
                ['Súvisiace', [
                    ['chart-line', "Obrat\npartnerov", url('reports', ['r' => 'partners']), 'big', 'report.view'],
                    ['cart-shopping', 'Objednávky', url('orders'), 'small', 'order.view'],
                ]],
            ]];

        case 'locations':
        case 'warehouses':
            return ['Sklady', [
                ['Tlač', [
                    ['print', "Etikety\nlokácií", url('location_labels'), 'big', 'warehouse.view', 'target' => '_blank'],
                ]],
                ['Súvisiace', [
                    ['warehouse', "Sklady", url('warehouses'), 'big', 'warehouse.view'],
                    ['boxes-stacked', 'Čo na nich leží', url('stock'), 'small', 'stock.view'],
                ]],
            ]];

        case 'reports':
            /* Zoznam zostáv posiela stránka sama (podľa práv na ceny). */
            return ['Zostavy', []];

        case 'movements':
            return ['Pohyby', [
                ['Súvisiace', [
                    ['boxes-stacked', "Stav\nskladu", url('stock'), 'big', 'stock.view'],
                    ['copy', 'Doklady', url('documents'), 'small', null],
                ]],
            ]];

        default:
            return null;
    }
}

/**
 * Rozloží ovládanie obrazovky do hlavičky stránky.
 *
 * Pás kariet je preč. Každé tlačidlo má jedno miesto podľa toho,
 * čo robí:
 *
 *   back      odkaz späť na zoznam – vľavo nad nadpisom
 *   primary   hlavná akcia obrazovky (Nový…, Uložiť, Realizovať) – plné tlačidlo
 *   second    ďalšie časté akcie – obrysové tlačidlá vedľa hlavného
 *   more      zriedkavé akcie – menu „Ďalšie"
 *   danger    mazanie a rušenie – na spodku menu „Ďalšie", červené
 *   print     tlačové výstupy – menu „Tlač" (alebo jedno tlačidlo)
 *   related   súvisiace obrazovky – menu „Prejsť na"
 *   filters   rýchle prepínače zoznamu (Otvorené / Všetky…) – nad zoznamom
 *   tools     ovládanie zoznamu (filter, stĺpce, zostavy, export) – nad zoznamom vpravo
 *
 * Tlačidlo, ktoré by bolo dvakrát (rovnaká adresa alebo akcia), sa
 * zobrazí len raz. Zosvetlené („off") tlačidlá sa nezobrazujú vôbec –
 * čo sa nedá použiť, len zavadzia.
 */
function pagebar_build(string $page, array $ctx = []): array
{
    $out = ['back' => null, 'primary' => [], 'second' => [], 'more' => [], 'danger' => [],
            'print' => [], 'related' => [], 'filters' => [], 'tools' => [], 'menus' => []];

    $gc   = ribbon_grid_ctx($page, $ctx);
    $kind = ribbon_screen_kind($page);
    $seen = [];

    $key = static function (array $b): string {
        return ($b['grid'] ?? '') . '|' . json_encode($b['post'] ?? null)
             . '|' . (is_bool($b['submit'] ?? null) ? '1' : ($b['submit'] ?? '')) . '|' . ($b['toggle'] ?? '')
             . '|' . ($b['bsmodal'] ?? '')
             . '|' . ((string)($b[2] ?? '#') !== '#' ? (string)$b[2] : (string)$b[1]);
    };
    $ok = static function (array $b) use (&$seen, $key): bool {
        if (!empty($b['off'])) {
            return false;
        }
        $perm = $b[4] ?? null;
        if ($perm !== null && !Auth::can($perm)) {
            return false;
        }
        $k = $key($b);
        if (isset($seen[$k])) {
            return false;
        }
        $seen[$k] = true;
        return true;
    };
    $isPrint = static fn(array $b): bool =>
        in_array($b[0], ['print', 'file-pdf'], true) || (($b['target'] ?? '') === '_blank' && !isset($b['post']));

    /* 1. Nový záznam – hlavná akcia zoznamu */
    if (!empty($gc['new']) && $kind !== 'plain') {
        $label = (string)($gc['modal'] ?? '');
        if ($label === '') {
            $dt    = (string)($ctx['type'] ?? get_str('type'));
            $names = ['orders' => 'Nová objednávka', 'sales' => 'Nová objednávka', 'waves' => 'Nová vlna',
                      'locations' => 'Nová lokácia', 'warehouses' => 'Nová lokácia'];
            $label = $names[$page] ?? 'Nový záznam';
            if ($page === 'documents') {
                $label = $dt !== '' && isset(doc_types()[$dt])
                    ? 'Nová ' . mb_strtolower((string)doc_types()[$dt]['name'])
                    : 'Nový doklad';
            }
        }
        $b = ['plus', $label, $gc['new'], 'big', null, 'modal' => $gc['modal'] ?? null];
        /* Keď stránka posiela vlastné tlačidlo s tým istým názvom
           (napr. „Nový používateľ" otvára okno priamo na stránke), platí
           to jej – inak by boli vedľa seba dve rovnaké tlačidlá. */
        $norm = static fn($t): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$t)));
        foreach ((array)($ctx['actions'] ?? []) as $g) {
            foreach ((array)($g[1] ?? []) as $pb) {
                if (is_array($pb) && $norm($pb[1] ?? '') === $norm($label) && empty($pb['off'])) {
                    $b = $pb;
                    $b[0] = 'plus';
                }
            }
        }
        if ($ok($b)) {
            $out['primary'][] = $b;
        }
    }

    /* 2. Akcie, ktoré posiela stránka */
    foreach ((array)($ctx['actions'] ?? []) as $g) {
        [$gname, $btns] = [$g[0] ?? '', (array)($g[1] ?? [])];
        $isFilter = in_array($gname, ['Zobraziť', 'Zásoba', 'Karty', 'Zostava'], true);
        if (!$isFilter && $btns) {
            $isFilter = true;
            foreach ($btns as $b) {
                if (!array_key_exists('on', $b)) {
                    $isFilter = false;
                    break;
                }
            }
        }
        if ($isFilter) {
            $chips = [];
            foreach ($btns as $b) {
                if ($ok($b)) {
                    $chips[] = $b;
                }
            }
            if ($chips) {
                $out['filters'][] = [$gname, $chips];
            }
            continue;
        }
        foreach ($btns as $b) {
            if (!$ok($b)) {
                continue;
            }
            $label = str_replace("\n", ' ', (string)$b[1]);
            if (str_starts_with($label, 'Späť')) {
                $out['back'] = $b;
            } elseif (!empty($b['danger'])) {
                $out['danger'][] = $b;
            } elseif ($isPrint($b)) {
                $out['print'][] = $b;
            } elseif (($b[3] ?? 'small') === 'big' && !$out['primary']) {
                $out['primary'][] = $b;
            } elseif (($b[3] ?? 'small') === 'big') {
                $out['second'][] = $b;
            } else {
                $out['more'][] = $b;
            }
        }
    }

    /* 3. Výstupy – len pri zozname; formulár a detail nemajú čo exportovať */
    foreach (['export' => 'Excel', 'export2' => 'Excel s položkami'] as $k => $lbl) {
        if (!empty($gc[$k]) && $kind !== 'plain') {
            $b = ['file-excel', $lbl, $gc[$k], 'small', null];
            if ($ok($b)) {
                $out['tools'][] = $b + ['title' => 'Uložiť zoznam do Excelu'];
            }
        }
    }

    /* 4. Súvisiace obrazovky, tlač a vytváranie z registra kontextu */
    $ctxTab  = ribbon_context($page, $ctx);
    $create  = ['Nový doklad', 'Vytvorenie', 'Zásielka', 'Reklamácia', 'Blokovanie', 'Počítanie'];
    foreach ((array)($ctxTab[1] ?? []) as [$gname, $btns]) {
        foreach ((array)$btns as $b) {
            if (!$ok($b)) {
                continue;
            }
            if ($isPrint($b)) {
                $out['print'][] = $b;
            } elseif (in_array($gname, $create, true)) {
                /* Zakladať nové patrí do zoznamu, nie do detailu iného záznamu. */
                if ($kind === 'plain' && $gname !== 'Počítanie') {
                    continue;
                }
                if (!$out['primary']) {
                    $out['primary'][] = $b;
                } else {
                    $out['second'][] = $b;
                }
            } else {
                $out['related'][] = $b;
            }
        }
    }

    /* 5. Ovládanie zoznamu */
    if ($kind !== 'plain') {
        $out['tools'] = array_merge([
            ['filter', 'Filter', '#', 'small', null, 'grid' => 'filters', 'title' => 'Riadok filtrov pod hlavičkou zoznamu'],
            ['magnifying-glass', 'Hľadať', '#', 'small', null, 'grid' => 'find', 'title' => 'Hľadať v zozname (Ctrl+F)'],
            ['table-columns', 'Stĺpce', '#', 'small', null, 'grid' => 'cols', 'title' => 'Ktoré stĺpce sú vidieť a v akom poradí'],
        ], $out['tools']);
        if ($kind === 'grid' || $kind === 'report') {
            $out['menus'][] = ['Zostavy', 'layer-group', [
                ['floppy-disk', 'Uložené zostavy', '#', 'small', null, 'grid' => 'views'],
                ['table-cells-large', 'Zoskupiť (kontingenčná tabuľka)', '#', 'small', null, 'grid' => 'group'],
                ['chart-column', 'Graf', '#', 'small', null, 'grid' => 'chart'],
                ['table-columns', 'Detail pod zoznamom', '#', 'small', null, 'grid' => 'detail'],
            ]];
        }
    }

    /* Viac ako tri obrysové tlačidlá je už neprehľadné – zvyšok do „Ďalšie". */
    if (count($out['second']) > 3) {
        $out['more']   = array_merge(array_slice($out['second'], 3), $out['more']);
        $out['second'] = array_slice($out['second'], 0, 3);
    }
    return $out;
}

/** Hlavička stránky: späť, nadpis a akcie. */
function pagebar_render_header(string $page, array $ctx, string $title, string $icon, string $subtitle): void
{
    $pb = pagebar_build($page, $ctx);
    $GLOBALS['HX_PAGEBAR'] = $pb;
    ?>
    <div class="hx-pagehead">
      <div class="hx-ph-text">
        <?php if ($pb['back']): $bk = $pb['back']; ?>
          <a class="hx-back" href="<?= h((string)$bk[2]) ?>"><i class="fa-solid fa-arrow-left"></i>
            <?= h(trim(str_replace(['Späť na', 'Späť'], ['', ''], str_replace("\n", ' ', (string)$bk[1]))) ?: 'späť') ?></a>
        <?php endif; ?>
        <h1 class="hx-title"><i class="fa-solid fa-<?= h($icon) ?>"></i> <?= h($title) ?></h1>
        <?php if ($subtitle !== ''): ?><div class="hx-subtitle"><?= h($subtitle) ?></div><?php endif; ?>
      </div>
      <div class="hx-ph-actions">
        <?php
        if ($pb['related']) {
            pagebar_menu('Prejsť na', 'compass', $pb['related'], 'hx-btn-quiet');
        }
        if ($pb['more'] || $pb['danger']) {
            pagebar_menu('Ďalšie', 'ellipsis', $pb['more'], 'hx-btn-quiet', $pb['danger']);
        }
        if (count($pb['print']) === 1) {
            pagebar_btn($pb['print'][0], 'hx-btn hx-btn-line');
        } elseif ($pb['print']) {
            pagebar_menu('Tlač', 'print', $pb['print'], 'hx-btn hx-btn-line');
        }
        foreach ($pb['second'] as $b) {
            pagebar_btn($b, 'hx-btn hx-btn-line');
        }
        foreach ($pb['primary'] as $b) {
            pagebar_btn($b, 'hx-btn hx-btn-main');
        }
        ?>
      </div>
    </div>
    <?php
}

/** Riadok nad zoznamom: rýchle prepínače vľavo, nástroje zoznamu vpravo. */
function pagebar_render_viewbar(): void
{
    $pb = $GLOBALS['HX_PAGEBAR'] ?? null;
    if (!$pb || (!$pb['filters'] && !$pb['tools'] && !$pb['menus'])) {
        return;
    }
    ?>
    <div class="hx-viewbar">
      <div class="hx-vb-left">
        <?php foreach ($pb['filters'] as [$gname, $chips]): ?>
          <div class="hx-seg" role="group" aria-label="<?= h($gname) ?>">
            <?php foreach ($chips as $b): ?>
              <?php pagebar_btn($b, 'hx-seg-btn' . (!empty($b['on']) ? ' on' : '')); ?>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="hx-vb-right">
        <?php foreach ($pb['tools'] as $b): ?>
          <?php pagebar_btn($b, 'hx-tool'); ?>
        <?php endforeach; ?>
        <?php foreach ($pb['menus'] as [$mname, $micon, $items]): ?>
          <?php pagebar_menu($mname, $micon, $items, 'hx-tool'); ?>
        <?php endforeach; ?>
        <button type="button" class="hx-tool" data-print-screen title="Vytlačiť, čo je na obrazovke">
          <i class="fa-solid fa-print"></i><span>Tlač</span></button>
      </div>
    </div>
    <?php
}

/** Rozbaľovacie menu s tlačidlami. */
function pagebar_menu(string $label, string $icon, array $items, string $cls, array $danger = []): void
{
    ?>
    <div class="dropdown hx-dd">
      <button type="button" class="<?= h($cls) ?> dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
        <i class="fa-solid fa-<?= h($icon) ?>"></i><span><?= h($label) ?></span>
      </button>
      <div class="dropdown-menu dropdown-menu-end hx-menu">
        <?php foreach ($items as $b) { pagebar_btn($b, 'dropdown-item'); } ?>
        <?php if ($danger): ?>
          <?php if ($items): ?><div class="dropdown-divider"></div><?php endif; ?>
          <?php foreach ($danger as $b) { pagebar_btn($b, 'dropdown-item hx-danger'); } ?>
        <?php endif; ?>
      </div>
    </div>
    <?php
}

/** Jedno tlačidlo – rovnaké dátové atribúty ako kedysi v páse, takže
 *  obsluha v app.js, grid.js a modal.js funguje bez zmeny. */
function pagebar_btn(array $b, string $cls, ?string $forceLabel = null): void
{
    [$icon, $label, $href] = [$b[0], $b[1], $b[2]];
    $label = $forceLabel ?? str_replace("\n", ' ', (string)$label);
    $extra = '';
    if (!empty($b['modal'])) {
        $extra .= ' data-modal="' . h((string)$b['modal']) . '"';
    }
    if (!empty($b['grid'])) {
        $extra .= ' data-grid-act="' . h((string)$b['grid']) . '"';
    }
    if (!empty($b['post'])) {
        $extra .= " data-rb-post='" . h((string)json_encode($b['post'], JSON_UNESCAPED_UNICODE)) . "'";
        if (!empty($b['to'])) {
            $extra .= ' data-rb-to="' . h((string)$b['to']) . '"';
        }
    }
    if (!empty($b['submit'])) {
        $extra .= ' data-rb-submit="' . h($b['submit'] === true ? '1' : (string)$b['submit']) . '"';
    }
    if (!empty($b['toggle'])) {
        $extra .= ' data-toggle-box="' . h((string)$b['toggle']) . '"';
    }
    if (!empty($b['confirm'])) {
        $extra .= ' data-rb-confirm="' . h((string)$b['confirm']) . '"';
    }
    if (!empty($b['target'])) {
        $extra .= ' target="' . h((string)$b['target']) . '"';
    }
    if (!empty($b['bsmodal'])) {
        $extra .= ' data-bs-toggle="modal" data-bs-target="#' . h((string)$b['bsmodal']) . '"';
    }
    $title = (string)($b['title'] ?? $label);
    ?>
    <a class="<?= h($cls) ?>" href="<?= h((string)$href) ?>"<?= $extra ?> title="<?= h($title) ?>"><i class="fa-solid fa-<?= h($icon) ?>"></i><span><?= h($label) ?></span></a>
    <?php
}
