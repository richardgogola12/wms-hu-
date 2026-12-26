<?php
declare(strict_types=1);

/**
 * AKTUALIZÁCIA SYSTÉMU Z GITHUBU
 *
 * Správca systému (superadmin) vidí v Správe systému, či je na GitHube
 * novšia verzia, a jedným tlačidlom ju nainštaluje:
 *
 *   1. stiahne archív presne tej verzie (commit), ktorú videl,
 *   2. zálohuje súbory aplikácie (zip) a databázu (sql.gz),
 *   3. zapne údržbu – ostatní používatelia uvidia „prebieha aktualizácia",
 *   4. prepíše súbory; config.php a priečinok storage/ nechá na pokoji,
 *   5. zmaže súbory, ktoré v novej verzii už nie sú,
 *   6. spustí install/wms.sql – dorovná databázu (nič nemaže),
 *   7. vypne údržbu.
 *
 * Keď sa pokazí kopírovanie súborov, vráti zo zálohy pôvodné súbory.
 *
 * Nastavenie (config.php, nepovinné – inak platia hodnoty nižšie):
 *   'update' => [
 *       'repo'   => 'richardgogola12/wms-hu-',   // vlastník/repozitár
 *       'branch' => 'main',
 *       'token'  => '',     // len pre súkromný repozitár (GitHub token s právom čítať obsah)
 *   ],
 *
 * Kde je čo: koreň aplikácie je priečinok nad src/. Verejný priečinok
 * (v repozitári „public/") je ten, z ktorého beží index.php – na hostingu
 * sa môže volať inak (napr. „wms"), preto sa neodvodzuje z mena.
 */
final class Updater
{
    /** Súbory a priečinky, ktoré aktualizácia nikdy neprepíše ani nezmaže. */
    private const KEEP = ['config.php', 'storage/', '.git/', '.github/', '.gitignore', 'config.sample.php.local',
                          'android/', 'portal/'];   /* zdrojáky aplikácie a licenčný portál predajcu – na server zákazníka nepatria */

    /** Kde smie aktualizácia mazať súbory, ktoré v novej verzii nie sú. */
    private const OWNED = ['src/', 'views/', 'pages/', 'public/', 'tools/', 'install/', 'docs/'];

    public static function repo(): string
    {
        return trim((string)cfg('update.repo', 'richardgogola12/wms-hu-'), '/ ');
    }

    public static function branch(): string
    {
        return (string)cfg('update.branch', 'main');
    }

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    /** Verejný priečinok – ten, z ktorého beží práve tento požiadavok. */
    public static function publicDir(): string
    {
        $f = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
        $d = $f !== '' ? realpath(dirname($f)) : false;
        if ($d && is_file($d . '/index.php') && basename($d) !== 'scan') {
            return $d;
        }
        return self::root() . '/public';
    }

    public static function storage(): string
    {
        $d = self::root() . '/storage/update';
        if (!is_dir($d)) {
            @mkdir($d, 0770, true);
        }
        self::protect(self::root() . '/storage');
        return $d;
    }

    /**
     * Zakáže stiahnutie priečinka cez web. Na hostingu, kde súbory aplikácie
     * ležia priamo vo webovom priečinku, by inak bola záloha databázy
     * dostupná každému, kto uhádne jej meno.
     */
    public static function protect(string $dir): void
    {
        if (is_dir($dir) && !is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess',
                "# Nič z tohto priečinka sa cez web nesmie dať stiahnuť.\n"
              . "Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
        }
    }

    public static function maintenanceFile(): string
    {
        return self::root() . '/storage/maintenance.flag';
    }

    public static function inMaintenance(): bool
    {
        $f = self::maintenanceFile();
        if (!is_file($f)) {
            return false;
        }
        /* Údržba, ktorá visí dlhšie ako hodinu, je pozostatok spadnutej
           aktualizácie – systém by inak zostal zamknutý navždy. */
        if (time() - (int)@filemtime($f) > 3600) {
            @unlink($f);
            return false;
        }
        return true;
    }

    /** Čo je nainštalované (podľa poslednej aktualizácie). */
    public static function state(): array
    {
        $f = self::storage() . '/state.json';
        $s = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($s) ? $s : ['sha' => '', 'version' => app_version(), 'files' => []];
    }

