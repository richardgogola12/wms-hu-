<?php
declare(strict_types=1);

/**
 * Čítač tabuľkových súborov bez externých knižníc.
 *  - .xlsx  natívne cez ZipArchive + XMLReader (pamäťovo úsporné, zvláda desiatky tisíc riadkov)
 *  - .csv   s automatickou detekciou oddeľovača a kódovania (UTF-8 / Windows-1250)
 *
 * Vracia pole riadkov, každý riadok je pole reťazcov indexované od 0.
 */
final class SpreadsheetReader
{
    /**
     * @return array{rows: array<int,array<int,string>>, sheets: array<int,string>, truncated: bool}
     */
    public static function read(string $path, string $ext, int $maxRows = 0, int $sheetIndex = 0): array
    {
        $ext = strtolower($ext);
        if ($ext === 'csv' || $ext === 'txt') {
            return self::readCsv($path, $maxRows);
        }
        if ($ext === 'xlsx' || $ext === 'xlsm') {
            return self::readXlsx($path, $maxRows, $sheetIndex);
        }
        throw new RuntimeException('Nepodporovaný formát súboru: .' . $ext
            . ' – použite .xlsx alebo .csv (v Exceli: Uložiť ako → Zošit programu Excel / CSV UTF-8).');
    }

    /* ================================================================
     * CSV
     * ================================================================ */
    private static function readCsv(string $path, int $maxRows): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Súbor sa nepodarilo načítať.');
        }
        // BOM
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        // kódovanie
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $conv = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1250');
            if ($conv !== false) {
                $raw = $conv;
            }
        }
        // oddeľovač podľa prvého riadka
        $firstLine = strtok($raw, "\n") ?: '';
        $counts = [';' => substr_count($firstLine, ';'),
                   ',' => substr_count($firstLine, ','),
                   "\t" => substr_count($firstLine, "\t")];
        arsort($counts);
        $delim = (string)array_key_first($counts);
        if ($counts[$delim] === 0) {
            $delim = ';';
        }

        $tmp = fopen('php://temp', 'r+');
        fwrite($tmp, $raw);
        rewind($tmp);

        $rows = [];
        $truncated = false;
        while (($r = fgetcsv($tmp, 0, $delim, '"', '\\')) !== false) {
            if ($r === [null] || (count($r) === 1 && trim((string)$r[0]) === '')) {
                continue;
            }
            $rows[] = array_map(static fn($v) => trim((string)$v), $r);
            if ($maxRows > 0 && count($rows) >= $maxRows) {
                $truncated = true;
                break;
            }
        }
        fclose($tmp);
        return ['rows' => $rows, 'sheets' => ['CSV'], 'truncated' => $truncated];
    }

    /* ================================================================
     * XLSX
     * ================================================================ */
    private static function readXlsx(string $path, int $maxRows, int $sheetIndex): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException(
                'Na čítanie .xlsx je potrebné PHP rozšírenie ZIP (ext-zip). '
                . 'Buď ho povoľte v php.ini, alebo súbor uložte ako CSV UTF-8.'
            );
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Súbor .xlsx sa nepodarilo otvoriť (poškodený archív?).');
        }

        try {
            $shared = self::xlsxSharedStrings($zip);
            $dateStyles = self::xlsxDateStyles($zip);
            [$sheetNames, $sheetPaths] = self::xlsxSheets($zip);

            if (!$sheetPaths) {
                throw new RuntimeException('Zošit neobsahuje žiadny hárok.');
            }
            $sheetIndex = max(0, min($sheetIndex, count($sheetPaths) - 1));
            $xml = $zip->getFromName($sheetPaths[$sheetIndex]);
            if ($xml === false) {
                throw new RuntimeException('Hárok sa nepodarilo načítať.');
            }
            $res = self::xlsxParseSheet($xml, $shared, $dateStyles, $maxRows);
            return ['rows' => $res[0], 'sheets' => $sheetNames, 'truncated' => $res[1]];
        } finally {
            $zip->close();
        }
    }

    /** @return array<int,string> */
    private static function xlsxSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $out = [];
        $r = new XMLReader();
        $r->XML($xml);
        $buf = '';
        $inSi = false;
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->name === 'si') {
                $inSi = true;
                $buf = '';
                if ($r->isEmptyElement) {
                    $out[] = '';
                    $inSi = false;
                }
            } elseif ($r->nodeType === XMLReader::ELEMENT && $r->name === 't' && $inSi) {
                if (!$r->isEmptyElement) {
                    $buf .= $r->readString();
                }
            } elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->name === 'si') {
                $out[] = $buf;
                $inSi = false;
            }
        }
        $r->close();
        return $out;
    }

    /** Indexy štýlov, ktoré predstavujú dátum. @return array<int,bool> */
    private static function xlsxDateStyles(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/styles.xml');
        if ($xml === false) {
            return [];
        }
        $customDate = [];
        $r = new XMLReader();
        $r->XML($xml);
        $inCellXfs = false;
        $idx = 0;
        $isDate = [];
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->name === 'numFmt') {
                $id = (int)$r->getAttribute('numFmtId');
                $code = (string)$r->getAttribute('formatCode');
                if (preg_match('/[dmy]/i', $code) && !preg_match('/^\[/', $code)) {
                    $customDate[$id] = true;
                }
            } elseif ($r->nodeType === XMLReader::ELEMENT && $r->name === 'cellXfs') {
                $inCellXfs = true;
            } elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->name === 'cellXfs') {
                $inCellXfs = false;
            } elseif ($inCellXfs && $r->nodeType === XMLReader::ELEMENT && $r->name === 'xf') {
                $n = (int)$r->getAttribute('numFmtId');
                $built = ($n >= 14 && $n <= 22) || ($n >= 45 && $n <= 47);
                $isDate[$idx] = $built || isset($customDate[$n]);
                $idx++;
            }
        }
        $r->close();
        return $isDate;
    }

    /** @return array{0:array<int,string>,1:array<int,string>} názvy a cesty hárkov */
    private static function xlsxSheets(ZipArchive $zip): array
    {
        $rels = [];
        $relXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($relXml !== false) {
            $r = new XMLReader();
            $r->XML($relXml);
            while ($r->read()) {
                if ($r->nodeType === XMLReader::ELEMENT && $r->name === 'Relationship') {
                    $rels[(string)$r->getAttribute('Id')] = (string)$r->getAttribute('Target');
                }
            }
            $r->close();
        }

        $names = [];
        $paths = [];
        $wbXml = $zip->getFromName('xl/workbook.xml');
        if ($wbXml !== false) {
            $r = new XMLReader();
            $r->XML($wbXml);
            while ($r->read()) {
                if ($r->nodeType === XMLReader::ELEMENT && $r->name === 'sheet') {
                    $names[] = (string)$r->getAttribute('name');
                    $rid = (string)$r->getAttribute('r:id');
                    $target = $rels[$rid] ?? '';
                    if ($target === '') {
                        $target = 'worksheets/sheet' . count($names) . '.xml';
                    }
                    $target = ltrim($target, '/');
                    $paths[] = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                }
            }
            $r->close();
        }
        return [$names, $paths];
    }

    /** @return array{0:array<int,array<int,string>>,1:bool} */
    private static function xlsxParseSheet(string $xml, array $shared, array $dateStyles, int $maxRows): array
    {
        $rows = [];
        $truncated = false;
        $r = new XMLReader();
        $r->XML($xml);

        while ($r->read()) {
            if ($r->nodeType !== XMLReader::ELEMENT || $r->name !== 'row') {
                continue;
            }
            $rowXml = $r->readOuterXml();
            $cells = [];
            $c = new XMLReader();
            $c->XML('<root xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $rowXml . '</root>');
            while ($c->read()) {
                if ($c->nodeType !== XMLReader::ELEMENT || $c->name !== 'c') {
                    continue;
                }
                $ref = (string)$c->getAttribute('r');
                $t   = (string)$c->getAttribute('t');
                $s   = $c->getAttribute('s');
                $col = self::colIndex($ref);

                $val = '';
                if (!$c->isEmptyElement) {
                    $cellXml = $c->readOuterXml();
                    if ($t === 'inlineStr') {
                        if (preg_match_all('~<(?:\w+:)?t[^>]*>(.*?)</(?:\w+:)?t>~s', $cellXml, $mm)) {
                            $val = implode('', array_map(
                                static fn($x) => html_entity_decode($x, ENT_QUOTES | ENT_XML1, 'UTF-8'), $mm[1]));
                        }
                    } elseif (preg_match('~<(?:\w+:)?v[^>]*>(.*?)</(?:\w+:)?v>~s', $cellXml, $m)) {
                        $raw = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                        if ($t === 's') {
                            $val = $shared[(int)$raw] ?? '';
                        } elseif ($t === 'b') {
                            $val = $raw === '1' ? '1' : '0';
                        } elseif ($t === 'e') {
                            $val = '';   // chybová bunka (#N/A a pod.)
                        } else {
                            $val = $raw;
                            // dátum podľa štýlu
                            if ($s !== null && is_numeric($raw) && !empty($dateStyles[(int)$s])) {
                                $val = self::excelDate((float)$raw);
                            }
                        }
                    }
                }
                $cells[$col] = trim((string)$val);
            }
            $c->close();

            if ($cells) {
                $max = max(array_keys($cells));
                $line = [];
                for ($i = 0; $i <= $max; $i++) {
                    $line[$i] = $cells[$i] ?? '';
                }
                // preskoč úplne prázdne riadky
                if (implode('', $line) !== '') {
                    $rows[] = $line;
                }
            }
            if ($maxRows > 0 && count($rows) >= $maxRows) {
                $truncated = true;
                break;
            }
        }
        $r->close();
        return [$rows, $truncated];
    }

    private static function colIndex(string $ref): int
    {
        $letters = preg_replace('/[^A-Za-z]/', '', $ref) ?? '';
        if ($letters === '') {
            return 0;
        }
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return max(0, $n - 1);
    }

    /** Excelové sériové číslo -> Y-m-d (systém 1900 s historickou chybou priestupného roku) */
    private static function excelDate(float $serial): string
    {
        if ($serial < 1) {
            return '';
        }
        $days = (int)floor($serial);
        if ($days > 59) {
            $days--;   // neexistujúci 29.2.1900
        }
        $ts = mktime(0, 0, 0, 1, 1, 1900) + ($days - 1) * 86400;
        return date('Y-m-d', $ts);
    }
}
