<?php
declare(strict_types=1);
/**
 * Inštalácia WMS na nový server.
 *
 *   1. prístup k databáze → zapíše config.php
 *   2. vytvorí tabuľky (install/wms.sql)
 *   3. spoločnosť, správca, názov a logo systému, licenčný kód
 *
 * Funguje len kým systém nemá ani jedného používateľa. Potom sa vypne
 * natrvalo (storage/install.lock) – nič sa ním nedá prepísať.
 */
$ROOT   = dirname(__DIR__);
$CONFIG_FILE = $ROOT . '/config.php';
$LOCK   = $ROOT . '/storage/install.lock';

if (is_file($LOCK)) {
    http_response_code(404);
    exit('Systém je nainštalovaný.');
}

$err = '';
$ok  = '';

function ih(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** Ochrana formulárov inštalácie (vlastná – systém ešte nebeží). */
function inst_token(): string
{
    /* po načítaní systému platí jeho token (bootstrap overuje každý POST sám) */
    if (defined('WMS_BOOTSTRAPPED')) {
        return csrf_token();
    }
    /* Pred spustením systému bez relácie PHP: token je v cookie len pre
       priečinok inštalátora (double-submit). Relácia by sa na hostingu
       s viacerými aplikáciami na jednej doméne mohla prepísať. */
    static $t = null;
    if ($t !== null) {
        return $t;
    }
    $c = (string)($_COOKIE[inst_cookie()] ?? '');
    $t = preg_match('/^[a-f0-9]{32}$/', $c) ? $c : bin2hex(random_bytes(16));
    if ($c !== $t && !headers_sent()) {
        /* cesta „/" a meno podľa priečinka inštalácie: na hostingu, kde sa
           /wms-demo/install.php prepisuje na /wms-demo/public/install.php,
           by cookie s cestou priečinka prehliadač späť neposlal */
        setcookie(inst_cookie(), $t, ['expires' => time() + 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }
    return $t;
}

function inst_cookie(): string
{
    return 'wms_inst_' . substr(hash('sha256', dirname(__DIR__)), 0, 8);
}

/** false = formulár bez platného tokenu (stránka sa ukáže znova aj s vyplnenými údajmi) */
function inst_check(): bool
{
    if (defined('WMS_BOOTSTRAPPED')) {
        csrf_verify();
        return true;
    }
    $c = (string)($_COOKIE[inst_cookie()] ?? '');
    return $c !== '' && hash_equals($c, (string)($_POST['csrf'] ?? ''));
}
inst_token();      /* cookie s tokenom sa musí poslať skôr, než začne výpis stránky */

/**
 * Kto inštaláciu začal, ten ju dokončí. Po zápise config.php dostane
 * prehliadač náhodný kľúč (cookie) a na serveri ostane jeho odtlačok.
 * Cudzí človek, ktorý by otvoril install.php medzi zápisom config.php
 * a založením správcu, sa musí preukázať heslom k databáze.
 */
function inst_owner_ok(string $root): bool
{
    $f = $root . '/storage/install.owner';
    $c = (string)($_COOKIE[inst_cookie() . 'o'] ?? '');
    return is_file($f) && $c !== '' && hash_equals(trim((string)file_get_contents($f)), hash('sha256', $c));
}

function inst_owner_grant(string $root): void
{
    if (!is_dir($root . '/storage')) {
        @mkdir($root . '/storage', 0750, true);
    }
    $k = bin2hex(random_bytes(24));
    @file_put_contents($root . '/storage/install.owner', hash('sha256', $k));
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    setcookie(inst_cookie() . 'o', $k, ['expires' => time() + 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict',
                               'secure' => $https]);
    $_COOKIE[inst_cookie() . 'o'] = $k;
}

/* ------------------------------------------------------------------
   KROK 1 – databáza (kým config.php nie je, alebo sa podľa neho nedá
   pripojiť – napr. skopírovaný vzor s nesprávnym heslom)
   ------------------------------------------------------------------ */
$cfgOld = [];
$cfgBroken = '';
if (is_file($CONFIG_FILE)) {
    $cfgOld = (static function (string $f): array {
        $c = include $f;
        return is_array($c) ? $c : [];
    })($CONFIG_FILE);
    $d = (array)($cfgOld['db'] ?? []);
    try {
        new PDO('mysql:host=' . ($d['host'] ?? '') . ';port=' . (int)($d['port'] ?? 3306) . ';dbname=' . ($d['name'] ?? '')
                . ';charset=utf8mb4', (string)($d['user'] ?? ''), (string)($d['pass'] ?? ''),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    } catch (Throwable $e) {
        $cfgBroken = $e->getMessage();
    }
}
if (!is_file($CONFIG_FILE) || $cfgBroken !== '') {
    /* Po úplnom resete (aj s nastavením) pokračuje len prehliadač, ktorý ho spustil –
       inak by si server mohol nainštalovať ktokoľvek, kto otvorí install.php. */
    if (is_file($ROOT . '/storage/install.owner') && !inst_owner_ok($ROOT)) {
        install_page('Inštalácia – overenie', function () {
            echo '<div class="err">Inštaláciu dokončí len prehliadač, v ktorom sa začala.</div><p class="lead">Ak to už nejde, '
               . 'zmažte na serveri súbor <b>storage/install.owner</b> a obnovte stránku.</p>';
        });
        exit;
    }
    $isLocal = in_array(strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?? ''), ['localhost', '127.0.0.1', '::1'], true)
        || preg_match('/^(10|192\.168|172\.(1[6-9]|2\d|3[01]))\./', (string)($_SERVER['HTTP_HOST'] ?? ''));
    $pv = static fn(string $k, string $d = ''): string => is_string($_POST[$k] ?? null) ? trim((string)$_POST[$k]) : $d;
    $od = (array)($cfgOld['db'] ?? []);
    $db = ['host' => $pv('host', (string)($od['host'] ?? '127.0.0.1')), 'port' => $pv('port', (string)($od['port'] ?? '3306')),
           'name' => $pv('name', (string)($od['name'] ?? 'wms')),
           'user' => $pv('user', (string)($od['user'] ?? '')), 'pass' => (string)($_POST['pass'] ?? ''), 'url' => $pv('url'),
           'https' => ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? !empty($_POST['https']) : !$isLocal,
           'timeout' => $pv('timeout', '8'),
           'smtp_host' => $pv('smtp_host'), 'smtp_port' => $pv('smtp_port', '587'), 'smtp_enc' => $pv('smtp_enc', 'STARTTLS'),
           'smtp_user' => $pv('smtp_user'), 'smtp_pass' => (string)($_POST['smtp_pass'] ?? ''), 'smtp_from' => $pv('smtp_from'),
           'smtp_name' => $pv('smtp_name', 'WMS'), 'admin_mail' => $pv('admin_mail'),
           'op_name' => $pv('op_name'), 'op_email' => $pv('op_email')];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        try {
            if (!inst_check()) {
                throw new RuntimeException('Bezpečnostný kód formulára vypršal (alebo prehliadač neposlal cookie). '
                    . 'Údaje ostali vyplnené – doplňte heslá a kliknite znova.');
            }
            if (!preg_match('/^[A-Za-z0-9.\-]{1,253}$/', (string)$db['host']) || (int)$db['port'] < 1 || (int)$db['port'] > 65535) {
                throw new RuntimeException('Server databázy zadajte ako meno alebo IP adresu (napr. localhost) a port 1–65535.');
            }
            if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', (string)$db['name'])) {
                throw new RuntimeException('Názov databázy môže obsahovať len písmená, čísla, _ a -.');
            }
            $dsn = 'mysql:host=' . $db['host'] . ';port=' . (int)$db['port'] . ';charset=utf8mb4';
            $pdo = new PDO($dsn, (string)$db['user'], (string)$db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            /* databáza nemusí existovať – skúsime ju založiť (na hostingoch to často nejde, vtedy už je) */
            try {
                $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $db['name'] . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            } catch (Throwable) {
            }
            $pdo->exec('USE `' . $db['name'] . '`');

            $url = rtrim(trim((string)$db['url']), '/');
            if ($url !== '' && !preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~/\-]*)?$#', $url)) {
                throw new RuntimeException('Adresa systému musí byť napr. https://wms.firma.sk alebo http://localhost/wms.');
            }
            foreach (['smtp_from', 'admin_mail', 'op_email'] as $em) {
                if ($db[$em] !== '' && !filter_var($db[$em], FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Neplatná e-mailová adresa: ' . $db[$em]);
                }
            }
            if ($db['smtp_host'] !== '' && !preg_match('/^[A-Za-z0-9.\-]{1,253}$/', $db['smtp_host'])) {
                throw new RuntimeException('SMTP server zadajte ako meno alebo IP adresu (napr. smtp.firma.sk).');
            }

            $sample = (string)file_get_contents($ROOT . '/config.sample.php');
            /* Hodnota sa mení len vo svojej sekcii ('db' => [...], 'smtp' => [...]) – kľúče
               ako host, port či password sú vo viacerých sekciách. */
            $set = static function (string $cfg, string $sec, string $k, $v): string {
                if (!preg_match("/'" . $sec . "'\s*=>\s*\[(.*?)\n    \],/s", $cfg, $m, PREG_OFFSET_CAPTURE)) {
                    return $cfg;
                }
                $body = $m[1][0];
                $lit = is_bool($v) ? ($v ? 'true' : 'false') : (is_int($v) ? (string)$v : var_export((string)$v, true));
                $new = preg_replace("/('" . $k . "'\s*=>\s*)(?:'(?:[^'\\\\]|\\\\.)*'|true|false|[0-9*\s]+(?=,))/", '${1}' . str_replace('$', '\\$', $lit), $body, 1) ?? $body;
                return substr($cfg, 0, $m[1][1]) . $new . substr($cfg, $m[1][1] + strlen($body));
            };
            $cfg = $set($sample, 'db', 'host', (string)$db['host']);
            $cfg = $set($cfg, 'db', 'port', (int)$db['port']);
            $cfg = $set($cfg, 'db', 'name', (string)$db['name']);
            $cfg = $set($cfg, 'db', 'user', (string)$db['user']);
            $cfg = $set($cfg, 'db', 'pass', (string)$db['pass']);
            $cfg = $set($cfg, 'app', 'base_url', $url);
            $cfg = $set($cfg, 'app', 'force_https', (bool)$db['https']);
            $cfg = $set($cfg, 'app', 'session_timeout', max(1, min(24, (int)$db['timeout'])) * 3600);
            $cfg = $set($cfg, 'smtp', 'host', $db['smtp_host']);
            $cfg = $set($cfg, 'smtp', 'port', max(1, min(65535, (int)$db['smtp_port'])));
            $cfg = $set($cfg, 'smtp', 'encryption', in_array($db['smtp_enc'], ['STARTTLS', 'ssl', ''], true) ? $db['smtp_enc'] : 'STARTTLS');
            $cfg = $set($cfg, 'smtp', 'username', $db['smtp_user']);
            $cfg = $set($cfg, 'smtp', 'password', $db['smtp_pass']);
            $cfg = $set($cfg, 'smtp', 'from_email', $db['smtp_from']);
            $cfg = $set($cfg, 'smtp', 'from_name', mb_substr($db['smtp_name'], 0, 60));
            if ($db['smtp_from'] !== '') {
                $cfg = $set($cfg, 'mail', 'from', $db['smtp_from']);
            }
            $cfg = $set($cfg, 'mail', 'admin_to', $db['admin_mail']);
            $cfg = $set($cfg, 'legal', 'operator', mb_substr($db['op_name'], 0, 120));
            $cfg = $set($cfg, 'legal', 'email', $db['op_email']);
            if (!str_starts_with($cfg, '<?php')) {
                throw new RuntimeException('Vzor nastavení (config.sample.php) je poškodený.');
            }
            $cfg = str_replace("/* VZOR NASTAVENIA – skopírujte ako config.php a doplňte údaje.\n   Aktualizácia config.php nikdy neprepíše. */",
                               '/* Nastavenie vytvorila inštalácia ' . date('d.m.Y H:i') . '. Aktualizácia ho neprepíše. */', $cfg);
            if (@file_put_contents($CONFIG_FILE, $cfg) === false) {
                $err = 'Súbor config.php sa nedá zapísať (priečinok nie je zapisovateľný). Vytvorte ho ručne s týmto obsahom '
                     . 'a obnovte stránku:<pre style="max-height:300px;overflow:auto;background:#f4f6f8;padding:10px;font-size:12px">'
                     . ih($cfg) . '</pre>';
            } else {
                @chmod($CONFIG_FILE, 0640);
                inst_owner_grant($ROOT);
                header('Location: install.php');
                exit;
            }
        } catch (Throwable $e) {
            $err = ($e instanceof PDOException ? 'Pripojenie k databáze zlyhalo: ' : '') . ih($e->getMessage());
        }
    }
    if ($err === '' && $cfgBroken !== '') {
        $err = 'Podľa súboru config.php sa k databáze nedá pripojiť (' . ih($cfgBroken) . '). Zadajte správne údaje – '
             . 'config.php sa prepíše. Databázu najprv vytvorte prázdnu (napr. v phpMyAdmin).';
    }
    install_page('Inštalácia – databáza', function () use ($db, $err, $ROOT) {
        $checks = [
            'PHP 8.1 alebo novší'     => version_compare(PHP_VERSION, '8.1', '>='),
            'rozšírenie pdo_mysql'    => extension_loaded('pdo_mysql'),
            'rozšírenie mbstring'     => extension_loaded('mbstring'),
            'rozšírenie openssl (licencia)' => extension_loaded('openssl'),
            'rozšírenie curl (aktualizácie)' => extension_loaded('curl'),
            'rozšírenie zip (aktualizácie)'  => extension_loaded('zip'),
            'zapisovateľný priečinok storage/' => is_dir($ROOT . '/storage') ? is_writable($ROOT . '/storage') : is_writable($ROOT),
        ];
        echo '<h2>1. Požiadavky</h2><ul class="chk">';
        foreach ($checks as $k => $v) {
            echo '<li class="' . ($v ? 'y' : 'n') . '">' . ($v ? '✓' : '✗') . ' ' . ih($k) . '</li>';
        }
        echo '</ul>';
        if ($err !== '') {
            echo '<div class="err">' . $err . '</div>';
        }
        ?>
        <h2>2. Databáza</h2>
        <p class="lead">Databázu (prázdnu) a používateľa si vytvorte na hostingu vopred. Tabuľky založí inštalácia.</p>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= ih(inst_token()) ?>">
          <div class="g2"><label>Server<input name="host" value="<?= ih((string)$db['host']) ?>" required></label>
            <label>Port<input name="port" value="<?= ih((string)$db['port']) ?>" required></label></div>
          <label>Názov databázy<input name="name" value="<?= ih((string)$db['name']) ?>" required></label>
          <div class="g2"><label>Používateľ<input name="user" value="<?= ih((string)$db['user']) ?>" required autocomplete="off"></label>
            <label>Heslo<input name="pass" type="password" value="" autocomplete="new-password"></label></div>
          <h2>3. Systém</h2>
          <label>Adresa systému (odporúčané – potrebuje ju e-mail na obnovu hesla)<input name="url" value="<?= ih((string)$db['url']) ?>"
                 placeholder="https://wms.firma.sk alebo http://localhost/wms"></label>
          <div class="g2">
            <label>Odhlásenie po nečinnosti (hodín)<input name="timeout" type="number" min="1" max="24" value="<?= ih((string)$db['timeout']) ?>"></label>
            <label style="display:flex;gap:8px;align-items:center;margin-top:26px"><input type="checkbox" name="https" value="1"
                   style="width:auto" <?= $db['https'] ? 'checked' : '' ?>> Vynútiť HTTPS (vypnite pri lokálnom serveri bez certifikátu)</label>
          </div>
          <h2>4. E-mail (SMTP) – nepovinné</h2>
          <p class="lead">Na obnovu zabudnutého hesla a upozornenia. Dá sa doplniť aj neskôr v config.php.</p>
          <div class="g2"><label>SMTP server<input name="smtp_host" value="<?= ih((string)$db['smtp_host']) ?>" placeholder="smtp.firma.sk"></label>
            <div class="g2"><label>Port<input name="smtp_port" value="<?= ih((string)$db['smtp_port']) ?>"></label>
              <label>Šifrovanie<select name="smtp_enc">
                <?php foreach (['STARTTLS' => 'STARTTLS (587)', 'ssl' => 'SSL (465)', '' => 'bez šifrovania'] as $ek => $en): ?>
                  <option value="<?= ih($ek) ?>" <?= $db['smtp_enc'] === $ek ? 'selected' : '' ?>><?= ih($en) ?></option>
                <?php endforeach; ?></select></label></div></div>
          <div class="g2"><label>Používateľ<input name="smtp_user" value="<?= ih((string)$db['smtp_user']) ?>" autocomplete="off"></label>
            <label>Heslo<input name="smtp_pass" type="password" value="" autocomplete="new-password"></label></div>
          <div class="g2"><label>Odosielateľ (e-mail)<input name="smtp_from" value="<?= ih((string)$db['smtp_from']) ?>" placeholder="wms@firma.sk"></label>
            <label>Meno odosielateľa<input name="smtp_name" value="<?= ih((string)$db['smtp_name']) ?>"></label></div>
          <label>Kam posielať upozornenia na chyby systému (e-mail správcu)<input name="admin_mail" value="<?= ih((string)$db['admin_mail']) ?>"></label>
          <h2>5. Prevádzkovateľ (ochrana osobných údajov) – nepovinné</h2>
          <div class="g2"><label>Firma<input name="op_name" value="<?= ih((string)$db['op_name']) ?>"></label>
            <label>Kontaktný e-mail<input name="op_email" value="<?= ih((string)$db['op_email']) ?>"></label></div>
          <button>Uložiť nastavenie a pokračovať</button>
        </form>
        <?php
    });
    exit;
}

/* ------------------------------------------------------------------
   KROK 2 a 3 – tabuľky, správca, značka, licencia
   ------------------------------------------------------------------ */
define('WMS_INSTALLER', true);   /* bez presmerovania na seba samého */
require $ROOT . '/src/bootstrap.php';

try {
    $hasUsers = (int)DB::val("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'", [], 0) > 0;
    $users = $hasUsers ? (int)DB::val('SELECT COUNT(*) FROM users', [], 0) : 0;
} catch (Throwable $e) {
    install_page('Inštalácia', function () use ($e) {
        echo '<div class="err">Pripojenie k databáze podľa config.php zlyhalo: ' . ih($e->getMessage())
           . '<br>Opravte config.php (alebo ho zmažte a spustite inštaláciu znova).</div>';
    });
    exit;
}
if (!is_dir($ROOT . '/storage')) {
    @mkdir($ROOT . '/storage', 0750, true);
}
if ($users > 0) {
    @file_put_contents($LOCK, date('c'));
    http_response_code(404);
    exit('Systém je nainštalovaný.');
}

/* overenie, že inštaláciu dokončuje ten, kto ju začal (alebo kto pozná heslo k databáze) */
/* Databáza bez hesla (XAMPP, lokálny vývoj): overenie heslom nemá zmysel – pustí sa
   len z toho istého počítača, nikdy zo siete. */
$instLocal = in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true);
if (!inst_owner_ok($ROOT) && (string)cfg('db.pass', '') === '' && $instLocal) {
    inst_owner_grant($ROOT);
}
if (!inst_owner_ok($ROOT)) {
    $pw = (string)($_POST['dbpass'] ?? '');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['act'] ?? '') === 'owner') {
        usleep(700000);
        if ($pw !== '' && hash_equals((string)cfg('db.pass', ''), $pw)) {
            inst_owner_grant($ROOT);
            header('Location: install.php');
            exit;
        }
    }
    install_page('Inštalácia – overenie', function () use ($pw) {
        echo '<h2>Overenie</h2><p class="lead">Inštaláciu dokončí len ten, kto ju začal. Zadajte heslo k databáze '
           . 'z config.php.' . ((string)cfg('db.pass', '') === '' ? ' Databáza je bez hesla – inštaláciu v tom prípade '
           . 'dokončíte len priamo na serveri (http://localhost/…).' : '') . '</p>' . ($pw !== '' ? '<div class="err">Heslo nesedí.</div>' : '')
           . '<form method="post"><input type="hidden" name="csrf" value="' . ih(inst_token()) . '">'
           . '<input type="hidden" name="act" value="owner"><label>Heslo k databáze<input name="dbpass" type="password" '
           . 'autocomplete="off" required></label><button>Pokračovať</button></form>';
    });
    exit;
}

