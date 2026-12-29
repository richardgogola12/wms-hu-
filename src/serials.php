<?php
declare(strict_types=1);

/**
 * SÉRIOVÉ ČÍSLA
 *
 * Doteraz bolo sériové číslo jedno textové pole na riadku dokladu. To
 * stačí na vytlačenie dodacieho listu a na nič viac: riadok s desiatimi
 * kusmi má desať sériových čísel, nie jedno, a nikto sa nedozvie, kde
 * ktorý kus je ani komu odišiel. Pri reklamácii alebo záruke je to
 * presne tá otázka, ktorú treba vedieť zodpovedať.
 *
 * Preto má každé sériové číslo vlastný záznam (`serial_numbers`), ktorý
 * vie, kde kus je a kam sa pohyboval, a riadky dokladov sa na čísla
 * napájajú cez `document_item_serials`.
 *
 * Kedy sa čo deje:
 *
 *   rozpracovaný doklad  obsluha priraďuje čísla k riadkom
 *   realizácia           skontroluje sa počet a dostupnosť, čísla sa
 *                        presunú (príjem → na sklad, výdaj → odišlo)
 *   storno               pohyb sa vráti presne naopak
 *
 * Prísnosť je zámerne nesymetrická:
 *
 *   – Číslo, ktoré v evidencii je a nie je na sklade (už odišlo, alebo
 *     je na inom sklade), sa vydať NEDÁ. To je skutočná chyba: ten istý
 *     kus by odišiel dvakrát.
 *   – Číslo, ktoré v evidencii nie je, prejde s upozornením. Sledovanie
 *     sa zapína na karte kedykoľvek a na sklade vtedy už tovar leží –
 *     odmietnuť výdaj by znamenalo, že sklad stojí, kým niekto nedoplní
 *     evidenciu spätne.
 */
final class Serials
{
    public static function statuses(): array
    {
        return [
            'IN_STOCK' => 'Na sklade',
            'SHIPPED'  => 'Odišlo',
            'SCRAPPED' => 'Vyradené',
        ];
    }

    public static function statusName(string $s): string
    {
        return self::statuses()[$s] ?? $s;
    }

    public static function statusBadge(string $s): string
    {
        return match ($s) {
            'IN_STOCK' => 'st-posted',
            'SHIPPED'  => 'st-confirmed',
            'SCRAPPED' => 'st-cancelled',
            default    => 'st-draft',
        };
    }

    /** Sleduje sa na tejto karte sériové číslo? */
    public static function tracked(int $productId): bool
    {
        return (int)DB::val('SELECT serial_tracked FROM products WHERE id = :p',
                            ['p' => $productId], 0) === 1;
    }

    /** Čísla priradené k riadku dokladu. */
    public static function forItem(int $itemId): array
    {
        return DB::all(
            'SELECT dis.*, sn.status, sn.warehouse_id, sn.location_id
               FROM document_item_serials dis
               LEFT JOIN serial_numbers sn ON sn.id = dis.serial_id
              WHERE dis.document_item_id = :i
              ORDER BY dis.serial_no',
            ['i' => $itemId]
        );
    }

    /** Čísla celého dokladu, zoskupené podľa riadku. */
    public static function forDocument(int $documentId): array
    {
        $out = [];
        foreach (DB::all(
            'SELECT document_item_id, serial_no FROM document_item_serials
              WHERE document_id = :d ORDER BY serial_no',
            ['d' => $documentId]
        ) as $r) {
            $out[(int)$r['document_item_id']][] = (string)$r['serial_no'];
        }
        return $out;
    }