    private static function saveState(array $s): void
    {
        file_put_contents(self::storage() . '/state.json',
            json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /* ------------------------------------------------------------------
     * PREDPOKLADY
     * ------------------------------------------------------------------ */

    /** Zoznam kontrol: [názov, ok, poznámka]. */
    public static function checks(): array
    {
        $out = [];
        $out[] = ['Rozbaľovanie archívov (ZipArchive)', class_exists('ZipArchive'),
                  'Hosting musí mať zapnuté rozšírenie PHP zip.'];
        $net = function_exists('curl_init') || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN);
        $out[] = ['Spojenie na GitHub (curl alebo allow_url_fopen)', $net,
                  'Hosting musí dovoliť PHP sťahovať z internetu.'];
        foreach ([self::root() . '/src', self::root() . '/pages', self::root() . '/views', self::publicDir()] as $d) {
            $out[] = ['Zápis do ' . self::rel($d), is_writable($d), 'Webový server musí môcť prepisovať súbory aplikácie.'];
        }
        $st = self::root() . '/storage';
        if (!is_dir($st)) {
            @mkdir($st, 0770, true);
        }
        $out[] = ['Zápis do storage/', is_dir($st) && is_writable($st), 'Sem idú zálohy a stiahnutý archív.'];
        $free = @disk_free_space(self::root());
        $out[] = ['Voľné miesto na disku (aspoň 50 MB)', $free === false || $free > 50 * 1024 * 1024,
                  $free === false ? 'Nedá sa zistiť.' : self::size((float)$free) . ' voľných.'];
        return $out;
    }

    /* ------------------------------------------------------------------
     * ČO JE NOVÉ
     * ------------------------------------------------------------------ */

    /**
     * Posledná verzia na GitHube.
     * @return array{ok:bool,message?:string,sha?:string,version?:string,date?:string,commits?:array}
     */
    public static function remote(): array
    {
        $repo = self::repo();
        $api  = 'https://api.github.com/repos/' . $repo;
        $c = self::http($api . '/commits/' . rawurlencode(self::branch()), 'application/vnd.github+json');
        if (!$c['ok']) {
            if (str_contains($c['error'], '409')) {
                return ['ok' => false, 'message' => 'Repozitár ' . h($repo) . ' je zatiaľ prázdny – nie je čo inštalovať.'];
            }
            return ['ok' => false, 'message' => 'GitHub neodpovedá: ' . h($c['error'])];
        }
        $commit = json_decode($c['body'], true);
        if (!is_array($commit) || empty($commit['sha'])) {
            return ['ok' => false, 'message' => 'Repozitár ' . h($repo) . ' alebo vetva ' . h(self::branch())
                . ' sa nenašli (pri súkromnom repozitári treba v config.php token).'];
        }
        $sha = (string)$commit['sha'];
        $v = self::http('https://raw.githubusercontent.com/' . $repo . '/' . $sha . '/VERSION', 'text/plain');
        $version = $v['ok'] ? trim($v['body']) : '';

        /* Zoznam zmien od nainštalovanej verzie (ak ju poznáme). */
        $commits = [];
        $mine = (string)(self::state()['sha'] ?? '');
        if ($mine !== '' && $mine !== $sha) {
            $cmp = self::http($api . '/compare/' . $mine . '...' . $sha, 'application/vnd.github+json');
            $d = $cmp['ok'] ? json_decode($cmp['body'], true) : null;
            foreach (array_reverse((array)($d['commits'] ?? [])) as $cm) {
                $commits[] = [
                    'message' => strtok((string)($cm['commit']['message'] ?? ''), "\n"),
                    'date'    => (string)($cm['commit']['author']['date'] ?? ''),
                ];
            }
        } elseif ($mine === '') {
            $commits[] = ['message' => strtok((string)($commit['commit']['message'] ?? ''), "\n"),
                          'date' => (string)($commit['commit']['author']['date'] ?? '')];
        }

        return ['ok' => true, 'sha' => $sha, 'version' => $version,
                'date' => (string)($commit['commit']['author']['date'] ?? ''), 'commits' => $commits];
    }

    /** Je na GitHube niečo iné, než je nainštalované? */
    public static function hasUpdate(array $remote): bool
    {
        if (empty($remote['ok'])) {
            return false;
        }
        $mine = (string)(self::state()['sha'] ?? '');
        if ($mine !== '') {
            return $mine !== $remote['sha'];
        }
        /* Inštalácia z archívu – sha nepoznáme, porovnáme aspoň verziu. */
        return ($remote['version'] ?? '') !== '' && version_compare((string)$remote['version'], app_version(), '>=');
    }

    /* ------------------------------------------------------------------
     * INŠTALÁCIA
     * ------------------------------------------------------------------ */

    /**
     * Nainštaluje presne daný commit. Vráti priebeh po krokoch.
     * @return array{ok:bool,steps:array<int,array{0:string,1:bool,2:string}>}
     */
    public static function install(string $sha, bool $withDbBackup = true): array
    {
        $steps = [];
        $step = static function (string $what, bool $ok, string $note = '') use (&$steps): void {
            $steps[] = [$what, $ok, $note];
        };

        if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
            $step('Overenie verzie', false, 'Neplatný identifikátor verzie.');
            return ['ok' => false, 'steps' => $steps];
        }
        @set_time_limit(600);
        @ignore_user_abort(true);

        $lock = fopen(self::storage() . '/update.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $step('Zámok', false, 'Aktualizácia už beží.');
            return ['ok' => false, 'steps' => $steps];
        }

        $work = self::storage() . '/work';
        self::rmrf($work);
        @mkdir($work, 0770, true);

        try {
            /* 1. stiahnutie */
            $zipFile = $work . '/package.zip';
            $token   = (string)cfg('update.token', '');
            $url = $token !== ''
                ? 'https://api.github.com/repos/' . self::repo() . '/zipball/' . $sha
                : 'https://codeload.github.com/' . self::repo() . '/zip/' . $sha;
            $dl = self::http($url, 'application/octet-stream', $zipFile);
            if (!$dl['ok']) {
                throw new RuntimeException('Stiahnutie zlyhalo: ' . $dl['error']);
            }
            $step('Stiahnutie archívu', true, self::size((float)filesize($zipFile)));

            /* 2. rozbalenie a kontrola */
            $zip = new ZipArchive();
            if ($zip->open($zipFile) !== true) {
                throw new RuntimeException('Archív je poškodený.');
            }
            $zip->extractTo($work . '/new');
            $zip->close();
            $dirs = glob($work . '/new/*', GLOB_ONLYDIR) ?: [];
            $src  = count($dirs) === 1 ? $dirs[0] : $work . '/new';
            foreach (['src/bootstrap.php', 'public/index.php', 'install/wms.sql', 'VERSION'] as $must) {
                if (!is_file($src . '/' . $must)) {
                    throw new RuntimeException('V archíve chýba ' . $must . ' – to nie je tento systém.');
                }
            }
            $newVersion = trim((string)file_get_contents($src . '/VERSION'));
            $files = self::listFiles($src);
            $step('Kontrola archívu', true, 'verzia ' . $newVersion . ', ' . count($files) . ' súborov');

            /* 3. zálohy */
            $bdir = self::root() . '/storage/backups';
            if (!is_dir($bdir)) {
                @mkdir($bdir, 0770, true);
            }
            self::protect(self::root() . '/storage');
            $stamp   = date('Y-m-d_His');
            $fBackup = $bdir . '/subory_' . app_version() . '_' . $stamp . '.zip';
            $nb = self::backupFiles($fBackup, $files, self::state()['files'] ?? []);
            $step('Záloha súborov', true, basename($fBackup) . ' (' . $nb . ' súborov)');
            if ($withDbBackup) {
                $dbFile = $bdir . '/databaza_' . app_version() . '_' . $stamp . '.sql.gz';
                $t = self::backupDb($dbFile);
                $step('Záloha databázy', true, basename($dbFile) . ' (' . $t . ' tabuliek)');
            }

            /* 4. údržba */
            file_put_contents(self::maintenanceFile(), date('c') . ' ' . $newVersion);
            $step('Zapnutá údržba', true, 'ostatní používatelia teraz vidia „prebieha aktualizácia"');

            /* 5. súbory */
            try {
                $n = 0;
                foreach ($files as $rel) {
                    $dst = self::target($rel);
                    if ($dst === null) {
                        continue;
                    }
                    $dir = dirname($dst);
                    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                        throw new RuntimeException('Nedá sa vytvoriť priečinok ' . self::rel($dir));
                    }
                    $tmp = $dst . '.upd-' . getmypid();
                    if (!@copy($src . '/' . $rel, $tmp) || !@rename($tmp, $dst)) {
                        @unlink($tmp);
                        throw new RuntimeException('Nedá sa zapísať ' . self::rel($dst));
                    }
                    $n++;
                }
                $step('Nové súbory', true, $n . ' súborov');

                /* 6. súbory, ktoré v novej verzii nie sú */
                $old = (array)(self::state()['files'] ?? []);
                $gone = array_diff($old, $files);
                $del = 0;
                foreach ($gone as $rel) {
                    $own = false;
                    foreach (self::OWNED as $p) {
                        if (str_starts_with($rel, $p)) {
                            $own = true;
                        }
                    }
                    $dst = $own ? self::target($rel) : null;
                    if ($dst !== null && is_file($dst) && @unlink($dst)) {
                        $del++;
                    }
                }
                $step('Odstránené staré súbory', true, $del . ' súborov');
            } catch (Throwable $e) {
                $back = self::restoreFiles($fBackup);
                $step('Vrátenie súborov zo zálohy', $back, $back ? 'pôvodná verzia je späť' : 'obnovte ručne zo zálohy ' . basename($fBackup));
                throw $e;
            }

            /* Pri ďalšom požiadavku sa musí načítať nový kód. */
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            /* 7. databáza */
            $sql = (string)file_get_contents($src . '/install/wms.sql');
            $res = SqlScript::run(DB::pdo(), $sql);
            $problems = array_filter($res['rows'], static fn($r) => isset($r['Nepodarilo sa']));
            $step('Dorovnanie databázy', $res['ok'],
                  $res['ok']
                      ? $res['count'] . ' príkazov' . ($problems ? ', upozornenia: ' . count($problems) : '')
                      : $res['error']);
            foreach ($problems as $p) {
                $step('  upozornenie', true, $p['Nepodarilo sa'] . ' – ' . ($p['Čoho sa to týka'] ?? ''));
            }

            self::saveState(['sha' => $sha, 'version' => $newVersion, 'installed_at' => date('c'),
                             'installed_by' => Auth::id(), 'files' => $files]);
            $obs = self::cleanupObsolete();
            if ($obs) {
                $step('Odstránené nepoužívané súbory kódu', true, $obs . ' súborov');
            }
            Audit::log('SYSTEM', 0, 'UPDATE', 'Aktualizácia na verziu ' . $newVersion . ' (' . substr($sha, 0, 7) . ')');
            $ok = $res['ok'];
        } catch (Throwable $e) {
            $step('Chyba', false, $e->getMessage());
            $ok = false;
        } finally {
            @unlink(self::maintenanceFile());
            self::rmrf($work);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $step('Údržba vypnutá', true);
        return ['ok' => $ok, 'steps' => $steps];
    }

