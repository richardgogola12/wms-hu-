<?php
declare(strict_types=1);

final class Auth
{
    /* ----------------------------- STAV ----------------------------- */
    public static function check(): bool
    {
        return !empty($_SESSION['uid']);
    }

    public static function id(): int
    {
        return (int)($_SESSION['uid'] ?? 0);
    }

    public static function user(): ?array
    {
        if (!self::check()) {
            return null;
        }
        static $cache = null;
        if ($cache === null || (int)$cache['id'] !== self::id()) {
            $cache = DB::one('SELECT * FROM users WHERE id = :id', ['id' => self::id()]);
        }
        return $cache;
    }

    public static function companyId(): int
    {
        return (int)($_SESSION['company_id'] ?? 0);
    }

    public static function company(): ?array
    {
        if (!self::companyId()) {
            return null;
        }
        static $cache = null;
        if ($cache === null || (int)$cache['id'] !== self::companyId()) {
            $cache = DB::one('SELECT * FROM companies WHERE id = :id', ['id' => self::companyId()]);
        }
        return $cache;
    }

    public static function roleName(): string
    {
        return (string)($_SESSION['role_name'] ?? '');
    }

    /* ----------------------------- LOGIN ----------------------------- */
    /** Po koľkých neúspešných pokusoch sa účet dočasne zablokuje */
    public const MAX_FAILED  = 10;
    /** Na ako dlho (v minútach) */
    public const LOCK_MINUTES = 15;

    /** Koľko neúspešných pokusov z jednej IP za okno tolerujeme */
    public const IP_MAX_FAILS   = 25;
    /** Dĺžka okna v minútach */
    public const IP_WINDOW_MIN  = 15;

