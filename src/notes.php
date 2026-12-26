<?php
declare(strict_types=1);

/**
 * Prílohy a komentáre k čomukoľvek.
 *
 * Doklad, skladová karta, partner aj objednávka potrebujú to isté:
 * prilepiť k sebe súbor (dodací list od dopravcu, atest, foto poškodenia)
 * a nechať odkaz kolegovi. Preto jeden modul a dvojica `entity` +
 * `entity_id` namiesto štyroch takmer rovnakých tabuliek.
 *
 * Súbory sa ukladajú do `storage/attachments` pod náhodným menom.
 * Pôvodný názov zostáva v databáze – do priečinka sa nikdy nedostane
 * meno, ktoré zadal používateľ, takže ho nemá ako zneužiť na vybočenie
 * z priečinka ani na podstrčenie spustiteľného súboru.
 */
final class Notes
{
    /** Entity, ku ktorým sa dá niečo pripnúť. */
    public const ENTITIES = ['DOCUMENT', 'PRODUCT', 'PARTNER', 'ORDER', 'SALESORDER', 'INVENTORY'];

    /** Čo sa smie nahrať. Zoznam je zámerne krátky. */
    private const ALLOWED = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'txt'  => 'text/plain',
        'csv'  => 'text/csv',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xls'  => 'application/vnd.ms-excel',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc'  => 'application/msword',
        'zip'  => 'application/zip',
        'xml'  => 'application/xml',
    ];

    /** Najväčší prijímaný súbor. */
    private const MAX_BYTES = 10 * 1024 * 1024;

    /** Priečinok s prílohami. */
    public static function dir(): string
    {
        return dirname(__DIR__) . '/storage/attachments';
    }

    /** Overí, že entita je jedna z tých, s ktorými pracujeme. */
    private static function entity(string $e): string
    {
        $e = strtoupper(trim($e));
        if (!in_array($e, self::ENTITIES, true)) {
            throw new RuntimeException('Neznámy typ záznamu pre prílohu.');
        }
        return $e;
    }

    /* ==================================================================
     * PRÍLOHY
     * ================================================================== */

    /** @return array<int,array> */
    public static function attachments(string $entity, int $entityId): array
    {
        return DB::all(
            'SELECT a.*, u.full_name AS author
               FROM attachments a
               LEFT JOIN users u ON u.id = a.created_by
              WHERE a.company_id = :c AND a.entity = :e AND a.entity_id = :i
              ORDER BY a.id DESC',
            ['c' => Auth::companyId(), 'e' => self::entity($entity), 'i' => $entityId]
        );
    }

    /**
     * Uloží nahraný súbor.
     *
     * @param array $file jeden prvok z $_FILES
     * @return array{ok:bool,message:string}
     */
    public static function addFile(string $entity, int $entityId, array $file, string $note = ''): array
    {
        $entity = self::entity($entity);

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok' => false, 'message' => 'Nebol vybraný žiadny súbor.'];
        }
        if (($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'message' => match ((int)$file['error']) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
                    'Súbor je väčší, než server dovolí nahrať.',
                UPLOAD_ERR_PARTIAL => 'Prenos súboru sa prerušil, skúste znova.',
                default            => 'Súbor sa nepodarilo nahrať.',
            }];
        }

        $size = (int)($file['size'] ?? 0);
        if ($size <= 0) {
            return ['ok' => false, 'message' => 'Súbor je prázdny.'];
        }
        if ($size > self::MAX_BYTES) {
            return ['ok' => false, 'message' =>
                'Súbor má ' . self::human($size) . ', povolené je najviac '
                . self::human(self::MAX_BYTES) . '.'];
        }

        $orig = (string)($file['name'] ?? 'subor');
        $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED[$ext])) {
            return ['ok' => false, 'message' =>
                'Prípona .' . h($ext) . ' sa nahrať nedá. Povolené sú: '
                . implode(', ', array_keys(self::ALLOWED)) . '.'];
        }

        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return ['ok' => false, 'message' =>
                'Priečinok na prílohy sa nedá vytvoriť. Skontrolujte práva na storage/.'];
        }

        $stored = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $target = $dir . '/' . $stored;

        /* len skutočne nahraný súbor – nikdy nie ľubovoľná cesta na serveri */
        $moved = is_uploaded_file((string)$file['tmp_name'])
            && @move_uploaded_file((string)$file['tmp_name'], $target);
        if (!$moved) {
            return ['ok' => false, 'message' => 'Súbor sa nepodarilo uložiť na disk.'];
        }
        @chmod($target, 0640);

        DB::insert('attachments', [
            'company_id'  => Auth::companyId(),
            'entity'      => $entity,
            'entity_id'   => $entityId,
            'file_name'   => mb_substr($orig, 0, 200),
            'stored_name' => $stored,
            'mime_type'   => self::ALLOWED[$ext],
            'size_bytes'  => $size,
            'note'        => mb_substr($note, 0, 200),
            'created_by'  => Auth::id(),
        ]);

        Audit::log($entity, $entityId, 'ATTACH', 'Priložený súbor ' . $orig);
        return ['ok' => true, 'message' => 'Súbor <b>' . h($orig) . '</b> bol priložený.'];
    }

    /** Zmaže prílohu aj jej súbor. */
    public static function removeFile(int $attachmentId): array
    {
        $a = DB::one('SELECT * FROM attachments WHERE id = :i AND company_id = :c',
                     ['i' => $attachmentId, 'c' => Auth::companyId()]);
        if (!$a) {
            return ['ok' => false, 'message' => 'Príloha sa nenašla.'];
        }
        $path = self::dir() . '/' . basename((string)$a['stored_name']);
        DB::q('DELETE FROM attachments WHERE id = :i', ['i' => $attachmentId]);
        if (is_file($path)) {
            @unlink($path);
        }
        Audit::log((string)$a['entity'], (int)$a['entity_id'], 'DETACH',
                   'Odobraná príloha ' . $a['file_name']);
        return ['ok' => true, 'message' => 'Príloha bola odobraná.'];
    }

    /**
     * Pošle súbor prehliadaču.
     *
     * Vždy ako príloha na stiahnutie a s `nosniff` – nahraté HTML či SVG
     * sa tak nikdy nespustí v kontexte aplikácie.
     */
    public static function send(int $attachmentId): never
    {
        $a = DB::one('SELECT * FROM attachments WHERE id = :i AND company_id = :c',
                     ['i' => $attachmentId, 'c' => Auth::companyId()]);
        if (!$a) {
            http_response_code(404);
            exit('Príloha sa nenašla.');
        }
        $path = self::dir() . '/' . basename((string)$a['stored_name']);
        if (!is_file($path)) {
            http_response_code(404);
            exit('Súbor prílohy na disku chýba.');
        }

        header('Content-Type: ' . (string)$a['mime_type']);
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . (string)filesize($path));
        /* meno bez riadiacich znakov a úvodzoviek; diakritika cez filename* */
        $fn = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '_', (string)$a['file_name']) ?: 'priloha';
        header('Content-Disposition: attachment; filename="' . (preg_replace('/[^\x20-\x7E]/', '_', $fn) ?: 'priloha')
             . '"; filename*=UTF-8\'\'' . rawurlencode($fn));
        header("Content-Security-Policy: default-src 'none'; sandbox");
        readfile($path);
        exit;
    }

    /** Veľkosť súboru po ľudsky. */
    public static function human(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 0, ',', ' ') . ' kB';
        }
        return number_format($bytes / 1048576, 1, ',', ' ') . ' MB';
    }

    /** Ikona podľa typu súboru. */
    public static function icon(string $mime): string
    {
        return match (true) {
            str_contains($mime, 'pdf')        => 'file-pdf',
            str_starts_with($mime, 'image/')  => 'file-image',
            str_contains($mime, 'sheet'),
            str_contains($mime, 'excel'),
            str_contains($mime, 'csv')        => 'file-excel',
            str_contains($mime, 'word')       => 'file-word',
            str_contains($mime, 'zip')        => 'file-zipper',
            default                           => 'file-lines',
        };
    }

    /* ==================================================================
     * KOMENTÁRE
     * ================================================================== */

    /** @return array<int,array> */
    public static function comments(string $entity, int $entityId): array
    {
        return DB::all(
            'SELECT c.*, u.full_name AS author
               FROM comments c
               LEFT JOIN users u ON u.id = c.created_by
              WHERE c.company_id = :co AND c.entity = :e AND c.entity_id = :i
              ORDER BY c.is_pinned DESC, c.id DESC',
            ['co' => Auth::companyId(), 'e' => self::entity($entity), 'i' => $entityId]
        );
    }

    /** Počet komentárov – na odznak v záhlaví. */
    public static function commentCount(string $entity, int $entityId): int
    {
        return (int)DB::val(
            'SELECT COUNT(*) FROM comments WHERE company_id = :co AND entity = :e AND entity_id = :i',
            ['co' => Auth::companyId(), 'e' => self::entity($entity), 'i' => $entityId],
            0
        );
    }

    /** Pridá komentár. */
    public static function addComment(string $entity, int $entityId, string $body, bool $pinned = false): array
    {
        $body = trim($body);
        if ($body === '') {
            return ['ok' => false, 'message' => 'Komentár je prázdny.'];
        }
        DB::insert('comments', [
            'company_id' => Auth::companyId(),
            'entity'     => self::entity($entity),
            'entity_id'  => $entityId,
            'body'       => mb_substr($body, 0, 4000),
            'is_pinned'  => $pinned ? 1 : 0,
            'created_by' => Auth::id(),
        ]);
        return ['ok' => true, 'message' => 'Komentár bol pridaný.'];
    }

    /** Zmaže komentár. Cudzí smie zmazať len ten, kto má právo na úpravu. */
    public static function removeComment(int $commentId): array
    {
        $c = DB::one('SELECT * FROM comments WHERE id = :i AND company_id = :co',
                     ['i' => $commentId, 'co' => Auth::companyId()]);
        if (!$c) {
            return ['ok' => false, 'message' => 'Komentár sa nenašiel.'];
        }
        if ((int)$c['created_by'] !== Auth::id() && !Auth::can('attach.edit')) {
            return ['ok' => false, 'message' => 'Cudzí komentár mazať nemôžete.'];
        }
        DB::q('DELETE FROM comments WHERE id = :i', ['i' => $commentId]);
        return ['ok' => true, 'message' => 'Komentár bol zmazaný.'];
    }

    /** Prepne pripnutie komentára navrch. */
    public static function pinComment(int $commentId): void
    {
        DB::q('UPDATE comments SET is_pinned = 1 - is_pinned WHERE id = :i AND company_id = :co',
              ['i' => $commentId, 'co' => Auth::companyId()]);
    }
}
