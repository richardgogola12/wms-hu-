<?php
declare(strict_types=1);

final class Audit
{
    public static function log(
        string $entityType,
        int $entityId,
        string $action,
        string $description = '',
        ?int $companyId = null,
        ?int $userId = null,
        string $username = ''
    ): void {
        try {
            DB::insert('audit_log', [
                'company_id'  => $companyId ?? (Auth::companyId() ?: null),
                'user_id'     => $userId ?? (Auth::id() ?: null),
                'username'    => $username !== '' ? $username : (string)($_SESSION['username'] ?? 'system'),
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'action'      => $action,
                'description' => mb_substr($description, 0, 500),
                'ip_address'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
                'user_agent'  => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);
        } catch (Throwable $e) {
            // audit nesmie zhodiť aplikáciu
            error_log('Audit error: ' . $e->getMessage());
        }
    }
}

final class Numbering
{
    /**
     * Vygeneruje nasledujúce číslo dokladu z číselného radu (atomicky, FOR UPDATE).
     * Formát: PREFIX + ROK + poradové číslo doplnené nulami, napr. PR2026-00001
     */
    public static function nextDocumentNumber(int $companyId, int $seriesId): string
    {
        $s = DB::one(
            'SELECT * FROM document_series WHERE id = :id AND company_id = :cid FOR UPDATE',
            ['id' => $seriesId, 'cid' => $companyId]
        );
        if (!$s) {
            throw new RuntimeException('Číselný rad neexistuje alebo nepatrí spoločnosti.');
        }
        $num    = (int)$s['next_number'];
        $number = $s['prefix'] . $s['year_part'] . '-' . str_pad((string)$num, (int)$s['number_length'], '0', STR_PAD_LEFT);

        // ochrana proti kolízii (napr. po ručnom zásahu)
        $guard = 0;
        while (DB::val('SELECT COUNT(*) FROM documents WHERE company_id = :cid AND number = :n', ['cid' => $companyId, 'n' => $number]) > 0) {
            $num++;
            $number = $s['prefix'] . $s['year_part'] . '-' . str_pad((string)$num, (int)$s['number_length'], '0', STR_PAD_LEFT);
            if (++$guard > 1000) {
                throw new RuntimeException('Nepodarilo sa vygenerovať číslo dokladu.');
            }
        }

        DB::q('UPDATE document_series SET next_number = :n WHERE id = :id', ['n' => $num + 1, 'id' => $seriesId]);
        return $number;
    }

    public static function nextInventoryNumber(int $companyId): string
    {
        $year   = (int)date('Y');
        $prefix = 'INV' . $year . '-';
        $last   = DB::val(
            "SELECT number FROM inventories WHERE company_id = :cid AND number LIKE :p ORDER BY number DESC LIMIT 1",
            ['cid' => $companyId, 'p' => $prefix . '%']
        );
        $n = $last ? ((int)substr((string)$last, strlen($prefix)) + 1) : 1;
        return $prefix . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
    }

    /** Predvolený číselný rad pre typ dokladu (ak neexistuje, vytvorí sa). */
    public static function defaultSeriesId(int $companyId, string $docType): int
    {
        $id = DB::val(
            'SELECT id FROM document_series
             WHERE company_id = :cid AND doc_type = :t AND is_active = 1
             ORDER BY is_default DESC, year_part DESC, id ASC LIMIT 1',
            ['cid' => $companyId, 't' => $docType]
        );
        if ($id) {
            return (int)$id;
        }
        $year = (int)date('Y');
        return DB::insert('document_series', [
            'company_id'    => $companyId,
            'doc_type'      => $docType,
            'code'          => $docType . $year,
            'name'          => doc_type_name($docType) . ' ' . $year,
            'prefix'        => $docType,
            'year_part'     => $year,
            'number_length' => 5,
            'next_number'   => 1,
            'is_default'    => 1,
            'is_active'     => 1,
        ]);
    }
}