    /**
     * Zmaže súbory kódu, ktoré nová verzia už neobsahuje (napr. premenované
     * štýly). Berie sa zoznam súborov z poslednej inštalácie; mažú sa len
     * .php/.css/.js v priečinkoch, ktoré patria systému – nič iné.
     * Vráti počet zmazaných súborov.
     */
    public static function cleanupObsolete(): int
    {
        $st = self::state();
        $files = (array)($st['files'] ?? []);
        /* Zoznam musí patriť práve bežiacej verzii – po ručnom rozbalení
           novšieho zipu by inak zmazal jeho nové súbory. */
        if (!$files || (string)($st['version'] ?? '') !== app_version()) {
            return 0;
        }
        $keep = array_flip($files);
        $n = 0;
        $dirs = ['src' => self::root() . '/src', 'pages' => self::root() . '/pages',
                 'views' => self::root() . '/views',
                 'public/assets/css' => self::publicDir() . '/assets/css',
                 'public/assets/js' => self::publicDir() . '/assets/js'];
        foreach ($dirs as $rel => $abs) {
            foreach (glob($abs . '/*.{php,css,js}', GLOB_BRACE) ?: [] as $f) {
                if (!isset($keep[$rel . '/' . basename($f)]) && @unlink($f)) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /* ------------------------------------------------------------------
     * POMOCNÉ
     * ------------------------------------------------------------------ */

    /** Kam patrí súbor z repozitára; null = nepatrí nikam (chránený). */
    private static function target(string $rel): ?string
    {
        foreach (self::KEEP as $k) {
            if ($rel === rtrim($k, '/') || str_starts_with($rel, $k)) {
                return null;
            }
        }
        if (str_contains($rel, '..') || str_contains($rel, '__pycache__')) {
            return null;
        }
        if (str_starts_with($rel, 'public/')) {
            return self::publicDir() . '/' . substr($rel, 7);
        }
        return self::root() . '/' . $rel;
    }

    /** Všetky súbory v priečinku ako relatívne cesty. */
    private static function listFiles(string $base): array
    {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($base) + 1));
                if (self::target($rel) !== null) {
                    $out[] = $rel;
                }
            }
        }
        sort($out);
        return $out;
    }

    /** Zálohuje súbory, ktoré aktualizácia prepíše alebo zmaže. */
    private static function backupFiles(string $zipPath, array $newFiles, array $oldFiles): int
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Zálohu súborov sa nepodarilo založiť.');
        }
        $n = 0;
        foreach (array_unique(array_merge($newFiles, $oldFiles)) as $rel) {
            $p = self::target($rel);
            if ($p !== null && is_file($p)) {
                $zip->addFile($p, $rel);
                $n++;
            }
        }
        if ($n === 0) {
            $zip->addFromString('PRAZDNE.txt', 'Nebolo čo zálohovať.');
        }
        if (!$zip->close()) {
            throw new RuntimeException('Zálohu súborov sa nepodarilo uložiť.');
        }
        return $n;
    }

    /** Vráti súbory zo zálohy (pri chybe počas kopírovania). */
    public static function restoreFiles(string $zipPath): bool
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return false;
        }
        $ok = true;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $rel = (string)$zip->getNameIndex($i);
            $dst = self::target($rel);
            if ($dst === null) {
                continue;
            }
            $data = $zip->getFromIndex($i);
            if ($data === false || @file_put_contents($dst, $data) === false) {
                $ok = false;
            }
        }
        $zip->close();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        return $ok;
    }

    /**
     * Záloha databázy do storage/backups (napr. pred vymazaním dát).
     * Vráti cestu k súboru; súbor je na stránke Aktualizácia systému.
     */
    public static function backupDatabase(string $tag): string
    {
        $bdir = self::root() . '/storage/backups';
        if (!is_dir($bdir) && !@mkdir($bdir, 0770, true) && !is_dir($bdir)) {
            throw new RuntimeException('Priečinok na zálohy sa nepodarilo vytvoriť.');
        }
        self::protect(self::root() . '/storage');
        @set_time_limit(0);
        $file = $bdir . '/databaza_' . $tag . '_' . date('Y-m-d_His') . '.sql.gz';
        self::backupDb($file);
        return $file;
    }

    /** Záloha databázy čistým PHP (hosting často nemá mysqldump). Vráti počet tabuliek. */
    private static function backupDb(string $file): int
    {
        $pdo = DB::pdo();
        $gz  = gzopen($file, 'wb6');
        if (!$gz) {
            throw new RuntimeException('Zálohu databázy sa nepodarilo založiť.');
        }
        gzwrite($gz, "-- Záloha databázy WMS " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as [$t]) {
            $create = $pdo->query('SHOW CREATE TABLE `' . str_replace('`', '``', $t) . '`')->fetch(PDO::FETCH_NUM);
            gzwrite($gz, "DROP TABLE IF EXISTS `$t`;\n" . $create[1] . ";\n\n");
            $st = $pdo->query('SELECT * FROM `' . str_replace('`', '``', $t) . '`', PDO::FETCH_NUM);
            $batch = [];
            foreach ($st as $row) {
                $batch[] = '(' . implode(',', array_map(
                    static fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ')';
                if (count($batch) >= 200) {
                    gzwrite($gz, "INSERT INTO `$t` VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                gzwrite($gz, "INSERT INTO `$t` VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            gzwrite($gz, "\n");
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
        return count($tables);
    }

    /**
     * HTTP GET. Pri $saveTo uloží telo do súboru.
     * @return array{ok:bool,body:string,error:string}
     */
    public static function http(string $url, string $accept, ?string $saveTo = null): array
    {
        $headers = ['User-Agent: WMS-updater', 'Accept: ' . $accept];
        $token = (string)cfg('update.token', '');
        if ($token !== '' && (str_contains($url, 'api.github.com') || str_contains($url, 'raw.githubusercontent.com'))) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $fh = $saveTo ? fopen($saveTo, 'wb') : null;
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT        => 300,
                CURLOPT_FAILONERROR    => true,
            ]);
            if ($fh) {
                curl_setopt($ch, CURLOPT_FILE, $fh);
            } else {
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            }
            $body = curl_exec($ch);
            $err  = $body === false ? curl_error($ch) : '';
            unset($ch);   /* curl_close() je od PHP 8.5 zastaraná a od 8.0 nič nerobí */
            if ($fh) {
                fclose($fh);
            }
            return ['ok' => $body !== false, 'body' => $fh ? '' : (string)$body, 'error' => $err];
        }
        $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'timeout' => 300,
                                                 'ignore_errors' => false, 'follow_location' => 1]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            return ['ok' => false, 'body' => '', 'error' => 'požiadavka zlyhala'];
        }
        if ($saveTo) {
            file_put_contents($saveTo, $body);
            $body = '';
        }
        return ['ok' => true, 'body' => $body, 'error' => ''];
    }

    private static function rmrf(string $d): void
    {
        if (!is_dir($d)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS),
                                            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($d);
    }

    public static function rel(string $p): string
    {
        $r = self::root();
        return str_starts_with($p, $r) ? ltrim(substr($p, strlen($r)), '/') ?: '.' : $p;
    }

    public static function size(float $b): string
    {
        return $b > 1048576 ? number_format($b / 1048576, 1, ',', ' ') . ' MB'
                            : number_format($b / 1024, 0, ',', ' ') . ' kB';
    }
}

