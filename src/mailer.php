<?php
declare(strict_types=1);

/**
 * Odosielanie pošty cez SMTP.
 *
 * Napísané priamo nad soketom, bez knižnice – systém zámerne nepoužíva
 * Composer ani externé závislosti, aby sa dal nahrať na bežný hosting
 * rozbalením archívu.
 *
 * Podporuje STARTTLS (port 587) aj implicitné SSL (port 465) a prihlásenie
 * cez AUTH LOGIN alebo PLAIN. Keď SMTP nie je nastavené, použije sa funkcia
 * mail() zo servera, aby jednoduché inštalácie fungovali bez konfigurácie.
 */
final class Mailer
{
    /** Posledná chyba pri odosielaní – na zobrazenie správcovi */
    public static string $lastError = '';

    /** Prepis komunikácie so serverom (len pri zapnutom ladení) */
    public static array $log = [];

    /**
     * Odošle e-mail.
     *
     * @param string $to      adresa príjemcu
     * @param string $subject predmet (bez kódovania, doplní sa samo)
     * @param string $body    telo v čistom texte
     * @param string $toName  meno príjemcu (voliteľné)
     */
    public static function send(string $to, string $subject, string $body, string $toName = ''): bool
    {
        self::$lastError = '';
        self::$log = [];

        $to = trim($to);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            self::$lastError = 'Neplatná e-mailová adresa príjemcu.';
            return false;
        }

