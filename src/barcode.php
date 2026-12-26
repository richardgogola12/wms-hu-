<?php
declare(strict_types=1);

/**
 * Generátor čiarového kódu Code 128 (znaková sada B) ako SVG.
 * Bez externých knižníc a bez GD – výstup je vektorový, teda ostrý pri tlači
 * a čitateľný aj lacnejšími čítačkami.
 */
final class Barcode
{
    /** Šírky čiar/medzier pre hodnoty 0–106 (106 = STOP) */
    private const PATTERNS = [
        '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
        '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
        '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
        '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
        '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
        '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
        '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
        '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
        '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
        '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
        '114131','311141','411131','211412','211214','211232','2331112',
    ];

    private const START_B = 104;
    private const STOP    = 106;

    /**
     * Vráti SVG s čiarovým kódom.
     *
     * @param string $text       kódovaný text (ASCII 32–126)
     * @param float  $heightMm   výška čiar v mm
     * @param float  $moduleMm   šírka najužšieho modulu v mm (0,33 mm = bežné minimum)
     * @param bool   $showText   vypísať text pod kódom
     */
    public static function code128Svg(string $text, float $heightMm = 12.0,
                                      float $moduleMm = 0.33, bool $showText = true): string
    {
        $text = preg_replace('/[^\x20-\x7E]/', '', $text) ?? '';
        if ($text === '') {
            return '';
        }
        /* nezmyselné rozmery (0, záporné, obrovské) – rozumné hranice, nie delenie nulou */
        $moduleMm = is_finite($moduleMm) ? max(0.1, min(2.0, $moduleMm)) : 0.33;
        $heightMm = is_finite($heightMm) ? max(2.0, min(100.0, $heightMm)) : 12.0;

        /* hodnoty znakov v sade B */
        $values = [];
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $values[] = ord($text[$i]) - 32;
        }

        /* kontrolný súčet */
        $sum = self::START_B;
        foreach ($values as $i => $v) {
            $sum += $v * ($i + 1);
        }
        $check = $sum % 103;

        $codes = array_merge([self::START_B], $values, [$check, self::STOP]);

        /* šírka v moduloch */
        $totalModules = 0;
        foreach ($codes as $c) {
            $totalModules += array_sum(str_split(self::PATTERNS[$c]));
        }
        $quiet = 10;                       // pokojová zóna po oboch stranách
        $widthModules = $totalModules + 2 * $quiet;

        $textH = $showText ? 3.6 : 0.0;
        $wMm = round($widthModules * $moduleMm, 3);
        $hMm = round($heightMm + $textH, 3);

        /* obdĺžniky čiar */
        $rects = '';
        $x = $quiet;
        foreach ($codes as $c) {
            $bar = true;
            foreach (str_split(self::PATTERNS[$c]) as $w) {
                $w = (int)$w;
                if ($bar) {
                    $rects .= '<rect x="' . $x . '" y="0" width="' . $w . '" height="'
                        . round($heightMm / $moduleMm, 3) . '"/>';
                }
                $x += $w;
                $bar = !$bar;
            }
        }

        $label = '';
        if ($showText) {
            $label = '<text x="' . round($widthModules / 2, 2) . '" y="'
                . round(($heightMm + 3.0) / $moduleMm, 2) . '" text-anchor="middle" '
                . 'font-family="monospace" font-size="' . round(2.9 / $moduleMm, 2) . '" '
                . 'letter-spacing="' . round(0.35 / $moduleMm, 2) . '" fill="#000">'
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</text>';
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $wMm . 'mm" height="' . $hMm . 'mm" '
            . 'viewBox="0 0 ' . $widthModules . ' ' . round($hMm / $moduleMm, 2) . '" '
            . 'shape-rendering="crispEdges" role="img" aria-label="' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '">'
            . '<g fill="#000">' . $rects . '</g>' . $label . '</svg>';
    }

    /* =================================================================
       GENEROVANIE KÓDOV – EAN-13 a SSCC
       ================================================================= */

