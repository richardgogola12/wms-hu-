<?php
declare(strict_types=1);
/**
 * Inštalácia licenčného portálu:
 *   1. databáza a adresa portálu → zapíše config.php
 *   2. tabuľky, súkromný kľúč, správca
 * Funguje, len kým portál nemá správcu.
 */
define('PORTAL_INSTALLER', true);
require __DIR__ . '/lib/app.php';
portal_headers();
ini_set('session.use_strict_mode', '1');
session_name('WMSPORTALINST');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'path' => '/', 'secure' => portal_https()]);
session_start();

$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($post) {
    csrf_check();
}
$pv = static fn(string $k, string $d = ''): string => is_string($_POST[$k] ?? null) ? trim((string)$_POST[$k]) : $d;
$err = '';

/* ------------------------------ stav ------------------------------ */
$dbErr = '';
$admins = 0;
if ($PCFG) {
    try {
        pdb();
        try {
            $admins = (int)qval('SELECT COUNT(*) FROM admins', [], 0);
        } catch (Throwable) {
            $admins = 0;                         // tabuľky ešte nie sú
        }
    } catch (Throwable $e) {
        $dbErr = $e->getMessage();
    }
}
if ($admins > 0) {
    http_response_code(404);
    exit('Portál je nainštalovaný.');
}

/* ------------------------------ kto smie pokračovať ------------------------------ */
if (!installer_owner()) {
    $locked = $PCFG || is_file(INSTALL_OWNER);
    $pass = (string)pcfg('db.pass', '');
    if (!$locked) {
        if ($post) {
            installer_grant();                   // úplne nový portál: vlastník je ten, kto začal
        }
    } elseif ($PCFG && $post && $pv('act') === 'owner') {
        usleep(700000);
        if ($pass !== '' && hash_equals($pass, (string)($_POST['dbpass'] ?? ''))) {
            installer_grant();
            go('install.php');
        }
        $err = 'Heslo nesedí.';
    } elseif ($PCFG && $pass === '' && in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)) {
        installer_grant();                       // databáza bez hesla (XAMPP) – len z toho istého počítača
    }
    if ($locked && !installer_owner()) {
        inst_page('Overenie', $err, function () use ($PCFG) {
            if ($PCFG) {
                echo '<p>Inštaláciu dokončí len ten, kto ju začal. Zadajte heslo k databáze portálu z config.php.</p><form method="post">' . csrf()
                   . '<input type="hidden" name="act" value="owner"><label>Heslo k databáze<input name="dbpass" type="password" required autocomplete="off"></label>'
                   . '<button>Pokračovať</button></form>';
            } else {
                echo '<p>Inštaláciu dokončí len prehliadač, v ktorom sa začala. Ak to už nejde, zmažte na serveri súbor '
                   . '<b>storage/install.owner</b> a obnovte stránku.</p>';
            }
        });
        exit;
    }
}

