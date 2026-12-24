<?php
declare(strict_types=1);

/**
 * Kapacita lokácií.
 *
 * Lokácia má tri limity: počet kusov, hmotnosť a objem. Čo sa stane po
 * prekročení, určuje `capacity_mode`:
 *
 *   OFF    nestráži sa (predvolené – staré lokácie sa správajú ako dosiaľ)
 *   WARN   systém upozorní, ale uloženie dovolí
 *   BLOCK  systém naloženie odmietne
 *
 * Prísnosť je zámerne na lokácii, nie globálna. Paletové miesto treba
 * strážiť tvrdo, policu s drobným spojovacím materiálom nemá zmysel
 * strážiť vôbec.
 */
final class Capacity
{
    /** Režimy do výberu. */
    public static function modes(): array
    {
        return [
            'OFF'   => 'nestrážiť',
            'WARN'  => 'upozorniť, ale dovoliť',
            'BLOCK' => 'neprijať nad limit',
        ];
    }

    /**
     * Čo na lokácii leží a aké má limity.
     *
     * @return array{quantity:float,weight:float,volume:float,
     *               max_quantity:float,max_weight:float,max_volume:float,
     *               mode:string,code:string}|null
     */
    public static function state(int $locationId): ?array
    {
        if ($locationId <= 0) {
            return null;
        }
        $loc = DB::one(
            'SELECT id, code, capacity, max_weight_kg, max_volume_m3, capacity_mode
               FROM locations WHERE id = :l',
            ['l' => $locationId]
        );
        if (!$loc) {
            return null;
        }
        $now = DB::one(
            'SELECT COALESCE(SUM(si.quantity),0) AS q,
                    COALESCE(SUM(si.quantity * p.weight_kg),0) AS w,
                    COALESCE(SUM(si.quantity * p.volume_m3),0) AS v
               FROM stock_items si
               JOIN products p ON p.id = si.product_id
              WHERE si.location_id = :l',
            ['l' => $locationId]
        ) ?: ['q' => 0, 'w' => 0, 'v' => 0];

        return [
            'code'         => (string)$loc['code'],
            'mode'         => (string)$loc['capacity_mode'],
            'quantity'     => (float)$now['q'],
            'weight'       => (float)$now['w'],
            'volume'       => (float)$now['v'],
            'max_quantity' => (float)$loc['capacity'],
            'max_weight'   => (float)$loc['max_weight_kg'],
            'max_volume'   => (float)$loc['max_volume_m3'],
        ];
    }

    /**
     * Zmestí sa na lokáciu ešte toto množstvo?
     *
     * @return array{ok:bool,block:bool,messages:array<int,string>}
     *         ok = bez prekročenia, block = nad limit a lokácia to nedovolí
     */
    public static function check(int $locationId, int $productId, float $addQty): array
    {
        $st = self::state($locationId);
        if (!$st || $st['mode'] === 'OFF' || $addQty <= 0) {
            return ['ok' => true, 'block' => false, 'messages' => []];
        }

        $p = DB::one('SELECT weight_kg, volume_m3 FROM products WHERE id = :p', ['p' => $productId])
             ?: ['weight_kg' => 0, 'volume_m3' => 0];

        $msgs = [];
        $over = false;

        if ($st['max_quantity'] > 0) {
            $after = $st['quantity'] + $addQty;
            if ($after > $st['max_quantity'] + 0.0000001) {
                $over   = true;
                $msgs[] = 'počet kusov ' . fmt_qty($after) . ' z ' . fmt_qty($st['max_quantity']);
            }
        }
        if ($st['max_weight'] > 0 && (float)$p['weight_kg'] > 0) {
            $after = $st['weight'] + $addQty * (float)$p['weight_kg'];
            if ($after > $st['max_weight'] + 0.0000001) {
                $over   = true;
                $msgs[] = 'hmotnosť ' . fmt_qty($after) . ' kg z ' . fmt_qty($st['max_weight']) . ' kg';
            }
        }
        if ($st['max_volume'] > 0 && (float)$p['volume_m3'] > 0) {
            $after = $st['volume'] + $addQty * (float)$p['volume_m3'];
            if ($after > $st['max_volume'] + 0.0000001) {
                $over   = true;
                $msgs[] = 'objem ' . fmt_qty($after) . ' m³ z ' . fmt_qty($st['max_volume']) . ' m³';
            }
        }

        if (!$over) {
            return ['ok' => true, 'block' => false, 'messages' => []];
        }
        return [
            'ok'       => false,
            'block'    => $st['mode'] === 'BLOCK',
            'messages' => array_map(
                static fn($m) => 'Lokácia ' . $st['code'] . ' by bola nad limit: ' . $m . '.',
                $msgs
            ),
        ];
    }

