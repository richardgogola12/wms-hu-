<?php
declare(strict_types=1);

/**
 * Súvisiace náklady na príjemke.
 *
 * Doprava, clo, balné a poistenie patria do ceny tovaru, nie do réžie.
 * Bez nich je sklad ocenený nižšie, než koľko tovar firmu stál, a každá
 * marža vychádza optimisticky.
 *
 * Náklad sa rozpustí medzi riadky príjemky jedným zo štyroch kľúčov:
 *   VALUE     podľa hodnoty riadku – predvolené, sedí na clo a poistenie
 *   QUANTITY  podľa počtu kusov – sedí na balné
 *   WEIGHT    podľa hmotnosti – sedí na dopravu ťažkého tovaru
 *   VOLUME    podľa objemu – sedí na dopravu objemného tovaru
 *
 * Rozpustené sumy sa zapíšu do `document_items.landed_cost`. Pri
 * realizácii príjemky sa pripočítajú k obstarávacej cene, takže sa
 * premietnu do váženého priemeru aj do vrstiev FIFO.
 *
 * Náklad sa dá pridať len k nerealizovanej príjemke. Po realizácii už
 * ide o zásah do ocenenia a ten patrí do opravného dokladu, nie do
 * tichej zmeny histórie.
 */
final class LandedCosts
{
    /** Druhy nákladov do výberu. */
    public static function kinds(): array
    {
        return [
            'TRANSPORT' => 'Doprava',
            'CUSTOMS'   => 'Clo',
            'PACKAGING' => 'Balné',
            'INSURANCE' => 'Poistenie',
            'OTHER'     => 'Iné',
        ];
    }

    /** Spôsoby rozpustenia do výberu. */
    public static function splits(): array
    {
        return [
            'VALUE'    => 'podľa hodnoty riadku',
            'QUANTITY' => 'podľa počtu kusov',
            'WEIGHT'   => 'podľa hmotnosti',
            'VOLUME'   => 'podľa objemu',
        ];
    }

    /** Náklady na doklade. */
    public static function forDocument(int $documentId): array
    {
        return DB::all(
            'SELECT lc.*, p.name AS partner_name, c.code AS currency_code
               FROM landed_costs lc
               LEFT JOIN partners   p ON p.id = lc.partner_id
               LEFT JOIN currencies c ON c.id = lc.currency_id
              WHERE lc.document_id = :d
              ORDER BY lc.id',
            ['d' => $documentId]
        );
    }

    /** Súčet nákladov v domácej mene. */
    public static function total(int $documentId): float
    {
        return (float)DB::val(
            'SELECT COALESCE(SUM(amount * exchange_rate),0) FROM landed_costs WHERE document_id = :d',
            ['d' => $documentId],
            0
        );
    }

    /**
     * Pridá náklad k príjemke a hneď ho rozpustí.
     *
     * @return array{ok:bool,message:string}
     */
    public static function add(int $documentId, array $in, int $userId): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = :d', ['d' => $documentId]);
        if (!$doc) {
            return ['ok' => false, 'message' => 'Doklad neexistuje.'];
        }
        if (!in_array((string)$doc['doc_type'], ['PR', 'VO'], true)) {
            return ['ok' => false, 'message' => 'Súvisiace náklady sa pripočítavajú len k príjemke.'];
        }
        if ((string)$doc['status'] !== 'DRAFT') {
            return ['ok' => false, 'message' =>
                'Náklad sa dá pridať len k nerealizovanej príjemke. '
                . 'Po realizácii by sa ticho menilo už zaúčtované ocenenie.'];
        }

        $amount = round((float)($in['amount'] ?? 0), 2);
        if ($amount <= 0) {
            return ['ok' => false, 'message' => 'Zadajte sumu väčšiu ako nula.'];
        }
        $kind  = in_array((string)($in['kind'] ?? ''), array_keys(self::kinds()), true)
               ? (string)$in['kind'] : 'OTHER';
        $split = in_array((string)($in['split_by'] ?? ''), array_keys(self::splits()), true)
               ? (string)$in['split_by'] : 'VALUE';
        $curId = (int)($in['currency_id'] ?? 0) ?: null;
        $rate  = Money::rate($curId, (string)$doc['doc_date']);

        DB::begin();
        try {
            DB::insert('landed_costs', [
                'company_id'    => (int)$doc['company_id'],
                'document_id'   => $documentId,
                'kind'          => $kind,
                'description'   => mb_substr((string)($in['description'] ?? ''), 0, 120),
                'partner_id'    => (int)($in['partner_id'] ?? 0) ?: null,
                'amount'        => $amount,
                'currency_id'   => $curId,
                'exchange_rate' => $rate,
                'split_by'      => $split,
                'is_applied'    => 0,
                'created_by'    => $userId,
            ]);
            $r = self::apply($documentId);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Náklad sa nepodarilo pridať: ' . $e->getMessage()];
        }

