<?php
declare(strict_types=1);

/**
 * OCHRANA OSOBNÝCH ÚDAJOV – žiadosti dotknutých osôb (GDPR čl. 15, 17, 20)
 *
 *   export     – všetko, čo o osobe systém vie, v čitateľnom súbore JSON
 *   anonymizácia – osobné údaje sa nahradia neutrálnym textom; doklady,
 *                  pohyby a auditné záznamy zostanú (účtovníctvo, sklad)
 *
 * Používateľa smie spracovať správca systému vždy, správca firmy len
 * vtedy, keď používateľ patrí výlučne do jeho firmy a nie je správca
 * systému. Partner patrí vždy jednej firme.
 */
final class Privacy
{
    /** Lehota uchovania účtovných záznamov (zákon č. 431/2002 Z. z., § 35). */
    public const RETENTION_YEARS = 10;

    /* ============================ POUŽÍVATELIA ============================ */

    /** Smie prihlásený používateľ spracovať žiadosť tohto používateľa? Vráti dôvod odmietnutia alebo ''. */
    public static function userDenied(int $userId): string
    {
        $u = DB::one('SELECT id, is_superadmin FROM users WHERE id = :u', ['u' => $userId]);
        if (!$u) {
            return 'Používateľ neexistuje.';
        }
        if (Auth::isSuperadmin()) {
            return '';
        }
        if (!Auth::can('admin.users')) {
            return 'Na túto akciu nemáte oprávnenie.';
        }
        if ((int)$u['is_superadmin'] === 1) {
            return 'Správcu systému môže spracovať len správca systému.';
        }
        $mine = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                             ['u' => $userId, 'c' => Auth::companyId()], 0);
        $other = (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id <> :c',
                              ['u' => $userId, 'c' => Auth::companyId()], 0);
        if ($mine === 0) {
            return 'Používateľ nepatrí do vašej spoločnosti.';
        }
        if ($other > 0) {
            return 'Používateľ pracuje aj pre inú spoločnosť – žiadosť vybaví správca systému.';
        }
        return '';
    }

    public static function userExport(int $userId): array
    {
        $u = DB::one('SELECT id, username, email, full_name, phone, is_active, is_superadmin,
                             last_login_at, created_at, updated_at
                        FROM users WHERE id = :u', ['u' => $userId]);
        $companies = DB::all(
            'SELECT c.name AS spolocnost, r.name AS rola, uc.created_at AS pridany,
                    uc.restrict_warehouses AS obmedzene_sklady
               FROM user_companies uc
               JOIN companies c ON c.id = uc.company_id
               JOIN roles r ON r.id = uc.role_id
              WHERE uc.user_id = :u ORDER BY c.name', ['u' => $userId]);
        $warehouses = DB::all(
            'SELECT c.name AS spolocnost, w.code AS sklad, w.name AS nazov
               FROM user_warehouses uw
               JOIN warehouses w ON w.id = uw.warehouse_id
               JOIN companies c ON c.id = uw.company_id
              WHERE uw.user_id = :u ORDER BY c.name, w.code', ['u' => $userId]);
        $sessions = Sessions::ready() ? DB::all(
            "SELECT kind AS druh, ip_address AS ip, user_agent AS prehliadac, created_at AS prihlasenie,
                    last_seen_at AS naposledy, revoked_at AS odhlasene
               FROM user_sessions WHERE user_id = :u ORDER BY created_at DESC", ['u' => $userId]) : [];
        $audit = DB::all(
            'SELECT a.created_at AS cas, c.name AS spolocnost, a.entity_type AS objekt, a.entity_id AS id,
                    a.action AS akcia, a.description AS popis, a.ip_address AS ip, a.user_agent AS prehliadac
               FROM audit_log a LEFT JOIN companies c ON c.id = a.company_id
              WHERE a.user_id = :u ORDER BY a.id', ['u' => $userId]);
        $logins = $u ? DB::all(
            'SELECT created_at AS cas, ip_address AS ip, success AS uspech FROM login_attempts
              WHERE login IN (:a, :b) ORDER BY id DESC',
            ['a' => (string)$u['username'], 'b' => (string)$u['email']]) : [];
        $docs = DB::all(
            'SELECT c.name AS spolocnost, COUNT(*) AS pocet_dokladov
               FROM documents d JOIN companies c ON c.id = d.company_id
              WHERE d.created_by = :u GROUP BY c.name', ['u' => $userId]);

        return [
            'vytvorene'      => date('c'),
            'system'         => app_name(),
            'poznamka'       => 'Heslo sa neukladá – systém má len jeho jednosmerný odtlačok, ktorý sa neexportuje.',
            'pouzivatel'     => $u,
            'spolocnosti'    => $companies,
            'pridelene_sklady' => $warehouses,
            'prihlasenia_zariadeni' => $sessions,
            'pokusy_o_prihlasenie_7_dni' => $logins,
            'vytvorene_doklady' => $docs,
            'auditny_dennik' => $audit,
        ];
    }

    /**
     * Anonymizuje používateľa. Účet sa zablokuje, prihlásenia ukončia,
     * meno, e-mail a telefón nahradia; IP adresy a prehliadače z denníka
     * zmiznú. Kto čo v systéme urobil, zostane – už pod neutrálnym menom.
     */
    public static function userAnonymize(int $userId): void
    {
        if ($userId === Auth::id()) {
            throw new RuntimeException('Samého seba anonymizovať nemôžete.');
        }
        $u = DB::one('SELECT username, email, is_superadmin FROM users WHERE id = :u', ['u' => $userId]);
        if (!$u) {
            throw new RuntimeException('Používateľ neexistuje.');
        }
        if ((int)$u['is_superadmin'] === 1
            && (int)DB::val('SELECT COUNT(*) FROM users WHERE is_superadmin = 1 AND is_active = 1 AND id <> :u',
                            ['u' => $userId], 0) === 0) {
            throw new RuntimeException('Je to posledný aktívny správca systému – najprv určte iného.');
        }
        $anon = 'anonym-' . $userId;
        DB::begin();
        try {
            DB::q('DELETE FROM login_attempts WHERE login IN (:a, :b)',
                  ['a' => (string)$u['username'], 'b' => (string)$u['email']]);
            DB::q("UPDATE users SET username = :n, email = :e, full_name = 'Anonymizovaný používateľ',
                          phone = NULL, password_hash = :p, is_active = 0, is_superadmin = 0,
                          failed_logins = 0, locked_until = NULL, updated_at = NOW()
                    WHERE id = :u",
                  ['n' => $anon, 'e' => $anon . '@anonym.invalid',
                   'p' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'u' => $userId]);
            DB::q("UPDATE audit_log SET username = :n, ip_address = '', user_agent = '' WHERE user_id = :u",
                  ['n' => $anon, 'u' => $userId]);
            DB::q('DELETE FROM password_resets WHERE user_id = :u', ['u' => $userId]);
            DB::q('DELETE FROM user_settings WHERE user_id = :u', ['u' => $userId]);
            if (Sessions::ready()) {
                DB::q('DELETE FROM user_sessions WHERE user_id = :u', ['u' => $userId]);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
        Audit::log('USER', $userId, 'ANONYMIZE', 'Osobné údaje používateľa anonymizované (žiadosť dotknutej osoby)');
    }

    /* ============================== PARTNERI ============================== */

    public static function partnerExport(int $partnerId): ?array
    {
        $p = DB::one('SELECT id, code, name, partner_type, ico, dic, ic_dph, street, city, zip, country,
                             email, phone, contact_person, note, is_active, created_at
                        FROM partners WHERE id = :i AND company_id = :c',
                     ['i' => $partnerId, 'c' => Auth::companyId()]);
        if (!$p) {
            return null;
        }
        $docs = DB::all(
            'SELECT doc_type AS typ, number AS cislo, doc_date AS datum, status AS stav, total_value AS hodnota
               FROM documents WHERE partner_id = :i AND company_id = :c ORDER BY doc_date, id',
            ['i' => $partnerId, 'c' => Auth::companyId()]);
        $orders = DB::all(
            'SELECT order_type AS typ, number AS cislo, order_date AS datum, status AS stav,
                    delivery_address AS dodacia_adresa, total_value AS hodnota
               FROM orders WHERE partner_id = :i AND company_id = :c ORDER BY order_date, id',
            ['i' => $partnerId, 'c' => Auth::companyId()]);
        return [
            'vytvorene' => date('c'),
            'system'    => app_name(),
            'spolocnost'=> (string)($_SESSION['company_name'] ?? ''),
            'partner'   => $p,
            'doklady'   => $docs,
            'objednavky'=> $orders,
        ];
    }

    /** Má partner doklady, ktoré treba ešte uchovávať (posledných 10 rokov)? */
    public static function partnerHasRetainedDocs(int $partnerId): bool
    {
        $c = ['i' => $partnerId, 'c' => Auth::companyId()];
        $y = self::RETENTION_YEARS;
        return (int)DB::val("SELECT COUNT(*) FROM documents WHERE partner_id = :i AND company_id = :c
                              AND doc_date >= DATE_SUB(CURDATE(), INTERVAL $y YEAR)", $c, 0) > 0
            || (int)DB::val("SELECT COUNT(*) FROM orders WHERE partner_id = :i AND company_id = :c
                              AND order_date >= DATE_SUB(CURDATE(), INTERVAL $y YEAR)", $c, 0) > 0;
    }

    /**
     * Anonymizuje partnera. Kontakty (osoba, e-mail, telefón, poznámka,
     * dodacie adresy) sa vymažú vždy. Názov, adresa a IČO len vtedy, keď
     * partner nemá doklady z posledných 10 rokov – tie zákon prikazuje
     * uchovať a doklad bez odberateľa by stratil zmysel.
     * Vráti 'full' alebo 'contacts'.
     */
    public static function partnerAnonymize(int $partnerId): string
    {
        $c = ['i' => $partnerId, 'c' => Auth::companyId()];
        if (!(int)DB::val('SELECT COUNT(*) FROM partners WHERE id = :i AND company_id = :c', $c, 0)) {
            throw new RuntimeException('Partner neexistuje.');
        }
        $full = !self::partnerHasRetainedDocs($partnerId);
        DB::begin();
        try {
            DB::q("UPDATE partners SET contact_person = NULL, email = NULL, phone = NULL, note = NULL
                    WHERE id = :i AND company_id = :c", $c);
            DB::q("UPDATE orders SET delivery_address = '' WHERE partner_id = :i AND company_id = :c", $c);
            if ($full) {
                DB::q("UPDATE partners SET name = CONCAT('Anonymizovaný partner ', id), ico = NULL, dic = NULL,
                              ic_dph = NULL, street = NULL, city = NULL, zip = NULL, is_active = 0
                        WHERE id = :i AND company_id = :c", $c);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
        Audit::log('PARTNER', $partnerId, 'ANONYMIZE', $full
            ? 'Osobné údaje partnera anonymizované'
            : 'Kontaktné údaje partnera vymazané (doklady sa ešte musia uchovávať)');
        return $full ? 'full' : 'contacts';
    }

    /** Pošle pole ako stiahnuteľný súbor JSON. */
    public static function download(string $name, array $data): never
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $json;
        exit;
    }
}
