<?php
declare(strict_types=1);

/**
 * ETIKETY PRE TERMOTLAČIARNE (ZPL)
 *
 * Etikety sa doteraz tlačili z prehliadača na kancelársku tlačiareň.
 * V sklade sa ale tlačí na termotlačiareň (Zebra a pod.) priamo pri
 * páse a tá rozumie ZPL – textovému jazyku, v ktorom je napísané, kam
 * čo nakresliť. Tlač cez prehliadač tam nefunguje použiteľne: dialóg
 * mení rozmery, čiarový kód sa preškáluje a snímač ho neprečíta.
 *
 * ZPL je obyčajný text. Súbor sa dá poslať na tlačiareň priamo
 * (`lpr -P zebra etikety.zpl`), nakopírovať na jej sieťový port 9100
 * alebo otvoriť v nástroji výrobcu.
 *
 * Rozmery sa zadávajú v milimetroch a prepočítavajú podľa rozlíšenia
 * tlačiarne – 203 dpi je 8 bodov na milimeter, 300 dpi je 12. Keď sa
 * rozlíšenie nastaví zle, etiketa vyjde v polovičnej veľkosti; preto
 * je to voľba na obrazovke a nie konštanta v kóde.
 */
final class Zpl
{
    /** Bodov na milimeter podľa rozlíšenia tlačiarne. */
    public static function dotsPerMm(int $dpi): float
    {
        return match ($dpi) {
            300 => 11.811,   // 300 dpi
            600 => 23.622,
            default => 7.874, // 203 dpi
        };
    }

    public static function dpiOptions(): array
    {
        return [203 => '203 dpi (bežná)', 300 => '300 dpi (vyššie rozlíšenie)', 600 => '600 dpi'];
    }