/**
 * Spustí SQL skript (install/wms.sql) cez PDO – vrátane blokov
 * DELIMITER $$ … $$, ktoré sú pre konzolu mysql, nie pre server.
 * Príkazy CREATE DATABASE a USE preskočí: databáza je tá z config.php.
 */
final class SqlScript
{
    /** @return array{ok:bool,count:int,error:string,rows:array} */
    public static function run(PDO $pdo, string $sql): array
    {
        $count = 0;
        $rows  = [];
        foreach (self::split($sql) as $st) {
            if (preg_match('/^\s*(CREATE\s+DATABASE|USE)\b/i', $st)) {
                continue;
            }
            try {
                $q = $pdo->query($st);
                $count++;
                if ($q !== false && $q->columnCount() > 0) {
                    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $rows[] = $r;
                    }
                }
                if ($q !== false) {
                    $q->closeCursor();
                }
            } catch (Throwable $e) {
                return ['ok' => false, 'count' => $count,
                        'error' => 'príkaz č. ' . ($count + 1) . ': ' . $e->getMessage(), 'rows' => $rows];
            }
        }
        return ['ok' => true, 'count' => $count, 'error' => '', 'rows' => $rows];
    }

    /** Rozdelí skript na príkazy podľa aktuálneho oddeľovača, mimo reťazcov a komentárov. */
    public static function split(string $sql): array
    {
        $out = [];
        $delim = ';';
        $buf = '';
        $len = strlen($sql);
        $i = 0;
        $quote = null;
        while ($i < $len) {
            /* DELIMITER na začiatku riadka */
            if ($quote === null && ($i === 0 || $sql[$i - 1] === "\n")
                && strncasecmp(substr($sql, $i, 10), 'DELIMITER ', 10) === 0) {
                $eol = strpos($sql, "\n", $i);
                $eol = $eol === false ? $len : $eol;
                $delim = trim(substr($sql, $i + 10, $eol - $i - 10));
                $i = $eol + 1;
                continue;
            }
            $ch = $sql[$i];
            if ($quote !== null) {
                $buf .= $ch;
                if ($ch === '\\' && $quote !== '`' && $i + 1 < $len) {
                    $buf .= $sql[$i + 1];
                    $i += 2;
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                }
                $i++;
                continue;
            }
            /* komentáre */
            if ($ch === '-' && substr($sql, $i, 2) === '--' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $eol = strpos($sql, "\n", $i);
                $i = $eol === false ? $len : $eol;
                continue;
            }
            if ($ch === '#') {
                $eol = strpos($sql, "\n", $i);
                $i = $eol === false ? $len : $eol;
                continue;
            }
            if ($ch === '/' && substr($sql, $i, 2) === '/*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 2;
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $buf .= $ch;
                $i++;
                continue;
            }
            if (substr($sql, $i, strlen($delim)) === $delim) {
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
                $i += strlen($delim);
                continue;
            }
            $buf .= $ch;
            $i++;
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }
}
