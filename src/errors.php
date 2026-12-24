<?php
declare(strict_types=1);

/**
 * ZÁZNAM CHÝB APLIKÁCIE
 *
 * Doteraz chyby končili v logu PHP na serveri. To znamená, že o nich
 * vedel len ten, kto má prístup k serveru – teda nikto z tých, kto so
 * systémom pracuje. Chyba, ktorú obsluha vidí raz za týždeň a zavrie
 * okno, sa nikdy nedostala k nikomu, kto by ju vedel opraviť.
 *
 * Tu sa chyby zapisujú do databázy a zoskupujú: rovnaká chyba na
 * rovnakom mieste je jeden záznam s počítadlom. Inak by jedna chyba
 * v cykle zaplnila tabuľku tisíckami riadkov a to podstatné by sa
 * v nich stratilo.
 *
 * Zapisuje sa aj do logu PHP – keď je rozbitá databáza, je to jediné
 * miesto, kde chyba ešte môže pristáť.
 */
final class AppErrors
{
    /** Koľko znakov výpisu zásobníka sa ukladá. */
    private const TRACE_LIMIT = 4000;

    /** Zapísala sa už v tomto požiadavku chyba? Bráni zacykleniu. */
    private static bool $recording = false;

    /**
     * Zapíše výnimku.
     *
     * Nikdy nevyhodí vlastnú chybu – keby zapisovanie chyby spadlo,
     * používateľ by namiesto hlášky dostal bielu stránku.
     */
    public static function record(Throwable $e, string $page = '', string $kind = 'EXCEPTION'): void
    {
        self::write(
            $kind,
            get_class($e) . ': ' . $e->getMessage(),
            (string)$e->getFile(),
            (int)$e->getLine(),
            $e->getTraceAsString(),
            $page
        );
    }

    /**
     * Zapíše chybu, ktorú kód zachytil a pokračoval.
     *
     * Práve tieto sú najzradnejšie: používateľ nič nevidí, systém ide
     * ďalej a niečo sa potichu neurobilo.
     */
    public static function note(string $message, string $where = '', string $kind = 'WARNING'): void
    {
        self::write($kind, $message, $where, 0, '', $_GET['p'] ?? '');
    }

    private static function write(string $kind, string $message, string $file,
                                   int $line, string $trace, string $page): void
    {
        /* Do logu servera vždy – aj keď zápis do databázy neprejde. */
        error_log('[WMS] ' . $message . ($file !== '' ? ' @ ' . $file . ':' . $line : ''));

        if (self::$recording) {
            return;
        }
        self::$recording = true;

        /* Rozpracovanú transakciu treba zahodiť ešte pred zápisom.
           Inak by sa záznam o chybe zapísal do tej istej transakcie,
           ktorá sa o chvíľu odroluje – a chyba by zmizla bez stopy
           práve vtedy, keď je najviac potrebná. */
        DB::abortAll();

        try {
            $page = (string)($page !== '' ? $page : ($_GET['p'] ?? ''));
            /* Hash určuje, čo je „tá istá chyba". Text chyby obsahuje aj
               premenné hodnoty (čísla dokladov, ID), preto sa z neho
               odstránia – inak by každý doklad vyrobil nový záznam. */
            $norm = preg_replace('/\d+/', '#', $message) ?? $message;
            $hash = substr(hash('sha256', $kind . '|' . $norm . '|' . $file . '|' . $line), 0, 32);

            $exists = DB::one('SELECT id, hit_count FROM app_errors WHERE error_hash = :h', ['h' => $hash]);
            if ($exists) {
                DB::q('UPDATE app_errors
                          SET hit_count = hit_count + 1, last_seen = NOW(),
                              last_message = :m, last_page = :p, last_user_id = :u,
                              is_resolved = 0
                        WHERE id = :i',
                      ['m' => mb_substr($message, 0, 500), 'p' => mb_substr($page, 0, 60),
                       'u' => self::userId(), 'i' => (int)$exists['id']]);
            } else {
                DB::insert('app_errors', [
                    'error_hash'   => $hash,
                    'kind'         => in_array($kind, ['EXCEPTION', 'WARNING', 'DB', 'MAIL'], true)
                                      ? $kind : 'WARNING',
                    'message'      => mb_substr($message, 0, 500),
                    'last_message' => mb_substr($message, 0, 500),
                    'file_path'    => mb_substr($file, 0, 255),
                    'line_no'      => $line,
                    'trace'        => mb_substr($trace, 0, self::TRACE_LIMIT),
                    'last_page'    => mb_substr($page, 0, 60),
                    'company_id'   => self::companyId(),
                    'last_user_id' => self::userId(),
                    'hit_count'    => 1,
                    'is_resolved'  => 0,
                ]);
            }
        } catch (Throwable $ignored) {
            /* Databáza je nedostupná alebo chýba tabuľka – v logu servera
               chyba už je, viac sa tu urobiť nedá. */
        }
        self::$recording = false;
    }

    private static function userId(): ?int
    {
        $id = (int)($_SESSION['user_id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    private static function companyId(): ?int
    {
        $id = (int)($_SESSION['company_id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    /** Koľko nevyriešených chýb pribudlo za posledné hodiny. */
    public static function recentCount(int $hours = 24): int
    {
        try {
            return (int)DB::val(
                'SELECT COUNT(*) FROM app_errors
                  WHERE is_resolved = 0 AND last_seen >= DATE_SUB(NOW(), INTERVAL :h HOUR)',
                ['h' => $hours],
                0
            );
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** Označí chybu ako vyriešenú – vráti sa, až keď sa stane znova. */
    public static function resolve(int $id, int $userId, string $note = ''): bool
    {
        DB::q('UPDATE app_errors SET is_resolved = 1, resolved_by = :u, resolved_at = NOW(),
                      resolve_note = :n
                WHERE id = :i',
              ['u' => $userId, 'n' => mb_substr($note, 0, 200), 'i' => $id]);
        return true;
    }

    /** Zmaže staré vyriešené záznamy. */
    public static function purge(int $days = 90): int
    {
        $st = DB::q('DELETE FROM app_errors
                      WHERE is_resolved = 1 AND last_seen < DATE_SUB(NOW(), INTERVAL :d DAY)',
                    ['d' => $days]);
        return $st->rowCount();
    }

    public static function kindName(string $k): string
    {
        return match ($k) {
            'EXCEPTION' => 'Výnimka',
            'DB'        => 'Databáza',
            'MAIL'      => 'Pošta',
            'WARNING'   => 'Upozornenie',
            default     => $k,
        };
    }
}
