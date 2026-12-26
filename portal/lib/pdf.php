<?php
declare(strict_types=1);

/**
 * Malý generátor PDF bez knižníc – na doklad o predaji licencie.
 *
 * Písma sú štandardné (Helvetica, Helvetica-Bold, Courier), text sa
 * kóduje do CP1250 a slovenské znaky (ľ, š, č, ť, ž, ý, á, í, é, ň, ô, ŕ,
 * ĺ, ď) sa mapujú na názvy znakov cez /Differences – PDF prehliadače ich
 * zobrazia bez vkladania písma. Súradnice sú v milimetroch od ľavého
 * horného rohu strany A4.
 */
final class MiniPdf
{
    private array $pages = [];
    private string $cur = '';
    private const W = 595.28;   // A4 v bodoch
    private const H = 841.89;
    private const K = 2.834645669;   // bodov na mm

    /** Šírky znakov Helvetica (1/1000 em) pre ASCII 32–126; ostatné ~ 556. */
    private const HELV = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,
        278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,
        667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,
        500,722,500,500,500,334,260,334,584];
    private const HELVB = [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,
        556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,
        944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,
        611,556,778,556,556,500,389,280,389,584];

    public function addPage(): void
    {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
        }
        $this->cur = "q\n";
    }

    private static function enc(string $s): string
    {
        $c = @iconv('UTF-8', 'CP1250//TRANSLIT', $s);
        if ($c === false) {
            $c = preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '';
        }
        return strtr($c, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }

    /** Šírka textu v mm. */
    public function width(string $s, float $size, string $font = 'F1'): float
    {
        if ($font === 'F3') {
            return mb_strlen($s) * 600 * $size / 1000 / self::K;
        }
        $tbl = $font === 'F2' ? self::HELVB : self::HELV;
        $w = 0;
        $c = @iconv('UTF-8', 'CP1250//TRANSLIT', $s) ?: $s;
        for ($i = 0, $n = strlen($c); $i < $n; $i++) {
            $o = ord($c[$i]);
            $w += ($o >= 32 && $o <= 126) ? $tbl[$o - 32] : 556;
        }
        return $w * $size / 1000 / self::K;
    }

    /**
     * Text. font: F1 = Helvetica, F2 = Helvetica-Bold, F3 = Courier.
     * align: L | R | C (x je ľavý okraj, pravý okraj, alebo stred).
     */
    public function text(float $x, float $y, string $s, float $size = 10, string $font = 'F1',
                         string $align = 'L', array $rgb = [0.09, 0.2, 0.31]): void
    {
        if ($align === 'R') {
            $x -= $this->width($s, $size, $font);
        } elseif ($align === 'C') {
            $x -= $this->width($s, $size, $font) / 2;
        }
        $this->cur .= sprintf("BT %.3F %.3F %.3F rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $rgb[0], $rgb[1], $rgb[2], $font, $size, $x * self::K, self::H - $y * self::K, self::enc($s));
    }

    /** Odstavec so zalamovaním; vráti y pod posledným riadkom. */
    public function para(float $x, float $y, float $w, string $s, float $size = 10, string $font = 'F1',
                         float $lead = 1.35, array $rgb = [0.09, 0.2, 0.31]): float
    {
        $lineH = $size * $lead / self::K;
        foreach (explode("\n", $s) as $par) {
            $line = '';
            foreach (preg_split('/ +/', $par) ?: [] as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $this->width($try, $size, $font) > $w) {
                    $this->text($x, $y, $line, $size, $font, 'L', $rgb);
                    $y += $lineH;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $this->text($x, $y, $line, $size, $font, 'L', $rgb);
            $y += $lineH;
        }
        return $y;
    }

    /** Dlhý reťazec bez medzier (licenčný kód) – zalomí po znakoch. */
    public function mono(float $x, float $y, float $w, string $s, float $size = 8): float
    {
        $per = max(10, (int)floor($w / (600 * $size / 1000 / self::K)));
        foreach (str_split($s, $per) as $chunk) {
            $this->text($x, $y, $chunk, $size, 'F3');
            $y += $size * 1.3 / self::K;
        }
        return $y;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.3, array $rgb = [0.8, 0.84, 0.88]): void
    {
        $this->cur .= sprintf("%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $rgb[0], $rgb[1], $rgb[2],
            $width * self::K, $x1 * self::K, self::H - $y1 * self::K, $x2 * self::K, self::H - $y2 * self::K);
    }

    public function rect(float $x, float $y, float $w, float $h, array $fill, ?array $stroke = null): void
    {
        $this->cur .= sprintf("%.3F %.3F %.3F rg ", $fill[0], $fill[1], $fill[2]);
        if ($stroke) {
            $this->cur .= sprintf("%.3F %.3F %.3F RG 0.6 w ", $stroke[0], $stroke[1], $stroke[2]);
        }
        $this->cur .= sprintf("%.2F %.2F %.2F %.2F re %s\n", $x * self::K, self::H - ($y + $h) * self::K,
            $w * self::K, $h * self::K, $stroke ? 'B' : 'f');
    }

    /** Výsledné PDF ako reťazec. */
    public function output(string $title = ''): string
    {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
            $this->cur = '';
        }
        $diff = '/Differences [140 /Sacute /Tcaron /Zcaron /Zacute 156 /sacute /tcaron /zcaron /zacute 161 /caron /breve /Lslash '
              . '165 /Aogonek 170 /Scedilla 175 /Zdotaccent 178 /ogonek /lslash 185 /aogonek /scedilla 188 /Lcaron /hungarumlaut '
              . '/lcaron /zdotaccent /Racute 195 /Abreve 197 /Lacute /Cacute 200 /Ccaron 202 /Eogonek 204 /Ecaron 207 /Dcaron '
              . '/Dcroat /Nacute /Ncaron 213 /Ohungarumlaut 216 /Rcaron /Uring 219 /Uhungarumlaut 222 /Tcommaaccent 224 /racute '
              . '227 /abreve 229 /lacute /cacute 232 /ccaron 234 /eogonek 236 /ecaron 239 /dcaron /dcroat /nacute /ncaron 245 '
              . '/ohungarumlaut 248 /rcaron /uring 251 /uhungarumlaut 254 /tcommaaccent /dotaccent 138 /Scaron 154 /scaron 142 '
              . '/Zcaron 158 /zcaron]';
        $obj = [];
        $obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $obj[3] = '<< /Type /Encoding /BaseEncoding /WinAnsiEncoding ' . $diff . ' >>';
        $obj[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding 3 0 R >>';
        $obj[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding 3 0 R >>';
        $obj[6] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding 3 0 R >>';
        $kids = [];
        $n = 7;
        foreach ($this->pages as $content) {
            $content .= "Q\n";
            $obj[$n] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream";
            $obj[$n + 1] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Contents %d 0 R '
                . '/Resources << /Font << /F1 4 0 R /F2 5 0 R /F3 6 0 R >> >> >>', self::W, self::H, $n);
            $kids[] = ($n + 1) . ' 0 R';
            $n += 2;
        }
        $obj[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $obj[$n] = '<< /Title (' . self::enc($title) . ') /Producer (WMS) /CreationDate (D:' . date('YmdHis') . ') >>';
        ksort($obj);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $off = [];
        foreach ($obj as $i => $o) {
            $off[$i] = strlen($out);
            $out .= $i . " 0 obj\n" . $o . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . ($n + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $n; $i++) {
            $out .= sprintf("%010d 00000 n \n", $off[$i] ?? 0);
        }
        $out .= "trailer\n<< /Size " . ($n + 1) . " /Root 1 0 R /Info " . $n . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $out;
    }
}