    /**
     * Kontrolná číslica podľa GS1 (modulo 10).
     *
     * Rovnaký výpočet platí pre EAN-13 aj pre SSCC, len sa líši dĺžka –
     * preto jedna metóda pre oboje. Váhy 3 a 1 sa striedajú sprava.
     */
    public static function gs1Check(string $digits): int
    {
        $sum = 0;
        $w   = 3;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $sum += (int)$digits[$i] * $w;
            $w = $w === 3 ? 1 : 3;
        }
        return (10 - ($sum % 10)) % 10;
    }

    /** Overí EAN-8, EAN-13, GTIN-14 alebo SSCC podľa kontrolnej číslice. */
    public static function gs1Valid(string $code): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (!in_array(strlen($code), [8, 13, 14, 18], true)) {
            return false;
        }
        $body  = substr($code, 0, -1);
        $check = (int)substr($code, -1);
        return self::gs1Check($body) === $check;
    }

    /**
     * Vygeneruje nový EAN-13 pre firmu.
     *
     * Skladá sa z prefixu GS1 firmy, poradového čísla a kontrolnej
     * číslice. Keď firma prefix nemá, použije sa 20 – rozsah vyhradený
     * pre vnútropodnikové kódy, ktoré sa nikdy nedostanú do obehu mimo
     * skladu a nemôžu sa teda zraziť s cudzím tovarom.
     *
     * Počítadlo sa zvyšuje priamo v databáze (UPDATE … + 1), takže
     * dvaja ľudia naraz nedostanú ten istý kód.
     */
    public static function nextEan13(?int $companyId = null): string
    {
        $companyId ??= Auth::companyId();
        DB::q('UPDATE companies SET ean_counter = ean_counter + 1 WHERE id = :c', ['c' => $companyId]);
        $row = DB::one('SELECT gs1_prefix, ean_counter FROM companies WHERE id = :c', ['c' => $companyId]);

        $prefix = preg_replace('/\D/', '', (string)($row['gs1_prefix'] ?? '')) ?: '20';
        $prefix = substr($prefix, 0, 11);
        $serial = (int)($row['ean_counter'] ?? 1);

        $body = $prefix . str_pad((string)$serial, 12 - strlen($prefix), '0', STR_PAD_LEFT);
        $body = substr($body, 0, 12);
        return $body . self::gs1Check($body);
    }

    /**
     * Vygeneruje nový SSCC – 18-miestny kód paletovej jednotky.
     *
     * Tvar: rozšírenie (1) + prefix firmy + poradové číslo + kontrolná
     * číslica. Rozšírenie 3 je bežná voľba pre paletu.
     */
    public static function nextSscc(?int $companyId = null, int $extension = 3): string
    {
        $companyId ??= Auth::companyId();
        DB::q('UPDATE companies SET sscc_counter = sscc_counter + 1 WHERE id = :c', ['c' => $companyId]);
        $row = DB::one('SELECT gs1_prefix, sscc_counter FROM companies WHERE id = :c', ['c' => $companyId]);

        $prefix = preg_replace('/\D/', '', (string)($row['gs1_prefix'] ?? '')) ?: '0000000';
        $prefix = substr($prefix, 0, 12);
        $serial = (int)($row['sscc_counter'] ?? 1);

        $body = ((string)max(0, min(9, $extension)))
              . $prefix
              . str_pad((string)$serial, 17 - 1 - strlen($prefix), '0', STR_PAD_LEFT);
        $body = substr($body, 0, 17);
        return $body . self::gs1Check($body);
    }

    /**
     * Zápis SSCC do podoby, v akej sa tlačí na paletovú etiketu:
     * aplikačný identifikátor (00) a kód po štvoriciach.
     */
    public static function ssccHuman(string $sscc): string
    {
        $sscc = preg_replace('/\D/', '', $sscc) ?? '';
        return '(00) ' . trim(chunk_split($sscc, 4, ' '));
    }
}
