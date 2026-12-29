<?php
declare(strict_types=1);
/**
 * Licenčný portál WMS – správa zákazníkov a licencií, PDF o predaji,
 * prehľad, kto aké licencie používa (hlásenia inštalácií).
 */
require __DIR__ . '/lib/app.php';
portal_session();

$p = (string)($_GET['p'] ?? 'dash');

/* ------------------------------ prvé spustenie ------------------------------ */
try {
    $admins = (int)qval('SELECT COUNT(*) FROM admins', [], 0);
} catch (Throwable) {
    $admins = 0;
}
if ($admins === 0) {
    go('install.php');       // bez databázy, tabuliek alebo správcu
}
portal_upgrade();

/* ------------------------------ prihlásenie ------------------------------ */
if ($p === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $_SESSION = [];
    session_destroy();
    go('index.php');
}
if (empty($_SESSION['admin_id'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $lu = trim((string)($_POST['username'] ?? ''));
        usleep(400000);
        if (login_blocked($lu)) {
            $err = 'Príliš veľa neúspešných pokusov z tejto adresy alebo pre toto meno. Skúste o 15 minút.';
        } else {
            $a = qone('SELECT * FROM admins WHERE username = :u', ['u' => $lu]);
            /* aj pre neexistujúce meno sa overuje heslo – čas odpovede neprezradí, či meno existuje */
            $hash = $a ? (string)$a['password_hash'] : password_hash(random_bytes(8), PASSWORD_DEFAULT);
            if (password_verify((string)($_POST['password'] ?? ''), $hash) && $a) {
                login_record($lu, true);
                session_regenerate_id(true);
                $_SESSION = ['csrf' => bin2hex(random_bytes(16))];
                $_SESSION['admin_id'] = (int)$a['id'];
                $_SESSION['admin_name'] = $a['full_name'] ?: $a['username'];
                $_SESSION['login_at'] = $_SESSION['seen'] = time();
                $_SESSION['pw_sig'] = substr(hash('sha256', (string)$a['password_hash']), 0, 16);
                q('UPDATE admins SET last_login_at = NOW() WHERE id = :i', ['i' => $a['id']]);
                go('index.php');
            }
            login_record($lu, false);
            $err = 'Nesprávne meno alebo heslo.';
        }
    }
    page('Prihlásenie', function () use ($err) {
        if ($err) {
            echo '<div class="err">' . h($err) . '</div>';
        }
        echo '<form method="post" class="narrow">' . csrf() . '<label>Meno<input name="username" required autofocus></label>'
           . '<label>Heslo<input name="password" type="password" required></label><button>Prihlásiť sa</button></form>';
    }, false);
    exit;
}
$ADMIN = (int)$_SESSION['admin_id'];
/* zmazaný správca alebo zmenené heslo ukončí aj už otvorené prihlásenia */
$adm = qone('SELECT password_hash FROM admins WHERE id = :i', ['i' => $ADMIN]);
if (!$adm || ($_SESSION['pw_sig'] ?? '') !== substr(hash('sha256', (string)$adm['password_hash']), 0, 16)) {
    $_SESSION = [];
    session_destroy();
    go('index.php');
}

function plog(string $action, string $detail): void
{
    global $ADMIN;
    qins('log', ['admin_id' => $ADMIN, 'action' => $action, 'detail' => mb_substr($detail, 0, 500)]);
}

/* ============================== AKCIE ============================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string)($_POST['act'] ?? '');

    if ($act === 'adopt') {
        $i = qone('SELECT * FROM installs WHERE id = :i AND license_id IS NULL', ['i' => (int)($_POST['id'] ?? 0)]);
        try {
            if (!$i || (string)($i['lic_code'] ?? '') === '') {
                throw new RuntimeException('Inštalácia neposlala platný kód licencie.');
            }
            $lid = adopt_license((string)$i['lic_code'], $ADMIN);
            plog('ADOPT', (string)$i['lic_number'] . ' z inštalácie ' . $i['host']);
            flash('ok', 'Licencia ' . $i['lic_number'] . ' je obnovená z kódu. Skontrolujte zákazníka, cenu a počet inštalácií. '
                      . push_summary(push_license($lid)));
            go('index.php?p=lic&id=' . $lid);
        } catch (Throwable $e) {
            flash('err', $e->getMessage());
            go('index.php');
        }
    }

    if ($act === 'customer') {
        $id = (int)($_POST['id'] ?? 0);
        $f = [];
        foreach (['name', 'ico', 'dic', 'ic_dph', 'street', 'city', 'zip', 'country', 'contact', 'email', 'phone', 'note'] as $k) {
            $f[$k] = trim((string)($_POST[$k] ?? ''));
        }
        if ($f['name'] === '') {
            flash('err', 'Názov zákazníka je povinný.');
            go('index.php?p=customer&id=' . $id);
        }
        if ($id > 0) {
            $set = implode(', ', array_map(static fn($k) => "$k = :$k", array_keys($f)));
            q("UPDATE customers SET $set WHERE id = :id", $f + ['id' => $id]);
        } else {
            $id = qins('customers', $f);
        }
        plog('CUSTOMER', $f['name']);
        flash('ok', 'Zákazník je uložený.');
        go('index.php?p=customer&id=' . $id);
    }

    if ($act === 'license') {
        $id   = (int)($_POST['id'] ?? 0);
        $cust = qone('SELECT * FROM customers WHERE id = :i', ['i' => (int)($_POST['customer_id'] ?? 0)]);
        $mods = array_values(array_intersect(array_keys(MODULES), (array)($_POST['mod'] ?? [])));
        $until = trim((string)($_POST['valid_until'] ?? ''));
        if (!$cust) {
            flash('err', 'Vyberte zákazníka.');
            go('index.php?p=license&id=' . $id);
        }
        if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
            flash('err', 'Dátum platnosti zadajte ako RRRR-MM-DD.');
            go('index.php?p=license&id=' . $id);
        }
        $row = [
            'customer_id' => (int)$cust['id'], 'modules' => json_encode(array_values(array_unique(array_merge(['CORE'], $mods)))),
            'max_users' => max(0, (int)($_POST['max_users'] ?? 0)), 'max_scanners' => max(0, (int)($_POST['max_scanners'] ?? 0)),
            'max_warehouses' => max(0, (int)($_POST['max_warehouses'] ?? 0)), 'max_companies' => max(0, (int)($_POST['max_companies'] ?? 1)),
            'max_installs' => max(0, (int)($_POST['max_installs'] ?? 1)),
            'valid_until' => $until ?: null, 'domain' => strtolower(trim((string)($_POST['domain'] ?? ''))),
            'sold_at' => (string)($_POST['sold_at'] ?? date('Y-m-d')) ?: date('Y-m-d'),
            'price' => (float)str_replace([' ', ','], ['', '.'], (string)($_POST['price'] ?? '0')),
            'currency' => strtoupper(substr((string)($_POST['currency'] ?? 'EUR'), 0, 3)) ?: 'EUR',
            'note' => trim((string)($_POST['note'] ?? '')),
        ];
        try {
            if ($id > 0) {
                $old = qone('SELECT * FROM licenses WHERE id = :i', ['i' => $id]);
                $row['revision'] = (int)$old['revision'] + 1;
                $row['number'] = $old['number'];
                $row['code'] = make_code($row + ['number' => $old['number']], $cust);
                $set = implode(', ', array_map(static fn($k) => "$k = :$k", array_keys($row)));
                q("UPDATE licenses SET $set WHERE id = :id", $row + ['id' => $id]);
                plog('LICENSE_UPDATE', $old['number'] . ' rev ' . $row['revision']);
                flash('ok', 'Licencia ' . $old['number'] . ' je zmenená (verzia ' . $row['revision'] . '). ' . push_summary(push_license($id)));
            } else {
                $row['number'] = next_license_number();
                $row['revision'] = 1;
                $row['created_by'] = $ADMIN;
                $row['code'] = make_code($row, $cust);
                $id = qins('licenses', $row);
                plog('LICENSE_NEW', $row['number'] . ' – ' . $cust['name']);
                flash('ok', 'Licencia ' . $row['number'] . ' je vydaná.');
            }
        } catch (Throwable $e) {
            flash('err', 'Licenciu sa nepodarilo vydať: ' . $e->getMessage());
            go('index.php?p=license&id=' . $id . '&c=' . (int)$cust['id']);
        }
        go('index.php?p=lic&id=' . $id);
    }

    if ($act === 'push') {
        $id = (int)($_POST['id'] ?? 0);
        flash('ok', push_summary(push_license($id)));
        go('index.php?p=lic&id=' . $id);
    }

    /* správa inštalácií licencie */
    if (in_array($act, ['slot_free', 'slot_allow', 'slot_delete'], true)) {
        $i = qone('SELECT i.*, l.number FROM installs i JOIN licenses l ON l.id = i.license_id WHERE i.id = :i', ['i' => (int)($_POST['inst'] ?? 0)]);
        if (!$i) {
            go('index.php');
        }
        $lid = (int)$i['license_id'];
        $name = $i['host'] . ' (' . substr((string)$i['install_id'], 0, 8) . ')';
        if ($act === 'slot_delete') {
            q('DELETE FROM installs WHERE id = :i', ['i' => (int)$i['id']]);
            flash('ok', 'Inštalácia ' . $name . ' je vymazaná zo zoznamu, miesto je voľné. Ak ešte beží, pri hlásení sa ukáže ako nová.');
        } elseif ($act === 'slot_free') {
            q("UPDATE installs SET slot = 'off' WHERE id = :i", ['i' => (int)$i['id']]);
            flash('ok', 'Inštalácia ' . $name . ' je uvoľnená – jej miesto môže použiť nová. Ak ešte beží, po 7 dňoch sa zastaví. ' . push_summary(push_license($lid)));
        } else {
            q("UPDATE installs SET slot = '' WHERE id = :i", ['i' => (int)$i['id']]);
            $ok = assign_slot($lid, (int)$i['id']) === 'ok';
            flash($ok ? 'ok' : 'err', $ok ? 'Inštalácia ' . $name . ' je povolená. ' . push_summary(push_license($lid))
                : 'Počet inštalácií je vyčerpaný – najprv uvoľnite inú, alebo licencii zvýšte počet (Zmeniť / obnoviť).');
        }
        plog(strtoupper($act), $i['number'] . ' – ' . $name);
        go('index.php?p=lic&id=' . $lid);
    }

    if ($act === 'update') {
        $r = PortalUpdater::remote();
        $res = !$r['ok'] ? $r : (empty($r['newer']) ? ['ok' => true, 'message' => 'Portál je aktuálny (' . PortalUpdater::version() . ').']
                                                    : PortalUpdater::install((string)$r['sha']));
        plog('UPDATE', $res['message']);
        flash($res['ok'] ? 'ok' : 'err', $res['message']);
        go('index.php?p=settings');
    }
    if ($act === 'auto_update') {
        setting_set('auto_update', !empty($_POST['on']) ? '1' : '');
        plog('SETTINGS', 'Samočinná aktualizácia: ' . (!empty($_POST['on']) ? 'zapnutá' : 'vypnutá'));
        flash('ok', 'Uložené.');
        go('index.php?p=settings');
    }

    if ($act === 'factory') {
        usleep(400000);
        if (mb_strtoupper(trim((string)($_POST['word'] ?? ''))) !== PortalReset::WORD) {
            flash('err', 'Na potvrdenie opíšte presne ' . PortalReset::WORD . '. Nič sa nezmazalo.');
        } elseif (!password_verify((string)($_POST['password'] ?? ''), (string)$adm['password_hash'])) {
            plog('RESET_DENIED', 'nesprávne heslo');
            flash('err', 'Heslo nesedí. Nič sa nezmazalo.');
        } else {
            try {
                PortalReset::run(!empty($_POST['drop_config']));
                $_SESSION = [];
                session_destroy();
                go('install.php');
            } catch (Throwable $e) {
                flash('err', 'Reset sa nedokončil: ' . $e->getMessage());
            }
        }
        go('index.php?p=settings');
    }

    if ($act === 'revoke' || $act === 'restore') {
        $id = (int)($_POST['id'] ?? 0);
        q('UPDATE licenses SET status = :s, revoke_reason = :r WHERE id = :i',
          ['s' => $act === 'revoke' ? 'revoked' : 'active', 'r' => $act === 'revoke' ? mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255) : '',
           'i' => $id]);
        plog(strtoupper($act), (string)qval('SELECT number FROM licenses WHERE id = :i', ['i' => $id], ''));
        flash('ok', ($act === 'revoke' ? 'Licencia je zrušená – inštalácia sa po 7 dňoch zastaví. '
                                       : 'Licencia je opäť aktívna. ') . push_summary(push_license($id)));
        go('index.php?p=lic&id=' . $id);
    }

    if ($act === 'settings') {
        foreach (['seller_name', 'seller_street', 'seller_city', 'seller_zip', 'seller_country', 'seller_ico', 'seller_dic',
                  'seller_icdph', 'seller_email', 'seller_phone', 'seller_web', 'seller_reg', 'pdf_note'] as $k) {
            setting_set($k, trim((string)($_POST[$k] ?? '')));
        }
        plog('SETTINGS', 'Údaje predajcu');
        flash('ok', 'Nastavenia sú uložené.');
        go('index.php?p=settings');
    }

    if ($act === 'password') {
        $pw = (string)($_POST['password'] ?? '');
        $cur = (string)($_POST['current'] ?? '');
        if (!password_verify($cur, (string)qval('SELECT password_hash FROM admins WHERE id = :i', ['i' => $ADMIN], ''))) {
            flash('err', 'Súčasné heslo nesedí.');
        } elseif (strlen($pw) < 12) {
            flash('err', 'Heslo musí mať aspoň 12 znakov.');
        } else {
            $nh = password_hash($pw, PASSWORD_DEFAULT);
            q('UPDATE admins SET password_hash = :h WHERE id = :i', ['h' => $nh, 'i' => $ADMIN]);
            $_SESSION['pw_sig'] = substr(hash('sha256', $nh), 0, 16);
            plog('PASSWORD', 'zmena hesla');
            flash('ok', 'Heslo je zmenené.');
        }
        go('index.php?p=settings');
    }
}

