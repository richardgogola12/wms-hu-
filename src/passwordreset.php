<?php
declare(strict_types=1);

/**
 * Obnova zabudnutého hesla.
 *
 * Bezpečnostné zásady, ktoré tu platia:
 *   · v databáze je uložený iba odtlačok tokenu, nikdy token samotný
 *   · token platí obmedzený čas a dá sa použiť práve raz
 *   · žiadosť nikdy neprezradí, či e-mail v systéme existuje – inak by sa
 *     formulár dal zneužiť na zisťovanie platných adries
 *   · počet žiadostí z jednej IP je obmedzený
 */
final class PasswordReset
{
    /** Vytvorí žiadosť a odošle e-mail. Navonok vracia vždy rovnaký výsledok. */
    public static function request(string $login, string $baseUrl): array
    {
        $login = trim($login);
        if ($login === '') {
            return ['ok' => false, 'message' => 'Zadajte meno alebo e-mail.'];
        }
        if (!cfg('reset.enabled', true)) {
            return ['ok' => false, 'message' => 'Obnova hesla je vypnutá. Obráťte sa na správcu.'];
        }

        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $max = (int)cfg('reset.max_per_hour', 5);
        $recent = (int)DB::val(
            'SELECT COUNT(*) FROM password_resets
             WHERE ip_address = :ip AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
            ['ip' => $ip], 0
        );
        if ($recent >= $max) {
            return ['ok' => false, 'message' => 'Priveľa žiadostí z tejto siete. Skúste o hodinu.'];
        }

        /* Neutrálna odpoveď – rovnaká pre existujúci aj neexistujúci účet. */
        $neutral = ['ok' => true, 'message' =>
            'Ak taký účet existuje, poslali sme naň odkaz na obnovu hesla. '
            . 'Skontrolujte si schránku vrátane priečinka s nevyžiadanou poštou.'];

        $user = DB::one(
            'SELECT id, username, email, full_name, is_active FROM users
             WHERE username = :l OR email = :e LIMIT 1',
            ['l' => $login, 'e' => $login]
        );
        if (!$user || (int)$user['is_active'] !== 1 || trim((string)$user['email']) === '') {
            /* Aj tak chvíľu počkáme, aby sa existencia účtu nedala odvodiť z rýchlosti. */
            usleep(random_int(250000, 500000));
            return $neutral;
        }

        $token = bin2hex(random_bytes(32));
        $ttl   = max(5, (int)cfg('reset.ttl_minutes', 60));

        DB::q('UPDATE password_resets SET used_at = NOW()
               WHERE user_id = :u AND used_at IS NULL', ['u' => (int)$user['id']]);
        DB::insert('password_resets', [
            'user_id'    => (int)$user['id'],
            'token_hash' => hash('sha256', $token),
            'ip_address' => mb_substr($ip, 0, 45),
            'expires_at' => date('Y-m-d H:i:s', time() + $ttl * 60),
        ]);

        $link = rtrim($baseUrl, '/') . '/reset.php?token=' . $token;
        $body = 'Dobrý deň' . ($user['full_name'] ? ', ' . $user['full_name'] : '') . ",\n\n"
              . 'pre účet ' . $user['username'] . ' bola vyžiadaná obnova hesla.' . "\n\n"
              . 'Nové heslo si nastavíte na tomto odkaze:' . "\n"
              . $link . "\n\n"
              . 'Odkaz platí ' . $ttl . ' minút a dá sa použiť iba raz.' . "\n\n"
              . 'Ak ste o obnovu nežiadali, tento e-mail ignorujte – '
              . 'heslo zostáva nezmenené a nikto sa k účtu nedostal.' . "\n\n"
              . app_name() . "\n";

        if (!Mailer::send((string)$user['email'], 'Obnova hesla – ' . app_name(),
                          $body, (string)$user['full_name'])) {
            AppErrors::note('Obnova hesla – odoslanie zlyhalo: ' . Mailer::$lastError,
                            'src/passwordreset.php', 'MAIL');
            return ['ok' => false, 'message' =>
                'E-mail sa nepodarilo odoslať. Obráťte sa na správcu systému.'];
        }

        Audit::log('USER', (int)$user['id'], 'RESET_REQUEST',
                   'Vyžiadaná obnova hesla, odkaz odoslaný na ' . $user['email']);
        return $neutral;
    }

    /**
     * Overí token a vráti používateľa, ku ktorému patrí.
     * @return array|null null = neplatný, vypršaný alebo už použitý
     */
    public static function check(string $token): ?array
    {
        $token = trim($token);
        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            return null;
        }
        $row = DB::one(
            'SELECT pr.id, pr.user_id, u.username, u.full_name, u.email
             FROM password_resets pr
             JOIN users u ON u.id = pr.user_id
             WHERE pr.token_hash = :h AND pr.used_at IS NULL
               AND pr.expires_at > NOW() AND u.is_active = 1',
            ['h' => hash('sha256', $token)]
        );
        return $row ?: null;
    }

