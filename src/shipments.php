<?php
declare(strict_types=1);

/**
 * BALENIE A EXPEDÍCIA
 *
 * Výdajka hovorí, čo odišlo zo skladu. Nehovorí, čím to odišlo, v
 * koľkých balíkoch, koľko to vážilo a pod akým číslom to má odberateľ
 * sledovať. To je zásielka – a je to iná vec než doklad:
 *
 *   – jedna zásielka môže niesť viac výdajok (ten istý odberateľ,
 *     jeden odvoz),
 *   – jedna výdajka sa môže rozpadnúť do viacerých zásielok, keď sa
 *     tovar vezie na dvakrát,
 *   – zásielka žije aj po realizácii dokladu: číslo zásielky príde až
 *     od prepravcu, niekedy na druhý deň.
 *
 * Bez toho sklad odpovedá na „kde je moja objednávka" hľadaním
 * v e-mailoch. Expedícia je presne to miesto, kde sa tie dve veci
 * (doklad a prepravca) spájajú.
 *
 * Stavy:
 *   NEW      zásielka sa chystá, dá sa do nej pridávať
 *   PACKED   zabalené, počet balíkov a hmotnosť sú známe
 *   SHIPPED  odišlo, je číslo od prepravcu
 *   CANCELLED zrušené (doklady zostávajú, len nie sú v zásielke)
 */
final class Shipments
{
    public static function statuses(): array
    {
        return [
            'NEW'       => 'Chystá sa',
            'PACKED'    => 'Zabalené',
            'SHIPPED'   => 'Odoslané',
            'CANCELLED' => 'Zrušené',
        ];
    }

    public static function statusName(string $s): string
    {
        return self::statuses()[$s] ?? $s;
    }

    public static function statusBadge(string $s): string
    {
        return match ($s) {
            'NEW'       => 'st-draft',
            'PACKED'    => 'st-confirmed',
            'SHIPPED'   => 'st-posted',
            'CANCELLED' => 'st-cancelled',
            default     => 'st-draft',
        };
    }

    public static function get(int $id): ?array
    {
        return DB::one(
            'SELECT s.*, p.name AS partner_name, p.code AS partner_code,
                    p.street AS partner_street, p.city AS partner_city,
                    p.zip AS partner_zip, p.country AS partner_country,
                    p.contact_person AS partner_contact, p.phone AS partner_phone,
                    c.name AS carrier_name, c.code AS carrier_code,
                    c.tracking_url, w.code AS warehouse_code, w.name AS warehouse_name,
                    u.full_name AS author
               FROM shipments s
               LEFT JOIN partners   p ON p.id = s.partner_id
               LEFT JOIN carriers   c ON c.id = s.carrier_id
               LEFT JOIN warehouses w ON w.id = s.warehouse_id
               LEFT JOIN users      u ON u.id = s.created_by
              WHERE s.id = :i',
            ['i' => $id]
        );
    }

    /** Výdajky v zásielke. */
    public static function documents(int $shipmentId): array
    {
        return DB::all(
            'SELECT d.id, d.doc_type, d.number, d.doc_date, d.status,
                    d.total_quantity, d.total_value, d.reference,
                    pt.name AS partner_name
               FROM shipment_documents sd
               JOIN documents d ON d.id = sd.document_id
               LEFT JOIN partners pt ON pt.id = d.partner_id
              WHERE sd.shipment_id = :s
              ORDER BY d.doc_date, d.id',
            ['s' => $shipmentId]
        );
    }

