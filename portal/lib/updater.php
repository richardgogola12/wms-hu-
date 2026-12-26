<?php
declare(strict_types=1);

/**
 * AKTUALIZÁCIA PORTÁLU Z GITHUBU
 *
 * Portál je v tom istom repozitári ako WMS, ale v samostatnom priečinku
 * portal/ s vlastným súborom VERSION. Aktualizácia berie z archívu LEN tento
 * priečinok a ponúkne sa, len keď je na GitHube vyššia verzia portálu –
 * zmeny vo WMS sa portálu netýkajú (a naopak, WMS priečinok portal/ preskakuje).
 *
 * Nikdy neprepíše config.php ani storage/ (súkromný kľúč, zálohy).
 *
 * config.php, nepovinné:
 *   'update' => ['repo' => 'vlastnik/repozitar', 'branch' => 'main', 'token' => ''],
 */
final class PortalUpdater
{
    private const DIR = 'portal/';

    public static function version(): string
    {
        return trim((string)@file_get_contents(PORTAL_ROOT . '/VERSION')) ?: '0';
    }

    private static function repo(): string
    {
        return trim((string)pcfg('update.repo', 'richardgogola12/wms-hu-'), '/ ');
    }

    /** @return array{ok:bool, message?:string, sha?:string, version?:string, newer?:bool} */
    public static function remote(): array
    {
        $c = self::http('https://api.github.com/repos/' . self::repo() . '/commits/'
            . rawurlencode((string)pcfg('update.branch', 'main')), 'application/vnd.github+json');
        $sha = (string)(json_decode($c['body'], true)['sha'] ?? '');
        if (!$c['ok'] || !preg_match('/^[0-9a-f]{40}$/', $sha)) {
            return ['ok' => false, 'message' => 'GitHub neodpovedá: ' . ($c['error'] ?: 'neočakávaná odpoveď')];
        }
        $v = self::http('https://raw.githubusercontent.com/' . self::repo() . '/' . $sha . '/' . self::DIR . 'VERSION', 'text/plain');
        $ver = trim($v['body']);
        if (!$v['ok'] || !preg_match('/^\d+(\.\d+){0,3}$/', $ver)) {
            return ['ok' => false, 'message' => 'Na GitHube sa nenašla verzia portálu.'];
        }
        return ['ok' => true, 'sha' => $sha, 'version' => $ver, 'newer' => version_compare($ver, self::version(), '>')];
    }