        $smtp = cfg('smtp', []);
        if (!empty($smtp['host'])) {
            return self::sendSmtp($to, $toName, $subject, $body, $smtp);
        }
        return self::sendPhpMail($to, $subject, $body);
    }

    /** Je nastavené odosielanie pošty? */
    public static function isConfigured(): bool
    {
        $smtp = cfg('smtp', []);
        return !empty($smtp['host']) || (bool)cfg('mail.enabled', false);
    }

    /** Adresa odosielateľa podľa nastavenia */
    public static function fromAddress(): string
    {
        return (string)(cfg('smtp.from_email', '') ?: cfg('mail.from', 'wms@localhost'));
    }

    /* ==================================================================
     * SMTP
     * ================================================================== */
    private static function sendSmtp(string $to, string $toName, string $subject,
                                     string $body, array $cfg): bool
    {
        $host    = (string)$cfg['host'];
        $port    = (int)($cfg['port'] ?? 587);
        $enc     = mb_strtolower((string)($cfg['encryption'] ?? ''));
        $timeout = (int)($cfg['timeout'] ?? 15);
        $verify  = (bool)($cfg['verify_peer'] ?? true);

        $ctx = stream_context_create(['ssl' => [
            'verify_peer'       => $verify,
            'verify_peer_name'  => $verify,
            'allow_self_signed' => !$verify,
            'SNI_enabled'       => true,
        ]]);

        /* port 465 šifruje od prvého bajtu, 587 až po príkaze STARTTLS */
        $target = ($enc === 'ssl' || $enc === 'smtps') ? 'ssl://' . $host : $host;

        $errNo = 0;
        $errStr = '';
        $fp = @stream_socket_client(
            $target . ':' . $port, $errNo, $errStr, $timeout,
            STREAM_CLIENT_CONNECT, $ctx
        );
        if (!$fp) {
            self::$lastError = 'Server ' . $host . ':' . $port . ' nie je dostupný'
                . ($errStr !== '' ? ' (' . $errStr . ')' : '') . '.';
            return false;
        }
        stream_set_timeout($fp, $timeout);

        try {
            if (!self::expect($fp, 220)) {
                return false;
            }

            $helo = (string)($cfg['helo'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost'));
            if (!self::cmd($fp, 'EHLO ' . $helo, 250)) {
                /* staršie servery nepoznajú EHLO */
                if (!self::cmd($fp, 'HELO ' . $helo, 250)) {
                    return false;
                }
            }

            if ($enc === 'starttls' || $enc === 'tls') {
                if (!self::cmd($fp, 'STARTTLS', 220)) {
                    return false;
                }
                $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                    $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                }
                if (!@stream_socket_enable_crypto($fp, true, $crypto)) {
                    self::$lastError = 'Šifrovanie STARTTLS sa nepodarilo nadviazať. '
                        . 'Skontrolujte port a voľbu encryption.';
                    return false;
                }
                /* po zašifrovaní treba pozdraviť znova */
                if (!self::cmd($fp, 'EHLO ' . $helo, 250)) {
                    return false;
                }
            }

            $user = (string)($cfg['username'] ?? '');
            $pass = (string)($cfg['password'] ?? '');
            if ($user !== '') {
                if (!self::auth($fp, $user, $pass)) {
                    return false;
                }
            }

            $fromMail = (string)($cfg['from_email'] ?? $user);
            $fromName = (string)($cfg['from_name'] ?? '');

            if (!self::cmd($fp, 'MAIL FROM:<' . $fromMail . '>', 250)) {
                return false;
            }
            if (!self::cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251])) {
                return false;
            }
            if (!self::cmd($fp, 'DATA', 354)) {
                return false;
            }

            $data = self::headers($fromMail, $fromName, $to, $toName, $subject)
                  . "\r\n" . self::dotStuff($body) . "\r\n.";
            if (!self::cmd($fp, $data, 250)) {
                return false;
            }

            self::cmd($fp, 'QUIT', [221, 250]);
            return true;
        } finally {
            @fclose($fp);
        }
    }

    /** Prihlásenie – najprv AUTH LOGIN, pri odmietnutí PLAIN */
    private static function auth($fp, string $user, string $pass): bool
    {
        if (self::cmd($fp, 'AUTH LOGIN', 334)) {
            if (!self::cmd($fp, base64_encode($user), 334)) {
                return false;
            }
            if (!self::cmd($fp, base64_encode($pass), 235)) {
                self::$lastError = 'Prihlásenie na poštový server bolo odmietnuté – '
                    . 'skontrolujte meno a heslo.';
                return false;
            }
            return true;
        }
        $plain = base64_encode("\0" . $user . "\0" . $pass);
        if (!self::cmd($fp, 'AUTH PLAIN ' . $plain, 235)) {
            self::$lastError = 'Prihlásenie na poštový server bolo odmietnuté – '
                . 'skontrolujte meno a heslo.';
            return false;
        }
        return true;
    }

    /** Pošle príkaz a overí očakávaný kód odpovede */
    private static function cmd($fp, string $line, int|array $expect): bool
    {
        /* heslá sa do prepisu nikdy nedostanú */
        $safe = preg_match('/^(AUTH|[A-Za-z0-9+\/=]{16,})/', $line) ? '***' : $line;
        self::$log[] = '> ' . mb_strimwidth($safe, 0, 120, '…');
        fwrite($fp, $line . "\r\n");
        return self::expect($fp, $expect);
    }

    /** Načíta odpoveď servera (aj viacriadkovú) a porovná kód */
    private static function expect($fp, int|array $expect): bool
    {
        $codes = is_array($expect) ? $expect : [$expect];
        $resp = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $resp .= $line;
            /* posledný riadok má na štvrtej pozícii medzeru, nie pomlčku */
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        $resp = trim($resp);
        self::$log[] = '< ' . mb_strimwidth($resp, 0, 160, '…');
        $code = (int)substr($resp, 0, 3);
        if (in_array($code, $codes, true)) {
            return true;
        }
        if (self::$lastError === '') {
            self::$lastError = 'Poštový server odpovedal: ' . $resp;
        }
        return false;
    }

    /** Hlavičky správy */
    private static function headers(string $fromMail, string $fromName,
                                    string $to, string $toName, string $subject): string
    {
        $from = $fromName !== ''
            ? self::encodeWord($fromName) . ' <' . $fromMail . '>'
            : $fromMail;
        $rcpt = $toName !== ''
            ? self::encodeWord($toName) . ' <' . $to . '>'
            : $to;

        return 'Date: ' . date('r') . "\r\n"
             . 'From: ' . $from . "\r\n"
             . 'To: ' . $rcpt . "\r\n"
             . 'Subject: ' . self::encodeWord($subject) . "\r\n"
             . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@'
                 . (explode('@', $fromMail)[1] ?? 'localhost') . ">\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=utf-8\r\n"
             . "Content-Transfer-Encoding: 8bit\r\n"
             . "Auto-Submitted: auto-generated\r\n";
    }

    /** Diakritika v predmete a menách musí byť zakódovaná */
    private static function encodeWord(string $t): string
    {
        if (preg_match('//u', $t) && !preg_match('/[\x80-\xFF]/', $t)) {
            return $t;
        }
        return '=?UTF-8?B?' . base64_encode($t) . '?=';
    }

    /**
     * Riadok, ktorý začína bodkou, by server považoval za koniec správy –
     * podľa normy sa bodka zdvojuje.
     */
    private static function dotStuff(string $body): string
    {
        $body = str_replace(["\r\n", "\r", "\n"], "\n", $body);
        $out = [];
        foreach (explode("\n", $body) as $line) {
            $out[] = (isset($line[0]) && $line[0] === '.') ? '.' . $line : $line;
        }
        return implode("\r\n", $out);
    }

    /* ==================================================================
     * Záložná cesta – funkcia mail() zo servera
     * ================================================================== */
    private static function sendPhpMail(string $to, string $subject, string $body): bool
    {
        if (!cfg('mail.enabled', false)) {
            self::$lastError = 'Odosielanie pošty nie je nastavené – '
                . 'doplňte sekciu smtp v config.php.';
            return false;
        }
        $from = (string)cfg('mail.from', 'wms@localhost');
        $headers = 'From: ' . $from . "\r\n"
                 . 'Reply-To: ' . $from . "\r\n"
                 . "Content-Type: text/plain; charset=utf-8\r\n"
                 . "Content-Transfer-Encoding: 8bit\r\n";
        if (!@mail($to, self::encodeWord($subject), $body, $headers)) {
            self::$lastError = 'Server správu neprijal (funkcia mail()).';
            return false;
        }
        return true;
    }
}