    /**
     * Text do dátového poľa ZPL.
     *
     * `^` a `~` sú v ZPL riadiace znaky – keby sa dostali do textu,
     * tlačiareň by zbytok etikety považovala za príkazy a vytlačila
     * nezmysel alebo nič.
     */
    public static function esc(string $s): string
    {
        $s = str_replace(['^', '~', "\r", "\n", "\t"], [' ', ' ', ' ', ' ', ' '], $s);
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /**
     * Dáta do čiarového kódu.
     *
     * Na rozdiel od textu sa riadiace znaky nenahrádzajú medzerou, ale
     * zahodia – medzera v čiarovom kóde je platný znak a snímač by
     * potom prečítal iný kód, než je na etikete napísaný.
     */
    public static function escBar(string $s): string
    {
        return trim(preg_replace('/[\^~\r\n\t]/', '', $s) ?? $s);
    }

    /**
     * Veľkosť písma, pri ktorej sa text ešte zmestí do danej šírky.
     *
     * ZPL text nezalamuje ani neskracuje – čo sa nezmestí, to jednoducho
     * pretečie mimo etikety a vytlačí sa polovica kódu lokácie. Preto sa
     * výška písma zhora obmedzí podľa dĺžky textu: škálovateľné písmo 0
     * má znak široký približne 0,55 výšky.
     *
     * @param float $availMm koľko milimetrov je na text k dispozícii
     * @param float $maxMm   želaná výška písma v milimetroch
     * @return int výška v bodoch
     */
    public static function fitFont(string $text, float $availMm, float $maxMm, float $k): int
    {
        $len = max(1, mb_strlen(self::esc($text)));
        $byWidth = $availMm / (0.55 * $len);
        return max(8, (int)round(min($maxMm, $byWidth) * $k));
    }

    /** Skráti text, aby sa na etiketu zmestil (ZPL sám nezalamuje). */
    public static function fit(string $s, int $chars): string
    {
        $s = self::esc($s);
        return mb_strlen($s) > $chars ? mb_substr($s, 0, max(1, $chars - 1)) . '…' : $s;
    }

    /**
     * Jedna etiketa tovaru.
     *
     * @param array $p    code, name, ean, unit_code, sale_price
     * @param array $opt  w, h (mm), dpi, copies, price (bool)
     */
    public static function productLabel(array $p, array $opt = []): string
    {
        $dpi    = (int)($opt['dpi'] ?? 203);
        $wMm    = (float)($opt['w'] ?? 50);
        $hMm    = (float)($opt['h'] ?? 30);
        $copies = max(1, (int)($opt['copies'] ?? 1));
        $k      = self::dotsPerMm($dpi);

        $w = (int)round($wMm * $k);
        $h = (int)round($hMm * $k);
        $pad = (int)round(2 * $k);

        /* Výška písma a čiarového kódu sa počíta z výšky etikety, aby
           to isté zadanie vyšlo rovnako na 50×30 aj na 100×50 mm. */
        $barH   = (int)round(($hMm * 0.34) * $k);
        $availMm = $wMm - 4;

        $codeRaw = (string)($p['code'] ?? '');
        $code  = self::esc($codeRaw);
        $name  = self::fit((string)($p['name'] ?? ''), (int)($wMm / 1.4));
        $fCode  = self::fitFont($code, $availMm, 3.4, $k);
        $fName  = self::fitFont($name, $availMm, 2.6, $k);
        $fSmall = (int)round(2.2 * $k);
        $ean   = preg_replace('/\D/', '', (string)($p['ean'] ?? '')) ?? '';
        $unit  = self::esc((string)($p['unit_code'] ?? ''));
        $price = (float)($p['sale_price'] ?? 0);

        $y = $pad;
        $out  = "^XA\n^CI28\n^PW{$w}\n^LL{$h}\n^LH0,0\n^MD0\n";
        $out .= "^FO{$pad},{$y}^A0N,{$fCode},{$fCode}^FD{$code}^FS\n";
        $y += $fCode + (int)round(0.8 * $k);
        $out .= "^FO{$pad},{$y}^A0N,{$fName},{$fName}^FD{$name}^FS\n";
        $y += $fName + (int)round(1.2 * $k);

        /* EAN-13 sa tlačí ako EAN, inak kód karty ako Code 128. EAN
           snímače čítajú spoľahlivejšie a obchod ho vyžaduje. */
        if (strlen($ean) === 13 && Barcode::gs1Valid($ean)) {
            $out .= "^FO{$pad},{$y}^BY2^BEN,{$barH},Y,N^FD" . substr($ean, 0, 12) . "^FS\n";
        } else {
            $bar = $ean !== '' ? $ean : $codeRaw;
            $out .= "^FO{$pad},{$y}^BY2,2.5^BCN,{$barH},Y,N,N^FD" . self::escBar($bar) . "^FS\n";
        }

        if (!empty($opt['price']) && $price > 0) {
            $py = $h - $pad - $fSmall;
            $txt = fmt_money($price) . ' EUR' . ($unit !== '' ? ' / ' . $unit : '');
            $xr  = (int)round($wMm * 0.5 * $k);
            $out .= "^FO{$xr},{$py}^A0N,{$fSmall},{$fSmall}^FD" . self::esc($txt) . "^FS\n";
        }

        $out .= "^PQ{$copies}\n^XZ\n";
        return $out;
    }

    /**
     * Etiketa lokácie – veľký kód, aby sa dal prečítať z uličky,
     * a čiarový kód na snímanie.
     */
    public static function locationLabel(array $l, array $opt = []): string
    {
        $dpi = (int)($opt['dpi'] ?? 203);
        $wMm = (float)($opt['w'] ?? 70);
        $hMm = (float)($opt['h'] ?? 40);
        $k   = self::dotsPerMm($dpi);

        $w = (int)round($wMm * $k);
        $h = (int)round($hMm * $k);
        $pad = (int)round(3 * $k);

        $code = self::esc((string)($l['code'] ?? ''));
        $zone = self::esc((string)($l['zone'] ?? ''));
        $wh   = self::esc((string)($l['warehouse_code'] ?? ''));

        /* Kód lokácie má byť čitateľný z uličky, ale nesmie pretiecť
           mimo etikety – preto sa výška písma obmedzí aj podľa dĺžky. */
        $fBig  = self::fitFont($code, $wMm - 6, $hMm * 0.3, $k);
        $fSm   = (int)round(2.4 * $k);
        $barH  = (int)round(($hMm * 0.3) * $k);

        $out  = "^XA\n^CI28\n^PW{$w}\n^LL{$h}\n^LH0,0\n";
        $out .= "^FO{$pad},{$pad}^A0N,{$fBig},{$fBig}^FD{$code}^FS\n";
        $yBar = $pad + $fBig + (int)round(1.5 * $k);
        $out .= "^FO{$pad},{$yBar}^BY2,2.5^BCN,{$barH},Y,N,N^FD" . self::escBar($code) . "^FS\n";

        $info = trim($wh . ($zone !== '' ? ' · zóna ' . $zone : ''));
        if ($info !== '') {
            $yi = $h - $pad - $fSm;
            $out .= "^FO{$pad},{$yi}^A0N,{$fSm},{$fSm}^FD" . self::esc($info) . "^FS\n";
        }
        $out .= "^PQ" . max(1, (int)($opt['copies'] ?? 1)) . "\n^XZ\n";
        return $out;
    }

    /**
     * Paletová etiketa so SSCC v GS1-128.
     *
     * SSCC musí byť v kóde s aplikačným identifikátorom (00), inak ho
     * prepravca ani odberateľ neprečíta ako SSCC. V ZPL sa to píše ako
     * `>;>800...` – prvá časť prepne na číselnú sadu.
     */
    public static function palletLabel(array $p, array $opt = []): string
    {
        $dpi = (int)($opt['dpi'] ?? 203);
        $wMm = (float)($opt['w'] ?? 100);
        $hMm = (float)($opt['h'] ?? 150);
        $k   = self::dotsPerMm($dpi);

        $w = (int)round($wMm * $k);
        $h = (int)round($hMm * $k);
        $pad = (int)round(5 * $k);

        $sscc = preg_replace('/\D/', '', (string)($p['sscc'] ?? '')) ?? '';
        $lines = [
            'Odosielateľ' => (string)($p['sender'] ?? ''),
            'Príjemca'    => (string)($p['receiver'] ?? ''),
            'Doklad'      => (string)($p['doc_number'] ?? ''),
            'Položiek'    => (string)($p['item_count'] ?? ''),
            'Hmotnosť'    => (string)($p['weight'] ?? ''),
        ];

        $fLbl = (int)round(2.6 * $k);
        $fVal = (int)round(3.6 * $k);
        $out  = "^XA\n^CI28\n^PW{$w}\n^LL{$h}\n^LH0,0\n";

        $y = $pad;
        foreach ($lines as $lbl => $val) {
            if (trim($val) === '') {
                continue;
            }
            $out .= "^FO{$pad},{$y}^A0N,{$fLbl},{$fLbl}^FD" . self::esc($lbl) . ":^FS\n";
            $y += $fLbl + (int)round(0.5 * $k);
            $out .= "^FO{$pad},{$y}^A0N,{$fVal},{$fVal}^FD"
                  . self::fit($val, (int)($wMm / 2.2)) . "^FS\n";
            $y += $fVal + (int)round(2 * $k);
        }

        if (strlen($sscc) === 18) {
            /* Čiarový kód SSCC je na palete to hlavné – dostane dolnú
               tretinu etikety a plnú šírku. */
            $barH = (int)round(($hMm * 0.18) * $k);
            $yBar = $h - $pad - $barH - (int)round(8 * $k);
            $out .= "^FO{$pad},{$yBar}^BY3,2.5^BCN,{$barH},N,N,N^FD>;>800{$sscc}^FS\n";
            $yTxt = $yBar + $barH + (int)round(1.5 * $k);
            $out .= "^FO{$pad},{$yTxt}^A0N," . (int)round(3.2 * $k) . ','
                  . (int)round(3.2 * $k) . '^FD' . self::esc(Barcode::ssccHuman($sscc)) . "^FS\n";
        }

        $out .= "^PQ" . max(1, (int)($opt['copies'] ?? 1)) . "\n^XZ\n";
        return $out;
    }

    /**
     * Pošle ZPL na stiahnutie.
     *
     * Posiela sa ako obyčajný text so koncovkou .zpl – tlačiarenský
     * nástroj aj `lpr` si s tým poradia. Diakritika je v UTF-8, čo
     * tlačiarni oznamuje príkaz ^CI28 na začiatku každej etikety.
     */
    public static function download(string $zpl, string $name): void
    {
        $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) ?? 'etikety';
        if (!str_ends_with($name, '.zpl')) {
            $name .= '.zpl';
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/octet-stream; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($zpl));
        header('X-Content-Type-Options: nosniff');
        echo $zpl;
        exit;
    }
}