    /**
     * Položky zásielky zo všetkých jej výdajok – zoskupené po karte.
     *
     * Baliaci list má ukazovať, čo je v zásielke, nie čo je na ktorom
     * doklade. Balič neskladá doklady, skladá krabice.
     */
    public static function items(int $shipmentId): array
    {
        return DB::all(
            'SELECT p.code AS product_code, p.name AS product_name,
                    u.code AS unit_code, p.weight_kg,
                    SUM(di.quantity) AS quantity,
                    GROUP_CONCAT(DISTINCT di.batch_no ORDER BY di.batch_no SEPARATOR ", ") AS batches
               FROM shipment_documents sd
               JOIN document_items di ON di.document_id = sd.document_id
               JOIN products p ON p.id = di.product_id
               LEFT JOIN units u ON u.id = di.unit_id
              WHERE sd.shipment_id = :s
              GROUP BY p.id, p.code, p.name, u.code, p.weight_kg
              ORDER BY p.code',
            ['s' => $shipmentId]
        );
    }

    /** Výdajky, ktoré sa dajú do zásielky pridať. */
    public static function candidates(int $companyId, int $warehouseId, int $partnerId = 0): array
    {
        $args = ['c' => $companyId];
        $sql = "SELECT d.id, d.number, d.doc_date, d.status, d.total_quantity, d.total_value,
                       pt.name AS partner_name, d.partner_id
                  FROM documents d
                  LEFT JOIN partners pt ON pt.id = d.partner_id
                 WHERE d.company_id = :c AND d.doc_type IN ('VY','VD')
                   AND d.status IN ('CONFIRMED','POSTED')
                   AND NOT EXISTS (SELECT 1 FROM shipment_documents sd
                                    JOIN shipments s2 ON s2.id = sd.shipment_id
                                   WHERE sd.document_id = d.id
                                     AND s2.status <> 'CANCELLED')";
        if ($warehouseId > 0) {
            $sql .= ' AND d.warehouse_id = :w';
            $args['w'] = $warehouseId;
        }
        if ($partnerId > 0) {
            $sql .= ' AND d.partner_id = :p';
            $args['p'] = $partnerId;
        }
        $sql .= ' ORDER BY d.doc_date DESC, d.id DESC LIMIT 200';
        return DB::all($sql, $args);
    }

    /** Nová zásielka. */
    public static function create(int $companyId, array $in, int $userId): array
    {
        $wh = (int)($in['warehouse_id'] ?? 0);
        if (!$wh) {
            return ['ok' => false, 'message' => 'Vyberte sklad, z ktorého sa expeduje.'];
        }
        if (!Auth::canWarehouse($wh)) {
            return ['ok' => false, 'message' => 'Na tento sklad nemáte prístup.'];
        }
        if (!(int)DB::val('SELECT COUNT(*) FROM warehouses WHERE id = :w AND company_id = :c',
                          ['w' => $wh, 'c' => $companyId], 0)) {
            return ['ok' => false, 'message' => 'Sklad nepatrí tejto firme.'];
        }
        $partner = (int)($in['partner_id'] ?? 0);
        if (!$partner || !(int)DB::val('SELECT COUNT(*) FROM partners WHERE id = :p AND company_id = :c',
                                       ['p' => $partner, 'c' => $companyId], 0)) {
            return ['ok' => false, 'message' => 'Vyberte odberateľa zo zoznamu.'];
        }
        $carrier = (int)($in['carrier_id'] ?? 0);
        if ($carrier > 0 && !(int)DB::val('SELECT COUNT(*) FROM carriers WHERE id = :k AND company_id = :c',
                                          ['k' => $carrier, 'c' => $companyId], 0)) {
            return ['ok' => false, 'message' => 'Vyberte prepravcu zo zoznamu.'];
        }

        /* Číslo sa odvodzuje z MAX()+1. Pri súbehu dostanú dvaja
           to isté a unikátny kľúč druhý zápis odmietne – vtedy sa
           to jednoducho skúsi znova, namiesto chyby 500. */
        $id = retry_unique(static function () use ($companyId, $wh, $partner, $in, $userId) {
            $year = (int)date('Y');
            $seq  = (int)DB::val(
                'SELECT COALESCE(MAX(year_seq),0) + 1 FROM shipments
                  WHERE company_id = :c AND year_part = :y',
                ['c' => $companyId, 'y' => $year],
                1
            );
            $newId = DB::insert('shipments', [
                'company_id'   => $companyId,
                'warehouse_id' => $wh,
                'number'       => 'Z' . $year . '/' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT),
                'year_part'    => $year,
                'year_seq'     => $seq,
                'partner_id'   => $partner,
                'carrier_id'   => (int)($in['carrier_id'] ?? 0) ?: null,
                'status'       => 'NEW',
                'ship_date'    => (string)($in['ship_date'] ?? date('Y-m-d')),
                'note'         => mb_substr((string)($in['note'] ?? ''), 0, 300),
                'created_by'   => $userId,
            ]);
            return $newId;
        });