    /** Nainštaluje presne daný commit. @return array{ok:bool, message:string} */
    public static function install(string $sha): array
    {
        if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
            return ['ok' => false, 'message' => 'Neplatný identifikátor verzie.'];
        }
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'message' => 'Hosting nemá zapnuté rozšírenie PHP zip.'];
        }
        @set_time_limit(300);
        @ignore_user_abort(true);
        $st = PORTAL_ROOT . '/storage';
        $lock = fopen($st . '/update.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ok' => false, 'message' => 'Aktualizácia už beží, alebo sa nedá zapisovať do storage/.'];
        }
        $zipFile = $st . '/update-' . bin2hex(random_bytes(6)) . '.zip';
        try {
            $url = (string)pcfg('update.token', '') !== ''
                ? 'https://api.github.com/repos/' . self::repo() . '/zipball/' . $sha
                : 'https://codeload.github.com/' . self::repo() . '/zip/' . $sha;
            $dl = self::http($url, 'application/octet-stream', $zipFile);
            if (!$dl['ok']) {
                throw new RuntimeException('Stiahnutie zlyhalo: ' . $dl['error']);
            }
            return self::installZip($zipFile);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        } finally {
            @unlink($zipFile);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Prevezme priečinok portal/ z archívu repozitára. */
    public static function installZip(string $zipFile): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException('Archív je poškodený.');
        }
        /* najprv sa všetko načíta a skontroluje, až potom sa zapisuje */
        $new = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $rel = preg_replace('#^[^/]+/#', '', $name, 1) ?? '';          // koreňový priečinok archívu
            if (!str_starts_with($rel, self::DIR) || str_ends_with($rel, '/')) {
                continue;
            }
            $rel = substr($rel, strlen(self::DIR));
            if (!self::allowed($rel)) {
                continue;
            }
            $data = $zip->getFromIndex($i);
            if ($data === false) {
                throw new RuntimeException('Z archívu sa nedá prečítať ' . $rel);
            }
            $new[$rel] = $data;
        }
        $zip->close();
        foreach (['index.php', 'lib/app.php', 'api/checkin.php', 'install.sql', 'VERSION'] as $must) {
            if (!isset($new[$must])) {
                throw new RuntimeException('V archíve chýba portal/' . $must . ' – to nie je tento portál.');
            }
        }
        $ver = trim($new['VERSION']);
        $bdir = self::backupDir();
        $bzip = $bdir . '/portal_' . self::version() . '_' . date('Y-m-d_His') . '.zip';
        $b = new ZipArchive();
        if ($b->open($bzip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Zálohu súborov sa nepodarilo založiť.');
        }
        $old = [];
        foreach (array_keys($new) as $rel) {
            $f = PORTAL_ROOT . '/' . $rel;
            $old[$rel] = is_file($f) ? (string)file_get_contents($f) : null;
            $b->addFromString($rel, $old[$rel] ?? '');
        }
        if (!$b->close()) {
            throw new RuntimeException('Zálohu súborov sa nepodarilo uložiť.');
        }
        $done = [];
        try {
            foreach ($new as $rel => $data) {
                $done[] = $rel;
                self::put($rel, $data);
            }
        } catch (Throwable $e) {
            foreach ($done as $rel) {
                $old[$rel] === null ? @unlink(PORTAL_ROOT . '/' . $rel) : @file_put_contents(PORTAL_ROOT . '/' . $rel, $old[$rel]);
            }
            throw new RuntimeException($e->getMessage() . ' Pôvodné súbory sú späť.');
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        return ['ok' => true, 'message' => 'Portál je aktualizovaný na verziu ' . $ver . ' (' . count($new) . ' súborov). Záloha: ' . basename($bzip) . '.'];
    }

    private static function allowed(string $rel): bool
    {
        return $rel !== '' && $rel !== 'config.php' && !str_contains($rel, '..') && !str_contains($rel, '\\')
            && !str_starts_with($rel, '/') && (!str_starts_with($rel, 'storage/') || $rel === 'storage/.htaccess');
    }

    private static function put(string $rel, string $data): void
    {
        $dst = PORTAL_ROOT . '/' . $rel;
        if (!is_dir(dirname($dst)) && !@mkdir(dirname($dst), 0775, true)) {
            throw new RuntimeException('Nedá sa vytvoriť priečinok pre ' . $rel . '.');
        }
        $tmp = $dst . '.upd-' . getmypid();
        if (@file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $dst)) {
            @unlink($tmp);
            throw new RuntimeException('Nedá sa zapísať ' . $rel . '.');
        }
    }

    public static function backupDir(): string
    {
        $d = PORTAL_ROOT . '/storage/backups';
        if (!is_dir($d) && !@mkdir($d, 0770, true) && !is_dir($d)) {
            throw new RuntimeException('Priečinok na zálohy sa nedá vytvoriť.');
        }
        return $d;
    }

    /** Samočinná aktualizácia (zapína sa v Nastaveniach) – najviac raz za deň, po odoslaní odpovede. */
    public static function auto(): void
    {
        if (setting('auto_update') !== '1' || (int)setting('auto_update_at', '0') > time() - 86400) {
            return;
        }
        setting_set('auto_update_at', (string)time());
        $r = self::remote();
        if (!$r['ok'] || empty($r['newer'])) {
            return;
        }
        $res = self::install((string)$r['sha']);
        qins('log', ['action' => 'AUTO_UPDATE', 'detail' => mb_substr($res['message'], 0, 500)]);
    }

    /** @return array{ok:bool, body:string, error:string} */
    private static function http(string $url, string $accept, ?string $saveTo = null): array
    {
        $hdr = ['User-Agent: WMS-portal', 'Accept: ' . $accept];
        $token = (string)pcfg('update.token', '');
        if ($token !== '' && preg_match('#^https://(api\.github|raw\.githubusercontent)\.com/#', $url)) {
            $hdr[] = 'Authorization: Bearer ' . $token;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $fh = $saveTo ? fopen($saveTo, 'wb') : null;
            curl_setopt_array($ch, [CURLOPT_HTTPHEADER => $hdr, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
                                    CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120, CURLOPT_FAILONERROR => true,
                                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS]
                + ($fh ? [CURLOPT_FILE => $fh] : [CURLOPT_RETURNTRANSFER => true]));
            $r = curl_exec($ch);
            $err = $r === false ? curl_error($ch) : '';
            if ($fh) {
                fclose($fh);
            }
            return ['ok' => $r !== false, 'body' => is_string($r) ? $r : '', 'error' => $err];
        }
        $body = @file_get_contents($url, false, stream_context_create(['http' => ['header' => implode("\r\n", $hdr), 'timeout' => 120]]));
        if ($body === false) {
            return ['ok' => false, 'body' => '', 'error' => 'požiadavka zlyhala'];
        }
        if ($saveTo) {
            file_put_contents($saveTo, $body);
            $body = '';
        }
        return ['ok' => true, 'body' => $body, 'error' => ''];
    }
}