        Audit::log('DOCUMENT', $documentId, 'COST',
                   'Súvisiaci náklad ' . self::kinds()[$kind] . ' ' . fmt_money($amount * $rate),
                   (int)$doc['company_id']);
        return ['ok' => true, 'message' => 'Náklad bol pridaný a rozpustený do ' . $r . ' riadkov.'];
    }

    /** Odoberie náklad a prepočíta rozpustenie. */
    public static function remove(int $costId): array
    {
        /* Bez kontroly firmy sa dal zmazať náklad na cudzom doklade –
           a následné rozpustenie prepísalo jeho jednotkové ceny. */
        $c = DB::one('SELECT * FROM landed_costs WHERE id = :i AND company_id = :co',
                     ['i' => $costId, 'co' => Auth::companyId()]);
        if (!$c) {
            return ['ok' => false, 'message' => 'Náklad neexistuje.'];
        }
        $docId  = (int)$c['document_id'];
        $status = (string)DB::val('SELECT status FROM documents WHERE id = :d', ['d' => $docId], '');
        if ($status !== 'DRAFT') {
            return ['ok' => false, 'message' => 'Z realizovanej príjemky sa náklad odobrať nedá.'];
        }

        DB::begin();
        try {
            DB::q('DELETE FROM landed_costs WHERE id = :i', ['i' => $costId]);
            self::apply($docId);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Nepodarilo sa: ' . $e->getMessage()];
        }
        return ['ok' => true, 'message' => 'Náklad bol odobraný a rozpustenie prepočítané.'];
    }

    /**
     * Rozpustí všetky náklady dokladu medzi jeho riadky.
     *
     * Počíta sa po jednotlivých nákladoch, lebo každý môže mať iný kľúč.
     * Posledný riadok dostane zvyšok po zaokrúhlení, aby sa súčet
     * rozpustených súm presne rovnal sume nákladov – inak by v ocenení
     * ostávali haliere, ktoré by nikdy nikto nenašiel.
     *
     * @return int počet riadkov, do ktorých sa niečo rozpustilo
     */
    public static function apply(int $documentId): int
    {
        $items = DB::all(
            'SELECT di.id, di.quantity, di.line_total, p.weight_kg, p.volume_m3
               FROM document_items di
               JOIN products p ON p.id = di.product_id
              WHERE di.document_id = :d
              ORDER BY di.line_no, di.id',
            ['d' => $documentId]
        );
        if (!$items) {
            return 0;
        }

        $share = array_fill_keys(array_map(static fn($i) => (int)$i['id'], $items), 0.0);
        $costs = DB::all('SELECT * FROM landed_costs WHERE document_id = :d ORDER BY id',
                         ['d' => $documentId]);

        foreach ($costs as $c) {
            $amount = round((float)$c['amount'] * (float)$c['exchange_rate'], 2);
            if ($amount <= 0) {
                continue;
            }

            /* váha každého riadku podľa zvoleného kľúča */
            $w = [];
            foreach ($items as $it) {
                $w[(int)$it['id']] = match ((string)$c['split_by']) {
                    'QUANTITY' => (float)$it['quantity'],
                    'WEIGHT'   => (float)$it['quantity'] * (float)$it['weight_kg'],
                    'VOLUME'   => (float)$it['quantity'] * (float)$it['volume_m3'],
                    default    => (float)$it['line_total'],
                };
            }
            $sum = array_sum($w);

            /* Keď kľúč nedáva zmysel – napríklad doprava podľa hmotnosti,
               ale karty hmotnosť vyplnenú nemajú – rozdelí sa rovným
               dielom. Lepšie než nerozdeliť nič a tváriť sa, že je to
               v poriadku. */
            if ($sum <= 0.0000001) {
                $n = count($items);
                foreach ($items as $it) {
                    $w[(int)$it['id']] = 1.0;
                }
                $sum = (float)$n;
            }

            $done = 0.0;
            $last = (int)$items[count($items) - 1]['id'];
            foreach ($items as $it) {
                $iid = (int)$it['id'];
                if ($iid === $last) {
                    $part = round($amount - $done, 4);   // zvyšok po zaokrúhlení
                } else {
                    $part = round($amount * $w[$iid] / $sum, 4);
                    $done += $part;
                }
                $share[$iid] += $part;
            }
        }

        $touched = 0;
        foreach ($items as $it) {
            $iid = (int)$it['id'];
            $qty = (float)$it['quantity'];
            /* do karty sa ukladá prirážka na jednu mernú jednotku */
            $perUnit = $qty > 0 ? round($share[$iid] / $qty, 4) : 0.0;
            DB::q('UPDATE document_items SET landed_cost = :c WHERE id = :i',
                  ['c' => $perUnit, 'i' => $iid]);
            if ($perUnit > 0) {
                $touched++;
            }
        }
        DB::q('UPDATE landed_costs SET is_applied = 1 WHERE document_id = :d', ['d' => $documentId]);
        return $touched;
    }
}
