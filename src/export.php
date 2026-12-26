<?php
declare(strict_types=1);

/**
 * Export údajov do Excelu.
 *
 * Hlavný tvar je .xlsx – zošit, ktorý sa otvorí dvojklikom, má tučnú
 * hlavičku, zapnutý filter, zamrznutý prvý riadok a čísla aj dátumy ako
 * skutočné čísla a dátumy. S CSV sa v Exceli vždy niečo pokazilo:
 * oddeľovač, diakritika alebo čísla, z ktorých sa stal text.
 *
 * Zošit sa skladá priamo tu. Projekt sa nasadzuje rozbalením archívu a
 * nemá Composer, takže knižnica ako PhpSpreadsheet neprichádza do úvahy;
 * .xlsx je ale len ZIP s niekoľkými XML súbormi a toľko PHP vie samo.
 *
 * CSV zostáva pre strojové odovzdanie (podklad pre prepravcu) – tam ho
 * druhá strana očakáva.
 */
final class Export
{
    /**
     * Odošle zošit .xlsx do prehliadača a ukončí skript.
     *
     * @param string             $filename názov bez prípony
     * @param array<int,string>  $header   hlavičky stĺpcov
     * @param iterable           $rows     riadky (polia hodnôt v poradí hlavičiek)
     */
    public static function xlsx(string $filename, array $header, iterable $rows): never
    {
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $filename) ?? 'export';
        $name .= '_' . date('Y-m-d_His') . '.xlsx';

        /* Zošit sa skladá v pamäti a posiela naraz: ZipArchive potrebuje
           súbor na disku a priebežné posielanie by sa s tým nepobilo. */
        $tmp = tempnam(sys_get_temp_dir(), 'wmsx');
        if ($tmp === false) {
            self::csvRaw($filename, $header, $rows);   // núdzový tvar
        }

        if (!class_exists('ZipArchive')) {
            /* Bez rozšírenia zip sa zošit zabaliť nedá – radšej CSV než
               chybová stránka uprostred exportu. */
            @unlink($tmp);
            self::csvRaw($filename, $header, $rows);
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            self::csvRaw($filename, $header, $rows);
        }

        /* Veľký export (desaťtisíce riadkov) sa skladá do dočasného súboru
           po riadkoch – v pamäti nie je celý hárok naraz. */
        @set_time_limit(300);
        $sheetFile = self::sheetFile($header, $rows);