    /**
     * Priradí čísla k riadku.
     *
     * Vstup je text – obsluha ich nalepí z e-mailu dodávateľa alebo
     * naskenuje jedno za druhým. Oddeľovač je čokoľvek rozumné, aby sa
     * nemusela starať o formát.
     *
     * @return array{ok:bool,message:string,added:int,skipped:array}
     */
    public static function attach(int $itemId, string $input, int $companyId): array
    {
        $item = DB::one(
            'SELECT di.*, d.doc_type, d.status AS doc_status, d.warehouse_id, d.company_id
               FROM document_items di
               JOIN documents d ON d.id = di.document_id
              WHERE di.id = :i',
            ['i' => $itemId]
        );
        if (!$item || (int)$item['company_id'] !== $companyId) {
            return ['ok' => false, 'message' => 'Riadok dokladu neexistuje.',
                    'added' => 0, 'skipped' => []];
        }
        if ((string)$item['doc_status'] !== 'DRAFT') {
            return ['ok' => false, 'message' =>
                'Sériové čísla sa priraďujú na rozpracovanom doklade. '
                . 'Tento je už ' . mb_strtolower(status_name((string)$item['doc_status'])) . '.',
                'added' => 0, 'skipped' => []];
        }

        $list = self::parse($input);
        if (!$list) {
            return ['ok' => false, 'message' => 'Nezadali ste ani jedno sériové číslo.',
                    'added' => 0, 'skipped' => []];
        }

        $qty  = (float)$item['quantity'];
        $have = (int)DB::val('SELECT COUNT(*) FROM document_item_serials WHERE document_item_id = :i',
                             ['i' => $itemId], 0);
        $free = (int)max(0, (int)round($qty) - $have);
        if ($free <= 0) {
            return ['ok' => false, 'message' =>
                'Riadok má ' . fmt_qty($qty) . ' a už toľko čísel aj má. '
                . 'Najprv niektoré odoberte alebo zväčšite množstvo.',
                'added' => 0, 'skipped' => []];
        }

        $added   = 0;
        $skipped = [];
        foreach ($list as $sn) {
            if ($added >= $free) {
                $skipped[] = $sn . ' (viac než množstvo riadku)';
                continue;
            }
            $dup = (int)DB::val('SELECT COUNT(*) FROM document_item_serials
                                  WHERE document_item_id = :i AND serial_no = :s',
                                ['i' => $itemId, 's' => $sn], 0);
            if ($dup > 0) {
                $skipped[] = $sn . ' (na riadku už je)';
                continue;
            }
            $existing = DB::one(
                'SELECT id, status, warehouse_id FROM serial_numbers
                  WHERE company_id = :c AND product_id = :p AND serial_no = :s',
                ['c' => $companyId, 'p' => (int)$item['product_id'], 's' => $sn]
            );

            /* Pri výdaji sa nesmie vydať kus, ktorý už odišiel – to by
               znamenalo, že ten istý výrobok predáme dvakrát. */
            if (doc_type_dir((string)$item['doc_type']) !== 'in' && $existing) {
                if ((string)$existing['status'] === 'SHIPPED') {
                    $skipped[] = $sn . ' (už odišlo zo skladu)';
                    continue;
                }
                if ((string)$existing['status'] === 'SCRAPPED') {
                    $skipped[] = $sn . ' (vyradené)';
                    continue;
                }
                if ((int)$existing['warehouse_id'] !== (int)$item['warehouse_id']) {
                    $skipped[] = $sn . ' (je na inom sklade)';
                    continue;
                }
            }
            /* Pri príjme nesmie pribudnúť kus, ktorý už na sklade je. */
            if (doc_type_dir((string)$item['doc_type']) === 'in'
                && $existing && (string)$existing['status'] === 'IN_STOCK') {
                $skipped[] = $sn . ' (už je na sklade)';
                continue;
            }

            DB::insert('document_item_serials', [
                'document_id'      => (int)$item['document_id'],
                'document_item_id' => $itemId,
                'serial_id'        => $existing ? (int)$existing['id'] : null,
                'serial_no'        => $sn,
            ]);
            $added++;
        }

        self::syncItemField($itemId);

        $msg = $added > 0
            ? 'Pridaných ' . $added . ' ' . ($added === 1 ? 'sériové číslo' : 'sériových čísel') . '.'
            : 'Nepridalo sa nič.';
        if ($skipped) {
            $msg .= ' Preskočené: ' . implode(', ', array_slice($skipped, 0, 8))
                  . (count($skipped) > 8 ? ' a ďalšie…' : '');
        }
        return ['ok' => $added > 0, 'message' => $msg, 'added' => $added, 'skipped' => $skipped];
    }