    /** Zaznamená pokus o prihlásenie kvôli obmedzeniu podľa IP */
    private static function logAttempt(string $login, bool $success): void
    {
        try {
            DB::insert('login_attempts', [
                'ip_address' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                'login'      => mb_substr($login, 0, 60),
                'success'    => $success ? 1 : 0,
            ]);
            if (random_int(1, 100) === 1) {
                DB::q('DELETE FROM login_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
                Sessions::cleanup();
                /* Ochrana osobných údajov: IP adresa a prehliadač v auditnom
                   denníku slúžia na dohľadanie zneužitia účtu. Po roku sa
                   z neho vymažú – záznam o tom, kto čo zmenil, zostáva. */
                DB::q("UPDATE audit_log SET ip_address = '', user_agent = ''
                       WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 YEAR) AND (ip_address <> '' OR user_agent <> '')");
            }
        } catch (Throwable $e) {
            /* evidencia pokusov nesmie zhodiť prihlasovanie */
        }
    }

    /**
     * Je adresa dočasne zablokovaná pre priveľa neúspešných pokusov?
     * Blokovanie účtu samo o sebe nestačí – útočník môže striedať mená.
     */
    public static function ipBlocked(): bool
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '') {
            return false;
        }
        try {
            $n = (int)DB::val(
                'SELECT COUNT(*) FROM login_attempts
                 WHERE ip_address = :ip AND success = 0
                   AND created_at > DATE_SUB(NOW(), INTERVAL :m MINUTE)',
                ['ip' => $ip, 'm' => self::IP_WINDOW_MIN], 0
            );
        } catch (Throwable $e) {
            return false;
        }
        return $n >= self::IP_MAX_FAILS;
    }

    /** Ak je účet dočasne zablokovaný, vráti čas odblokovania */
    public static function lockedUntil(string $login): ?string
    {
        $u = DB::one(
            'SELECT locked_until FROM users WHERE (username = :l OR email = :l2) LIMIT 1',
            ['l' => $login, 'l2' => $login]
        );
        if ($u && $u['locked_until'] && strtotime((string)$u['locked_until']) > time()) {
            return (string)$u['locked_until'];
        }
        return null;
    }

    /** Prečo posledné prihlásenie zlyhalo – presný text pre používateľa. */
    public static string $failReason = '';

    /** Prihlásenie PINom (skener) predvoleným PINom 1111 – skener vyzve na zmenu. */
    public static bool $pinDefault = false;

    public static function attempt(string $login, string $password, bool $pin = false): bool
    {
        self::$failReason = '';
        self::$pinDefault = false;
        if (self::ipBlocked()) {
            self::$failReason = 'Z tejto siete prišlo priveľa neúspešných pokusov. Skúste to znova o ' . self::IP_WINDOW_MIN . ' minút.';
            self::logAttempt($login, false);
            Audit::log('USER', 0, 'IP_BLOCKED',
                       'Prihlasovanie z tejto adresy je dočasne zablokované');
            return false;
        }

        $u = DB::one(
            'SELECT * FROM users WHERE (username = :l OR email = :l2) LIMIT 1',
            ['l' => $login, 'l2' => $login]
        );

        /* dočasné zablokovanie po opakovaných neúspešných pokusoch */
        if ($u && $u['locked_until'] && strtotime((string)$u['locked_until']) > time()) {
            self::$failReason = 'Účet je dočasne zablokovaný po opakovaných neúspešných pokusoch – skúste znova po '
                . date('H:i', (int)strtotime((string)$u['locked_until'])) . '.';
            Audit::log('USER', (int)$u['id'], 'LOGIN_BLOCKED',
                       'Pokus o prihlásenie počas blokovania účtu', null, (int)$u['id'], (string)$u['username']);
            return false;
        }

        /* PIN do skenera: vlastné počítadlo chýb (heslo sa ním nezablokuje) */
        if ($pin) {
            if (!$u || !ScanPin::enabled() || ScanPin::locked($u) || !ScanPin::check($u, $password)) {
                self::logAttempt($login, false);
                self::$failReason = !$u ? 'Nesprávne meno alebo PIN.'
                    : (!ScanPin::enabled() ? 'Prihlasovanie PINom je vypnuté – zadajte heslo.'
                    : (ScanPin::locked($u) ? 'PIN je zablokovaný po ' . ScanPin::MAX_FAILS . ' chybných pokusoch. Prihláste sa heslom, alebo nech správca PIN obnoví.'
                    : ScanPin::fail($u)));
                return false;
            }
            self::$pinDefault = ScanPin::isDefault($u);
        } elseif (!$u || !password_verify($password, (string)$u['password_hash'])) {
            self::$failReason = 'Nesprávne prihlasovacie meno alebo heslo.';
            self::logAttempt($login, false);
            if ($u) {
                $fails = (int)$u['failed_logins'] + 1;
                if ($fails >= self::MAX_FAILED) {
                    DB::q('UPDATE users SET failed_logins = :f, locked_until = DATE_ADD(NOW(), INTERVAL :m MINUTE)
                           WHERE id = :id',
                          ['f' => $fails, 'm' => self::LOCK_MINUTES, 'id' => $u['id']]);
                    Audit::log('USER', (int)$u['id'], 'LOCKED',
                               'Účet zablokovaný na ' . self::LOCK_MINUTES . ' min po ' . $fails . ' neúspešných pokusoch',
                               null, (int)$u['id'], (string)$u['username']);
                } else {
                    DB::q('UPDATE users SET failed_logins = :f WHERE id = :id', ['f' => $fails, 'id' => $u['id']]);
                    Audit::log('USER', (int)$u['id'], 'LOGIN_FAILED',
                               'Neúspešné prihlásenie (' . $fails . '/' . self::MAX_FAILED . ')',
                               null, (int)$u['id'], (string)$u['username']);
                }
            }
            return false;
        }
        if ((int)$u['is_active'] !== 1) {
            self::$failReason = 'Účet je deaktivovaný. Obráťte sa na správcu.';
            self::logAttempt($login, false);
            return false;
        }
        /* voľné miesto v licencii (súčasne prihlásení na počítači / v skeneri) */
        /* kontrola a obsadenie miesta naraz, pod zámkom – inak by sa dvaja mohli prihlásiť na posledné miesto */
        $licErr = (string)Sessions::locked(static function () use ($u): string {
            $err = License::seatAllowed((int)$u['id'], Sessions::kind());
            if ($err === '') {
                Sessions::start((int)$u['id']);
            }
            return $err;
        });
        if ($licErr !== '') {
            self::$failReason = $licErr;
            Audit::log('USER', (int)$u['id'], 'LOGIN_LICENSE', 'Prihlásenie odmietnuté – limit licencie', null,
                       (int)$u['id'], (string)$u['username']);
            return false;
        }
        self::logAttempt($login, true);

        /* Keď PHP medzitým dostalo silnejší algoritmus (alebo sa zvýšila
           cena), heslo sa prehashuje pri najbližšom prihlásení. Používateľ
           o tom nevie a staré hashe sa postupne vymenia samy. */
        if (ScanPin::ready()) {
            ScanPin::ok((int)$u['id']);       /* úspešné prihlásenie (PIN aj heslo) vynuluje chybné PINy */
        }
        if (!$pin && password_needs_rehash((string)$u['password_hash'], PASSWORD_DEFAULT)) {
            DB::q('UPDATE users SET password_hash = :p WHERE id = :i',
                  ['p' => password_hash($password, PASSWORD_DEFAULT), 'i' => (int)$u['id']]);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['uid']        = (int)$u['id'];
        $_SESSION['username']   = $u['username'];
        $_SESSION['full_name']  = $u['full_name'];
        $_SESSION['last_seen']  = time();
        $_SESSION['pw_sig']     = self::pwSig((int)$u['id']);

        DB::q('UPDATE users SET last_login_at = NOW(), failed_logins = 0, locked_until = NULL WHERE id = :id',
              ['id' => $u['id']]);

        // predvolená spoločnosť
        $uc = DB::one(
            'SELECT uc.company_id FROM user_companies uc
             JOIN companies c ON c.id = uc.company_id
             WHERE uc.user_id = :uid AND c.is_active = 1
             ORDER BY uc.is_default DESC, uc.id ASC LIMIT 1',
            ['uid' => $u['id']]
        );
        if ($uc) {
            self::switchCompany((int)$uc['company_id']);
        }

        Audit::log('USER', (int)$u['id'], 'LOGIN', 'Prihlásenie používateľa');
        return true;
    }

    public static function logout(): void
    {
        if (self::check()) {
            Audit::log('USER', self::id(), 'LOGOUT', 'Odhlásenie používateľa');
            Sessions::end();
        }
        $_SESSION = [];
        session_destroy();
    }

    /* --------------------------- REGISTRÁCIA --------------------------- */
    /**
     * Registrácia používateľa + vytvorenie novej spoločnosti (užívateľ = ADMIN).
     * @return array{ok:bool, error?:string, user_id?:int}
     */
    public static function register(array $in): array
    {
        if (!registration_open()) {
            return ['ok' => false, 'error' => 'Registrácia nie je povolená.'];
        }
        foreach (['companies'] as $lk) {
            if (($licErr = License::canAdd($lk)) !== '') {
                return ['ok' => false, 'error' => $licErr];
            }
        }
        $username = trim((string)($in['username'] ?? ''));
        $email    = trim((string)($in['email'] ?? ''));
        $fullName = trim((string)($in['full_name'] ?? ''));
        $pass     = (string)($in['password'] ?? '');
        $pass2    = (string)($in['password2'] ?? '');
        $compName = trim((string)($in['company_name'] ?? ''));
        $compCode = strtoupper(trim((string)($in['company_code'] ?? '')));

        if ($username === '' || $email === '' || $fullName === '' || $pass === '' || $compName === '' || $compCode === '') {
            return ['ok' => false, 'error' => 'Vyplňte všetky povinné polia.'];
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
            return ['ok' => false, 'error' => 'Prihlasovacie meno: 3–60 znakov, len písmená, čísla, . _ -'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Neplatný e-mail.'];
        }
        if (($pwErr = PasswordReset::validate($pass)) !== '') {
            return ['ok' => false, 'error' => $pwErr];
        }
        if ($pass !== $pass2) {
            return ['ok' => false, 'error' => 'Heslá sa nezhodujú.'];
        }
        if (!preg_match('/^[A-Z0-9_-]{2,20}$/', $compCode)) {
            return ['ok' => false, 'error' => 'Kód spoločnosti: 2–20 znakov (veľké písmená, čísla).'];
        }
        if (DB::val('SELECT COUNT(*) FROM users WHERE username = :u', ['u' => $username]) > 0) {
            return ['ok' => false, 'error' => 'Prihlasovacie meno je už obsadené.'];
        }
        if (DB::val('SELECT COUNT(*) FROM users WHERE email = :e', ['e' => $email]) > 0) {
            return ['ok' => false, 'error' => 'E-mail je už registrovaný.'];
        }
        if (DB::val('SELECT COUNT(*) FROM companies WHERE code = :c', ['c' => $compCode]) > 0) {
            return ['ok' => false, 'error' => 'Kód spoločnosti je už použitý.'];
        }

        DB::begin();
        try {
            $userId = DB::insert('users', [
                'username'      => $username,
                'email'         => $email,
                'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
                'full_name'     => $fullName,
                'is_active'     => 1,
                'is_superadmin' => 0,
            ]);

            $companyId = self::createCompany([
                'code'    => $compCode,
                'name'    => $compName,
                'ico'     => (string)($in['ico'] ?? ''),
                'dic'     => (string)($in['dic'] ?? ''),
                'city'    => (string)($in['city'] ?? ''),
            ]);

            $adminRoleId = (int)DB::val("SELECT id FROM roles WHERE code = 'ADMIN' AND company_id IS NULL");
            DB::insert('user_companies', [
                'user_id'    => $userId,
                'company_id' => $companyId,
                'role_id'    => $adminRoleId,
                'is_default' => 1,
            ]);

            DB::commit();
            Audit::log('USER', $userId, 'REGISTER', 'Registrácia používateľa a spoločnosti ' . $compName, $companyId, $userId, $username);
            return ['ok' => true, 'user_id' => $userId];
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'error' => 'Chyba pri registrácii: ' . $e->getMessage()];
        }
    }

    /** Vytvorí spoločnosť vrátane hlavného skladu a číselných radov. */
    public static function createCompany(array $data): int
    {
        $companyId = DB::insert('companies', [
            'code'     => $data['code'],
            'name'     => $data['name'],
            'ico'      => $data['ico']  ?: null,
            'dic'      => $data['dic']  ?: null,
            'ic_dph'   => $data['ic_dph'] ?? null,
            'street'   => $data['street'] ?? null,
            'city'     => $data['city'] ?: null,
            'zip'      => $data['zip'] ?? null,
            'currency' => 'EUR',
            'is_active' => 1,
        ]);

        $whId = DB::insert('warehouses', [
            'company_id' => $companyId,
            'code'       => 'SKL01',
            'name'       => 'Hlavný sklad',
            'is_default' => 1,
            'is_active'  => 1,
        ]);

        // pár základných lokácií
        foreach ([['A-01-01', 'Regál A, pozícia 1'], ['A-01-02', 'Regál A, pozícia 2'], ['PRIJEM', 'Príjmová zóna'], ['EXPED', 'Expedičná zóna']] as $i => $loc) {
            DB::insert('locations', [
                'warehouse_id' => $whId,
                'code'         => $loc[0],
                'name'         => $loc[1],
                'zone'         => $i < 2 ? 'A' : 'Z',
                'is_active'    => 1,
            ]);
        }

        /* Číselné rady pre každý typ dokladu – zoznam sa berie z jedného
           miesta, takže nový typ dostane rad sám a nikto ho nemusí
           dopisovať sem. */
        $year = (int)date('Y');
        foreach (doc_types() as $dtCode => $dtInfo) {
            DB::insert('document_series', [
                'company_id'    => $companyId,
                'doc_type'      => $dtCode,
                'code'          => $dtCode . $year,
                'name'          => $dtInfo['plural'] . ' ' . $year,
                'prefix'        => $dtCode,
                'year_part'     => $year,
                'number_length' => 5,
                'next_number'   => 1,
                'is_default'    => 1,
                'is_active'     => 1,
            ]);
        }

        // základné kategórie
        foreach ([['001', 'Nezaradené'], ['002', 'Materiál'], ['003', 'Tovar'], ['004', 'Obaly']] as $c) {
            DB::insert('product_categories', [
                'company_id' => $companyId,
                'code'       => $c[0],
                'name'       => $c[1],
                'is_active'  => 1,
            ]);
        }

        /* Domáca mena a základná cenová úroveň. Bez nich by sa nedal
           uložiť doklad ani cena, tak ich firma dostane rovno – ďalšie
           meny si už doplní sama v číselníku. */
        $curId = DB::insert('currencies', [
            'company_id' => $companyId,
            'code'       => 'EUR',
            'name'       => 'Euro',
            'symbol'     => '€',
            'decimals'   => 2,
            'unit'       => 1,
            'is_home'    => 1,
            'is_active'  => 1,
            'sort_order' => 1,
        ]);
        DB::update('companies', ['home_currency_id' => $curId], 'id = :id', ['id' => $companyId]);

        DB::insert('price_levels', [
            'company_id' => $companyId,
            'code'       => 'ZAKL',
            'name'       => 'Základná predajná cena',
            'kind'       => 'FIXED',
            'value'      => 0,
            'is_default' => 1,
            'is_active'  => 1,
            'sort_order' => 1,
        ]);

        return $companyId;
    }

    /* ----------------------------- PRÁVA ----------------------------- */
    public static function switchCompany(int $companyId): bool
    {
        $row = DB::one(
            'SELECT uc.company_id, uc.role_id, r.code AS role_code, r.name AS role_name, c.name AS company_name
             FROM user_companies uc
             JOIN roles r     ON r.id = uc.role_id
             JOIN companies c ON c.id = uc.company_id
             WHERE uc.user_id = :uid AND uc.company_id = :cid AND c.is_active = 1',
            ['uid' => self::id(), 'cid' => $companyId]
        );
        if (!$row) {
            return false;
        }
        $_SESSION['company_id']   = (int)$row['company_id'];
        $_SESSION['company_name'] = $row['company_name'];
        $_SESSION['role_id']      = (int)$row['role_id'];
        $_SESSION['role_code']    = $row['role_code'];
        $_SESSION['role_name']    = $row['role_name'];

        $perms = DB::all(
            'SELECT p.code FROM role_permissions rp
             JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = :rid',
            ['rid' => $row['role_id']]
        );
        $_SESSION['perms'] = array_column($perms, 'code');
        /* Sklad v pätičke a pridelené sklady patria firme – po prepnutí
           sa nesmú preniesť (inak by svietil sklad inej firmy). */
        Context::clear();
        self::clearWarehouseCache();
        return true;
    }

    /**
     * Overí, či sa medzitým nezmenili práva roly alebo samotná rola,
     * a ak áno, znova ich načíta. Volá sa raz za požiadavku.
     *
     * Bez toho by zmena práv začala platiť až po odhlásení, čo pri správe
     * viacerých ľudí mätie – správca zmenu urobí a nič sa nedeje.
     */
    public static function refreshPermissions(): void
    {
        if (!self::check()) {
            return;
        }
        /* Zablokovaný účet alebo zmenené heslo (napr. ho správca resetoval)
           ukončí aj už otvorené prihlásenia – nie až po vypršaní relácie. */
        $acc = DB::one('SELECT is_active, is_superadmin, password_hash FROM users WHERE id = :u', ['u' => self::id()]);
        $why = $licErr = '';
        if (!$acc || (int)$acc['is_active'] !== 1) {
            $why = 'Boli ste odhlásený – správca váš účet deaktivoval.';
        } elseif (isset($_SESSION['pw_sig']) && $_SESSION['pw_sig'] !== self::sigOf((string)$acc['password_hash'])) {
            $why = 'Boli ste odhlásený – heslo k účtu sa zmenilo.';
        } elseif (!Sessions::check(self::id(), $licErr)) {
            /* odhlásené z iného zariadenia (Profil), správcom (Skenery, Kto je prihlásený) */
            $why = 'Boli ste odhlásený – toto prihlásenie bolo ukončené z iného zariadenia alebo správcom.';
        } elseif ($licErr !== '') {
            $why = 'Boli ste odhlásený. ' . $licErr;
        }
        if ($why !== '') {
            self::logout();
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
            flash('warning', $why);
            redirect('login.php');   /* relatívne – platí pre kanceláriu aj terminál */
        }
        /* odobratý príznak správcu systému platí hneď */
        $_SESSION['is_superadmin'] = (int)$acc['is_superadmin'] === 1 ? 1 : 0;
        if (!self::companyId()) {
            return;
        }
        $row = DB::one(
            'SELECT uc.role_id, r.perms_version, r.code AS role_code, r.name AS role_name
             FROM user_companies uc
             JOIN roles r ON r.id = uc.role_id
             JOIN companies c ON c.id = uc.company_id AND c.is_active = 1
             WHERE uc.user_id = :u AND uc.company_id = :c',
            ['u' => self::id(), 'c' => self::companyId()]
        );
        if (!$row) {
            /* používateľ bol zo spoločnosti odobratý – odhlásime ho z nej */
            unset($_SESSION['company_id'], $_SESSION['perms']);
            return;
        }
        /* Práva sa načítajú pri každej požiadavke – zmena roly, práv roly
           alebo priradenia platí hneď, aj keď by ju niečo obišlo bez
           zvýšenia perms_version. Je to jeden malý dotaz. */
        $sig = (int)$row['role_id'] . ':' . (int)$row['perms_version'];
        $_SESSION['role_code'] = (string)($row['role_code'] ?? ($_SESSION['role_code'] ?? ''));
        $_SESSION['role_name'] = (string)($row['role_name'] ?? ($_SESSION['role_name'] ?? ''));
        $_SESSION['perms'] = array_map(
            static fn($p) => (string)$p['code'],
            DB::all('SELECT p.code FROM role_permissions rp
                     JOIN permissions p ON p.id = rp.permission_id
                     WHERE rp.role_id = :r', ['r' => (int)$row['role_id']])
        );
        $_SESSION['role_id']   = (int)$row['role_id'];
        if (($_SESSION['perms_sig'] ?? '') !== $sig) {
            $_SESSION['perms_sig'] = $sig;
            self::clearWarehouseCache();
        }
    }

    /** Odtlačok hesla do relácie – zmena hesla ukončí ostatné prihlásenia. */
    public static function pwSig(int $userId): string
    {
        return self::sigOf((string)DB::val('SELECT password_hash FROM users WHERE id = :u', ['u' => $userId], ''));
    }

    private static function sigOf(string $hash): string
    {
        return substr(hash('sha256', $hash), 0, 16);
    }

    /** Správca celého systému (nie len jednej firmy). */
    public static function isSuperadmin(): bool
    {
        if (!self::check()) {
            return false;
        }
        if (!empty($_SESSION['is_superadmin'])) {
            return true;
        }
        $u = self::user();
        return $u && (int)$u['is_superadmin'] === 1;
    }

    public static function can(string $perm): bool
    {
        if (!self::check()) {
            return false;
        }
        /* modul, ktorý licencia neobsahuje, nemá nikto – ani správca */
        if (class_exists('License', false) && !License::permAllowed($perm)) {
            return false;
        }
        if (!empty($_SESSION['is_superadmin'])) {
            return true;
        }
        $u = self::user();
        if ($u && (int)$u['is_superadmin'] === 1) {
            return true;
        }
        return in_array($perm, $_SESSION['perms'] ?? [], true);
    }

    /** Aspoň jedno z práv */
    public static function canAny(array $perms): bool
    {
        foreach ($perms as $p) {
            if (self::can($p)) {
                return true;
            }
        }
        return false;
    }

    public static function require(string $perm): void
    {
        if (!self::can($perm)) {
            http_response_code(403);
            $PAGE_TITLE = 'Prístup zamietnutý';
            if (class_exists('License', false) && !License::permAllowed($perm)) {
                $DENY_REASON = License::denyReason(License::moduleOfPerm($perm));
            } else {
                $DENY_PERM = $perm;
            }
            if (($_GET['p'] ?? '') === 'api' || headers_sent()) {
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                }
                echo json_encode(['ok' => false, 'error' => $DENY_REASON ?? ('Vaša rola nemá právo ' . $perm . '.')],
                                 JSON_UNESCAPED_UNICODE);
                exit;
            }
            include __DIR__ . '/../views/header.php';
            include __DIR__ . '/../views/403.php';
            include __DIR__ . '/../views/footer.php';
            exit;
        }
    }

    /** Kód práva pre typ dokladu a akciu (doc.in.view …). */
    public static function docPerm(string $docType, string $action): string
    {
        return 'doc.' . doc_type_dir($docType) . '.' . $action;
    }

    /** Práva podľa typu dokladu: PR/VY/PP + akcia view|edit|post|cancel */
    public static function canDoc(string $docType, string $action): bool
    {
        /* Smer berieme z jediného zoznamu typov dokladov – inak by nový
           typ zostal bez práv a nikto by k nemu nemal prístup. */
        $map = [];
        foreach (doc_types() as $dtCode => $dtInfo) {
            $map[$dtCode] = $dtInfo['dir'];
        }
        $k   = $map[$docType] ?? 'in';
        return self::can("doc.$k.$action");
    }

    /** Vyrovnávacia pamäť pridelených skladov pre aktuálnu reláciu */
    private static ?array $whCache = null;

    /**
     * Sklady, na ktoré má prihlásený používateľ prístup.
     * @return array<int,int>|null  null = bez obmedzenia (vidí všetky)
     */
    public static function warehouseIds(): ?array
    {
        if (self::$whCache !== null) {
            return self::$whCache['ids'];
        }
        /* Rozhoduje príznak, nie počet riadkov. Keby sme sa spoliehali na to,
           že prázdny zoznam znamená „bez obmedzenia", zmazanie prideleného
           skladu by používateľovi ticho otvorilo všetky ostatné. */
        $restrict = (int)DB::val(
            'SELECT restrict_warehouses FROM user_companies WHERE user_id = :u AND company_id = :c',
            ['u' => self::id(), 'c' => self::companyId()], 0
        );
        if ($restrict !== 1) {
            self::$whCache = ['ids' => null];
            return null;
        }
        $rows = DB::all(
            'SELECT warehouse_id FROM user_warehouses WHERE user_id = :u AND company_id = :c',
            ['u' => self::id(), 'c' => self::companyId()]
        );
        self::$whCache = ['ids' => array_map(static fn($r) => (int)$r['warehouse_id'], $rows)];
        return self::$whCache['ids'];
    }

    /** Má používateľ prístup na tento sklad? */
    public static function canWarehouse(int $warehouseId): bool
    {
        $ids = self::warehouseIds();
        return $ids === null || in_array($warehouseId, $ids, true);
    }

    /** Vynúti prístup na sklad, inak ukončí s hláškou 403 */
    public static function requireWarehouse(int $warehouseId): void
    {
        if (self::canWarehouse($warehouseId)) {
            return;
        }
        http_response_code(403);
        $PAGE_TITLE = 'Prístup zamietnutý';
        $DENIED_REASON = 'Nemáte pridelený prístup na sklad, ku ktorému tento záznam patrí.';
        include __DIR__ . '/../views/header.php';
        include __DIR__ . '/../views/403.php';
        include __DIR__ . '/../views/footer.php';
        exit;
    }

    /** Zruší vyrovnávaciu pamäť (po zmene spoločnosti alebo pridelenia) */
    public static function clearWarehouseCache(): void
    {
        self::$whCache = null;
    }

    public static function companies(): array
    {
        if (!self::check()) {
            return [];
        }
        return DB::all(
            'SELECT c.id, c.code, c.name, r.name AS role_name
             FROM user_companies uc
             JOIN companies c ON c.id = uc.company_id
             JOIN roles r     ON r.id = uc.role_id
             WHERE uc.user_id = :uid AND c.is_active = 1
             ORDER BY c.name',
            ['uid' => self::id()]
        );
    }
}
