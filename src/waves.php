<?php
declare(strict_types=1);

/**
 * Vlnové vychystávanie.
 *
 * Keď má sklad vybaviť dvadsať výdajok, je nezmysel prejsť ho dvadsaťkrát.
 * Vlna zlúči viac výdajok do jednej obchôdzky: systém zoberie ich riadky,
 * zoradí ich podľa lokácií a obsluha prejde sklad raz. Pri každom odbere
 * vie, do ktorej výdajky kus patrí.
 *
 * Vlna nemení sklad. Zásoba sa odpíše až realizáciou tých výdajok,
 * ktoré do vlny patria – vlna je len poradie, v akom sa chodí.
 */
final class Waves
{
    /** Ďalšie číslo vlny v tvare VLN2026-0001 */
    public static function nextNumber(int $companyId): string
    {
        $prefix = 'VLN' . date('Y') . '-';
        $last   = DB::val(
            'SELECT number FROM pick_waves WHERE company_id = :c AND number LIKE :p
              ORDER BY id DESC LIMIT 1',
            ['c' => $companyId, 'p' => $prefix . '%']
        );
        $n = $last ? ((int)substr((string)$last, strlen($prefix)) + 1) : 1;
        return $prefix . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
    }

    /** Hlavička vlny aj so skladom a priradeným človekom. */
    public static function get(int $waveId): ?array
    {
        return DB::one(
            'SELECT pw.*, w.code AS wh_code, w.name AS wh_name, u.full_name AS assigned_name
               FROM pick_waves pw
               JOIN warehouses w ON w.id = pw.warehouse_id
               LEFT JOIN users u ON u.id = pw.assigned_to
              WHERE pw.id = :i AND pw.company_id = :c',
            ['i' => $waveId, 'c' => Auth::companyId()]
        );
    }

    /** Výdajky zaradené do vlny. */
    public static function documents(int $waveId): array
    {
        return DB::all(
            "SELECT d.id, d.number, d.doc_date, d.status, d.total_quantity,
                    p.name AS partner_name, o.number AS order_number
               FROM documents d
               LEFT JOIN partners p ON p.id = d.partner_id
               LEFT JOIN orders   o ON o.id = d.sales_order_id
              WHERE d.wave_id = :w
              ORDER BY d.number",
            ['w' => $waveId]
        );
    }

    /**
     * Výdajky, ktoré sa dajú do vlny pridať: rozpracované alebo potvrdené
     * výdajky toho istého skladu, ktoré zatiaľ v žiadnej vlne nie sú.
     */
    public static function candidates(int $companyId, int $warehouseId): array
    {
        return DB::all(
            "SELECT d.id, d.number, d.doc_date, d.status, d.item_count, d.total_quantity,
                    p.name AS partner_name, o.number AS order_number, o.required_date
               FROM documents d
               LEFT JOIN partners p ON p.id = d.partner_id
               LEFT JOIN orders   o ON o.id = d.sales_order_id
              WHERE d.company_id = :c AND d.warehouse_id = :w
                AND d.doc_type = 'VY' AND d.status IN ('DRAFT','CONFIRMED')
                AND d.wave_id IS NULL
              ORDER BY (o.required_date IS NULL), o.required_date, d.id",
            ['c' => $companyId, 'w' => $warehouseId]
        );
    }