    /**
     * Overí všetky riadky dokladu naraz. Používa sa pred realizáciou.
     *
     * @return array{block:array<int,string>,warn:array<int,string>}
     */
    public static function checkDocument(int $documentId): array
    {
        $doc = DB::one('SELECT doc_type, target_warehouse_id FROM documents WHERE id = :d',
                       ['d' => $documentId]);
        if (!$doc) {
            return ['block' => [], 'warn' => []];
        }
        /* Strážime len to, čo sa na lokáciu ukladá. Výdaj kapacitu uvoľňuje. */
        $dt = (string)$doc['doc_type'];
        $inbound = $dt === 'PP' || doc_type_dir($dt) === 'in';
        if (!$inbound) {
            return ['block' => [], 'warn' => []];
        }

        $col = (string)$doc['doc_type'] === 'PP' ? 'target_location_id' : 'location_id';
        $rows = DB::all(
            "SELECT $col AS loc, product_id, SUM(quantity) AS qty
               FROM document_items WHERE document_id = :d AND $col > 0
              GROUP BY $col, product_id",
            ['d' => $documentId]
        );

        $block = [];
        $warn  = [];
        foreach ($rows as $r) {
            $c = self::check((int)$r['loc'], (int)$r['product_id'], (float)$r['qty']);
            if ($c['ok']) {
                continue;
            }
            foreach ($c['messages'] as $m) {
                if ($c['block']) {
                    $block[] = $m;
                } else {
                    $warn[] = $m;
                }
            }
        }
        return ['block' => array_unique($block), 'warn' => array_unique($warn)];
    }

    /**
     * Naplnenosť lokácií v sklade – podklad pre prehľad.
     *
     * @return array<int,array>
     */
    public static function overview(int $companyId, int $warehouseId, string $zone = ''): array
    {
        $arg = ['c' => $companyId, 'w' => $warehouseId];
        $sql = "SELECT l.id, l.code, l.zone, l.capacity, l.max_weight_kg, l.max_volume_m3,
                       l.capacity_mode,
                       COALESCE(SUM(si.quantity),0) AS qty,
                       COALESCE(SUM(si.quantity * p.weight_kg),0) AS weight,
                       COALESCE(SUM(si.quantity * p.volume_m3),0) AS volume,
                       COUNT(DISTINCT si.product_id) AS products
                  FROM locations l
                  JOIN warehouses w ON w.id = l.warehouse_id
                  LEFT JOIN stock_items si ON si.location_id = l.id AND si.quantity > 0
                  LEFT JOIN products    p  ON p.id = si.product_id
                 WHERE w.company_id = :c AND l.warehouse_id = :w AND l.is_active = 1";
        if ($zone !== '') {
            $sql .= ' AND l.zone = :z';
            $arg['z'] = $zone;
        }
        $sql .= ' GROUP BY l.id ORDER BY l.code';

        $out = [];
        foreach (DB::all($sql, $arg) as $r) {
            $pct = 0.0;
            foreach ([['qty', 'capacity'], ['weight', 'max_weight_kg'], ['volume', 'max_volume_m3']] as [$a, $b]) {
                if ((float)$r[$b] > 0) {
                    $pct = max($pct, (float)$r[$a] / (float)$r[$b] * 100);
                }
            }
            $r['fill_pct'] = round($pct, 1);
            $r['has_limit'] = (float)$r['capacity'] > 0 || (float)$r['max_weight_kg'] > 0
                           || (float)$r['max_volume_m3'] > 0;
            $out[] = $r;
        }
        return $out;
    }

    /** Zóny v sklade – do filtra. */
    public static function zones(int $companyId, int $warehouseId): array
    {
        return array_column(DB::all(
            "SELECT DISTINCT l.zone FROM locations l
               JOIN warehouses w ON w.id = l.warehouse_id
              WHERE w.company_id = :c AND l.warehouse_id = :w AND l.zone <> ''
              ORDER BY l.zone",
            ['c' => $companyId, 'w' => $warehouseId]
        ), 'zone');
    }
}