        $zip->addFromString('[Content_Types].xml', self::XML_TYPES);
        $zip->addFromString('_rels/.rels', self::XML_RELS);
        $zip->addFromString('xl/workbook.xml', self::XML_BOOK);
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::XML_BOOK_RELS);
        $zip->addFromString('xl/styles.xml', self::XML_STYLES);
        $zip->addFile($sheetFile, 'xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($sheetFile);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string)filesize($tmp));
        header('Pragma: no-cache');
        header('Expires: 0');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /**
     * Starší názov. Obrazovky ho volali, keď bol export ešte CSV; teraz
     * dostanú zošit. Ponechaný, aby sa nemuselo prepisovať volanie na
     * každej obrazovke naraz.
     */
    public static function csv(string $filename, array $header, iterable $rows): never
    {
        self::xlsx($filename, $header, $rows);
    }

    /**
     * Skutočné CSV – pre odovzdanie inému systému (prepravca).
     *
     * Stredník a UTF-8 BOM, aby sa otvorilo aj v slovenskom Exceli bez
     * sprievodcu, čísla s desatinnou čiarkou.
     */
    public static function csvRaw(string $filename, array $header, iterable $rows): never
    {
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $filename) ?? 'export';
        $name .= '_' . date('Y-m-d_His') . '.csv';

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");                 // BOM pre Excel
        fputcsv($out, $header, ';', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($out, array_map([self::class, 'cell'], $r), ';', '"', '\\');
        }
        fclose($out);
        exit;
    }

    /* ================= stavba zošita ================= */

    private const XML_TYPES = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    private const XML_RELS = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    private const XML_BOOK = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Export" sheetId="1" r:id="rId1"/></sheets></workbook>';

    private const XML_BOOK_RELS = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    /* Štýly: 0 bežný, 1 hlavička, 2 dátum, 3 dátum s časom, 4 číslo. */
    private const XML_STYLES = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="3">'
        . '<numFmt numFmtId="164" formatCode="dd\.mm\.yyyy"/>'
        . '<numFmt numFmtId="165" formatCode="dd\.mm\.yyyy\ hh:mm"/>'
        . '<numFmt numFmtId="166" formatCode="#,##0.00"/>'
        . '</numFmts>'
        . '<fonts count="2">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF0097DC"/>'
        . '<bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2"><border/>'
        . '<border><left style="thin"><color rgb="FFB7C2CB"/></left>'
        . '<right style="thin"><color rgb="FFB7C2CB"/></right>'
        . '<top style="thin"><color rgb="FFB7C2CB"/></top>'
        . '<bottom style="thin"><color rgb="FFB7C2CB"/></bottom></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="5">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1">'
        . '<alignment vertical="center"/></xf>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="166" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    /** Zostaví XML hárka aj so šírkami stĺpcov, filtrom a zamrznutou hlavičkou. */
    /**
     * Hárok do dočasného súboru. Riadky idú najprv do jedného súboru,
     * šírky stĺpcov sa počítajú popri tom a hlavička so šírkami sa
     * predradí až na konci – obsah sa pritom kopíruje prúdom, nie v pamäti.
     */
    private static function sheetFile(array $header, iterable $rows): string
    {
        $cols  = count($header);
        $width = array_map(static fn($h) => min(46, max(9, mb_strlen((string)$h) + 3)), $header);
        $bodyF = (string)tempnam(sys_get_temp_dir(), 'wmsb');
        $out   = fopen($bodyF, 'wb');
        $buf = '<row r="1" ht="18" customHeight="1">';
        foreach (array_values($header) as $i => $h) {
            $buf .= '<c r="' . self::colRef($i) . '1" s="1" t="inlineStr"><is><t>' . self::x((string)$h) . '</t></is></c>';
        }
        $buf .= '</row>';
        $r = 1;
        foreach ($rows as $row) {
            $r++;
            $buf .= '<row r="' . $r . '">';
            $i = 0;
            foreach ($row as $v) {
                $buf .= self::cellXml(self::colRef($i) . $r, $v);
                $len = mb_strlen(self::cell($v));
                if (isset($width[$i]) && $len + 2 > $width[$i]) {
                    $width[$i] = min(46, $len + 2);
                }
                $i++;
            }
            $buf .= '</row>';
            if (strlen($buf) > 262144) {
                fwrite($out, $buf);
                $buf = '';
            }
        }
        fwrite($out, $buf);
        fclose($out);
        $last = self::colRef(max(0, $cols - 1)) . max(1, $r);
        $colsXml = '<cols>';
        foreach ($width as $i => $w) {
            $colsXml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $sheetF = (string)tempnam(sys_get_temp_dir(), 'wmss');
        $o = fopen($sheetF, 'wb');
        fwrite($o, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0" tabSelected="1">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>' . $colsXml . '<sheetData>');
        $in = fopen($bodyF, 'rb');
        stream_copy_to_stream($in, $o);
        fclose($in);
        @unlink($bodyF);
        fwrite($o, '</sheetData><autoFilter ref="A1:' . $last . '"/></worksheet>');
        fclose($o);
        return $sheetF;
    }

    /** Jedna bunka: číslo číslom, dátum dátumom, zvyšok textom. */
    private static function cellXml(string $ref, mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        if (is_bool($v)) {
            return '<c r="' . $ref . '" t="inlineStr"><is><t>'
                 . ($v ? 'áno' : 'nie') . '</t></is></c>';
        }
        if (is_int($v)) {
            return '<c r="' . $ref . '"><v>' . $v . '</v></c>';
        }
        if (is_float($v)) {
            return '<c r="' . $ref . '" s="4"><v>' . self::num($v) . '</v></c>';
        }

        $s = trim((string)$v);
        /* Číslo z databázy príde ako reťazec – do Excelu patrí ako číslo,
           inak sa s ním nedá počítať ani triediť. Dlhé čísla však zostávajú
           textom: EAN, SSCC či IČO nie sú počty a Excel by z nich spravil
           8,586E+12 a zo začiatočnej nuly nič. */
        if (preg_match('/^-?\d+$/', $s) && strlen($s) <= 9 && $s[0] !== '0') {
            return '<c r="' . $ref . '"><v>' . $s . '</v></c>';
        }
        if (preg_match('/^-?\d+\.\d+$/', $s)) {
            return '<c r="' . $ref . '" s="4"><v>' . $s . '</v></c>';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
            return '<c r="' . $ref . '" s="2"><v>'
                 . self::serial((int)$m[1], (int)$m[2], (int)$m[3]) . '</v></c>';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $s, $m)) {
            $d = self::serial((int)$m[1], (int)$m[2], (int)$m[3]);
            $t = ((int)$m[4] * 3600 + (int)$m[5] * 60 + (int)$m[6]) / 86400;
            return '<c r="' . $ref . '" s="3"><v>' . self::num($d + $t) . '</v></c>';
        }
        return '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
             . self::x((string)$v) . '</t></is></c>';
    }

    /**
     * Poradové číslo dňa podľa Excelu.
     *
     * 25569 je 1. január 1970 v jeho počítaní; od neho sa ide po dňoch.
     * Počíta sa z časovej značky, nie cez kalendárne funkcie PHP – tie
     * patria do rozšírenia, ktoré na hostingu byť nemusí.
     */
    private static function serial(int $y, int $m, int $d): int
    {
        return (int)floor(gmmktime(0, 0, 0, $m, $d, $y) / 86400) + 25569;
    }

    private static function num(float $f): string
    {
        return rtrim(rtrim(number_format($f, 10, '.', ''), '0'), '.') ?: '0';
    }

    /** Text do XML; riadiace znaky Excel neprijme a súbor by nahlásil ako poškodený. */
    private static function x(string $s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? $s;
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** 0 → A, 25 → Z, 26 → AA */
    private static function colRef(int $i): string
    {
        $s = '';
        $i++;
        while ($i > 0) {
            $r = ($i - 1) % 26;
            $s = chr(65 + $r) . $s;
            $i = intdiv($i - 1, 26);
        }
        return $s;
    }

    /** Prevod hodnoty do podoby, ktorej Excel rozumie */
    private static function cell(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'áno' : 'nie';
        }
        if (is_float($v) || is_int($v)) {
            return str_replace('.', ',', (string)$v);
        }
        $s = (string)$v;
        /* číselné reťazce z databázy tiež s čiarkou */
        if (preg_match('/^-?\d+\.\d+$/', $s)) {
            return str_replace('.', ',', $s);
        }
        /* dátum a čas do slovenského tvaru */
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return fmt_date($s);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $s)) {
            return fmt_datetime($s);
        }
        return $s;
    }

    /**
     * Vykreslí tlačidlo exportu, ktoré zachová aktuálne filtre.
     * Do URL len pridá parameter export=csv.
     */
    /**
     * Adresa exportu aj s práve nastaveným filtrom.
     *
     * Používa ju pás kariet (tlačidlo MS Office), aby sa vyexportovalo
     * presne to, čo má používateľ pred sebou, a nie celá tabuľka.
     */
    public static function url(string $page, array $params = []): string
    {
        $params['export'] = 'xlsx';
        return url($page, $params);
    }

    public static function button(string $page, array $params = [], string $label = 'Export do Excelu'): string
    {
        return '<a class="btn btn-outline-success" href="' . h(self::url($page, $params)) . '">'
             . '<i class="fa-solid fa-file-excel"></i> ' . h($label) . '</a>';
    }
}