    /**
     * Založí vlnu z vybraných výdajok.
     *
     * @param array<int,int> $docIds
     * @return array{ok:bool,message:string,wave_id?:int}
     */
    public static function create(int $companyId, int $warehouseId, array $docIds,
                                  string $strategy, int $userId): array
    {
        $docIds = array_values(array_unique(array_filter(array_map('intval', $docIds))));
        if (!$docIds) {
            return ['ok' => false, 'message' => 'Nebola označená žiadna výdajka.'];
        }
        if (!in_array($strategy, ['BY_LOCATION', 'BY_DOCUMENT', 'BY_PRODUCT'], true)) {
            $strategy = 'BY_LOCATION';
        }

        $in  = implode(',', array_fill(0, count($docIds), '?'));
        $arg = array_merge([$companyId, $warehouseId], $docIds);
        $ok  = DB::all(
            "SELECT id, number FROM documents
              WHERE company_id = ? AND warehouse_id = ? AND id IN ($in)
                AND doc_type = 'VY' AND status IN ('DRAFT','CONFIRMED') AND wave_id IS NULL",
            $arg
        );
        if (count($ok) !== count($docIds)) {
            return ['ok' => false, 'message' =>
                'Niektoré výdajky medzitým zmenili stav alebo sú už v inej vlne. Obnovte zoznam.'];
        }

        DB::begin();
        try {
            $waveId = DB::insert('pick_waves', [
                'company_id'   => $companyId,
                'warehouse_id' => $warehouseId,
                'number'       => self::nextNumber($companyId),
                'status'       => 'OPEN',
                'strategy'     => $strategy,
                'doc_count'    => count($ok),
                'created_by'   => $userId,
            ]);
            DB::q("UPDATE documents SET wave_id = ? WHERE id IN ($in)",
                  array_merge([$waveId], $docIds));
            self::recount($waveId);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Vlnu sa nepodarilo založiť: ' . $e->getMessage()];
        }

        $number = (string)DB::val('SELECT number FROM pick_waves WHERE id = :i', ['i' => $waveId]);
        Audit::log('WAVE', $waveId, 'CREATE',
                   'Založená vlna ' . $number . ' z ' . count($ok) . ' výdajok', $companyId);
        return ['ok' => true, 'wave_id' => $waveId,
                'message' => 'Založená vlna <b>' . h($number) . '</b> z ' . count($ok) . ' výdajok.'];
    }

    /** Prepočíta počty v hlavičke. */
    public static function recount(int $waveId): void
    {
        $r = DB::one(
            /* nie „lines" – v MySQL/MariaDB je to rezervované slovo */
            'SELECT COUNT(DISTINCT d.id) AS docs, COUNT(di.id) AS line_cnt
               FROM documents d
               LEFT JOIN document_items di ON di.document_id = d.id
              WHERE d.wave_id = :w',
            ['w' => $waveId]
        ) ?: ['docs' => 0, 'line_cnt' => 0];

        DB::q('UPDATE pick_waves SET doc_count = :d, line_count = :l WHERE id = :w',
              ['d' => (int)$r['docs'], 'l' => (int)$r['line_cnt'], 'w' => $waveId]);
    }

    /** Vyradí výdajku z vlny. */
    public static function removeDocument(int $waveId, int $docId): void
    {
        /* Vyradiť sa dá len z otvorenej / prebiehajúcej vlny a len
           nezrealizovaná výdajka. */
        DB::q("UPDATE documents d JOIN pick_waves w ON w.id = d.wave_id
                  SET d.wave_id = NULL
                WHERE d.id = :d AND d.wave_id = :w AND d.status <> 'POSTED'
                  AND w.status IN ('OPEN','PICKING')",
              ['d' => $docId, 'w' => $waveId]);
        self::recount($waveId);
    }