/* ------------------------------ 1. databáza ------------------------------ */
if (!$PCFG || $dbErr !== '') {
    $self = (portal_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')), '/\\');
    $d = ['host' => $pv('host', (string)pcfg('db.host', '127.0.0.1')), 'port' => $pv('port', (string)pcfg('db.port', '3306')),
          'name' => $pv('name', (string)pcfg('db.name', 'wms_licencie')), 'user' => $pv('user', (string)pcfg('db.user', '')),
          'url' => rtrim($pv('url', $self), '/')];
    if ($post && $pv('act') === 'db') {
        try {
            if (!preg_match('/^[A-Za-z0-9.\-]{1,253}$/', $d['host']) || (int)$d['port'] < 1 || (int)$d['port'] > 65535) {
                throw new RuntimeException('Server databázy zadajte ako meno alebo IP adresu a port 1–65535.');
            }
            if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $d['name'])) {
                throw new RuntimeException('Názov databázy môže obsahovať len písmená, čísla, _ a -.');
            }
            if (!preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~/\-]*)?$#', $d['url'])) {
                throw new RuntimeException('Adresa portálu musí byť napr. https://licencie.firma.sk.');
            }
            $pw = (string)($_POST['pass'] ?? '');
            $pdo = new PDO('mysql:host=' . $d['host'] . ';port=' . (int)$d['port'] . ';charset=utf8mb4', $d['user'], $pw,
                           [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            try {
                $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $d['name'] . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            } catch (Throwable) {
            }
            $pdo->exec('USE `' . $d['name'] . '`');
            /* portál potrebuje vlastnú databázu – vo WMS by sa tabuľky pomiešali */
            if ($pdo->query("SHOW TABLES LIKE 'warehouses'")->fetchColumn()) {
                throw new RuntimeException('V tejto databáze je systém WMS. Portál potrebuje samostatnú databázu.');
            }
            $cfg = (string)file_get_contents(__DIR__ . '/config.sample.php');
            foreach (['host' => $d['host'], 'port' => (int)$d['port'], 'name' => $d['name'], 'user' => $d['user'], 'pass' => $pw,
                      'portal_url' => $d['url']] as $k => $v) {
                $lit = var_export($v, true);
                $cfg = preg_replace_callback("/('" . $k . "'\s*=>\s*)(?:'[^']*'|\d+)/", static fn($m) => $m[1] . $lit, $cfg, 1) ?? $cfg;
            }
            if (@file_put_contents(PORTAL_ROOT . '/config.php', $cfg) === false) {
                throw new RuntimeException('Súbor config.php sa nedá zapísať – povoľte zápis do priečinka portálu.');
            }
            @chmod(PORTAL_ROOT . '/config.php', 0640);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate(PORTAL_ROOT . '/config.php', true);
            }
            go('install.php');
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    } elseif ($dbErr !== '') {
        $err = 'Podľa config.php sa k databáze nedá pripojiť: ' . $dbErr;
    }
    inst_page('1. Databáza a adresa portálu', $err, function () use ($d) {
        echo '<ul>';
        foreach (['PHP 8.1 alebo novší' => version_compare(PHP_VERSION, '8.1', '>='), 'pdo_mysql' => extension_loaded('pdo_mysql'),
                  'openssl (podpis licencií)' => extension_loaded('openssl'), 'curl (odosielanie zmien)' => extension_loaded('curl'),
                  'zip (aktualizácia)' => extension_loaded('zip'), 'zápis do storage/' => is_writable(PORTAL_ROOT . '/storage')] as $k => $ok) {
            echo '<li class="' . ($ok ? '' : 'bad') . '">' . ($ok ? '✓ ' : '✗ ') . h($k) . '</li>';
        }
        echo '</ul><p>Portál má <b>samostatnú</b> databázu – inú než WMS. Vytvorte ju na hostingu prázdnu, tabuľky založí inštalácia.</p>'
           . '<form method="post">' . csrf() . '<input type="hidden" name="act" value="db">'
           . '<label>Server<input name="host" value="' . h($d['host']) . '" required></label><label>Port<input name="port" value="' . h($d['port']) . '" required></label>'
           . '<label>Názov databázy<input name="name" value="' . h($d['name']) . '" required></label>'
           . '<label>Používateľ<input name="user" value="' . h($d['user']) . '" required autocomplete="off"></label>'
           . '<label>Heslo<input name="pass" type="password" autocomplete="new-password"></label>'
           . '<label>Verejná adresa portálu (dostane ju každá licencia)<input name="url" value="' . h($d['url']) . '" required></label>'
           . '<button>Uložiť a pokračovať</button></form>';
    });
    exit;
}

/* ------------------------------ 2. tabuľky ------------------------------ */
try {
    $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents(__DIR__ . '/install.sql')) ?? '';
    foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql . "\n") ?: [])) as $st) {
        pdb()->exec($st);
    }
    portal_upgrade();
} catch (Throwable $e) {
    inst_page('2. Tabuľky', 'Vytvorenie tabuliek zlyhalo: ' . $e->getMessage(), static function () {
        echo '<p><a href="install.php">Skúsiť znova</a></p>';
    });
    exit;
}