/* ============================== STRÁNKY ============================== */
$usageText = static function (?string $json, array $lic = []): string {
    $u = json_decode((string)$json, true) ?: [];
    $parts = [];
    foreach (['users' => ['používatelia', 'max_users'], 'scanners' => ['skenery', 'max_scanners'],
              'warehouses' => ['sklady', 'max_warehouses'], 'companies' => ['firmy', 'max_companies']] as $k => [$nm, $col]) {
        if (!isset($u[$k])) {
            continue;
        }
        $lim = (int)($lic[$col] ?? 0);
        $over = $lim > 0 && (int)$u[$k] > $lim;
        $parts[] = '<span class="' . ($over ? 'bad' : '') . '">' . h($nm) . ' ' . (int)$u[$k] . ($lim > 0 ? '/' . $lim : '') . '</span>';
    }
    return implode(' · ', $parts);
};

switch ($p) {
    /* ------------------------------ prehľad ------------------------------ */
    case 'dash':
        $rows = qall('SELECT l.*, c.name AS cust_name,
                             (SELECT COUNT(*) FROM installs i WHERE i.license_id = l.id AND i.slot = \'ok\') AS inst,
                             (SELECT COUNT(*) FROM installs i WHERE i.license_id = l.id AND i.slot = \'over\') AS inst_over,
                             (SELECT MAX(last_seen) FROM installs i WHERE i.license_id = l.id) AS seen,
                             (SELECT usage_json FROM installs i WHERE i.license_id = l.id ORDER BY last_seen DESC LIMIT 1) AS usage_json
                        FROM licenses l JOIN customers c ON c.id = l.customer_id ORDER BY l.number DESC');
        $unknown = qall("SELECT * FROM installs WHERE license_id IS NULL ORDER BY last_seen DESC LIMIT 50");
        page('Kto aké licencie používa', function () use ($rows, $unknown, $usageText) {
            $act = count(array_filter($rows, static fn($r) => lic_status_label($r) === 'Aktívna'));
            $warn = 0;
            echo '<div class="kpis"><div><b>' . count($rows) . '</b>licencií</div><div><b>' . $act . '</b>aktívnych</div>'
               . '<div><b>' . (int)qval('SELECT COUNT(*) FROM customers', [], 0) . '</b>zákazníkov</div>'
               . '<div><b>' . (int)qval('SELECT COUNT(*) FROM installs WHERE last_seen > NOW() - INTERVAL 3 DAY', [], 0)
               . '</b>inštalácií online (3 dni)</div></div>';
            echo '<p><a class="btn" href="index.php?p=license">+ Nová licencia</a> <a class="btn sec" href="index.php?p=customer">+ Nový zákazník</a></p>';
            echo '<table><thead><tr><th>Licencia</th><th>Zákazník</th><th>Moduly</th><th>Platnosť</th><th>Stav</th>'
               . '<th>Inštalácie</th><th>Využitie (posledné hlásenie)</th><th>Naposledy</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $st = lic_status_label($r);
                $flags = [];
                if ((int)$r['inst_over'] > 0) {
                    $flags[] = 'odmietnuté: ' . (int)$r['inst_over'];
                }
                if ((int)$r['max_installs'] > 0 && (int)$r['inst'] > (int)$r['max_installs']) {
                    $flags[] = 'viac, než dovoľuje';
                }
                if ($r['seen'] && strtotime((string)$r['seen']) < time() - 30 * 86400) {
                    $flags[] = 'nehlási sa 30 dní';
                }
                if (!$r['seen']) {
                    $flags[] = 'ešte sa nehlásila';
                }
                $warn += $flags ? 1 : 0;
                $mods = array_diff((array)json_decode((string)$r['modules'], true), ['CORE']);
                echo '<tr><td><a href="index.php?p=lic&id=' . (int)$r['id'] . '"><b>' . h($r['number']) . '</b></a></td>'
                   . '<td>' . h($r['cust_name']) . '</td><td class="small">' . h(implode(', ', array_map(static fn($m) => MODULES[$m][0] ?? $m, $mods)) ?: 'len Základ') . '</td>'
                   . '<td>' . ($r['valid_until'] ? fmt_d($r['valid_until']) : 'trvalá') . '</td>'
                   . '<td><span class="st ' . ($st === 'Aktívna' ? 'ok' : 'bad') . '">' . h($st) . '</span></td>'
                   . '<td>' . (int)$r['inst'] . ' / ' . ((int)$r['max_installs'] ?: '∞') . ($flags ? ' <span class="bad small">' . h(implode(', ', $flags)) . '</span>' : '') . '</td>'
                   . '<td class="small">' . $usageText($r['usage_json'], $r) . '</td>'
                   . '<td class="small">' . h($r['seen'] ? date('d.m.Y H:i', strtotime((string)$r['seen'])) : '—') . '</td></tr>';
            }
            if (!$rows) {
                echo '<tr><td colspan="8" class="muted">Zatiaľ žiadne licencie.</td></tr>';
            }
            echo '</tbody></table>';
            if ($unknown) {
                echo '<h2>Inštalácie bez platnej licencie (skúšobné alebo neznáme číslo)</h2><table><thead><tr><th>Doména</th><th>Názov</th>'
                   . '<th>Stav</th><th>Číslo licencie</th><th>Verzia</th><th>Využitie</th><th>Naposledy</th><th></th></tr></thead><tbody>';
                foreach ($unknown as $i) {
                    echo '<tr><td>' . h($i['host']) . '</td><td>' . h($i['brand']) . '</td><td>' . h($i['mode']) . '</td><td>'
                       . h($i['lic_number'] ?: '—') . '</td><td>' . h($i['version']) . '</td><td class="small">' . $usageText($i['usage_json'])
                       . '</td><td class="small">' . h(date('d.m.Y H:i', strtotime((string)$i['last_seen']))) . '</td><td class="small">'
                       . ((string)($i['lic_code'] ?? '') !== ''
                          ? 'Licenciu vydal tento portál, ale nie je v ňom (napr. po resete). <form method="post" class="inline">' . csrf()
                            . '<input type="hidden" name="act" value="adopt"><input type="hidden" name="id" value="' . (int)$i['id'] . '">'
                            . '<button>Obnoviť licenciu z kódu</button></form>'
                          : ($i['lic_number'] !== '' ? 'portál licenciu ' . h($i['lic_number']) . ' nepozná a inštalácia neposlala jej platný kód'
                             : 'skúšobná verzia bez licencie'))
                       . '</td></tr>';
                }
                echo '</tbody></table>';
            }
        });
        break;

    /* ------------------------------ zákazníci ------------------------------ */
    case 'customers':
        $rows = qall('SELECT c.*, (SELECT COUNT(*) FROM licenses l WHERE l.customer_id = c.id) AS lic FROM customers c ORDER BY c.name');
        page('Zákazníci', function () use ($rows) {
            echo '<p><a class="btn" href="index.php?p=customer">+ Nový zákazník</a></p><table><thead><tr><th>Názov</th><th>IČO</th>'
               . '<th>Mesto</th><th>Kontakt</th><th>Licencie</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                echo '<tr><td><a href="index.php?p=customer&id=' . (int)$r['id'] . '"><b>' . h($r['name']) . '</b></a></td><td>' . h($r['ico'])
                   . '</td><td>' . h($r['city']) . '</td><td>' . h(trim($r['contact'] . ' ' . $r['email'])) . '</td><td>' . (int)$r['lic'] . '</td></tr>';
            }
            echo '</tbody></table>';
        });
        break;

    case 'customer':
        $id = (int)($_GET['id'] ?? 0);
        $c = $id ? qone('SELECT * FROM customers WHERE id = :i', ['i' => $id]) : null;
        $c = $c ?: ['id' => 0, 'name' => '', 'ico' => '', 'dic' => '', 'ic_dph' => '', 'street' => '', 'city' => '', 'zip' => '',
                    'country' => 'Slovensko', 'contact' => '', 'email' => '', 'phone' => '', 'note' => ''];
        $lics = $id ? qall('SELECT * FROM licenses WHERE customer_id = :c ORDER BY number DESC', ['c' => $id]) : [];
        page($id ? 'Zákazník – ' . $c['name'] : 'Nový zákazník', function () use ($c, $lics) {
            $f = static fn($k, $l, $req = false) => '<label>' . h($l) . '<input name="' . $k . '" value="' . h($c[$k]) . '"'
                . ($req ? ' required' : '') . '></label>';
            echo '<form method="post">' . csrf() . '<input type="hidden" name="act" value="customer"><input type="hidden" name="id" value="'
               . (int)$c['id'] . '"><div class="g3">' . $f('name', 'Názov (obchodné meno) *', true) . $f('ico', 'IČO') . $f('dic', 'DIČ')
               . $f('ic_dph', 'IČ DPH') . $f('street', 'Ulica') . $f('city', 'Mesto') . $f('zip', 'PSČ') . $f('country', 'Štát')
               . $f('contact', 'Kontaktná osoba') . $f('email', 'E-mail') . $f('phone', 'Telefón') . '</div>'
               . '<label>Poznámka<textarea name="note" rows="2">' . h((string)$c['note']) . '</textarea></label><button>Uložiť</button></form>';
            if ($c['id']) {
                echo '<h2>Licencie zákazníka</h2><p><a class="btn" href="index.php?p=license&c=' . (int)$c['id'] . '">+ Nová licencia</a></p>';
                foreach ($lics as $l) {
                    echo '<div><a href="index.php?p=lic&id=' . (int)$l['id'] . '"><b>' . h($l['number']) . '</b></a> – ' . h(lic_status_label($l))
                       . ', ' . ($l['valid_until'] ? 'do ' . fmt_d($l['valid_until']) : 'trvalá') . '</div>';
                }
            }
        });
        break;

    /* ------------------------------ licencie ------------------------------ */
    case 'license':
        $id = (int)($_GET['id'] ?? 0);
        $l = $id ? qone('SELECT * FROM licenses WHERE id = :i', ['i' => $id]) : null;
        $l = $l ?: ['id' => 0, 'number' => '', 'customer_id' => (int)($_GET['c'] ?? 0),
                    'modules' => json_encode(['CORE', 'SCANNER', 'INVENTORY']), 'max_users' => 5, 'max_scanners' => 3,
                    'max_warehouses' => 1, 'max_companies' => 1, 'max_installs' => 1, 'valid_until' => '', 'domain' => '', 'sold_at' => date('Y-m-d'),
                    'price' => '0', 'currency' => 'EUR', 'note' => ''];
        $custs = qall('SELECT id, name, ico FROM customers ORDER BY name');
        page($id ? 'Zmena licencie ' . $l['number'] : 'Nová licencia', function () use ($l, $custs) {
            $mods = (array)json_decode((string)$l['modules'], true);
            echo '<form method="post">' . csrf() . '<input type="hidden" name="act" value="license"><input type="hidden" name="id" value="' . (int)$l['id'] . '">';
            if ($l['id']) {
                echo '<div class="note">Zmena vydá <b>novú verziu kódu</b> s rovnakým číslom licencie. Inštalácia si ju stiahne sama pri '
                   . 'najbližšom hlásení (ak je online); inak zákazníkovi pošlite nové PDF.</div>';
            }
            echo '<label>Zákazník *<select name="customer_id" required><option value="">— vyberte —</option>';
            foreach ($custs as $c) {
                echo '<option value="' . (int)$c['id'] . '"' . ((int)$c['id'] === (int)$l['customer_id'] ? ' selected' : '') . '>'
                   . h($c['name'] . ($c['ico'] ? ' (IČO ' . $c['ico'] . ')' : '')) . '</option>';
            }
            echo '</select></label><a class="small" href="index.php?p=customer">+ nový zákazník</a><h2>Moduly</h2><div class="mods">';
            foreach (MODULES as $k => [$nm, $desc]) {
                $on = $k === 'CORE' || in_array($k, $mods, true);
                echo '<label class="mod"><input type="checkbox" name="mod[]" value="' . h($k) . '"' . ($on ? ' checked' : '')
                   . ($k === 'CORE' ? ' disabled' : '') . '> <b>' . h($nm) . '</b><span>' . h($desc) . '</span></label>';
            }
            echo '</div><h2>Limity <span class="muted small">(0 = bez obmedzenia)</span></h2><div class="g4">'
               . '<label>Súčasne prihlásení (počítač)<input type="number" min="0" name="max_users" value="' . (int)$l['max_users'] . '"></label>'
               . '<label>Súčasne v skeneri<input type="number" min="0" name="max_scanners" value="' . (int)$l['max_scanners'] . '"></label>'
               . '<label>Sklady<input type="number" min="0" name="max_warehouses" value="' . (int)$l['max_warehouses'] . '"></label>'
               . '<label>Spoločnosti<input type="number" min="0" name="max_companies" value="' . (int)$l['max_companies'] . '"></label>'
               . '<label>Počet inštalácií<input type="number" min="0" name="max_installs" value="' . (int)$l['max_installs'] . '"></label></div>'
               . '<p class="muted small">Inštalácia = jedna databáza systému. Nový počítač alebo vymazaná databáza je nová inštalácia; starú uvoľníte v detaile licencie.</p>'
               . '<h2>Platnosť a predaj</h2><div class="g4">'
               . '<label>Platí do (prázdne = trvalá)<input type="date" name="valid_until" value="' . h((string)$l['valid_until']) . '"></label>'
               . '<label>Doména (nepovinné)<input name="domain" value="' . h($l['domain']) . '" placeholder="wms.zakaznik.sk"></label>'
               . '<label>Dátum predaja<input type="date" name="sold_at" value="' . h((string)$l['sold_at']) . '"></label>'
               . '<label>Cena<span class="pair"><input name="price" value="' . h((string)$l['price']) . '"><input name="currency" value="'
               . h($l['currency']) . '" maxlength="3" style="width:70px"></span></label></div>'
               . '<label>Poznámka (interná)<textarea name="note" rows="2">' . h((string)$l['note']) . '</textarea></label>'
               . '<button>' . ($l['id'] ? 'Uložiť a vydať novú verziu kódu' : 'Vydať licenciu') . '</button></form>';
        });
        break;

    case 'lic':
        $id = (int)($_GET['id'] ?? 0);
        $l = qone('SELECT l.*, c.name AS cust_name, c.ico, c.email FROM licenses l JOIN customers c ON c.id = l.customer_id WHERE l.id = :i', ['i' => $id]);
        if (!$l) {
            go('index.php');
        }
        $inst = qall('SELECT * FROM installs WHERE license_id = :l ORDER BY last_seen DESC', ['l' => $id]);
        page('Licencia ' . $l['number'], function () use ($l, $inst, $usageText) {
            $st = lic_status_label($l);
            $mods = (array)json_decode((string)$l['modules'], true);
            echo '<p><a class="btn" href="pdf.php?id=' . (int)$l['id'] . '" target="_blank">PDF – potvrdenie o predaji licencie</a> '
               . '<a class="btn sec" href="index.php?p=license&id=' . (int)$l['id'] . '">Zmeniť / obnoviť</a></p>';
            echo '<div class="g2"><div><table class="kv"><tr><td>Zákazník</td><td><a href="index.php?p=customer&id=' . (int)$l['customer_id'] . '">'
               . h($l['cust_name']) . '</a></td></tr><tr><td>Stav</td><td><span class="st ' . ($st === 'Aktívna' ? 'ok' : 'bad') . '">' . h($st) . '</span>'
               . ($l['revoke_reason'] ? ' – ' . h($l['revoke_reason']) : '') . '</td></tr>'
               . '<tr><td>Platnosť</td><td>' . ($l['valid_until'] ? 'do ' . fmt_d($l['valid_until']) : 'trvalá') . '</td></tr>'
               . '<tr><td>Doména</td><td>' . h($l['domain'] ?: 'akákoľvek') . '</td></tr>'
               . '<tr><td>Limity</td><td>používatelia ' . ((int)$l['max_users'] ?: '∞') . ', skenery ' . ((int)$l['max_scanners'] ?: '∞')
               . ', sklady ' . ((int)$l['max_warehouses'] ?: '∞') . ', spoločnosti ' . ((int)$l['max_companies'] ?: '∞') . '</td></tr>'
               . '<tr><td>Inštalácie</td><td><b>' . count(array_filter($inst, static fn($i) => $i['slot'] === 'ok')) . '</b> z '
               . ((int)$l['max_installs'] ?: '∞') . ' povolených</td></tr>'
               . '<tr><td>Predaj</td><td>' . fmt_d($l['sold_at']) . ', ' . number_format((float)$l['price'], 2, ',', ' ') . ' ' . h($l['currency']) . '</td></tr>'
               . '<tr><td>Verzia kódu</td><td>' . (int)$l['revision'] . ' (' . h(date('d.m.Y H:i', strtotime((string)$l['updated_at']))) . ')</td></tr>'
               . '</table></div><div><b>Moduly</b><ul>';
            foreach (MODULES as $k => [$nm]) {
                echo '<li class="' . (in_array($k, $mods, true) ? '' : 'muted strike') . '">' . h($nm) . '</li>';
            }
            echo '</ul></div></div>';
            if (!code_proves((string)$l['code'], (string)$l['number'])) {
                echo '<div class="err">Tento kód bol podpísaný iným kľúčom, než má portál teraz (alebo je poškodený) – WMS ho odmietne '
                   . '(„podpis nesedí"). Kliknite <b>Zmeniť / obnoviť</b> a <b>Uložiť</b> – kód sa podpíše znova.</div>';
            }
            if (key_fingerprint() !== WMS_KEY_FINGERPRINT) {
                echo '<div class="err">Pozor: kľúč portálu sa nezhoduje so systémom WMS – tento kód WMS odmietne '
                   . '(„podpis nesedí"). Pozrite Nastavenia → Podpisový kľúč.</div>';
            }
            echo '<h2>Licenčný kód</h2><textarea readonly rows="5" class="code" onclick="this.select()">' . h($l['code']) . '</textarea>'
               . '<p class="muted small">Zákazník ho zadá v systéme: Správa systému → Licencia a značka (alebo pri inštalácii).</p>';
            echo '<h2>Inštalácie, ktoré túto licenciu používajú</h2>';
            if (!$inst) {
                echo '<p class="muted">Žiadna inštalácia sa zatiaľ nenahlásila (licencia nebola aktivovaná, alebo server nemá prístup na internet).</p>';
            } else {
                if (array_filter($inst, static fn($i) => $i['slot'] === 'over')) {
                    echo '<div class="err">Niekto sa pokúsil licenciu použiť na ďalšej inštalácii a počet je vyčerpaný. '
                       . 'Ak je to v poriadku (nový počítač), uvoľnite starú inštaláciu a novú povoľte, alebo zvýšte počet.</div>';
                }
                echo '<form method="post" style="margin:0 0 8px">' . csrf() . '<input type="hidden" name="act" value="push">'
                   . '<input type="hidden" name="id" value="' . (int)$l['id'] . '"><button class="sec">Poslať licenciu inštaláciám hneď</button>'
                   . ' <span class="muted small">Zmena licencie sa posiela automaticky pri uložení; inštalácie sa okrem toho hlásia každú hodinu.</span></form>';
                echo '<table><thead><tr><th>Doména</th><th>Názov systému</th><th>Verzia</th><th>Využitie</th><th>Hlásení</th><th>Prvé</th><th>Posledné</th><th>Miesto v licencii</th></tr></thead><tbody>';
                foreach ($inst as $i) {
                    echo '<tr><td>' . h($i['host']) . '<div class="muted small">' . h($i['install_id']) . '</div></td><td>' . h($i['brand'])
                       . '</td><td>' . h($i['version']) . '</td><td class="small">' . $usageText($i['usage_json'], $l) . '</td><td>'
                       . (int)$i['checkins'] . '</td><td class="small">' . h(date('d.m.Y', strtotime((string)$i['first_seen'])))
                       . '</td><td class="small">' . h(date('d.m.Y H:i', strtotime((string)$i['last_seen'])))
                       . '<div class="muted">' . h((string)$i['push_result']) . '</div></td><td><span class="st ' . ($i['slot'] === 'ok' ? 'ok' : 'bad') . '">'
                       . h(SLOT_LABELS[$i['slot']] ?? 'čaká na hlásenie') . '</span><form method="post">' . csrf()
                       . '<input type="hidden" name="inst" value="' . (int)$i['id'] . '">'
                       . ($i['slot'] === 'ok' ? '<button class="sec" name="act" value="slot_free" onclick="return confirm(\'Uvoľniť miesto tejto inštalácie? Ak ešte beží, po 7 dňoch sa zastaví.\')">Uvoľniť</button> '
                                              : '<button class="sec" name="act" value="slot_allow">Povoliť</button> ')
                       . '<button class="sec" name="act" value="slot_delete" onclick="return confirm(\'Vymazať inštaláciu zo zoznamu?\')">Vymazať</button></form></td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '<h2>Zrušenie</h2><form method="post" class="narrow">' . csrf() . '<input type="hidden" name="id" value="' . (int)$l['id'] . '">';
            if ($l['status'] === 'revoked') {
                echo '<input type="hidden" name="act" value="restore"><button class="sec">Obnoviť licenciu</button>';
            } else {
                echo '<input type="hidden" name="act" value="revoke"><label>Dôvod (uvidí ho zákazník)<input name="reason" '
                   . 'placeholder="napr. neuhradená faktúra"></label><button class="danger" onclick="return confirm(\'Zrušiť licenciu?\')">'
                   . 'Zrušiť licenciu</button>';
            }
            echo '</form>';
        });
        break;

    /* ------------------------------ štatistiky používania ------------------------------ */
    case 'stats':
        $days = (int)($_GET['d'] ?? 30);
        $days = in_array($days, [7, 30, 90, 365], true) ? $days : 30;
        $sid = preg_match('/^[a-f0-9]{32}$/', (string)($_GET['i'] ?? '')) ? (string)$_GET['i'] : '';
        page('Štatistiky používania', function () use ($days, $sid) {
          try {
            $from = date('Y-m-d', time() - ($days - 1) * 86400);
            $tabs = '';
            foreach ([7 => '7 dní', 30 => '30 dní', 90 => '90 dní', 365 => 'rok'] as $d => $lbl) {
                $tabs .= '<a class="' . ($d === $days ? 'on' : '') . '" href="index.php?p=stats&d=' . $d . ($sid ? '&i=' . $sid : '') . '">' . $lbl . '</a>';
            }
            $n = static fn($v): string => number_format((int)$v, 0, ',', ' ');
            $hm = static fn(int $m): string => $m >= 60 ? intdiv($m, 60) . ' h ' . ($m % 60) . ' min' : $m . ' min';
            echo '<p class="lead">Ako sa jednotlivé inštalácie WMS používajú. WMS posiela hneď po udalosti (najviac raz za 10 s, inak každých 5 minút) len <b>počty</b> – '
               . 'žiadne mená, tovar, množstvá ani obsah dokladov.</p><div class="tabs">' . $tabs . '</div>';
            if ($sid === '') {
                $rows = qall('SELECT s.install_id, SUM(s.scans) sc, SUM(s.scan_req_app) sa, SUM(s.scan_req_web) sw, SUM(s.web_views) wv,
                                     SUM(s.login_pc) lp, SUM(s.login_scan) ls, SUM(s.docs) d, MAX(s.peak_users) pu, MAX(s.peak_scanners) ps,
                                     MAX(s.peak_app) pa, MAX(s.peak_web) pw, SUM(GREATEST(s.active_sec, s.active_min * 60)) am, COUNT(CASE WHEN s.active_min > 0 OR s.active_sec > 0 THEN 1 END) ad,
                                     MAX(s.last_at) la, MAX(s.products) pr,
                                     (SELECT CONCAT_WS(" | ", i.host, i.lic_number, i.version) FROM installs i WHERE i.install_id = s.install_id COLLATE utf8mb4_unicode_ci ORDER BY i.last_seen DESC LIMIT 1) info,
                                     (SELECT c.name FROM installs i JOIN licenses l ON l.id = i.license_id JOIN customers c ON c.id = l.customer_id
                                       WHERE i.install_id = s.install_id COLLATE utf8mb4_unicode_ci ORDER BY i.last_seen DESC LIMIT 1) cust
                                FROM install_stats s WHERE s.day >= :f GROUP BY s.install_id
                               ORDER BY (SUM(s.scans) + SUM(s.web_views) + SUM(s.scan_req_app) + SUM(s.scan_req_web)) DESC LIMIT 500',
                             ['f' => $from]);
                $se = setting('stats.last_error');
                if ($se !== '') {
                    echo '<div class="err">Posledná chyba pri zápise štatistiky: ' . h($se) . '</div>';
                }
                if (!$rows) {
                    $seen = qall('SELECT host, version, last_seen FROM installs ORDER BY last_seen DESC LIMIT 5');
                    echo '<div class="empty">Zatiaľ žiadne údaje. Štatistiku posiela WMS od verzie 1.22.0 pri hlásení každých 5 minút '
                       . '(ručne: vo WMS stránka Licencia → Overiť teraz).';
                    if ($seen) {
                        echo '<br><br>Posledné hlásenia inštalácií:<br>';
                        foreach ($seen as $x) {
                            echo h($x['host']) . ' – WMS ' . h($x['version']) . ', ' . h($x['last_seen'])
                               . (version_compare((string)$x['version'], '1.22.0', '<') ? ' <b>(stará verzia – štatistiku neposiela, aktualizujte WMS)</b>' : '') . '<br>';
                        }
                    }
                    echo '</div>';
                    return;
                }
                $tot = ['sc' => 0, 'sa' => 0, 'sw' => 0, 'wv' => 0, 'd' => 0, 'am' => 0];
                foreach ($rows as $r) {
                    foreach ($tot as $k => $_) {
                        $tot[$k] += (int)$r[$k];
                    }
                }
                echo '<div class="cards">'
                   . '<div><b>' . count($rows) . '</b>inštalácií v prevádzke</div>'
                   . '<div><b>' . $n($tot['sc']) . '</b>skenov</div>'
                   . '<div><b>' . $n($tot['sa']) . '</b>požiadaviek z aplikácie</div>'
                   . '<div><b>' . $n($tot['sw']) . '</b>požiadaviek z webového skenera</div>'
                   . '<div><b>' . $n($tot['wv']) . '</b>zobrazení webu</div>'
                   . '<div><b>' . $n($tot['d']) . '</b>zaúčtovaných dokladov</div></div>';
                $max = max(1, ...array_map(static fn($r) => (int)$r['sc'] + (int)$r['wv'] + (int)$r['sa'] + (int)$r['sw'], $rows));
                echo '<table><thead><tr><th>Inštalácia</th><th>Zákazník</th><th>Aktivita</th><th class="r">Skeny</th><th class="r">Aplikácia</th>'
                   . '<th class="r">Web skener</th><th class="r">Web (stránky)</th><th class="r">Prihlásenia PC / skener</th><th class="r">Doklady</th>'
                   . '<th class="r">Najviac naraz PC / skenery</th><th class="r">Aktívne dni</th><th class="r">Práca spolu</th><th>Naposledy</th></tr></thead><tbody>';
                foreach ($rows as $r) {
                    $act = (int)$r['sc'] + (int)$r['wv'] + (int)$r['sa'] + (int)$r['sw'];
                    $info = explode(' | ', (string)$r['info']);
                    echo '<tr><td><a href="index.php?p=stats&d=' . $days . '&i=' . h($r['install_id']) . '"><b>' . h($info[0] ?: '–') . '</b></a>'
                       . '<div class="muted small">' . h(substr((string)$r['install_id'], 0, 12)) . '… · ' . h($info[1] ?? '') . ' · v' . h($info[2] ?? '') . '</div></td>'
                       . '<td>' . h((string)$r['cust'] ?: '–') . '</td>'
                       . '<td><div class="bar"><span style="width:' . max(2, (int)round($act / $max * 100)) . '%"></span></div></td>'
                       . '<td class="r">' . $n($r['sc']) . '</td><td class="r">' . $n($r['sa']) . '</td><td class="r">' . $n($r['sw']) . '</td>'
                       . '<td class="r">' . $n($r['wv']) . '</td><td class="r">' . $n($r['lp']) . ' / ' . $n($r['ls']) . '</td><td class="r">' . $n($r['d']) . '</td>'
                       . '<td class="r">' . $n($r['pu']) . ' / ' . $n($r['ps']) . ' <span class="muted small">(apl. ' . $n($r['pa']) . ', web ' . $n($r['pw']) . ')</span></td>'
                       . '<td class="r">' . (int)$r['ad'] . ' / ' . $days . '</td><td class="r">' . $hm(intdiv((int)$r['am'], 60)) . '</td>'
                       . '<td class="small">' . h((string)$r['la']) . '</td></tr>';
                }
                echo '</tbody></table><p class="muted small">Aktivita = skeny + požiadavky skenerov + zobrazenia webu. '
                   . 'Práca spolu = čas, keď bol v systéme prihlásený aspoň jeden človek alebo skener. '
                   . 'Ťuknutím na inštaláciu zobrazíte jednotlivé dni.</p>';
                return;
            }
            $inst = qone('SELECT i.*, c.name AS cust FROM installs i LEFT JOIN licenses l ON l.id = i.license_id LEFT JOIN customers c ON c.id = l.customer_id
                           WHERE i.install_id = :i ORDER BY i.last_seen DESC LIMIT 1', ['i' => $sid]);
            echo '<p><a href="index.php?p=stats&d=' . $days . '">← všetky inštalácie</a></p>';
            if ($inst) {
                echo '<table class="kv"><tr><td>Inštalácia</td><td><b>' . h($inst['host']) . '</b> <span class="muted small">' . h($sid) . '</span></td></tr>'
                   . '<tr><td>Zákazník / licencia</td><td>' . h((string)($inst['cust'] ?? '–')) . ' · ' . h($inst['lic_number'] ?: 'bez licencie') . '</td></tr>'
                   . '<tr><td>Verzia</td><td>' . h($inst['version']) . ' (PHP ' . h($inst['php']) . ')</td></tr>'
                   . '<tr><td>Hlásení spolu</td><td>' . $n($inst['checkins']) . ', naposledy ' . h($inst['last_seen']) . '</td></tr></table>';
            }
            $rows = qall('SELECT * FROM install_stats WHERE install_id = :i AND day >= :f ORDER BY day DESC', ['i' => $sid, 'f' => $from]);
            if (!$rows) {
                echo '<div class="empty">Za toto obdobie žiadne údaje.</div>';
                return;
            }
            $max = max(1, ...array_map(static fn($r) => (int)$r['scans'] + (int)$r['web_views'] + (int)$r['scan_req_app'] + (int)$r['scan_req_web'], $rows));
            echo '<table><thead><tr><th>Deň</th><th>Aktivita</th><th class="r">Skeny</th><th class="r">Aplikácia</th><th class="r">Web skener</th>'
               . '<th class="r">Web (stránky)</th><th class="r">Prihlásenia PC / skener</th><th class="r">Doklady</th><th class="r">Najviac naraz PC / skenery</th>'
               . '<th class="r">Práca</th><th class="r">Karty tovaru</th><th class="r">Hlásení</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $act = (int)$r['scans'] + (int)$r['web_views'] + (int)$r['scan_req_app'] + (int)$r['scan_req_web'];
                echo '<tr><td>' . h(date('d.m.Y', strtotime((string)$r['day']))) . '</td>'
                   . '<td><div class="bar"><span style="width:' . max(2, (int)round($act / $max * 100)) . '%"></span></div></td>'
                   . '<td class="r">' . $n($r['scans']) . '</td><td class="r">' . $n($r['scan_req_app']) . '</td><td class="r">' . $n($r['scan_req_web']) . '</td>'
                   . '<td class="r">' . $n($r['web_views']) . '</td><td class="r">' . $n($r['login_pc']) . ' / ' . $n($r['login_scan']) . '</td>'
                   . '<td class="r">' . $n($r['docs']) . '</td><td class="r">' . $n($r['peak_users']) . ' / ' . $n($r['peak_scanners'])
                   . ' <span class="muted small">(apl. ' . $n($r['peak_app']) . ', web ' . $n($r['peak_web']) . ')</span></td>'
                   . '<td class="r">' . $hm(intdiv(max((int)$r['active_sec'], (int)$r['active_min'] * 60), 60)) . '</td><td class="r">' . $n($r['products']) . '</td><td class="r">' . $n($r['checkins']) . '</td></tr>';
            }
            echo '</tbody></table>';
          } catch (Throwable $e) {
            echo '</tbody></table><div class="err">Štatistiky sa nedajú zobraziť: ' . h($e->getMessage()) . '</div>';
          }
        });
        break;

    /* ------------------------------ nastavenia ------------------------------ */
    case 'settings':
        page('Nastavenia predajcu', function () {
            $f = static fn($k, $l) => '<label>' . h($l) . '<input name="' . $k . '" value="' . h(setting($k)) . '"></label>';
            echo '<p class="lead">Údaje predajcu sa tlačia na PDF potvrdenie o predaji licencie.</p><form method="post">' . csrf()
               . '<input type="hidden" name="act" value="settings"><div class="g3">' . $f('seller_name', 'Obchodné meno')
               . $f('seller_street', 'Ulica') . $f('seller_city', 'Mesto') . $f('seller_zip', 'PSČ') . $f('seller_country', 'Štát')
               . $f('seller_ico', 'IČO') . $f('seller_dic', 'DIČ') . $f('seller_icdph', 'IČ DPH') . $f('seller_email', 'E-mail')
               . $f('seller_phone', 'Telefón') . $f('seller_web', 'Web') . $f('seller_reg', 'Zápis v registri') . '</div>'
               . '<label>Text na PDF (podmienky licencie)<textarea name="pdf_note" rows="4">' . h(setting('pdf_note',
                 'Licencia oprávňuje nadobúdateľa používať softvér WMS v rozsahu uvedených modulov a limitov. Licenciu nie je dovolené '
               . 'postúpiť tretej osobe bez súhlasu predajcu.')) . '</textarea></label><button>Uložiť</button></form>';
            echo '<h2>Zmena hesla</h2><form method="post" class="narrow">' . csrf() . '<input type="hidden" name="act" value="password">'
               . '<label>Súčasné heslo<input name="current" type="password" required autocomplete="current-password"></label>'
               . '<label>Nové heslo (aspoň 12 znakov)<input name="password" type="password" required autocomplete="new-password"></label><button>Zmeniť heslo</button></form>';
            $ok = true;
            try {
                private_key();
            } catch (Throwable $e) {
                $ok = false;
                echo '<div class="err">' . h($e->getMessage()) . '</div>';
            }
            $fp = $ok ? key_fingerprint() : '';
            echo '<h2>Podpisový kľúč</h2><p>' . ($ok ? '<span class="st ok">Súkromný kľúč je načítaný</span>' : '') . '</p>'
               . ($ok ? '<p>Odtlačok kľúča: <b>' . h($fp) . '</b> '
                   . ($fp === WMS_KEY_FINGERPRINT ? '<span class="st ok">zhoduje sa so systémom WMS</span>'
                      : '<span class="st bad">NEZHODUJE sa so systémom WMS (' . h(WMS_KEY_FINGERPRINT) . ') – vydané kódy WMS odmietne. '
                        . 'Nahrajte do portálu správny súkromný kľúč.</span>') . '</p>' : '')
               . '<p class="muted small">Adresa portálu v licenciách: <b>' . h((string)pcfg('portal_url', '')) . '</b></p>';
            $r = isset($_GET['check']) ? PortalUpdater::remote() : null;
            echo '<h2>Aktualizácia portálu</h2><p>Nainštalovaná verzia: <b>' . h(PortalUpdater::version()) . '</b>'
               . ($r ? ' · ' . ($r['ok'] ? 'na GitHube: <b>' . h($r['version']) . '</b> – ' . ($r['newer'] ? '<span class="st bad">je novšia</span>' : '<span class="st ok">máte najnovšiu</span>')
                                         : '<span class="bad">' . h($r['message']) . '</span>') : '') . '</p>'
               . ($r && $r['ok'] && $r['newer']
                    ? '<form method="post">' . csrf() . '<input type="hidden" name="act" value="update"><button>Aktualizovať na ' . h($r['version']) . '</button></form>'
                    : '<a class="btn sec" href="index.php?p=settings&check=1">Skontrolovať aktualizáciu</a>')
               . '<form method="post">' . csrf() . '<input type="hidden" name="act" value="auto_update"><label style="display:flex;gap:8px;align-items:center;font-size:14px">'
               . '<input type="checkbox" name="on" value="1" style="width:auto;margin:0"' . (setting('auto_update') === '1' ? ' checked' : '')
               . '> Aktualizovať samo (raz za deň)</label><button class="sec">Uložiť</button></form>'
               . '<p class="muted small">Berie sa len priečinok portal/ z repozitára. Nastavenie, databáza a súkromný kľúč ostávajú, pôvodné súbory sa zálohujú. '
               . 'Pri samočinnej aktualizácii platí: kto vie zapisovať do repozitára, mení aj tento portál.</p>';
            echo '<h2>Úplný reset portálu</h2><div class="note">Zmaže <b>všetkých zákazníkov, licencie, inštalácie aj správcov</b> a otvorí sprievodcu inštaláciou. '
               . 'Predtým sa databáza zálohuje do storage/backups. Súkromný kľúč ostáva a číslovanie licencií pokračuje. '
               . 'Už vydané licencie u zákazníkov fungujú ďalej, ale portál ich nebude poznať.</div>'
               . '<form method="post" class="narrow">' . csrf() . '<input type="hidden" name="act" value="factory">'
               . '<label>Opíšte ' . h(PortalReset::WORD) . '<input name="word" required autocomplete="off"></label>'
               . '<label>Vaše heslo<input name="password" type="password" required autocomplete="current-password"></label>'
               . '<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="drop_config" value="1" style="width:auto;margin:0"> Začať aj s nastavením databázy (config.php)</label>'
               . '<button class="danger" onclick="return confirm(\'Naozaj zmazať celý portál?\')">Zmazať všetko a začať odznova</button></form>';
            echo '<h2>Posledné akcie</h2><table><tbody>';
            foreach (qall('SELECT l.*, a.username FROM log l LEFT JOIN admins a ON a.id = l.admin_id ORDER BY l.id DESC LIMIT 30') as $r) {
                echo '<tr><td class="small">' . h(date('d.m.Y H:i', strtotime((string)$r['created_at']))) . '</td><td>' . h($r['username'])
                   . '</td><td>' . h($r['action']) . '</td><td>' . h($r['detail']) . '</td></tr>';
            }
            echo '</tbody></table>';
        });
        break;

    default:
        go('index.php');
}

/* ============================== VZHĽAD ============================== */
function page(string $title, callable $body, bool $nav = true): void
{
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    $p = (string)($_GET['p'] ?? 'dash');
    ?><!DOCTYPE html>
<html lang="sk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title><?= h($title) ?> – Licencie WMS</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f1f3f6;font:14px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1d2b3a}
header{background:#16324f;color:#fff;display:flex;align-items:center;gap:22px;padding:0 24px;height:54px}
header b{font-size:16px;letter-spacing:.2px}header nav a{color:#c9d6e4;text-decoration:none;margin-right:16px}
header nav a.on,header nav a:hover{color:#fff}header .r{margin-left:auto;color:#c9d6e4;font-size:13px}header .r a{color:#f8d65a}
main{max-width:1240px;margin:22px auto;padding:0 20px}h1{font-size:21px;margin:0 0 14px}h2{font-size:15px;margin:26px 0 8px}
table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.06)}
th,td{padding:8px 10px;border-bottom:1px solid #e7ebf0;text-align:left;vertical-align:top}th{background:#f7f9fb;font-size:12px;color:#5b6b7c}
table.kv td:first-child{color:#5b6b7c;width:120px}a{color:#1f5f9e}
label{display:block;font-size:12px;font-weight:600;color:#4a5b6c;margin:8px 0}
input,select,textarea{display:block;width:100%;margin-top:4px;padding:8px 10px;border:1px solid #c9d2dc;border-radius:7px;font:inherit;background:#fff}
textarea.code{font:12px/1.45 ui-monospace,monospace;word-break:break-all}
button,.btn{display:inline-block;margin-top:12px;background:#16324f;color:#fff;border:0;border-radius:7px;padding:9px 16px;font:600 14px system-ui;cursor:pointer;text-decoration:none}
.btn.sec,button.sec{background:#e3e9f0;color:#16324f}button.danger{background:#b42318}
button.linkbtn{background:none;border:0;padding:0;margin:0;color:inherit;text-decoration:underline;cursor:pointer;font:inherit}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:20px}.g3{display:grid;grid-template-columns:repeat(3,1fr);gap:0 14px}.g4{display:grid;grid-template-columns:repeat(4,1fr);gap:0 14px}
.tabs{margin:0 0 14px}.tabs a{display:inline-block;padding:6px 12px;margin-right:6px;border-radius:8px;background:#eef2f6;color:#1f3a5f;text-decoration:none}
.tabs a.on{background:#1f3a5f;color:#fff}.bar{width:120px;height:10px;background:#eef2f6;border-radius:5px;overflow:hidden}.bar span{display:block;height:100%;background:#2f7d4f}
.cards{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 16px}.cards div{background:#fff;border:1px solid #dfe5ec;border-radius:10px;padding:10px 14px;min-width:150px;color:#5b6b7c;font-size:13px}
.cards b{display:block;font-size:22px;color:#1f3a5f}td.r,th.r{text-align:right}.empty{padding:18px;background:#fff;border:1px dashed #cdd6e0;border-radius:10px;color:#5b6b7c}
.narrow{max-width:420px}.lead{color:#5b6b7c}.muted{color:#8392a3}.small{font-size:12px}.strike{text-decoration:line-through}
.err{background:#fdecea;color:#8a1c12;border-radius:8px;padding:10px 12px;margin:10px 0}.ok{background:#e7f6ec;color:#14532d;border-radius:8px;padding:10px 12px;margin:10px 0}
.note{background:#fff7e0;border-radius:8px;padding:10px 12px;margin:0 0 10px}.bad{color:#b42318;font-weight:600}
.st{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;font-weight:600}.st.ok{background:#e7f6ec;color:#14532d;padding:1px 8px;margin:0}.st.bad{background:#fdecea;color:#8a1c12}
.mods{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.mod{display:grid;grid-template-columns:auto 1fr;column-gap:9px;align-items:start;background:#fff;border:1px solid #dfe5ec;border-radius:8px;padding:9px 11px;font-weight:400;margin:0;cursor:pointer}
.mod input{grid-row:span 2;width:17px;height:17px;margin:2px 0 0}.mod b{color:#16324f}.mod span{color:#6b7a8a;font-size:12px}.mod:has(input:checked){border-color:#16324f;background:#f4f8fc}.pair{display:flex;gap:6px}
.kpis{display:flex;gap:12px;margin-bottom:14px}.kpis div{background:#fff;border-radius:10px;padding:10px 16px;box-shadow:0 1px 3px rgba(0,0,0,.06);color:#5b6b7c;font-size:12px}
.kpis b{display:block;font-size:22px;color:#16324f}
@media(max-width:900px){.g2,.g3,.g4,.mods{grid-template-columns:1fr}header{flex-wrap:wrap;height:auto;padding:10px}}
</style></head><body>
<header><b>Licencie WMS</b>
<?php if ($nav): ?>
  <nav><a href="index.php" class="<?= $p === 'dash' ? 'on' : '' ?>">Prehľad</a><a href="index.php?p=customers" class="<?= in_array($p, ['customers', 'customer'], true) ? 'on' : '' ?>">Zákazníci</a>
  <a href="index.php?p=license" class="<?= $p === 'license' ? 'on' : '' ?>">Nová licencia</a><a href="index.php?p=stats" class="<?= $p === 'stats' ? 'on' : '' ?>">Štatistiky</a><a href="index.php?p=settings" class="<?= $p === 'settings' ? 'on' : '' ?>">Nastavenia</a></nav>
  <span class="r"><?= h((string)($_SESSION['admin_name'] ?? '')) ?> · <form method="post" action="index.php?p=logout" style="display:inline;margin:0"><?= csrf() ?><button class="linkbtn">Odhlásiť</button></form></span>
<?php endif; ?>
</header>
<main><h1><?= h($title) ?></h1>
<?php foreach ($flash as [$t, $m]): ?><div class="<?= $t === 'ok' ? 'ok' : 'err' ?>"><?= h($m) ?></div><?php endforeach; ?>
<?php $body(); ?>
</main></body></html><?php
}