    /**
     * Obchôdzka: čo a kde pozbierať, v poradí podľa zvolenej stratégie.
     *
     * Riadky bez určenej lokácie dostanú lokáciu, kde je tovaru najviac –
     * obsluha tak nechodí naslepo. Rovnaký tovar z viacerých výdajok sa
     * pri stratégii „podľa tovaru" zlúči do jedného kroku.
     *
     * @return array<int,array>
     */
    public static function plan(int $waveId): array
    {
        $wave = self::get($waveId);
        if (!$wave) {
            return [];
        }
        $cid = (int)$wave['company_id'];
        $wh  = (int)$wave['warehouse_id'];

        $rows = DB::all(
            "SELECT di.id, di.document_id, di.product_id, di.quantity, di.location_id,
                    di.batch_no, d.number AS doc_number, p.code AS product_code,
                    p.name AS product_name, u.code AS unit_code
               FROM document_items di
               JOIN documents d ON d.id = di.document_id
               JOIN products  p ON p.id = di.product_id
               LEFT JOIN units u ON u.id = p.unit_id
              WHERE d.wave_id = :w AND d.status IN ('DRAFT','CONFIRMED')
              ORDER BY d.number, di.line_no",
            ['w' => $waveId]
        );

        /* Doplnenie lokácie tam, kde ju riadok nemá. */
        foreach ($rows as &$r) {
            if ((int)$r['location_id'] > 0) {
                continue;
            }
            $best = DB::one(
                'SELECT si.location_id, l.code
                   FROM stock_items si
                   JOIN locations l ON l.id = si.location_id
                  WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p
                    AND si.quantity > 0
                  ORDER BY si.quantity DESC LIMIT 1',
                ['c' => $cid, 'w' => $wh, 'p' => (int)$r['product_id']]
            );
            $r['location_id']   = $best ? (int)$best['location_id'] : 0;
            $r['location_code'] = $best ? (string)$best['code'] : '';
            $r['suggested']     = (bool)$best;
        }
        unset($r);

        /* Lokácie, ktoré riadok mal od začiatku. */
        foreach ($rows as &$r) {
            if (!isset($r['location_code'])) {
                $r['location_code'] = (string)DB::val(
                    'SELECT code FROM locations WHERE id = :l', ['l' => (int)$r['location_id']], ''
                );
                $r['suggested'] = false;
            }
        }
        unset($r);

        switch ((string)$wave['strategy']) {
            case 'BY_DOCUMENT':
                usort($rows, static fn($a, $b) =>
                    [$a['doc_number'], $a['location_code']] <=> [$b['doc_number'], $b['location_code']]);
                break;

            case 'BY_PRODUCT':
                /* Rovnaký tovar z viacerých výdajok ide naraz. */
                $merged = [];
                foreach ($rows as $r) {
                    $k = $r['product_id'] . '|' . $r['batch_no'] . '|' . $r['location_id'];
                    if (!isset($merged[$k])) {
                        $merged[$k] = $r;
                        $merged[$k]['docs'] = [];
                    }
                    $merged[$k]['quantity'] = (float)$merged[$k]['quantity'];
                    if ($merged[$k]['id'] !== $r['id']) {
                        $merged[$k]['quantity'] += (float)$r['quantity'];
                    }
                    $merged[$k]['docs'][] = (string)$r['doc_number'];
                }
                $rows = array_values($merged);
                usort($rows, static fn($a, $b) =>
                    [$a['product_code'], $a['location_code']] <=> [$b['product_code'], $b['location_code']]);
                break;

            default: /* BY_LOCATION – najkratšia cesta skladom */
                usort($rows, static fn($a, $b) =>
                    [$a['location_code'], $a['product_code']] <=> [$b['location_code'], $b['product_code']]);
        }

        $i = 1;
        foreach ($rows as &$r) {
            $r['step'] = $i++;
            $r['docs'] = $r['docs'] ?? [(string)$r['doc_number']];
        }
        return $rows;
    }

    /** Pustí vlnu do práce. */
    public static function start(int $waveId, int $userId, ?int $assignTo = null): array
    {
        $w = self::get($waveId);
        if (!$w) {
            return ['ok' => false, 'message' => 'Vlna neexistuje.'];
        }
        if ((string)$w['status'] !== 'OPEN') {
            return ['ok' => false, 'message' => 'Spustiť sa dá len otvorená vlna.'];
        }
        DB::q("UPDATE pick_waves SET status = 'PICKING', started_at = NOW(), assigned_to = :a
                WHERE id = :i",
              ['a' => $assignTo ?: $userId, 'i' => $waveId]);
        Audit::log('WAVE', $waveId, 'START', 'Vlna ' . $w['number'] . ' spustená', (int)$w['company_id']);
        return ['ok' => true, 'message' => 'Vlna je spustená. Obchôdzka je pripravená v termináli.'];
    }

