<?php
declare(strict_types=1);

/**
 * RIADENÉ ZAKLADANIE
 *
 * Kam uložiť prijatý tovar. Systém nerozhoduje za obsluhu – navrhne
 * poradie a obsluha môže vybrať iné miesto. Návrh bez možnosti ho
 * prebiť by v skutočnom sklade dlho nevydržal: paleta je rozbitá, cesta
 * je zatarasená, tovar ide hneď von.
 *
 * Poradie návrhov a prečo práve takto:
 *
 *   1. Preferovaná lokácia karty – ak ju niekto nastavil, je to
 *      rozhodnutie skladu a má prednosť pred čímkoľvek.
 *   2. Lokácia, kde ten tovar už leží – aby nebol na piatich miestach.
 *      Vychystávanie je potom kratšie a inventúra jednoduchšia.
 *   3. Prázdna lokácia v tej istej zóne – tovar zostane pri svojom
 *      sortimente.
 *   4. Čokoľvek, kam sa zmestí.
 *
 * Z návrhov vypadne všetko, kam sa množstvo nezmestí (`Capacity`), a
 * lokácie iného skladu.
 */
final class Putaway
{
    /**
     * Návrhy, kam tovar uložiť – najlepší prvý.
     *
     * @return array<int,array{location_id:int,code:string,reason:string,
     *                         quantity:float,free:?float}>
     */
    public static function suggest(int $companyId, int $warehouseId, int $productId,
                                    float $qty, int $limit = 5): array
    {
        $out  = [];
        $seen = [];

        $add = function (array $row, string $reason) use (&$out, &$seen, $productId, $qty): void {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                return;
            }
            /* Lokácia, kam sa to nezmestí, nie je návrh. Režim „upozorniť"
               návrh nezahodí – obsluha ho dostane s poznámkou. */
            $cap = Capacity::check($id, $productId, $qty);
            if (!$cap['ok'] && $cap['block']) {
                return;
            }
            $seen[$id] = true;
            $out[] = [
                'location_id' => $id,
                'code'        => (string)($row['code'] ?? ''),
                'reason'      => $reason . (!$cap['ok'] ? ' · pozor: ' . implode(' ', $cap['messages']) : ''),
                'quantity'    => (float)($row['on_hand'] ?? 0),
                'free'        => isset($row['capacity']) && (float)$row['capacity'] > 0
                                 ? max(0.0, (float)$row['capacity'] - (float)($row['on_hand'] ?? 0))
                                 : null,
            ];
        };

        /* 1. preferovaná lokácia karty */
        $pref = DB::one(
            'SELECT l.id, l.code, l.capacity, l.zone,
                    COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                               WHERE si.location_id = l.id),0) AS on_hand
               FROM products p
               JOIN locations l ON l.id = p.default_location_id
              WHERE p.id = :p AND l.warehouse_id = :w AND l.is_active = 1',
            ['p' => $productId, 'w' => $warehouseId]
        );
        if ($pref) {
            $add($pref, 'predvolená lokácia karty');
        }

        /* 2. kde tovar už leží */
        foreach (DB::all(
            'SELECT l.id, l.code, l.capacity, l.zone, si.quantity AS on_hand
               FROM stock_items si
               JOIN locations l ON l.id = si.location_id
              WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p
                AND si.quantity > 0 AND l.is_active = 1
              ORDER BY si.quantity DESC
              LIMIT 10',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId]
        ) as $r) {
            $add($r, 'tovar tu už je – zostane pokope');
        }

        /* 3. prázdna lokácia v zóne, kde tovar väčšinou býva */
        $zone = (string)DB::val(
            'SELECT l.zone FROM stock_items si
               JOIN locations l ON l.id = si.location_id
              WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p
                AND si.quantity > 0 AND l.zone IS NOT NULL AND l.zone <> \'\'
              GROUP BY l.zone ORDER BY SUM(si.quantity) DESC LIMIT 1',
            ['c' => $companyId, 'w' => $warehouseId, 'p' => $productId],
            ''
        );
        if ($zone === '' && $pref) {
            $zone = (string)($pref['zone'] ?? '');
        }
        if ($zone !== '') {
            foreach (self::freeLocations($warehouseId, $zone, 10) as $r) {
                $add($r, 'prázdne miesto v zóne ' . $zone);
            }
        }

        /* 4. čokoľvek voľné */
        foreach (self::freeLocations($warehouseId, '', 15) as $r) {
            $add($r, 'voľné miesto');
        }

        return array_slice($out, 0, max(1, $limit));
    }

    /** Najlepší jediný návrh – 0 keď nie je kam. */
    public static function best(int $companyId, int $warehouseId, int $productId, float $qty): int
    {
        $s = self::suggest($companyId, $warehouseId, $productId, $qty, 1);
        return $s ? (int)$s[0]['location_id'] : 0;
    }

    /**
     * Prázdne (alebo takmer prázdne) lokácie skladu.
     *
     * Radí sa podľa kódu – v sklade to znamená po poradí regálov, takže
     * obsluha nechodí z jedného konca na druhý.
     */
    private static function freeLocations(int $warehouseId, string $zone, int $limit): array
    {
        $args = ['w' => $warehouseId];
        $sql  = 'SELECT l.id, l.code, l.capacity, l.zone,
                        COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                                   WHERE si.location_id = l.id),0) AS on_hand
                   FROM locations l
                  WHERE l.warehouse_id = :w AND l.is_active = 1';
        if ($zone !== '') {
            $sql .= ' AND l.zone = :z';
            $args['z'] = $zone;
        }
        $sql .= ' HAVING on_hand = 0 ORDER BY l.code LIMIT ' . (int)$limit;
        return DB::all($sql, $args);
    }

    /**
     * Doplní lokácie do riadkov rozpracovanej príjemky, ktoré ju nemajú.
     *
     * Používa to kancelária jedným tlačidlom na doklade. Riadky, ktoré
     * lokáciu už majú, zostávajú nedotknuté – obsluha ich zadala naschvál.
     *
     * @return array{filled:int,missing:int}
     */
    public static function fillDocument(int $documentId): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = :d', ['d' => $documentId]);
        if (!$doc || (string)$doc['status'] !== 'DRAFT') {
            return ['filled' => 0, 'missing' => 0];
        }
        /* Pri prevodke sa zakladá do cieľového skladu. */
        $isTransfer = (string)$doc['doc_type'] === 'PP';
        $wh = $isTransfer && (int)($doc['target_warehouse_id'] ?? 0) > 0
            ? (int)$doc['target_warehouse_id']
            : (int)$doc['warehouse_id'];
        $col = $isTransfer ? 'target_location_id' : 'location_id';

        $items = DB::all(
            "SELECT id, product_id, quantity, $col AS loc
               FROM document_items WHERE document_id = :d ORDER BY line_no, id",
            ['d' => $documentId]
        );

        $filled = $missing = 0;
        foreach ($items as $it) {
            if ((int)$it['loc'] > 0) {
                continue;
            }
            $loc = self::best((int)$doc['company_id'], $wh,
                              (int)$it['product_id'], (float)$it['quantity']);
            if ($loc > 0) {
                DB::q("UPDATE document_items SET $col = :l WHERE id = :i",
                      ['l' => $loc, 'i' => (int)$it['id']]);
                $filled++;
            } else {
                $missing++;
            }
        }
        return ['filled' => $filled, 'missing' => $missing];
    }
}