/* ------------------------------ 3. kľúč a správca ------------------------------ */
$keyPath = (string)pcfg('private_key', PORTAL_ROOT . '/storage/private.pem');
$keyOk = static function (): string {
    try {
        return key_fingerprint() === WMS_KEY_FINGERPRINT ? '' : 'Kľúč na serveri nepatrí k systému WMS (odtlačok nesedí).';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};
if ($post && $pv('act') === 'finish') {
    try {
        $f = $_FILES['key'] ?? null;
        if ($f && (int)$f['error'] === UPLOAD_ERR_OK) {
            $pem = (string)file_get_contents((string)$f['tmp_name'], false, null, 0, 20000);
            $k = openssl_pkey_get_private($pem);
            if ($k === false || key_fingerprint($k) !== WMS_KEY_FINGERPRINT) {
                throw new RuntimeException('Toto nie je súkromný kľúč systému WMS (očakávaný odtlačok ' . WMS_KEY_FINGERPRINT . ').');
            }
            if (@file_put_contents($keyPath, $pem) === false) {
                throw new RuntimeException('Kľúč sa nedá uložiť do ' . $keyPath . '.');
            }
            @chmod($keyPath, 0600);
        }
        if (($ke = $keyOk()) !== '') {
            throw new RuntimeException($ke);
        }
        $u = $pv('username');
        $pw = (string)($_POST['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $u)) {
            throw new RuntimeException('Prihlasovacie meno: 3–60 znakov (písmená, čísla, . _ -).');
        }
        if (strlen($pw) < 12 || $pw !== (string)($_POST['password2'] ?? '')) {
            throw new RuntimeException('Heslo musí mať aspoň 12 znakov a obe polia sa musia zhodovať.');
        }
        foreach (['seller_name', 'seller_email', 'seller_phone'] as $s) {
            setting_set($s, mb_substr($pv($s), 0, 200));
        }
        qins('admins', ['username' => $u, 'full_name' => mb_substr($pv('full_name'), 0, 120), 'password_hash' => password_hash($pw, PASSWORD_DEFAULT)]);
        @unlink(INSTALL_OWNER);
        setcookie('wms_portal_inst', '', ['expires' => 1, 'path' => '/']);
        go('index.php');
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}
$ke = $keyOk();
inst_page('2. Súkromný kľúč a správca', $err, function () use ($ke, $pv) {
    echo '<form method="post" enctype="multipart/form-data">' . csrf() . '<input type="hidden" name="act" value="finish">'
       . ($ke === '' ? '<p class="ok">✓ Súkromný kľúč je na serveri a patrí k systému WMS.</p>'
                     : '<p>' . h($ke) . '</p><label>Súkromný kľúč (wms-licencie-sukromny-kluc.pem)<input type="file" name="key" required></label>')
       . '<label>Meno a priezvisko<input name="full_name" value="' . h($pv('full_name')) . '"></label>'
       . '<label>Prihlasovacie meno<input name="username" value="' . h($pv('username', 'admin')) . '" required autocomplete="off"></label>'
       . '<label>Heslo (aspoň 12 znakov)<input name="password" type="password" required autocomplete="new-password"></label>'
       . '<label>Heslo znova<input name="password2" type="password" required autocomplete="new-password"></label>'
       . '<p>Kontakt predajcu – uvidí ho zákazník, keď vyčerpá počet inštalácií:</p>'
       . '<label>Obchodné meno<input name="seller_name" value="' . h($pv('seller_name')) . '"></label>'
       . '<label>E-mail<input name="seller_email" type="email" value="' . h($pv('seller_email')) . '"></label>'
       . '<label>Telefón<input name="seller_phone" value="' . h($pv('seller_phone')) . '"></label><button>Dokončiť inštaláciu</button></form>';
});

function inst_page(string $title, string $err, callable $body): void
{
    ?><!DOCTYPE html><html lang="sk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title><?= h($title) ?> – Licenčný portál</title><style>
body{margin:0;background:#f1f3f6;font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1d2b3a}
main{max-width:560px;margin:32px auto;background:#fff;border-radius:12px;padding:24px 30px;box-shadow:0 1px 6px rgba(0,0,0,.08)}
h1{font-size:21px;margin:0}h2{font-size:16px;margin:6px 0 16px;color:#5b6b7c;font-weight:600}ul{list-style:none;padding:0;columns:2}
label{display:block;font-size:13px;font-weight:600;margin:10px 0}input{display:block;width:100%;box-sizing:border-box;margin-top:4px;padding:9px 11px;border:1px solid #c9d2dc;border-radius:7px;font:inherit}
button{margin-top:14px;background:#16324f;color:#fff;border:0;border-radius:7px;padding:11px 18px;font:600 15px system-ui;cursor:pointer}
.err{background:#fdecea;color:#8a1c12;border-radius:8px;padding:10px 12px;margin:10px 0}.ok{color:#14532d}.bad{color:#b42318;font-weight:600}
</style></head><body><main><h1>Inštalácia licenčného portálu</h1><h2><?= h($title) ?></h2>
<?php if ($err !== '') { echo '<div class="err">' . h($err) . '</div>'; } $body(); ?>
</main></body></html><?php
}
