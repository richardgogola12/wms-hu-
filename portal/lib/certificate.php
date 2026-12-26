<?php
declare(strict_types=1);

/**
 * Obsah PDF – potvrdenie o predaji licencie. Oddelené od pdf.php, aby sa
 * dalo vyrobiť aj bez databázy (test, archív).
 *
 * @param array    $l   licencia + zákazník (stĺpce licenses a customers)
 * @param callable $set nastavenie predajcu: fn(string $kľúč, string $predvolené = ''): string
 */
function license_pdf(array $l, callable $set, array $modules): string
{
    $MODULES = $modules;
    $pdf = new MiniPdf();
    $pdf->addPage();
    $ink   = [0.086, 0.196, 0.31];
    $mut   = [0.36, 0.42, 0.49];
    $gold  = [0.97, 0.84, 0.35];
    $L = 18;            // ľavý okraj (mm)
    $R = 192;           // pravý okraj

    /* pás hore */
    $pdf->rect(0, 0, 210, 30, $ink);
    $pdf->rect(0, 30, 210, 1.4, $gold);
    $pdf->text($L, 13, 'POTVRDENIE O PREDAJI LICENCIE', 15, 'F2', 'L', [1, 1, 1]);
    $pdf->text($L, 21, 'Skladový systém WMS', 10, 'F1', 'L', [0.8, 0.86, 0.92]);
    $pdf->text($R, 13, (string)$l['number'], 15, 'F2', 'R', $gold);
    $pdf->text($R, 21, 'verzia kódu ' . (int)$l['revision'] . ' · vystavené ' . date('d.m.Y'), 9, 'F1', 'R', [0.8, 0.86, 0.92]);

    /* predajca / nadobúdateľ */
    $y = 44;
    $box = static function (float $x, string $title, array $lines) use ($pdf, $y, $mut, $ink): void {
        $pdf->text($x, $y, $title, 8, 'F2', 'L', $mut);
        $yy = $y + 6;
        foreach ($lines as $i => $t) {
            if ($t === '') {
                continue;
            }
            $pdf->text($x, $yy, $t, $i === 0 ? 11 : 9.5, $i === 0 ? 'F2' : 'F1', 'L', $ink);
            $yy += $i === 0 ? 5.6 : 4.6;
        }
    };
    $seller = [$set('seller_name', 'Predajca'), $set('seller_street'),
               trim($set('seller_zip') . ' ' . $set('seller_city')), $set('seller_country'),
               $set('seller_ico') ? 'IČO: ' . $set('seller_ico') : '',
               trim(($set('seller_dic') ? 'DIČ: ' . $set('seller_dic') : '') . ($set('seller_icdph') ? '   IČ DPH: ' . $set('seller_icdph') : '')),
               $set('seller_email'), $set('seller_reg')];
    $cust = [(string)$l['name'], (string)$l['street'], trim($l['zip'] . ' ' . $l['city']), (string)$l['country'],
             $l['ico'] ? 'IČO: ' . $l['ico'] : '', trim(($l['dic'] ? 'DIČ: ' . $l['dic'] : '') . ($l['ic_dph'] ? '   IČ DPH: ' . $l['ic_dph'] : '')),
             (string)$l['email']];
    $box($L, 'PREDÁVAJÚCI (POSKYTOVATEĽ LICENCIE)', $seller);
    $box(110, 'NADOBÚDATEĽ LICENCIE', $cust);

    /* údaje licencie */
    $y = 96;
    $pdf->line($L, $y - 4, $R, $y - 4, 0.3);
    $pdf->text($L, $y + 2, 'ÚDAJE LICENCIE', 8, 'F2', 'L', $mut);
    $rows = [
        ['Číslo licencie', (string)$l['number']],
        ['Dátum predaja', fmt_d((string)$l['sold_at'])],
        ['Platnosť', $l['valid_until'] ? 'do ' . fmt_d((string)$l['valid_until']) : 'trvalá (bez obmedzenia času)'],
        ['Inštalácia', $l['domain'] ? 'len na doméne ' . $l['domain'] : 'jedna inštalácia nadobúdateľa'],
        ['Súčasne prihlásení používatelia (počítač)', (int)$l['max_users'] ? (string)(int)$l['max_users'] : 'bez obmedzenia'],
        ['Súčasne pracujúci v skeneri', (int)$l['max_scanners'] ? (string)(int)$l['max_scanners'] : 'bez obmedzenia'],
        ['Sklady', (int)$l['max_warehouses'] ? (string)(int)$l['max_warehouses'] : 'bez obmedzenia'],
        ['Spoločnosti', (int)$l['max_companies'] ? (string)(int)$l['max_companies'] : 'bez obmedzenia'],
    ];
    if ((float)$l['price'] > 0) {
        $rows[] = ['Cena', number_format((float)$l['price'], 2, ',', ' ') . ' ' . $l['currency']];
    }
    $yy = $y + 9;
    foreach ($rows as $i => [$k, $v]) {
        if ($i % 2 === 0) {
            $pdf->rect($L, $yy - 4, 84, 6, [0.965, 0.973, 0.98]);
        }
        $pdf->text($L + 2, $yy, $k, 9, 'F1', 'L', $mut);
        $pdf->text($L + 40, $yy, $v, 9, 'F2', 'L', $ink);
        $yy += 6;
    }

    /* moduly */
    $mods = (array)json_decode((string)$l['modules'], true);
    $pdf->text(110, $y + 2, 'MODULY', 8, 'F2', 'L', $mut);
    $my = $y + 9;
    foreach ($MODULES as $k => [$nm, $desc]) {
        $on = $k === 'CORE' || in_array($k, $mods, true);
        if (!$on) {
            continue;
        }
        $pdf->rect(110, $my - 3, 2.6, 2.6, [0.1, 0.48, 0.24]);
        $pdf->text(115, $my, $nm, 9.5, 'F2', 'L', $ink);
        $my = $pdf->para(115, $my + 4, 77, $desc, 7.5, 'F1', 1.25, $mut) + 1.2;
    }
    $y = max($yy, $my) + 6;

    /* licenčný kód */
    $pdf->line($L, $y - 4, $R, $y - 4, 0.3);
    $pdf->text($L, $y + 2, 'LICENČNÝ KÓD', 8, 'F2', 'L', $mut);
    $code = (string)$l['code'];
    $lines = (int)ceil(strlen($code) / (int)floor(170 / (600 * 7.4 / 1000 / 2.834645669)));
    $pdf->rect($L, $y + 5, $R - $L, $lines * 3.4 + 6, [0.965, 0.973, 0.98], [0.86, 0.89, 0.92]);
    $y = $pdf->mono($L + 4, $y + 10, $R - $L - 8, $code, 7.4) + 6;
    $y = $pdf->para($L, $y, $R - $L, 'Aktivácia: v systéme WMS otvorte Správa systému → Licencia a značka, vložte celý kód (všetky riadky) '
        . 'a zvoľte Aktivovať licenciu. Kód sa dá zadať aj pri inštalácii. Overí sa bez internetu; ak má server prístup na internet, '
        . 'systém sa raz denne nahlási poskytovateľovi a obnovenú licenciu si stiahne sám.', 8.5, 'F1', 1.35, $mut) + 3;

    /* podmienky */
    $y = $pdf->para($L, $y, $R - $L, $set('pdf_note', 'Licencia oprávňuje nadobúdateľa používať softvér WMS v rozsahu '
        . 'uvedených modulov a limitov. Licenciu nie je dovolené postúpiť tretej osobe bez súhlasu predajcu.'), 8.5, 'F1', 1.35, $ink);

    /* podpisy */
    $y = max($y + 14, 250);
    $pdf->line($L, $y, $L + 70, $y, 0.3, $mut);
    $pdf->line($R - 70, $y, $R, $y, 0.3, $mut);
    $pdf->text($L, $y + 4.5, 'Za predávajúceho', 8, 'F1', 'L', $mut);
    $pdf->text($R - 70, $y + 4.5, 'Za nadobúdateľa', 8, 'F1', 'L', $mut);
    $pdf->text($L, $y + 9, 'V ' . ($set('seller_city') ?: '…………………') . ' dňa ' . fmt_d((string)$l['sold_at']), 8, 'F1', 'L', $mut);

    /* päta */
    $pdf->line($L, 284, $R, 284, 0.2);
    $pdf->text($L, 288.5, trim($set('seller_name') . ' · ' . $set('seller_web') . ' · ' . $set('seller_email'), ' ·'), 7, 'F1', 'L', $mut);
    $pdf->text($R, 288.5, 'Licencia ' . $l['number'] . ' · strana 1/1', 7, 'F1', 'R', $mut);

    return $pdf->output('Licencia ' . $l['number']);
}