    /** Odoberie číslo z riadku. */
    public static function detach(int $itemId, string $serialNo, int $companyId): array
    {
        $st = DB::val(
            'SELECT d.status FROM document_items di
               JOIN documents d ON d.id = di.document_id
              WHERE di.id = :i AND d.company_id = :c',
            ['i' => $itemId, 'c' => $companyId]
        );
        if ($st === null) {
            return ['ok' => false, 'message' => 'Riadok dokladu neexistuje.'];
        }
        if ((string)$st !== 'DRAFT') {
            return ['ok' => false, 'message' =>
                'Na realizovanom doklade sa sériové čísla nemenia. Stornujte ho.'];
        }
        DB::q('DELETE FROM document_item_serials
                WHERE document_item_id = :i AND serial_no = :s',
              ['i' => $itemId, 's' => $serialNo]);
        self::syncItemField($itemId);
        return ['ok' => true, 'message' => 'Číslo odobrané.'];
    }

    /**
     * Rozoberie zadaný text na jednotlivé čísla.
     *
     * Obsluha ich nalepí z e-mailu, z Excelu alebo naskenuje – podľa
     * toho prídu oddelené novým riadkom, čiarkou, bodkočiarkou,
     * tabulátorom alebo medzerou. Formát nie je jej problém.
     */
    public static function parse(string $input): array
    {
        $parts = preg_split('/[\s,;|]+/u', trim($input)) ?: [];
        $out   = [];
        foreach ($parts as $p) {
            $p = mb_substr(trim($p), 0, 60);
            if ($p !== '' && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * Do starého poľa `document_items`.`serial_no` zapíše prehľad.
     *
     * Pole zostáva, pretože z neho číta tlač dokladu aj terminál. Je to
     * len odvodený text – zdrojom pravdy je tabuľka čísel.
     */
    private static function syncItemField(int $itemId): void
    {
        $list = DB::all('SELECT serial_no FROM document_item_serials
                          WHERE document_item_id = :i ORDER BY serial_no',
                        ['i' => $itemId]);
        $txt = implode(', ', array_map(static fn($r) => (string)$r['serial_no'], $list));
        DB::q('UPDATE document_items SET serial_no = :s WHERE id = :i',
              /* stĺpec má 60 znakov – dlhší zoznam sa skráti (úplný je v tabuľke čísel) */
              ['s' => mb_strlen($txt) > 60 ? mb_substr($txt, 0, 59) . '…' : $txt, 'i' => $itemId]);
    }

    /**
     * Kontrola pred realizáciou dokladu.
     *
     * Vracia chyby (realizácia sa zastaví) a upozornenia (prejde).
     *
     * @return array{errors:array<int,string>,warnings:array<int,string>}
     */
    public static function validateDocument(int $documentId): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = :d', ['d' => $documentId]);
        if (!$doc) {
            return ['errors' => [], 'warnings' => []];
        }
        $dir = doc_type_dir((string)$doc['doc_type']);
        $errors = $warnings = [];

        $items = DB::all(
            'SELECT di.id, di.product_id, di.quantity, p.code AS product_code,
                    p.name AS product_name, p.serial_tracked
               FROM document_items di
               JOIN products p ON p.id = di.product_id
              WHERE di.document_id = :d',
            ['d' => $documentId]
        );

        foreach ($items as $it) {
            if ((int)$it['serial_tracked'] !== 1) {
                continue;
            }
            $need = (int)round((float)$it['quantity']);
            $list = DB::all('SELECT serial_no, serial_id FROM document_item_serials
                              WHERE document_item_id = :i', ['i' => (int)$it['id']]);
            $have = count($list);

            if ($have !== $need) {
                $errors[] = (string)$it['product_code'] . ': riadok má ' . $need . ' '
                    . zaznamy($need) . ', sériových čísel je ' . $have
                    . '. Doplňte ich alebo opravte množstvo.';
                continue;
            }

            if ($dir === 'in') {
                continue;
            }

            /* Výdaj: čo v evidencii je, musí byť na sklade. */
            foreach ($list as $l) {
                $sn = (string)$l['serial_no'];
                $row = DB::one(
                    'SELECT status, warehouse_id FROM serial_numbers
                      WHERE company_id = :c AND product_id = :p AND serial_no = :s',
                    ['c' => (int)$doc['company_id'], 'p' => (int)$it['product_id'], 's' => $sn]
                );
                if (!$row) {
                    $warnings[] = (string)$it['product_code'] . ': číslo ' . $sn
                        . ' nie je v evidencii – jeho príjem nebol zapísaný.';
                    continue;
                }
                if ((string)$row['status'] !== 'IN_STOCK') {
                    $errors[] = (string)$it['product_code'] . ': číslo ' . $sn . ' je '
                        . mb_strtolower(self::statusName((string)$row['status']))
                        . ' – vydať sa nedá.';
                } elseif ((int)$row['warehouse_id'] !== (int)$doc['warehouse_id']) {
                    $errors[] = (string)$it['product_code'] . ': číslo ' . $sn
                        . ' je na inom sklade.';
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Zapíše pohyb sériových čísel po realizácii dokladu.
     *
     * Beží v tej istej transakcii ako pohyb zásoby, takže sa evidencia
     * čísel nemôže rozísť so stavom skladu.
     */
    public static function applyDocument(int $documentId, int $userId): void
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = :d', ['d' => $documentId]);
        if (!$doc) {
            return;
        }
        $dir  = doc_type_dir((string)$doc['doc_type']);
        $cid  = (int)$doc['company_id'];
        $date = (string)$doc['doc_date'];

        $rows = DB::all(
            'SELECT dis.id, dis.serial_no, dis.document_item_id,
                    di.product_id, di.location_id, di.batch_no,
                    di.target_location_id
               FROM document_item_serials dis
               JOIN document_items di ON di.id = dis.document_item_id
              WHERE dis.document_id = :d',
            ['d' => $documentId]
        );
        if (!$rows) {
            return;
        }

        $targetWh = (int)($doc['target_warehouse_id'] ?? 0);

        foreach ($rows as $r) {
            $sn  = (string)$r['serial_no'];
            $pid = (int)$r['product_id'];
            $cur = DB::one(
                'SELECT * FROM serial_numbers
                  WHERE company_id = :c AND product_id = :p AND serial_no = :s',
                ['c' => $cid, 'p' => $pid, 's' => $sn]
            );

            if ($dir === 'in') {
                $data = [
                    'status'         => 'IN_STOCK',
                    'warehouse_id'   => (int)$doc['warehouse_id'],
                    'location_id'    => (int)$r['location_id'],
                    'batch_no'       => (string)$r['batch_no'],
                    'in_document_id' => $documentId,
                    'in_date'        => $date,
                    'out_document_id' => null,
                    'out_date'       => null,
                ];
                if ($cur) {
                    DB::q('UPDATE serial_numbers SET status = :status, warehouse_id = :warehouse_id,
                                  location_id = :location_id, batch_no = :batch_no,
                                  in_document_id = :in_document_id, in_date = :in_date,
                                  out_document_id = :out_document_id, out_date = :out_date,
                                  updated_at = NOW()
                            WHERE id = :id',
                          $data + ['id' => (int)$cur['id']]);
                    $serialId = (int)$cur['id'];
                } else {
                    $serialId = DB::insert('serial_numbers', $data + [
                        'company_id' => $cid,
                        'product_id' => $pid,
                        'serial_no'  => $sn,
                        'created_by' => $userId,
                    ]);
                }
            } elseif ($dir === 'transfer') {
                /* Prevodka: kus zostáva náš, len je inde. */
                $data = [
                    'warehouse_id' => $targetWh > 0 ? $targetWh : (int)$doc['warehouse_id'],
                    'location_id'  => (int)($r['target_location_id'] ?? 0),
                ];
                if ($cur) {
                    DB::q('UPDATE serial_numbers SET warehouse_id = :warehouse_id,
                                  location_id = :location_id, updated_at = NOW()
                            WHERE id = :id',
                          $data + ['id' => (int)$cur['id']]);
                    $serialId = (int)$cur['id'];
                } else {
                    $serialId = DB::insert('serial_numbers', $data + [
                        'company_id' => $cid, 'product_id' => $pid, 'serial_no' => $sn,
                        'status' => 'IN_STOCK', 'in_document_id' => $documentId,
                        'in_date' => $date, 'created_by' => $userId,
                    ]);
                }
            } else {
                $data = [
                    'status'          => 'SHIPPED',
                    'location_id'     => 0,
                    'out_document_id' => $documentId,
                    'out_date'        => $date,
                ];
                if ($cur) {
                    DB::q('UPDATE serial_numbers SET status = :status, location_id = :location_id,
                                  out_document_id = :out_document_id, out_date = :out_date,
                                  updated_at = NOW()
                            WHERE id = :id',
                          $data + ['id' => (int)$cur['id']]);
                    $serialId = (int)$cur['id'];
                } else {
                    /* Číslo, ktorého príjem nikto nezapísal – zaevidujeme
                       ho aspoň teraz, aby bolo vidieť, že odišlo. */
                    $serialId = DB::insert('serial_numbers', $data + [
                        'company_id'   => $cid,
                        'product_id'   => $pid,
                        'serial_no'    => $sn,
                        'warehouse_id' => (int)$doc['warehouse_id'],
                        'batch_no'     => (string)$r['batch_no'],
                        'created_by'   => $userId,
                    ]);
                }
            }

            DB::q('UPDATE document_item_serials SET serial_id = :s WHERE id = :i',
                  ['s' => $serialId, 'i' => (int)$r['id']]);
        }
    }

    /**
     * Vráti pohyb sériových čísel po stornovaní dokladu.
     *
     * Príjem sa vracia tak, že kus prestane byť na sklade; výdaj tak, že
     * sa vráti tam, odkiaľ odišiel. Nič sa nemaže – história musí
     * zostať čitateľná.
     */
    public static function revertDocument(int $documentId): void
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = :d', ['d' => $documentId]);
        if (!$doc) {
            return;
        }
        $dir = doc_type_dir((string)$doc['doc_type']);

        if ($dir === 'in') {
            /* Kus prišiel týmto dokladom – po storne na sklade nie je. */
            DB::q("UPDATE serial_numbers
                      SET status = 'SHIPPED', location_id = 0,
                          out_document_id = :d, out_date = CURDATE(), updated_at = NOW()
                    WHERE in_document_id = :d2 AND status = 'IN_STOCK'",
                  ['d' => $documentId, 'd2' => $documentId]);
        } elseif ($dir === 'out') {
            DB::q("UPDATE serial_numbers sn
                      JOIN document_item_serials dis ON dis.serial_id = sn.id
                      JOIN document_items di ON di.id = dis.document_item_id
                       SET sn.status = 'IN_STOCK', sn.location_id = di.location_id,
                           sn.out_document_id = NULL, sn.out_date = NULL,
                           sn.updated_at = NOW()
                     WHERE dis.document_id = :d AND sn.out_document_id = :d2",
                  ['d' => $documentId, 'd2' => $documentId]);
        } elseif ($dir === 'transfer') {
            /* Prevodka kus iba presunula, takže storno ho musí vrátiť
               na pôvodný sklad a lokáciu – teda na tie z riadku dokladu.
               Kedysi sa pre tento smer nerobilo nič: zásoba sa vrátila
               do zdrojového skladu, ale kus zostal evidovaný v cieľovom.
               Z A sa nedal vydať (podľa evidencie je v B) ani z B (podľa
               zásoby tam nie je) – bol trvalo zablokovaný. */
            DB::q("UPDATE serial_numbers sn
                      JOIN document_item_serials dis ON dis.serial_id = sn.id
                      JOIN document_items di ON di.id = dis.document_item_id
                      JOIN documents d ON d.id = di.document_id
                       SET sn.warehouse_id = d.warehouse_id,
                           sn.location_id  = di.location_id,
                           sn.status       = 'IN_STOCK',
                           sn.updated_at   = NOW()
                     WHERE dis.document_id = :d",
                  ['d' => $documentId]);
        }
    }

    /** Kde je kus a čo sa s ním stalo. */
    public static function history(int $companyId, string $serialNo): array
    {
        return DB::all(
            'SELECT sn.*, p.code AS product_code, p.name AS product_name,
                    w.code AS warehouse_code, l.code AS location_code,
                    di.number AS in_number, dout.number AS out_number,
                    di.doc_date AS in_doc_date, dout.doc_date AS out_doc_date
               FROM serial_numbers sn
               JOIN products p ON p.id = sn.product_id
               LEFT JOIN warehouses w ON w.id = sn.warehouse_id
               LEFT JOIN locations  l ON l.id = sn.location_id
               LEFT JOIN documents di   ON di.id = sn.in_document_id
               LEFT JOIN documents dout ON dout.id = sn.out_document_id
              WHERE sn.company_id = :c AND sn.serial_no = :s
              ORDER BY sn.id',
            ['c' => $companyId, 's' => $serialNo]
        );
    }

    /** Všetky doklady, na ktorých sa číslo objavilo. */
    public static function documents(int $companyId, string $serialNo): array
    {
        return DB::all(
            'SELECT d.id, d.doc_type, d.number, d.doc_date, d.status,
                    pt.name AS partner_name, p.code AS product_code
               FROM document_item_serials dis
               JOIN documents d ON d.id = dis.document_id
               JOIN document_items di ON di.id = dis.document_item_id
               JOIN products p ON p.id = di.product_id
               LEFT JOIN partners pt ON pt.id = d.partner_id
              WHERE d.company_id = :c AND dis.serial_no = :s
              ORDER BY d.doc_date, d.id',
            ['c' => $companyId, 's' => $serialNo]
        );
    }

    /** Vyradenie kusa z evidencie (nie zo zásoby – tú rieši doklad). */
    public static function scrap(int $serialId, int $userId, string $note = ''): array
    {
        /* Bez kontroly firmy sa dala zošrotovať evidencia sériových
           čísel ktorejkoľvek spoločnosti v systéme. */
        $sn = DB::one('SELECT * FROM serial_numbers WHERE id = :i AND company_id = :c',
                      ['i' => $serialId, 'c' => Auth::companyId()]);
        if (!$sn) {
            return ['ok' => false, 'message' => 'Sériové číslo neexistuje.'];
        }
        DB::q("UPDATE serial_numbers SET status = 'SCRAPPED', location_id = 0,
                      note = :n, updated_at = NOW() WHERE id = :i",
              ['n' => mb_substr($note, 0, 200), 'i' => $serialId]);
        Audit::log('SERIAL', $serialId, 'SCRAP',
                   'Vyradené ' . (string)$sn['serial_no'] . ($note !== '' ? ' – ' . $note : ''),
                   (int)$sn['company_id']);
        return ['ok' => true, 'message' => 'Kus je označený ako vyradený.'];
    }
}
