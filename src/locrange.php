<?php
declare(strict_types=1);

/**
 * Generátor rozsahov skladových lokácií.
 *
 * Z dvojice kódov vytvorí všetky kombinácie medzi nimi:
 *     A1.01.01  –  A2.05.05   →  A1.01.01, A1.01.02 … A2.05.05  (50 lokácií)
 *     A-01-01   –  A-03-04    →  12 lokácií
 *     REG01     –  REG10      →  10 lokácií
 *
 * Kódy musia mať rovnaký počet segmentov a rovnaké oddeľovače.
 * Segment môže byť:
 *   - číselný        01 → 05      (zachová sa doplnenie núl)
 *   - písmenový      A  → D
 *   - kombinovaný    A1 → C3      (písmená × čísla)
 */
final class LocationRange
{
    public const MAX = 2000;

    /**
     * @return array{codes: array<int,string>, segments: array<int,array{label:string,count:int}>}
     * @throws RuntimeException pri nezlučiteľných kódoch
     */
    public static function expand(string $from, string $to): array
    {
        $from = strtoupper(trim($from));
        $to   = strtoupper(trim($to));
        if ($from === '' || $to === '') {
            throw new RuntimeException('Zadajte začiatočný aj koncový kód lokácie.');
        }

        [$fParts, $fSeps] = self::tokenize($from);
        [$tParts, $tSeps] = self::tokenize($to);

        if (count($fParts) !== count($tParts)) {
            throw new RuntimeException(
                'Kódy musia mať rovnaký počet častí. „' . $from . '" má ' . count($fParts)
                . ', „' . $to . '" má ' . count($tParts) . '.'
            );
        }
        if ($fSeps !== $tSeps) {
            throw new RuntimeException('Kódy musia používať rovnaké oddeľovače (napr. obidva bodky alebo obidva pomlčky).');
        }

        $lists = [];
        $info  = [];
        foreach ($fParts as $i => $fp) {
            $values = self::expandSegment($fp, $tParts[$i], $i + 1);
            $lists[] = $values;
            $info[]  = ['label' => $fp . ' → ' . $tParts[$i], 'count' => count($values)];
        }

        $total = 1;
        foreach ($lists as $l) {
            $total *= count($l);
            if ($total > self::MAX) {
                throw new RuntimeException(
                    'Rozsah by vytvoril viac než ' . self::MAX . ' lokácií. Zúžte ho a spustite generovanie po častiach.'
                );
            }
        }

        /* kartézsky súčin segmentov spojený pôvodnými oddeľovačmi */
        $codes = [''];
        foreach ($lists as $i => $values) {
            $next = [];
            $sep  = $i === 0 ? '' : $fSeps[$i - 1];
            foreach ($codes as $prefix) {
                foreach ($values as $v) {
                    $next[] = $prefix . $sep . $v;
                }
            }
            $codes = $next;
        }

        return ['codes' => $codes, 'segments' => $info];
    }

    /**
     * Rozdelí kód na segmenty a oddeľovače.
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private static function tokenize(string $code): array
    {
        $parts = preg_split('/([^A-Z0-9]+)/', $code, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $segs  = [];
        $seps  = [];
        foreach ($parts as $i => $p) {
            if ($p === '') {
                continue;
            }
            if ($i % 2 === 0) {
                $segs[] = $p;
            } else {
                $seps[] = $p;
            }
        }
        if (!$segs) {
            throw new RuntimeException('Kód „' . $code . '" neobsahuje žiadne znaky.');
        }
        return [$segs, $seps];
    }

    /** @return array<int,string> */
    private static function expandSegment(string $from, string $to, int $pos): array
    {
        /* obidva čisto číselné: 01 → 05 */
        if (ctype_digit($from) && ctype_digit($to)) {
            return self::numRange($from, $to, $pos);
        }

        /* obidva čisto písmenové: A → D */
        if (ctype_alpha($from) && ctype_alpha($to) && strlen($from) === 1 && strlen($to) === 1) {
            return self::alphaRange($from, $to, $pos);
        }

        /* kombinácia písmen a čísel: A1 → C3 */
        if (preg_match('/^([A-Z]+)(\d+)$/', $from, $mf) && preg_match('/^([A-Z]+)(\d+)$/', $to, $mt)) {
            if (strlen($mf[1]) !== 1 || strlen($mt[1]) !== 1) {
                if ($mf[1] !== $mt[1]) {
                    throw new RuntimeException('Časť č. ' . $pos . ': písmenovú predponu „' . $mf[1]
                        . '" a „' . $mt[1] . '" nevieme prejsť. Použite jednopísmenovú predponu.');
                }
                $nums = self::numRange($mf[2], $mt[2], $pos);
                return array_map(static fn($n) => $mf[1] . $n, $nums);
            }
            $letters = self::alphaRange($mf[1], $mt[1], $pos);
            $nums    = self::numRange($mf[2], $mt[2], $pos);
            $out = [];
            foreach ($letters as $l) {
                foreach ($nums as $n) {
                    $out[] = $l . $n;
                }
            }
            return $out;
        }

        /* pevná, nemenná časť */
        if ($from === $to) {
            return [$from];
        }

        throw new RuntimeException('Časť č. ' . $pos . ' („' . $from . '" → „' . $to
            . '") nevieme spracovať. Použite čísla (01→05), písmeno (A→D) alebo kombináciu (A1→C3).');
    }

    /** @return array<int,string> */
    private static function numRange(string $from, string $to, int $pos): array
    {
        $a = (int)$from;
        $b = (int)$to;
        if ($b < $a) {
            throw new RuntimeException('Časť č. ' . $pos . ': koncová hodnota „' . $to
                . '" je menšia ako začiatočná „' . $from . '".');
        }
        $pad = max(strlen($from), strlen($to));
        $out = [];
        for ($i = $a; $i <= $b; $i++) {
            $out[] = str_pad((string)$i, $pad, '0', STR_PAD_LEFT);
        }
        return $out;
    }

    /** @return array<int,string> */
    private static function alphaRange(string $from, string $to, int $pos): array
    {
        $a = ord($from);
        $b = ord($to);
        if ($b < $a) {
            throw new RuntimeException('Časť č. ' . $pos . ': písmeno „' . $to
                . '" je pred písmenom „' . $from . '".');
        }
        $out = [];
        for ($i = $a; $i <= $b; $i++) {
            $out[] = chr($i);
        }
        return $out;
    }
}
