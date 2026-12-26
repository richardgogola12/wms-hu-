<?php
declare(strict_types=1);

/**
 * APLIKÁCIA PRE ANDROID – posledná vydaná verzia
 *
 * Inštalačný súbor (.apk) zostaví GitHub (priečinok android/ v repozitári,
 * postup .github/workflows/android.yml) a priloží ho k vydaniu
 * s označením „android-v<číslo>". Tu sa zisťuje, ktoré je najnovšie –
 * pre stránku Skenery a pre aplikáciu, ktorá sa podľa toho sama aktualizuje.
 * Výsledok sa na 15 minút zapamätá, aby sa GitHub nepýtal pri každom
 * spustení skenera.
 */
final class AppRelease
{
    private const CACHE_SECONDS = 900;

    /** @return array{code:int,version:string,url:string,notes:string,date:string}|null */
    public static function latest(bool $fresh = false): ?array
    {
        $file = Updater::root() . '/storage/update/apk.json';
        if (!$fresh && is_file($file) && time() - (int)filemtime($file) < self::CACHE_SECONDS) {
            $c = json_decode((string)file_get_contents($file), true);
            return self::preferLocal(is_array($c) && !empty($c['url']) ? $c : null);
        }
        $res = null;
        try {
            $r = Updater::http('https://api.github.com/repos/' . Updater::repo() . '/releases?per_page=15',
                               'application/vnd.github+json');
            $list = $r['ok'] ? json_decode($r['body'], true) : null;
            foreach ((array)$list as $rel) {
                if (!empty($rel['draft']) || !preg_match('/^android-v(\d+)$/', (string)($rel['tag_name'] ?? ''), $m)) {
                    continue;
                }
                foreach ((array)($rel['assets'] ?? []) as $a) {
                    if (str_ends_with((string)($a['name'] ?? ''), '.apk')) {
                        $ver = preg_match('/(\d+\.\d+(?:\.\d+)?)/', (string)($rel['name'] ?? ''), $vm) ? $vm[1] : $m[1];
                        $cand = ['code' => (int)$m[1], 'version' => $ver, 'url' => (string)$a['browser_download_url'],
                                 'notes' => mb_substr((string)($rel['body'] ?? ''), 0, 500),
                                 'date' => (string)($rel['published_at'] ?? '')];
                        if (!$res || $cand['code'] > $res['code']) {
                            $res = $cand;
                        }
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $res = null;
        }
        Updater::storage();   /* vytvorí priečinok a ochranu */
        @file_put_contents($file, json_encode($res ?? ['url' => ''], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return self::preferLocal($res);
    }

    /**
     * Odtlačok SHA-256 certifikátu tohto servera (HTTPS) – na porovnanie
     * v aplikácii, keď má server vlastný certifikát (sklad, XAMPP).
     * Prázdne, keď server HTTPS nemá alebo sa nedá prečítať.
     */
    public static function serverCertFingerprint(): string
    {
        $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?? '';
        if ($host === '' || !preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $host) || !function_exists('openssl_x509_export')) {
            return '';
        }
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $port = $https ? (int)($_SERVER['SERVER_PORT'] ?? 443) : 443;
        $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false,
                                                'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $s = @stream_socket_client('ssl://127.0.0.1:' . $port, $en, $es, 3, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) {
            return '';
        }
        $cert = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null;
        fclose($s);
        if (!$cert || !openssl_x509_export($cert, $pem)) {
            return '';
        }
        $der = (string)base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', (string)$pem) ?? '');
        return strtoupper(implode(':', str_split(hash('sha256', $der), 2)));
    }

    /* ---------------- kópia aplikácie na vlastnom serveri (práca bez internetu) ---------------- */

    private static function dir(): string
    {
        return Updater::root() . '/storage/apk';
    }

    /** Aplikácia uložená na tomto serveri: {code, version, notes, date} alebo null. */
    public static function localInfo(): ?array
    {
        $f = self::dir() . '/wms-skener.apk';
        $i = self::dir() . '/info.json';
        if (!is_file($f) || !is_file($i) || filesize($f) < 1048576) {
            return null;
        }
        $d = json_decode((string)file_get_contents($i), true);
        return is_array($d) && !empty($d['code']) ? $d : null;
    }

    public static function localFile(): string
    {
        return self::dir() . '/wms-skener.apk';
    }

    /** Adresa apk.php na tomto serveri (pre aplikáciu, ktorá sa aktualizuje sama). */
    public static function localUrl(): string
    {
        $push = License::pushUrl();
        return $push !== '' ? preg_replace('#/license_push\.php$#', '/apk.php', $push) ?? '' : '';
    }

    /** Novšia na serveri ako na GitHube (alebo GitHub nedostupný) → ponúkne sa kópia zo servera. */
    private static function preferLocal(?array $remote): ?array
    {
        $loc = self::localInfo();
        if ($loc && (!$remote || (int)$loc['code'] >= (int)$remote['code'])) {
            $url = self::localUrl();
            if ($url !== '' && str_starts_with($url, 'https://')) {
                return ['code' => (int)$loc['code'], 'version' => (string)$loc['version'], 'url' => $url,
                        'notes' => (string)($loc['notes'] ?? ''), 'date' => (string)($loc['date'] ?? ''), 'local' => true];
            }
            if (!$remote) {
                return ['code' => (int)$loc['code'], 'version' => (string)$loc['version'], 'url' => 'apk.php',
                        'notes' => (string)($loc['notes'] ?? ''), 'date' => (string)($loc['date'] ?? ''), 'local' => true];
            }
        }
        return $remote;
    }

    /**
     * Stiahne najnovšiu aplikáciu z GitHubu na tento server, aby sa dala
     * inštalovať a aktualizovať aj bez internetu (sklad v lokálnej sieti).
     * Keď je internet, beží samo najviac dvakrát denne; sťahuje sa len novšia verzia.
     */
    public static function mirror(bool $force = false): string
    {
        $stamp = self::dir() . '/.checked';
        if (!$force && is_file($stamp) && time() - (int)filemtime($stamp) < 43200) {
            return '';
        }
        Updater::storage();
        if (!is_dir(self::dir()) && !@mkdir(self::dir(), 0750, true)) {
            return 'Priečinok storage/apk sa nedá vytvoriť.';
        }
        @file_put_contents(self::dir() . '/.htaccess', "Require all denied\nDeny from all\n");
        @touch($stamp);
        $file = Updater::root() . '/storage/update/apk.json';
        @unlink($file);                    /* čerstvý zoznam vydaní */
        $remote = null;
        $raw = self::latest(true);
        if ($raw && empty($raw['local'])) {
            $remote = $raw;
        } else {
            $c = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
            $remote = is_array($c) && !empty($c['url']) ? $c : null;
        }
        if (!$remote) {
            return 'GitHub nie je dostupný (bez internetu?) – na serveri zostáva doterajšia verzia.';
        }
        $loc = self::localInfo();
        if ($loc && (int)$loc['code'] >= (int)$remote['code']) {
            return 'Na serveri je už najnovšia aplikácia ' . $loc['version'] . '.';
        }
        $tmp = self::dir() . '/download.tmp';
        @set_time_limit(600);
        $r = Updater::http((string)$remote['url'], 'application/octet-stream', $tmp);
        $head = is_file($tmp) ? (string)file_get_contents($tmp, false, null, 0, 2) : '';
        if (!$r['ok'] || $head !== 'PK' || filesize($tmp) < 1048576) {
            @unlink($tmp);
            return 'Aplikáciu sa nepodarilo stiahnuť: ' . ($r['error'] ?: 'neplatný súbor');
        }
        @rename($tmp, self::localFile());
        @file_put_contents(self::dir() . '/info.json', json_encode(['code' => (int)$remote['code'], 'version' => (string)$remote['version'],
            'notes' => (string)$remote['notes'], 'date' => (string)$remote['date'],
            'sha256' => hash_file('sha256', self::localFile())], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        @unlink($file);
        return 'Aplikácia ' . $remote['version'] . ' je uložená na serveri – dá sa inštalovať aj bez internetu.';
    }
}