    /** Nastaví nové heslo a token znehodnotí. */
    public static function complete(string $token, string $password, string $again): array
    {
        $row = self::check($token);
        if (!$row) {
            return ['ok' => false, 'message' =>
                'Odkaz je neplatný alebo mu vypršala platnosť. Vyžiadajte si nový.'];
        }
        if ($password !== $again) {
            return ['ok' => false, 'message' => 'Heslá sa nezhodujú.'];
        }
        $err = self::validate($password);
        if ($err !== '') {
            return ['ok' => false, 'message' => $err];
        }

        DB::begin();
        try {
            DB::q('UPDATE users SET password_hash = :h, failed_logins = 0, locked_until = NULL,
                   updated_at = NOW() WHERE id = :u',
                  ['h' => password_hash($password, PASSWORD_DEFAULT), 'u' => (int)$row['user_id']]);
            Sessions::revokeAll((int)$row['user_id']);
            DB::q('UPDATE password_resets SET used_at = NOW() WHERE id = :i',
                  ['i' => (int)$row['id']]);
            /* ostatné nevyužité odkazy toho istého používateľa už neplatia */
            DB::q('UPDATE password_resets SET used_at = NOW()
                   WHERE user_id = :u AND used_at IS NULL', ['u' => (int)$row['user_id']]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            return ['ok' => false, 'message' => 'Heslo sa nepodarilo uložiť: ' . h($e->getMessage())];
        }

        Audit::log('USER', (int)$row['user_id'], 'RESET_DONE', 'Heslo obnovené cez e-mailový odkaz');
        return ['ok' => true, 'message' => 'Heslo bolo zmenené. Môžete sa prihlásiť.',
                'username' => (string)$row['username']];
    }

    /** Požiadavky na heslo */
    public static function validate(string $p): string
    {
        if (mb_strlen($p) < 8) {
            return 'Heslo musí mať aspoň 8 znakov.';
        }
        if (!preg_match('/[A-Za-zÀ-ž]/u', $p) || !preg_match('/\d/', $p)) {
            return 'Heslo musí obsahovať aspoň jedno písmeno a jednu číslicu.';
        }
        return '';
    }

    /** Základná adresa aplikácie – na zostavenie odkazu v e-maile */
    public static function baseUrl(): string
    {
        $cfgUrl = (string)cfg('app.base_url', '');
        if ($cfgUrl !== '') {
            return rtrim($cfgUrl, '/');
        }
        /* Bez nastaveného `app.base_url` sa adresa skladá z hlavičky
           Host – a tú vie podvrhnúť ktokoľvek. Obeti by prišiel
           legitímny e-mail s platným odkazom na cudzí server a token by
           skončil u útočníka. Preto sa Host prijme len vtedy, keď sa
           zhoduje s menom servera, ktoré nastavil sám server. */
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host   = (string)($_SERVER['HTTP_HOST'] ?? '');
        $server = (string)($_SERVER['SERVER_NAME'] ?? '');
        if ($server !== '' && $host !== ''
            && strcasecmp(explode(':', $host)[0], $server) !== 0) {
            throw new RuntimeException(
                'Obnova hesla nie je nastavená: v config.php doplňte '
                . "app.base_url (napr. 'https://wms.firma.sk')."
            );
        }
        if ($host === '') {
            throw new RuntimeException(
                'Obnova hesla nie je nastavená: v config.php doplňte app.base_url.'
            );
        }
        $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        return ($https ? 'https://' : 'http://') . $host . $dir;
    }

    /** Priebežné upratovanie starých záznamov */
    public static function cleanup(): void
    {
        try {
            DB::q('DELETE FROM password_resets WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
        } catch (Throwable $e) {
            /* upratovanie nie je kritické */
        }
    }
}