/* tabuľky */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    inst_check();
}
if (!$hasUsers || (($_POST['act'] ?? '') === 'sql')) {
    $sql = (string)file_get_contents($ROOT . '/install/wms.sql');
    @set_time_limit(300);
    $res = SqlScript::run(DB::pdo(), $sql);
    if (!$res['ok']) {
        install_page('Inštalácia – tabuľky', function () use ($res) {
            echo '<div class="err">Vytvorenie tabuliek zlyhalo: ' . ih($res['error']) . '</div>'
               . '<form method="post"><input type="hidden" name="csrf" value="' . ih(inst_token()) . '"><input type="hidden" name="act" value="sql"><button>Skúsiť znova</button></form>';
        });
        exit;
    }
    header('Location: install.php?tables=1');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['act'] ?? '') === 'finish') {
    $in = $_POST;
    $username = trim((string)($in['username'] ?? ''));
    $email    = trim((string)($in['email'] ?? ''));
    $fullName = trim((string)($in['full_name'] ?? ''));
    $pass     = (string)($in['password'] ?? '');
    $compName = trim((string)($in['company_name'] ?? ''));
    $compCode = strtoupper(trim((string)($in['company_code'] ?? '')));
    $demo     = !empty($in['demo']);
    /* s ukážkovými dátami je vlastná spoločnosť nepovinná (založí sa neskôr) */
    $ownComp  = $compName !== '' || $compCode !== '' || !$demo;
    if ($username === '' || $email === '' || $fullName === '' || ($ownComp && ($compName === '' || $compCode === ''))) {
        $err = $demo && ($compName !== '' || $compCode !== '') ? 'Vyplňte názov aj kód spoločnosti (alebo nechajte oboje prázdne).'
                                                               : 'Vyplňte všetky povinné polia.';
    } elseif (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
        $err = 'Prihlasovacie meno: 3–60 znakov, len písmená, čísla, . _ -';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err = 'Neplatný e-mail.';
    } elseif (($pe = PasswordReset::validate($pass)) !== '') {
        $err = $pe;
    } elseif ($pass !== (string)($in['password2'] ?? '')) {
        $err = 'Heslá sa nezhodujú.';
    } elseif ($ownComp && !preg_match('/^[A-Z0-9_-]{2,20}$/', $compCode)) {
        $err = 'Kód spoločnosti: 2–20 znakov (veľké písmená, čísla).';
    } elseif (trim((string)($in['license'] ?? '')) !== '' && !License::decode((string)$in['license'])['ok']) {
        $err = License::decode((string)$in['license'])['error'];
    } else {
        DB::begin();
        try {
            $userId = DB::insert('users', [
                'username' => $username, 'email' => $email, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
                'full_name' => $fullName, 'is_active' => 1, 'is_superadmin' => 1,
            ]);
            $companyId = null;
            if ($ownComp) {
                $companyId = Auth::createCompany(['code' => $compCode, 'name' => $compName,
                                                  'ico' => (string)($in['ico'] ?? ''), 'dic' => '', 'city' => (string)($in['city'] ?? '')]);
                $adminRoleId = (int)DB::val("SELECT id FROM roles WHERE code = 'ADMIN' AND company_id IS NULL");
                DB::insert('user_companies', ['user_id' => $userId, 'company_id' => $companyId, 'role_id' => $adminRoleId, 'is_default' => 1]);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            $err = 'Založenie správcu zlyhalo: ' . $e->getMessage();
        }
        if ($err === '') {
            SysConf::installId();
            $bn = trim((string)($in['brand_name'] ?? ''));
            if ($bn !== '') {
                SysConf::set('brand.name', mb_substr($bn, 0, 40));
            }
            $f = $_FILES['logo'] ?? null;
            if ($f && (int)$f['error'] === UPLOAD_ERR_OK && (int)$f['size'] > 0) {
                brand_logo_store((string)$f['tmp_name'], (int)$f['size']);
            }
            $licRes = null;
            if (trim((string)($in['license'] ?? '')) !== '') {
                $licRes = License::install((string)$in['license']);
            }
            Audit::log('SYSTEM', 0, 'INSTALL', 'Inštalácia systému ' . app_version(), $companyId, $userId, $username);
            @file_put_contents($LOCK, date('c'));
            @unlink($ROOT . '/storage/install.owner');
            /* ukážkové dáta (voliteľné) – až po uzamknutí inštalátora, aby ho
               prerušené nahrávanie (časový limit servera) nenechalo otvorený */
            $demoRes = null;
            if ($demo) {
                $demoRes = DemoData::load($userId);
                if (!$ownComp) {
                    DB::q('UPDATE user_companies SET is_default = 1 WHERE user_id = :u ORDER BY company_id LIMIT 1', ['u' => $userId]);
                }
                Audit::log('SYSTEM', 0, 'DEMO', 'Nahrané ukážkové dáta', null, $userId, $username);
            }
            install_page('Hotovo', function () use ($licRes, $demoRes) {
                echo '<div class="okb">Systém je nainštalovaný.</div>';
                if ($demoRes) {
                    echo DemoData::reportHtml($demoRes);
                }
                echo ''
                   . ($licRes ? '<div class="' . ($licRes['ok'] ? 'okb' : 'err') . '">' . ih($licRes['message'])
                        . ($licRes['ok'] ? '' : ' Systém zatiaľ beží v skúšobnom režime; kód potom zadáte v Správa systému → Licencia a značka.')
                        . '</div>' : '') . '<p class="lead">Inštalácia sa tým vypla. Prihláste sa účtom správcu.</p>'
                   . '<p><a class="btn" href="login.php">Prihlásiť sa</a></p>'
                   . '<p class="lead" style="font-size:13px">Odporúčanie: na ostrom serveri nastavte v config.php adresu systému '
                   . '(base_url) a e-mail (SMTP).</p>';
            });
            exit;
        }
    }
}

install_page('Inštalácia – správca a značka', function () use ($err) {
    $v = static fn(string $k, string $d = ''): string => ih((string)($_POST[$k] ?? $d));
    if (!empty($_GET['tables'])) {
        echo '<div class="okb">Databáza je pripravená.</div>';
    }
    if ($err !== '') {
        echo '<div class="err">' . ih($err) . '</div>';
    }
    ?>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= ih(inst_token()) ?>">
      <input type="hidden" name="act" value="finish">
      <h2>3. Spoločnosť</h2>
      <label style="font-weight:600;display:flex;gap:10px;align-items:flex-start;background:#f3f6f9;border-radius:8px;padding:10px 12px">
        <input type="checkbox" name="demo" value="1" style="width:auto;margin-top:3px" <?= !empty($_POST['demo']) ? 'checked' : '' ?>
               onchange="document.querySelectorAll('.own-req').forEach(function(e){e.required=!this.checked}.bind(this))">
        <span>Nahrať ukážkové dáta
          <span class="hint" style="display:block;font-weight:400">Dve vymyslené spoločnosti, tri sklady, 1000 kariet tovaru, partneri,
            ceny, asi 40 dokladov (príjem, výdaj, prevod, vratky), objednávky, inventúry, súpravy, reklamácia, zásielka,
            vlna vychystávania a ukážkoví skladníci. Hodí sa na vyskúšanie systému. Vlastnú spoločnosť potom môžete vyplniť tu,
            alebo ju založiť neskôr v Správa systému → Spoločnosti. Nahrávanie trvá asi minútu.</span></span></label>
      <div class="g2"><label>Názov spoločnosti *<input class="own-req" name="company_name" value="<?= $v('company_name') ?>" <?= !empty($_POST['demo']) ? '' : 'required' ?>></label>
        <label>Kód (skratka) *<input class="own-req" name="company_code" value="<?= $v('company_code') ?>" <?= !empty($_POST['demo']) ? '' : 'required' ?> maxlength="20"
               placeholder="FIRMA"></label></div>
      <div class="g2"><label>IČO<input name="ico" value="<?= $v('ico') ?>"></label>
        <label>Mesto<input name="city" value="<?= $v('city') ?>"></label></div>
      <h2>4. Správca systému</h2>
      <label>Meno a priezvisko *<input name="full_name" value="<?= $v('full_name') ?>" required></label>
      <div class="g2"><label>Prihlasovacie meno *<input name="username" value="<?= $v('username', 'admin') ?>" required autocomplete="off"></label>
        <label>E-mail *<input name="email" type="email" value="<?= $v('email') ?>" required></label></div>
      <div class="g2"><label>Heslo *<input name="password" type="password" required autocomplete="new-password"></label>
        <label>Heslo znova *<input name="password2" type="password" required autocomplete="new-password"></label></div>
      <h2>5. Názov a logo systému</h2>
      <div class="g2"><label>Názov systému<input name="brand_name" value="<?= $v('brand_name') ?>" maxlength="40" placeholder="WMS"></label>
        <label>Logo (PNG/JPG/SVG, do 300 kB)<input name="logo" type="file" accept="image/png,image/jpeg,image/webp,image/svg+xml"></label></div>
      <p class="hint">Dá sa kedykoľvek zmeniť v Správa systému → Licencia a značka.</p>
      <h2>6. Licencia</h2>
      <label>Licenčný kód (nepovinné)<textarea name="license" rows="4" spellcheck="false" placeholder="WMS1.…"><?= $v('license') ?></textarea></label>
      <p class="hint">Bez kódu beží systém <?= License::TRIAL_DAYS ?> dní v skúšobnom režime so všetkými modulmi.</p>
      <button>Dokončiť inštaláciu</button>
    </form>
    <?php
});

/* ------------------------------------------------------------------ */
function install_page(string $title, callable $body): void
{
    ?><!DOCTYPE html>
<html lang="sk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title><?= ih($title) ?></title>
<style>
body{margin:0;background:#eef1f5;font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#16324f}
.w{max-width:680px;margin:32px auto;background:#fff;border-radius:14px;box-shadow:0 2px 14px rgba(22,50,79,.08);padding:28px 32px}
h1{font-size:22px;margin:0 0 4px}h2{font-size:16px;margin:22px 0 8px;border-bottom:1px solid #e3e8ee;padding-bottom:4px}
.lead{color:#5b6b7c;margin:0 0 12px}.hint{color:#5b6b7c;font-size:13px;margin:4px 0 0}
label{display:block;font-weight:600;font-size:13px;margin:8px 0 0}
input,textarea,select{display:block;width:100%;box-sizing:border-box;margin-top:4px;padding:9px 11px;border:1px solid #c9d2dc;border-radius:8px;font:inherit}
textarea{font-family:ui-monospace,monospace;font-size:12px}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}
button,.btn{display:inline-block;margin-top:18px;background:#16324f;color:#fff;border:0;border-radius:8px;padding:11px 20px;font:600 15px system-ui;cursor:pointer;text-decoration:none}
.err{background:#fdecea;color:#8a1c12;border-radius:8px;padding:10px 12px;margin:12px 0}
.okb{background:#e7f6ec;color:#14532d;border-radius:8px;padding:10px 12px;margin:12px 0;font-weight:600}
.chk{list-style:none;padding:0;margin:0;columns:2}.chk .y{color:#1b7a3d}.chk .n{color:#b42318;font-weight:700}
@media(max-width:600px){.g2{grid-template-columns:1fr}.chk{columns:1}.w{margin:0;border-radius:0}}
</style></head><body><div class="w"><h1>Inštalácia WMS</h1><p class="lead"><?= ih($title) ?></p>
<?php $body(); ?>
</div></body></html><?php
}