        Audit::log('SHIPMENT', $id, 'CREATE', 'Zásielka založená', $companyId);
        return ['ok' => true, 'id' => $id,
                'message' => 'Zásielka je založená. Pridajte do nej výdajky.'];
    }

    /** Pridá výdajku do zásielky. */
    public static function addDocument(int $shipmentId, int $documentId, int $companyId): array
    {
        $s = self::get($shipmentId);
        if (!$s || (int)$s['company_id'] !== $companyId) {
            return ['ok' => false, 'message' => 'Zásielka neexistuje.'];
        }
        if (!in_array((string)$s['status'], ['NEW', 'PACKED'], true)) {
            return ['ok' => false, 'message' =>
                'Do odoslanej zásielky sa už nepridáva. Založte novú.'];
        }
        $d = DB::one('SELECT id, doc_type, number, warehouse_id, partner_id, status
                        FROM documents WHERE id = :d AND company_id = :c',
                     ['d' => $documentId, 'c' => $companyId]);
        if (!$d) {
            return ['ok' => false, 'message' => 'Doklad neexistuje.'];
        }
        if (doc_type_dir((string)$d['doc_type']) !== 'out') {
            return ['ok' => false, 'message' =>
                'Do zásielky patria len doklady, ktorými tovar odchádza.'];
        }
        if ((string)$d['status'] === 'CANCELLED') {
            return ['ok' => false, 'message' => 'Stornovaný doklad do zásielky nepatrí.'];
        }
        if ((int)$d['warehouse_id'] !== (int)$s['warehouse_id']) {
            return ['ok' => false, 'message' => 'Doklad je z iného skladu.'];
        }
        if ((int)$d['partner_id'] > 0 && (int)$d['partner_id'] !== (int)$s['partner_id']) {
            return ['ok' => false, 'message' =>
                'Doklad patrí inému odberateľovi. Jedna zásielka ide jednému.'];
        }
        $dup = (int)DB::val(
            "SELECT COUNT(*) FROM shipment_documents sd
               JOIN shipments s2 ON s2.id = sd.shipment_id
              WHERE sd.document_id = :d AND s2.status <> 'CANCELLED'",
            ['d' => $documentId], 0
        );
        if ($dup > 0) {
            return ['ok' => false, 'message' =>
                'Doklad už v nejakej zásielke je – dvakrát ho poslať nemožno.'];
        }

        DB::insert('shipment_documents', [
            'shipment_id' => $shipmentId,
            'document_id' => $documentId,
        ]);
        self::recalc($shipmentId);
        return ['ok' => true, 'message' => 'Výdajka ' . h((string)$d['number']) . ' pridaná.'];
    }

    public static function removeDocument(int $shipmentId, int $documentId, int $companyId): array
    {
        $s = self::get($shipmentId);
        if (!$s || (int)$s['company_id'] !== $companyId) {
            return ['ok' => false, 'message' => 'Zásielka neexistuje.'];
        }
        if ((string)$s['status'] === 'SHIPPED') {
            return ['ok' => false, 'message' =>
                'Z odoslanej zásielky sa doklady neodoberajú – história musí zostať.'];
        }
        DB::q('DELETE FROM shipment_documents WHERE shipment_id = :s AND document_id = :d',
              ['s' => $shipmentId, 'd' => $documentId]);
        self::recalc($shipmentId);
        return ['ok' => true, 'message' => 'Výdajka odobraná.'];
    }

    /**
     * Prepočíta súčty.
     *
     * Hmotnosť sa počíta z kariet, ale len ako návrh – skutočnú váhu
     * zadá balič, pretože obal a výplň sa na kartách neevidujú.
     */
    public static function recalc(int $shipmentId): void
    {
        $s = DB::one(
            'SELECT COUNT(DISTINCT sd.document_id) AS docs,
                    COALESCE(SUM(di.quantity),0) AS qty,
                    COALESCE(SUM(di.quantity * p.weight_kg),0) AS weight,
                    COALESCE(SUM(di.line_total),0) AS val
               FROM shipment_documents sd
               LEFT JOIN document_items di ON di.document_id = sd.document_id
               LEFT JOIN products p ON p.id = di.product_id
              WHERE sd.shipment_id = :s',
            ['s' => $shipmentId]
        ) ?: [];
        DB::q('UPDATE shipments SET doc_count = :d, total_quantity = :q,
                      calc_weight_kg = :w, total_value = :v
                WHERE id = :i',
              ['d' => (int)($s['docs'] ?? 0), 'q' => (float)($s['qty'] ?? 0),
               'w' => (float)($s['weight'] ?? 0), 'v' => (float)($s['val'] ?? 0),
               'i' => $shipmentId]);
    }

    /** Zabalené – balič zadá počet balíkov a skutočnú hmotnosť. */
    public static function pack(int $shipmentId, int $packages, float $weight,
                                 int $userId, string $note = ''): array
    {
        $s = self::get($shipmentId);
        if (!$s) {
            return ['ok' => false, 'message' => 'Zásielka neexistuje.'];
        }
        /* Baliť sa dá len nová alebo už zabalená (oprava balenia).
           Zrušená zásielka sa nesmie „oživiť" – jej doklady mohli medzitým
           odísť v inej zásielke. */
        if (!in_array((string)$s['status'], ['NEW', 'PACKED'], true)) {
            return ['ok' => false, 'message' => 'Zásielka je ' . mb_strtolower(self::statusName((string)$s['status']))
                . ' – baliť sa už nedá.'];
        }
        if ((int)$s['doc_count'] === 0) {
            return ['ok' => false, 'message' =>
                'Zásielka je prázdna – najprv do nej pridajte výdajku.'];
        }
        if ($packages < 1) {
            return ['ok' => false, 'message' => 'Zadajte počet balíkov.'];
        }

        DB::q("UPDATE shipments SET status = 'PACKED', package_count = :p,
                      weight_kg = :w, packed_by = :u, packed_at = NOW(),
                      note = CASE WHEN :n <> '' THEN :n2 ELSE note END
                WHERE id = :i",
              ['p' => $packages, 'w' => $weight, 'u' => $userId,
               'n' => $note, 'n2' => mb_substr($note, 0, 300), 'i' => $shipmentId]);

        Audit::log('SHIPMENT', $shipmentId, 'PACK',
                   'Zabalené: ' . $packages . ' balíkov, ' . fmt_qty($weight) . ' kg',
                   (int)$s['company_id']);
        return ['ok' => true, 'message' => 'Zásielka je označená ako zabalená.'];
    }

    /**
     * Odoslané – zapíše sa číslo od prepravcu.
     *
     * Číslo zásielky príde od prepravcu niekedy až na druhý deň, preto
     * sa dá doplniť aj po odoslaní a nie je povinné.
     */
    public static function ship(int $shipmentId, string $tracking, int $userId,
                                 string $shipDate = ''): array
    {
        $s = self::get($shipmentId);
        if (!$s) {
            return ['ok' => false, 'message' => 'Zásielka neexistuje.'];
        }
        /* Odoslať sa dá len zabalená zásielka – nie zrušená ani znova
           už odoslaná (prepísal by sa dátum a číslo od prepravcu). */
        if ((string)$s['status'] !== 'PACKED') {
            return ['ok' => false, 'message' => (string)$s['status'] === 'NEW'
                ? 'Zásielku najprv zabaľte.'
                : 'Zásielka je ' . mb_strtolower(self::statusName((string)$s['status'])) . ' – odoslať sa nedá.'];
        }
        if ((int)$s['doc_count'] === 0) {
            return ['ok' => false, 'message' => 'Zásielka je prázdna.'];
        }
        if ($shipDate !== '' && valid_date($shipDate) === null) {
            return ['ok' => false, 'message' => 'Neplatný dátum odoslania.'];
        }

        /* Nezrealizovaná výdajka znamená, že tovar v systéme ešte zo
           skladu neodišiel. Keby zásielka odišla pred ňou, stav skladu
           by ukazoval tovar, ktorý je už na ceste. */
        $open = DB::all(
            "SELECT d.number FROM shipment_documents sd
               JOIN documents d ON d.id = sd.document_id
              WHERE sd.shipment_id = :s AND d.status <> 'POSTED'",
            ['s' => $shipmentId]
        );
        if ($open) {
            return ['ok' => false, 'message' =>
                'Najprv zrealizujte výdajky: '
                . implode(', ', array_map(static fn($r) => (string)$r['number'], $open))
                . '. Inak by zásielka odišla s tovarom, ktorý je v systéme ešte na sklade.'];
        }

        DB::q("UPDATE shipments SET status = 'SHIPPED', tracking_no = :t,
                      ship_date = :d, shipped_by = :u, shipped_at = NOW()
                WHERE id = :i",
              ['t' => mb_substr(trim($tracking), 0, 60),
               'd' => $shipDate !== '' ? $shipDate : date('Y-m-d'),
               'u' => $userId, 'i' => $shipmentId]);

        Audit::log('SHIPMENT', $shipmentId, 'SHIP',
                   'Odoslané' . ($tracking !== '' ? ', číslo ' . $tracking : ''),
                   (int)$s['company_id']);
        return ['ok' => true, 'message' => 'Zásielka je odoslaná.'];
    }

    /** Doplnenie alebo oprava čísla od prepravcu. */
    public static function setTracking(int $shipmentId, string $tracking, int $userId): array
    {
        $s = self::get($shipmentId);
        if (!$s) {
            return ['ok' => false, 'message' => 'Zásielka neexistuje.'];
        }
        DB::q('UPDATE shipments SET tracking_no = :t WHERE id = :i',
              ['t' => mb_substr(trim($tracking), 0, 60), 'i' => $shipmentId]);
        Audit::log('SHIPMENT', $shipmentId, 'TRACKING', 'Číslo zásielky: ' . $tracking,
                   (int)$s['company_id']);
        return ['ok' => true, 'message' => 'Číslo zásielky uložené.'];
    }

    public static function cancel(int $shipmentId, int $userId, string $reason = ''): array
    {
        $s = self::get($shipmentId);
        if (!$s) {
            return ['ok' => false, 'message' => 'Zásielka neexistuje.'];
        }
        if ((string)$s['status'] === 'SHIPPED') {
            return ['ok' => false, 'message' =>
                'Odoslanú zásielku nemožno zrušiť. Keď sa tovar vrátil, '
                . 'založte reklamáciu alebo vratku.'];
        }
        DB::q("UPDATE shipments SET status = 'CANCELLED',
                      note = CONCAT(COALESCE(note,''), :r) WHERE id = :i",
              ['r' => $reason !== '' ? "\n[ZRUŠENÉ] " . $reason : "\n[ZRUŠENÉ]",
               'i' => $shipmentId]);
        Audit::log('SHIPMENT', $shipmentId, 'CANCEL', $reason, (int)$s['company_id']);
        return ['ok' => true, 'message' =>
            'Zásielka je zrušená. Doklady v nej zostávajú a dajú sa dať do inej.'];
    }

    /**
     * Odkaz na sledovanie u prepravcu.
     *
     * Vzor adresy je v číselníku prepravcov, `{t}` sa nahradí číslom.
     * Takto netreba kvôli novému prepravcovi meniť kód.
     */
    public static function trackingUrl(array $shipment): string
    {
        $tpl = (string)($shipment['tracking_url'] ?? '');
        $no  = (string)($shipment['tracking_no'] ?? '');
        if ($tpl === '' || $no === '' || !str_contains($tpl, '{t}')) {
            return '';
        }
        return str_replace('{t}', rawurlencode($no), $tpl);
    }

    /**
     * Podklad pre prepravcu v CSV.
     *
     * Každý prepravca má vlastný formát a vlastný portál. Namiesto
     * napojenia na jedno konkrétne rozhranie – ktoré by sa pri zmene
     * prepravcu zahodilo – systém vypíše to, čo žiadajú všetci:
     * adresu, počet balíkov, hmotnosť a referenciu. Súbor sa nahrá do
     * portálu prepravcu.
     *
     * @return array{head:array<int,string>,rows:array<int,array<string,mixed>>}
     */
    public static function exportRows(int $companyId, array $ids): array
    {
        $head = [
            'number'        => 'Zásielka',
            'ship_date'     => 'Dátum',
            'partner_name'  => 'Odberateľ',
            'contact'       => 'Kontakt',
            'phone'         => 'Telefón',
            'street'        => 'Ulica',
            'zip'           => 'PSČ',
            'city'          => 'Mesto',
            'country'       => 'Krajina',
            'packages'      => 'Balíkov',
            'weight_kg'     => 'Hmotnosť (kg)',
            'value'         => 'Hodnota (EUR)',
            'documents'     => 'Doklady',
            'tracking_no'   => 'Číslo zásielky',
            'note'          => 'Poznámka',
        ];
        if (!$ids) {
            return ['head' => $head, 'rows' => []];
        }
        $in = implode(',', array_map('intval', $ids));
        $rows = [];
        foreach (DB::all(
            "SELECT s.*, p.name AS partner_name, p.street, p.zip, p.city, p.country,
                    p.contact_person, p.phone
               FROM shipments s
               LEFT JOIN partners p ON p.id = s.partner_id
              WHERE s.company_id = :c AND s.id IN ($in)
              ORDER BY s.id",
            ['c' => $companyId]
        ) as $s) {
            $docs = array_map(static fn($d) => (string)$d['number'],
                              self::documents((int)$s['id']));
            $rows[] = [
                'number'       => (string)$s['number'],
                'ship_date'    => $s['ship_date'] ? fmt_date($s['ship_date']) : '',
                'partner_name' => (string)($s['partner_name'] ?? ''),
                'contact'      => (string)($s['contact_person'] ?? ''),
                'phone'        => (string)($s['phone'] ?? ''),
                'street'       => (string)($s['street'] ?? ''),
                'zip'          => (string)($s['zip'] ?? ''),
                'city'         => (string)($s['city'] ?? ''),
                'country'      => (string)($s['country'] ?? ''),
                'packages'     => (int)$s['package_count'],
                'weight_kg'    => (float)$s['weight_kg'] > 0
                                  ? (float)$s['weight_kg'] : (float)$s['calc_weight_kg'],
                'value'        => (float)$s['total_value'],
                'documents'    => implode(' ', $docs),
                'tracking_no'  => (string)$s['tracking_no'],
                'note'         => str_replace(["\r", "\n"], ' ', (string)$s['note']),
            ];
        }
        return ['head' => $head, 'rows' => $rows];
    }

    /** Koľko zásielok čaká na zabalenie alebo odoslanie. */
    public static function openCount(int $companyId, int $warehouseId = 0): int
    {
        $sql = "SELECT COUNT(*) FROM shipments
                 WHERE company_id = :c AND status IN ('NEW','PACKED')";
        $arg = ['c' => $companyId];
        if ($warehouseId > 0) {
            $sql .= ' AND warehouse_id = :w';
            $arg['w'] = $warehouseId;
        }
        return (int)DB::val($sql, $arg, 0);
    }
}