    /**
     * Uzavrie vlnu. Doklady v nej zostávajú – uzavretie znamená len to,
     * že obchôdzka skončila. Čo sa nezrealizovalo, zostáva na doklade.
     */
    public static function close(int $waveId, int $userId): array
    {
        $w = self::get($waveId);
        if (!$w) {
            return ['ok' => false, 'message' => 'Vlna neexistuje.'];
        }
        if ((string)$w['status'] === 'DONE') {
            return ['ok' => false, 'message' => 'Vlna je už uzavretá.'];
        }
        $open = (int)DB::val(
            "SELECT COUNT(*) FROM documents WHERE wave_id = :w AND status NOT IN ('POSTED','CANCELLED')",
            ['w' => $waveId],
            0
        );
        DB::q("UPDATE pick_waves SET status = 'DONE', closed_at = NOW() WHERE id = :i", ['i' => $waveId]);
        Audit::log('WAVE', $waveId, 'CLOSE', 'Vlna ' . $w['number'] . ' uzavretá', (int)$w['company_id']);

        return ['ok' => true, 'message' => $open === 0
            ? 'Vlna je uzavretá, všetky výdajky sú vybavené.'
            : 'Vlna je uzavretá. Pozor: ' . $open . ' ' . ($open === 1 ? 'výdajka ešte nie je' : 'výdajky ešte nie sú')
              . ' zrealizovaná – nájdete ' . ($open === 1 ? 'ju' : 'ich') . ' medzi dokladmi.'];
    }

    /** Zruší vlnu a vráti výdajky medzi voľné. */
    public static function cancel(int $waveId, int $userId): array
    {
        $w = self::get($waveId);
        if (!$w) {
            return ['ok' => false, 'message' => 'Vlna neexistuje.'];
        }
        /* Uzavretá vlna je história – zrušením by vybavené výdajky
           stratili väzbu na vlnu, v ktorej naozaj odišli. */
        if (!in_array((string)$w['status'], ['OPEN', 'PICKING'], true)) {
            return ['ok' => false, 'message' => 'Vlna je ' . mb_strtolower(self::statusName((string)$w['status']))
                . ' – zrušiť sa už nedá.'];
        }
        DB::begin();
        try {
            /* Zrealizované výdajky vo vlne zostávajú – naozaj v nej odišli. */
            DB::q("UPDATE documents SET wave_id = NULL WHERE wave_id = :w AND status <> 'POSTED'", ['w' => $waveId]);
            DB::q("UPDATE pick_waves SET status = 'CANCELLED', closed_at = NOW() WHERE id = :i",
                  ['i' => $waveId]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Zrušenie zlyhalo: ' . $e->getMessage()];
        }
        Audit::log('WAVE', $waveId, 'CANCEL', 'Vlna ' . $w['number'] . ' zrušená', (int)$w['company_id']);
        return ['ok' => true, 'message' => 'Vlna bola zrušená, výdajky sú opäť samostatné.'];
    }

    /** Slovenský názov stavu. */
    public static function statusName(string $s): string
    {
        return match ($s) {
            'OPEN'      => 'Otvorená',
            'PICKING'   => 'Vychystáva sa',
            'DONE'      => 'Uzavretá',
            'CANCELLED' => 'Zrušená',
            default     => $s,
        };
    }

    /** Farebný štítok stavu. */
    public static function statusBadge(string $s): string
    {
        $cls = match ($s) {
            'OPEN'      => 'bg-secondary',
            'PICKING'   => 'bg-warning text-dark',
            'DONE'      => 'bg-success',
            'CANCELLED' => 'bg-danger',
            default     => 'bg-light text-dark',
        };
        return '<span class="badge ' . $cls . '">' . h(self::statusName($s)) . '</span>';
    }

    /** Stratégie do výberu. */
    public static function strategies(): array
    {
        return [
            'BY_LOCATION' => 'Podľa lokácií – najkratšia cesta skladom',
            'BY_DOCUMENT' => 'Podľa výdajok – jedna za druhou',
            'BY_PRODUCT'  => 'Podľa tovaru – rovnaký tovar naraz',
        ];
    }
}
